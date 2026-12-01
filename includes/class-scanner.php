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
	 * Option holding post ids waiting to be re-read because a synced pattern
	 * they show was edited, unpublished or deleted.
	 */
	const REEXTRACT_OPTION = 'dragonbrokenlinks_reextract_queue';

	/**
	 * Option holding synced pattern ids whose posts still have to be looked
	 * up. The lookup is an unindexed content search, so it runs on the next
	 * scan tick rather than in the request that saved the pattern.
	 */
	const REEXTRACT_PATTERNS_OPTION = 'dragonbrokenlinks_reextract_patterns';

	/**
	 * Transient flag marking an in-progress scan session.
	 */
	const SCANNING_FLAG = 'dragonbrokenlinks_scanning';

	/**
	 * When the last scan session finished (Unix time), for the report header.
	 */
	const LAST_SCAN_OPTION = 'dragonbrokenlinks_last_scan_finished';

	/**
	 * Max URLs from any single host checked in one batch (politeness).
	 */
	const PER_HOST_LIMIT = 3;

	/**
	 * Windows of due URLs one batch may read: after the first, each leaves out
	 * the hosts that already reached their cap.
	 */
	const WINDOW_ROUNDS = 4;

	/**
	 * Most capped hosts a later window leaves out (keeps the query small).
	 */
	const MAX_SKIPPED_HOSTS = 50;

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
	 *
	 * @param Url_Store|null $store     Store (injected for tests).
	 * @param Checker|null   $checker   Checker (injected for tests).
	 * @param Extractor|null $extractor Extractor (injected for tests).
	 */
	public function __construct( ?Url_Store $store = null, ?Checker $checker = null, ?Extractor $extractor = null ) {
		$this->store     = $store ?? new Url_Store();
		$this->checker   = $checker ?? new Checker( $this->store );
		$this->extractor = $extractor ?? new Extractor();
	}

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'save_post', array( $this, 'on_save_post' ), 20, 2 );
		add_action( 'wp_trash_post', array( $this, 'on_remove_post' ) );
		add_action( 'deleted_post', array( $this, 'on_remove_post' ) );
		add_action( 'deleted_post', array( $this, 'on_deleted_pattern' ), 10, 2 );
		// A menu item's address is stored after its post is saved, so it is
		// read again once WordPress has finished saving it.
		add_action( 'wp_update_nav_menu_item', array( $this, 'on_menu_item_saved' ), 10, 2 );
		add_action( 'switch_theme', array( $this, 'on_switch_theme' ) );
	}

	/**
	 * Re-read a classic menu item once it is fully saved.
	 *
	 * @param int $menu_id Menu term id.
	 * @param int $item_id Menu item post id.
	 */
	public function on_menu_item_saved( $menu_id, $item_id = 0 ): void {
		unset( $menu_id );
		$item_id = (int) $item_id;
		$post    = $item_id > 0 ? get_post( $item_id ) : null;
		if ( $post instanceof \WP_Post ) {
			$this->on_save_post( $item_id, $post );
		}
	}

	/**
	 * After a theme switch, read everything again so templates of the new
	 * theme are found and those of the old one leave the report.
	 */
	public function on_switch_theme(): void {
		if ( ! empty( array_intersect( Site_Sources::THEME_TEMPLATE_TYPES, $this->scan_post_types() ) ) ) {
			$this->reset_extraction();
		}
	}

	/**
	 * The post types to scan: every public post type unless the site has
	 * narrowed the selection under Settings, plus classic menu items and the
	 * site editor's templates and navigation menus while they are switched
	 * on under "Also scan".
	 *
	 * @return array<int,string>
	 */
	public function scan_post_types(): array {
		/**
		 * Filter which post types are scanned.
		 *
		 * @param array<int,string> $types Post types.
		 */
		return (array) apply_filters( 'dragonbrokenlinks_scan_post_types', Settings::scanned_post_types() );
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
		// A synced pattern is not scanned itself, but its links are part of
		// every post that shows it: re-read those (publishing, editing,
		// unpublishing and trashing a pattern all arrive here).
		if ( 'wp_block' === $post->post_type ) {
			$this->queue_pattern_users( $post_id );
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
	 * Re-read the posts that show a synced pattern once it is deleted.
	 *
	 * @param int           $post_id Deleted post id.
	 * @param \WP_Post|null $post    The deleted post (passed since WordPress 5.5).
	 */
	public function on_deleted_pattern( int $post_id, $post = null ): void {
		if ( $post instanceof \WP_Post && 'wp_block' === $post->post_type ) {
			$this->queue_pattern_users( $post_id );
		}
	}

	/**
	 * Record a synced pattern whose posts must be re-read. The posts showing
	 * it (directly or through another pattern) are looked up and re-read by
	 * drain_reextract_queue() on the next scan tick, so saving a pattern does
	 * not search every post's content inside the save request.
	 *
	 * @param int $pattern_id Pattern post id.
	 */
	public function queue_pattern_users( int $pattern_id ): void {
		if ( $pattern_id <= 0 ) {
			return;
		}
		$patterns = array_map( 'intval', (array) get_option( self::REEXTRACT_PATTERNS_OPTION, array() ) );
		if ( in_array( $pattern_id, $patterns, true ) ) {
			return;
		}
		$patterns[] = $pattern_id;
		update_option( self::REEXTRACT_PATTERNS_OPTION, $patterns, false );
	}

	/**
	 * Resolve queued patterns to the posts that show them, then re-extract
	 * up to $limit queued posts.
	 *
	 * @param int $limit Max posts.
	 * @return int Posts processed.
	 */
	public function drain_reextract_queue( int $limit ): int {
		$patterns = array_map( 'intval', (array) get_option( self::REEXTRACT_PATTERNS_OPTION, array() ) );
		if ( ! empty( $patterns ) ) {
			$users = array();
			foreach ( $patterns as $pattern_id ) {
				$users = array_merge( $users, $this->posts_using_pattern( $pattern_id ) );
			}
			$queue = array_map( 'intval', (array) get_option( self::REEXTRACT_OPTION, array() ) );
			$queue = array_values( array_unique( array_merge( $queue, $users ) ) );
			if ( ! empty( $queue ) ) {
				update_option( self::REEXTRACT_OPTION, $queue, false );
			}
			// A pattern saved while this ran stays queued for the next tick.
			$left = array_values( array_diff( array_map( 'intval', (array) get_option( self::REEXTRACT_PATTERNS_OPTION, array() ) ), $patterns ) );
			if ( empty( $left ) ) {
				delete_option( self::REEXTRACT_PATTERNS_OPTION );
			} else {
				update_option( self::REEXTRACT_PATTERNS_OPTION, $left, false );
			}
		}

		$queue = array_map( 'intval', (array) get_option( self::REEXTRACT_OPTION, array() ) );
		if ( empty( $queue ) ) {
			return 0;
		}
		$batch = array_slice( $queue, 0, $limit );
		$rest  = array_slice( $queue, $limit );
		if ( empty( $rest ) ) {
			delete_option( self::REEXTRACT_OPTION );
		} else {
			update_option( self::REEXTRACT_OPTION, $rest, false );
		}

		$types = $this->scan_post_types();
		foreach ( $batch as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || ! in_array( $post->post_type, $types, true ) ) {
				continue;
			}
			if ( 'publish' === $post->post_status ) {
				$this->extractor->extract_from_post( $post_id );
			} else {
				$this->store->clear_post_occurrences( $post_id );
			}
		}
		return count( $batch );
	}

	/**
	 * Ids of the published, scanned posts whose content references a synced
	 * pattern, following patterns nested in other patterns (bounded).
	 *
	 * @param int $pattern_id Pattern post id.
	 * @return array<int,int>
	 */
	private function posts_using_pattern( int $pattern_id ): array {
		global $wpdb;

		$types = $this->scan_post_types();
		if ( empty( $types ) || $pattern_id <= 0 ) {
			return array();
		}
		$types[]      = 'wp_block';
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		$patterns = array( $pattern_id );
		$seen     = array( $pattern_id => true );
		$users    = array();
		for ( $depth = 0; $depth < Extractor::MAX_PATTERN_DEPTH && ! empty( $patterns ); $depth++ ) {
			$next = array();
			foreach ( $patterns as $ref ) {
				// Core serialises the reference as {"ref":N} or {"ref":N,...}; matching
				// the character after the id keeps pattern 12 from matching 123.
				$params = array_merge(
					$types,
					array(
						'%' . $wpdb->esc_like( '"ref":' . $ref . '}' ) . '%',
						'%' . $wpdb->esc_like( '"ref":' . $ref . ',' ) . '%',
					)
				);

				// $wpdb->posts is trusted; the IN() placeholders are all %s and every value is bound.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
				$sql = "SELECT ID, post_type FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ( {$placeholders} ) AND ( post_content LIKE %s OR post_content LIKE %s )";

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$rows = (array) $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
				foreach ( $rows as $row ) {
					$id = (int) $row['ID'];
					if ( 'wp_block' === $row['post_type'] ) {
						if ( ! isset( $seen[ $id ] ) ) {
							$seen[ $id ] = true;
							$next[]      = $id;
						}
						continue;
					}
					$users[ $id ] = $id;
				}
			}
			$patterns = $next;
		}

		return array_values( $users );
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
	 * When a host reaches its cap and the window was full, the next window
	 * leaves that host out, so a backlog on one host does not hold up the
	 * links behind it.
	 *
	 * @param int        $limit    Max URLs to check.
	 * @param float|null $deadline Wall-clock time (microtime) to stop starting checks.
	 * @return array{checked:int}
	 */
	public function check_batch( int $limit = self::CHECK_LIMIT, ?float $deadline = null ): array {
		$window   = $limit * 3;
		$per_host = array();
		$full     = array();
		$seen     = array();
		$checked  = 0;

		for ( $round = 0; $round < self::WINDOW_ROUNDS; $round++ ) {
			$due = $this->store->due_urls( $window, array_keys( $full ) );

			foreach ( $due as $row ) {
				if ( $checked >= $limit ) {
					break;
				}
				// Stop before starting another (potentially slow) URL check once the
				// caller's wall-clock budget is spent, so a batch of dead hosts can't
				// hold the cron worker for minutes. The remaining URLs stay due.
				if ( null !== $deadline && microtime( true ) >= $deadline ) {
					break 2;
				}
				$id = (int) ( $row['id'] ?? 0 );
				if ( isset( $seen[ $id ] ) ) {
					continue;
				}
				// Internal links and images are resolved in the database, so the
				// per-host politeness cap only applies to external rows. (The one
				// internal case that makes a request, a Media Library file served
				// from another host, is bounded by the batch's time budget.)
				// A YouTube or Vimeo video counts against its oEmbed endpoint's
				// host, which is what is asked, so every form of its address
				// shares one cap.
				$host = self::is_local_check( $row ) ? null : Checker::politeness_host( (string) $row['url'] );
				if ( null !== $host && isset( $per_host[ $host ] ) && $per_host[ $host ] >= self::PER_HOST_LIMIT ) {
					$full[ strtolower( (string) wp_parse_url( (string) $row['url'], PHP_URL_HOST ) ) ] = true;
					continue; // Leave it due; a later batch will take it.
				}

				$seen[ $id ] = true;
				update_option( self::LOCK_OPTION, time(), false ); // Heartbeat: this tick is alive.
				$this->checker->check_url_row( $row );
				if ( null !== $host ) {
					$per_host[ $host ] = ( $per_host[ $host ] ?? 0 ) + 1;
				}
				++$checked;
			}

			if ( $checked >= $limit || count( $due ) < $window || empty( $full ) || count( $full ) > self::MAX_SKIPPED_HOSTS ) {
				break;
			}
		}

		return array( 'checked' => $checked );
	}

	/**
	 * Whether a URL row is checked in the database rather than over HTTP.
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return bool
	 */
	private static function is_local_check( array $row ): bool {
		return in_array( (string) ( $row['link_type'] ?? '' ), array( 'internal', 'image_internal' ), true );
	}

	/**
	 * Re-evaluate excluded URLs whose review is due: one the check filter now
	 * allows goes back into the queue, one it still excludes waits another
	 * re-check interval. No HTTP request is made here.
	 *
	 * @param int $limit Max rows reviewed.
	 * @return int Rows reviewed.
	 */
	public function review_excluded( int $limit = 50 ): int {
		$rows = $this->store->due_excluded( $limit );
		foreach ( $rows as $row ) {
			$this->checker->reconsider_excluded( $row );
		}
		return count( $rows );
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
			// Before the session check, so URLs a lifted exclusion rule puts back
			// into the queue open a scan session (and its finished event) as usual.
			$this->review_excluded();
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

			$extract     = $this->extract_batch();
			$reextracted = $this->drain_reextract_queue( 25 );
			$batch       = $this->check_batch( self::CHECK_LIMIT, $deadline );

			$progress = $this->progress();
			$done     = $extract['done'] && 0 === $progress['due'] && empty( get_option( self::REEXTRACT_OPTION, array() ) ) && empty( get_option( self::REEXTRACT_PATTERNS_OPTION, array() ) );

			if ( $done && get_transient( self::SCANNING_FLAG ) ) {
				delete_transient( self::SCANNING_FLAG );
				update_option( self::LAST_SCAN_OPTION, time(), false );
				/**
				 * Fires when a scan session completes.
				 *
				 * @param array<string,mixed> $progress Final progress snapshot.
				 */
				do_action( 'dragonbrokenlinks_scan_finished', $progress );
			}

			$progress['done']    = $done;
			$progress['checked'] = $batch['checked'];
			$progress['worked']  = $extract['processed'] > 0 || $reextracted > 0 || $batch['checked'] > 0;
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
			// Places in posts that were unpublished or deleted while nothing
			// was listening (the plugin inactive, a direct database change).
			$this->store->clear_unpublished_occurrences();
			// An exclusion rule may have been lifted since: review every excluded
			// URL during this scan, not only those whose review is due.
			$this->store->rearm_excluded();
		}
		// Whatever the report lists as a problem is checked again now, even
		// while a background scan is already running.
		$this->store->rearm_report_links();
	}

	/**
	 * Whether there is anything left to extract or check.
	 *
	 * @return bool
	 */
	private function has_work(): bool {
		return ! empty( $this->posts_after( (int) get_option( self::CURSOR_OPTION, 0 ), 1 ) ) || ! empty( get_option( self::REEXTRACT_OPTION, array() ) ) || ! empty( get_option( self::REEXTRACT_PATTERNS_OPTION, array() ) ) || $this->store->due_count() > 0;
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
	 * Published posts of the scanned types, and how many of them the current
	 * extraction pass has read.
	 *
	 * @return array{total:int,scanned:int}
	 */
	public function posts_counts(): array {
		return array(
			'total'   => $this->count_posts(),
			'scanned' => $this->count_posts( (int) get_option( self::CURSOR_OPTION, 0 ) ),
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
