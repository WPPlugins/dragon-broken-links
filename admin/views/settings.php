<?php
/**
 * Settings screen.
 *
 * @package DragonBrokenLinks
 */

defined( 'ABSPATH' ) || exit;

$dragonbrokenlinks_base       = admin_url( 'tools.php?page=dragon-broken-links' );
$dragonbrokenlinks_settings   = \DragonBrokenLinks\Settings::get();
$dragonbrokenlinks_post_types = \DragonBrokenLinks\Settings::available_post_types();
$dragonbrokenlinks_selected   = \DragonBrokenLinks\Settings::post_types();
$dragonbrokenlinks_cadences   = array(
	'daily'   => __( 'Daily', 'dragon-broken-links' ),
	'weekly'  => __( 'Weekly', 'dragon-broken-links' ),
	'monthly' => __( 'Monthly', 'dragon-broken-links' ),
	'off'     => __( 'Never (only when a post is saved or on Scan now)', 'dragon-broken-links' ),
);
?>
<div class="wrap dragon-ui dragonbrokenlinks-wrap">
	<h1 class="dragon-title"><span class="dragon-mark" aria-hidden="true"></span><?php esc_html_e( 'Dragon Broken Links', 'dragon-broken-links' ); ?></h1>

	<nav class="nav-tab-wrapper">
		<a href="<?php echo esc_url( $dragonbrokenlinks_base ); ?>" class="nav-tab"><?php esc_html_e( 'Report', 'dragon-broken-links' ); ?></a>
		<a href="<?php echo esc_url( $dragonbrokenlinks_base . '&tab=settings' ); ?>" class="nav-tab nav-tab-active"><?php esc_html_e( 'Settings', 'dragon-broken-links' ); ?></a>
	</nav>

	<?php $dragonbrokenlinks_import_notice = get_transient( 'dragonbrokenlinks_import_notice' ); ?>
	<?php if ( $dragonbrokenlinks_import_notice ) : ?>
		<?php delete_transient( 'dragonbrokenlinks_import_notice' ); ?>
		<div class="notice notice-success is-dismissible"><p><?php echo esc_html( $dragonbrokenlinks_import_notice ); ?></p></div>
	<?php endif; ?>

	<form method="post" action="options.php">
		<?php settings_fields( \DragonBrokenLinks\Settings::OPTION ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Content scanned', 'dragon-broken-links' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Post types to scan', 'dragon-broken-links' ); ?></legend>
						<?php foreach ( $dragonbrokenlinks_post_types as $dragonbrokenlinks_type ) : ?>
							<?php $dragonbrokenlinks_type_object = get_post_type_object( $dragonbrokenlinks_type ); ?>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[post_types][]" value="<?php echo esc_attr( $dragonbrokenlinks_type ); ?>" <?php checked( in_array( $dragonbrokenlinks_type, $dragonbrokenlinks_selected, true ) ); ?> />
								<?php echo esc_html( $dragonbrokenlinks_type_object ? $dragonbrokenlinks_type_object->labels->name : $dragonbrokenlinks_type ); ?>
							</label><br />
						<?php endforeach; ?>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Published content of the ticked types is scanned: links, images, embedded frames and media, including reusable (synced) patterns. Every public post type is scanned until you narrow the list.', 'dragon-broken-links' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonbrokenlinks-recheck"><?php esc_html_e( 'Re-check links', 'dragon-broken-links' ); ?></label></th>
				<td>
					<select id="dragonbrokenlinks-recheck" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[recheck_interval]">
						<?php foreach ( $dragonbrokenlinks_cadences as $dragonbrokenlinks_value => $dragonbrokenlinks_label ) : ?>
							<option value="<?php echo esc_attr( $dragonbrokenlinks_value ); ?>" <?php selected( $dragonbrokenlinks_settings['recheck_interval'], $dragonbrokenlinks_value ); ?>><?php echo esc_html( $dragonbrokenlinks_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'How often every link is re-checked in the background. A post is always re-read when it is saved.', 'dragon-broken-links' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonbrokenlinks-timeout"><?php esc_html_e( 'Request timeout', 'dragon-broken-links' ); ?></label></th>
				<td>
					<input type="number" min="3" max="60" id="dragonbrokenlinks-timeout" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[timeout]" value="<?php echo esc_attr( (string) $dragonbrokenlinks_settings['timeout'] ); ?>" class="small-text" />
					<span class="description"><?php esc_html_e( 'Seconds to wait for an external link to respond (3–60).', 'dragon-broken-links' ); ?></span>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Delete all data on uninstall', 'dragon-broken-links' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="dragonbrokenlinks_delete_data_on_uninstall" value="1" <?php checked( (bool) get_option( 'dragonbrokenlinks_delete_data_on_uninstall' ) ); ?>>
						<?php esc_html_e( 'When the plugin is deleted, remove the link database and settings. Leave off to keep scan results for a future reinstall.', 'dragon-broken-links' ); ?>
					</label>
				</td>
			</tr>
		</table>
		<?php submit_button(); ?>
	</form>

	<?php if ( \DragonBrokenLinks\Importer::blc_available() ) : ?>
		<div class="dragon-card dragonbrokenlinks-import">
			<h2><?php esc_html_e( 'Import from Broken Link Checker', 'dragon-broken-links' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Carry your dismissed links over so you do not have to re-triage them here. Nothing is removed from Broken Link Checker.', 'dragon-broken-links' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<?php wp_nonce_field( 'dragonbrokenlinks_import_blc' ); ?>
				<input type="hidden" name="action" value="dragonbrokenlinks_import_blc">
				<button type="submit" class="button"><?php esc_html_e( 'Import dismissed links', 'dragon-broken-links' ); ?></button>
			</form>
		</div>
	<?php endif; ?>

	<?php if ( ! \DragonBrokenLinks\Pro_Pointer::pro_active() ) : ?>
	<div class="dragonbrokenlinks-pro card">
		<h2><?php esc_html_e( 'Dragon Broken Links Pro', 'dragon-broken-links' ); ?></h2>
		<p><?php esc_html_e( 'Adds email/Slack alerts on new broken links, bulk fixing and site-wide domain find-and-replace, scheduled full scans with history and CSV export, and scanning of links held in custom fields and comments.', 'dragon-broken-links' ); ?></p>
		<p><a class="button button-secondary" href="https://dragoncore.ltd/plugins/dragon-broken-links-pro?utm_source=plugin&amp;utm_medium=card&amp;utm_campaign=dragon-broken-links" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Learn more', 'dragon-broken-links' ); ?></a></p>
	</div>
	<?php endif; ?>
</div>
