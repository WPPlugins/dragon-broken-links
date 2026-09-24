<?php
/**
 * Optional integration with Dragon Redirect Manager.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Feature-detected bridge: when Dragon Redirect Manager is active, a broken
 * internal link can be turned into a redirect through its public store. The
 * plugin never hard-depends on it - every method degrades gracefully.
 */
class Redirect_Bridge {

	/**
	 * Whether Dragon Redirect Manager is available.
	 *
	 * @return bool
	 */
	public static function available(): bool {
		return class_exists( '\DragonRedirectManager\Redirect_Store' );
	}

	/**
	 * Create an exact-match redirect from a path to a target URL.
	 *
	 * @param string $from_path Source request path (e.g. /old-page).
	 * @param string $to        Destination URL.
	 * @param int    $status    HTTP status (301/302/307/308).
	 * @return bool True if a redirect was created.
	 */
	public static function create_redirect( string $from_path, string $to, int $status = 301 ): bool {
		if ( ! self::available() ) {
			return false;
		}
		if ( '' === trim( $from_path ) || '' === trim( $to ) ) {
			return false;
		}

		// Don't depend solely on the consumer to reject javascript:/data: targets.
		$to = esc_url_raw( $to, array( 'http', 'https' ) );
		if ( '' === $to ) {
			return false;
		}

		$result = \DragonRedirectManager\Redirect_Store::create(
			array(
				'match_type'  => 'exact',
				'match_value' => $from_path,
				'target_url'  => $to,
				'status_code' => $status,
				'is_active'   => 1,
				'note'        => __( 'Created from Dragon Broken Links', 'dragon-broken-links' ),
			)
		);

		return ! is_wp_error( $result ) && (int) $result > 0;
	}
}
