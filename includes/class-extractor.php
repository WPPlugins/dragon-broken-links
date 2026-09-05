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
	 * Expand synced patterns (core/block references) so the links inside them
	 * are scanned as part of every post that uses them. Bounded so a pattern
	 * that references itself cannot recurse.
	 *
	 * @param string $content Post content.
	 * @param int    $depth   Current nesting depth.
	 * @return string
	 */
	public function expand_synced_patterns( string $content, int $depth = 0 ): string {
		if ( $depth > 2 || ! str_contains( $content, '<!-- wp:block ' ) || ! function_exists( 'parse_blocks' ) ) {
			return $content;
		}

		$out = '';
		foreach ( parse_blocks( $content ) as $block ) {
			if ( 'core/block' !== ( $block['blockName'] ?? '' ) ) {
				$out .= isset( $block['innerHTML'] ) && '' !== $block['innerHTML'] ? serialize_block( $block ) : (string) implode( '', array_filter( (array) ( $block['innerContent'] ?? array() ), 'is_string' ) );
				continue;
			}
			$ref     = (int) ( $block['attrs']['ref'] ?? 0 );
			$pattern = $ref > 0 ? get_post( $ref ) : null;
			// Only a published pattern renders on the front end.
			if ( ! $pattern instanceof \WP_Post || 'wp_block' !== $pattern->post_type || 'publish' !== $pattern->post_status ) {
				continue;
			}
			$out .= $this->expand_synced_patterns( (string) $pattern->post_content, $depth + 1 );
		}
		return $out;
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

		$store = new Url_Store();
		$store->clear_post_occurrences( $post_id );

		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );

		/**
		 * Filter which content sources are scanned for a post. Free scans the
		 * rendered content; Pro adds custom fields and comments.
		 *
		 * @param array<int,string> $sources Source keys.
		 * @param \WP_Post          $post    The post.
		 */
		$sources = apply_filters( 'dragonbrokenlinks_scan_sources', array( 'content' ), $post );

		$content = '';
		if ( in_array( 'content', $sources, true ) ) {
			$content .= $this->expand_synced_patterns( (string) $post->post_content );
		}

		/**
		 * Filter the HTML scanned for a post. Pro appends other sources here -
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

		return $count;
	}
}
