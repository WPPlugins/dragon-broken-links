<?php
/**
 * One-click import from Broken Link Checker (WPMU DEV): carries dismissals
 * across so a switching site does not re-triage every known link.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the legacy blc_links table (if present) and pre-dismisses every URL
 * the site owner had already dismissed there. Bounded, idempotent, read-only
 * toward the source plugin's data.
 */
class Importer {

	/**
	 * Maximum dismissals carried over in one run.
	 */
	private const LIMIT = 5000;

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'admin_post_dragonbrokenlinks_import_blc', array( $this, 'handle' ) );
	}

	/**
	 * Whether Broken Link Checker data exists on this site.
	 */
	public static function blc_available(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time existence check on the settings screen.
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . 'blc_links' ) );
	}

	/**
	 * How many links Broken Link Checker has dismissed (0 when its data is
	 * not on this site), so the Bulk tools screen can say when there is
	 * nothing to carry over.
	 *
	 * @return int
	 */
	public static function blc_dismissed_count(): int {
		if ( ! self::blc_available() ) {
			return 0;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Read of another plugin's table for the import screen.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE dismissed = 1', $wpdb->prefix . 'blc_links' ) );
	}

	/**
	 * The notice after an import.
	 *
	 * @param int  $imported  URLs carried over.
	 * @param bool $available Whether Broken Link Checker's data is on this site.
	 * @return string
	 */
	public static function result_message( int $imported, bool $available ): string {
		if ( ! $available ) {
			return __( 'Broken Link Checker\'s data was not found on this site, so there was nothing to carry over.', 'dragon-broken-links' );
		}
		if ( 0 === $imported ) {
			return __( 'Broken Link Checker has no dismissed links to carry over, so nothing was imported.', 'dragon-broken-links' );
		}
		return sprintf(
			/* translators: %s: number of dismissed URLs carried over. */
			_n(
				'Import finished: %s dismissed URL carried over from Broken Link Checker. It will stay out of your report.',
				'Import finished: %s dismissed URLs carried over from Broken Link Checker. They will stay out of your report.',
				$imported,
				'dragon-broken-links'
			),
			number_format_i18n( $imported )
		);
	}

	/**
	 * Handle the import (admin-post).
	 */
	public function handle(): void {
		check_admin_referer( 'dragonbrokenlinks_import_blc' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dragon-broken-links' ) );
		}

		$imported = self::import_dismissals();

		set_transient( 'dragonbrokenlinks_import_notice', self::result_message( $imported, self::blc_available() ), 60 );

		wp_safe_redirect( admin_url( 'tools.php?page=dragon-broken-links&tab=tools' ) );
		exit;
	}

	/**
	 * Copy dismissed URLs from blc_links into this plugin's store as dismissed.
	 *
	 * @return int URLs imported.
	 */
	public static function import_dismissals(): int {
		if ( ! self::blc_available() ) {
			return 0;
		}

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time bounded read of another plugin's table for import.
		$urls = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT url FROM %i WHERE dismissed = 1 LIMIT %d',
				$wpdb->prefix . 'blc_links',
				self::LIMIT
			)
		);

		$store     = new Url_Store();
		$base_url  = home_url( '/' );
		$site_host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$imported  = 0;
		foreach ( (array) $urls as $raw ) {
			$normalized = Url_Tools::normalize( (string) $raw, $base_url );
			if ( null === $normalized || '' === $normalized ) {
				continue;
			}
			$id = $store->upsert_url( $normalized, Url_Tools::classify( $normalized, false, $site_host ) );
			if ( $id > 0 ) {
				$store->dismiss_url( $id, false ); // An imported dismissal comes back the old way (checked again).
				++$imported;
			}
		}

		return $imported;
	}
}
