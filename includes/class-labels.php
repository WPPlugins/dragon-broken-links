<?php
/**
 * Human labels for stored codes (states, link types, check reasons).
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * The store keeps codes; these maps turn them into translated words at
 * display time. Loaded in every request type, so the report, the CSV export
 * and the alert emails (sent from WP-Cron) share one set of labels.
 */
class Labels {

	/**
	 * Labels for the check reason codes.
	 *
	 * @return array<string,string>
	 */
	public static function reasons(): array {
		return array(
			'dns_fail'           => __( 'Domain not found', 'dragon-broken-links' ),
			'connect_fail'       => __( 'Could not connect', 'dragon-broken-links' ),
			'timeout'            => __( 'Timed out', 'dragon-broken-links' ),
			'blocked'            => __( 'Private address, not checked', 'dragon-broken-links' ),
			'unsupported_host'   => __( 'IPv6-only or international domain, not checked', 'dragon-broken-links' ),
			'too_many_redirects' => __( 'Redirect loop', 'dragon-broken-links' ),
			'target_missing'     => __( 'Page is trashed, draft or deleted', 'dragon-broken-links' ),
			'not_found'          => __( 'No page with this address', 'dragon-broken-links' ),
			'file_missing'       => __( 'File missing from uploads', 'dragon-broken-links' ),
			'excluded'           => __( 'Excluded by a rule', 'dragon-broken-links' ),
			'redirected'         => __( 'Redirected', 'dragon-broken-links' ),
			'unknown'            => __( 'No response', 'dragon-broken-links' ),
		);
	}

	/**
	 * Label for a row's HTTP status or reason code: "404 Not Found", a reason
	 * label, the raw code when it is unknown, or '' when there is neither.
	 *
	 * @param array<string,mixed> $item Row with http_status and/or reason.
	 * @return string
	 */
	public static function reason( array $item ): string {
		$reason = (string) ( $item['reason'] ?? '' );
		$status = (int) ( $item['http_status'] ?? 0 );
		if ( $status > 0 ) {
			$desc = get_status_header_desc( $status );
			return '' !== $desc ? $status . ' ' . $desc : (string) $status;
		}
		if ( '' === $reason ) {
			return '';
		}
		return self::reasons()[ $reason ] ?? $reason;
	}

	/**
	 * Labels for the link states.
	 *
	 * @return array<string,string>
	 */
	public static function states(): array {
		return array(
			'broken'    => __( 'Broken', 'dragon-broken-links' ),
			'warning'   => __( 'Needs review', 'dragon-broken-links' ),
			'suspected' => __( 'Suspected', 'dragon-broken-links' ),
			'dismissed' => __( 'Dismissed', 'dragon-broken-links' ),
			'excluded'  => __( 'Excluded', 'dragon-broken-links' ),
			'pending'   => __( 'Not checked yet', 'dragon-broken-links' ),
			'ok'        => __( 'OK', 'dragon-broken-links' ),
		);
	}

	/**
	 * Labels for the link types.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		return array(
			'internal'       => __( 'Internal link', 'dragon-broken-links' ),
			'external'       => __( 'External link', 'dragon-broken-links' ),
			'image_internal' => __( 'Internal image', 'dragon-broken-links' ),
			'image_external' => __( 'External image', 'dragon-broken-links' ),
		);
	}
}
