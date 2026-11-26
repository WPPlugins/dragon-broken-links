<?php
/**
 * Broken-links report screen.
 *
 * @package DragonBrokenLinks
 * @var \DragonBrokenLinks\Links_Table $dragonbrokenlinks_table    Prepared list table.
 * @var array<string,mixed>            $dragonbrokenlinks_progress Progress snapshot.
 * @var array<string,int>              $dragonbrokenlinks_tab_counts Report rows per state.
 * @var int                            $dragonbrokenlinks_redirected Rows in the Redirected view.
 */

defined( 'ABSPATH' ) || exit;

$dragonbrokenlinks_base   = admin_url( 'tools.php?page=dragon-broken-links' );
$dragonbrokenlinks_state  = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter.
$dragonbrokenlinks_counts = isset( $dragonbrokenlinks_tab_counts ) ? (array) $dragonbrokenlinks_tab_counts : array();

$dragonbrokenlinks_filters = array(
	''           => array( __( 'Needs attention', 'dragon-broken-links' ), (int) ( $dragonbrokenlinks_counts['broken'] ?? 0 ) + (int) ( $dragonbrokenlinks_counts['warning'] ?? 0 ) ),
	'broken'     => array( __( 'Broken', 'dragon-broken-links' ), (int) ( $dragonbrokenlinks_counts['broken'] ?? 0 ) ),
	'suspected'  => array( __( 'Suspected', 'dragon-broken-links' ), (int) ( $dragonbrokenlinks_counts['suspected'] ?? 0 ) ),
	'warning'    => array( __( 'Needs review', 'dragon-broken-links' ), (int) ( $dragonbrokenlinks_counts['warning'] ?? 0 ) ),
	'redirected' => array( __( 'Redirected', 'dragon-broken-links' ), isset( $dragonbrokenlinks_redirected ) ? (int) $dragonbrokenlinks_redirected : 0 ),
	'dismissed'  => array( __( 'Dismissed', 'dragon-broken-links' ), (int) ( $dragonbrokenlinks_counts['dismissed'] ?? 0 ) ),
	'excluded'   => array( __( 'Excluded', 'dragon-broken-links' ), (int) ( $dragonbrokenlinks_counts['excluded'] ?? 0 ) ),
);
?>
<div class="wrap dragon-ui dragonbrokenlinks-wrap">
	<h1 class="dragon-title"><span class="dragon-mark" aria-hidden="true"></span><?php esc_html_e( 'Dragon Broken Links', 'dragon-broken-links' ); ?></h1>
	<p class="dragon-sub"><?php esc_html_e( 'Local link checking - unlimited, no cloud, no credits.', 'dragon-broken-links' ); ?></p>

	<?php \DragonBrokenLinks\Admin::render_pro_addon_notice(); ?>

	<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
		<div class="notice notice-info inline"><p><?php esc_html_e( 'WP-Cron is turned off on this site (DISABLE_WP_CRON), so links are re-checked in the background only if your server runs wp-cron.php on a schedule. If it does not, click "Scan now" from time to time: a dead link is confirmed as broken after repeated failed checks a few hours apart.', 'dragon-broken-links' ); ?></p></div>
	<?php endif; ?>

	<?php \DragonBrokenLinks\Admin::render_tabs( 'report' ); ?>

	<div id="dragonbrokenlinks-notices" class="dragonbrokenlinks-notices"></div>

	<form method="get">
		<input type="hidden" name="page" value="dragon-broken-links" />
		<?php if ( '' !== $dragonbrokenlinks_state ) : ?>
			<input type="hidden" name="state" value="<?php echo esc_attr( $dragonbrokenlinks_state ); ?>" />
		<?php endif; ?>

		<div class="dragon-toolbar">
			<button type="button" class="button button-primary" id="dragonbrokenlinks-scan"><?php esc_html_e( 'Scan now', 'dragon-broken-links' ); ?></button>
			<span class="dragonbrokenlinks-scan-status" id="dragonbrokenlinks-scan-status" aria-live="polite"></span>
			<span class="dragonbrokenlinks-summary">
				<?php
				$dragonbrokenlinks_broken_count = (int) ( $dragonbrokenlinks_counts['broken'] ?? 0 );
				$dragonbrokenlinks_review_count = (int) ( $dragonbrokenlinks_counts['warning'] ?? 0 );
				$dragonbrokenlinks_posts_done   = (int) ( $dragonbrokenlinks_progress['posts_scanned'] ?? 0 );
				$dragonbrokenlinks_posts_total  = (int) ( $dragonbrokenlinks_progress['posts_total'] ?? 0 );
				echo esc_html(
					sprintf(
						/* translators: 1: broken-links phrase, 2: needs-review phrase, 3: scanned-posts phrase. */
						__( '%1$s · %2$s · %3$s', 'dragon-broken-links' ),
						sprintf(
							/* translators: %s: number of broken links. */
							_n( '%s broken', '%s broken', $dragonbrokenlinks_broken_count, 'dragon-broken-links' ),
							number_format_i18n( $dragonbrokenlinks_broken_count )
						),
						sprintf(
							/* translators: %s: number of links needing review. */
							_n( '%s needs review', '%s need review', $dragonbrokenlinks_review_count, 'dragon-broken-links' ),
							number_format_i18n( $dragonbrokenlinks_review_count )
						),
						sprintf(
							/* translators: 1: posts scanned, 2: total posts. */
							_n( 'scanned %1$s of %2$s post', 'scanned %1$s of %2$s posts', $dragonbrokenlinks_posts_total, 'dragon-broken-links' ),
							number_format_i18n( $dragonbrokenlinks_posts_done ),
							number_format_i18n( $dragonbrokenlinks_posts_total )
						)
					)
				);
				?>
			</span>

			<ul class="subsubsub">
				<?php foreach ( $dragonbrokenlinks_filters as $dragonbrokenlinks_key => $dragonbrokenlinks_filter ) : ?>
					<?php
					$dragonbrokenlinks_url = '' === $dragonbrokenlinks_key ? $dragonbrokenlinks_base : add_query_arg( 'state', $dragonbrokenlinks_key, $dragonbrokenlinks_base );
					$dragonbrokenlinks_cur = $dragonbrokenlinks_state === $dragonbrokenlinks_key ? ' class="current"' : '';
					?>
					<li>
						<a href="<?php echo esc_url( $dragonbrokenlinks_url ); ?>" data-dbl-view="<?php echo esc_attr( '' === $dragonbrokenlinks_key ? 'attention' : $dragonbrokenlinks_key ); ?>"<?php echo $dragonbrokenlinks_cur; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup. ?>><?php echo esc_html( $dragonbrokenlinks_filter[0] ); ?> <span class="count">(<?php echo esc_html( number_format_i18n( (int) $dragonbrokenlinks_filter[1] ) ); ?>)</span></a>
					</li>
				<?php endforeach; ?>
			</ul>

			<?php $dragonbrokenlinks_table->search_box( esc_html__( 'Search URLs', 'dragon-broken-links' ), 'dragonbrokenlinks' ); ?>
		</div>

		<?php if ( 'redirected' === $dragonbrokenlinks_state ) : ?>
			<p class="description dragonbrokenlinks-view-note"><?php esc_html_e( 'These links work, but every redirect on the way is permanent (301 or 308) and ends at a different address. Use final URL points the link straight there, through the same revision-safe edit as Edit URL. Temporary redirects (302, 303, 307) and links through well-known link shorteners are never listed, and neither are moves that only add https, www or a trailing slash; to keep any other link as it is, add it under Do not check these links.', 'dragon-broken-links' ); ?></p>
		<?php endif; ?>

		<ul class="dragonbrokenlinks-legend" aria-label="<?php esc_attr_e( 'Status key', 'dragon-broken-links' ); ?>">
			<li><span class="dragon-pill dragon-pill--broken"><?php esc_html_e( 'Broken', 'dragon-broken-links' ); ?></span> <?php esc_html_e( '404, 410 or no such domain - confirmed on three separate checks', 'dragon-broken-links' ); ?></li>
			<li><span class="dragon-pill dragon-pill--suspected"><?php esc_html_e( 'Suspected', 'dragon-broken-links' ); ?></span> <?php esc_html_e( 'failed once - re-checked before it counts', 'dragon-broken-links' ); ?></li>
			<li><span class="dragon-pill dragon-pill--warning"><?php esc_html_e( 'Needs review', 'dragon-broken-links' ); ?></span> <?php esc_html_e( '403, 429, timeout or server error - often bot-blocking; dismiss it if it works', 'dragon-broken-links' ); ?></li>
		</ul>

		<?php $dragonbrokenlinks_table->display(); ?>
	</form>
</div>
