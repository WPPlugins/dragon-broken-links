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
	 * Handle the import (admin-post).
	 */
	public function handle(): void {
		check_admin_referer( 'dragonbrokenlinks_import_blc' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'dragon-broken-links' ) );
		}

		$imported = self::import_dismissals();

		set_transient(
			'dragonbrokenlinks_import_notice',
			sprintf(
				/* translators: %s: number of dismissed URLs carried over. */
				_n(
					'Import finished: %s dismissed URL carried over from Broken Link Checker. It will stay out of your report.',
					'Import finished: %s dismissed URLs carried over from Broken Link Checker. They will stay out of your report.',
					$imported,
					'dragon-broken-links'
				),
				number_format_i18n( $imported )
			),
			60
		);

		wp_safe_redirect( admin_url( 'tools.php?page=dragon-broken-links&tab=settings' ) );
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
				$store->dismiss_url( $id );
				++$imported;
			}
		}

		return $imported;
	}
}
