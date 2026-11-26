<?php
/**
 * Links outside post content: classic menus and the site editor.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * The non-public post types the "Also scan" settings add, and what is read
 * from them.
 *
 * - Classic menus: each custom link is a nav_menu_item post whose address is
 *   in its _menu_item_url meta. Links to posts and terms are built from the
 *   item they point to, so they never go stale and are not read. Menu links
 *   are reported only: they are changed under Appearance > Menus.
 * - The site editor: templates and template parts (only the ones edited in
 *   the site editor are stored as posts; a theme's own files are not read)
 *   and navigation menus. Their block content is read like a post's and
 *   fixed through the same block-aware edit. Templates of a theme that is
 *   not active are not read, since no visitor sees them.
 *
 * Changing any of these needs edit_theme_options.
 */
class Site_Sources {

	/**
	 * A classic menu item.
	 */
	const MENU_ITEM = 'nav_menu_item';

	/**
	 * The site editor's templates, template parts and navigation menus.
	 */
	const SITE_EDITOR_TYPES = array( 'wp_template', 'wp_template_part', 'wp_navigation' );

	/**
	 * Template types tied to one theme by the wp_theme taxonomy.
	 */
	const THEME_TEMPLATE_TYPES = array( 'wp_template', 'wp_template_part' );

	/**
	 * Whether changing content of this post type needs edit_theme_options.
	 *
	 * @param string $post_type Post type.
	 * @return bool
	 */
	public static function is_theme_type( string $post_type ): bool {
		return self::MENU_ITEM === $post_type || in_array( $post_type, self::SITE_EDITOR_TYPES, true );
	}

	/**
	 * The HTML scanned for a classic menu item: an anchor for a custom link,
	 * nothing for a link to a post or term.
	 *
	 * @param \WP_Post $item Menu item post.
	 * @return string
	 */
	public static function menu_item_html( \WP_Post $item ): string {
		if ( 'custom' !== (string) get_post_meta( (int) $item->ID, '_menu_item_type', true ) ) {
			return '';
		}
		$url = (string) get_post_meta( (int) $item->ID, '_menu_item_url', true );
		if ( '' === trim( $url ) ) {
			return '';
		}
		return '<a href="' . htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' ) . '">' . htmlspecialchars( wp_strip_all_tags( (string) $item->post_title ), ENT_QUOTES, 'UTF-8' ) . '</a>';
	}

	/**
	 * Whether visitors can see a template: a template or template part counts
	 * only when it belongs to the active theme. Every other post does.
	 *
	 * @param \WP_Post $post Post.
	 * @return bool
	 */
	public static function is_live( \WP_Post $post ): bool {
		if ( ! in_array( $post->post_type, self::THEME_TEMPLATE_TYPES, true ) ) {
			return true;
		}
		$terms = get_the_terms( $post, 'wp_theme' );
		if ( ! is_array( $terms ) ) {
			return false;
		}
		$theme = (string) get_stylesheet();
		foreach ( $terms as $term ) {
			if ( is_object( $term ) && (string) ( $term->slug ?? '' ) === $theme ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The menu a classic menu item belongs to.
	 *
	 * @param int $item_id Menu item post id.
	 * @return object|null The nav_menu term, or null.
	 */
	public static function menu_of_item( int $item_id ): ?object {
		$terms = wp_get_object_terms( $item_id, 'nav_menu' );
		if ( ! is_array( $terms ) || empty( $terms ) || ! is_object( $terms[0] ) ) {
			return null;
		}
		return $terms[0];
	}

	/**
	 * Where a classic menu is edited.
	 *
	 * @param int $menu_id Menu term id.
	 * @return string
	 */
	public static function menu_edit_url( int $menu_id ): string {
		return add_query_arg(
			array(
				'action' => 'edit',
				'menu'   => $menu_id,
			),
			admin_url( 'nav-menus.php' )
		);
	}
}
