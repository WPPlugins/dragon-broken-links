<?php
/**
 * Main plugin singleton.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin's feature classes together.
 *
 * Dependencies are required in load_dependencies() and hooked in init_hooks(),
 * following the fleet's singleton pattern. Both grow as features are added.
 */
final class Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Get (and lazily create) the singleton.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->load_dependencies();
			self::$instance->init_hooks();
		}
		return self::$instance;
	}

	/**
	 * Require the feature classes. Grows as features are added.
	 */
	private function load_dependencies(): void {
		$dir = DRAGONBROKENLINKS_PLUGIN_DIR . 'includes/';
		require_once $dir . 'class-url-tools.php';
		require_once $dir . 'class-url-store.php';
		require_once $dir . 'class-extractor.php';
		require_once $dir . 'class-http-probe.php';
		require_once $dir . 'class-checker.php';
		require_once $dir . 'class-scanner.php';
		require_once $dir . 'class-cron.php';
		require_once $dir . 'class-fixer.php';
		require_once $dir . 'class-redirect-bridge.php';
		require_once $dir . 'class-settings.php';
		require_once $dir . 'class-review-prompt.php';
		require_once $dir . 'class-pro-pointer.php';

		if ( is_admin() ) {
			require_once $dir . 'class-links-table.php';
			require_once $dir . 'class-admin.php';
			require_once $dir . 'class-ajax.php';
			require_once $dir . 'class-importer.php';
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once $dir . 'class-cli.php';
		}
	}

	/**
	 * Register WordPress hooks for the wired features.
	 */
	private function init_hooks(): void {
		Settings::apply_policy_filters();
		( new Scanner() )->init_hooks();
		( new Cron() )->init_hooks();
		( new Review_Prompt() )->init_hooks();
		( new Pro_Pointer() )->init_hooks();

		if ( is_admin() ) {
			( new Admin() )->init_hooks();
			( new Ajax() )->init_hooks();
			( new Importer() )->init_hooks();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			CLI::register();
		}
	}
}
