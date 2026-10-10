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
			// phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Native DOMNode property.
			$this->collect( $found, $href, false, trim( $anchor->textContent ), $base_url, $site_host );
		}

		foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
			$src = $img->getAttribute( 'src' );
			$this->collect( $found, $src, true, trim( $img->getAttribute( 'alt' ) ), $base_url, $site_host );
		}

		// Embedded frames and media reference a URL that can rot just like an
		// image; they are recorded as image-type (a "resource", not a link).
		foreach ( array( 'iframe', 'video', 'audio', 'source', 'embed' ) as $tag ) {
			foreach ( $dom->getElementsByTagName( $tag ) as $node ) {
				$this->collect( $found, $node->getAttribute( 'src' ), true, $tag, $base_url, $site_host );
			}
		}

		return $found;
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
	 * Expand synced patterns (core/block references) so the links inside them
	 * are scanned as part of every post that uses them, wherever they sit in
	 * the block tree (inside a Group, Columns and the like, too). Only
	 * following a reference counts against the depth bound, so layout nesting
	 * never stops a pattern from being expanded.
	 *
	 * @param string $content Post content.
	 * @param int    $depth   Current pattern nesting depth.
	 * @return string
	 */
	public function expand_synced_patterns( string $content, int $depth = 0 ): string {
		if ( $depth >= self::MAX_PATTERN_DEPTH || ! str_contains( $content, '<!-- wp:block ' ) || ! $this->can_parse_blocks() ) {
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
	 */
	private function collect( array &$found, string $raw, bool $is_image, string $anchor, string $base_url, string $site_host ): void {
		if ( '' === trim( $raw ) ) {
			return;
		}

		$normalized = Url_Tools::normalize( $raw, $base_url );
		if ( null === $normalized ) {
			return;
		}

		$found[] = array(
			'raw'        => $raw,
			'normalized' => $normalized,
			'type'       => Url_Tools::classify( $normalized, $is_image, $site_host ),
			'anchor'     => $anchor,
			'context'    => mb_substr( '' !== $anchor ? $anchor : $raw, 0, 140 ),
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
			$content .= $this->expand_synced_patterns( (string) $post->post_content );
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
