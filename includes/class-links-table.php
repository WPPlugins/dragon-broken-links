<?php
/**
 * The broken-links report list table.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( '\WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Lists broken and warning links with per-row fix actions.
 */
class Links_Table extends \WP_List_Table {

	/**
	 * Constructor.
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'link',
				'plural'   => 'links',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string,string>
	 */
	public function get_columns(): array {
		return array(
			'url'          => __( 'URL', 'dragon-broken-links' ),
			'status'       => __( 'Status', 'dragon-broken-links' ),
			'type'         => __( 'Type', 'dragon-broken-links' ),
			'location'     => __( 'Found in', 'dragon-broken-links' ),
			'last_checked' => __( 'Last checked', 'dragon-broken-links' ),
		);
	}

	/**
	 * Whether a scan has ever run on this site (drives the empty-state copy).
	 *
	 * @var bool
	 */
	private bool $has_scanned = false;

	/**
	 * Human labels for the check reason codes.
	 *
	 * @return array<string,string>
	 */
	public static function reason_labels(): array {
		return array(
			'dns_fail'           => __( 'Domain not found', 'dragon-broken-links' ),
			'connect_fail'       => __( 'Could not connect', 'dragon-broken-links' ),
			'timeout'            => __( 'Timed out', 'dragon-broken-links' ),
			'blocked'            => __( 'Private address, not checked', 'dragon-broken-links' ),
			'unsupported_host'   => __( 'IPv6-only or international domain, not checked', 'dragon-broken-links' ),
			'too_many_redirects' => __( 'Redirect loop', 'dragon-broken-links' ),
			'target_missing'     => __( 'Page is trashed, draft or deleted', 'dragon-broken-links' ),
			'not_found'          => __( 'No page with this address', 'dragon-broken-links' ),
			'file_missing'       => __( 'File missing from uploads', 'dragon-broken-links' ),
			'excluded'           => __( 'Excluded by a rule', 'dragon-broken-links' ),
			'redirected'         => __( 'Redirected', 'dragon-broken-links' ),
			'unknown'            => __( 'No response', 'dragon-broken-links' ),
		);
	}

	/**
	 * Human label for a row's reason code / HTTP status.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public static function reason_label( array $item ): string {
		$reason = (string) ( $item['reason'] ?? '' );
		$status = (int) ( $item['http_status'] ?? 0 );
		if ( $status > 0 ) {
			$desc = get_status_header_desc( $status );
			return '' !== $desc ? $status . ' ' . $desc : (string) $status;
		}
		if ( '' === $reason ) {
			return '';
		}
		return self::reason_labels()[ $reason ] ?? $reason;
	}

	/**
	 * Prepare the items with filters + pagination.
	 */
	public function prepare_items(): void {
		$store    = new Url_Store();
		$per_page = 50;
		$paged    = max( 1, (int) $this->get_pagenum() );

		$filters = array(
			'state'     => isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
			'link_type' => isset( $_GET['link_type'] ) ? sanitize_key( wp_unslash( $_GET['link_type'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list filter.
			'search'    => isset( $_REQUEST['s'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['s'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list search.
			'per_page'  => $per_page,
			'offset'    => ( $paged - 1 ) * $per_page,
		);

		$total = $store->report_count( $filters );

		$this->has_scanned     = (int) get_option( Scanner::CURSOR_OPTION, 0 ) > 0;
		$this->items           = $store->report_rows( $filters );
		$this->_column_headers = array( $this->get_columns(), array(), array() );

		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/**
	 * URL column with row actions.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_url( $item ): string {
		$url_id = (int) $item['url_id'];
		$occ_id = (int) $item['occurrence_id'];

		$out = '<strong><a href="' . esc_url( $item['url'] ) . '" target="_blank" rel="noopener noreferrer nofollow">'
			. esc_html( $item['url'] ) . '</a></strong>';

		if ( 'dismissed' === (string) $item['state'] ) {
			$actions = array(
				'restore' => $this->action_link( 'restore', __( 'Restore', 'dragon-broken-links' ), array( 'url-id' => $url_id ) ),
			);
			return $out . $this->row_actions( $actions );
		}

		$actions = array(
			'recheck' => $this->action_link( 'recheck', __( 'Re-check', 'dragon-broken-links' ), array( 'url-id' => $url_id ) ),
			'edit'    => $this->action_link(
				'edit',
				__( 'Edit URL', 'dragon-broken-links' ),
				array(
					'occurrence-id' => $occ_id,
					'url'           => (string) $item['url'],
				)
			),
			'remove'  => $this->action_link( 'remove', __( 'Remove link', 'dragon-broken-links' ), array( 'occurrence-id' => $occ_id ) ),
			'dismiss' => $this->action_link( 'dismiss', __( 'Dismiss everywhere', 'dragon-broken-links' ), array( 'url-id' => $url_id ) ),
		);

		$internal = in_array( $item['link_type'], array( 'internal', 'image_internal' ), true );
		if ( $internal && Redirect_Bridge::available() ) {
			$actions['create_redirect'] = $this->action_link(
				'create_redirect',
				__( 'Create redirect', 'dragon-broken-links' ),
				array(
					'url-id' => $url_id,
					'url'    => (string) $item['url'],
				)
			);
		}

		return $out . $this->row_actions( $actions );
	}

	/**
	 * Build a data-attributed action link handled by admin.js.
	 *
	 * @param string               $action Action slug.
	 * @param string               $label  Link label.
	 * @param array<string,mixed>  $data   data-* attributes.
	 * @return string
	 */
	private function action_link( string $action, string $label, array $data ): string {
		$attrs = 'data-dragonbrokenlinks-action="' . esc_attr( $action ) . '"';
		foreach ( $data as $key => $value ) {
			$attrs .= ' data-' . esc_attr( $key ) . '="' . esc_attr( (string) $value ) . '"';
		}
		return '<a href="#" ' . $attrs . '>' . esc_html( $label ) . '</a>';
	}

	/**
	 * Status column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_status( $item ): string {
		$state  = (string) $item['state'];
		$labels = array(
			'broken'    => __( 'Broken', 'dragon-broken-links' ),
			'warning'   => __( 'Needs review', 'dragon-broken-links' ),
			'suspected' => __( 'Suspected', 'dragon-broken-links' ),
			'dismissed' => __( 'Dismissed', 'dragon-broken-links' ),
			'pending'   => __( 'Not checked yet', 'dragon-broken-links' ),
			'ok'        => __( 'OK', 'dragon-broken-links' ),
		);
		$label  = $labels[ $state ] ?? __( 'Unknown', 'dragon-broken-links' );

		$badge  = '<span class="dragon-pill dragon-pill--' . esc_attr( $state ) . '">' . esc_html( $label ) . '</span>';
		$reason = self::reason_label( $item );
		if ( '' !== $reason ) {
			$badge .= ' <span class="dragon-pill dragon-pill--code">' . esc_html( $reason ) . '</span>';
		}
		return $badge;
	}

	/**
	 * Type column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_type( $item ): string {
		$labels = array(
			'internal'       => __( 'Internal link', 'dragon-broken-links' ),
			'external'       => __( 'External link', 'dragon-broken-links' ),
			'image_internal' => __( 'Internal image', 'dragon-broken-links' ),
			'image_external' => __( 'External image', 'dragon-broken-links' ),
		);
		return esc_html( $labels[ (string) $item['link_type'] ] ?? (string) $item['link_type'] );
	}

	/**
	 * Location column: the post the link was found in.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_location( $item ): string {
		$post_id = (int) $item['post_id'];
		$title   = '' !== (string) $item['post_title'] ? (string) $item['post_title'] : __( '(no title)', 'dragon-broken-links' );
		$edit    = get_edit_post_link( $post_id );

		$name = $edit
			? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>'
			: esc_html( $title );

		$anchor = '';
		if ( '' !== (string) $item['anchor_text'] ) {
			$anchor = '<br><span class="description">' . esc_html(
				sprintf(
					/* translators: %s: the link's anchor text. */
					__( '“%s”', 'dragon-broken-links' ),
					(string) $item['anchor_text']
				)
			) . '</span>';
		}

		return $name . $anchor;
	}

	/**
	 * Last-checked column.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_last_checked( $item ): string {
		if ( empty( $item['last_checked_at'] ) ) {
			return '<span class="description">' . esc_html__( 'Not yet', 'dragon-broken-links' ) . '</span>';
		}
		$ts = strtotime( (string) $item['last_checked_at'] . ' UTC' );
		return esc_html(
			sprintf(
				/* translators: %s: human-readable time difference, e.g. "3 hours". */
				__( '%s ago', 'dragon-broken-links' ),
				human_time_diff( $ts, time() )
			)
		);
	}

	/**
	 * Fallback column renderer.
	 *
	 * @param array<string,mixed> $item        Row.
	 * @param string              $column_name Column.
	 * @return string
	 */
	public function column_default( $item, $column_name ): string {
		return isset( $item[ $column_name ] ) ? esc_html( (string) $item[ $column_name ] ) : '';
	}

	/**
	 * Empty-table message.
	 */
	public function no_items(): void {
		if ( ! $this->has_scanned ) {
			esc_html_e( 'Nothing has been scanned yet. Click “Scan now” to check the links and images in your published content.', 'dragon-broken-links' );
			return;
		}
		echo esc_html( __( 'No links match this view.', 'dragon-broken-links' ) . ' ' . Settings::recheck_note( Checker::recheck_interval() ) );
	}

	/**
	 * Row markup with a Dragon UI severity stripe class per state.
	 *
	 * @param array $item Row item.
	 */
	public function single_row( $item ): void {
		$state  = isset( $item['state'] ) ? sanitize_html_class( (string) $item['state'] ) : '';
		$stripe = 'suspected' === $state ? 'warning' : $state; // The kit's severity stripes: broken / warning / ok.
		echo '<tr class="' . esc_attr( '' !== $stripe ? 'dragon-sev--' . $stripe : '' ) . '">';
		$this->single_row_columns( $item );
		echo '</tr>';
	}
}
