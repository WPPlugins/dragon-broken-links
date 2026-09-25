<?php
/**
 * Uninstall handler: remove all plugin data.
 *
 * @package DragonBrokenLinks
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Respect the site owner's data: nothing is removed unless they explicitly
// opted in (the "Delete all data on uninstall" setting). Without the opt-in,
// tables and options survive so a reinstall picks up exactly where it left off.
if ( ! get_option( 'dragonbrokenlinks_delete_data_on_uninstall' ) ) {
	return;
}

global $wpdb;

// Drop the plugin's tables.
$dragonbrokenlinks_tables = array(
	$wpdb->prefix . 'dragonbrokenlinks_urls',
	$wpdb->prefix . 'dragonbrokenlinks_occurrences',
);
foreach ( $dragonbrokenlinks_tables as $dragonbrokenlinks_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table teardown on uninstall.
	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $dragonbrokenlinks_table ) );
}

// Delete options.
$dragonbrokenlinks_options = array(
	'dragonbrokenlinks_db_version',
	'dragonbrokenlinks_excluded_rearmed',
	'dragonbrokenlinks_settings',
	'dragonbrokenlinks_scan_cursor',
	'dragonbrokenlinks_tick_lock',
	'dragonbrokenlinks_reextract_queue',
	'dragonbrokenlinks_reextract_patterns',
	'dragonbrokenlinks_review_prompt',
	'dragonbrokenlinks_pro_pointer',
	'dragonbrokenlinks_pro_pointer_events',
	'dragonbrokenlinks_delete_data_on_uninstall',
);
foreach ( $dragonbrokenlinks_options as $dragonbrokenlinks_option ) {
	delete_option( $dragonbrokenlinks_option );
}

// Clear the transients and the recheck cron.
delete_transient( 'dragonbrokenlinks_scanning' );
delete_transient( 'dragonbrokenlinks_import_notice' );
wp_clear_scheduled_hook( 'dragonbrokenlinks_recheck' );
