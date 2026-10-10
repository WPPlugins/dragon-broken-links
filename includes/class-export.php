<?php
/**
 * CSV export of the current findings.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Streams the report's "Needs attention" rows (broken and needs-review links,
 * one row per place a link is used) as a CSV download.
 */
class Export {

	/**
	 * The admin-post action and its nonce action.
	 */
	const ACTION = 'dragonbrokenlinks_export_csv';

	/**
	 * Store (injected for tests).
	 *
	 * @var Url_Store|null
	 */
	private ?Url_Store $store;

	/**
	 * Constructor.
	 *
	 * @param Url_Store|null $store Store.
	 */
	public function __construct( ?Url_Store $store = null ) {
		$this->store = $store;
	}

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'admin_post_' . self::ACTION, array( $this, 'download' ) );
	}

	/**
	 * The download link, nonce included.
	 *
	 * @return string
	 */
	public static function url(): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=' . self::ACTION ), self::ACTION );
	}

	/**
	 * Send the CSV.
	 */
	public function download(): void {
		check_admin_referer( self::ACTION );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dragon-broken-links' ), '', array( 'response' => 403 ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=broken-links-' . wp_date( 'Y-m-d' ) . '.csv' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming the CSV to the response; WP_Filesystem cannot write to php://output.
		$out = fopen( 'php://output', 'w' );
		if ( false === $out ) {
			exit;
		}
		$this->write( $out );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- See above.
		fclose( $out );
		exit;
	}

	/**
	 * Write the header row and every finding to a stream, one page of the
	 * report at a time.
	 *
	 * @param resource $out Writable stream.
	 * @return int Rows written, not counting the header.
	 */
	public function write( $out ): int {
		$store = $this->store ?? new Url_Store();

		// An empty escape character keeps a backslash before a quote inside its
		// cell: the quote is doubled, as RFC 4180 readers expect.
		fputcsv( $out, self::header(), ',', '"', '' );

		$written = 0;
		for ( $offset = 0; $offset < Bulk::MAX_ROWS; $offset += Bulk::PAGE ) {
			$chunk = $store->report_rows(
				array(
					'per_page' => Bulk::PAGE,
					'offset'   => $offset,
				)
			);
			foreach ( $chunk as $row ) {
				fputcsv( $out, self::row( $row ), ',', '"', '' );
				++$written;
			}
			if ( count( $chunk ) < Bulk::PAGE ) {
				break;
			}
		}
		return $written;
	}

	/**
	 * The header row.
	 *
	 * @return array<int,string>
	 */
	public static function header(): array {
		return array(
			__( 'URL', 'dragon-broken-links' ),
			__( 'State', 'dragon-broken-links' ),
			__( 'Status', 'dragon-broken-links' ),
			__( 'Type', 'dragon-broken-links' ),
			__( 'Found in', 'dragon-broken-links' ),
			__( 'Post ID', 'dragon-broken-links' ),
			__( 'Last checked (UTC)', 'dragon-broken-links' ),
		);
	}

	/**
	 * One report row as CSV cells, labels translated and every text cell
	 * guarded against spreadsheet formulas.
	 *
	 * @param array<string,mixed> $row Report row.
	 * @return array<int,string>
	 */
	public static function row( array $row ): array {
		$state = (string) ( $row['state'] ?? '' );
		$type  = (string) ( $row['link_type'] ?? '' );
		return array(
			self::cell( (string) ( $row['url'] ?? '' ) ),
			self::cell( Labels::states()[ $state ] ?? $state ),
			self::cell( Labels::reason( $row ) ),
			self::cell( Labels::types()[ $type ] ?? $type ),
			self::cell( (string) ( $row['post_title'] ?? '' ) ),
			(string) (int) ( $row['post_id'] ?? 0 ),
			self::cell( (string) ( $row['last_checked_at'] ?? '' ) ),
		);
	}

	/**
	 * Neutralise spreadsheet formula injection: a cell a spreadsheet would
	 * read as a formula (leading =, +, -, @, tab or carriage return) gets a
	 * leading quote.
	 *
	 * @param string $value Cell value.
	 * @return string
	 */
	public static function cell( string $value ): string {
		if ( '' !== $value && 1 === preg_match( "/^[=+\\-@\t\r]/", $value ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
