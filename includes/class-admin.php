<?php
/**
 * Admin menu, screens and asset loading.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Tools → Broken Links screen (report + settings tabs), enqueues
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
					/* translators: 1: posts scanned so far, 2: total posts. */
					'scanningPosts'  => __( 'Reading posts %1$d of %2$d…', 'dragon-broken-links' ),
					/* translators: 1: number of links still to check. */
					'checkingLinks'  => __( 'Checking links - %1$d remaining…', 'dragon-broken-links' ),
					'scanBusy'       => __( 'Another scan is already running (background re-check); waiting for it…', 'dragon-broken-links' ),
					'retrying'       => __( 'That took a while - retrying…', 'dragon-broken-links' ),
					'scanDone'       => __( 'Scan complete.', 'dragon-broken-links' ),
					'newUrl'         => __( 'Replace this link with:', 'dragon-broken-links' ),
					'redirectTo'     => __( 'Redirect this address to:', 'dragon-broken-links' ),
					'confirmRm'      => __( 'Remove this link but keep its text?', 'dragon-broken-links' ),
					'confirmDismiss' => __( 'Hide this URL from the report everywhere it appears? You can restore it from the Dismissed view.', 'dragon-broken-links' ),
					'working'        => __( 'Working…', 'dragon-broken-links' ),
					'genericErr'     => __( 'Something went wrong. Reload the page and try again.', 'dragon-broken-links' ),
				),
			)
		);
	}

	/**
	 * Render the screen (report or settings tab).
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

		$dragonbrokenlinks_table = new Links_Table();
		$dragonbrokenlinks_table->prepare_items();
		$dragonbrokenlinks_progress = ( new Scanner() )->progress();

		require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/report.php';
	}
}
