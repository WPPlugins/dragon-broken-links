<?php
/**
 * Data access for URLs and their occurrences.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the deduplicated `urls` table and the `occurrences` table.
 *
 * A URL is stored once (keyed by its sha256 hash); every place it appears is an
 * occurrence. Checking therefore happens once per unique URL no matter how many
 * posts link to it - the core of the plugin's politeness.
 */
class Url_Store {

	/**
	 * The urls table name.
	 */
	private function urls(): string {
		global $wpdb;
		return Installer::urls_table_name( $wpdb->prefix );
	}

	/**
	 * The occurrences table name.
	 */
	private function occurrences(): string {
		global $wpdb;
		return Installer::occurrences_table_name( $wpdb->prefix );
	}

	/**
	 * Insert a URL if new (state=pending, due now) or return the existing id.
	 *
	 * @param string $normalized Normalized URL.
	 * @param string $link_type  external|internal|image_external|image_internal.
	 * @return int URL row id.
	 */
	public function upsert_url( string $normalized, string $link_type ): int {
		global $wpdb;

		$hash = Url_Tools::hash( $normalized );
		$now  = current_time( 'mysql', true );

		// Insert only if absent; a URL shared by many posts stays one row.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; dedup insert.
		$wpdb->query(
			$wpdb->prepare(
				'INSERT IGNORE INTO %i ( url_hash, url, link_type, state, next_check_at, created_at ) VALUES ( %s, %s, %s, %s, %s, %s )',
				$this->urls(),
				$hash,
				$normalized,
				$link_type,
				'pending',
				$now,
				$now
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table; id lookup by unique hash.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT id, link_type FROM %i WHERE url_hash = %s', $this->urls(), $hash ),
			ARRAY_A
		);
		if ( ! is_array( $row ) ) {
			return 0;
		}

		$url_id = (int) $row['id'];

		$stored = (string) $row['link_type'];
		if ( $stored === $link_type ) {
			return $url_id;
		}

		// A kept row is reclassified against the current site (a moved domain
		// turns internal links external and back) and checked again soon.
		if ( self::is_internal_type( $stored ) !== self::is_internal_type( $link_type ) ) {
			$this->set_state(
				$url_id,
				array(
					'link_type'     => $link_type,
					'next_check_at' => $now,
				)
			);
			return $url_id;
		}

		// The same URL used as a link and as an image is checked the same way
		// either way, so only its label changes, never its due time. A link
		// outranks an image, so the label settles whatever order it is read in.
		if ( self::is_image_type( $stored ) && ! self::is_image_type( $link_type ) ) {
			$this->set_state( $url_id, array( 'link_type' => $link_type ) );
		}

		return $url_id;
	}

	/**
	 * Whether a link type is checked against the database (internal).
	 *
	 * @param string $link_type Link type.
	 * @return bool
	 */
	private static function is_internal_type( string $link_type ): bool {
		return in_array( $link_type, array( 'internal', 'image_internal' ), true );
	}

	/**
	 * Whether a link type is an image or embedded resource.
	 *
	 * @param string $link_type Link type.
	 * @return bool
	 */
	private static function is_image_type( string $link_type ): bool {
		return str_starts_with( $link_type, 'image_' );
	}

	/**
	 * Record that a URL appears in a post.
	 *
	 * @param int    $url_id  URL row id.
	 * @param int    $post_id Source post.
	 * @param string $raw_url The URL exactly as written in the content.
	 * @param string $anchor  Anchor text (empty for images).
	 * @param string $context Short surrounding snippet.
	 * @return int Occurrence id.
	 */
	public function add_occurrence( int $url_id, int $post_id, string $raw_url, string $anchor, string $context ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table insert.
		$wpdb->insert(
			$this->occurrences(),
			array(
				'url_id'      => $url_id,
				'post_id'     => $post_id,
				'raw_url'     => $raw_url,
				'anchor_text' => $anchor,
				'context'     => $context,
				'dismissed'   => 0,
				'created_at'  => current_time( 'mysql', true ),
			),
			array( '%d', '%d', '%s', '%s', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Remove a post's occurrences, then delete any URLs left with no occurrences.
	 *
	 * @param int $post_id Post id.
	 */
	public function clear_post_occurrences( int $post_id ): void {
		$this->purge_orphan_urls( $this->remove_post_occurrences( $post_id ) );
	}

	/**
	 * Remove a post's occurrences but keep their URL rows, so a re-read of the
	 * post can re-link the same URLs with their check state and history
	 * intact. The caller passes the returned ids to purge_orphan_urls() once
	 * the new occurrences are recorded.
	 *
	 * @param int $post_id Post id.
	 * @return array<int,int> The URL ids the post referenced.
	 */
	public function remove_post_occurrences( int $post_id ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
		$url_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT url_id FROM %i WHERE post_id = %d', $this->occurrences(), $post_id ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table delete.
		$wpdb->delete( $this->occurrences(), array( 'post_id' => $post_id ), array( '%d' ) );

		return $url_ids;
	}

	/**
	 * Delete every occurrence found in a post whose type is no longer scanned.
	 *
	 * @param array<int,string> $post_types The post types that stay scanned.
	 */
	public function clear_occurrences_outside_post_types( array $post_types ): void {
		global $wpdb;

		$post_types = array_values( array_filter( array_map( 'strval', $post_types ) ) );
		if ( empty( $post_types ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table bulk delete.
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', $this->occurrences() ) );
			$this->purge_orphan_urls();
			return;
		}

		$placeholders = implode( ', ', array_fill( 0, count( $post_types ), '%s' ) );

		// $wpdb->posts is trusted; the IN() placeholders are all %s and every value is bound.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "DELETE o FROM %i AS o INNER JOIN {$wpdb->posts} AS p ON p.ID = o.post_id WHERE p.post_type NOT IN ( {$placeholders} )";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$wpdb->query( $wpdb->prepare( $sql, array_merge( array( $this->occurrences() ), $post_types ) ) );

		$this->purge_orphan_urls();
	}

	/**
	 * Delete URLs that no occurrence references any more.
	 *
	 * Dismissed and excluded URLs are kept even when orphaned: a dismissal is a
	 * user decision (or an import from another plugin) that must survive the
	 * post being edited, and the check history of a re-linked URL should not
	 * restart from scratch because it briefly had no occurrences.
	 *
	 * @param array<int,int>|null $url_ids Only consider these URL ids (null = whole table, e.g. after an import).
	 */
	public function purge_orphan_urls( ?array $url_ids = null ): void {
		global $wpdb;

		if ( null !== $url_ids ) {
			$url_ids = array_values( array_filter( array_map( 'intval', $url_ids ) ) );
			if ( empty( $url_ids ) ) {
				return;
			}
			$in = implode( ', ', array_fill( 0, count( $url_ids ), '%d' ) );
			// The IN() list is all %d placeholders and every value is bound below.
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			$sql = "DELETE u FROM %i u LEFT JOIN %i o ON o.url_id = u.id WHERE o.id IS NULL AND u.state NOT IN ( 'dismissed', 'excluded' ) AND u.id IN ( {$in} )";
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table cleanup; placeholders built above.
			$wpdb->query( $wpdb->prepare( $sql, array_merge( array( $this->urls(), $this->occurrences() ), $url_ids ) ) );
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table cleanup.
		$wpdb->query(
			$wpdb->prepare(
				"DELETE u FROM %i u LEFT JOIN %i o ON o.url_id = u.id WHERE o.id IS NULL AND u.state NOT IN ( 'dismissed', 'excluded' )",
				$this->urls(),
				$this->occurrences()
			)
		);
	}

	/**
	 * Delete one URL when no occurrence references it, whatever its state.
	 *
	 * Used when an excluded URL comes up for review: purge_orphan_urls() keeps
	 * excluded rows, but one no post links to any more must not go back into
	 * the check queue.
	 *
	 * @param int $url_id URL id.
	 * @return bool True when the row was deleted.
	 */
	public function delete_if_orphaned( int $url_id ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table cleanup.
		$deleted = $wpdb->query(
			$wpdb->prepare(
				'DELETE u FROM %i u LEFT JOIN %i o ON o.url_id = u.id WHERE o.id IS NULL AND u.id = %d',
				$this->urls(),
				$this->occurrences(),
				$url_id
			)
		);

		return is_int( $deleted ) && $deleted > 0;
	}

	/**
	 * Update a URL row's check state fields.
	 *
	 * @param int                  $url_id URL id.
	 * @param array<string,mixed>  $fields Column => value (state, http_status, final_url, moved_permanently, reason, retry_count, last_checked_at, next_check_at, link_type).
	 * @return bool False when the database refused the update (an update that
	 *              changed nothing because the values were already stored is a success).
	 */
	public function set_state( int $url_id, array $fields ): bool {
		global $wpdb;

		$allowed = array( 'state', 'http_status', 'final_url', 'reason', 'retry_count', 'last_checked_at', 'next_check_at', 'link_type' );
		// A column added by a schema upgrade that has not run yet would make
		// the whole update fail, so each is written only once it is in place.
		if ( Installer::column_ready( 'moved_permanently' ) ) {
			$allowed[] = 'moved_permanently';
		}
		if ( Installer::column_ready( 'dismissed_state' ) ) {
			$allowed[] = 'dismissed_state';
			// Leaving the dismissed state on any path, or a change of link
			// type, drops the copy kept for Bring it back, so a stale copy can
			// never come back later.
			$leaves = isset( $fields['state'] ) && 'dismissed' !== $fields['state'];
			if ( ( $leaves || isset( $fields['link_type'] ) ) && ! array_key_exists( 'dismissed_state', $fields ) ) {
				$fields['dismissed_state'] = null;
			}
		}
		$data = array_intersect_key( $fields, array_flip( $allowed ) );
		if ( empty( $data ) ) {
			return true;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table update.
		return false !== $wpdb->update( $this->urls(), $data, array( 'id' => $url_id ), null, array( '%d' ) );
	}

	/**
	 * Fetch a URL row by id.
	 *
	 * @param int $url_id URL id.
	 * @return array<string,mixed>|null
	 */
	public function get_url( int $url_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->urls(), $url_id ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Fetch an occurrence row (with its url_id, post_id and raw_url) by id.
	 *
	 * The raw_url is looked up server-side rather than trusted from the client,
	 * so the fix "needle" cannot be tampered with.
	 *
	 * @param int $occurrence_id Occurrence id.
	 * @return array<string,mixed>|null
	 */
	public function get_occurrence( int $occurrence_id ): ?array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
		$row = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $this->occurrences(), $occurrence_id ),
			ARRAY_A
		);

		return $row ? $row : null;
	}

	/**
	 * Check fields kept with a dismissal, so Bring it back can put the link
	 * back exactly where it was.
	 */
	const DISMISSED_FIELDS = array( 'state', 'http_status', 'reason', 'retry_count', 'last_checked_at', 'final_url', 'moved_permanently' );

	/**
	 * Dismiss (ignore) a URL so it drops out of the report. When it is in a
	 * report view (broken, needs review, checking again, or redirected), its
	 * check fields are kept for Bring it back.
	 *
	 * @param int  $url_id URL id.
	 * @param bool $keep   Keep the check fields (false for an imported
	 *                     dismissal, which comes back the old way).
	 * @return bool Whether the dismissal was stored.
	 */
	public function dismiss_url( int $url_id, bool $keep = true ): bool {
		$fields = array(
			'state'         => 'dismissed',
			'next_check_at' => gmdate( 'Y-m-d H:i:s', time() + Checker::NEVER_SECONDS ),
		);
		$row    = $keep && Installer::column_ready( 'dismissed_state' ) ? $this->get_url( $url_id ) : null;
		if ( is_array( $row ) && self::in_report_view( $row ) ) {
			$kept = array();
			foreach ( self::DISMISSED_FIELDS as $field ) {
				$kept[ $field ] = $row[ $field ] ?? null;
			}
			$fields['dismissed_state'] = wp_json_encode( $kept );
		}
		return $this->set_state( $url_id, $fields );
	}

	/**
	 * Whether a URL row's check fields put it in one of the report's views:
	 * broken, needs review, checking again, or (a working external link
	 * whose redirects were all permanent, see redirected_where()) Redirected.
	 *
	 * @param array<string,mixed> $row URL row, or kept check fields with its link_type.
	 * @return bool
	 */
	public static function in_report_view( array $row ): bool {
		$state = (string) ( $row['state'] ?? '' );
		if ( in_array( $state, array( 'broken', 'warning', 'suspected' ), true ) ) {
			return true;
		}
		return 'ok' === $state
			&& 1 === (int) ( $row['moved_permanently'] ?? 0 )
			&& in_array( (string) ( $row['link_type'] ?? '' ), array( 'external', 'image_external' ), true );
	}

	/**
	 * Undo a dismissal: the URL goes back into the queue and is checked next.
	 *
	 * @param int $url_id URL id.
	 * @return bool Whether the restore was stored.
	 */
	public function restore_url( int $url_id ): bool {
		return $this->set_state(
			$url_id,
			array(
				'state'         => 'pending',
				'reason'        => null,
				'retry_count'   => 0,
				'next_check_at' => current_time( 'mysql', true ),
			)
		);
	}

	/**
	 * Bring a dismissed URL back with the check fields it had when it was
	 * dismissed, queued for its next background check without checking it
	 * now (so no alert is sent again) and keeping its failed-check count.
	 *
	 * @param int $url_id URL id.
	 * @return string 'restored' when the kept fields went back, 'none' when
	 *                nothing was kept (an older or imported dismissal), or
	 *                'failed' when the database refused the write.
	 */
	public function bring_back( int $url_id ): string {
		$row  = $this->get_url( $url_id );
		$kept = is_array( $row ) && isset( $row['dismissed_state'] ) ? json_decode( (string) $row['dismissed_state'], true ) : null;
		if ( ! is_array( $kept ) ) {
			return 'none';
		}
		$fields = array_intersect_key( $kept, array_flip( self::DISMISSED_FIELDS ) );
		// The kept fields come back only when they still put the link in a
		// report view and it is still checked (an exclusion rule added since
		// would hide it); otherwise it is checked again the old way.
		if ( ! self::in_report_view( $fields + array( 'link_type' => (string) ( $row['link_type'] ?? '' ) ) ) || ! Checker::allows( (string) ( $row['url'] ?? '' ) ) ) {
			return 'none';
		}

		$fields['next_check_at']   = current_time( 'mysql', true );
		$fields['dismissed_state'] = null;
		return $this->set_state( $url_id, $fields ) ? 'restored' : 'failed';
	}

	/**
	 * Bring every settled URL's next check forward to within the given window
	 * (used when the weekly re-check is switched back on, so links parked at
	 * "never" are re-checked again).
	 *
	 * @param int $within_seconds Latest acceptable next check, from now.
	 */
	public function rearm_rechecks( int $within_seconds ): void {
		global $wpdb;

		$latest = gmdate( 'Y-m-d H:i:s', time() + $within_seconds );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table bulk update.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET next_check_at = %s WHERE state NOT IN ( 'dismissed', 'excluded' ) AND ( next_check_at IS NULL OR next_check_at > %s )",
				$this->urls(),
				$latest,
				$latest
			)
		);
	}

	/**
	 * Make every link the report lists as a problem due now (Broken, Needs
	 * review, Redirected), so Scan now checks them again. Suspected links keep
	 * their schedule: their failed checks only count when they are hours apart.
	 *
	 * @return bool Whether the database took the update.
	 */
	public function rearm_report_links(): bool {
		global $wpdb;

		$now = current_time( 'mysql', true );
		// Redirected rows exist only once the column that marks them does.
		if ( Installer::column_ready( 'moved_permanently' ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table bulk update.
			$result = $wpdb->query( $wpdb->prepare( "UPDATE %i SET next_check_at = %s WHERE state IN ( 'broken', 'warning' ) OR ( state = 'ok' AND moved_permanently = 1 )", $this->urls(), $now ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table bulk update.
			$result = $wpdb->query( $wpdb->prepare( "UPDATE %i SET next_check_at = %s WHERE state IN ( 'broken', 'warning' )", $this->urls(), $now ) );
		}
		return false !== $result;
	}

	/**
	 * Drop the places recorded in posts that are no longer published or no
	 * longer exist (the scan only reads published posts, so nothing else
	 * would ever clear them), then the URLs only they referenced.
	 */
	public function clear_unpublished_occurrences(): void {
		global $wpdb;

		// $wpdb->posts is trusted.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Custom table bulk delete.
		$wpdb->query( $wpdb->prepare( "DELETE o FROM %i AS o LEFT JOIN {$wpdb->posts} AS p ON p.ID = o.post_id WHERE p.ID IS NULL OR p.post_status <> 'publish'", $this->occurrences() ) );

		$this->purge_orphan_urls();
	}

	/**
	 * A page of URL rows for an exclusion sync, in id order after a given id:
	 * the excluded ones, or the ones still checked (neither excluded nor
	 * dismissed).
	 *
	 * @param int  $after_id Last id already read.
	 * @param int  $limit    Max rows.
	 * @param bool $excluded Read the excluded rows (true) or the checked ones.
	 * @return array<int,array<string,mixed>>
	 */
	public function exclusion_review_rows( int $after_id, int $limit, bool $excluded ): array {
		global $wpdb;

		$where = $excluded ? "state = 'excluded'" : "state NOT IN ( 'dismissed', 'excluded' )";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table read; $where is one of two fixed clauses.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} AND id > %d ORDER BY id ASC LIMIT %d", $this->urls(), $after_id, $limit ), ARRAY_A );

		return $rows ? $rows : array();
	}

	/**
	 * Mark URLs excluded by a rule, as a check would (dismissed and already
	 * excluded rows are left as they are).
	 *
	 * @param array<int,int> $url_ids       URL ids.
	 * @param string         $next_check_at When the exclusion is next reviewed (UTC).
	 */
	public function mark_excluded( array $url_ids, string $next_check_at ): void {
		global $wpdb;

		$url_ids = array_values( array_filter( array_map( 'intval', $url_ids ) ) );
		if ( empty( $url_ids ) ) {
			return;
		}
		$in    = implode( ', ', array_fill( 0, count( $url_ids ), '%d' ) );
		$clear = Installer::column_ready( 'dismissed_state' ) ? ', dismissed_state = NULL' : '';
		// The IN() list is all %d placeholders and every value is bound below; $clear is fixed SQL.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "UPDATE %i SET state = 'excluded', reason = 'excluded', last_checked_at = %s, next_check_at = %s{$clear} WHERE state NOT IN ( 'dismissed', 'excluded' ) AND id IN ( {$in} )";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table bulk update; placeholders built above.
		$wpdb->query( $wpdb->prepare( $sql, array_merge( array( $this->urls(), current_time( 'mysql', true ), $next_check_at ), $url_ids ) ) );
	}

	/**
	 * Excluded URLs whose review is due (see Checker::reconsider_excluded()).
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array<string,mixed>>
	 */
	public function due_excluded( int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table read.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE state = 'excluded' AND ( next_check_at IS NULL OR next_check_at <= %s ) ORDER BY next_check_at ASC LIMIT %d",
				$this->urls(),
				current_time( 'mysql', true ),
				$limit
			),
			ARRAY_A
		);

		return $rows ? $rows : array();
	}

	/**
	 * Make every excluded URL due for review now, so a fresh scan notices an
	 * exclusion rule that has been lifted (including rows parked at "never"
	 * before excluded URLs were reviewed on the re-check cadence).
	 *
	 * @return bool False when the update failed.
	 */
	public function rearm_excluded(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table bulk update.
		return false !== $wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET next_check_at = %s WHERE state = 'excluded'",
				$this->urls(),
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * URLs due for a check (never scheduled or past next_check_at), oldest
	 * first, excluding dismissed/excluded. NULLs sort first in MySQL, so the
	 * plain ORDER BY keeps the next_check_at index usable.
	 *
	 * Hosts in $exclude_hosts are left out, so a scan whose oldest due rows
	 * all belong to one busy host can still reach the rows behind them. Stored
	 * URLs are normalized (lower-case host, no user info, no fragment), so a
	 * host is matched by its URL prefix followed by a path, port or query, or
	 * by the whole URL when nothing follows it.
	 *
	 * @param int           $limit         Max rows.
	 * @param array<string> $exclude_hosts Hosts to leave out.
	 * @return array<int,array<string,mixed>>
	 */
	public function due_urls( int $limit, array $exclude_hosts = array() ): array {
		global $wpdb;

		$where = '( next_check_at IS NULL OR next_check_at <= %s ) AND state NOT IN ( \'dismissed\', \'excluded\' )';
		$args  = array( $this->urls(), current_time( 'mysql', true ) );
		foreach ( $exclude_hosts as $host ) {
			$host = strtolower( (string) $host );
			$like = $wpdb->esc_like( $host );
			foreach ( array( 'http://', 'https://' ) as $scheme ) {
				// What can follow the host: a path, a port, a query, or nothing.
				$where .= ' AND url NOT LIKE %s AND url NOT LIKE %s AND url NOT LIKE %s AND url <> %s';
				$args[] = $scheme . $like . '/%';
				$args[] = $scheme . $like . ':%';
				$args[] = $scheme . $like . '?%';
				$args[] = $scheme . $host;
			}
		}
		$args[] = $limit;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Custom table read; $where holds only fixed SQL and placeholders, every value goes through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE {$where} ORDER BY next_check_at ASC LIMIT %d", ...$args ), ARRAY_A );

		return $rows ? $rows : array();
	}

	/**
	 * How many URLs are due for a check right now.
	 *
	 * @return int
	 */
	public function due_count(): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table count.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM %i WHERE ( next_check_at IS NULL OR next_check_at <= %s ) AND state NOT IN ( 'dismissed', 'excluded' )",
				$this->urls(),
				current_time( 'mysql', true )
			)
		);
	}

	/**
	 * Report rows joining urls + occurrences + posts.
	 *
	 * @param array<string,mixed> $filters state, link_type, search, per_page, offset.
	 * @return array<int,array<string,mixed>>
	 */
	public function report_rows( array $filters = array() ): array {
		global $wpdb;

		list( $where, $params ) = $this->report_where( $filters );

		$per_page = isset( $filters['per_page'] ) ? max( 1, (int) $filters['per_page'] ) : 50;
		$offset   = isset( $filters['offset'] ) ? max( 0, (int) $filters['offset'] ) : 0;

		$sql = 'SELECT o.id AS occurrence_id, o.post_id, o.anchor_text, o.raw_url, u.id AS url_id, u.url, u.link_type, u.state, u.http_status, u.reason, u.final_url, u.last_checked_at, p.post_title, p.post_type '
			. 'FROM %i o JOIN %i u ON u.id = o.url_id JOIN %i p ON p.ID = o.post_id '
			. 'WHERE ' . $where
			. ' ORDER BY u.state ASC, o.post_id ASC, o.id ASC LIMIT %d OFFSET %d';

		$ordered = array_merge( array( $this->occurrences(), $this->urls(), $wpdb->posts ), $params, array( $per_page, $offset ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built in report_where(); all values parameterized.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $ordered ), ARRAY_A );

		return $rows ? $rows : array();
	}

	/**
	 * The report's Redirected view: working external links and resources
	 * whose every redirect was permanent and whose final address is worth
	 * updating to (see Url_Tools::worth_updating()). Nothing until the
	 * schema that records it is in place.
	 *
	 * @return string SQL condition on the urls table aliased u.
	 */
	private static function redirected_where(): string {
		if ( ! Installer::column_ready( 'moved_permanently' ) ) {
			return '1 = 0';
		}
		return "u.state = 'ok' AND u.moved_permanently = 1 AND u.link_type IN ( 'external', 'image_external' )";
	}

	/**
	 * The WHERE clause (with %s placeholders) and its values for a report filter set.
	 *
	 * @param array<string,mixed> $filters state (a link state, or 'redirected'), link_type, search.
	 * @return array{0:string,1:array<int,string>}
	 */
	private function report_where( array $filters ): array {
		global $wpdb;

		$where  = array( 'o.dismissed = 0' );
		$params = array();

		if ( 'redirected' === ( $filters['state'] ?? '' ) ) {
			$where[] = self::redirected_where();
		} elseif ( ! empty( $filters['state'] ) ) {
			$where[]  = 'u.state = %s';
			$params[] = (string) $filters['state'];
		} else {
			$where[] = "u.state IN ( 'broken', 'warning' )";
		}
		if ( ! empty( $filters['link_type'] ) ) {
			$where[]  = 'u.link_type = %s';
			$params[] = (string) $filters['link_type'];
		}
		if ( ! empty( $filters['search'] ) ) {
			$where[]  = 'u.url LIKE %s';
			$params[] = '%' . $wpdb->esc_like( (string) $filters['search'] ) . '%';
		}

		return array( implode( ' AND ', $where ), $params );
	}

	/**
	 * Count report rows matching the given filters (for list-table pagination).
	 *
	 * @param array<string,mixed> $filters state, link_type, search.
	 * @return int
	 */
	public function report_count( array $filters = array() ): int {
		global $wpdb;

		list( $where, $params ) = $this->report_where( $filters );

		$sql     = 'SELECT COUNT(*) FROM %i o JOIN %i u ON u.id = o.url_id JOIN %i p ON p.ID = o.post_id WHERE ' . $where;
		$ordered = array_merge( array( $this->occurrences(), $this->urls(), $wpdb->posts ), $params );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built above; values parameterized.
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $ordered ) );
	}

	/**
	 * Count report rows grouped by state, for the report's filter tabs.
	 *
	 * The report lists one row per place a link appears, so a dead link used
	 * in two posts is two rows; these counts use report_rows()'s own join so
	 * each tab shows the number of rows it lists.
	 *
	 * @return array<string,int>
	 */
	public function report_state_counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.state, COUNT(*) AS n FROM %i o JOIN %i u ON u.id = o.url_id JOIN %i p ON p.ID = o.post_id WHERE o.dismissed = 0 GROUP BY u.state',
				$this->occurrences(),
				$this->urls(),
				$wpdb->posts
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['state'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Count the rows the report's Redirected view lists.
	 *
	 * @return int
	 */
	public function redirected_count(): int {
		return $this->report_count( array( 'state' => 'redirected' ) );
	}

	/**
	 * Count URLs grouped by state (for the scan progress and its hooks).
	 *
	 * A URL counts only while a post that still exists links to it through a
	 * non-dismissed occurrence. Each URL counts once however many posts use
	 * it; the report tabs count rows instead (report_state_counts()).
	 *
	 * @return array<string,int>
	 */
	public function state_counts(): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT u.state, COUNT(*) AS n FROM %i u WHERE EXISTS ( SELECT 1 FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.url_id = u.id AND o.dismissed = 0 ) GROUP BY u.state',
				$this->urls(),
				$this->occurrences(),
				$wpdb->posts
			),
			ARRAY_A
		);

		$counts = array();
		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['state'] ] = (int) $row['n'];
		}

		return $counts;
	}

	/**
	 * Start of an embed occurrence's context. Must equal
	 * Extractor::EMBED_MARKER (a unit test holds them together); repeated
	 * here so the store does not need the extractor loaded.
	 */
	const EMBED_MARKER = '[embed]';

	/**
	 * The report views, by key.
	 */
	const ADDRESS_VIEWS = array( 'attention', 'broken', 'review', 'suspected', 'redirected', 'dismissed', 'excluded' );

	/**
	 * The SQL condition (on the urls table aliased u) for a report view.
	 *
	 * @param string $view View key (see ADDRESS_VIEWS); anything else is Needs attention.
	 * @return string
	 */
	private static function view_where( string $view ): string {
		switch ( $view ) {
			case 'broken':
				return "u.state = 'broken'";
			case 'review':
				return "u.state = 'warning'";
			case 'suspected':
				return "u.state = 'suspected'";
			case 'redirected':
				return self::redirected_where();
			case 'dismissed':
				return "u.state = 'dismissed'";
			case 'excluded':
				return "u.state = 'excluded'";
			default:
				return "u.state IN ( 'broken', 'warning' )";
		}
	}

	/**
	 * Whether any of a group's occurrences is an embedded frame or media
	 * element (see Extractor::EMBED_MARKER), as SQL.
	 *
	 * @param string $alias Occurrence table alias.
	 * @return string
	 */
	private static function embed_case( string $alias ): string {
		return 'MAX( CASE WHEN LEFT( ' . $alias . '.context, ' . strlen( self::EMBED_MARKER ) . " ) = '" . self::EMBED_MARKER . "' THEN 1 ELSE 0 END )";
	}

	/**
	 * The grouped address query for a filter set, without ORDER BY or LIMIT:
	 * one row per URL with its place count (a place is one link, in one post,
	 * as written there) and whether it is an embed.
	 *
	 * @param array<string,mixed> $filters view, q, type.
	 * @return array{0:string,1:array<int,mixed>} SQL with placeholders, and its values.
	 */
	private function address_query( array $filters ): array {
		global $wpdb;

		$view = (string) ( $filters['view'] ?? 'attention' );
		$type = (string) ( $filters['type'] ?? 'all' );
		$q    = trim( (string) ( $filters['q'] ?? '' ) );

		$sql    = 'SELECT o.url_id, COUNT( DISTINCT o.post_id, o.raw_url ) AS places, ' . self::embed_case( 'o' ) . ' AS is_embed, MIN( u.url ) AS sort_url, MAX( u.created_at ) AS sort_created, MAX( u.last_checked_at ) AS sort_checked, '
			. "MIN( CASE u.state WHEN 'broken' THEN 0 WHEN 'warning' THEN 1 WHEN 'suspected' THEN 2 WHEN 'ok' THEN 3 WHEN 'dismissed' THEN 4 WHEN 'excluded' THEN 5 ELSE 6 END ) AS sort_severity, MIN( COALESCE( u.reason, u.final_url, '' ) ) AS sort_reason "
			. 'FROM %i o JOIN %i u ON u.id = o.url_id JOIN %i p ON p.ID = o.post_id '
			. 'WHERE o.dismissed = 0 AND ' . self::view_where( $view );
		$params = array( $this->occurrences(), $this->urls(), $wpdb->posts );

		// Embeds are the addresses with any embed place, whatever else they
		// are; links and images are the rest.
		if ( 'link' === $type ) {
			$sql .= " AND u.link_type IN ( 'internal', 'external' )";
		} elseif ( 'image' === $type ) {
			$sql .= " AND u.link_type IN ( 'image_internal', 'image_external' )";
		}

		if ( '' !== $q ) {
			$like     = '%' . $wpdb->esc_like( $q ) . '%';
			$sql     .= ' AND ( u.url LIKE %s OR EXISTS ( SELECT 1 FROM %i os JOIN %i ps ON ps.ID = os.post_id WHERE os.url_id = u.id AND os.dismissed = 0 AND ps.post_title LIKE %s ) )';
			$params[] = $like;
			$params[] = $this->occurrences();
			$params[] = $wpdb->posts;
			$params[] = $like;
		}

		$sql .= ' GROUP BY o.url_id';
		if ( 'link' === $type || 'image' === $type ) {
			$sql .= ' HAVING is_embed = 0';
		} elseif ( 'embed' === $type ) {
			$sql .= ' HAVING is_embed = 1';
		}

		return array( $sql, $params );
	}

	/**
	 * One page of report addresses: each URL once, with its place count.
	 *
	 * @param array<string,mixed> $filters view, q, type, sort (used|newest|az), per_page, offset.
	 * @return array<int,array<string,mixed>> URL rows (every urls column) plus places and is_embed, in order.
	 */
	public function address_rows( array $filters ): array {
		global $wpdb;

		list( $sql, $params ) = $this->address_query( $filters );

		$sql     .= ' ORDER BY ' . self::address_order( (string) ( $filters['sort'] ?? 'used' ), (string) ( $filters['dir'] ?? '' ) );
		$sql     .= ' LIMIT %d OFFSET %d';
		$params[] = isset( $filters['per_page'] ) ? max( 1, (int) $filters['per_page'] ) : 25;
		$params[] = isset( $filters['offset'] ) ? max( 0, (int) $filters['offset'] ) : 0;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built in address_query(); every value is a placeholder.
		$groups = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );
		if ( ! is_array( $groups ) || empty( $groups ) ) {
			return array();
		}

		$rows = $this->urls_by_ids( array_map( static fn( $g ) => (int) $g['url_id'], $groups ) );
		$out  = array();
		foreach ( $groups as $group ) {
			$id = (int) $group['url_id'];
			if ( ! isset( $rows[ $id ] ) ) {
				continue;
			}
			$out[] = $rows[ $id ] + array(
				'places'   => (int) $group['places'],
				'is_embed' => (int) $group['is_embed'],
			);
		}
		return $out;
	}

	/**
	 * Sort keys for the report list and the direction each takes when none
	 * is given.
	 */
	const ADDRESS_SORTS = array(
		'used'    => 'desc',
		'newest'  => 'desc',
		'az'      => 'asc',
		'checked' => 'desc',
		'problem' => 'asc',
	);

	/**
	 * The ORDER BY for a sort key and direction (both allowlisted here), with
	 * the address then the id as a stable tiebreak. Links never checked come
	 * last whichever way Last checked is sorted.
	 *
	 * @param string $sort Sort key (see ADDRESS_SORTS).
	 * @param string $dir  asc or desc ('' for the key's default).
	 * @return string
	 */
	private static function address_order( string $sort, string $dir ): string {
		if ( ! isset( self::ADDRESS_SORTS[ $sort ] ) ) {
			$sort = 'used';
		}
		$dir  = in_array( $dir, array( 'asc', 'desc' ), true ) ? $dir : self::ADDRESS_SORTS[ $sort ];
		$way  = 'desc' === $dir ? 'DESC' : 'ASC';
		$tail = 'sort_url ASC, o.url_id ASC';
		switch ( $sort ) {
			case 'newest':
				return 'sort_created ' . $way . ', ' . $tail;
			case 'az':
				return 'sort_url ' . $way . ', o.url_id ' . $way;
			case 'checked':
				return 'MAX( u.last_checked_at ) IS NULL ASC, sort_checked ' . $way . ', ' . $tail;
			case 'problem':
				return 'sort_severity ' . $way . ', sort_reason ' . $way . ', ' . $tail;
			default:
				return 'places ' . $way . ', ' . $tail;
		}
	}

	/**
	 * How many addresses, and places in them, a filter set matches.
	 *
	 * @param array<string,mixed> $filters view, q, type.
	 * @return array{addresses:int,places:int}
	 */
	public function address_totals( array $filters ): array {
		global $wpdb;

		list( $sql, $params ) = $this->address_query( $filters );

		$sql = 'SELECT COUNT(*) AS addresses, COALESCE( SUM( t.places ), 0 ) AS places FROM ( ' . $sql . ' ) t';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Built in address_query(); every value is a placeholder.
		$row = $wpdb->get_row( $wpdb->prepare( $sql, $params ), ARRAY_A );

		return array(
			'addresses' => is_array( $row ) ? (int) ( $row['addresses'] ?? 0 ) : 0,
			'places'    => is_array( $row ) ? (int) ( $row['places'] ?? 0 ) : 0,
		);
	}

	/**
	 * Addresses per report view, counting each URL once whatever number of
	 * places it appears in, and only while a post still links to it.
	 *
	 * @return array<string,int> View key => addresses.
	 */
	public function address_counts(): array {
		global $wpdb;

		$sql = 'SELECT u.state, COUNT(*) AS n, SUM( CASE WHEN ' . self::redirected_where() . ' THEN 1 ELSE 0 END ) AS moved FROM %i u WHERE EXISTS ( SELECT 1 FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.url_id = u.id AND o.dismissed = 0 ) GROUP BY u.state';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The CASE condition is a fixed string; tables are placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $this->urls(), $this->occurrences(), $wpdb->posts ), ARRAY_A );

		$by_state = array();
		$moved    = 0;
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$by_state[ (string) ( $row['state'] ?? '' ) ] = (int) ( $row['n'] ?? 0 );
			$moved                                       += (int) ( $row['moved'] ?? 0 );
		}

		return array(
			'attention'  => ( $by_state['broken'] ?? 0 ) + ( $by_state['warning'] ?? 0 ),
			'broken'     => $by_state['broken'] ?? 0,
			'review'     => $by_state['warning'] ?? 0,
			'suspected'  => $by_state['suspected'] ?? 0,
			'redirected' => $moved,
			'dismissed'  => $by_state['dismissed'] ?? 0,
			'excluded'   => $by_state['excluded'] ?? 0,
		);
	}

	/**
	 * One address as the report lists it (whatever its state), or null when
	 * no post links to it any more.
	 *
	 * @param int $url_id URL id.
	 * @return array<string,mixed>|null URL row plus places and is_embed.
	 */
	public function address_row( int $url_id ): ?array {
		global $wpdb;

		$sql = 'SELECT COUNT( DISTINCT o.post_id, o.raw_url ) AS places, ' . self::embed_case( 'o' ) . ' AS is_embed FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.url_id = %d AND o.dismissed = 0';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The CASE condition is a fixed string; every value is a placeholder.
		$group  = $wpdb->get_row( $wpdb->prepare( $sql, $this->occurrences(), $wpdb->posts, $url_id ), ARRAY_A );
		$places = is_array( $group ) ? (int) ( $group['places'] ?? 0 ) : 0;
		if ( $places < 1 ) {
			return null;
		}
		$row = $this->get_url( $url_id );
		if ( null === $row ) {
			return null;
		}
		return $row + array(
			'places'   => $places,
			'is_embed' => (int) ( $group['is_embed'] ?? 0 ),
		);
	}

	/**
	 * The places a URL appears: one per post and link as written there (the
	 * same link twice in one post is one place, since a fix changes both).
	 *
	 * @param int $url_id URL id.
	 * @param int $limit  Most places returned.
	 * @return array<int,array<string,mixed>> occurrence_id, post_id, raw_url, anchor_text, is_embed, post_title, post_type, post_status.
	 */
	public function url_places( int $url_id, int $limit = 500 ): array {
		global $wpdb;

		$sql = 'SELECT MIN( o.id ) AS occurrence_id, o.post_id, o.raw_url, MIN( o.anchor_text ) AS anchor_text, ' . self::embed_case( 'o' ) . ' AS is_embed, MIN( p.post_title ) AS post_title, MIN( p.post_type ) AS post_type, MIN( p.post_status ) AS post_status FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.url_id = %d AND o.dismissed = 0 GROUP BY o.post_id, o.raw_url ORDER BY occurrence_id ASC LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The CASE condition is a fixed string; every value is a placeholder.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $this->occurrences(), $wpdb->posts, $url_id, max( 1, $limit ) ), ARRAY_A );

		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * How many places a URL appears (see url_places()).
	 *
	 * @param int $url_id URL id.
	 * @return int
	 */
	public function url_places_count( int $url_id ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table aggregate.
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT( DISTINCT o.post_id, o.raw_url ) FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.url_id = %d AND o.dismissed = 0',
				$this->occurrences(),
				$wpdb->posts,
				$url_id
			)
		);
	}

	/**
	 * The one post each of these URLs appears in (for addresses with a
	 * single place, listed by that post's name).
	 *
	 * @param array<int,int> $url_ids URL ids.
	 * @return array<int,array<string,mixed>> By URL id: post_id, post_title, post_type.
	 */
	public function single_places( array $url_ids ): array {
		global $wpdb;

		$url_ids = array_values( array_unique( array_filter( array_map( 'intval', $url_ids ) ) ) );
		if ( empty( $url_ids ) ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $url_ids ), '%d' ) );

		// The IN() list is all %d placeholders and every value is bound.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "SELECT o.url_id, MIN( o.post_id ) AS post_id, MIN( p.post_title ) AS post_title, MIN( p.post_type ) AS post_type FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.dismissed = 0 AND o.url_id IN ( {$in} ) GROUP BY o.url_id";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $this->occurrences(), $wpdb->posts ), $url_ids ) ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['url_id'] ] = $row;
			}
		}
		return $out;
	}

	/**
	 * URL rows by id.
	 *
	 * @param array<int,int> $url_ids URL ids.
	 * @return array<int,array<string,mixed>> By id.
	 */
	private function urls_by_ids( array $url_ids ): array {
		global $wpdb;

		$url_ids = array_values( array_unique( array_filter( array_map( 'intval', $url_ids ) ) ) );
		if ( empty( $url_ids ) ) {
			return array();
		}
		$in = implode( ', ', array_fill( 0, count( $url_ids ), '%d' ) );

		// The IN() list is all %d placeholders and every value is bound.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "SELECT * FROM %i WHERE id IN ( {$in} )";

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, array_merge( array( $this->urls() ), $url_ids ) ), ARRAY_A );

		$out = array();
		foreach ( (array) $rows as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['id'] ] = $row;
			}
		}
		return $out;
	}

	/**
	 * Whether a scan has read a link on this site that the report can list:
	 * one recorded in a post that still exists. URLs that only came from the
	 * Broken Link Checker import have no such place and do not count.
	 *
	 * @return bool
	 */
	public function has_urls(): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table existence check.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SELECT o.id FROM %i o JOIN %i p ON p.ID = o.post_id WHERE o.dismissed = 0 LIMIT 1', $this->occurrences(), $wpdb->posts ) );
	}

	/**
	 * The id of a stored (normalized) URL, or 0.
	 *
	 * @param string $normalized Normalized URL.
	 * @return int
	 */
	public function id_for_url( string $normalized ): int {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Custom table lookup by unique hash.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE url_hash = %s', $this->urls(), Url_Tools::hash( $normalized ) ) );
	}
}
