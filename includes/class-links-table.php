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
	 * The view being listed (a state, 'redirected', or '' for Needs attention).
	 *
	 * @var string
	 */
	private string $view = '';

	/**
	 * Rows in the Suspected view, so an empty Needs attention or Broken view
	 * can say where the links that failed once are.
	 *
	 * @var int
	 */
	private int $suspected = 0;

	/**
	 * Rows in the listed view before paging.
	 *
	 * @var int
	 */
	private int $view_total = 0;

	/**
	 * Whether a search or link-type filter narrows the view.
	 *
	 * @var bool
	 */
	private bool $filtered = false;

	/**
	 * Human labels for the check reason codes.
	 *
	 * @return array<string,string>
	 */
	public static function reason_labels(): array {
		return Labels::reasons();
	}

	/**
	 * Human label for a row's reason code / HTTP status.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public static function reason_label( array $item ): string {
		return Labels::reason( $item );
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
			'search'    => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only list search.
			'per_page'  => $per_page,
			'offset'    => ( $paged - 1 ) * $per_page,
		);

		$this->view     = (string) $filters['state'];
		$this->filtered = '' !== $filters['search'] || '' !== $filters['link_type'];
		$total          = $store->report_count( $filters );

		$this->view_total = (int) $total;

		// A page past the last (a search sent from page 2, or the last row of
		// the last page fixed) reads the last page instead of an empty one.
		$last = max( 1, (int) ceil( $total / $per_page ) );
		if ( $paged > $last ) {
			$filters['offset'] = ( $last - 1 ) * $per_page;
		}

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

		if ( 'redirected' === $this->view ) {
			$final = (string) ( $item['final_url'] ?? '' );
			$out  .= '<br><span class="description">' . esc_html__( 'Redirects to:', 'dragon-broken-links' ) . ' <a href="' . esc_url( $final ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html( $final ) . '</a></span>';

			$actions = array(
				'use_final_url' => $this->action_link( 'use_final_url', __( 'Use final URL', 'dragon-broken-links' ), array( 'occurrence-id' => $occ_id ) ),
				'edit'          => $this->action_link(
					'edit',
					__( 'Edit URL', 'dragon-broken-links' ),
					array(
						'occurrence-id' => $occ_id,
						'url'           => (string) $item['url'],
					)
				),
				'recheck'       => $this->action_link( 'recheck', __( 'Re-check', 'dragon-broken-links' ), array( 'url-id' => $url_id ) ),
				'dismiss'       => $this->action_link( 'dismiss', __( 'Dismiss everywhere', 'dragon-broken-links' ), array( 'url-id' => $url_id ) ),
			);
			if ( ! $this->can_fix( $item ) ) {
				unset( $actions['use_final_url'], $actions['edit'] );
			}
			return $out . $this->row_actions( $actions + $this->menu_action( $item ) );
		}

		if ( 'excluded' === (string) $item['state'] ) {
			// Excluded by a rule under Settings: lifting the rule is the way back.
			return $out;
		}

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

		if ( ! $this->can_fix( $item ) ) {
			unset( $actions['edit'], $actions['remove'] );
		}
		$actions += $this->menu_action( $item );

		// A redirect rule changes the whole site's routing: administrators only.
		$internal = in_array( $item['link_type'], array( 'internal', 'image_internal' ), true );
		if ( $internal && Redirect_Bridge::available() && current_user_can( 'manage_options' ) ) {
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
	 * Whether the current user may change the content a row's link is in,
	 * so its Edit URL, Remove link and Use final URL actions are offered
	 * (the AJAX handlers check the same again).
	 *
	 * @param array<string,mixed> $item Row.
	 * @return bool
	 */
	private function can_fix( array $item ): bool {
		$type = (string) ( $item['post_type'] ?? '' );
		if ( Site_Sources::MENU_ITEM === $type ) {
			return false; // Changed under Appearance > Menus (see menu_action()).
		}
		if ( Site_Sources::is_theme_type( $type ) && ! current_user_can( 'edit_theme_options' ) ) {
			return false;
		}
		return current_user_can( 'edit_post', (int) $item['post_id'] );
	}

	/**
	 * For a link in a classic menu, an "Edit menu" link to the menu, for
	 * those who may edit menus.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return array<string,string>
	 */
	private function menu_action( array $item ): array {
		if ( Site_Sources::MENU_ITEM !== (string) ( $item['post_type'] ?? '' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return array();
		}
		$menu = Site_Sources::menu_of_item( (int) $item['post_id'] );
		if ( null === $menu ) {
			return array();
		}
		return array(
			'edit_menu' => '<a href="' . esc_url( Site_Sources::menu_edit_url( (int) $menu->term_id ) ) . '" data-dbl-action="edit_menu">' . esc_html__( 'Edit menu', 'dragon-broken-links' ) . '</a>',
		);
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
		$attrs = 'data-dragonbrokenlinks-action="' . esc_attr( $action ) . '" data-dbl-action="' . esc_attr( $action ) . '"';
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
		if ( 'redirected' === $this->view ) {
			return '<span class="dragon-pill dragon-pill--warning">' . esc_html__( 'Moved permanently', 'dragon-broken-links' ) . '</span>';
		}

		$state = (string) $item['state'];
		$label = Labels::states()[ $state ] ?? __( 'Unknown', 'dragon-broken-links' );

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
		return esc_html( Labels::types()[ (string) $item['link_type'] ] ?? (string) $item['link_type'] );
	}

	/**
	 * Location column: the post the link was found in.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	public function column_location( $item ): string {
		$post_id = (int) $item['post_id'];
		$type    = (string) ( $item['post_type'] ?? '' );

		if ( Site_Sources::MENU_ITEM === $type ) {
			return $this->menu_location( $item );
		}

		$title = '' !== (string) $item['post_title'] ? (string) $item['post_title'] : __( '(no title)', 'dragon-broken-links' );
		$edit  = get_edit_post_link( $post_id );

		$name = $edit
			? '<a href="' . esc_url( $edit ) . '">' . esc_html( $title ) . '</a>'
			: esc_html( $title );

		// Templates, template parts and navigation menus are named by their
		// kind (core's own label), since their titles read like page names.
		if ( in_array( $type, Site_Sources::SITE_EDITOR_TYPES, true ) ) {
			$object = get_post_type_object( $type );
			if ( is_object( $object ) && isset( $object->labels->singular_name ) ) {
				$name .= ' <span class="description">(' . esc_html( (string) $object->labels->singular_name ) . ')</span>';
			}
		}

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
	 * Location of a link in a classic menu: the menu's name, linked to the
	 * menu for those who may edit menus, and the item's label.
	 *
	 * @param array<string,mixed> $item Row.
	 * @return string
	 */
	private function menu_location( array $item ): string {
		$menu = Site_Sources::menu_of_item( (int) $item['post_id'] );
		$name = null !== $menu && '' !== (string) ( $menu->name ?? '' ) ? (string) $menu->name : __( '(no title)', 'dragon-broken-links' );
		/* translators: %s: navigation menu name. */
		$label = esc_html( sprintf( __( 'Menu: %s', 'dragon-broken-links' ), $name ) );
		if ( null !== $menu && current_user_can( 'edit_theme_options' ) ) {
			$label = '<a href="' . esc_url( Site_Sources::menu_edit_url( (int) $menu->term_id ) ) . '">' . $label . '</a>';
		}
		if ( '' !== (string) $item['anchor_text'] ) {
			$label .= '<br><span class="description">' . esc_html(
				sprintf(
					/* translators: %s: the link's anchor text. */
					__( '“%s”', 'dragon-broken-links' ),
					(string) $item['anchor_text']
				)
			) . '</span>';
		}
		return $label;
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
			echo esc_html__( 'Nothing has been scanned yet. Click “Scan now” to check the links and images in your published content.', 'dragon-broken-links' );
			return;
		}
		// Only when the whole view is empty: not for a search or type filter
		// with no match, or a page past the last one.
		if ( $this->suspected > 0 && ! $this->filtered && 0 === $this->view_total && in_array( $this->view, array( '', 'broken' ), true ) ) {
			$this->suspected_note();
			return;
		}
		echo esc_html( __( 'No links match this view.', 'dragon-broken-links' ) . ' ' . Settings::recheck_note( Checker::recheck_interval() ) );
	}

	/**
	 * Set the Suspected view's row count.
	 *
	 * @param int $count Rows.
	 */
	public function set_suspected_count( int $count ): void {
		$this->suspected = max( 0, $count );
	}

	/**
	 * Whether the status key (Broken / Suspected / Needs review) applies: on
	 * the views that list those states, once something has been scanned.
	 *
	 * @return bool
	 */
	public function shows_status_key(): bool {
		return $this->has_scanned && in_array( $this->view, array( '', 'broken', 'suspected', 'warning' ), true );
	}

	/**
	 * Empty Needs attention or Broken view while links wait to be confirmed:
	 * a first scan whose dead links are all external would otherwise look
	 * like it found nothing.
	 */
	private function suspected_note(): void {
		$text = __( 'No confirmed broken links yet.', 'dragon-broken-links' ) . ' ' . sprintf(
			/* translators: %s: number of links that failed their first check. */
			_n( '%s link failed its first check.', '%s links failed their first check.', $this->suspected, 'dragon-broken-links' ),
			number_format_i18n( $this->suspected )
		);
		$hours = Checker::confirm_hours();
		if ( $hours > 0 ) {
			$text .= ' ' . sprintf(
				/* translators: %s: number of hours. */
				_n( 'Failed links are checked again over the next %s hour before they count as broken, so a site that is only down for a moment is not reported.', 'Failed links are checked again over the next %s hours before they count as broken, so a site that is only down for a moment is not reported.', $hours, 'dragon-broken-links' ),
				number_format_i18n( $hours )
			);
		}
		$url = add_query_arg( 'state', 'suspected', admin_url( 'tools.php?page=dragon-broken-links' ) );
		echo esc_html( $text ) . ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'View suspected links', 'dragon-broken-links' ) . '</a>';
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
