<?php
/**
 * Extracts links and images from post content.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Parses HTML content into link occurrences and stores them.
 *
 * extract_links() is pure (DOMDocument only) and unit-tested; extract_from_post()
 * wires it to the post store.
 */
class Extractor {

	/**
	 * Parse a chunk of HTML into link descriptors.
	 *
	 * @param string $content   HTML content.
	 * @param string $base_url  Site base URL for resolving relative links.
	 * @param string $site_host Site host for internal/external classification.
	 * @return array<int,array<string,mixed>> Each: raw, normalized, type, anchor, context, is_image.
	 */
	public function extract_links( string $content, string $base_url, string $site_host ): array {
		$content = trim( $content );
		if ( '' === $content ) {
			return array();
		}

		$dom      = new \DOMDocument();
		$previous = libxml_use_internal_errors( true );
		// Wrap so DOMDocument treats the fragment as UTF-8 and does not inject a doctype we care about.
		$dom->loadHTML(
			'<?xml encoding="utf-8"?><div>' . $content . '</div>',
			LIBXML_NOWARNING | LIBXML_NOERROR
		);
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		$found = array();

		foreach ( $dom->getElementsByTagName( 'a' ) as $anchor ) {
			$href = $anchor->getAttribute( 'href' );
			// A navigation or social block whose address is checked in the form
			// WordPress renders it keeps its own value as the occurrence's raw
			// URL. Honoured only when that value really renders as this href.
			$stored = null;
			if ( $anchor->hasAttribute( self::STORED_ATTR ) ) {
				$value = $anchor->getAttribute( self::STORED_ATTR );
				$kind  = 'social' === $anchor->getAttribute( self::KIND_ATTR ) ? 'social' : 'navigation';
				if ( self::rendered_url( $value, $kind ) === $href ) {
					$stored = $value;
				}
			}
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMNode property.
			$this->collect( $found, $href, false, trim( $anchor->textContent ), $base_url, $site_host, $stored );
		}

		foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
			$src = $img->getAttribute( 'src' );
			$this->collect( $found, $src, true, trim( $img->getAttribute( 'alt' ) ), $base_url, $site_host );
		}

		// Embedded frames and media reference a URL that can rot just like an
		// image; they are recorded as image-type (a "resource", not a link),
		// with EMBED_MARKER at the start of their context so the report can
		// tell them from images.
		foreach ( array( 'iframe', 'video', 'audio', 'source', 'embed' ) as $tag ) {
			foreach ( $dom->getElementsByTagName( $tag ) as $node ) {
				$this->collect( $found, $node->getAttribute( 'src' ), true, $tag, $base_url, $site_host, null, true );
			}
		}

		// Embed blocks (see embed_block_html()): one embed each, named by
		// its provider.
		foreach ( $dom->getElementsByTagName( self::EMBED_TAG ) as $node ) {
			$this->collect( $found, $node->getAttribute( 'src' ), true, $node->getAttribute( 'data-provider' ), $base_url, $site_host, null, true );
		}

		return $found;
	}

	/**
	 * Start of the stored context of an embedded frame or media element (an
	 * iframe, video, audio, source or embed). No other context can start with
	 * it in any letter case (see without_marker()), so the report tells embeds
	 * from images reliably whatever their alt text says.
	 */
	const EMBED_MARKER = '[embed]';

	/**
	 * A context with any leading EMBED_MARKER removed, in any letter case.
	 *
	 * @param string $context Context.
	 * @return string
	 */
	private static function without_marker( string $context ): string {
		while ( 0 === stripos( $context, self::EMBED_MARKER ) ) {
			$context = substr( $context, strlen( self::EMBED_MARKER ) );
		}
		return $context;
	}

	/**
	 * Deepest chain of synced patterns followed (a pattern inside a pattern
	 * inside a pattern). Bounds a pattern that references itself.
	 */
	const MAX_PATTERN_DEPTH = 3;

	/**
	 * Patterns followed by the current expansion, by id (see synced_patterns_in()).
	 *
	 * @var array<int,string>
	 */
	private array $followed = array();

	/**
	 * Every published synced pattern a piece of content renders, directly or
	 * through another pattern, found with the same walk the scan uses.
	 *
	 * @param string $content Post content.
	 * @return array<int,string> Pattern content by pattern post id.
	 */
	public function synced_patterns_in( string $content ): array {
		$this->followed = array();
		$this->expand_synced_patterns( $content );
		$found          = $this->followed;
		$this->followed = array();
		return $found;
	}

	/**
	 * Blocks whose link lives only in a block attribute: the block is saved
	 * without markup and WordPress builds the link when the page is shown.
	 */
	const ATTRIBUTE_LINK_BLOCKS = array( 'core/navigation-link', 'core/navigation-submenu', 'core/social-link' );

	/**
	 * Whether content holds a synced pattern reference or an attribute-only
	 * link block, so it has to go through the block parser to be read.
	 *
	 * @param string $content Content.
	 * @return bool
	 */
	private static function has_block_work( string $content ): bool {
		foreach ( array( '<!-- wp:block ', '<!-- wp:navigation-link ', '<!-- wp:navigation-submenu ', '<!-- wp:social-link ', '<!-- wp:embed ', '<!-- wp:core-embed/' ) as $marker ) {
			if ( str_contains( $content, $marker ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * An anchor standing in for an attribute-only link block (a navigation
	 * link, submenu or social icon), so the link is read like any other. The
	 * address checked is the one WordPress renders (see rendered_url()); the
	 * attribute value itself is recorded as the raw URL, which is what the
	 * fixer matches.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return string
	 */
	private static function attribute_link_html( array $block ): string {
		$url = $block['attrs']['url'] ?? '';
		if ( ! is_string( $url ) || '' === trim( $url ) ) {
			return '';
		}
		$kind = 'core/social-link' === ( $block['blockName'] ?? '' ) ? 'social' : 'navigation';
		$href = self::rendered_url( $url, $kind );
		if ( null === $href ) {
			return '';
		}
		$label = $block['attrs']['label'] ?? '';
		$label = is_string( $label ) ? wp_strip_all_tags( $label ) : '';
		$attrs = ' href="' . htmlspecialchars( $href, ENT_QUOTES, 'UTF-8' ) . '"';
		if ( $href !== $url ) {
			$attrs .= ' ' . self::STORED_ATTR . '="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '" ' . self::KIND_ATTR . '="' . $kind . '"';
		}
		return '<a' . $attrs . '>' . htmlspecialchars( $label, ENT_QUOTES, 'UTF-8' ) . '</a>';
	}

	/**
	 * Element standing in for an embed block in the HTML the scan reads.
	 */
	const EMBED_TAG = 'dragonbrokenlinks-embed';

	/**
	 * Whether a parsed block is an embed block (core/embed, or a legacy
	 * core-embed/* block).
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return bool
	 */
	public static function is_embed_block( array $block ): bool {
		$name = (string) ( $block['blockName'] ?? '' );
		return 'core/embed' === $name || str_starts_with( $name, 'core-embed/' );
	}

	/**
	 * The address an embed block shows: its url attribute, or the address
	 * line in its wrapper when the attribute is missing ('' when neither).
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return string
	 */
	public static function embed_url( array $block ): string {
		$url = $block['attrs']['url'] ?? '';
		if ( is_string( $url ) && '' !== trim( $url ) ) {
			return trim( $url );
		}
		$html = (string) ( $block['innerHTML'] ?? '' );
		// The wrapper line, or in the oldest embed blocks the line straight
		// inside the figure.
		if ( preg_match( '#<div class="wp-block-embed__wrapper">\s*([^<\s]+)\s*</div>#', $html, $m )
			|| preg_match( '#<figure\b[^>]*>\s*([^<\s]+)\s*</figure>#', $html, $m ) ) {
			return html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return '';
	}

	/**
	 * Providers whose names read differently from their slug.
	 */
	const PROVIDER_NAMES = array(
		'youtube'     => 'YouTube',
		'vimeo'       => 'Vimeo',
		'tiktok'      => 'TikTok',
		'soundcloud'  => 'SoundCloud',
		'spotify'     => 'Spotify',
		'twitter'     => 'X',
		'wordpress'   => 'WordPress',
		'dailymotion' => 'Dailymotion',
		'flickr'      => 'Flickr',
		'ted'         => 'TED',
	);

	/**
	 * The element an embed block is read as: its address, named by its
	 * provider (the block's providerNameSlug, a legacy block's name, or the
	 * address's host).
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @return string
	 */
	private static function embed_block_html( array $block ): string {
		$url = self::embed_url( $block );
		if ( '' === $url ) {
			return '';
		}
		$slug = $block['attrs']['providerNameSlug'] ?? '';
		$slug = is_string( $slug ) && '' !== $slug ? $slug : (string) preg_replace( '#^core-embed/#', '', (string) ( $block['blockName'] ?? '' ) );
		$slug = 'core/embed' === $slug ? '' : strtolower( $slug );
		if ( '' !== $slug ) {
			$name = self::PROVIDER_NAMES[ $slug ] ?? ucfirst( str_replace( '-', ' ', $slug ) );
		} else {
			$name = (string) preg_replace( '#^www\.#', '', strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) );
		}
		return '<' . self::EMBED_TAG . ' src="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '" data-provider="' . htmlspecialchars( $name, ENT_QUOTES, 'UTF-8' ) . '"></' . self::EMBED_TAG . '>';
	}

	/**
	 * Attribute naming the block's own address when the address checked
	 * differs from it (see rendered_url()), so the occurrence keeps the
	 * stored value the fixer matches.
	 */
	const STORED_ATTR = 'data-dragonbrokenlinks-stored';

	/**
	 * Attribute naming the kind of block the stored address came from.
	 */
	const KIND_ATTR = 'data-dragonbrokenlinks-kind';

	/**
	 * The address WordPress links to for a navigation or social block's url
	 * attribute, or null when it is not a web address to check.
	 *
	 * - An email address is rendered as a mailto: link: not checked.
	 * - A social icon without a scheme (and not // or #) gets https://, as
	 *   the block's render callback adds it.
	 * - A navigation link or submenu goes through esc_url(), which adds
	 *   http:// to a value with no ":" that does not start with /, # or ?
	 *   (nor name a .php file).
	 *
	 * @param string $url  The block's url attribute.
	 * @param string $kind social|navigation.
	 * @return string|null
	 */
	public static function rendered_url( string $url, string $kind ): ?string {
		$url = trim( $url );
		if ( '' === $url || is_email( $url ) ) {
			return null;
		}
		if ( 'social' === $kind ) {
			if ( '' === (string) wp_parse_url( $url, PHP_URL_SCHEME ) && ! str_starts_with( $url, '//' ) && ! str_starts_with( $url, '#' ) ) {
				return 'https://' . $url;
			}
			return $url;
		}
		if ( ! str_contains( $url, ':' ) && ! in_array( $url[0], array( '/', '#', '?' ), true ) && ! preg_match( '/^[a-z0-9-]+?\.php/i', $url ) ) {
			return 'http://' . $url;
		}
		return $url;
	}

	/**
	 * The HTML the scan reads from a post itself (its own sources come on
	 * top through dragonbrokenlinks_scan_content): a classic menu item's
	 * custom link, nothing for a template of a theme that is not active, and
	 * otherwise the content with synced patterns expanded and attribute-only
	 * link blocks written out as anchors.
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	public function content_html( \WP_Post $post ): string {
		if ( Site_Sources::MENU_ITEM === $post->post_type ) {
			return Site_Sources::menu_item_html( $post );
		}
		if ( ! Site_Sources::is_live( $post ) ) {
			return '';
		}
		return $this->expand_synced_patterns( (string) $post->post_content );
	}

	/**
	 * Expand synced patterns (core/block references) so the links inside them
	 * are scanned as part of every post that uses them, wherever they sit in
	 * the block tree (inside a Group, Columns and the like, too), and write
	 * out navigation and social links, which live only in block attributes. Only
	 * following a reference counts against the depth bound, so layout nesting
	 * never stops a pattern from being expanded.
	 *
	 * @param string $content Post content.
	 * @param int    $depth   Current pattern nesting depth.
	 * @return string
	 */
	public function expand_synced_patterns( string $content, int $depth = 0 ): string {
		if ( $depth >= self::MAX_PATTERN_DEPTH || ! self::has_block_work( $content ) || ! $this->can_parse_blocks() ) {
			return $content;
		}

		$out = '';
		foreach ( $this->parse_content_blocks( $content ) as $block ) {
			$out .= $this->render_block_html( $block, $depth );
		}
		return $out;
	}

	/**
	 * The HTML of one parsed block with every synced pattern inside it
	 * expanded. Block delimiters are dropped: only the markup matters for link
	 * extraction.
	 *
	 * @param array<string,mixed> $block Parsed block.
	 * @param int                 $depth Current pattern nesting depth.
	 * @return string
	 */
	private function render_block_html( array $block, int $depth ): string {
		if ( 'core/block' === ( $block['blockName'] ?? '' ) ) {
			$ref     = (int) ( $block['attrs']['ref'] ?? 0 );
			$pattern = $this->synced_pattern_content( $ref );
			if ( null === $pattern ) {
				return '';
			}
			$this->followed[ $ref ] = $pattern;
			return $this->expand_synced_patterns( $pattern, $depth + 1 );
		}

		$inner = array_values( (array) ( $block['innerBlocks'] ?? array() ) );
		$html  = '';
		$next  = 0;
		foreach ( (array) ( $block['innerContent'] ?? array() ) as $chunk ) {
			if ( is_string( $chunk ) ) {
				$html .= $chunk;
			} elseif ( isset( $inner[ $next ] ) && is_array( $inner[ $next ] ) ) {
				$html .= $this->render_block_html( $inner[ $next ], $depth );
				++$next;
			}
		}
		if ( '' === $html && empty( $block['innerContent'] ) && isset( $block['innerHTML'] ) ) {
			$html = (string) $block['innerHTML'];
		}
		if ( in_array( $block['blockName'] ?? '', self::ATTRIBUTE_LINK_BLOCKS, true ) ) {
			$html .= self::attribute_link_html( $block );
		}
		if ( self::is_embed_block( $block ) ) {
			$html .= self::embed_block_html( $block );
		}
		return $html;
	}

	/**
	 * Whether the block parser is available.
	 *
	 * @return bool
	 */
	protected function can_parse_blocks(): bool {
		return function_exists( 'parse_blocks' );
	}

	/**
	 * Parse content into blocks.
	 *
	 * @param string $content Content.
	 * @return array<int,array<string,mixed>>
	 */
	protected function parse_content_blocks( string $content ): array {
		return parse_blocks( $content );
	}

	/**
	 * The content of a published synced pattern, or null when the reference
	 * does not point at one (only a published pattern renders on the front end).
	 *
	 * @param int $ref Pattern post id.
	 * @return string|null
	 */
	protected function synced_pattern_content( int $ref ): ?string {
		$pattern = $ref > 0 ? get_post( $ref ) : null;
		if ( ! $pattern instanceof \WP_Post || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status ) {
			return null;
		}
		return (string) $pattern->post_content;
	}

	/**
	 * Normalize, classify and append one link if checkable.
	 *
	 * @param array<int,array<string,mixed>> $found     Accumulator (by reference).
	 * @param string                          $raw       Raw href/src.
	 * @param bool                            $is_image  Whether from an <img>.
	 * @param string                          $anchor    Anchor/alt text.
	 * @param string                          $base_url  Base URL.
	 * @param string                          $site_host Site host.
	 * @param string|null                     $stored    The value as stored in the content, when it differs from the address checked.
	 * @param bool                            $embed     Whether from an embedded frame or media element.
	 */
	private function collect( array &$found, string $raw, bool $is_image, string $anchor, string $base_url, string $site_host, ?string $stored = null, bool $embed = false ): void {
		if ( '' === trim( $raw ) ) {
			return;
		}

		$normalized = Url_Tools::normalize( $raw, $base_url );
		if ( null === $normalized ) {
			return;
		}

		$found[] = array(
			'raw'        => $stored ?? $raw,
			'normalized' => $normalized,
			'type'       => Url_Tools::classify( $normalized, $is_image, $site_host ),
			'anchor'     => $anchor,
			'context'    => $embed ? self::EMBED_MARKER . $anchor : mb_substr( self::without_marker( '' !== $anchor ? $anchor : $raw ), 0, 140 ),
			'is_image'   => $is_image,
		);
	}

	/**
	 * The content sources scanned for a post.
	 *
	 * @param \WP_Post $post The post.
	 * @return array<int,string>
	 */
	private function scan_sources( \WP_Post $post ): array {
		/**
		 * Filter which content sources are scanned for a post. Free scans the
		 * rendered content; add-ons can add their own source keys.
		 *
		 * @param array<int,string> $sources Source keys.
		 * @param \WP_Post          $post    The post.
		 */
		return (array) apply_filters( 'dragonbrokenlinks_scan_sources', array( 'content' ), $post );
	}

	/**
	 * The HTML the scan reads from a post's other sources (what add-ons append
	 * through dragonbrokenlinks_scan_content: custom fields, comments), without
	 * the post content itself.
	 *
	 * @param \WP_Post $post The post.
	 * @return string
	 */
	public function other_sources_content( \WP_Post $post ): string {
		/** This filter is documented in includes/class-extractor.php */
		return (string) apply_filters( 'dragonbrokenlinks_scan_content', '', $post, $this->scan_sources( $post ) );
	}

	/**
	 * Extract a post's links into the store, replacing its previous occurrences.
	 *
	 * @param int $post_id Post id.
	 * @return int Number of occurrences recorded.
	 */
	public function extract_from_post( int $post_id ): int {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return 0;
		}

		$store    = new Url_Store();
		$previous = $store->remove_post_occurrences( $post_id );

		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );

		$sources = $this->scan_sources( $post );

		$content = '';
		if ( in_array( 'content', $sources, true ) ) {
			$content .= $this->content_html( $post );
		}

		/**
		 * Filter the HTML scanned for a post. The deep scan appends other sources here -
		 * custom fields, comments and the like - so their links are found on both
		 * the save and the batch-scan paths.
		 *
		 * @param string             $content The content to scan.
		 * @param \WP_Post           $post    The post.
		 * @param array<int,string>  $sources The active source keys.
		 */
		$content = (string) apply_filters( 'dragonbrokenlinks_scan_content', $content, $post, $sources );

		$count = 0;
		foreach ( $this->extract_links( $content, $base_url, $site_host ) as $link ) {
			$url_id = $store->upsert_url( $link['normalized'], $link['type'] );
			$store->add_occurrence( $url_id, $post_id, $link['raw'], (string) $link['anchor'], (string) $link['context'] );
			++$count;
		}

		// Only now drop the URLs this post no longer links to (and no other
		// post does): a URL still in the post kept its row, state and history.
		$store->purge_orphan_urls( $previous );

		return $count;
	}
}
