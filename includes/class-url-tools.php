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
	 * Whether a working link that permanently redirects is worth pointing at
	 * its final address, so it is listed under Redirected.
	 *
	 * Not worth it (the visitor lands on the same page of the same site, and
	 * updating the link only saves a hop): a final address that differs only
	 * by http becoming https, a www. added or dropped, a trailing slash added
	 * or dropped, or a #fragment, in any combination. Any other change - a new
	 * host, a new path or a new query string - is worth updating, unless the
	 * link starts at a link shortener (see is_shortener()). Hosts
	 * compare case-insensitively, paths and queries case-sensitively.
	 *
	 * @param string $url       The stored URL.
	 * @param string $final_url Where its redirects ended.
	 * @return bool
	 */
	public static function worth_updating( string $url, string $final_url ): bool {
		$from = self::comparable( $url );
		$to   = self::comparable( $final_url );
		if ( null === $from || null === $to || self::is_shortener( $url ) ) {
			return false;
		}
		return $from !== $to;
	}

	/**
	 * Well-known link shorteners and affiliate short-link hosts. They answer
	 * with a permanent redirect, but the short link is what carries the
	 * tracking or affiliate tag, so it is never offered for replacement.
	 */
	const SHORTENER_HOSTS = array( 'bit.ly', 't.co', 'amzn.to', 'amzn.eu', 'a.co', 'goo.gl', 'tinyurl.com', 'ow.ly', 'buff.ly', 'rebrand.ly', 'lnkd.in', 'cutt.ly', 'shorturl.at', 'is.gd', 's.id', 'tiny.cc' );

	/**
	 * Whether a URL starts at a link shortener (its host, or a subdomain of
	 * it, with or without www.), so its redirect is never listed.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_shortener( string $url ): bool {
		$host = self::strip_www( strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		if ( '' === $host ) {
			return false;
		}
		/**
		 * Filter the link shortener hosts whose redirects are never listed
		 * under Redirected (a host also covers its subdomains).
		 *
		 * @since 1.3.0
		 *
		 * @param array<int,string> $hosts Hosts, lower case, without www.
		 */
		$hosts = (array) apply_filters( 'dragonbrokenlinks_shortener_hosts', self::SHORTENER_HOSTS );
		foreach ( $hosts as $shortener ) {
			$shortener = self::strip_www( strtolower( trim( (string) $shortener ) ) );
			if ( '' !== $shortener && ( $host === $shortener || str_ends_with( $host, '.' . $shortener ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A URL reduced to what a visitor would notice: host without www., port,
	 * path without a trailing slash, and query. Null when it is not an
	 * absolute http(s) URL.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	private static function comparable( string $url ): ?string {
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$path = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		$qry  = array_key_exists( 'query', $parts ) ? '?' . $parts['query'] : '';
		return self::strip_www( strtolower( (string) $parts['host'] ) ) . $port . $path . $qry;
	}

	/**
	 * The address to write in place of a link that redirects: the final URL,
	 * keeping the #fragment the link was written with when the final URL has
	 * none of its own (a redirect target without a fragment inherits it, RFC
	 * 9110 section 10.2.2, which is where visitors end up).
	 *
	 * @param string $raw       The link as written in the post.
	 * @param string $final_url Where its redirects ended.
	 * @return string
	 */
	public static function final_target( string $raw, string $final_url ): string {
		if ( str_contains( $final_url, '#' ) ) {
			return $final_url;
		}
		$hash = strpos( $raw, '#' );
		return false === $hash ? $final_url : $final_url . substr( $raw, $hash );
	}

	/**
	 * Whether a final URL from a redirect may be written into a post: an
	 * absolute http(s) URL with a host and no markup, quotes, backslashes,
	 * spaces or control characters. It came from a remote Location header,
	 * so it is refused outright rather than cleaned.
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	public static function is_writable_url( string $url ): bool {
		if ( '' === $url || strlen( $url ) > 2048 || preg_match( '/[<>"\'\\\\\s\x00-\x1F\x7F]/', $url ) ) {
			return false;
		}
		if ( ! preg_match( '#^https?://#i', $url ) || '' === (string) wp_parse_url( $url, PHP_URL_HOST ) ) {
			return false;
		}
		return esc_url_raw( $url, array( 'http', 'https' ) ) === $url;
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
