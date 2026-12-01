<?php
/**
 * The report screen's data: the list of problem addresses and one address
 * with every place it appears.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the JSON the report screen renders, for its first paint and for its
 * AJAX requests alike. Every human string is translated here, with counts in
 * the site's number format, so the screen's script never builds text itself.
 *
 * The list has one row per address (a URL), however many places it appears;
 * a place is one link, in one post, as written there.
 */
class Report_Data {

	/**
	 * Addresses per page.
	 */
	const PER_PAGE = 25;

	/**
	 * Most places sent for one address (the total is sent as well).
	 */
	const PLACES_CAP = 500;

	/**
	 * Sort orders.
	 */
	const SORTS = array( 'used', 'newest', 'az', 'checked', 'problem' );

	/**
	 * Type filters.
	 */
	const TYPES = array( 'all', 'link', 'image', 'embed' );

	/**
	 * Clean list arguments (anything unknown falls back to the default).
	 *
	 * @param array<string,mixed> $args view, q, type, sort, dir, page.
	 * @return array{view:string,q:string,type:string,sort:string,dir:string,page:int}
	 */
	public static function clean_args( array $args ): array {
		$view = (string) ( $args['view'] ?? '' );
		$type = (string) ( $args['type'] ?? '' );
		$sort = (string) ( $args['sort'] ?? '' );
		$sort = in_array( $sort, self::SORTS, true ) ? $sort : 'used';
		$dir  = (string) ( $args['dir'] ?? '' );
		return array(
			'view' => in_array( $view, Url_Store::ADDRESS_VIEWS, true ) ? $view : 'attention',
			'q'    => mb_substr( trim( (string) ( $args['q'] ?? '' ) ), 0, 200 ),
			'type' => in_array( $type, self::TYPES, true ) ? $type : 'all',
			'sort' => $sort,
			'dir'  => in_array( $dir, array( 'asc', 'desc' ), true ) ? $dir : Url_Store::ADDRESS_SORTS[ $sort ],
			'page' => max( 1, (int) ( $args['page'] ?? 1 ) ),
		);
	}

	/**
	 * The list: counts for every view, and one page of addresses.
	 *
	 * @param array<string,mixed> $args view, q, type, sort, dir, page.
	 * @return array<string,mixed>
	 */
	public static function list_payload( array $args ): array {
		$args   = self::clean_args( $args );
		$store  = new Url_Store();
		$counts = $store->address_counts();
		$totals = $store->address_totals( $args );
		$total  = $totals['addresses'];
		$pages  = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page   = min( $args['page'], $pages );

		$rows = array();
		if ( $total > 0 ) {
			$found  = $store->address_rows(
				$args + array(
					'per_page' => self::PER_PAGE,
					'offset'   => ( $page - 1 ) * self::PER_PAGE,
				)
			);
			$single = $store->single_places(
				array_map(
					static fn( $row ) => (int) $row['id'],
					array_filter( $found, static fn( $row ) => 1 === (int) $row['places'] )
				)
			);
			foreach ( $found as $row ) {
				$rows[] = self::row_payload( $row, $single[ (int) $row['id'] ] ?? null );
			}
		}

		$first = ( $page - 1 ) * self::PER_PAGE + 1;
		$last  = min( $total, $page * self::PER_PAGE );

		return array(
			'counts'      => $counts,
			'view_total'  => (int) ( $counts[ $args['view'] ] ?? 0 ),
			'total'       => $total,
			'page'        => $page,
			'pages'       => $pages,
			'per_page'    => self::PER_PAGE,
			'sort'        => $args['sort'],
			'dir'         => $args['dir'],
			'summary'     => $total > 0 ? sprintf(
				/* translators: 1: number of links phrase, e.g. "213 links", 2: number of places phrase, e.g. "551 places". */
				__( '%1$s · %2$s', 'dragon-broken-links' ),
				sprintf(
					/* translators: %s: number of links (addresses). */
					_n( '%s link', '%s links', $total, 'dragon-broken-links' ),
					number_format_i18n( $total )
				),
				self::places_phrase( $totals['places'] )
			) : '',
			'range'       => $pages > 1 ? sprintf(
				/* translators: 1: first row shown, 2: last row shown, 3: total rows. */
				__( '%1$s-%2$s of %3$s', 'dragon-broken-links' ),
				number_format_i18n( $first ),
				number_format_i18n( $last ),
				number_format_i18n( $total )
			) : '',
			'status'      => self::status_line(),
			'has_scanned' => self::has_scanned(),
			'note'        => 'redirected' === $args['view'] ? __( 'These links still work, but every redirect on the way is permanent and ends at a different address. Update a link to point straight there. Temporary redirects, link shorteners and moves that only add https, www or a trailing slash are never listed.', 'dragon-broken-links' ) : '',
			'rows'        => $rows,
		);
	}

	/**
	 * Addresses per view.
	 *
	 * @return array<string,int>
	 */
	public static function counts(): array {
		return ( new Url_Store() )->address_counts();
	}

	/**
	 * One address as a list row, or null when no post links to it any more.
	 *
	 * @param int $url_id URL id.
	 * @return array<string,mixed>|null
	 */
	public static function row( int $url_id ): ?array {
		$store = new Url_Store();
		$row   = $store->address_row( $url_id );
		if ( null === $row ) {
			return null;
		}
		$single = 1 === (int) $row['places'] ? ( $store->single_places( array( $url_id ) )[ $url_id ] ?? null ) : null;
		return self::row_payload( $row, $single );
	}

	/**
	 * Where an address stands after an action, for the screen to update the
	 * row in place.
	 *
	 * @param int $url_id URL id.
	 * @return array<string,mixed>
	 */
	public static function after( int $url_id ): array {
		$url    = ( new Url_Store() )->get_url( $url_id );
		$row    = null !== $url ? self::row( $url_id ) : null;
		$places = null !== $row ? (int) $row['places'] : 0;
		return array(
			'url_id'            => $url_id,
			'exists'            => null !== $row,
			'state'             => null !== $url ? self::state_key( $url ) : '',
			'places'            => $places,
			'places_left_label' => sprintf(
				/* translators: %s: number of places a link still appears. */
				_n( '%s place left', '%s places left', $places, 'dragon-broken-links' ),
				number_format_i18n( $places )
			),
			'row'               => $row,
		);
	}

	/**
	 * One address with every place it appears, for the reading pane.
	 *
	 * @param int $url_id URL id.
	 * @return array<string,mixed>|null Null when no post links to it any more.
	 */
	public static function detail_payload( int $url_id ): ?array {
		$store = new Url_Store();
		$row   = $store->address_row( $url_id );
		if ( null === $row ) {
			return null;
		}

		$state = self::state_key( $row );
		$type  = self::type_key( $row );
		$url   = (string) $row['url'];
		$parts = wp_parse_url( $url );
		$parts = is_array( $parts ) ? $parts : array();
		$path  = (string) ( $parts['path'] ?? '' );
		$path .= isset( $parts['query'] ) ? '?' . $parts['query'] : '';
		$path .= isset( $parts['fragment'] ) ? '#' . $parts['fragment'] : '';
		$host  = (string) ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '' );

		$places_raw = $store->url_places( $url_id, self::PLACES_CAP );
		$total      = count( $places_raw ) < self::PLACES_CAP ? count( $places_raw ) : $store->url_places_count( $url_id );
		self::prime_posts( array_map( static fn( $p ) => (int) $p['post_id'], $places_raw ) );

		$fixer               = new Fixer();
		$places              = array();
		$reader              = self::other_sources_scanned() ? new Extractor() : null;
		self::$content_links = array();
		foreach ( $places_raw as $place ) {
			$places[] = self::place_payload( $place, self::base_type( $row ), $fixer, $reader );
		}

		$final = '';
		if ( 'redirected' === $state && '' !== (string) ( $row['final_url'] ?? '' ) ) {
			$final = Url_Tools::final_target( $url, (string) $row['final_url'] );
		}

		return array(
			'id'               => $url_id,
			'url'              => $url,
			'scheme'           => isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '',
			'host'             => $host,
			'path'             => '' !== $path ? $path : '/',
			'internal'         => self::is_internal( $row ),
			'type'             => $type,
			'type_label'       => self::type_label( $row ),
			'state'            => $state,
			'state_label'      => Labels::state_label( $state ),
			'reason'           => self::reason( $row, $state ),
			'why'              => Labels::explanation( $row, $state, $type ),
			'checked'          => empty( $row['last_checked_at'] ) ? __( 'Not checked yet', 'dragon-broken-links' ) : sprintf(
				/* translators: %s: how long ago, e.g. "29 minutes ago". */
				__( 'Checked %s', 'dragon-broken-links' ),
				self::ago( (string) $row['last_checked_at'] )
			),
			'final_url'        => $final,
			'rule'             => 'excluded' === $state ? self::matching_rule( $url ) : '',
			'suspected'        => 'suspected' === $state ? self::suspected_timing( $row ) : null,
			'places_total'     => $total,
			'places'           => $places,
			'can_redirect'     => self::can_redirect( $row, $state ),
			'redirect_default' => home_url( '/' ),
			'media'            => 'image' === $type && in_array( $state, array( 'broken', 'review' ), true ),
			'suggestion'       => 'broken' === $state ? Upload_Suggest::for_row( $row ) : null,
		);
	}

	/**
	 * A list row.
	 *
	 * @param array<string,mixed>      $row    URL row with places and is_embed.
	 * @param array<string,mixed>|null $single The one post a single-place address is in.
	 * @return array<string,mixed>
	 */
	private static function row_payload( array $row, ?array $single ): array {
		$state  = self::state_key( $row );
		$places = (int) ( $row['places'] ?? 0 );
		$where  = self::places_phrase( $places );
		if ( 1 === $places && is_array( $single ) ) {
			$where = self::place_name( (int) $single['post_id'], (string) $single['post_title'], (string) $single['post_type'] );
		}
		return array(
			'id'          => (int) $row['id'],
			'url'         => (string) $row['url'],
			'display'     => self::display( $row ),
			'internal'    => self::is_internal( $row ),
			'type'        => self::type_key( $row ),
			'type_label'  => self::type_label( $row ),
			'state'       => $state,
			'state_label' => Labels::state_label( $state ),
			'reason'      => self::reason( $row, $state ),
			'places'      => $places,
			'where'       => $where,
			'checked'     => empty( $row['last_checked_at'] ) ? __( 'Not checked yet', 'dragon-broken-links' ) : self::ago( (string) $row['last_checked_at'] ),
		);
	}

	/**
	 * One place for the reading pane.
	 *
	 * @param array<string,mixed> $place From Url_Store::url_places().
	 * @param string              $type  How the address is used outside embeds: link or image.
	 * @param Fixer               $fixer  Fixer (page builder lookups).
	 * @param Extractor|null      $reader Set while custom fields or comments are scanned: places whose link is not in the post's content are found with it.
	 * @return array<string,mixed>
	 */
	private static function place_payload( array $place, string $type, Fixer $fixer, ?Extractor $reader = null ): array {
		$post_id   = (int) $place['post_id'];
		$post_type = (string) $place['post_type'];
		$anchor    = trim( (string) ( $place['anchor_text'] ?? '' ) );
		$open_url  = '';
		$open      = '';
		$edit_url  = '';
		$view_url  = '';
		$how       = '';

		if ( Site_Sources::MENU_ITEM === $post_type ) {
			$kind       = 'menu';
			$kind_label = self::classic_menu_label( $post_id );
			$title      = self::place_name( $post_id, (string) $place['post_title'], $post_type );
			$editable   = false;
			$menu       = Site_Sources::menu_of_item( $post_id );
			if ( null !== $menu && current_user_can( 'edit_theme_options' ) ) {
				$open_url = Site_Sources::menu_edit_url( (int) $menu->term_id );
				$open     = __( 'Edit menu', 'dragon-broken-links' );
				$edit_url = $open_url;
			}
		} else {
			$title   = self::place_name( $post_id, (string) $place['post_title'], $post_type );
			$builder = $fixer->page_builder( $post_id );
			$can     = current_user_can( 'edit_post', $post_id ) && ( ! Site_Sources::is_theme_type( $post_type ) || current_user_can( 'edit_theme_options' ) );
			if ( '' !== $builder ) {
				$kind       = 'builder';
				$kind_label = sprintf(
					/* translators: %s: page builder name, e.g. Elementor. */
					__( '%s page', 'dragon-broken-links' ),
					$builder
				);
				$editable = false;
				if ( current_user_can( 'edit_post', $post_id ) ) {
					$open_url = $fixer->builder_edit_url( $post_id, $builder );
					$open     = '' !== $open_url ? sprintf(
						/* translators: %s: page builder name, e.g. Elementor. */
						__( 'Open in %s', 'dragon-broken-links' ),
						$builder
					) : '';
				}
			} else {
				$editable = $can;
				if ( in_array( $post_type, Site_Sources::SITE_EDITOR_TYPES, true ) ) {
					$kind = 'template';
				} elseif ( 'wp_block' === $post_type ) {
					$kind = 'pattern';
				} elseif ( in_array( $post_type, array( 'post', 'page' ), true ) ) {
					$kind = $post_type;
				} else {
					$kind = 'other';
				}
				$kind_label = self::post_type_label( $post_type );
			}
			if ( $can ) {
				$link     = get_edit_post_link( $post_id, 'raw' );
				$edit_url = is_string( $link ) ? $link : '';
			}
			// A link the scan found in a custom field or a comment is not in
			// the content a fix changes: say where it is and open that.
			if ( $editable && null !== $reader && ! self::in_content( $post_id, (string) $place['raw_url'], $reader ) ) {
				$editable = false;
				$found    = class_exists( Deep_Scan::class ) ? Deep_Scan::locate( $post_id, (string) $place['raw_url'], $reader ) : array( 'source' => '' );
				if ( 'field' === $found['source'] ) {
					$kind       = 'field';
					$kind_label = __( 'Custom field', 'dragon-broken-links' );
					$how        = sprintf(
						/* translators: %s: custom field name. */
						__( 'in the custom field “%s”', 'dragon-broken-links' ),
						$found['field']
					);
					$open_url = $edit_url;
					$open     = '' !== $edit_url ? __( 'Edit post', 'dragon-broken-links' ) : '';
				} elseif ( 'comment' === $found['source'] ) {
					$kind       = 'comment';
					$kind_label = __( 'Comment', 'dragon-broken-links' );
					$how        = '' !== $found['author'] ? sprintf(
						/* translators: %s: comment author name. */
						__( 'in a comment by %s', 'dragon-broken-links' ),
						self::plain( $found['author'] )
					) : __( 'in a comment', 'dragon-broken-links' );
					if ( current_user_can( 'edit_comment', $found['comment_id'] ) ) {
						$comment_link = get_edit_comment_link( $found['comment_id'] );
						$open_url     = is_string( $comment_link ) ? html_entity_decode( $comment_link, ENT_QUOTES, 'UTF-8' ) : '';
						$open         = '' !== $open_url ? __( 'Edit comment', 'dragon-broken-links' ) : '';
					}
				} else {
					$kind       = 'elsewhere';
					$kind_label = __( 'Elsewhere in the post', 'dragon-broken-links' );
					$how        = __( 'not in the post content, so it is changed where it is stored', 'dragon-broken-links' );
					$open_url   = $edit_url;
					$open       = '' !== $edit_url ? __( 'Edit post', 'dragon-broken-links' ) : '';
				}
			}
			// A link the post only shows through a synced pattern is changed in
			// the pattern: offer that instead of a Save that would be refused.
			if ( $editable && 'pattern' !== $kind ) {
				$pattern_id = self::pattern_holding( $post_id, (string) $place['raw_url'], $fixer );
				if ( $pattern_id > 0 ) {
					$editable = false;
					$kind     = 'in_pattern';
					$how      = sprintf(
						/* translators: %s: synced pattern title. */
						__( 'in the synced pattern “%s”, so it changes everywhere the pattern is used', 'dragon-broken-links' ),
						self::place_name( $pattern_id, (string) get_the_title( $pattern_id ), 'wp_block' )
					);
					if ( current_user_can( 'edit_post', $pattern_id ) ) {
						$link     = get_edit_post_link( $pattern_id, 'raw' );
						$open_url = is_string( $link ) ? $link : '';
						$open     = '' !== $open_url ? __( 'Edit pattern', 'dragon-broken-links' ) : '';
					}
				}
			}
			if ( in_array( $kind, array( 'post', 'page', 'other', 'builder', 'in_pattern' ), true ) && 'publish' === (string) ( $place['post_status'] ?? '' ) ) {
				$permalink = get_permalink( $post_id );
				$view_url  = is_string( $permalink ) ? $permalink : '';
			}
		}

		// Each place is described by what it is there: one address can be an
		// embed in one post and a plain link in another.
		$embed = 1 === (int) ( $place['is_embed'] ?? 0 );
		if ( '' === $how && $embed ) {
			$how = '' !== $anchor && ! in_array( strtolower( $anchor ), array( 'iframe', 'video', 'audio', 'source', 'embed' ), true ) ? sprintf(
				/* translators: %s: embed provider name, e.g. YouTube. */
				__( 'embedded from %s', 'dragon-broken-links' ),
				$anchor
			) : __( 'shown as an embed', 'dragon-broken-links' );
		} elseif ( '' === $how && 'link' === $type ) {
			$how = '' !== $anchor ? sprintf(
				/* translators: %s: the link's text. */
				__( 'linked as “%s”', 'dragon-broken-links' ),
				$anchor
			) : __( 'linked with no text', 'dragon-broken-links' );
		} elseif ( '' === $how ) {
			$how = __( 'shown as an image', 'dragon-broken-links' );
		}

		return array(
			'id'         => (int) $place['occurrence_id'],
			'title'      => $title,
			'kind'       => $kind,
			'kind_label' => $kind_label,
			'how'        => $how,
			'embed'      => $embed,
			'editable'   => $editable,
			'edit_url'   => $edit_url,
			'view_url'   => $view_url,
			'open_url'   => $open_url,
			'open_label' => $open,
		);
	}

	/**
	 * Whether custom fields or comments are scanned (by this plugin, or by the
	 * Pro add-on while it is still active), so a place's link may sit outside
	 * the post's content.
	 *
	 * @return bool
	 */
	private static function other_sources_scanned(): bool {
		if ( class_exists( Plugin::class ) && Plugin::pro_addon_active() ) {
			return true;
		}
		return class_exists( Deep_Scan::class ) && ( Deep_Scan::meta_enabled() || Deep_Scan::comments_enabled() );
	}

	/**
	 * Links in each post's own content (synced patterns included), read the
	 * way Fixer::found_outside_content() reads them, by post id.
	 *
	 * @var array<int,array<string,bool>>
	 */
	private static array $content_links = array();

	/**
	 * Whether a link is in a post's own content, where a fix can change it.
	 *
	 * @param int       $post_id Post id.
	 * @param string    $raw_url The link as the scan recorded it.
	 * @param Extractor $reader  Extractor.
	 * @return bool
	 */
	private static function in_content( int $post_id, string $raw_url, Extractor $reader ): bool {
		if ( ! isset( self::$content_links[ $post_id ] ) ) {
			$post  = get_post( $post_id );
			$links = array();
			if ( $post instanceof \WP_Post ) {
				$base_url  = home_url();
				$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );
				foreach ( $reader->extract_links( $reader->expand_synced_patterns( (string) $post->post_content ), $base_url, $site_host ) as $link ) {
					$links[ (string) $link['raw'] ] = true;
				}
			}
			self::$content_links[ $post_id ] = $links;
		}
		return isset( self::$content_links[ $post_id ][ $raw_url ] );
	}

	/**
	 * One sentence on how the address a fix wrote fared on its check, for the
	 * save message ('' while it has not been checked).
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return string
	 */
	public static function new_address_note( array $row ): string {
		$state   = self::state_key( $row );
		$problem = in_array( $state, array( 'broken', 'suspected', 'review' ), true ) ? Labels::problem( $row ) : '';
		switch ( $state ) {
			case 'ok':
			case 'redirected':
				return __( 'The new address works.', 'dragon-broken-links' );
			case 'broken':
				return '' !== $problem
					/* translators: %s: what went wrong, e.g. "No page with this address". */
					? sprintf( __( 'The new address does not work either: %s.', 'dragon-broken-links' ), $problem )
					: __( 'The new address does not work either.', 'dragon-broken-links' );
			case 'suspected':
				if ( (int) ( $row['retry_count'] ?? 0 ) >= 2 ) {
					return '' !== $problem
						/* translators: %s: what went wrong, e.g. "Page not found (404)". */
						? sprintf( __( 'The new address has failed two checks: %s.', 'dragon-broken-links' ), $problem )
						: __( 'The new address has failed two checks.', 'dragon-broken-links' );
				}
				return '' !== $problem
					/* translators: %s: what went wrong, e.g. "Page not found (404)". */
					? sprintf( __( 'The new address failed its first check: %s.', 'dragon-broken-links' ), $problem )
					: __( 'The new address failed its first check.', 'dragon-broken-links' );
			case 'review':
				return '' !== $problem
					/* translators: %s: what went wrong, e.g. "Timed out". */
					? sprintf( __( 'The new address could not be confirmed: %s.', 'dragon-broken-links' ), $problem )
					: __( 'The new address could not be confirmed.', 'dragon-broken-links' );
		}
		return '';
	}

	/**
	 * Which synced pattern holds a link, by the pattern references a post
	 * uses and the link, so a pattern shown in many posts is read once.
	 *
	 * @var array<string,int>
	 */
	private static array $pattern_holders = array();

	/**
	 * The synced pattern a post shows a link through, or 0 when the post can
	 * be fixed here: the link is not in a pattern, or the post also has its
	 * own copy of it, which Save changes. Only posts that use a synced pattern
	 * are read.
	 *
	 * @param int    $post_id Post id.
	 * @param string $raw_url The link as the scan recorded it.
	 * @param Fixer  $fixer   Fixer.
	 * @return int Pattern post id, or 0.
	 */
	private static function pattern_holding( int $post_id, string $raw_url, Fixer $fixer ): int {
		$post    = get_post( $post_id );
		$content = $post instanceof \WP_Post ? (string) $post->post_content : '';
		if ( ! str_contains( $content, '<!-- wp:block ' ) ) {
			return 0;
		}

		// The post's own content, pattern references left out, read the way
		// the scan reads it (navigation and social links included).
		$reader    = new Extractor();
		$own       = preg_replace( '#<!--\s+wp:block\s.*?/-->#s', '', $content );
		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );
		if ( is_string( $own ) ) {
			foreach ( $reader->extract_links( $reader->expand_synced_patterns( $own ), $base_url, $site_host ) as $link ) {
				if ( $raw_url === $link['raw'] ) {
					return 0;
				}
			}
		}

		$refs = preg_match_all( '#<!--\s+wp:block\s.*?/-->#s', $content, $m ) ? implode( "\n", $m[0] ) : '';
		if ( '' === $refs ) {
			return $fixer->synced_pattern_holding( $content, $raw_url );
		}
		$key = md5( $refs ) . '|' . $raw_url;
		if ( ! isset( self::$pattern_holders[ $key ] ) ) {
			self::$pattern_holders[ $key ] = $fixer->synced_pattern_holding( $content, $raw_url );
		}
		return self::$pattern_holders[ $key ];
	}

	/**
	 * How a classic menu item is described: the menu location that shows its
	 * menu, or that no location does (block themes have none), so two menus
	 * with the same name can be told apart.
	 *
	 * @param int $item_id Menu item post id.
	 * @return string
	 */
	private static function classic_menu_label( int $item_id ): string {
		$menu = Site_Sources::menu_of_item( $item_id );
		if ( null !== $menu ) {
			$registered = get_registered_nav_menus();
			foreach ( (array) get_nav_menu_locations() as $location => $menu_id ) {
				if ( (int) $menu_id === (int) $menu->term_id && isset( $registered[ $location ] ) ) {
					return sprintf(
						/* translators: %s: theme menu location name, e.g. Primary Menu. */
						__( 'Classic menu in “%s”', 'dragon-broken-links' ),
						self::plain( (string) $registered[ $location ] )
					);
				}
			}
		}
		return __( 'Classic menu, not in any menu location', 'dragon-broken-links' );
	}

	/**
	 * A post type's singular name.
	 *
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function post_type_label( string $post_type ): string {
		if ( 'post' === $post_type ) {
			return __( 'Post', 'dragon-broken-links' );
		}
		if ( 'page' === $post_type ) {
			return __( 'Page', 'dragon-broken-links' );
		}
		if ( 'wp_block' === $post_type ) {
			return __( 'Synced pattern', 'dragon-broken-links' );
		}
		$object = get_post_type_object( $post_type );
		if ( is_object( $object ) && isset( $object->labels->singular_name ) && '' !== (string) $object->labels->singular_name ) {
			return (string) $object->labels->singular_name;
		}
		return $post_type;
	}

	/**
	 * The name a place is listed under: the post's title, or for a classic
	 * menu item the menu's name.
	 *
	 * @param int    $post_id   Post id.
	 * @param string $title     Post title.
	 * @param string $post_type Post type.
	 * @return string
	 */
	private static function place_name( int $post_id, string $title, string $post_type ): string {
		if ( Site_Sources::MENU_ITEM === $post_type ) {
			$menu = Site_Sources::menu_of_item( $post_id );
			$name = null !== $menu ? self::plain( (string) ( $menu->name ?? '' ) ) : '';
			return '' !== $name ? $name : __( '(no title)', 'dragon-broken-links' );
		}
		$title = self::plain( $title );
		return '' !== $title ? $title : __( '(no title)', 'dragon-broken-links' );
	}

	/**
	 * Stored text as plain text for the screen to show (it escapes on output):
	 * tags dropped and entities such as &amp; decoded.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private static function plain( string $text ): string {
		return trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	/**
	 * "551 places".
	 *
	 * @param int $places Places.
	 * @return string
	 */
	private static function places_phrase( int $places ): string {
		return sprintf(
			/* translators: %s: number of places a link appears. */
			_n( '%s place', '%s places', $places, 'dragon-broken-links' ),
			number_format_i18n( $places )
		);
	}

	/**
	 * The report state key of a URL row: its stored state, with warning as
	 * review and a working link that moved permanently as redirected.
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return string
	 */
	public static function state_key( array $row ): string {
		$state = (string) ( $row['state'] ?? '' );
		if ( 'warning' === $state ) {
			return 'review';
		}
		if ( 'ok' === $state && 1 === (int) ( $row['moved_permanently'] ?? 0 ) && in_array( (string) ( $row['link_type'] ?? '' ), array( 'external', 'image_external' ), true ) ) {
			return 'redirected';
		}
		return $state;
	}

	/**
	 * The type key of a URL row: embed when any of its places is an embed,
	 * otherwise link or image.
	 *
	 * @param array<string,mixed> $row URL row (is_embed from the address queries).
	 * @return string
	 */
	public static function type_key( array $row ): string {
		return 1 === (int) ( $row['is_embed'] ?? 0 ) ? 'embed' : self::base_type( $row );
	}

	/**
	 * How a URL row is used outside embeds: link or image.
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return string
	 */
	private static function base_type( array $row ): string {
		return str_starts_with( (string) ( $row['link_type'] ?? '' ), 'image_' ) ? 'image' : 'link';
	}

	/**
	 * Whether a URL row is on this site.
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return bool
	 */
	private static function is_internal( array $row ): bool {
		return in_array( (string) ( $row['link_type'] ?? '' ), array( 'internal', 'image_internal' ), true );
	}

	/**
	 * "Internal link", "External embed".
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return string
	 */
	private static function type_label( array $row ): string {
		$internal = self::is_internal( $row );
		switch ( self::type_key( $row ) ) {
			case 'embed':
				return $internal ? __( 'Internal embed', 'dragon-broken-links' ) : __( 'External embed', 'dragon-broken-links' );
			case 'image':
				return $internal ? __( 'Internal image', 'dragon-broken-links' ) : __( 'External image', 'dragon-broken-links' );
			default:
				return $internal ? __( 'Internal link', 'dragon-broken-links' ) : __( 'External link', 'dragon-broken-links' );
		}
	}

	/**
	 * How an address is shown in the list: a link on this site by its path,
	 * another site's by its address without "https://".
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return string
	 */
	private static function display( array $row ): string {
		$url = (string) ( $row['url'] ?? '' );
		if ( self::is_internal( $row ) ) {
			$path = (string) preg_replace( '#^[a-z][a-z0-9+.-]*://[^/?\#]*#i', '', $url );
			return '' !== $path ? $path : '/';
		}
		return str_starts_with( strtolower( $url ), 'https://' ) ? substr( $url, 8 ) : $url;
	}

	/**
	 * What is wrong, in a few words, for the list and the reading pane.
	 *
	 * @param array<string,mixed> $row   URL row.
	 * @param string              $state State key.
	 * @return string
	 */
	private static function reason( array $row, string $state ): string {
		switch ( $state ) {
			case 'redirected':
				return sprintf(
					/* translators: %s: the address the link now leads to. */
					__( 'Moves to %s', 'dragon-broken-links' ),
					self::display(
						array(
							'url'       => (string) ( $row['final_url'] ?? '' ),
							'link_type' => 'external',
						)
					)
				);
			case 'excluded':
				return __( 'Excluded by a rule', 'dragon-broken-links' );
			case 'pending':
				return __( 'Not checked yet', 'dragon-broken-links' );
			case 'ok':
				return __( 'Works', 'dragon-broken-links' );
		}

		$problem = Labels::problem( $row );
		if ( 'suspected' === $state ) {
			$twice = (int) ( $row['retry_count'] ?? 0 ) >= 2;
			if ( '' === $problem ) {
				return $twice ? __( 'Failed twice', 'dragon-broken-links' ) : __( 'Failed once', 'dragon-broken-links' );
			}
			return $twice
				/* translators: %s: what went wrong, e.g. "Page not found (404)". */
				? sprintf( __( 'Failed twice: %s', 'dragon-broken-links' ), $problem )
				/* translators: %s: what went wrong, e.g. "Page not found (404)". */
				: sprintf( __( 'Failed once: %s', 'dragon-broken-links' ), $problem );
		}
		if ( 'dismissed' === $state && '' === $problem ) {
			return __( 'Dismissed', 'dragon-broken-links' );
		}
		return $problem;
	}

	/**
	 * "29 minutes ago" for a UTC MySQL datetime ("just now" under a minute).
	 *
	 * @param string $mysql_utc Datetime.
	 * @return string
	 */
	public static function ago( string $mysql_utc ): string {
		$time = strtotime( $mysql_utc . ' UTC' );
		if ( false === $time ) {
			return '';
		}
		if ( time() - $time < MINUTE_IN_SECONDS ) {
			return __( 'just now', 'dragon-broken-links' );
		}
		return sprintf(
			/* translators: %s: human-readable time difference, e.g. "3 hours". */
			__( '%s ago', 'dragon-broken-links' ),
			human_time_diff( $time, time() )
		);
	}

	/**
	 * When a suspected link was last checked and when it is checked next.
	 *
	 * @param array<string,mixed> $row URL row.
	 * @return array{failed:int,threshold:int,first:string,next:string,after:string}
	 */
	private static function suspected_timing( array $row ): array {
		$policy    = Checker::policy();
		$threshold = max( 2, (int) $policy['retry_threshold'] );
		$failed    = max( 1, min( $threshold - 1, (int) ( $row['retry_count'] ?? 1 ) ) );
		$next      = empty( $row['next_check_at'] ) ? false : strtotime( (string) $row['next_check_at'] . ' UTC' );

		if ( false === $next || $next <= time() ) {
			$next_label = __( 'any time now', 'dragon-broken-links' );
		} else {
			$next_label = sprintf(
				/* translators: %s: human-readable time difference, e.g. "5 hours". */
				__( 'in about %s', 'dragon-broken-links' ),
				human_time_diff( time(), $next )
			);
		}

		$after = '';
		if ( $failed + 1 < $threshold ) {
			$after = sprintf(
				/* translators: %s: human-readable time difference, e.g. "6 hours". */
				__( 'about %s after that', 'dragon-broken-links' ),
				human_time_diff( 0, max( 60, (int) $policy['retry_backoff'] ) )
			);
		}

		return array(
			'failed'    => $failed,
			'threshold' => $threshold,
			'first'     => empty( $row['last_checked_at'] ) ? '' : self::ago( (string) $row['last_checked_at'] ),
			'next'      => $next_label,
			'after'     => $after,
		);
	}

	/**
	 * The excluded-addresses rule (Settings) that matches a URL, or ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	private static function matching_rule( string $url ): string {
		$rules = Exclusions::parse( (string) ( Settings::get()['exclusions'] ?? '' ) )['rules'];
		foreach ( $rules as $rule ) {
			if ( Exclusions::matches( Exclusions::compile( array( $rule ) ), $url ) ) {
				return $rule;
			}
		}
		return '';
	}

	/**
	 * Whether the reading pane offers Create redirect: a broken link on this
	 * site with its own path, Redirect Manager active, for administrators.
	 *
	 * @param array<string,mixed> $row   URL row.
	 * @param string              $state State key.
	 * @return bool
	 */
	private static function can_redirect( array $row, string $state ): bool {
		if ( 'broken' !== $state || 'internal' !== (string) ( $row['link_type'] ?? '' ) ) {
			return false;
		}
		if ( ! current_user_can( 'manage_options' ) || ! Redirect_Bridge::available() ) {
			return false;
		}
		$url  = (string) $row['url'];
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		return '' === (string) wp_parse_url( $url, PHP_URL_QUERY ) && ! in_array( rtrim( $path, '/' ), array( '', '/index.php' ), true );
	}

	/**
	 * The report header's status line.
	 *
	 * @return string
	 */
	public static function status_line(): string {
		if ( ! self::has_scanned() ) {
			return '';
		}
		$posts = ( new Scanner() )->posts_counts();
		$last  = (int) get_option( Scanner::LAST_SCAN_OPTION, 0 );
		if ( $last > 0 ) {
			return sprintf(
				/* translators: 1: when the last scan finished, e.g. "2 hours ago", 2: number of posts and pages phrase. */
				__( 'Last scan %1$s · %2$s', 'dragon-broken-links' ),
				time() - $last < MINUTE_IN_SECONDS ? __( 'just now', 'dragon-broken-links' ) : sprintf(
					/* translators: %s: human-readable time difference, e.g. "3 hours". */
					__( '%s ago', 'dragon-broken-links' ),
					human_time_diff( $last, time() )
				),
				sprintf(
					/* translators: %s: number of published posts, pages and other content scanned. */
					_n( '%s post or page', '%s posts and pages', $posts['total'], 'dragon-broken-links' ),
					number_format_i18n( $posts['total'] )
				)
			);
		}
		return sprintf(
			/* translators: 1: posts and pages read so far, 2: total. */
			_n( 'Scanned %1$s of %2$s post or page', 'Scanned %1$s of %2$s posts and pages', $posts['total'], 'dragon-broken-links' ),
			number_format_i18n( $posts['scanned'] ),
			number_format_i18n( $posts['total'] )
		);
	}

	/**
	 * Whether a scan has read anything on this site yet.
	 *
	 * @return bool
	 */
	public static function has_scanned(): bool {
		// Links stored from post saves before any scan do not count: the
		// report would claim every checked link works. Settings changes and
		// a theme switch rewind the cursor but keep the last-scan time, and
		// an upgrade from a version that did not record it sets it from the
		// latest check (Installer::remember_last_scan()).
		return (int) get_option( Scanner::LAST_SCAN_OPTION, 0 ) > 0 || (int) get_option( Scanner::CURSOR_OPTION, 0 ) > 0;
	}

	/**
	 * Load the posts and their meta in two queries rather than one each.
	 *
	 * @param array<int,int> $post_ids Post ids.
	 */
	private static function prime_posts( array $post_ids ): void {
		$post_ids = array_values( array_unique( array_filter( $post_ids ) ) );
		if ( empty( $post_ids ) ) {
			return;
		}
		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $post_ids, false, true );
		}
	}
}
