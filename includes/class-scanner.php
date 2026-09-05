<?php
/**
 * Scan orchestration: extraction pass, throttled checking, progress.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Drives extraction and checking in bounded batches so a scan never hammers the
 * host or a remote server, and reports progress for the admin UI.
 */
class Scanner {

	/**
	 * Option storing the extraction cursor (last post id extracted).
	 */
	const CURSOR_OPTION = 'dragonbrokenlinks_scan_cursor';

	/**
	 * Transient flag marking an in-progress scan session.
	 */
	const SCANNING_FLAG = 'dragonbrokenlinks_scanning';

	/**
	 * Max URLs from any single host checked in one batch (politeness).
	 */
	const PER_HOST_LIMIT = 3;

	/**
	 * Option used as an atomic lock so two drains (Scan now, cron, WP-CLI) never
	 * check the same batch at once.
	 */
	const LOCK_OPTION = 'dragonbrokenlinks_tick_lock';

	/**
	 * A lock not refreshed for this long is assumed abandoned (PHP died
	 * mid-tick). The lock is touched before every URL check, so this only has
	 * to outlast one worst-case probe, which stale_after() derives from the
	 * check policy.
	 */
	const LOCK_STALE_SECONDS = 120;

	/**
	 * Upper bound on URL checks in one tick; the wall-clock deadline is what
	 * normally ends a batch.
	 */
	const CHECK_LIMIT = 40;

	/**
	 * Store.
	 *
	 * @var Url_Store
	 */
	private Url_Store $store;

	/**
	 * Checker.
	 *
	 * @var Checker
	 */
	private Checker $checker;

	/**
	 * Extractor.
	 *
	 * @var Extractor
	 */
	private Extractor $extractor;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->store     = new Url_Store();
		$this->checker   = new Checker( $this->store );
		$this->extractor = new Extractor();
	}

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'wp_trash_post', array( $this, 'on_remove_post' ) );
		add_action( 'deleted_post', array( $this, 'on_remove_post' ) );
	}

	/**
	 * The post types to scan: every public post type unless the site has
	 * narrowed the selection under Settings.
	 *
	 * @return array<int,string>
	 */
	public function scan_post_types(): array {
		/**
		 * Filter which post types are scanned.
		 *
		 * @param array<int,string> $types Post types.
		 */
		return (array) apply_filters( 'dragonbrokenlinks_scan_post_types', Settings::post_types() );
	}

	/**
	 * Re-extract a post when it is saved (published), or clear it otherwise.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 */
	public function on_save_post( int $post_id, $post = null ): void {
		$post = $post instanceof \WP_Post ? $post : get_post( $post_id );
		if ( ! $post instanceof \WP_Post || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! in_array( $post->post_type, $this->scan_post_types(), true ) ) {
			return;
		}

		if ( 'publish' === $post->post_status ) {
			$this->extractor->extract_from_post( $post_id );
		} else {
			$this->store->clear_post_occurrences( $post_id );
		}
	}

	/**
	 * Clear a post's occurrences when it is trashed or deleted.
	 *
	 * @param int $post_id Post id.
	 */
	public function on_remove_post( int $post_id ): void {
		$this->store->clear_post_occurrences( $post_id );
	}

	/**
	 * Extract links from the next batch of un-scanned published posts.
	 *
	 * @param int $limit Batch size.
	 * @return array{processed:int,done:bool,cursor:int}
	 */
	public function extract_batch( int $limit = 25 ): array {
		$cursor   = (int) get_option( self::CURSOR_OPTION, 0 );
		$post_ids = $this->posts_after( $cursor, $limit );

		$processed = 0;
		foreach ( $post_ids as $post_id ) {
			$this->extractor->extract_from_post( (int) $post_id );
			$cursor = max( $cursor, (int) $post_id );
			++$processed;
		}

		update_option( self::CURSOR_OPTION, $cursor, false );

		return array(
			'processed' => $processed,
			'done'      => $processed < $limit,
			'cursor'    => $cursor,
		);
	}

	/**
	 * Published post ids greater than a cursor, ascending.
	 *
	 * @param int $cursor Last extracted id.
	 * @param int $limit  Batch size.
	 * @return array<int,int>
	 */
	private function posts_after( int $cursor, int $limit ): array {
		global $wpdb;

		$types = $this->scan_post_types();
		if ( empty( $types ) ) {
			return array();
		}
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		$params = array_merge( $types, array( $cursor, $limit ) );

		// $wpdb->posts is trusted; the IN() placeholders are all %s and every value is bound.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$placeholders} ) AND ID > %d ORDER BY ID ASC LIMIT %d";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $params ) );

		return array_map( 'intval', (array) $ids );
	}

	/**
	 * Reset the extraction cursor so the next scan re-reads every post.
	 */
	public function reset_extraction(): void {
		delete_option( self::CURSOR_OPTION );
	}

	/**
	 * Check a batch of due URLs, capping per-host requests for politeness.
	 *
	 * @param int $limit Max URLs to check.
	 * @return array{checked:int}
	 */
	public function check_batch( int $limit = self::CHECK_LIMIT, ?float $deadline = null ): array {
		$due      = $this->store->due_urls( $limit * 3 );
		$per_host = array();
		$checked  = 0;

		foreach ( $due as $row ) {
			if ( $checked >= $limit ) {
				break;
			}
			// Stop before starting another (potentially slow) URL check once the
			// caller's wall-clock budget is spent, so a batch of dead hosts can't
			// hold the cron worker for minutes. The remaining URLs stay due.
			if ( null !== $deadline && microtime( true ) >= $deadline ) {
				break;
			}
			$host = (string) wp_parse_url( (string) $row['url'], PHP_URL_HOST );
			if ( isset( $per_host[ $host ] ) && $per_host[ $host ] >= self::PER_HOST_LIMIT ) {
				continue; // Leave it due; a later batch will take it.
			}

			update_option( self::LOCK_OPTION, time(), false ); // Heartbeat: this tick is alive.
			$this->checker->check_url_row( $row );
			$per_host[ $host ] = ( $per_host[ $host ] ?? 0 ) + 1;
			++$checked;
		}

		return array( 'checked' => $checked );
	}

	/**
	 * Run one scan tick (extract + check), firing scan lifecycle actions.
	 *
	 * @param string $trigger What started the scan (manual|cron|cli).
	 * @return array<string,mixed> Progress plus a `done` flag.
	 */
	public function tick( string $trigger = 'manual', ?float $deadline = null ): array {
		if ( ! $this->acquire_lock() ) {
			// Another drain is mid-batch; report progress and let the caller retry.
			$progress           = $this->progress();
			$progress['done']   = false;
			$progress['locked'] = true;
			return $progress;
		}

		try {
			$had_work = $this->has_work();
			if ( $had_work && ! get_transient( self::SCANNING_FLAG ) ) {
				/**
				 * Fires when a scan session begins.
				 *
				 * @param array<string,string> $context Trigger context.
				 */
				do_action( 'dragonbrokenlinks_scan_started', array( 'trigger' => $trigger ) );
			}
			if ( $had_work ) {
				set_transient( self::SCANNING_FLAG, 1, HOUR_IN_SECONDS ); // Refreshed every tick so a long scan keeps one session.
			}

			$extract = $this->extract_batch();
			$this->check_batch( self::CHECK_LIMIT, $deadline );

			$progress = $this->progress();
			$done     = $extract['done'] && 0 === $progress['due'];

			if ( $done && get_transient( self::SCANNING_FLAG ) ) {
				delete_transient( self::SCANNING_FLAG );
				/**
				 * Fires when a scan session completes.
				 *
				 * @param array<string,mixed> $progress Final progress snapshot.
				 */
				do_action( 'dragonbrokenlinks_scan_finished', $progress );
			}

			$progress['done'] = $done;
			return $progress;
		} finally {
			$this->release_lock();
		}
	}

	/**
	 * Start a fresh full scan from the admin "Scan now" button or WP-CLI: when
	 * no session is in progress, rewind the extraction cursor so every post is
	 * re-read (otherwise a second click would only pick up new posts).
	 */
	public function begin(): void {
		if ( ! get_transient( self::SCANNING_FLAG ) ) {
			$this->reset_extraction();
			// Findings from content that is no longer in scope (a post type that
			// was unticked, or whose plugin has since been deactivated) go too.
			$this->store->clear_occurrences_outside_post_types( $this->scan_post_types() );
		}
	}

	/**
	 * Whether there is anything left to extract or check.
	 *
	 * @return bool
	 */
	private function has_work(): bool {
		return ! empty( $this->posts_after( (int) get_option( self::CURSOR_OPTION, 0 ), 1 ) ) || $this->store->due_count() > 0;
	}

	/**
	 * Take the tick lock. add_option() is atomic (unique option_name), so only
	 * one caller wins; a stale lock from a dead process is reclaimed.
	 *
	 * @return bool
	 */
	private function acquire_lock(): bool {
		$now = time();
		if ( $this->insert_lock( $now ) ) {
			return true;
		}
		$held = (int) get_option( self::LOCK_OPTION, 0 );
		if ( $held > 0 && $now - $held < self::stale_after() ) {
			return false;
		}
		delete_option( self::LOCK_OPTION );
		return $this->insert_lock( $now );
	}

	/**
	 * Insert the lock row, succeeding for exactly one caller. add_option() is
	 * not a mutex on current core (its INSERT upserts on a duplicate key), so
	 * this uses INSERT IGNORE and treats only a real insert as a win.
	 *
	 * @param int $now Timestamp to store.
	 * @return bool
	 */
	private function insert_lock( int $now ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic lock acquisition; the Options API cannot express INSERT IGNORE.
		$wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )",
				self::LOCK_OPTION,
				(string) $now
			)
		);
		$won = 1 === (int) $wpdb->rows_affected;
		if ( $won ) {
			wp_cache_delete( self::LOCK_OPTION, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
		return $won;
	}

	/**
	 * Seconds after which an un-refreshed lock is stale: longer than one URL
	 * check can possibly take (HEAD + GET fallback on every redirect hop, each
	 * waiting up to the configured timeout), never less than the baseline.
	 *
	 * @return int
	 */
	public static function stale_after(): int {
		$policy = Checker::policy();
		return max( self::LOCK_STALE_SECONDS, ( (int) $policy['max_redirects'] + 1 ) * 2 * (int) $policy['timeout'] + 30 );
	}

	/**
	 * Release the tick lock.
	 */
	private function release_lock(): void {
		delete_option( self::LOCK_OPTION );
	}

	/**
	 * A progress snapshot for the UI.
	 *
	 * @return array<string,mixed>
	 */
	public function progress(): array {
		$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
		$counts = $this->store->state_counts();
		$due    = $this->store->due_count();

		return array(
			'posts_total'   => $this->count_posts(),
			'posts_scanned' => $this->count_posts( $cursor ),
			'urls'          => $counts,
			'broken'        => (int) ( $counts['broken'] ?? 0 ),
			'warning'       => (int) ( $counts['warning'] ?? 0 ),
			'suspected'     => (int) ( $counts['suspected'] ?? 0 ),
			'due'           => $due,
			'scanning'      => (bool) get_transient( self::SCANNING_FLAG ),
		);
	}

	/**
	 * Count published posts of the scanned types, optionally up to a cursor id.
	 *
	 * @param int|null $up_to Only count posts with ID <= this.
	 * @return int
	 */
	private function count_posts( ?int $up_to = null ): int {
		global $wpdb;

		$types = $this->scan_post_types();
		if ( empty( $types ) ) {
			return 0;
		}
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );
		$params       = $types;

		// $wpdb->posts is trusted; the IN() placeholders are all %s and every value is bound.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$placeholders} )";
		if ( null !== $up_to ) {
			$sql     .= ' AND ID <= %d';
			$params[] = $up_to;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
	}
}
