<?php
/**
 * Database schema installer.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Creates and upgrades the plugin's tables.
 *
 * Two tables: a deduplicated `urls` table (one row per unique URL, so a URL used
 * by many posts is checked once) and an `occurrences` table linking URLs to the
 * posts that contain them.
 */
class Installer {

	/**
	 * Schema version. Bump when the table structure changes, or when stored
	 * rows must be read again from the content (the bump rewinds the reader):
	 * 5 records embedded frames and media with a marker (1.4.0); 6 adds
	 * dismissed_state and reads embed blocks (1.4.1).
	 */
	const DB_VERSION = '6';

	/**
	 * Columns added after the first schema, with the schema version that
	 * added each: install() confirms every one exists before it stores the
	 * version, and column_ready() gates each feature on its own column.
	 */
	const ADDED_COLUMNS = array(
		'moved_permanently' => 4,
		'dismissed_state'   => 6,
	);

	/**
	 * Option holding the installed schema version.
	 */
	const VERSION_OPTION = 'dragonbrokenlinks_db_version';

	/**
	 * Set once excluded URLs parked by older versions have been re-armed.
	 */
	const EXCLUDED_REARM_OPTION = 'dragonbrokenlinks_excluded_rearmed';

	/**
	 * Schema version whose extraction-cursor rewind has run. Kept apart from
	 * VERSION_OPTION so a request that stored the version but failed before
	 * the rewind still rewinds on a later request.
	 */
	const REWOUND_OPTION = 'dragonbrokenlinks_cursor_rewound';

	/**
	 * The scanner's extraction cursor (Scanner::CURSOR_OPTION). Named here so
	 * the upgrade does not need the Scanner class loaded.
	 */
	const CURSOR_OPTION = 'dragonbrokenlinks_scan_cursor';

	/**
	 * When the last scan finished (Scanner::LAST_SCAN_OPTION), named here for
	 * the same reason.
	 */
	const LAST_SCAN_OPTION = 'dragonbrokenlinks_last_scan_finished';

	/**
	 * Fully-qualified name of the urls table.
	 *
	 * @param string $prefix The `$wpdb->prefix`.
	 * @return string
	 */
	public static function urls_table_name( string $prefix ): string {
		return $prefix . 'dragonbrokenlinks_urls';
	}

	/**
	 * Fully-qualified name of the occurrences table.
	 *
	 * @param string $prefix The `$wpdb->prefix`.
	 * @return string
	 */
	public static function occurrences_table_name( string $prefix ): string {
		return $prefix . 'dragonbrokenlinks_occurrences';
	}

	/**
	 * The CREATE TABLE statements, as an array [urls_sql, occurrences_sql].
	 *
	 * Kept pure (takes the prefix and charset, touches no globals) so the schema
	 * can be asserted in unit tests without a database.
	 *
	 * @param string $prefix          The `$wpdb->prefix`.
	 * @param string $charset_collate The `$wpdb->get_charset_collate()` clause.
	 * @return array<int,string>
	 */
	public static function schema_sql( string $prefix, string $charset_collate = '' ): array {
		$urls        = self::urls_table_name( $prefix );
		$occurrences = self::occurrences_table_name( $prefix );

		$urls_sql = "CREATE TABLE {$urls} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url_hash CHAR(64) NOT NULL,
			url TEXT NOT NULL,
			link_type VARCHAR(16) NOT NULL DEFAULT 'external',
			state VARCHAR(16) NOT NULL DEFAULT 'pending',
			http_status SMALLINT UNSIGNED NULL,
			final_url TEXT NULL,
			moved_permanently TINYINT UNSIGNED NOT NULL DEFAULT 0,
			dismissed_state TEXT NULL,
			reason VARCHAR(40) NULL,
			retry_count TINYINT UNSIGNED NOT NULL DEFAULT 0,
			last_checked_at DATETIME NULL,
			next_check_at DATETIME NULL,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY url_hash (url_hash),
			KEY state (state),
			KEY next_check_at (next_check_at)
		) {$charset_collate};";

		$occurrences_sql = "CREATE TABLE {$occurrences} (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
			url_id BIGINT UNSIGNED NOT NULL,
			post_id BIGINT UNSIGNED NOT NULL,
			anchor_text TEXT NULL,
			context TEXT NULL,
			raw_url TEXT NOT NULL,
			dismissed TINYINT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME NOT NULL,
			PRIMARY KEY  (id),
			KEY url_id (url_id),
			KEY post_id (post_id)
		) {$charset_collate};";

		return array( $urls_sql, $occurrences_sql );
	}

	/**
	 * Create or upgrade the tables via dbDelta. The schema version is stored
	 * only once both tables and every added column are confirmed to exist
	 * (one retry in the same request), so a failed create or ALTER is
	 * attempted again on the next request.
	 *
	 * @return bool Whether the schema is complete.
	 */
	public static function install(): bool {
		global $wpdb;

		for ( $attempt = 0; $attempt < 2; $attempt++ ) {
			foreach ( self::schema_sql( $wpdb->prefix, $wpdb->get_charset_collate() ) as $sql ) {
				if ( ! function_exists( 'dbDelta' ) ) {
					require_once ABSPATH . 'wp-admin/includes/upgrade.php';
				}
				dbDelta( $sql );
			}
			if ( self::tables_exist() && self::columns_exist() ) {
				update_option( self::VERSION_OPTION, self::DB_VERSION, false );
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether both plugin tables exist on the current site.
	 *
	 * @return bool
	 */
	public static function tables_exist(): bool {
		global $wpdb;

		foreach ( array( self::urls_table_name( $wpdb->prefix ), self::occurrences_table_name( $wpdb->prefix ) ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check right after dbDelta; must not be cached.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
			if ( $found !== $table ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether every column added after the first schema exists on the urls
	 * table (dbDelta reports nothing when an ALTER fails).
	 *
	 * @return bool
	 */
	public static function columns_exist(): bool {
		global $wpdb;

		foreach ( array_keys( self::ADDED_COLUMNS ) as $column ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check right after dbDelta; must not be cached.
			$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', self::urls_table_name( $wpdb->prefix ), $wpdb->esc_like( $column ) ) );
			if ( $found !== $column ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the stored schema is the one this code writes. Until it is,
	 * columns added since are left out of writes and queries, so a failed
	 * upgrade cannot make every check fail to save.
	 *
	 * @return bool
	 */
	public static function schema_current(): bool {
		return self::DB_VERSION === (string) get_option( self::VERSION_OPTION );
	}

	/**
	 * Whether a column added after the first schema is in place: the stored
	 * schema is at least the version that added it (install() stores a
	 * version only once its columns exist). Each feature is gated on its own
	 * column, so a later ALTER that fails switches off only what needs it.
	 *
	 * @param string $column Column name (a key of ADDED_COLUMNS).
	 * @return bool
	 */
	public static function column_ready( string $column ): bool {
		if ( ! isset( self::ADDED_COLUMNS[ $column ] ) ) {
			return false;
		}
		$stored = (string) get_option( self::VERSION_OPTION );
		return ctype_digit( $stored ) && (int) $stored >= self::ADDED_COLUMNS[ $column ];
	}

	/**
	 * Run install() when the stored schema version is behind the code, and
	 * rewind the extraction cursor so content that an older version did not
	 * scan (every public post type since 1.1.3; menus and site editor
	 * templates since 1.3.0) is read on the next pass.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( self::VERSION_OPTION ) !== self::DB_VERSION ) {
			self::install();
		}
		if ( get_option( self::REWOUND_OPTION ) !== self::DB_VERSION ) {
			self::remember_last_scan();
			delete_option( self::CURSOR_OPTION );
			update_option( self::REWOUND_OPTION, self::DB_VERSION, false );
		}
	}

	/**
	 * A site upgraded from a version that did not record when its scans
	 * finished, and that has scanned (it has URL rows), gets the time of its
	 * latest check as its last scan, so the report does not mistake the
	 * rewound reader for a site that was never scanned.
	 */
	private static function remember_last_scan(): void {
		global $wpdb;

		if ( (int) get_option( self::LAST_SCAN_OPTION, 0 ) > 0 || ! self::tables_exist() ) {
			return;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade read.
		$latest = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX( last_checked_at ) FROM %i', self::urls_table_name( $wpdb->prefix ) ) );
		if ( ! is_string( $latest ) || '' === $latest ) {
			return;
		}
		$time = strtotime( $latest . ' UTC' );
		if ( false !== $time && $time > 0 ) {
			update_option( self::LAST_SCAN_OPTION, min( $time, time() ), false );
		}
	}

	/**
	 * One-time re-arm of excluded URLs. Earlier versions parked them a
	 * hundred years out, so without this they would only be reviewed after a
	 * manual "Scan now". Retried on a later request if the update fails.
	 *
	 * @param Url_Store $store URL store.
	 */
	public static function maybe_rearm_excluded( Url_Store $store ): void {
		if ( get_option( self::EXCLUDED_REARM_OPTION ) ) {
			return;
		}
		if ( $store->rearm_excluded() ) {
			update_option( self::EXCLUDED_REARM_OPTION, 1, true );
		}
	}
}
