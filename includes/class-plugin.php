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
	 * Whether the Dragon Broken Links Pro add-on is active. Its main file
	 * defines DBLP_VERSION when WordPress includes it, before plugins_loaded,
	 * while its classes load only on plugins_loaded at priority 20, after this
	 * plugin boots; either sign counts.
	 *
	 * @return bool
	 */
	public static function pro_addon_active(): bool {
		return defined( 'DBLP_VERSION' ) || class_exists( '\\DragonBrokenLinksPro\\Plugin', false );
	}

	/**
	 * Require the feature classes. Grows as features are added.
	 */
	private function load_dependencies(): void {
		$dir = DRAGONBROKENLINKS_PLUGIN_DIR . 'includes/';
		require_once $dir . 'class-url-tools.php';
		require_once $dir . 'class-exclusions.php';
		require_once $dir . 'class-site-sources.php';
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
		require_once $dir . 'class-labels.php';
		require_once $dir . 'class-scheduled-scan.php';
		require_once $dir . 'class-alerts.php';
		require_once $dir . 'class-deep-scan.php';

		if ( is_admin() ) {
			require_once $dir . 'class-links-table.php';
			require_once $dir . 'class-upload-suggest.php';
			require_once $dir . 'class-report-data.php';
			require_once $dir . 'class-undo.php';
			require_once $dir . 'class-admin.php';
			require_once $dir . 'class-ajax.php';
			require_once $dir . 'class-importer.php';
			require_once $dir . 'class-bulk.php';
			require_once $dir . 'class-export.php';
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

		// An active Pro add-on runs its own copies of these features; starting
		// both would send every alert twice and read extra content twice.
		if ( ! self::pro_addon_active() ) {
			( new Alerts() )->init_hooks();
			( new Deep_Scan() )->init_hooks();
		}

		if ( is_admin() ) {
			( new Admin() )->init_hooks();
			( new Ajax() )->init_hooks();
			( new Importer() )->init_hooks();
			if ( ! self::pro_addon_active() ) {
				( new Bulk() )->init_hooks();
				( new Export() )->init_hooks();
			}
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			CLI::register();
		}
	}
}
