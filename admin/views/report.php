<?php
/**
 * Report screen: one frame with the views rail, the list of problem
 * addresses and the reading pane. admin/js/report.js fills it from the
 * first page embedded by Admin::enqueue() and from the report AJAX actions.
 *
 * @package DragonBrokenLinks
 */

defined( 'ABSPATH' ) || exit;

$dragonbrokenlinks_initial = \DragonBrokenLinks\Admin::initial_payload();
$dragonbrokenlinks_status  = is_array( $dragonbrokenlinks_initial ) && isset( $dragonbrokenlinks_initial['status'] ) ? (string) $dragonbrokenlinks_initial['status'] : '';
$dragonbrokenlinks_key     = array(
	'broken'     => array( __( 'Broken', 'dragon-broken-links' ), __( 'Failed three checks, hours apart.', 'dragon-broken-links' ) ),
	'review'     => array( __( 'Needs review', 'dragon-broken-links' ), __( 'The other site refused or did not answer. Often it only blocks checkers.', 'dragon-broken-links' ) ),
	'suspected'  => array( __( 'Suspected', 'dragon-broken-links' ), __( 'Failed once. Being checked again before it counts.', 'dragon-broken-links' ) ),
	'redirected' => array( __( 'Redirected', 'dragon-broken-links' ), __( 'Still works, but has moved permanently.', 'dragon-broken-links' ) ),
);
$dragonbrokenlinks_chev    = '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
?>
<div class="wrap dui dragonbrokenlinks-wrap" id="dbl-app">
	<?php \DragonBrokenLinks\Admin::render_header( 'report', $dragonbrokenlinks_status ); ?>
	<hr class="wp-header-end">

	<?php \DragonBrokenLinks\Admin::render_pro_addon_notice(); ?>

	<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
		<div class="notice notice-info inline"><p><?php esc_html_e( 'WP-Cron is turned off on this site (DISABLE_WP_CRON), so links are re-checked in the background only if your server runs wp-cron.php on a schedule. If it does not, click "Scan now" from time to time: a dead link is confirmed as broken after repeated failed checks a few hours apart.', 'dragon-broken-links' ); ?></p></div>
	<?php endif; ?>

	<?php \DragonBrokenLinks\Admin::render_tabs( 'report' ); ?>

	<section class="dui-frame dbl-reportframe" id="dbl-frame" aria-label="<?php esc_attr_e( 'Broken links report', 'dragon-broken-links' ); ?>">
		<div class="dui-onboard" id="dbl-onboard" hidden></div>
		<div class="dbl-report" id="dbl-report">
			<div class="dbl-railcol">
				<nav aria-label="<?php esc_attr_e( 'Report views', 'dragon-broken-links' ); ?>" id="dbl-rail"></nav>
				<details class="dui-key" id="dbl-key" data-dbl-key>
					<summary><?php esc_html_e( 'What the statuses mean', 'dragon-broken-links' ); ?> <?php echo $dragonbrokenlinks_chev; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?></summary>
					<ul class="dui-keylist">
						<?php foreach ( $dragonbrokenlinks_key as $dragonbrokenlinks_state => $dragonbrokenlinks_text ) : ?>
							<li class="is-<?php echo esc_attr( $dragonbrokenlinks_state ); ?>"><span class="dui-dot dbl-sdot" aria-hidden="true"></span><span><strong><?php echo esc_html( $dragonbrokenlinks_text[0] ); ?></strong><span class="dui-muted"><?php echo esc_html( $dragonbrokenlinks_text[1] ); ?></span></span></li>
						<?php endforeach; ?>
					</ul>
				</details>
			</div>
			<section class="dui-listcol" aria-labelledby="dbl-list-title">
				<div class="dui-listhead">
					<div class="dui-lt">
						<div class="dui-viewpick">
							<label class="screen-reader-text" for="dbl-viewselect"><?php esc_html_e( 'Show', 'dragon-broken-links' ); ?></label>
							<select id="dbl-viewselect" class="dui-input" style="font-weight:600" data-dbl-viewselect></select>
							<button type="button" class="dui-btn dbl-btn-icon dbl-btn-text" id="dbl-keybtn" aria-expanded="false" aria-controls="dbl-keypop" aria-label="<?php esc_attr_e( 'What the statuses mean', 'dragon-broken-links' ); ?>" title="<?php esc_attr_e( 'What the statuses mean', 'dragon-broken-links' ); ?>" data-dbl-keybtn>
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.5-3 4"/><path d="M12 17h.01"/></svg>
							</button>
							<div class="dbl-keypop" id="dbl-keypop" role="dialog" aria-label="<?php esc_attr_e( 'What the statuses mean', 'dragon-broken-links' ); ?>" hidden>
								<div class="dbl-keypop-title"><?php esc_html_e( 'What the statuses mean', 'dragon-broken-links' ); ?></div>
								<ul class="dui-keylist">
									<?php foreach ( $dragonbrokenlinks_key as $dragonbrokenlinks_state => $dragonbrokenlinks_text ) : ?>
										<li class="is-<?php echo esc_attr( $dragonbrokenlinks_state ); ?>"><span class="dui-dot dbl-sdot" aria-hidden="true"></span><span><strong><?php echo esc_html( $dragonbrokenlinks_text[0] ); ?></strong><span class="dui-muted"><?php echo esc_html( $dragonbrokenlinks_text[1] ); ?></span></span></li>
									<?php endforeach; ?>
								</ul>
							</div>
						</div>
						<h2 id="dbl-list-title"></h2>
						<span class="dui-count" id="dbl-count"></span>
					</div>
					<div class="dui-lc" id="dbl-tools">
						<div class="dui-search">
							<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
							<label for="dbl-q" class="screen-reader-text"><?php esc_html_e( 'Search links', 'dragon-broken-links' ); ?></label>
							<input id="dbl-q" type="search" class="dui-input" placeholder="<?php esc_attr_e( 'Search links or posts', 'dragon-broken-links' ); ?>" autocomplete="off" data-dbl-search>
						</div>
						<label for="dbl-type" class="screen-reader-text"><?php esc_html_e( 'Type', 'dragon-broken-links' ); ?></label>
						<select id="dbl-type" class="dui-input" data-dbl-type>
							<option value="all"><?php esc_html_e( 'All types', 'dragon-broken-links' ); ?></option>
							<option value="link"><?php esc_html_e( 'Links', 'dragon-broken-links' ); ?></option>
							<option value="image"><?php esc_html_e( 'Images', 'dragon-broken-links' ); ?></option>
							<option value="embed"><?php esc_html_e( 'Embeds', 'dragon-broken-links' ); ?></option>
						</select>
						<span class="dbl-sortwrap">
							<label for="dbl-sort" class="screen-reader-text"><?php esc_html_e( 'Sort', 'dragon-broken-links' ); ?></label>
							<select id="dbl-sort" class="dui-input" data-dbl-sort></select>
						</span>
					</div>
				</div>
				<p class="dui-note" id="dbl-note" hidden></p>
				<div id="dbl-colhead"></div>
				<ul class="dui-list" id="dbl-list" aria-labelledby="dbl-list-title"></ul>
				<div id="dbl-pager"></div>
			</section>
			<div class="dbl-detailcol" id="dbl-detail" tabindex="-1" aria-label="<?php esc_attr_e( 'Selected link', 'dragon-broken-links' ); ?>"></div>
		</div>
	</section>
	<noscript><p><?php esc_html_e( 'The report needs JavaScript. Turn it on in your browser to see and fix broken links.', 'dragon-broken-links' ); ?></p></noscript>
</div>
<div class="dui-toast" id="dbl-toast" hidden></div>
