<?php
/**
 * Bulk tools screen: domain find-and-replace, bulk dismiss and CSV export.
 *
 * @package DragonBrokenLinks
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap dragon-ui dragonbrokenlinks-wrap">
	<h1 class="dragon-title"><span class="dragon-mark" aria-hidden="true"></span><?php esc_html_e( 'Dragon Broken Links', 'dragon-broken-links' ); ?></h1>

	<?php \DragonBrokenLinks\Admin::render_tabs( 'tools' ); ?>

	<div class="dragon-card dragonbrokenlinks-tool">
		<h2><?php esc_html_e( 'Replace a domain', 'dragon-broken-links' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Moved a site, or a linked site changed its address? Point every broken, suspected and needs-review link on the old domain at the new one. Only the domain changes; the rest of each link stays as it is. Working links are left alone. On posts and pages, each change creates a revision you can restore.', 'dragon-broken-links' ); ?></p>
		<p class="dragonbrokenlinks-tool-fields">
			<label for="dragonbrokenlinks-from-domain"><?php esc_html_e( 'Old domain', 'dragon-broken-links' ); ?></label>
			<input type="text" id="dragonbrokenlinks-from-domain" class="regular-text" placeholder="old-domain.com" autocomplete="off" />
			<label for="dragonbrokenlinks-to-domain"><?php esc_html_e( 'New domain', 'dragon-broken-links' ); ?></label>
			<input type="text" id="dragonbrokenlinks-to-domain" class="regular-text" placeholder="new-domain.com" autocomplete="off" />
		</p>
		<p>
			<button type="button" class="button button-primary" id="dragonbrokenlinks-domain-replace"><?php esc_html_e( 'Replace across findings', 'dragon-broken-links' ); ?></button>
			<span class="dragonbrokenlinks-tool-status" id="dragonbrokenlinks-replace-status" aria-live="polite"></span>
		</p>
		<p class="description"><?php esc_html_e( 'Links in custom fields, comments, menus and synced patterns, on pages built with Elementor, Beaver Builder or Bricks, and in posts you cannot edit are skipped and counted in the result; page-builder pages are named so you can fix them in the builder.', 'dragon-broken-links' ); ?></p>
	</div>

	<div class="dragon-card dragonbrokenlinks-tool">
		<h2><?php esc_html_e( 'Dismiss all needs-review links', 'dragon-broken-links' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Hide every link in the Needs review view at once, for example after checking that the sites blocking automated checks work. Dismissed links can be restored one by one from the Dismissed view.', 'dragon-broken-links' ); ?></p>
		<p>
			<button type="button" class="button" id="dragonbrokenlinks-dismiss-warnings"><?php esc_html_e( 'Dismiss all needs-review links', 'dragon-broken-links' ); ?></button>
			<span class="dragonbrokenlinks-tool-status" id="dragonbrokenlinks-dismiss-status" aria-live="polite"></span>
		</p>
	</div>

	<div class="dragon-card dragonbrokenlinks-tool">
		<h2><?php esc_html_e( 'Export', 'dragon-broken-links' ); ?></h2>
		<p class="description"><?php esc_html_e( 'Download the broken and needs-review links as a CSV file, one row for each place a link is used, with its status, type and the post it is in.', 'dragon-broken-links' ); ?></p>
		<p><a class="button" href="<?php echo esc_url( \DragonBrokenLinks\Export::url() ); ?>"><?php esc_html_e( 'Export findings (CSV)', 'dragon-broken-links' ); ?></a></p>
	</div>
</div>
