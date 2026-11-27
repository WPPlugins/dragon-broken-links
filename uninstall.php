<?php
/**
 * Uninstall handler: remove all plugin data from every site that opted in.
 *
 * @package DragonBrokenLinks
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

/*
 * Respect the site owner's data: nothing is removed unless they explicitly
 * opted in (the "Delete all data on uninstall" setting). Without the opt-in,
 * tables and options survive so a reinstall picks up exactly where it left off.
 * On a network each site keeps its own tables and its own opt-in.
 */
$dragonbrokenlinks_uninstall_site = static function (): void {
	global $wpdb;

	// The recheck events go whether or not the data is kept: they have nothing
	// left to run once the plugin is gone.
	wp_clear_scheduled_hook( 'dragonbrokenlinks_recheck' );
	wp_clear_scheduled_hook( 'dragonbrokenlinks_backlog' );

	// Only a value that says yes counts: the words false, no and off are truthy strings.
	$opt_in = get_option( 'dragonbrokenlinks_delete_data_on_uninstall' );
	if ( is_string( $opt_in ) ) {
		$opt_in = strtolower( trim( $opt_in ) );
	}
	if ( ! in_array( $opt_in, array( true, 1, '1', 'true', 'yes', 'on' ), true ) ) {
		return;
	}

	// Drop the plugin's tables.
	$tables = array(
		$wpdb->prefix . 'dragonbrokenlinks_urls',
		$wpdb->prefix . 'dragonbrokenlinks_occurrences',
	);
	foreach ( $tables as $table ) {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Table teardown on uninstall.
		$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
	}

	// Delete options.
	$options = array(
		'dragonbrokenlinks_db_version',
		'dragonbrokenlinks_cursor_rewound',
		'dragonbrokenlinks_excluded_rearmed',
		'dragonbrokenlinks_settings',
		'dragonbrokenlinks_scan_cursor',
		'dragonbrokenlinks_tick_lock',
		'dragonbrokenlinks_reextract_queue',
		'dragonbrokenlinks_reextract_patterns',
		'dragonbrokenlinks_review_prompt',
		'dragonbrokenlinks_full_scan_last',
		'dragonbrokenlinks_last_scan_finished',
		'dragonbrokenlinks_alert_buffer',
		'dragonbrokenlinks_pro_pointer',
		'dragonbrokenlinks_pro_pointer_events',
		'dragonbrokenlinks_delete_data_on_uninstall',
	);
	foreach ( $options as $option ) {
		delete_option( $option );
	}

	// Clear the transients.
	delete_transient( 'dragonbrokenlinks_scanning' );
	delete_transient( 'dragonbrokenlinks_import_notice' );
};

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $dragonbrokenlinks_site_id ) {
		switch_to_blog( (int) $dragonbrokenlinks_site_id );
		$dragonbrokenlinks_uninstall_site();
		restore_current_blog();
	}
} else {
	$dragonbrokenlinks_uninstall_site();
}
