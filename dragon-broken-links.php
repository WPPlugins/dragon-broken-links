<?php
/**
 * Plugin Name: Dragon Broken Links
 * Plugin URI: https://dragoncore.ltd/plugins/dragon-broken-links
 * Description: Find and fix broken internal, external and image links from your own server - no cloud, no credits, no monthly limits.
 * Version: 1.1.13
 * Requires at least: 6.2
 * Requires PHP: 8.0
 * Author: Dragon Core
 * Author URI: https://dragoncore.ltd
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: dragon-broken-links
 * Domain Path: /languages
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

define( 'DRAGONBROKENLINKS_VERSION', '1.1.13' );
define( 'DRAGONBROKENLINKS_PLUGIN_FILE', __FILE__ );
define( 'DRAGONBROKENLINKS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DRAGONBROKENLINKS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DRAGONBROKENLINKS_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once DRAGONBROKENLINKS_PLUGIN_DIR . 'includes/class-installer.php';
require_once DRAGONBROKENLINKS_PLUGIN_DIR . 'includes/class-plugin.php';

/**
 * Activation: create tables and schedule the recheck cron.
 */
function dragonbrokenlinks_activate(): void {
	Installer::install();
	// The schedule itself is (re)registered on init by Cron::ensure_scheduled();
	// activation just clears any stale event so the new schedule applies.
	wp_clear_scheduled_hook( 'dragonbrokenlinks_recheck' );
}
register_activation_hook( __FILE__, __NAMESPACE__ . '\dragonbrokenlinks_activate' );

/**
 * Deactivation: clear the recheck cron. A network deactivation clears it on
 * every site (left to uninstall on large networks, where a loop over every
 * site would be too slow for one request).
 *
 * @param bool $network_wide Whether the plugin is being network-deactivated.
 */
function dragonbrokenlinks_deactivate( $network_wide = false ): void {
	$clear = static function (): void {
		wp_clear_scheduled_hook( 'dragonbrokenlinks_recheck' );
		wp_clear_scheduled_hook( 'dragonbrokenlinks_backlog' );
		delete_option( 'dragonbrokenlinks_tick_lock' );
	};

	if ( $network_wide && is_multisite() && ! wp_is_large_network() ) {
		foreach ( get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			switch_to_blog( (int) $site_id );
			$clear();
			restore_current_blog();
		}
		return;
	}
	$clear();
}
register_deactivation_hook( __FILE__, __NAMESPACE__ . '\dragonbrokenlinks_deactivate' );

/**
 * Boot the plugin.
 */
function dragonbrokenlinks_init(): void {
	Plugin::instance();
	Installer::maybe_upgrade();
	Installer::maybe_rearm_excluded( new Url_Store() );
}
add_action( 'plugins_loaded', __NAMESPACE__ . '\dragonbrokenlinks_init' );
