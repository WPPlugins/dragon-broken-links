<?php
/**
 * Settings screen.
 *
 * @package DragonBrokenLinks
 */

defined( 'ABSPATH' ) || exit;

$dragonbrokenlinks_settings   = \DragonBrokenLinks\Settings::get();
$dragonbrokenlinks_post_types = \DragonBrokenLinks\Settings::available_post_types();
$dragonbrokenlinks_selected   = \DragonBrokenLinks\Settings::post_types();
$dragonbrokenlinks_cadences   = array(
	'daily'   => __( 'Daily', 'dragon-broken-links' ),
	'weekly'  => __( 'Weekly', 'dragon-broken-links' ),
	'monthly' => __( 'Monthly', 'dragon-broken-links' ),
	'off'     => __( 'Never (only when a post is saved or on Scan now)', 'dragon-broken-links' ),
);
$dragonbrokenlinks_full_scans = array(
	'daily'  => __( 'Daily', 'dragon-broken-links' ),
	'weekly' => __( 'Weekly', 'dragon-broken-links' ),
	'off'    => __( 'Off (posts are read when saved or on Scan now)', 'dragon-broken-links' ),
);
?>
<div class="wrap dragon-ui dragonbrokenlinks-wrap">
	<h1 class="dragon-title"><span class="dragon-mark" aria-hidden="true"></span><?php esc_html_e( 'Dragon Broken Links', 'dragon-broken-links' ); ?></h1>

	<?php \DragonBrokenLinks\Admin::render_pro_addon_notice(); ?>

	<?php \DragonBrokenLinks\Admin::render_tabs( 'settings' ); ?>

	<?php settings_errors( \DragonBrokenLinks\Settings::OPTION ); ?>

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
				<th scope="row"><?php esc_html_e( 'Also scan', 'dragon-broken-links' ); ?></th>
				<td>
					<fieldset>
						<legend class="screen-reader-text"><?php esc_html_e( 'Other places to look for links', 'dragon-broken-links' ); ?></legend>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[scan_meta]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings['scan_meta'] ) ); ?> />
							<?php esc_html_e( 'Custom fields', 'dragon-broken-links' ); ?>
						</label><br />
						<label>
							<input type="checkbox" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[scan_comments]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings['scan_comments'] ) ); ?> />
							<?php esc_html_e( 'Approved comments', 'dragon-broken-links' ); ?>
						</label><br />
						<label>
							<input type="checkbox" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[scan_menus]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings['scan_menus'] ) ); ?> />
							<?php esc_html_e( 'Navigation menus', 'dragon-broken-links' ); ?>
						</label><br />
						<label>
							<input type="checkbox" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[scan_templates]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings['scan_templates'] ) ); ?> />
							<?php esc_html_e( 'Templates and navigation (site editor)', 'dragon-broken-links' ); ?>
						</label>
					</fieldset>
					<p class="description"><?php esc_html_e( 'Custom fields and approved comments are off by default: each adds a database query for every post read. Web addresses in public custom fields (names not starting with an underscore) and links in approved comments are reported with the post they belong to; a post is read again when one of its comments is approved, edited or removed. Edit URL, Remove link and domain replace only change post content, so fix these links where they are stored.', 'dragon-broken-links' ); ?></p>
					<p class="description"><?php esc_html_e( 'Menus and templates are on by default: visitors see their links on every page. Navigation menus covers the custom links in classic menus (Appearance > Menus); they are reported with the menu they are in and changed there. Templates and navigation covers the templates, template parts and navigation menus you have edited in the site editor, for the active theme; their links are fixed from the report like a post\'s, by users who can edit the theme.', 'dragon-broken-links' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonbrokenlinks-exclusions"><?php esc_html_e( 'Do not check these links', 'dragon-broken-links' ); ?></label></th>
				<td>
					<textarea id="dragonbrokenlinks-exclusions" class="large-text code" rows="6" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[exclusions]" spellcheck="false"><?php echo esc_textarea( (string) $dragonbrokenlinks_settings['exclusions'] ); ?></textarea>
					<p class="description"><?php esc_html_e( 'One rule per line: a full URL (https://example.com/page), a domain (example.com, which also covers www.example.com), all subdomains of a domain (*.example.com), or a URL pattern with * as a wildcard (https://amzn.to/*). Domains are not case-sensitive; paths are. Matching links are not checked and leave the report; they are listed under Excluded. Removing a rule brings its links back on the next check.', 'dragon-broken-links' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonbrokenlinks-full-scan"><?php esc_html_e( 'Full re-scan', 'dragon-broken-links' ); ?></label></th>
				<td>
					<select id="dragonbrokenlinks-full-scan" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[full_scan]">
						<?php foreach ( $dragonbrokenlinks_full_scans as $dragonbrokenlinks_value => $dragonbrokenlinks_label ) : ?>
							<option value="<?php echo esc_attr( $dragonbrokenlinks_value ); ?>" <?php selected( $dragonbrokenlinks_settings['full_scan'], $dragonbrokenlinks_value ); ?>><?php echo esc_html( $dragonbrokenlinks_label ); ?></option>
						<?php endforeach; ?>
					</select>
					<p class="description"><?php esc_html_e( 'Reads every post again in the background, so links that arrive without the post being saved (imports, custom fields, changes made outside the editor) are found. The background re-check above does the reading, a little at a time.', 'dragon-broken-links' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Email alerts', 'dragon-broken-links' ); ?></th>
				<td>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[alerts_enabled]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings['alerts_enabled'] ) ); ?> />
						<?php esc_html_e( 'Email a list of newly broken links when a scan finishes', 'dragon-broken-links' ); ?>
					</label>
					<p>
						<label for="dragonbrokenlinks-alert-recipients"><?php esc_html_e( 'Send to', 'dragon-broken-links' ); ?></label><br />
						<input type="text" id="dragonbrokenlinks-alert-recipients" class="regular-text" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[alert_recipients]" value="<?php echo esc_attr( (string) $dragonbrokenlinks_settings['alert_recipients'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" />
					</p>
					<p class="description"><?php esc_html_e( 'One or more email addresses, separated by commas. Left empty, the site admin email shown in the box is used. Only links that have newly become broken are sent; no email goes out when nothing new broke. A link that breaks when you re-check or restore it by hand is sent straight away, or with the email of the scan in progress if one is running.', 'dragon-broken-links' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="dragonbrokenlinks-report-access"><?php esc_html_e( 'Who can use the report', 'dragon-broken-links' ); ?></label></th>
				<td>
					<select id="dragonbrokenlinks-report-access" name="<?php echo esc_attr( \DragonBrokenLinks\Settings::OPTION ); ?>[report_access]">
						<option value="admins" <?php selected( $dragonbrokenlinks_settings['report_access'], 'admins' ); ?>><?php esc_html_e( 'Administrators', 'dragon-broken-links' ); ?></option>
						<option value="editors" <?php selected( $dragonbrokenlinks_settings['report_access'], 'editors' ); ?>><?php esc_html_e( 'Editors and administrators', 'dragon-broken-links' ); ?></option>
					</select>
					<p class="description"><?php esc_html_e( 'With editors allowed, anyone who can edit other people\'s posts can open the report, scan, re-check, dismiss and fix links in the posts they can edit. Templates and menus need the right to edit the theme. Settings, Bulk tools, the CSV export, the import and Create redirect stay with administrators.', 'dragon-broken-links' ); ?></p>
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

</div>
