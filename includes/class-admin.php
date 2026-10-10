<?php
/**
 * Admin menu, screens and asset loading.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Tools → Broken Links screen (report, settings and bulk tools tabs), enqueues
 * the report assets, and registers the settings.
 */
class Admin {

	/**
	 * The screen hook suffix, for asset scoping.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( Settings::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Add the Tools submenu.
	 */
	public function add_menu(): void {
		$this->hook = (string) add_management_page(
			__( 'Dragon Broken Links', 'dragon-broken-links' ),
			__( 'Broken Links', 'dragon-broken-links' ),
			'manage_options',
			'dragon-broken-links',
			array( $this, 'render' )
		);
	}

	/**
	 * Enqueue report assets on our screen only.
	 *
	 * @param string $hook Current screen hook.
	 */
	public function enqueue( string $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}

		wp_enqueue_style(
			'dragonbrokenlinks-dragon-ui',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/css/dragon-ui.css',
			array(),
			DRAGONBROKENLINKS_VERSION
		);

		wp_enqueue_style(
			'dragonbrokenlinks-admin',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/css/admin.css',
			array( 'dragonbrokenlinks-dragon-ui' ),
			DRAGONBROKENLINKS_VERSION
		);

		wp_enqueue_script(
			'dragonbrokenlinks-admin',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/js/admin.js',
			array( 'jquery' ),
			DRAGONBROKENLINKS_VERSION,
			true
		);

		wp_localize_script(
			'dragonbrokenlinks-admin',
			'dragonBrokenLinks',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( Ajax::NONCE ),
				'homeUrl' => home_url( '/' ),
				'i18n'    => array(
					'scanning'       => __( 'Starting scan…', 'dragon-broken-links' ),
					'scanBusy'       => __( 'Another scan is already running (background re-check); waiting for it…', 'dragon-broken-links' ),
					'retrying'       => __( 'That took a while - retrying…', 'dragon-broken-links' ),
					'scanDone'       => __( 'Scan complete.', 'dragon-broken-links' ),
					'newUrl'         => __( 'Replace this link with:', 'dragon-broken-links' ),
					'redirectTo'     => __( 'Redirect this address to:', 'dragon-broken-links' ),
					'confirmRm'      => __( 'Remove this link but keep its text?', 'dragon-broken-links' ),
					'confirmDismiss' => __( 'Hide this URL from the report everywhere it appears? You can restore it from the Dismissed view.', 'dragon-broken-links' ),
					'working'        => __( 'Working…', 'dragon-broken-links' ),
					'genericErr'     => __( 'Something went wrong. Reload the page and try again.', 'dragon-broken-links' ),
					'openPattern'    => __( 'Open the pattern in the editor now?', 'dragon-broken-links' ),
					'openPost'       => __( 'Open the post in the editor now?', 'dragon-broken-links' ),
					'confirmDomain'  => __( 'Replace this domain in every broken, suspected and needs-review link? On posts and pages, each change creates a revision you can restore.', 'dragon-broken-links' ),
					'confirmBulkDis' => __( 'Dismiss every needs-review link? You can restore them from the Dismissed view.', 'dragon-broken-links' ),
					'needDomains'    => __( 'Enter both domains.', 'dragon-broken-links' ),
				),
			)
		);

		if ( class_exists( Bulk::class, false ) ) {
			wp_localize_script(
				'dragonbrokenlinks-admin',
				'dragonBrokenLinksBulk',
				array( 'nonce' => wp_create_nonce( Bulk::NONCE ) )
			);
		}
	}

	/**
	 * The screen's tabs: slug => label.
	 *
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		$tabs = array(
			'report'   => __( 'Report', 'dragon-broken-links' ),
			'settings' => __( 'Settings', 'dragon-broken-links' ),
		);
		if ( ! Plugin::pro_addon_active() ) {
			$tabs['tools'] = __( 'Bulk tools', 'dragon-broken-links' );
		}
		return $tabs;
	}

	/**
	 * Print the screen's tab bar.
	 *
	 * @param string $current Current tab slug.
	 */
	public static function render_tabs( string $current ): void {
		$base = admin_url( 'tools.php?page=dragon-broken-links' );
		echo '<nav class="nav-tab-wrapper">';
		foreach ( self::tabs() as $slug => $label ) {
			$url   = 'report' === $slug ? $base : add_query_arg( 'tab', $slug, $base );
			$class = 'nav-tab' . ( $slug === $current ? ' nav-tab-active' : '' );
			echo '<a href="' . esc_url( $url ) . '" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
	}

	/**
	 * Ask for the Pro add-on to be deactivated while it is active: its own
	 * copies keep the built-in features switched off, none of its settings
	 * are carried over, and its webhook, Slack and history features have no
	 * built-in counterpart.
	 */
	public static function render_pro_addon_notice(): void {
		if ( ! Plugin::pro_addon_active() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Dragon Broken Links Pro is still active. Scheduled scans, email alerts, custom field and comment scanning, bulk fixes and CSV export are now built into Dragon Broken Links, and stay off while the add-on is active. Deactivate the Pro add-on on the Plugins screen, then turn on email alerts and custom field or comment scanning under Settings if you want them: the add-on\'s settings are not carried over. Webhook and Slack alerts and the scan history chart are not part of Dragon Broken Links.', 'dragon-broken-links' ) . '</p></div>';
	}

	/**
	 * Render the screen (report, settings or bulk tools tab).
	 */
	public function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'report'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab switch only.

		if ( 'settings' === $tab ) {
			require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/settings.php';
			return;
		}

		if ( 'tools' === $tab && isset( self::tabs()['tools'] ) ) {
			require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/tools.php';
			return;
		}

		$dragonbrokenlinks_table = new Links_Table();
		$dragonbrokenlinks_table->prepare_items();
		$dragonbrokenlinks_progress   = ( new Scanner() )->progress();
		$dragonbrokenlinks_tab_counts = ( new Url_Store() )->report_state_counts();

		require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/report.php';
	}
}
