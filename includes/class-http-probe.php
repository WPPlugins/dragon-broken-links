<?php
/**
 * SSRF-safe HTTP probe for external link checking.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches an external URL and reports its final status, following redirects with
 * a bounded hop count and re-validating every hop against WordPress's own URL
 * safety check (which rejects loopback, private and reserved addresses).
 *
 * The network and safety calls are isolated in protected methods so the redirect
 * and fallback logic can be unit-tested without a network.
 */
class Http_Probe {

	/**
	 * Default browser-like User-Agent. Many servers answer a plain WordPress UA
	 * with a 403; a browser UA keeps the false-positive rate down.
	 */
	const USER_AGENT = 'Mozilla/5.0 (compatible; DragonBrokenLinks/%s; +https://dragoncore.ltd/plugins/dragon-broken-links)';

	/**
	 * Largest response body ever read (the status is all that matters).
	 */
	public const MAX_BODY_BYTES = 64 * 1024;

	/**
	 * The validated host/port/addresses for the request in flight, or null.
	 *
	 * @var array{host:string,port:int,ips:array<int,string>}|null
	 */
	private ?array $pin = null;

	/**
	 * True while asking an oEmbed endpoint with GET: the request carries no
	 * Range header (endpoints answer a ranged request with a partial 206),
	 * and the size cap alone bounds the body.
	 *
	 * @var bool
	 */
	private bool $whole_body = false;

	/**
	 * The User-Agent sent with every check, carrying the plugin version.
	 *
	 * @return string
	 */
	public static function user_agent(): string {
		return sprintf( self::USER_AGENT, defined( 'DRAGONBROKENLINKS_VERSION' ) ? DRAGONBROKENLINKS_VERSION : '1.0' );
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

	/**
	 * Probe a URL.
	 *
	 * @param string $url       Normalized external URL.
	 * @param int    $timeout   Request timeout in seconds.
	 * @param int    $max_hops  Maximum redirect hops.
	 * @param bool   $get       Ask with GET from the start and return the
	 *                          (size-capped) body as `body` (an oEmbed endpoint's answer).
	 * @return array{status:?int,final_url:?string,error:?string,permanent:bool}
	 *         `permanent` is true only for a 2xx answer reached through at
	 *         least one redirect, every one of them a 301 or 308.
	 */
	public function probe( string $url, int $timeout = 10, int $max_hops = 5, bool $get = false ): array {
		// Scheme allowlist: only http/https are checkable.
		if ( '' === (string) esc_url_raw( $url, array( 'http', 'https' ) ) ) {
			return array(
				'status'    => null,
				'final_url' => null,
				'error'     => 'blocked',
				'permanent' => false,
			);
		}

		// The fragment is never sent to the server, but RFC 9110 section 10.2.2
		// says a redirect target without one inherits the fragment of the URL
		// being redirected from, so it is carried separately and re-attached to
		// the reported final URL.
		// Split on the first "#" byte rather than with wp_parse_url(), so the
		// entry URL is handled exactly as each hop below is. parse_url() disagrees
		// with a byte scan on a URL it cannot parse at all, and it rewrites a
		// control character in the fragment into an underscore, which would store
		// a byte the page never contained.
		$hash_at          = strpos( $url, '#' );
		$fragment         = false === $hash_at ? '' : substr( $url, $hash_at + 1 );
		$current          = false === $hash_at ? $url : substr( $url, 0, $hash_at );
		$method           = $get ? 'GET' : 'HEAD';
		$this->whole_body = $get;
		$did_get_fallback = $get;
		$status           = null;
		$hops             = array();
		$site_host        = self::strip_www( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );

		for ( $hop = 0; $hop <= $max_hops; $hop++ ) {
			// A redirect back onto this site is not an external check any more: the
			// DB path owns internal resolution, and requesting ourselves would be a
			// loopback with an attacker-chosen path. Stop here and call it reachable.
			$hop_host = self::strip_www( strtolower( (string) wp_parse_url( $current, PHP_URL_HOST ) ) );
			if ( 0 < $hop && $hop_host === $site_host ) {
				return array(
					'status'    => $status,
					'final_url' => self::with_fragment( $current, $fragment ),
					'error'     => 'internal_redirect',
					'permanent' => false,
				);
			}

			$safety = $this->url_safety( $current );
			if ( 'ok' !== $safety ) {
				return array(
					'status'    => null,
					'final_url' => self::with_fragment( $current, $fragment ),
					'error'     => $safety, // 'blocked' (private/internal target) or 'dns' (no such host).
					'permanent' => false,
				);
			}

			$response = $this->pinned_request( $current, $method, $this->request_args( $current, $timeout, $method ) );

			if ( is_wp_error( $response ) ) {
				return array(
					'status'    => null,
					'final_url' => self::with_fragment( $current, $fragment ),
					'error'     => $this->classify_transport_error( $response->get_error_message() ),
					'permanent' => false,
				);
			}

			$status = (int) wp_remote_retrieve_response_code( $response );

			// Many servers and CDNs answer HEAD with 403/404/405/501 or nothing while
			// GET works; any non-success HEAD is retried once with a (body-capped) GET
			// before the answer counts.
			if ( 'HEAD' === $method && ! $did_get_fallback && ( $status < 200 || $status >= 400 ) ) {
				$method           = 'GET';
				$did_get_fallback = true;
				continue;
			}

			// Follow redirects manually so every hop is re-validated.
			if ( $status >= 300 && $status < 400 ) {
				$location = (string) wp_remote_retrieve_header( $response, 'location' );
				if ( '' === $location ) {
					return array(
						'status'    => $status,
						'final_url' => self::with_fragment( $current, $fragment ),
						'error'     => null,
						'permanent' => false,
					);
				}
				$hops[] = $status;
				$next   = $this->make_absolute( $location, $current );
				// A hop that carries its own "#" (even an empty one) sets the
				// fragment; a hop without any "#" inherits the carried one.
				$hash_at = strpos( $next, '#' );
				if ( false !== $hash_at ) {
					$fragment = substr( $next, $hash_at + 1 );
				}
				$current          = self::strip_fragment( $next );
				$method           = $get ? 'GET' : 'HEAD';
				$did_get_fallback = $get;
				continue;
			}

			$answer = array(
				'status'    => $status,
				'final_url' => self::with_fragment( $current, $fragment ),
				'error'     => null,
				'permanent' => $status >= 200 && $status < 300 && ! empty( $hops ) && array() === array_diff( $hops, array( 301, 308 ) ),
			);
			if ( $get ) {
				$answer['body'] = (string) wp_remote_retrieve_body( $response );
			}
			return $answer;
		}

		return array(
			'status'    => null,
			'final_url' => self::with_fragment( $current, $fragment ),
			'error'     => 'too_many_redirects',
			'permanent' => false,
		);
	}

	/**
	 * Build the request arguments (filterable for Pro / advanced settings).
	 *
	 * @param string $url     Target URL.
	 * @param int    $timeout Timeout seconds.
	 * @param string $method  HTTP method.
	 * @return array<string,mixed>
	 */
	protected function request_args( string $url, int $timeout, string $method ): array {
		$args = array(
			'method'              => $method,
			'timeout'             => $timeout,
			'redirection'         => 0,
			'sslverify'           => true,
			'user-agent'          => self::user_agent(),
			'headers'             => array( 'Accept' => '*/*' ),
			// Only the status matters: never buffer a body. The cURL transport
			// enforces the cap in its write callback on the inflated bytes, so a
			// compressed bomb cannot get past it either.
			'limit_response_size' => self::MAX_BODY_BYTES,
		);
		if ( 'GET' === $method && ! $this->whole_body ) {
			$args['headers']['Range'] = 'bytes=0-' . ( self::MAX_BODY_BYTES - 1 );
		}

		/**
		 * Filter the HTTP request args for a link check.
		 *
		 * @param array<string,mixed> $args The wp_remote_* args.
		 * @param string              $url  The URL being checked.
		 */
		return (array) apply_filters( 'dragonbrokenlinks_request_args', $args, $url );
	}

	/**
	 * Classify whether a URL may be requested.
	 *
	 * Returns 'ok', 'dns' (syntactically fine but the host does not resolve -
	 * a dead domain, reported as a hard failure and never requested) or
	 * 'blocked' (loopback/private/link-local/reserved target, or anything
	 * wp_http_validate_url() refuses). WordPress's own check misses link-local
	 * (169.254.0.0/16 - cloud metadata), CGNAT (100.64.0.0/10), the IPv6
	 * transition ranges (NAT64, 6to4, Teredo) and multicast, so every resolved
	 * address is additionally checked by is_blocked_ip().
	 *
	 * The validated addresses are remembered so the request that follows can be
	 * pinned to them (see pinned_request()), closing the DNS-rebinding window
	 * between this check and the connect.
	 *
	 * @param string $url URL.
	 * @return string ok|dns|blocked|unsupported_host
	 */
	protected function url_safety( string $url ): string {
		$this->pin = null;

		$host = strtolower( trim( (string) wp_parse_url( $url, PHP_URL_HOST ), '[]' ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return 'blocked';
		}

		// IP literal: check directly.
		if ( filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( self::is_blocked_ip( $host ) || false === wp_http_validate_url( $url ) ) {
				return 'blocked';
			}
			return 'ok';
		}

		// Hostname: resolve to every address and reject if any is internal.
		$ips = $this->resolve_host( $host );
		if ( empty( $ips ) ) {
			return 'dns';
		}
		foreach ( $ips as $ip ) {
			if ( self::is_blocked_ip( $ip ) ) {
				return 'blocked';
			}
		}
		if ( false === wp_http_validate_url( $url ) ) {
			// WordPress resolves A records only: an IPv6-only or internationalised
			// hostname that is otherwise fine fails here. Say so rather than
			// calling it a private address.
			$has_v4 = (bool) array_filter( $ips, static fn( string $ip ): bool => (bool) filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) );
			return $has_v4 ? 'blocked' : 'unsupported_host';
		}

		$port = (int) wp_parse_url( $url, PHP_URL_PORT );
		if ( 0 === $port ) {
			$port = 'https' === strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) ) ? 443 : 80;
		}
		// cURL's resolve entries take IPv4 literals bare and IPv6 literals in
		// brackets; every validated address is pinned so the connect can only
		// go where the check looked.
		$this->pin = array(
			'host' => $host,
			'port' => $port,
			'ips'  => array_map(
				static fn( string $ip ): string => filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? '[' . $ip . ']' : $ip,
				array_values( $ips )
			),
		);

		return 'ok';
	}

	/**
	 * Whether a URL is safe to request. Boolean form of url_safety().
	 *
	 * @param string $url URL.
	 * @return bool
	 */
	protected function is_url_safe( string $url ): bool {
		return 'ok' === $this->url_safety( $url );
	}

	/**
	 * Resolve a hostname to all its IPv4 and IPv6 addresses. Isolated for testing.
	 *
	 * @param string $host Hostname.
	 * @return array<int,string>
	 */
	protected function resolve_host( string $host ): array {
		$ips = array();

		// Internationalised hostnames only resolve in their punycode form.
		if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x20-\x7e]/', $host ) ) {
			$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
			if ( is_string( $ascii ) && '' !== $ascii ) {
				$host = $ascii;
			}
		}

		$v4 = gethostbynamel( $host );
		if ( is_array( $v4 ) ) {
			$ips = $v4;
		}

		$aaaa = dns_get_record( $host, DNS_AAAA );
		if ( is_array( $aaaa ) ) {
			foreach ( $aaaa as $record ) {
				if ( ! empty( $record['ipv6'] ) ) {
					$ips[] = $record['ipv6'];
				}
			}
		}

		return $ips;
	}

	/**
	 * Non-global address ranges that must never be probed. Beyond PHP's
	 * FILTER_FLAG_NO_PRIV_RANGE|NO_RES_RANGE (loopback, RFC 1918, link-local and
	 * most IPv6 internal space) this covers CGNAT, "this network", multicast,
	 * class E, the documentation/benchmark blocks and the IPv6 transition
	 * ranges (IPv4-mapped, NAT64, 6to4, Teredo) - a transition address is a
	 * disguised IPv4 destination and is refused outright, whatever it embeds,
	 * so the answer is the same on every PHP version.
	 */
	private const BLOCKED_CIDRS = array(
		'0.0.0.0/8',
		'100.64.0.0/10',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		'::/128',
		'::1/128',
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'64:ff9b:1::/48',
		'2002::/16',
		'100::/64',
		'2001::/32',
		'2001:db8::/32',
		'fc00::/7',
		'fe80::/10',
		'ff00::/8',
	);

	/**
	 * Whether an IP is in a loopback, link-local, private, CGNAT, multicast,
	 * transition or otherwise non-global range.
	 *
	 * @param string $ip IPv4 or IPv6 address.
	 * @return bool
	 */
	public static function is_blocked_ip( string $ip ): bool {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			return true; // Not a valid IP: fail closed.
		}

		$flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
		if ( defined( 'FILTER_FLAG_GLOBAL_RANGE' ) ) {
			$flags |= FILTER_FLAG_GLOBAL_RANGE;
		}
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, $flags ) ) {
			return true;
		}

		foreach ( self::BLOCKED_CIDRS as $cidr ) {
			if ( self::in_cidr( $ip, $cidr ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an IP falls inside a CIDR block (same address family only).
	 *
	 * @param string $ip   IP address.
	 * @param string $cidr Block in a.b.c.d/n or x::/n form.
	 * @return bool
	 */
	private static function in_cidr( string $ip, string $cidr ): bool {
		list( $subnet, $bits ) = explode( '/', $cidr, 2 );
		$ip_bin                = inet_pton( $ip );
		$subnet_bin            = inet_pton( $subnet );
		if ( false === $ip_bin || false === $subnet_bin || strlen( $ip_bin ) !== strlen( $subnet_bin ) ) {
			return false;
		}
		$bits  = (int) $bits;
		$bytes = intdiv( $bits, 8 );
		if ( $bytes > 0 && substr( $ip_bin, 0, $bytes ) !== substr( $subnet_bin, 0, $bytes ) ) {
			return false;
		}
		$remainder = $bits % 8;
		if ( 0 === $remainder ) {
			return true;
		}
		$mask = ( 0xFF << ( 8 - $remainder ) ) & 0xFF;
		return ( ord( $ip_bin[ $bytes ] ) & $mask ) === ( ord( $subnet_bin[ $bytes ] ) & $mask );
	}

	/**
	 * Send the request with the connection pinned to the addresses url_safety()
	 * just validated, so a hostname cannot re-resolve to an internal address
	 * between the check and the connect (DNS rebinding). CURLOPT_RESOLVE keeps
	 * the original hostname for SNI and the Host header, so the remote site sees
	 * a normal request. Only a non-cURL transport (rare) keeps the unpinned
	 * behaviour.
	 *
	 * @param string              $url    URL.
	 * @param string              $method HEAD or GET.
	 * @param array<string,mixed> $args   Request args.
	 * @return array<string,mixed>|\WP_Error
	 */
	private function pinned_request( string $url, string $method, array $args ) {
		$pin = $this->pin;
		if ( empty( $pin['ips'] ) || ! defined( 'CURLOPT_RESOLVE' ) ) {
			return $this->http_request( $url, $method, $args );
		}

		// libcurl before 7.59 rejects a multi-address entry outright (and then
		// resolves normally), so older builds are pinned to the first address.
		$ips = $pin['ips'];
		if ( function_exists( 'curl_version' ) && (int) ( curl_version()['version_number'] ?? 0 ) < 0x073B00 ) {
			$ips = array_slice( $ips, 0, 1 );
		}
		$entry    = $pin['host'] . ':' . $pin['port'] . ':' . implode( ',', $ips );
		$callback = static function ( $handle, $parsed_args, $request_url ) use ( $entry, $url ): void {
			unset( $parsed_args );
			if ( $request_url === $url && ( is_object( $handle ) || is_resource( $handle ) ) ) {
				curl_setopt( $handle, CURLOPT_RESOLVE, array( $entry ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Pinning the validated address on WordPress's own cURL handle; the WP HTTP API has no equivalent.
			}
		};

		add_action( 'http_api_curl', $callback, 10, 3 );
		try {
			return $this->http_request( $url, $method, $args );
		} finally {
			remove_action( 'http_api_curl', $callback );
		}
	}

	/**
	 * Perform the HTTP request. Isolated for testing.
	 *
	 * @param string              $url    URL.
	 * @param string              $method HEAD or GET.
	 * @param array<string,mixed> $args   Request args.
	 * @return array<string,mixed>|\WP_Error
	 */
	protected function http_request( string $url, string $method, array $args ) {
		return 'HEAD' === $method
			? wp_safe_remote_head( $url, $args )
			: wp_safe_remote_get( $url, $args );
	}

	/**
	 * Map a transport error message to a coarse reason code.
	 *
	 * @param string $message WP_Error message.
	 * @return string
	 */
	protected function classify_transport_error( string $message ): string {
		$message = strtolower( $message );
		if ( str_contains( $message, 'timed out' ) || str_contains( $message, 'timeout' ) ) {
			return 'timeout';
		}
		if ( str_contains( $message, 'resolve host' ) || str_contains( $message, 'could not resolve' ) || str_contains( $message, 'name or service' ) ) {
			return 'dns';
		}
		return 'connect';
	}

	/**
	 * Resolve a redirect Location against the current URL (RFC 3986 section 5.2).
	 *
	 * @param string $location Location header (absolute or relative).
	 * @param string $base     Current URL.
	 * @return string
	 */
	protected function make_absolute( string $location, string $base ): string {
		if ( '' !== (string) wp_parse_url( $location, PHP_URL_SCHEME ) ) {
			return self::normalize_absolute( $location );
		}

		$parts  = wp_parse_url( $base );
		$scheme = $parts['scheme'] ?? 'https';
		$host   = $parts['host'] ?? '';
		$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
		$origin = $scheme . '://' . $host . $port;

		if ( str_starts_with( $location, '//' ) ) {
			return self::normalize_absolute( $scheme . ':' . $location );
		}

		$ref = wp_parse_url( $location );
		if ( ! is_array( $ref ) ) {
			$ref = array( 'path' => $location );
		}

		$base_path = (string) ( $parts['path'] ?? '' );
		if ( '' === $base_path ) {
			$base_path = '/';
		}

		$ref_path = (string) ( $ref['path'] ?? '' );
		if ( '' === $ref_path ) {
			// Query-only or fragment-only reference: keep the base path, and the
			// base query too unless the reference brings its own.
			$path  = $base_path;
			$query = $ref['query'] ?? $parts['query'] ?? null;
		} elseif ( str_starts_with( $ref_path, '/' ) ) {
			$path  = $ref_path;
			$query = $ref['query'] ?? null;
		} else {
			$path  = substr( $base_path, 0, strrpos( $base_path, '/' ) + 1 ) . $ref_path;
			$query = $ref['query'] ?? null;
		}

		return $origin . self::remove_dot_segments( $path )
			. ( null !== $query ? '?' . $query : '' )
			. ( isset( $ref['fragment'] ) ? '#' . $ref['fragment'] : '' );
	}

	/**
	 * Remove dot segments from the path of an absolute http(s) URL. Only the
	 * path bytes are touched; scheme, authority, query and fragment are kept
	 * exactly as sent, and a URL whose path has no dot segment is returned
	 * unchanged.
	 *
	 * @param string $url Absolute URL.
	 * @return string
	 */
	private static function normalize_absolute( string $url ): string {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return $url;
		}
		if ( ! preg_match( '#(^|/)\\.\\.?(/|$)#', (string) ( $parts['path'] ?? '' ) ) ) {
			return $url;
		}

		// Path starts at the first "/", "?" or "#" after "scheme://authority".
		$authority_start = strlen( $parts['scheme'] ) + 3;
		$path_start      = $authority_start + strcspn( $url, '/?#', $authority_start );
		$path_end        = $path_start + strcspn( $url, '?#', $path_start );
		$path            = substr( $url, $path_start, $path_end - $path_start );

		return substr( $url, 0, $path_start ) . self::remove_dot_segments( $path ) . substr( $url, $path_end );
	}

	/**
	 * Drop a URL's fragment (everything from the first "#").
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function strip_fragment( string $url ): string {
		$pos = strpos( $url, '#' );
		return false === $pos ? $url : substr( $url, 0, $pos );
	}

	/**
	 * Re-attach a carried fragment to a fragment-free URL.
	 *
	 * @param string $url      URL without a fragment.
	 * @param string $fragment Fragment (may be empty).
	 * @return string
	 */
	private static function with_fragment( string $url, string $fragment ): string {
		return '' === $fragment ? $url : $url . '#' . $fragment;
	}

	/**
	 * Collapse "." and ".." segments in an absolute path (RFC 3986 section 5.2.4).
	 * ".." never climbs above the root.
	 *
	 * @param string $path Path starting with "/".
	 * @return string
	 */
	private static function remove_dot_segments( string $path ): string {
		$segments = explode( '/', $path );
		$out      = array();
		foreach ( $segments as $segment ) {
			if ( '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				if ( count( $out ) > 1 ) {
					array_pop( $out );
				}
				continue;
			}
			$out[] = $segment;
		}
		$last = end( $segments );
		if ( '.' === $last || '..' === $last ) {
			$out[] = '';
		}
		if ( ! isset( $out[0] ) || '' !== $out[0] ) {
			array_unshift( $out, '' );
		}
		return implode( '/', $out );
	}
}
