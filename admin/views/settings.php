<?php
/**
 * Settings screen: one framed surface with a section per topic.
 *
 * @package DragonBrokenLinks
 */

defined( 'ABSPATH' ) || exit;

$dragonbrokenlinks_settings   = \DragonBrokenLinks\Settings::get();
$dragonbrokenlinks_post_types = \DragonBrokenLinks\Settings::available_post_types();
$dragonbrokenlinks_selected   = \DragonBrokenLinks\Settings::post_types();
$dragonbrokenlinks_option     = \DragonBrokenLinks\Settings::OPTION;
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
$dragonbrokenlinks_switches   = array(
	'scan_menus'     => __( 'Navigation menus', 'dragon-broken-links' ),
	'scan_templates' => __( 'Templates and navigation (site editor)', 'dragon-broken-links' ),
	'scan_meta'      => __( 'Custom fields', 'dragon-broken-links' ),
	'scan_comments'  => __( 'Approved comments', 'dragon-broken-links' ),
);
?>
<div class="wrap dui dragonbrokenlinks-wrap" id="dbl-app">
	<?php \DragonBrokenLinks\Admin::render_header( 'settings' ); ?>
	<hr class="wp-header-end">

	<?php \DragonBrokenLinks\Admin::render_pro_addon_notice(); ?>

	<?php \DragonBrokenLinks\Admin::render_tabs( 'settings' ); ?>

	<?php
	// All of them: options.php files "Settings saved." under 'general'.
	settings_errors();
	?>

	<form method="post" action="options.php" class="dui-frame dui-surface">
		<?php settings_fields( $dragonbrokenlinks_option ); ?>

		<section class="dui-setsec" aria-labelledby="dbl-set-scan">
			<div>
				<h2 id="dbl-set-scan"><?php esc_html_e( 'What to scan', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Published content of the ticked types is scanned: links, images, embedded frames and media, including reusable (synced) patterns. Every public post type is scanned until you narrow the list.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<fieldset class="dui-checks">
					<legend class="dbl-sublabel"><?php esc_html_e( 'Post types to scan', 'dragon-broken-links' ); ?></legend>
					<?php foreach ( $dragonbrokenlinks_post_types as $dragonbrokenlinks_type ) : ?>
						<?php $dragonbrokenlinks_type_object = get_post_type_object( $dragonbrokenlinks_type ); ?>
						<label>
							<input type="checkbox" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[post_types][]" value="<?php echo esc_attr( $dragonbrokenlinks_type ); ?>" <?php checked( in_array( $dragonbrokenlinks_type, $dragonbrokenlinks_selected, true ) ); ?> />
							<?php echo esc_html( $dragonbrokenlinks_type_object ? $dragonbrokenlinks_type_object->labels->name : $dragonbrokenlinks_type ); ?>
						</label>
					<?php endforeach; ?>
				</fieldset>
				<fieldset class="dui-setctl">
					<legend class="dbl-sublabel"><?php esc_html_e( 'Other places to look for links', 'dragon-broken-links' ); ?></legend>
					<?php foreach ( $dragonbrokenlinks_switches as $dragonbrokenlinks_key => $dragonbrokenlinks_label ) : ?>
						<div class="dui-swrow">
							<label for="dragonbrokenlinks-<?php echo esc_attr( $dragonbrokenlinks_key ); ?>"><b><?php echo esc_html( $dragonbrokenlinks_label ); ?></b></label>
							<input type="checkbox" class="dui-switch" role="switch" id="dragonbrokenlinks-<?php echo esc_attr( $dragonbrokenlinks_key ); ?>" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[<?php echo esc_attr( $dragonbrokenlinks_key ); ?>]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings[ $dragonbrokenlinks_key ] ) ); ?> />
						</div>
					<?php endforeach; ?>
				</fieldset>
				<details class="dui-more">
					<summary><?php esc_html_e( 'How this works', 'dragon-broken-links' ); ?></summary>
					<p><?php esc_html_e( 'Menus and templates are on by default: visitors see their links on every page. Navigation menus covers the custom links in classic menus (Appearance > Menus); they are reported with the menu they are in and changed there. Templates and navigation covers the templates, template parts and navigation menus you have edited in the site editor, for the active theme; their links are fixed from the report like a post\'s, by users who can edit the theme.', 'dragon-broken-links' ); ?></p>
					<p><?php esc_html_e( 'Custom fields and approved comments are off by default: each adds a database query for every post read. Web addresses in public custom fields (names not starting with an underscore) and links in approved comments are reported with the post they belong to; a post is read again when one of its comments is approved, edited or removed. Fixes and removals from the report, and domain replace, only change post content, so fix these links where they are stored.', 'dragon-broken-links' ); ?></p>
				</details>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-set-often">
			<div>
				<h2 id="dbl-set-often"><?php esc_html_e( 'How often', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'How often every link is re-checked in the background. A post is always re-read when it is saved.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<div class="dui-ctlrow">
					<label for="dragonbrokenlinks-recheck"><?php esc_html_e( 'Re-check links', 'dragon-broken-links' ); ?></label>
					<select id="dragonbrokenlinks-recheck" class="dui-input" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[recheck_interval]">
						<?php foreach ( $dragonbrokenlinks_cadences as $dragonbrokenlinks_value => $dragonbrokenlinks_label ) : ?>
							<option value="<?php echo esc_attr( $dragonbrokenlinks_value ); ?>" <?php selected( $dragonbrokenlinks_settings['recheck_interval'], $dragonbrokenlinks_value ); ?>><?php echo esc_html( $dragonbrokenlinks_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="dui-ctlrow">
					<label for="dragonbrokenlinks-full-scan"><?php esc_html_e( 'Full re-scan', 'dragon-broken-links' ); ?></label>
					<select id="dragonbrokenlinks-full-scan" class="dui-input" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[full_scan]" aria-describedby="dbl-full-scan-help">
						<?php foreach ( $dragonbrokenlinks_full_scans as $dragonbrokenlinks_value => $dragonbrokenlinks_label ) : ?>
							<option value="<?php echo esc_attr( $dragonbrokenlinks_value ); ?>" <?php selected( $dragonbrokenlinks_settings['full_scan'], $dragonbrokenlinks_value ); ?>><?php echo esc_html( $dragonbrokenlinks_label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<p class="dui-help" id="dbl-full-scan-help"><?php esc_html_e( 'Reads every post again in the background, so links that arrive without the post being saved (imports, custom fields, changes made outside the editor) are found. The background re-check above does the reading, a little at a time.', 'dragon-broken-links' ); ?></p>
				<div class="dui-ctlrow">
					<label for="dragonbrokenlinks-timeout"><?php esc_html_e( 'Request timeout', 'dragon-broken-links' ); ?></label>
					<input type="number" min="3" max="60" id="dragonbrokenlinks-timeout" class="dui-input" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[timeout]" value="<?php echo esc_attr( (string) $dragonbrokenlinks_settings['timeout'] ); ?>" aria-describedby="dbl-timeout-help" />
				</div>
				<p class="dui-help" id="dbl-timeout-help"><?php esc_html_e( 'Seconds to wait for an external link to respond (3–60).', 'dragon-broken-links' ); ?></p>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-set-excluded">
			<div>
				<h2 id="dbl-set-excluded"><label for="dragonbrokenlinks-exclusions"><?php esc_html_e( 'Excluded addresses', 'dragon-broken-links' ); ?></label></h2>
				<p class="dui-help"><?php esc_html_e( 'Addresses that are never checked or reported.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<textarea id="dragonbrokenlinks-exclusions" class="dui-input dui-mono" rows="6" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[exclusions]" spellcheck="false" aria-describedby="dbl-excluded-help"><?php echo esc_textarea( (string) $dragonbrokenlinks_settings['exclusions'] ); ?></textarea>
				<p class="dui-help" id="dbl-excluded-help"><?php esc_html_e( 'One rule per line: a full URL (https://example.com/page), a domain (example.com, which also covers www.example.com), all subdomains of a domain (*.example.com), or a URL pattern with * as a wildcard (https://amzn.to/*). Domains are not case-sensitive; paths are. Matching links are not checked and leave the report; they are listed under Excluded. Removing a rule brings its links back on the next check.', 'dragon-broken-links' ); ?></p>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-set-alerts">
			<div>
				<h2 id="dbl-set-alerts"><?php esc_html_e( 'Email alerts', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Hear about new broken links without opening the report.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<div class="dui-swrow">
					<label for="dragonbrokenlinks-alerts-enabled"><b><?php esc_html_e( 'Email a list of newly broken links when a scan finishes', 'dragon-broken-links' ); ?></b></label>
					<input type="checkbox" class="dui-switch" role="switch" id="dragonbrokenlinks-alerts-enabled" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[alerts_enabled]" value="1" <?php checked( ! empty( $dragonbrokenlinks_settings['alerts_enabled'] ) ); ?> />
				</div>
				<div class="dui-ctlrow">
					<label for="dragonbrokenlinks-alert-recipients"><?php esc_html_e( 'Send to', 'dragon-broken-links' ); ?></label>
					<input type="text" id="dragonbrokenlinks-alert-recipients" class="dui-input" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[alert_recipients]" value="<?php echo esc_attr( (string) $dragonbrokenlinks_settings['alert_recipients'] ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>" aria-describedby="dbl-alerts-help" />
				</div>
				<p class="dui-help" id="dbl-alerts-help"><?php esc_html_e( 'One or more email addresses, separated by commas. Left empty, the site admin email shown in the box is used. Only links that have newly become broken are sent; no email goes out when nothing new broke. A link that breaks when you re-check or restore it by hand is sent straight away, or with the email of the scan in progress if one is running.', 'dragon-broken-links' ); ?></p>
			</div>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-set-access">
			<div>
				<h2 id="dbl-set-access"><?php esc_html_e( 'Who can use the report', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'Who can see and fix broken links.', 'dragon-broken-links' ); ?></p>
			</div>
			<fieldset class="dui-setctl">
				<legend class="screen-reader-text"><?php esc_html_e( 'Who can use the report', 'dragon-broken-links' ); ?></legend>
				<label class="dui-radio">
					<input type="radio" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[report_access]" value="admins" <?php checked( $dragonbrokenlinks_settings['report_access'], 'admins' ); ?> />
					<span><b><?php esc_html_e( 'Administrators', 'dragon-broken-links' ); ?></b></span>
				</label>
				<label class="dui-radio">
					<input type="radio" name="<?php echo esc_attr( $dragonbrokenlinks_option ); ?>[report_access]" value="editors" <?php checked( $dragonbrokenlinks_settings['report_access'], 'editors' ); ?> />
					<span><b><?php esc_html_e( 'Editors and administrators', 'dragon-broken-links' ); ?></b></span>
				</label>
				<p class="dui-help"><?php esc_html_e( 'With editors allowed, anyone who can edit other people\'s posts can open the report, scan, re-check, dismiss and fix links in the posts they can edit. Templates and menus need the right to edit the theme. Settings, Bulk tools, the CSV export, the import and Create redirect stay with administrators.', 'dragon-broken-links' ); ?></p>
			</fieldset>
		</section>

		<section class="dui-setsec" aria-labelledby="dbl-set-delete">
			<div>
				<h2 id="dbl-set-delete"><?php esc_html_e( 'When the plugin is deleted', 'dragon-broken-links' ); ?></h2>
				<p class="dui-help"><?php esc_html_e( 'What happens to the link data.', 'dragon-broken-links' ); ?></p>
			</div>
			<div class="dui-setctl">
				<div class="dui-swrow">
					<label for="dragonbrokenlinks-delete-data"><b><?php esc_html_e( 'Delete all data on uninstall', 'dragon-broken-links' ); ?></b><?php esc_html_e( 'When the plugin is deleted, remove the link database and settings. Leave off to keep scan results for a future reinstall.', 'dragon-broken-links' ); ?></label>
					<input type="checkbox" class="dui-switch" role="switch" id="dragonbrokenlinks-delete-data" name="dragonbrokenlinks_delete_data_on_uninstall" value="1" <?php checked( (bool) get_option( 'dragonbrokenlinks_delete_data_on_uninstall' ) ); ?> />
				</div>
			</div>
		</section>

		<div class="dui-setfoot">
			<button type="submit" name="submit" id="submit" class="dui-btn dbl-btn-primary"><?php esc_html_e( 'Save changes', 'dragon-broken-links' ); ?></button>
		</div>
	</form>
</div>
