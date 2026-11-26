<?php
/**
 * The "Do not check these links" rules from Settings.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Parses and matches exclusion rules, one per line:
 *
 * - an exact URL: https://example.com/page (the fragment is ignored, and an
 *   address with no path is the same as one ending in "/");
 * - a domain: example.com matches that host and www.example.com, on any port;
 * - subdomains: *.example.com matches every subdomain of example.com (not
 *   example.com itself);
 * - a URL pattern: a URL starting with http:// or https:// with * as a
 *   wildcard, such as https://amzn.to/*. A * in the host stays inside the
 *   host; elsewhere it matches anything, slashes included.
 *
 * Hosts compare case-insensitively (ASCII letters, as stored hosts are
 * lower-cased), paths and queries case-sensitively. Matching is against the
 * stored (normalized) URL. Pure: no WordPress state.
 */
class Exclusions {

	/**
	 * Most rules kept.
	 */
	const MAX_RULES = 500;

	/**
	 * Longest rule line accepted, in bytes.
	 */
	const MAX_LINE = 2048;

	/**
	 * Compiled rules for the rule text seen last, so a request compiles once.
	 *
	 * @var array{raw:?string,rules:array<int,array<string,string>>}
	 */
	private static array $cache = array(
		'raw'   => null,
		'rules' => array(),
	);

	/**
	 * Split a textarea into rules.
	 *
	 * Blank lines are skipped and a repeated rule is kept once. A line that is
	 * not a rule is returned in `invalid`, never reshaped into one; rules past
	 * MAX_RULES are counted in `over_limit`.
	 *
	 * @param string $raw Textarea value.
	 * @return array{rules:array<int,string>,invalid:array<int,string>,over_limit:int}
	 */
	public static function parse( string $raw ): array {
		$rules   = array();
		$invalid = array();
		$over    = 0;
		foreach ( (array) preg_split( '/\r\n|\r|\n/', $raw ) as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line ) {
				continue;
			}
			if ( null === self::kind( $line ) ) {
				$invalid[] = $line;
				continue;
			}
			if ( in_array( $line, $rules, true ) ) {
				continue;
			}
			if ( count( $rules ) >= self::MAX_RULES ) {
				++$over;
				continue;
			}
			$rules[] = $line;
		}
		return array(
			'rules'      => $rules,
			'invalid'    => $invalid,
			'over_limit' => $over,
		);
	}

	/**
	 * What kind of rule a line is.
	 *
	 * @param string $line One trimmed line.
	 * @return string|null url|pattern|domain|subdomains, or null when the line is not a rule.
	 */
	public static function kind( string $line ): ?string {
		if ( '' === $line || strlen( $line ) > self::MAX_LINE || 1 !== preg_match( '//u', $line ) ) {
			return null;
		}
		// No markup, quotes, backslashes, spaces or control characters anywhere.
		if ( preg_match( '/[<>"\'\\\\\s\x00-\x1F\x7F]/', $line ) ) {
			return null;
		}

		if ( preg_match( '#^https?://([^/?\#]*)#i', $line, $m ) ) {
			$authority = $m[1];
			if ( '' === $authority || str_contains( $authority, '@' ) || ! preg_match( '/[^.:*]/', $authority ) ) {
				return null;
			}
			if ( str_contains( $line, '*' ) ) {
				return 'pattern';
			}
			return null === Url_Tools::normalize( $line, '' ) ? null : 'url';
		}

		if ( str_starts_with( $line, '*.' ) ) {
			return self::is_domain( substr( $line, 2 ) ) ? 'subdomains' : null;
		}

		return self::is_domain( $line ) ? 'domain' : null;
	}

	/**
	 * Whether a string is a domain name with at least one dot (letters and
	 * digits in any script, hyphens inside a label).
	 *
	 * @param string $domain Candidate.
	 * @return bool
	 */
	private static function is_domain( string $domain ): bool {
		if ( strlen( $domain ) > 253 ) {
			return false;
		}
		$label = '[\p{L}\p{N}](?:[\p{L}\p{N}-]{0,61}[\p{L}\p{N}])?';
		return 1 === preg_match( '/^(?:' . $label . '\.)+' . $label . '$/uD', $domain );
	}

	/**
	 * Whether any rule in a rule text excludes a URL.
	 *
	 * @param string $rules_text Saved rules, one per line.
	 * @param string $url        Stored (normalized) URL.
	 * @return bool
	 */
	public static function excludes( string $rules_text, string $url ): bool {
		if ( '' === trim( $rules_text ) ) {
			return false;
		}
		if ( self::$cache['raw'] !== $rules_text ) {
			self::$cache = array(
				'raw'   => $rules_text,
				'rules' => self::compile( self::parse( $rules_text )['rules'] ),
			);
		}
		return self::matches( self::$cache['rules'], $url );
	}

	/**
	 * Turn rule lines into matchers.
	 *
	 * @param array<int,string> $rules Valid rule lines.
	 * @return array<int,array<string,string>> Each: kind + value (host, URL or regex).
	 */
	public static function compile( array $rules ): array {
		$out = array();
		foreach ( $rules as $rule ) {
			$rule = (string) $rule;
			$kind = self::kind( $rule );
			if ( 'domain' === $kind ) {
				$out[] = array(
					'kind'  => 'domain',
					'value' => strtolower( $rule ),
				);
			} elseif ( 'subdomains' === $kind ) {
				$out[] = array(
					'kind'  => 'subdomains',
					'value' => '.' . strtolower( substr( $rule, 2 ) ),
				);
			} elseif ( 'url' === $kind ) {
				$out[] = array(
					'kind'  => 'url',
					'value' => self::canonical( (string) Url_Tools::normalize( $rule, '' ) ),
				);
			} elseif ( 'pattern' === $kind ) {
				$out[] = array(
					'kind'  => 'pattern',
					'value' => self::pattern_regex( $rule ),
				);
			}
		}
		return $out;
	}

	/**
	 * Whether any compiled rule matches a URL.
	 *
	 * @param array<int,array<string,string>> $compiled Rules from compile().
	 * @param string                          $url      Stored (normalized) URL.
	 * @return bool
	 */
	public static function matches( array $compiled, string $url ): bool {
		if ( empty( $compiled ) || '' === $url ) {
			return false;
		}
		$host      = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$canonical = null;
		foreach ( $compiled as $rule ) {
			switch ( $rule['kind'] ) {
				case 'domain':
					if ( '' !== $host && ( $host === $rule['value'] || 'www.' . $rule['value'] === $host ) ) {
						return true;
					}
					break;
				case 'subdomains':
					if ( '' !== $host && str_ends_with( $host, $rule['value'] ) ) {
						return true;
					}
					break;
				case 'url':
					$canonical = $canonical ?? self::canonical( $url );
					if ( $canonical === $rule['value'] ) {
						return true;
					}
					break;
				case 'pattern':
					if ( 1 === preg_match( $rule['value'], $url ) ) {
						return true;
					}
					break;
			}
		}
		return false;
	}

	/**
	 * A URL with its scheme and host lower-cased, its fragment dropped and an
	 * empty path written as "/", so equal addresses compare equal.
	 *
	 * @param string $url Absolute URL.
	 * @return string
	 */
	private static function canonical( string $url ): string {
		$hash = strpos( $url, '#' );
		if ( false !== $hash ) {
			$url = substr( $url, 0, $hash );
		}
		if ( ! preg_match( '#^([a-z][a-z0-9+.\-]*://)([^/?]*)(.*)$#is', $url, $m ) ) {
			return $url;
		}
		$rest = $m[3];
		if ( '' === $rest || '?' === $rest[0] ) {
			$rest = '/' . $rest;
		}
		return strtolower( $m[1] ) . strtolower( $m[2] ) . $rest;
	}

	/**
	 * The regex for a URL pattern: anchored at both ends, scheme and host
	 * case-insensitive (lower-cased, as stored URLs are), the rest exact.
	 * The fragment of a pattern is ignored, since stored URLs have none.
	 *
	 * @param string $pattern Pattern line (starts with http:// or https://).
	 * @return string
	 */
	private static function pattern_regex( string $pattern ): string {
		$hash = strpos( $pattern, '#' );
		if ( false !== $hash ) {
			$pattern = substr( $pattern, 0, $hash );
		}
		$sep       = strpos( $pattern, '://' ) + 3;
		$authority = strcspn( $pattern, '/?', $sep );
		$head      = strtolower( substr( $pattern, 0, $sep + $authority ) );
		$tail      = substr( $pattern, $sep + $authority );

		$quote = static function ( string $part, string $star ): string {
			return implode( $star, array_map( static fn( string $piece ): string => preg_quote( $piece, '~' ), explode( '*', $part ) ) );
		};

		return '~^' . $quote( $head, '[^/?#]*' ) . $quote( $tail, '.*' ) . '$~sD';
	}
}
