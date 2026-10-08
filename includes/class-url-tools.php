<?php
/**
 * URL normalization and classification helpers.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers for turning a raw href/src into a canonical, checkable URL and
 * deciding whether it points inside or outside this site.
 */
class Url_Tools {

	/**
	 * Schemes we cannot resolve to a fetchable/local resource.
	 */
	const UNCHECKABLE_SCHEMES = array( 'mailto', 'tel', 'javascript', 'data', 'sms', 'ftp', 'file' );

	/**
	 * Normalize a raw href/src into a canonical absolute URL, or null if it is
	 * not something we can check (anchors, mailto:, tel:, javascript:, data:).
	 *
	 * Resolves protocol-relative and root-relative URLs against $base_url,
	 * strips the fragment, and lowercases the scheme and host (leaving the path
	 * untouched so distinct resources are not merged).
	 *
	 * @param string $raw      The raw href/src.
	 * @param string $base_url The site base URL (e.g. home_url()).
	 * @return string|null
	 */
	public static function normalize( string $raw, string $base_url ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		// Pure fragment.
		if ( str_starts_with( $raw, '#' ) ) {
			return null;
		}

		// Reject uncheckable schemes. The scheme is read as RFC 3986 defines it,
		// not with wp_parse_url(), which reads "tel:911" as host "tel", port 911.
		$scheme = preg_match( '#^([a-z][a-z0-9+.\-]*):#i', $raw, $m ) ? strtolower( $m[1] ) : '';
		if ( '' !== $scheme && ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$base_scheme = strtolower( (string) wp_parse_url( $base_url, PHP_URL_SCHEME ) );
		$base_host   = (string) wp_parse_url( $base_url, PHP_URL_HOST );
		$base_origin = ( '' !== $base_scheme ? $base_scheme : 'https' ) . '://' . $base_host;

		if ( str_starts_with( $raw, '//' ) ) {
			// Protocol-relative: adopt the base scheme.
			$raw = ( '' !== $base_scheme ? $base_scheme : 'https' ) . ':' . $raw;
		} elseif ( str_starts_with( $raw, '/' ) ) {
			// Root-relative.
			$raw = $base_origin . $raw;
		} elseif ( '' === $scheme ) {
			// Bare relative path: resolve against the base origin.
			$raw = $base_origin . '/' . ltrim( $raw, '/' );
		}

		$parts = wp_parse_url( $raw );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return null;
		}

		$host  = strtolower( (string) $parts['host'] );
		$port  = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path  = (string) ( $parts['path'] ?? '' );
		$query = isset( $parts['query'] ) && '' !== $parts['query'] ? '?' . $parts['query'] : '';

		return $scheme . '://' . $host . $port . $path . $query;
	}

	/**
	 * Classify a normalized URL relative to this site.
	 *
	 * @param string $normalized A URL returned by normalize().
	 * @param bool   $is_image   Whether it came from an <img> src.
	 * @param string $site_host  The site host (e.g. host of home_url()).
	 * @return string One of external|internal|image_external|image_internal.
	 */
	public static function classify( string $normalized, bool $is_image, string $site_host ): string {
		$host     = strtolower( (string) wp_parse_url( $normalized, PHP_URL_HOST ) );
		$internal = self::strip_www( $host ) === self::strip_www( strtolower( $site_host ) );

		if ( $is_image ) {
			return $internal ? 'image_internal' : 'image_external';
		}
		return $internal ? 'internal' : 'external';
	}

	/**
	 * Whether a URL's path lies outside the site's home path. A site at
	 * https://example.test/blog does not own /shop/ on the same host, so
	 * it cannot judge that path against its own posts. Paths compare
	 * case-sensitively.
	 *
	 * @param string $url      A URL returned by normalize().
	 * @param string $home_url The site's home URL.
	 * @return bool
	 */
	public static function outside_home_path( string $url, string $home_url ): bool {
		$home = trim( (string) wp_parse_url( $home_url, PHP_URL_PATH ), '/' );
		if ( '' === $home ) {
			return false;
		}
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		return $path !== $home && ! str_starts_with( $path, $home . '/' );
	}

	/**
	 * SHA-256 of a normalized URL, for a fixed-width unique index.
	 *
	 * @param string $normalized A URL returned by normalize().
	 * @return string
	 */
	public static function hash( string $normalized ): string {
		return hash( 'sha256', $normalized );
	}

	/**
	 * Drop a leading "www." so www and apex hosts compare equal.
	 *
	 * @param string $host Hostname.
	 * @return string
	 */
	private static function strip_www( string $host ): string {
		return str_starts_with( $host, 'www.' ) ? substr( $host, 4 ) : $host;
	}
}
