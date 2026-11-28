<?php
/**
 * Bulk tools screen: domain replace, bulk dismiss, CSV export and the
 * import from Broken Link Checker, as one framed surface.
 *
 * @package DragonBrokenLinks
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="wrap dui dragonbrokenlinks-wrap" id="dbl-app">
	<?php \DragonBrokenLinks\Admin::render_header( 'tools' ); ?>
	<hr class="wp-header-end">

	<?php \DragonBrokenLinks\Admin::render_tabs( 'tools' ); ?>

	<?php $dragonbrokenlinks_import_notice = get_transient( 'dragonbrokenlinks_import_notice' ); ?>
	<?php if ( $dragonbrokenlinks_import_notice ) : ?>
		<?php delete_transient( 'dragonbrokenlinks_import_notice' ); ?>
		<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $dragonbrokenlinks_import_notice ); ?></p></div>
	<?php endif; ?>

	<div class="dui-frame dui-surface">
		<section class="dui-setsec" aria-labelledby="dbl-tool-replace">
			<div>
				<h2 id="dbl-tool-replace"><?php esc_html_e( 'Replace a domain', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Moved a site, or a linked site changed its address? Point every broken, suspected and needs-review link on the old domain at the new one. Only the domain changes; the rest of each link stays as it is. Working links are left alone. On posts and pages, each change creates a revision you can restore.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<div class="dui-ctlrow">
					<label for="dragonbrokenlinks-from-domain"><?php esc_html_e( 'Old domain', 'dragon-broken-links' ); ?></label>
					<input type="text" id="dragonbrokenlinks-from-domain" class="dui-input dui-mono" placeholder="old-domain.com" autocomplete="off" spellcheck="false" />
				</div>
				<div class="dui-ctlrow">
					<label for="dragonbrokenlinks-to-domain"><?php esc_html_e( 'New domain', 'dragon-broken-links' ); ?></label>
					<input type="text" id="dragonbrokenlinks-to-domain" class="dui-input dui-mono" placeholder="new-domain.com" autocomplete="off" spellcheck="false" />
				</div>
				<div class="dui-btnrow">
					<button type="button" class="dui-btn dbl-btn-primary" id="dragonbrokenlinks-domain-replace" data-dbl-domain-replace><?php esc_html_e( 'Replace across findings', 'dragon-broken-links' ); ?></button>
					<span class="dbl-toolstatus" id="dragonbrokenlinks-replace-status" aria-live="polite"></span>
				</div>
				<p class="dui-help"><?php esc_html_e( 'Links in custom fields, comments, menus and synced patterns, on pages built with Elementor, Beaver Builder or Bricks, and in posts you cannot edit are skipped and counted in the result; page-builder pages are named so you can fix them in the builder.', 'dragon-broken-links' ); ?></p>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-tool-dismiss">
			<div>
				<h2 id="dbl-tool-dismiss"><?php esc_html_e( 'Dismiss all needs-review links', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Hide every link in the Needs review view at once, for example after checking that the sites blocking automated checks work. Dismissed links can be restored one by one from the Dismissed view.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<div class="dui-btnrow">
					<button type="button" class="dui-btn" id="dragonbrokenlinks-dismiss-warnings" data-dbl-bulk-dismiss><?php esc_html_e( 'Dismiss all needs-review links', 'dragon-broken-links' ); ?></button>
					<span class="dbl-toolstatus" id="dragonbrokenlinks-dismiss-status" aria-live="polite"></span>
				</div>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-tool-export">
			<div>
				<h2 id="dbl-tool-export"><?php esc_html_e( 'Export', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Download the broken and needs-review links as a CSV file, one row for each place a link is used, with its status, type and the post it is in.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<div><a class="dui-btn" href="<?php echo esc_url( \DragonBrokenLinks\Export::url() ); ?>" data-dbl-export><?php esc_html_e( 'Export findings (CSV)', 'dragon-broken-links' ); ?></a></div>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-tool-import">
			<div>
				<h2 id="dbl-tool-import"><?php esc_html_e( 'Import from Broken Link Checker', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Carry your dismissed links over so you do not have to re-triage them here. Nothing is removed from Broken Link Checker.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<?php if ( \DragonBrokenLinks\Importer::blc_available() ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<?php wp_nonce_field( 'dragonbrokenlinks_import_blc' ); ?>
						<input type="hidden" name="action" value="dragonbrokenlinks_import_blc">
						<button type="submit" class="dui-btn" data-dbl-import><?php esc_html_e( 'Import dismissed links', 'dragon-broken-links' ); ?></button>
					</form>
				<?php else : ?>
					<p class="dui-help" data-dbl-import-none><?php esc_html_e( 'Nothing to import: Broken Link Checker\'s data is not in this site\'s database.', 'dragon-broken-links' ); ?></p>
				<?php endif; ?>
			</div>
		</section>
	</div>
</div>
