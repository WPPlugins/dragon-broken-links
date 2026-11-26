<?php
/**
 * Bulk tools: site-wide domain find-and-replace and bulk dismiss.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * AJAX handlers that work across the current findings (broken, suspected and
 * needs-review links) through the store and the block-aware fixer.
 */
class Bulk {

	/**
	 * Nonce action shared with the Bulk tools screen.
	 */
	const NONCE = 'dragonbrokenlinks_bulk';

	/**
	 * Link states a domain replacement covers: confirmed broken, suspected
	 * (one failed check, awaiting its retry) and needs-review. The report's
	 * default view leaves suspected links out, so each state is fetched in
	 * turn.
	 */
	const REPLACE_STATES = array( 'broken', 'suspected', 'warning' );

	/**
	 * Report rows fetched per query.
	 */
	const PAGE = 1000;

	/**
	 * Most report rows one bulk action reads.
	 */
	const MAX_ROWS = 200000;

	/**
	 * What a typed domain or URL may hold before it is checked as a hostname:
	 * no markup, quotes or control characters.
	 */
	const TYPED_VALUE = '/^[^<>"\'\x00-\x1F\x7F]*$/D';

	/**
	 * Most page-builder page titles named in a reply.
	 */
	const MAX_NAMED_PAGES = 10;

	/**
	 * Store (injected for tests).
	 *
	 * @var Url_Store|null
	 */
	private ?Url_Store $store;

	/**
	 * Fixer (injected for tests).
	 *
	 * @var Fixer|null
	 */
	private ?Fixer $fixer;

	/**
	 * Constructor.
	 *
	 * @param Url_Store|null $store Store.
	 * @param Fixer|null     $fixer Fixer.
	 */
	public function __construct( ?Url_Store $store = null, ?Fixer $fixer = null ) {
		$this->store = $store;
		$this->fixer = $fixer;
	}

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'wp_ajax_dragonbrokenlinks_domain_replace', array( $this, 'domain_replace' ) );
		add_action( 'wp_ajax_dragonbrokenlinks_bulk_dismiss', array( $this, 'bulk_dismiss' ) );
	}

	/**
	 * Replace one domain with another across the current findings.
	 */
	public function domain_replace(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dragon-broken-links' ) ), 403 );
		}

		// Each value is read whole: one holding markup, a quote or a control
		// character (or an array) reads as empty, and anything that is not a
		// plain hostname is refused below, never reshaped into one.
		$from = isset( $_POST['from_domain'] ) && is_string( $_POST['from_domain'] ) ? strtolower( (string) filter_var( wp_unslash( $_POST['from_domain'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => self::TYPED_VALUE ) ) ) ) : '';
		$to   = isset( $_POST['to_domain'] ) && is_string( $_POST['to_domain'] ) ? strtolower( (string) filter_var( wp_unslash( $_POST['to_domain'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => self::TYPED_VALUE ) ) ) ) : '';

		$from = self::host_only( $from );
		$to   = self::host_only( $to );

		// Both must be plain hostnames: a "to" domain carrying a quote or a
		// space would otherwise be written into href/src attributes.
		if ( ! self::is_valid_host( $from ) || ! self::is_valid_host( $to ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter valid domain names.', 'dragon-broken-links' ) ), 400 );
		}

		// Compared as typed, so www.new.test -> new.test can undo a www.
		if ( $from === $to ) {
			wp_send_json_error( array( 'message' => __( 'Enter two different domains.', 'dragon-broken-links' ) ), 400 );
		}

		// Links are matched on the old host with or without www. and a port;
		// the new domain is written exactly as typed.
		$from = (string) preg_replace( '#^www\.#', '', (string) preg_replace( '#:\d+$#', '', $from ) );
		if ( ! self::is_valid_host( $from ) ) {
			wp_send_json_error( array( 'message' => __( 'Enter valid domain names.', 'dragon-broken-links' ) ), 400 );
		}

		$store = $this->store ?? new Url_Store();
		$fixer = $this->fixer ?? new Fixer();
		$rows  = self::replace_candidates( $store, $from );
		$tally = self::replace_rows( $rows, $from, $to, $fixer );

		wp_send_json_success(
			array(
				'message' => empty( $rows ) ? self::none_found_message( $from ) : self::replace_message( $tally['changed'], $tally['skipped'], $tally['builder_pages'] ),
				'changed' => $tally['changed'],
				'skipped' => $tally['skipped'],
			)
		);
	}

	/**
	 * Report rows on a domain, across every state a replacement covers.
	 *
	 * @param Url_Store $store Store.
	 * @param string    $from  Host to replace.
	 * @return array<int,array<string,mixed>>
	 */
	public static function replace_candidates( Url_Store $store, string $from ): array {
		$rows = array();
		foreach ( self::REPLACE_STATES as $state ) {
			$rows = array_merge(
				$rows,
				self::all_report_rows(
					$store,
					array(
						'state'  => $state,
						'search' => $from,
					)
				)
			);
		}
		return $rows;
	}

	/**
	 * Apply a domain replacement to report rows. Each link is written once per
	 * post (the fixer replaces every copy in the post at once). A link the
	 * fixer could not change - it is in a custom field, a comment, a menu or
	 * a synced pattern, on a page a page builder renders from its own copy, or the user
	 * cannot edit the post - and a link on the old host whose host cannot be
	 * rewritten safely are counted as skipped; a link already on the new
	 * domain is left alone. Page-builder pages are listed by title.
	 *
	 * @param array<int,array<string,mixed>> $rows  Report rows.
	 * @param string                         $from  Host to replace, without www. or a port (validated).
	 * @param string                         $to    New domain as typed, with any www. and port (validated).
	 * @param Fixer                          $fixer Fixer.
	 * @return array{changed:int,skipped:int,builder_pages:array<int,string>}
	 */
	public static function replace_rows( array $rows, string $from, string $to, Fixer $fixer ): array {
		$changed = 0;
		$skipped = 0;
		$builder = array();
		$seen    = array();
		foreach ( $rows as $row ) {
			$host = preg_replace( '#^www\.#', '', strtolower( (string) wp_parse_url( (string) $row['url'], PHP_URL_HOST ) ) );
			if ( $host !== $from ) {
				continue; // The search matches substrings; require an exact host.
			}

			$post_id = (int) $row['post_id'];
			$raw     = (string) $row['raw_url'];
			$key     = $post_id . "\n" . $raw;
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;

			$new_raw = self::rewrite_host( $raw, $from, $to );
			if ( null === $new_raw ) {
				++$skipped;
				continue;
			}
			if ( trim( $raw ) === $new_raw ) {
				continue; // Already on the new domain; spaces alone are not a change.
			}

			$type = (string) ( $row['post_type'] ?? '' );
			if ( ! current_user_can( 'edit_post', $post_id ) || ( Site_Sources::is_theme_type( $type ) && ! current_user_can( 'edit_theme_options' ) ) ) {
				++$skipped;
				continue;
			}
			if ( '' !== $fixer->page_builder( $post_id ) ) {
				++$skipped;
				$builder[ $post_id ] = self::post_title( $post_id, (string) ( $row['post_title'] ?? '' ) );
				continue;
			}
			if ( $fixer->replace_url( $post_id, $raw, $new_raw ) ) {
				++$changed;
			} else {
				++$skipped;
			}
		}

		return array(
			'changed'       => $changed,
			'skipped'       => $skipped,
			'builder_pages' => $builder,
		);
	}

	/**
	 * A post's title as plain text, for a reply shown with .text().
	 *
	 * @param int    $post_id  Post id.
	 * @param string $fallback Title from the report row.
	 * @return string
	 */
	private static function post_title( int $post_id, string $fallback ): string {
		$title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' ) );
		if ( '' === $title ) {
			$title = trim( $fallback );
		}
		if ( '' === $title ) {
			/* translators: %d: post ID. */
			$title = sprintf( __( 'Post %d', 'dragon-broken-links' ), $post_id );
		}
		return $title;
	}

	/**
	 * A link with its host replaced by the new domain, or null when the link
	 * is not an http, https or protocol-relative URL on the old host whose
	 * host can be rewritten to exactly the new one.
	 *
	 * Only the scheme, any user info and the host are touched: the path,
	 * query and fragment are kept byte for byte (the spaces a copied link
	 * carries around it are dropped, as browsers drop them). The old www. and
	 * port are dropped: the new domain is written exactly as typed.
	 *
	 * @param string $raw  The link as written in the post.
	 * @param string $from Host to replace, without www. or a port.
	 * @param string $to   New domain as typed, with any www. and port.
	 * @return string|null
	 */
	public static function rewrite_host( string $raw, string $from, string $to ): ?string {
		$url     = trim( $raw );
		$pattern = '#^((?:https?:)?//)([^@/?\#\\\\\s]*@)?(?:www\.)?' . preg_quote( $from, '#' ) . '(:\d+)?(?=[/?\#]|$)#i';
		if ( 1 !== preg_match( $pattern, $url, $m ) ) {
			return null;
		}

		$new_url = $m[1] . ( $m[2] ?? '' ) . $to . substr( $url, strlen( $m[0] ) );
		// A URL written into a single- or double-quoted href/src must not carry
		// a raw quote, matching the single-link editor.
		$new_url = str_replace( array( "'", '"' ), array( '%27', '%22' ), $new_url );

		$host = wp_parse_url( $new_url, PHP_URL_HOST );
		if ( ! is_string( $host ) || strtolower( $host ) !== (string) preg_replace( '#:\d+$#', '', $to ) ) {
			return null;
		}
		return $new_url;
	}

	/**
	 * The reply to a domain replacement.
	 *
	 * @param int               $changed       Links updated.
	 * @param int               $skipped       Links left unchanged.
	 * @param array<int,string> $builder_pages Titles of page-builder pages among the skipped, by post id.
	 * @return string
	 */
	public static function replace_message( int $changed, int $skipped, array $builder_pages = array() ): string {
		/* translators: %s: number of links changed. */
		$message = sprintf( _n( '%s link updated.', '%s links updated.', $changed, 'dragon-broken-links' ), number_format_i18n( $changed ) );
		if ( $skipped > 0 ) {
			$message .= ' ' . sprintf(
				/* translators: %s: number of links not changed. */
				_n(
					'%s link was skipped: it is in a custom field, a comment, a menu or a synced pattern, on a page built with a page builder, in a post you cannot edit, or written in a form whose domain could not be changed safely. Fix it in place.',
					'%s links were skipped: they are in custom fields, comments, menus or synced patterns, on pages built with a page builder, in posts you cannot edit, or written in a form whose domain could not be changed safely. Fix them in place.',
					$skipped,
					'dragon-broken-links'
				),
				number_format_i18n( $skipped )
			);
		}
		if ( ! empty( $builder_pages ) ) {
			$pages  = count( $builder_pages );
			$titles = array_slice( array_values( $builder_pages ), 0, self::MAX_NAMED_PAGES );
			$list   = implode( wp_get_list_item_separator(), $titles );
			$more   = $pages - count( $titles );
			if ( $more > 0 ) {
				$list .= ' ' . sprintf(
					/* translators: %s: number of further items not listed. */
					_n( '(and %s more)', '(and %s more)', $more, 'dragon-broken-links' ),
					number_format_i18n( $more )
				);
			}
			$message .= ' ' . sprintf(
				/* translators: %s: list of page titles. */
				_n(
					'This page is built with a page builder, which keeps its own copy of the content, so fix its links in the builder: %s.',
					'These pages are built with a page builder, which keeps its own copy of the content, so fix their links in the builder: %s.',
					$pages,
					'dragon-broken-links'
				),
				$list
			);
		}
		return $message;
	}

	/**
	 * The reply when no finding is on the domain.
	 *
	 * @param string $from Host searched for.
	 * @return string
	 */
	public static function none_found_message( string $from ): string {
		return sprintf(
			/* translators: %s: domain name. */
			__( 'No links updated: no broken, suspected or needs-review link points to %s. Domain replace only changes links in the report; working links are left alone.', 'dragon-broken-links' ),
			$from
		);
	}

	/**
	 * Dismiss every link in a given state.
	 */
	public function bulk_dismiss(): void {
		check_ajax_referer( self::NONCE, 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'dragon-broken-links' ) ), 403 );
		}

		$state = isset( $_POST['state'] ) && is_string( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
		if ( ! in_array( $state, array( 'broken', 'warning' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Choose which links to dismiss.', 'dragon-broken-links' ) ), 400 );
		}

		$store = $this->store ?? new Url_Store();
		$rows  = self::all_report_rows( $store, array( 'state' => $state ) );

		// A dismissal hides the URL everywhere it appears, so it needs edit
		// rights on every post that carries it; a URL with one post the user
		// cannot edit is skipped.
		$editable = array();
		foreach ( $rows as $row ) {
			$url_id              = (int) $row['url_id'];
			$editable[ $url_id ] = ( $editable[ $url_id ] ?? true ) && current_user_can( 'edit_post', (int) $row['post_id'] );
		}
		$dismissed = 0;
		foreach ( $editable as $url_id => $ok ) {
			if ( $ok ) {
				$store->dismiss_url( (int) $url_id );
				++$dismissed;
			}
		}

		wp_send_json_success(
			array(
				/* translators: %s: number of links dismissed. */
				'message' => sprintf( _n( '%s link dismissed.', '%s links dismissed.', $dismissed, 'dragon-broken-links' ), number_format_i18n( $dismissed ) ),
			)
		);
	}

	/**
	 * Every report row matching the filters, fetched a page at a time so a
	 * large site is not cut off at a fixed page size.
	 *
	 * @param Url_Store           $store   Store.
	 * @param array<string,mixed> $filters Report filters.
	 * @return array<int,array<string,mixed>>
	 */
	public static function all_report_rows( Url_Store $store, array $filters ): array {
		$rows = array();
		for ( $offset = 0; $offset < self::MAX_ROWS; $offset += self::PAGE ) {
			$chunk = $store->report_rows(
				array_merge(
					$filters,
					array(
						'per_page' => self::PAGE,
						'offset'   => $offset,
					)
				)
			);
			$rows  = array_merge( $rows, $chunk );
			if ( count( $chunk ) < self::PAGE ) {
				break;
			}
		}
		return $rows;
	}

	/**
	 * A host, with any port, from a domain or URL a user typed.
	 *
	 * @param string $value Raw value.
	 * @return string
	 */
	public static function host_only( string $value ): string {
		$value = trim( $value );
		if ( false !== strpos( $value, '://' ) ) {
			$host = (string) wp_parse_url( $value, PHP_URL_HOST );
			$port = wp_parse_url( $value, PHP_URL_PORT );
			return null === $port || '' === $host ? $host : $host . ':' . (int) $port;
		}
		// Drop any path typed after the domain.
		return (string) preg_replace( '#/.*$#', '', $value );
	}

	/**
	 * Whether a string is a plain hostname (optionally with a port).
	 *
	 * Refuses anything that is not strictly host characters, so quotes,
	 * spaces and other attribute-breaking bytes never reach a stored href/src.
	 *
	 * @param string $host Candidate host.
	 * @return bool
	 */
	public static function is_valid_host( string $host ): bool {
		if ( '' === $host || strlen( $host ) > 253 ) {
			return false;
		}
		if ( preg_match( '/:(\d+)$/D', $host, $port ) && ( (int) $port[1] < 1 || (int) $port[1] > 65535 ) ) {
			return false;
		}
		return 1 === preg_match(
			'/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*(:\d{1,5})?$/D',
			$host
		);
	}
}
