<?php
/**
 * Block-aware content mutation: edit or remove a link in a post.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Rewrites links inside post content safely.
 *
 * Block content stores a URL in two places - the block-comment attributes and
 * the rendered HTML. parse_blocks() decodes the attributes to a plain array, so
 * replacing the URL there and in the innerHTML and letting serialize_blocks()
 * re-encode keeps both in sync and never produces the "invalid content" block
 * validation error. Classic content arrives as a single freeform block, so one
 * code path covers both.
 */
class Fixer {

	/**
	 * Set when PCRE gave up on a chunk during the current fix (a URL long
	 * enough to exceed the compiled pattern size, or the anchor pattern's
	 * scan to the closing tag exhausting the backtrack limit). A null result
	 * must never be written back: it would serialize as an empty block.
	 *
	 * @var bool
	 */
	private bool $regex_failed = false;

	/**
	 * What the last remove_link() took out: embed blocks and unlinked links.
	 *
	 * @var array{embeds:int,links:int}
	 */
	private array $removed = array(
		'embeds' => 0,
		'links'  => 0,
	);

	/**
	 * Replace every occurrence of a URL in a post's content.
	 *
	 * @param int    $post_id Post id.
	 * @param string $old_url The URL to replace (as stored/rendered).
	 * @param string $new_url Its replacement.
	 * @return bool True if a change was written.
	 */
	public function replace_url( int $post_id, string $old_url, string $new_url ): bool {
		if ( '' === $old_url || $old_url === $new_url ) {
			return false;
		}
		$this->regex_failed = false;

		$post = get_post( $post_id );
		if ( ! self::fixable( $post ) || '' !== $this->page_builder( $post_id ) ) {
			return false;
		}

		$count  = 0;
		$blocks = $this->parse_content_blocks( (string) $post->post_content );
		$blocks = $this->replace_in_blocks( $blocks, $old_url, $new_url, $count );

		if ( 0 === $count || $this->regex_failed ) {
			return false;
		}

		if ( ! $this->save( $post_id, serialize_blocks( $blocks ) ) ) {
			return false;
		}
		$this->after_fix( $post_id, $old_url, 'edit' );
		return true;
	}

	/**
	 * Remove the link around a URL (keep the linked text/image), and scrub any
	 * block attribute that pointed at it.
	 *
	 * @param int    $post_id Post id.
	 * @param string $old_url The URL to unlink.
	 * @return bool True if a change was written.
	 */
	public function remove_link( int $post_id, string $old_url ): bool {
		if ( '' === $old_url ) {
			return false;
		}
		$this->regex_failed = false;

		$post = get_post( $post_id );
		if ( ! self::fixable( $post ) || '' !== $this->page_builder( $post_id ) ) {
			return false;
		}

		$this->removed = array(
			'embeds' => 0,
			'links'  => 0,
		);
		$count         = 0;
		$blocks        = $this->parse_content_blocks( (string) $post->post_content );
		// A navigation link, submenu or social icon is the link itself: it
		// cannot be unlinked while keeping its text, so a remove of its
		// address is refused (the report says so) rather than half done.
		if ( self::attribute_link_in( $blocks, $old_url ) ) {
			return false;
		}
		// An embed block is the embed itself: removing it takes the block out.
		$blocks        = $this->remove_embed_blocks( $blocks, $old_url, $count );
		$embeds        = $count;
		$blocks        = $this->unlink_in_blocks( $blocks, $old_url, $count );
		$this->removed = array(
			'embeds' => $embeds,
			'links'  => $count - $embeds,
		);

		if ( 0 === $count || $this->regex_failed ) {
			return false;
		}

		if ( ! $this->save( $post_id, serialize_blocks( $blocks ) ) ) {
			return false;
		}
		$this->after_fix( $post_id, $old_url, 'remove' );
		return true;
	}

	/**
	 * What the last successful remove_link() took out.
	 *
	 * @return array{embeds:int,links:int}
	 */
	public function last_removed(): array {
		return $this->removed;
	}

	/**
	 * Put a post's content back to what it was before a fix (the report's
	 * Undo), through the same save as the fix itself so revisions and kses
	 * handling match. The caller has checked the content is still exactly
	 * what the fix wrote and that the user may edit the post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $content The content as it was before the fix.
	 * @return bool True if the post was written.
	 */
	public function restore_content( int $post_id, string $content ): bool {
		$post = get_post( $post_id );
		if ( ! self::fixable( $post ) || '' !== $this->page_builder( $post_id ) ) {
			return false;
		}
		return $this->save( $post_id, $content );
	}

	/**
	 * Whether a post's links can be changed here. A classic menu item is
	 * not: its link is in the menu's own data, changed under Appearance >
	 * Menus (its content is a description, which a fix must not touch).
	 *
	 * @param mixed $post Post.
	 * @return bool
	 */
	private static function fixable( $post ): bool {
		return $post instanceof \WP_Post && Site_Sources::MENU_ITEM !== $post->post_type;
	}

	/**
	 * Whether a link is the address of a navigation link, submenu or social
	 * icon block, which keeps it only in its attributes. Such a link can be
	 * edited, but not removed while keeping its text: the block is the link.
	 *
	 * @param string $content Post content.
	 * @param string $raw_url The link exactly as the scan recorded it.
	 * @return bool
	 */
	public function is_block_attribute_link( string $content, string $raw_url ): bool {
		if ( '' === $raw_url ) {
			return false;
		}
		return self::attribute_link_in( $this->parse_content_blocks( $content ), $raw_url );
	}

	/**
	 * Parse content into blocks. Isolated for testing.
	 *
	 * @param string $content Content.
	 * @return array<int,array<string,mixed>>
	 */
	protected function parse_content_blocks( string $content ): array {
		return function_exists( 'parse_blocks' ) ? parse_blocks( $content ) : array();
	}

	/**
	 * Walk parsed blocks for an attribute-only link block holding a URL.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Parsed blocks.
	 * @param string                         $raw_url URL.
	 * @return bool
	 */
	public static function attribute_link_in( array $blocks, string $raw_url ): bool {
		foreach ( $blocks as $block ) {
			if ( in_array( $block['blockName'] ?? '', Extractor::ATTRIBUTE_LINK_BLOCKS, true ) && ( $block['attrs']['url'] ?? null ) === $raw_url ) {
				return true;
			}
			if ( ! empty( $block['innerBlocks'] ) && self::attribute_link_in( (array) $block['innerBlocks'], $raw_url ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The page builder that renders a post from its own stored copy of the
	 * content, or '' when the post content is what visitors see. A fix written
	 * to post_content would not reach such a page, and the builder's next save
	 * would put the old link back. Once the builder is deactivated its pages
	 * render from post_content again, so they are fixed as usual.
	 *
	 * @param int $post_id Post id.
	 * @return string Builder name, or ''.
	 */
	public function page_builder( int $post_id ): string {
		if ( $this->builder_active( 'ELEMENTOR_VERSION' ) && 'builder' === get_post_meta( $post_id, '_elementor_edit_mode', true ) ) {
			return 'Elementor';
		}
		if ( $this->builder_active( 'FL_BUILDER_VERSION' ) && ! empty( get_post_meta( $post_id, '_fl_builder_enabled', true ) ) ) {
			return 'Beaver Builder';
		}
		if ( $this->builder_active( 'BRICKS_VERSION' ) && 'bricks' === get_post_meta( $post_id, '_bricks_editor_mode', true ) ) {
			return 'Bricks';
		}
		return '';
	}

	/**
	 * Where to edit a page in its builder: the same addresses the builders
	 * link to themselves.
	 *
	 * @param int    $post_id Post id.
	 * @param string $builder Builder name from page_builder().
	 * @return string URL, or '' when there is none.
	 */
	public function builder_edit_url( int $post_id, string $builder ): string {
		if ( 'Elementor' === $builder ) {
			return add_query_arg(
				array(
					'post'   => $post_id,
					'action' => 'elementor',
				),
				admin_url( 'post.php' )
			);
		}
		$permalink = get_permalink( $post_id );
		if ( ! is_string( $permalink ) || '' === $permalink ) {
			return '';
		}
		if ( 'Beaver Builder' === $builder ) {
			return add_query_arg( 'fl_builder', '', $permalink );
		}
		if ( 'Bricks' === $builder ) {
			return add_query_arg( 'bricks', 'run', $permalink );
		}
		return '';
	}

	/**
	 * Whether a page builder is running, by the version constant it defines.
	 *
	 * @param string $constant Version constant name.
	 * @return bool
	 */
	protected function builder_active( string $constant ): bool {
		return defined( $constant );
	}

	/**
	 * The synced pattern a link comes from, when a post only shows it through
	 * a pattern: the post itself then holds just the pattern reference, so a
	 * fix has to be made in the pattern (which changes it everywhere it is used).
	 *
	 * @param string         $content   The post's content.
	 * @param string         $raw_url   The link exactly as the scan recorded it.
	 * @param Extractor|null $extractor Extractor (injected for tests).
	 * @return int Pattern post id, or 0 when the link is not in a synced pattern.
	 */
	public function synced_pattern_holding( string $content, string $raw_url, ?Extractor $extractor = null ): int {
		if ( '' === $raw_url ) {
			return 0;
		}
		$extractor = $extractor ?? new Extractor();
		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );

		// A pattern is followed before the patterns inside it, so walking the
		// list backwards checks the innermost holder first: the link is
		// attributed to the pattern that holds it itself, not to one that
		// only shows it through a nested pattern.
		foreach ( array_reverse( $extractor->synced_patterns_in( $content ), true ) as $pattern_id => $pattern_content ) {
			// Read the pattern as the scan reads it, so a navigation link or
			// social icon (kept only in block attributes) is found too.
			foreach ( $extractor->extract_links( $extractor->expand_synced_patterns( $pattern_content ), $base_url, $site_host ) as $link ) {
				if ( $raw_url === $link['raw'] ) {
					return (int) $pattern_id;
				}
			}
		}
		return 0;
	}

	/**
	 * Whether a recorded link is missing from the post's own content (synced
	 * patterns included), so it was found in another source an add-on scans,
	 * such as a custom field or a comment. The fixer only edits post content,
	 * so such a link has to be fixed where it is stored.
	 *
	 * @param string         $content   The post's content.
	 * @param string         $raw_url   The link exactly as the scan recorded it.
	 * @param Extractor|null $extractor Extractor (injected for tests).
	 * @return bool
	 */
	public function found_outside_content( string $content, string $raw_url, ?Extractor $extractor = null ): bool {
		if ( '' === $raw_url ) {
			return false;
		}
		$extractor = $extractor ?? new Extractor();
		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );

		foreach ( $extractor->extract_links( $extractor->expand_synced_patterns( $content ), $base_url, $site_host ) as $link ) {
			if ( $raw_url === $link['raw'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Where a recorded link is now: 'content' when it is in the post's own
	 * content (synced patterns included), 'elsewhere' when only another source
	 * an add-on scans holds it (a custom field or a comment), and 'missing'
	 * when neither does, so the report is out of date.
	 *
	 * @param \WP_Post       $post      The post the link was recorded in.
	 * @param string         $raw_url   The link exactly as the scan recorded it.
	 * @param Extractor|null $extractor Extractor (injected for tests).
	 * @return string content|elsewhere|missing
	 */
	public function link_location( \WP_Post $post, string $raw_url, ?Extractor $extractor = null ): string {
		$extractor = $extractor ?? new Extractor();
		if ( ! $this->found_outside_content( (string) $post->post_content, $raw_url, $extractor ) ) {
			return 'content';
		}

		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );
		foreach ( $extractor->extract_links( $extractor->other_sources_content( $post ), $base_url, $site_host ) as $link ) {
			if ( $raw_url === $link['raw'] ) {
				return 'elsewhere';
			}
		}
		return 'missing';
	}

	/**
	 * Replace the address line in an embed block's markup: the line in its
	 * wrapper div, or, in the oldest embed blocks, the line straight inside
	 * the figure. The line is compared decoded, since the editor writes & as
	 * &amp; and older content as &#038;.
	 *
	 * @param string $html    Block markup.
	 * @param string $old     Old URL.
	 * @param string $new_url New URL.
	 * @return string
	 */
	private function replace_embed_wrapper( string $html, string $old, string $new_url ): string {
		foreach ( array( '#(<div class="wp-block-embed__wrapper">\s*)([^<]*?)(\s*</div>)#', '#(<figure\b[^>]*>\s*)([^<]*?)(\s*</figure>)#' ) as $pattern ) {
			$result = preg_replace_callback(
				$pattern,
				static function ( array $m ) use ( $old, $new_url ): string {
					if ( html_entity_decode( trim( $m[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) !== $old ) {
						return $m[0];
					}
					return $m[1] . htmlspecialchars( $new_url, ENT_NOQUOTES, 'UTF-8' ) . $m[3];
				},
				$html
			);
			if ( ! is_string( $result ) ) {
				$this->regex_failed = true;
				return $html;
			}
			$html = $result;
		}
		return $html;
	}

	/**
	 * Take every embed block showing a URL out of a block tree, keeping each
	 * parent's markup in step with its remaining inner blocks.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param string                         $old    URL.
	 * @param int                            $count  Removals (by reference).
	 * @return array<int,array<string,mixed>>
	 */
	private function remove_embed_blocks( array $blocks, string $old, int &$count ): array {
		$out = array();
		foreach ( $blocks as $block ) {
			if ( Extractor::is_embed_block( $block ) && Extractor::embed_url( $block ) === $old ) {
				++$count;
				continue;
			}
			if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
				$inner   = array_values( $block['innerBlocks'] );
				$kept    = array();
				$content = array();
				$next    = 0;
				foreach ( (array) ( $block['innerContent'] ?? array() ) as $chunk ) {
					if ( null !== $chunk ) {
						$content[] = $chunk;
						continue;
					}
					$child = $inner[ $next ] ?? null;
					++$next;
					if ( ! is_array( $child ) ) {
						continue;
					}
					foreach ( $this->remove_embed_blocks( array( $child ), $old, $count ) as $left ) {
						$kept[]    = $left;
						$content[] = null;
					}
				}
				$block['innerBlocks']  = $kept;
				$block['innerContent'] = $content;
			}
			$out[] = $block;
		}
		return $out;
	}

	/**
	 * Recursively replace a URL string inside a block tree.
	 *
	 * @param array<int,array<string,mixed>> $blocks  Parsed blocks.
	 * @param string                         $old     Old URL.
	 * @param string                         $new_url     New URL.
	 * @param int                            $count   Replacement counter (by reference).
	 * @return array<int,array<string,mixed>>
	 */
	private function replace_in_blocks( array $blocks, string $old, string $new_url, int &$count ): array {
		// The extractor stores the decoded URL; the rendered HTML holds the entity
		// form (e.g. a query string's & is &amp;). Handle both so a URL with a
		// query string is actually replaced rather than silently skipped.
		$old_enc = htmlspecialchars( $old, ENT_QUOTES );
		$new_enc = htmlspecialchars( $new_url, ENT_QUOTES );

		foreach ( $blocks as &$block ) {
			// An embed block shows its address twice, in its url attribute and
			// as the line in its wrapper; both change together or the editor
			// reports the block as invalid.
			$embed = Extractor::is_embed_block( $block ) && Extractor::embed_url( $block ) === $old;
			if ( $embed ) {
				$changed = false;
				if ( isset( $block['attrs']['url'] ) && is_string( $block['attrs']['url'] ) && trim( $block['attrs']['url'] ) === $old ) {
					$block['attrs']['url'] = $new_url;
					$changed               = $old !== $new_url;
				}
				if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
					$before             = $block['innerHTML'];
					$block['innerHTML'] = $this->replace_embed_wrapper( $before, $old, $new_url );
					$changed            = $changed || $before !== $block['innerHTML'];
				}
				foreach ( (array) ( $block['innerContent'] ?? array() ) as $i => $chunk ) {
					if ( is_string( $chunk ) ) {
						$block['innerContent'][ $i ] = $this->replace_embed_wrapper( $chunk, $old, $new_url );
					}
				}
				if ( $changed ) {
					++$count;
				}
			}

			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->replace_in_blocks( $block['innerBlocks'], $old, $new_url, $count );
			}

			// Block attributes are decoded values: replace only whole-value matches
			// (a substring match could rewrite an unrelated longer URL).
			if ( ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) ) {
				$block['attrs'] = $this->replace_attr_values( $block['attrs'], $old, $new_url, $count );
			}

			if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
				$block['innerHTML'] = $this->replace_html( $block['innerHTML'], $old, $new_url, $old_enc, $new_enc, $count );
			}

			if ( ! empty( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				foreach ( $block['innerContent'] as &$chunk ) {
					if ( is_string( $chunk ) ) {
						$chunk = $this->replace_html( $chunk, $old, $new_url, $old_enc, $new_enc, $count );
					}
				}
				unset( $chunk );
			}
		}
		unset( $block );

		return $blocks;
	}

	/**
	 * Recursively replace whole-value URL matches in an attribute array.
	 *
	 * @param array<string,mixed> $attrs   Attributes.
	 * @param string              $old     Old URL (decoded).
	 * @param string              $new_url New URL.
	 * @param int                 $count   Counter (by reference).
	 * @return array<string,mixed>
	 */
	private function replace_attr_values( array $attrs, string $old, string $new_url, int &$count ): array {
		foreach ( $attrs as $key => $value ) {
			if ( is_array( $value ) ) {
				$attrs[ $key ] = $this->replace_attr_values( $value, $old, $new_url, $count );
			} elseif ( is_string( $value ) && $value === $old ) {
				$attrs[ $key ] = $new_url;
				++$count;
			}
		}
		return $attrs;
	}

	/**
	 * Replace both the raw and entity-encoded forms of a URL in an HTML chunk.
	 *
	 * @param string $subject Subject HTML.
	 * @param string $old     Old URL (decoded).
	 * @param string $new_url New URL (decoded).
	 * @param string $old_enc Old URL, entity-encoded.
	 * @param string $new_enc New URL, entity-encoded.
	 * @param int    $count   Counter (by reference).
	 * @return string
	 */
	private function replace_html( string $subject, string $old, string $new_url, string $old_enc, string $new_enc, int &$count ): string {
		// Only replace inside a full href="..."/src="..." value (bounded by the
		// closing quote), so a URL that is a prefix of a longer one is not caught,
		// and only actual links/images are touched. The attribute name must not be
		// the tail of a longer one (data-href, xlink:href), matching what the
		// extractor reports, and only the name is case-insensitive: URL paths and
		// query strings are case-sensitive, so the value is matched exactly.
		// Handle the entity-encoded and raw forms.
		$pairs = array( array( $old_enc, $new_enc ) );
		if ( $old_enc !== $old ) {
			$pairs[] = array( $old, $new_url );
		}

		foreach ( $pairs as $pair ) {
			list( $search, $replace ) = $pair;
			if ( '' === $search ) {
				continue;
			}
			$pattern = '#(?<![\w:.-])((?i:href|src))=(["\'])' . preg_quote( $search, '#' ) . '\2#';
			$before  = $count;
			$result  = preg_replace_callback(
				$pattern,
				function ( $matches ) use ( $replace, &$count ) {
					++$count;
					return $matches[1] . '=' . $matches[2] . $replace . $matches[2];
				},
				$subject
			);
			if ( ! is_string( $result ) ) {
				// PCRE refused (a URL long enough to exceed the pattern size limit,
				// or a backtrack limit): keep the chunk and abort the whole fix.
				$this->regex_failed = true;
				$count              = $before;
				continue;
			}
			$subject = $result;
		}

		return $subject;
	}

	/**
	 * Strip matching anchors from an HTML chunk, keeping it unchanged and
	 * flagging the failure if PCRE gives up (a null result would otherwise
	 * serialize as an empty block and the post would lose that content).
	 *
	 * @param string $pattern     Anchor pattern.
	 * @param string $subject     Subject HTML.
	 * @param int    $count       Counter (by reference).
	 * @param string $replacement What a match becomes (the link text by default).
	 * @return string
	 */
	private function unlink_html( string $pattern, string $subject, int &$count, string $replacement = '$2' ): string {
		$result = preg_replace( $pattern, $replacement, $subject, -1, $n );
		if ( ! is_string( $result ) ) {
			$this->regex_failed = true;
			return $subject;
		}
		$count += (int) $n;
		return $result;
	}

	/**
	 * Recursively unwrap the anchor around a URL and scrub matching attributes.
	 *
	 * @param array<int,array<string,mixed>> $blocks Parsed blocks.
	 * @param string                         $old    URL to unlink.
	 * @param int                            $count  Counter (by reference).
	 * @return array<int,array<string,mixed>>
	 */
	private function unlink_in_blocks( array $blocks, string $old, int &$count ): array {
		// The stored URL is decoded; the HTML may hold its entity-encoded form
		// (a query string's & is &amp;). Match either. Same rules as replace_html():
		// a bare href attribute only, tag/attribute names case-insensitive, the
		// URL value exact. Other attributes are skipped as whole quoted values so
		// a ">" or an href= inside one does not end or fake the tag.
		$forms   = array_unique( array( preg_quote( $old, '#' ), preg_quote( htmlspecialchars( $old, ENT_QUOTES ), '#' ) ) );
		$attrs   = '(?:[^>"\']|"[^"]*"|\'[^\']*\')*?';
		$pattern = '#<(?i:a)(?=[\s/>])' . $attrs . '(?<![\w:.-])(?i:href)=(["\'])(?:' . implode( '|', $forms ) . ')\1' . $attrs . '>(.*?)</(?i:a)>#s';

		// A button block renders nothing without its <a> tag, so a button keeps
		// the tag (and its text) and loses only the href - the same markup the
		// editor saves for a button with no link.
		$button_pattern = '#(<(?i:a)(?=[\s/>])' . $attrs . ')\s+(?i:href)=(["\'])(?:' . implode( '|', $forms ) . ')\2#s';

		foreach ( $blocks as &$block ) {
			if ( ! empty( $block['innerBlocks'] ) ) {
				$block['innerBlocks'] = $this->unlink_in_blocks( $block['innerBlocks'], $old, $count );
			}

			$is_button   = 'core/button' === ( $block['blockName'] ?? null );
			$block_regex = $is_button ? $button_pattern : $pattern;
			$replacement = $is_button ? '$1' : '$2';

			$matched = 0;
			if ( isset( $block['innerHTML'] ) && is_string( $block['innerHTML'] ) ) {
				$block['innerHTML'] = $this->unlink_html( $block_regex, $block['innerHTML'], $matched, $replacement );
			}

			if ( ! empty( $block['innerContent'] ) && is_array( $block['innerContent'] ) ) {
				foreach ( $block['innerContent'] as &$chunk ) {
					if ( is_string( $chunk ) ) {
						$unused = 0;
						$chunk  = $this->unlink_html( $block_regex, $chunk, $unused, $replacement );
					}
				}
				unset( $chunk );
			}

			// Scrub attributes that pointed at this URL (e.g. an image block's link)
			// - only on blocks that actually carried it, so unrelated image blocks
			// keep their own link settings.
			// Never on a navigation or social block: blanking its address would
			// leave an empty menu item or icon (remove_link() refuses those).
			$attribute_block = in_array( $block['blockName'] ?? '', Extractor::ATTRIBUTE_LINK_BLOCKS, true );
			if ( ! $attribute_block && ! empty( $block['attrs'] ) && is_array( $block['attrs'] ) && ( $matched > 0 || $this->attrs_contain( $block['attrs'], $old ) ) ) {
				$block['attrs'] = $this->scrub_link_attrs( $block['attrs'], $old );
			}

			$count += $matched;
		}
		unset( $block );

		return $blocks;
	}

	/**
	 * Whether any (nested) attribute value equals the URL.
	 *
	 * @param array<string,mixed> $attrs Attributes.
	 * @param string              $old   URL.
	 * @return bool
	 */
	private function attrs_contain( array $attrs, string $old ): bool {
		foreach ( $attrs as $value ) {
			if ( is_array( $value ) ? $this->attrs_contain( $value, $old ) : ( is_string( $value ) && $value === $old ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Clear link-related attributes that point at a URL so block validation stays happy.
	 *
	 * @param array<string,mixed> $attrs Attributes.
	 * @param string              $old   URL.
	 * @return array<string,mixed>
	 */
	private function scrub_link_attrs( array $attrs, string $old ): array {
		foreach ( $attrs as $key => $value ) {
			if ( is_array( $value ) ) {
				$attrs[ $key ] = $this->scrub_link_attrs( $value, $old );
			} elseif ( is_string( $value ) && $value === $old ) {
				$attrs[ $key ] = '';
			}
		}
		if ( isset( $attrs['linkDestination'] ) ) {
			$attrs['linkDestination'] = 'none';
		}
		return $attrs;
	}

	/**
	 * Persist new content through the post API (keeps revisions intact).
	 *
	 * The post API expects slashed input and unslashes it before writing;
	 * serialize_blocks() output carries JSON escapes (\u0026, \u002d, \/) that
	 * would otherwise lose their backslashes and invalidate every block.
	 *
	 * The content was already filtered when the post was originally saved and
	 * the only change is a URL that passed esc_url_raw(), so kses is lifted for
	 * this one write: otherwise a save by a user without unfiltered_html
	 * (multisite admins, WP-CLI, cron) would silently strip iframes, embeds and
	 * scripts from every other block in the post.
	 *
	 * @param int    $post_id Post id.
	 * @param string $content New content.
	 * @return bool True if the post was written.
	 */
	private function save( int $post_id, string $content ): bool {
		$kses_active = (bool) has_filter( 'content_save_pre', 'wp_filter_post_kses' );
		if ( $kses_active ) {
			kses_remove_filters();
		}
		try {
			$result = wp_update_post(
				wp_slash(
					array(
						'ID'           => $post_id,
						'post_content' => $content,
					)
				),
				true
			);
		} finally {
			if ( $kses_active ) {
				kses_init_filters();
			}
		}
		return ! is_wp_error( $result ) && 0 !== (int) $result;
	}

	/**
	 * Fire the fixed action. Re-extraction is handled by save_post (fired by the
	 * wp_update_post in save()), so it is not repeated here.
	 *
	 * @param int    $post_id Post id.
	 * @param string $old_url The URL that was fixed.
	 * @param string $action  edit|remove.
	 */
	private function after_fix( int $post_id, string $old_url, string $action ): void {
		/**
		 * Fires after a link occurrence is edited or removed.
		 *
		 * @param int    $post_id The post.
		 * @param string $old_url The URL acted on.
		 * @param string $action  edit|remove.
		 */
		do_action( 'dragonbrokenlinks_occurrence_fixed', $post_id, $old_url, $action );
	}
}
