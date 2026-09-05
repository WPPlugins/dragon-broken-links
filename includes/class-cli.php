<?php
/**
 * WP-CLI commands.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * `wp dragon-broken-links` commands. On low-traffic sites where WP-Cron does not
 * fire, this is the reliable way to drive a scan to completion.
 */
class CLI {

	/**
	 * Register the command.
	 */
	public static function register(): void {
		\WP_CLI::add_command( 'dragon-broken-links', self::class );
	}

	/**
	 * Scan all content and check every link to completion.
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-broken-links scan
	 *
	 * ## OPTIONS
	 *
	 * [--fresh]
	 * : Re-read every post even if a scan is already in progress.
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function scan( $args, $assoc_args ): void {
		unset( $args );

		$scanner = new Scanner();
		if ( ! empty( $assoc_args['fresh'] ) ) {
			$scanner->reset_extraction();
		} else {
			$scanner->begin();
		}
		$progress = array();
		$guard    = 0;

		do {
			$progress = $scanner->tick( 'cli' );
			if ( ! empty( $progress['locked'] ) ) {
				\WP_CLI::log( 'Another scan is running (Scan now or cron); waiting…' );
				sleep( 5 );
				++$guard;
				continue;
			}
			\WP_CLI::log(
				sprintf(
					'scanned %d/%d posts · %d broken · %d need review · %d due',
					(int) $progress['posts_scanned'],
					(int) $progress['posts_total'],
					(int) $progress['broken'],
					(int) $progress['warning'],
					(int) $progress['due']
				)
			);
			++$guard;
		} while ( empty( $progress['done'] ) && $guard < 100000 );

		\WP_CLI::success(
			sprintf(
				'Done. %d broken, %d need review.',
				(int) $progress['broken'],
				(int) $progress['warning']
			)
		);
	}

	/**
	 * List broken and needs-review links.
	 *
	 * ## OPTIONS
	 *
	 * [--status=<status>]
	 * : Filter by state (broken, warning, suspected).
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-broken-links list --status=broken
	 *
	 * @param array<int,string>    $args       Positional args (unused).
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function list( $args, $assoc_args ): void {
		unset( $args );

		$rows = ( new Url_Store() )->report_rows(
			array(
				'state'    => isset( $assoc_args['status'] ) ? sanitize_key( $assoc_args['status'] ) : '',
				'per_page' => 500,
			)
		);

		if ( empty( $rows ) ) {
			\WP_CLI::success( 'No broken links found.' );
			return;
		}

		$items = array();
		foreach ( $rows as $row ) {
			$items[] = array(
				'state'  => $row['state'],
				'status' => $row['http_status'] ? $row['http_status'] : $row['reason'],
				'type'   => $row['link_type'],
				'url'    => $row['url'],
				'post'   => $row['post_title'],
			);
		}

		\WP_CLI\Utils\format_items( 'table', $items, array( 'state', 'status', 'type', 'url', 'post' ) );
	}

	/**
	 * Re-check a single URL by its id.
	 *
	 * ## OPTIONS
	 *
	 * <url_id>
	 * : The URL row id (from the report).
	 *
	 * ## EXAMPLES
	 *
	 *     wp dragon-broken-links recheck 42
	 *
	 * @param array<int,string>    $args       Positional args: url id.
	 * @param array<string,string> $assoc_args Flags (unused).
	 */
	public function recheck( $args, $assoc_args ): void {
		unset( $assoc_args );

		$url_id = isset( $args[0] ) ? absint( $args[0] ) : 0;
		$store  = new Url_Store();
		$row    = $store->get_url( $url_id );
		if ( null === $row ) {
			\WP_CLI::error( 'URL not found.' );
		}

		( new Checker( $store ) )->check_url_row( $row );
		$after = $store->get_url( $url_id );

		\WP_CLI::success( sprintf( 'State: %s (%s)', $after['state'], (string) ( $after['http_status'] ? $after['http_status'] : $after['reason'] ) ) );
	}
}
