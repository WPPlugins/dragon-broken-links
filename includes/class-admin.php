<?php
/**
 * Admin menu, screens and asset loading.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Tools → Broken Links screen (report, settings and bulk tools tabs), enqueues
 * the screen assets, and registers the settings.
 */
class Admin {

	/**
	 * The screen hook suffix, for asset scoping.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * The report's first page, built once while enqueueing and reused by the view.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $initial = null;

	/**
	 * The report's first page as enqueued, or null when the data layer is missing.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function initial_payload(): ?array {
		return self::$initial;
	}

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_init', array( Settings::class, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_filter( 'plugin_action_links_' . DRAGONBROKENLINKS_PLUGIN_BASENAME, array( $this, 'action_links' ) );
	}

	/**
	 * Report and Settings links on the Plugins screen, each only for users
	 * who may open it.
	 *
	 * @param mixed $links Action links.
	 * @return mixed
	 */
	public function action_links( $links ) {
		if ( ! is_array( $links ) ) {
			return $links;
		}
		// The whole screen needs the report capability; its Settings tab also
		// needs manage_options.
		if ( ! current_user_can( Settings::report_capability() ) ) {
			return $links;
		}
		$base = admin_url( 'tools.php?page=dragon-broken-links' );
		$ours = array(
			'report' => '<a href="' . esc_url( $base ) . '">' . esc_html__( 'Report', 'dragon-broken-links' ) . '</a>',
		);
		if ( current_user_can( 'manage_options' ) ) {
			$ours['settings'] = '<a href="' . esc_url( add_query_arg( 'tab', 'settings', $base ) ) . '">' . esc_html__( 'Settings', 'dragon-broken-links' ) . '</a>';
		}
		return $ours + $links;
	}

	/**
	 * Add the Tools submenu.
	 */
	public function add_menu(): void {
		$this->hook = (string) add_management_page(
			__( 'Dragon Broken Links', 'dragon-broken-links' ),
			__( 'Broken Links', 'dragon-broken-links' ),
			Settings::report_capability(),
			'dragon-broken-links',
			array( $this, 'render' )
		);
	}

	/**
	 * The tab being shown: one the current user may open, else the report.
	 *
	 * @return string
	 */
	public static function current_tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'report'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Tab switch only.
		return isset( self::tabs()[ $tab ] ) ? $tab : 'report';
	}

	/**
	 * On the report tab, the report fills the window below its own top, so the
	 * screen gets a body class that lets its stylesheet drop the admin footer.
	 *
	 * @param mixed $classes Space-separated body classes.
	 * @return mixed
	 */
	public function body_class( $classes ) {
		if ( ! is_string( $classes ) || '' === $this->hook ) {
			return $classes;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( null === $screen || $screen->id !== $this->hook || 'report' !== self::current_tab() ) {
			return $classes;
		}
		return $classes . ' dbl-report-screen';
	}

	/**
	 * The report's list arguments from the address bar, so a reload or a
	 * shared link opens the same view, search, type, sort and page.
	 *
	 * @return array<string,mixed>
	 */
	public static function list_args(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only list state in the address bar.
		$view = isset( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : '';
		if ( '' === $view && isset( $_GET['state'] ) ) {
			// Links into the 1.3 report used ?state=.
			$state = sanitize_key( wp_unslash( $_GET['state'] ) );
			$view  = 'warning' === $state ? 'review' : $state;
		}
		$args = array(
			'view' => $view,
			'q'    => isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '',
			'type' => isset( $_GET['type'] ) ? sanitize_key( wp_unslash( $_GET['type'] ) ) : 'all',
			'sort' => isset( $_GET['sort'] ) ? sanitize_key( wp_unslash( $_GET['sort'] ) ) : 'used',
			'dir'  => isset( $_GET['dir'] ) ? sanitize_key( wp_unslash( $_GET['dir'] ) ) : '',
			'page' => isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1,
		);
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$views = array( 'attention', 'broken', 'review', 'suspected', 'redirected', 'dismissed', 'excluded' );
		if ( ! in_array( $args['view'], $views, true ) ) {
			$args['view'] = 'attention';
		}
		if ( ! in_array( $args['type'], array( 'all', 'link', 'image', 'embed' ), true ) ) {
			$args['type'] = 'all';
		}
		$defaults = array(
			'used'    => 'desc',
			'newest'  => 'desc',
			'az'      => 'asc',
			'checked' => 'desc',
			'problem' => 'asc',
		);
		if ( ! isset( $defaults[ $args['sort'] ] ) ) {
			$args['sort'] = 'used';
		}
		if ( ! in_array( $args['dir'], array( 'asc', 'desc' ), true ) ) {
			$args['dir'] = $defaults[ $args['sort'] ];
		}
		return $args;
	}

	/**
	 * Enqueue the screen's assets on our screen only.
	 *
	 * @param string $hook Current screen hook.
	 */
	public function enqueue( string $hook ): void {
		if ( $hook !== $this->hook ) {
			return;
		}

		// The shared Dragon UI v2 kit, then this plugin's own rules where it differs.
		wp_enqueue_style(
			'dragonbrokenlinks-ui',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/css/dragon-ui-v2.css',
			array(),
			DRAGONBROKENLINKS_VERSION
		);

		wp_enqueue_style(
			'dragonbrokenlinks-admin',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/css/admin.css',
			array( 'dragonbrokenlinks-ui' ),
			DRAGONBROKENLINKS_VERSION
		);

		$tab = self::current_tab();

		if ( 'tools' === $tab ) {
			$this->enqueue_tools();
			return;
		}
		if ( 'report' !== $tab ) {
			return;
		}

		wp_enqueue_media();
		wp_enqueue_script(
			'dragonbrokenlinks-report',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/js/report.js',
			array( 'wp-a11y', 'utils' ),
			DRAGONBROKENLINKS_VERSION,
			true
		);

		$args    = self::list_args();
		$initial = null;
		if ( class_exists( Report_Data::class ) && method_exists( Report_Data::class, 'list_payload' ) ) {
			$initial = Report_Data::list_payload( $args );
		}
		self::$initial = is_array( $initial ) ? $initial : null;

		wp_localize_script(
			'dragonbrokenlinks-report',
			'dragonBrokenLinksReport',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( Ajax::NONCE ),
				'homeUrl'     => home_url( '/' ),
				'baseUrl'     => admin_url( 'tools.php?page=dragon-broken-links' ),
				'settingsUrl' => current_user_can( 'manage_options' ) ? add_query_arg( 'tab', 'settings', admin_url( 'tools.php?page=dragon-broken-links' ) ) : '',
				'locale'      => str_replace( '_', '-', get_user_locale() ),
				'i18n'        => self::report_strings(),
			)
		);

		// The list state and first page hold a search term, post titles and
		// addresses: printed with every HTML-significant character escaped, so
		// nothing in them can close the script element.
		wp_add_inline_script(
			'dragonbrokenlinks-report',
			'window.dragonBrokenLinksReportBoot = ' . wp_json_encode(
				array(
					'args'    => $args,
					'initial' => self::$initial,
				),
				JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
			) . ';',
			'before'
		);
	}

	/**
	 * Bulk tools assets: the bulk actions keep their jQuery script.
	 */
	private function enqueue_tools(): void {
		wp_enqueue_script(
			'dragonbrokenlinks-admin',
			DRAGONBROKENLINKS_PLUGIN_URL . 'admin/js/admin.js',
			array( 'jquery', 'wp-a11y' ),
			DRAGONBROKENLINKS_VERSION,
			true
		);

		$bulk_nonce = class_exists( Bulk::class, false ) && current_user_can( 'manage_options' ) ? wp_create_nonce( Bulk::NONCE ) : '';

		wp_localize_script(
			'dragonbrokenlinks-admin',
			'dragonBrokenLinks',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'bulkNonce' => $bulk_nonce,
				'i18n'      => array(
					'working'        => __( 'Working…', 'dragon-broken-links' ),
					'genericErr'     => __( 'Something went wrong. Reload the page and try again.', 'dragon-broken-links' ),
					'confirmDomain'  => __( 'Replace this domain in every broken, suspected and needs-review link? On posts and pages, each change creates a revision you can restore.', 'dragon-broken-links' ),
					'confirmBulkDis' => __( 'Dismiss every needs-review link? You can restore them from the Dismissed view.', 'dragon-broken-links' ),
					'needDomains'    => __( 'Enter both domains.', 'dragon-broken-links' ),
				),
			)
		);
	}

	/**
	 * Every string the report screen's script shows. Counts arrive already
	 * formatted and pluralised from the server.
	 *
	 * @return array<string,string>
	 */
	public static function report_strings(): array {
		return array(
			// Views and list.
			'viewAttention'   => __( 'Needs attention', 'dragon-broken-links' ),
			'viewBroken'      => __( 'Broken', 'dragon-broken-links' ),
			'viewReview'      => __( 'Needs review', 'dragon-broken-links' ),
			'viewSuspected'   => __( 'Suspected', 'dragon-broken-links' ),
			'viewRedirected'  => __( 'Redirected', 'dragon-broken-links' ),
			'viewDismissed'   => __( 'Dismissed', 'dragon-broken-links' ),
			'viewExcluded'    => __( 'Excluded', 'dragon-broken-links' ),
			'colAddress'      => __( 'Address', 'dragon-broken-links' ),
			'colProblem'      => __( 'Problem', 'dragon-broken-links' ),
			'colFound'        => __( 'Found in', 'dragon-broken-links' ),
			'colChecked'      => __( 'Last checked', 'dragon-broken-links' ),
			'sortTable'       => __( 'Sort the list', 'dragon-broken-links' ),
			/* translators: %s: column name, e.g. Address. */
			'sortByCol'       => __( 'Sort by %s', 'dragon-broken-links' ),
			/* translators: 1: column name, e.g. Address, 2: the order, e.g. "A to Z". */
			'colSortedAs'     => __( '%1$s, sorted %2$s', 'dragon-broken-links' ),
			'dirAzAsc'        => __( 'A to Z', 'dragon-broken-links' ),
			'dirAzDesc'       => __( 'Z to A', 'dragon-broken-links' ),
			'dirProblemAsc'   => __( 'broken first', 'dragon-broken-links' ),
			'dirProblemDesc'  => __( 'broken last', 'dragon-broken-links' ),
			'dirUsedDesc'     => __( 'most used first', 'dragon-broken-links' ),
			'dirUsedAsc'      => __( 'least used first', 'dragon-broken-links' ),
			'dirCheckedDesc'  => __( 'most recently checked first', 'dragon-broken-links' ),
			'dirCheckedAsc'   => __( 'least recently checked first', 'dragon-broken-links' ),
			'sortUsedDesc'    => __( 'Most used first', 'dragon-broken-links' ),
			'sortUsedAsc'     => __( 'Least used first', 'dragon-broken-links' ),
			'sortNewestDesc'  => __( 'Newest first', 'dragon-broken-links' ),
			'sortNewestAsc'   => __( 'Oldest first', 'dragon-broken-links' ),
			'sortAzAsc'       => __( 'Address A to Z', 'dragon-broken-links' ),
			'sortAzDesc'      => __( 'Address Z to A', 'dragon-broken-links' ),
			'sortCheckedDesc' => __( 'Recently checked', 'dragon-broken-links' ),
			'sortCheckedAsc'  => __( 'Least recently checked', 'dragon-broken-links' ),
			'sortProblemAsc'  => __( 'Problems first', 'dragon-broken-links' ),
			'sortProblemDesc' => __( 'Problems last', 'dragon-broken-links' ),
			'previous'        => __( 'Previous', 'dragon-broken-links' ),
			'next'            => __( 'Next', 'dragon-broken-links' ),
			'loading'         => __( 'Loading…', 'dragon-broken-links' ),
			'listErrTitle'    => __( 'The list could not be loaded', 'dragon-broken-links' ),
			'detailErrTitle'  => __( 'This link could not be loaded', 'dragon-broken-links' ),
			'tryAgain'        => __( 'Try again', 'dragon-broken-links' ),
			'linksLabel'      => __( 'Links', 'dragon-broken-links' ),
			'noMatchTitle'    => __( 'No links match', 'dragon-broken-links' ),
			'noMatchText'     => __( 'Try another search, or choose All types.', 'dragon-broken-links' ),
			'clearSearch'     => __( 'Clear search', 'dragon-broken-links' ),
			'waitTitle'       => __( 'No confirmed broken links yet', 'dragon-broken-links' ),
			'waitText'        => __( 'Links that failed once are checked again a few hours apart before they count as broken, so a site that was only down for a moment does not end up on your list. Nothing needs you yet.', 'dragon-broken-links' ),
			/* translators: %s: number of suspected links. */
			'waitButton'      => __( 'Show suspected links (%s)', 'dragon-broken-links' ),
			'emptyAttention'  => __( 'Nothing needs attention', 'dragon-broken-links' ),
			'emptyAttentionT' => __( 'Every link checked in the last scan works.', 'dragon-broken-links' ),
			'emptyBroken'     => __( 'No broken links', 'dragon-broken-links' ),
			'emptyBrokenT'    => __( 'Nothing has failed three checks in a row.', 'dragon-broken-links' ),
			'emptyReview'     => __( 'Nothing to review', 'dragon-broken-links' ),
			'emptyReviewT'    => __( 'No site refused our checks.', 'dragon-broken-links' ),
			'emptySuspected'  => __( 'Nothing waiting', 'dragon-broken-links' ),
			'emptySuspectedT' => __( 'No links are waiting for another check.', 'dragon-broken-links' ),
			'emptyRedirected' => __( 'No moved links', 'dragon-broken-links' ),
			'emptyRedirectT'  => __( 'None of your links point at an address that has moved permanently.', 'dragon-broken-links' ),
			'emptyDismissed'  => __( 'Nothing dismissed', 'dragon-broken-links' ),
			'emptyDismissedT' => __( 'Links you dismiss are listed here, so you can bring them back.', 'dragon-broken-links' ),
			'emptyExcluded'   => __( 'Nothing excluded', 'dragon-broken-links' ),
			'emptyExcludedT'  => __( 'Addresses you add under Settings, Excluded addresses, are listed here and never checked.', 'dragon-broken-links' ),

			// Onboarding and scanning.
			'onboardTitle'    => __( 'Check your site for broken links', 'dragon-broken-links' ),
			'onboardText'     => __( 'The first scan reads your published posts, pages and menus, and checks every link, image and embed in them.', 'dragon-broken-links' ),
			'onboardButton'   => __( 'Run the first scan', 'dragon-broken-links' ),
			'firstScanTitle'  => __( 'Checking your site for the first time', 'dragon-broken-links' ),
			'firstScanText'   => __( 'Reading your published content and checking every link, image and embed it finds.', 'dragon-broken-links' ),
			'pointLeave'      => __( 'It runs a little at a time in the background. You can leave this page.', 'dragon-broken-links' ),
			'pointLocal'      => __( 'Everything is checked from this server. Nothing is sent to an outside service, and there is no limit on links.', 'dragon-broken-links' ),
			'pointThree'      => __( 'A link only counts as broken after three failed checks a few hours apart, so a site that was down for a moment does not land on your list.', 'dragon-broken-links' ),
			'scanProgress'    => __( 'Scan progress', 'dragon-broken-links' ),
			'scanNow'         => __( 'Scan now', 'dragon-broken-links' ),
			'scanningButton'  => __( 'Scanning…', 'dragon-broken-links' ),
			'scanning'        => __( 'Starting scan…', 'dragon-broken-links' ),
			'scanBusy'        => __( 'Another scan is already running (background re-check); waiting for it…', 'dragon-broken-links' ),
			'retrying'        => __( 'That took a while - retrying…', 'dragon-broken-links' ),
			/* translators: 1: number of posts read, 2: number of links checked. */
			'scanDone'        => __( 'Scan finished. Posts read: %1$s. Links checked: %2$s.', 'dragon-broken-links' ),
			'scanStillBusy'   => __( 'Another scan is still running in the background. Try Scan now again in a few minutes.', 'dragon-broken-links' ),
			'genericErr'      => __( 'Something went wrong. Reload the page and try again.', 'dragon-broken-links' ),

			// Reading pane toolbar.
			'close'           => __( 'Close and go back to the list', 'dragon-broken-links' ),
			'closeTitle'      => __( 'Close (Esc)', 'dragon-broken-links' ),
			'allLinks'        => __( 'All links', 'dragon-broken-links' ),
			'recheck'         => __( 'Re-check', 'dragon-broken-links' ),
			'recheckTitle'    => __( 'Check it again now', 'dragon-broken-links' ),
			'dismiss'         => __( 'Dismiss', 'dragon-broken-links' ),
			'dismissTitle'    => __( 'Hide it from this report wherever it appears', 'dragon-broken-links' ),
			'restore'         => __( 'Bring it back', 'dragon-broken-links' ),
			'restoreTitle'    => __( 'Bring it back into the report', 'dragon-broken-links' ),
			'prevLink'        => __( 'Previous link (K)', 'dragon-broken-links' ),
			'nextLink'        => __( 'Next link (J)', 'dragon-broken-links' ),
			/* translators: 1: position of the open link in the list, 2: number of links in the list. */
			'posOf'           => __( '%1$s of %2$s', 'dragon-broken-links' ),

			// Summary and status cards.
			'openNewTab'      => __( 'Open this address in a new tab', 'dragon-broken-links' ),
			'forwardsTo'      => __( 'Now forwards to', 'dragon-broken-links' ),
			'checkTitle'      => __( 'Check it yourself', 'dragon-broken-links' ),
			'checkHelp'       => __( 'Open it in a new tab. If it opens correctly, you can dismiss this warning.', 'dragon-broken-links' ),
			'openLink'        => __( 'Open link', 'dragon-broken-links' ),
			'itOpens'         => __( 'It opens, dismiss', 'dragon-broken-links' ),
			'beingChecked'    => __( 'Being checked again', 'dragon-broken-links' ),
			'stepFirst'       => __( 'First check failed', 'dragon-broken-links' ),
			'stepSecond'      => __( 'Second check', 'dragon-broken-links' ),
			'stepThird'       => __( 'Third check', 'dragon-broken-links' ),
			'stepStill'       => __( 'Still failing?', 'dragon-broken-links' ),
			'stepStillText'   => __( 'It moves to Broken, under Needs attention.', 'dragon-broken-links' ),
			'stepDuringScan'  => __( 'during the last scan', 'dragon-broken-links' ),
			'stepLater'       => __( 'a few hours later', 'dragon-broken-links' ),
			'stepAfter'       => __( 'a few hours after that', 'dragon-broken-links' ),
			'recheckHint'     => __( 'This happens on its own. To check it now, use Re-check in the toolbar above.', 'dragon-broken-links' ),
			'dismissedTitle'  => __( 'Dismissed', 'dragon-broken-links' ),
			'dismissedHelp'   => __( 'To list it and check it again, use Bring it back in the toolbar above.', 'dragon-broken-links' ),
			'excludedTitle'   => __( 'Excluded by a rule', 'dragon-broken-links' ),
			/* translators: %s: the exclusion rule, e.g. *.example.com. */
			'excludedRule'    => __( 'It matches “%s” in Settings, Excluded addresses. Excluded addresses are never checked.', 'dragon-broken-links' ),
			'excludedNoRule'  => __( 'It matches one of the excluded addresses in Settings. Excluded addresses are never checked.', 'dragon-broken-links' ),
			'editExcluded'    => __( 'Edit excluded addresses', 'dragon-broken-links' ),

			// Fixing.
			'fixLink'         => __( 'Fix the link', 'dragon-broken-links' ),
			'fixImage'        => __( 'Fix the image', 'dragon-broken-links' ),
			'fixEmbed'        => __( 'Fix the embed', 'dragon-broken-links' ),
			'updateLink'      => __( 'Update the link', 'dragon-broken-links' ),
			'newAddress'      => __( 'New address', 'dragon-broken-links' ),
			'reset'           => __( 'Reset', 'dragon-broken-links' ),
			'hint'            => __( 'Starts with https://, or with / for a page on your site.', 'dragon-broken-links' ),
			'multiHelp'       => __( 'Type it once, then save it in each place below. Each save keeps a revision.', 'dragon-broken-links' ),
			'multiHelpMoved'  => __( 'Save the new address in each place below. Each save keeps a revision.', 'dragon-broken-links' ),
			/* translators: 1: post title, 2: kind of content, e.g. Post or Page. */
			'replacesIn'      => __( 'Replaces it in %1$s (%2$s). A revision is kept.', 'dragon-broken-links' ),
			'save'            => __( 'Save', 'dragon-broken-links' ),
			'useNew'          => __( 'Use the new address', 'dragon-broken-links' ),
			'saveHere'        => __( 'Save here', 'dragon-broken-links' ),
			'updateHere'      => __( 'Update here', 'dragon-broken-links' ),
			/* translators: %s: post title. */
			'saveHereIn'      => __( 'Save the new address in %s', 'dragon-broken-links' ),
			'edit'            => __( 'Edit', 'dragon-broken-links' ),
			/* translators: %s: post title. */
			'editIn'          => __( 'Edit %s', 'dragon-broken-links' ),
			'view'            => __( 'View', 'dragon-broken-links' ),
			/* translators: %s: post title. */
			'viewIn'          => __( 'View %s', 'dragon-broken-links' ),
			'media'           => __( 'Choose from Media Library', 'dragon-broken-links' ),
			'mediaTitle'      => __( 'Choose the image to use instead', 'dragon-broken-links' ),
			'mediaButton'     => __( 'Use this image', 'dragon-broken-links' ),
			/* translators: %s: a file name and month, e.g. mill-visit.jpg from May 2024. */
			'didYouMean'      => __( 'Did you mean %s?', 'dragon-broken-links' ),
			'useThis'         => __( 'Use this', 'dragon-broken-links' ),
			'replaceOpen'     => __( 'Replace the address', 'dragon-broken-links' ),
			'whereAppears'    => __( 'Where it appears', 'dragon-broken-links' ),
			'canFixHere'      => __( 'Can be fixed here', 'dragon-broken-links' ),
			'changeWhere'     => __( 'Change these where they are', 'dragon-broken-links' ),
			'noEdit'          => __( 'The plugin cannot edit these places. Change the address in each one’s own editor.', 'dragon-broken-links' ),
			/* translators: %s: number of places. */
			'showAll'         => __( 'Show all places (%s)', 'dragon-broken-links' ),
			/* translators: 1: places shown, 2: places in all. */
			'capped'          => __( 'Showing the first %1$s of %2$s places.', 'dragon-broken-links' ),
			'errEmpty'        => __( 'Type the new address.', 'dragon-broken-links' ),
			'errSpace'        => __( 'An address cannot contain spaces.', 'dragon-broken-links' ),
			/* translators: %s: the address with https:// added, as an example. */
			'errScheme'       => __( 'Add https:// at the start, for example %s', 'dragon-broken-links' ),
			'errStart'        => __( 'Start with https:// for another site, or / for a page on your site.', 'dragon-broken-links' ),
			'errSame'         => __( 'That is the address that is broken. Type the new one.', 'dragon-broken-links' ),

			// More actions.
			'more'            => __( 'More actions', 'dragon-broken-links' ),
			'redirTitle'      => __( 'Send visitors somewhere else', 'dragon-broken-links' ),
			'redirHelp'       => __( 'Adds a redirect in Dragon Redirect Manager, so the old address works again everywhere.', 'dragon-broken-links' ),
			'createRedirect'  => __( 'Create redirect', 'dragon-broken-links' ),
			'redirectTo'      => __( 'Redirect this address to', 'dragon-broken-links' ),
			'cancel'          => __( 'Cancel', 'dragon-broken-links' ),
			'removeLinkT'     => __( 'Remove the link', 'dragon-broken-links' ),
			'removeImageT'    => __( 'Remove the image', 'dragon-broken-links' ),
			'removeEmbedT'    => __( 'Remove the embed', 'dragon-broken-links' ),
			'removeLinkH'     => __( 'The words stay. Only the link is taken out. A revision is kept.', 'dragon-broken-links' ),
			'removeImageH'    => __( 'The image is taken out of the post. A revision is kept.', 'dragon-broken-links' ),
			'removeEmbedH'    => __( 'The embed is taken out of the post. A revision is kept.', 'dragon-broken-links' ),
			'removeLink'      => __( 'Remove link', 'dragon-broken-links' ),
			'removeImage'     => __( 'Remove image', 'dragon-broken-links' ),
			'removeEmbed'     => __( 'Remove embed', 'dragon-broken-links' ),
			'removeMixedT'    => __( 'Remove it', 'dragon-broken-links' ),
			'removeMixedH'    => __( 'Where it is a link, only the link is taken out and the words stay. Where it is embedded, the embed is taken out. A revision is kept.', 'dragon-broken-links' ),
			'choosePlaces'    => __( 'Choose places', 'dragon-broken-links' ),
			'done'            => __( 'Done', 'dragon-broken-links' ),
			'removeHere'      => __( 'Remove here', 'dragon-broken-links' ),
			/* translators: %s: post title. */
			'removeFrom'      => __( 'Remove it from %s', 'dragon-broken-links' ),

			// Results.
			/* translators: %s: post title. */
			'savedIn'         => __( 'Saved in “%s”. A revision was kept.', 'dragon-broken-links' ),
			/* translators: %s: post title. */
			'removedFrom'     => __( 'Removed from “%s”. A revision was kept.', 'dragon-broken-links' ),
			/* translators: %s: how many places are left to fix, e.g. "3 places left". */
			'leftSentence'    => __( '%s.', 'dragon-broken-links' ),
			'dismissed'       => __( 'Dismissed. Hidden from this report wherever it appears.', 'dragon-broken-links' ),
			'undo'            => __( 'Undo', 'dragon-broken-links' ),
			/* translators: keyboard shortcut for undo on Windows and Linux; use the key names printed on keyboards in your language. */
			'keyCtrlZ'        => __( 'Ctrl+Z', 'dragon-broken-links' ),
			/* translators: keyboard shortcut for undo on a Mac. */
			'keyCmdZ'         => __( 'Command+Z', 'dragon-broken-links' ),
			/* translators: %s: keyboard shortcut, e.g. Ctrl+Z. */
			'undoPress'       => __( 'Press %s to undo.', 'dragon-broken-links' ),
			'openPost'        => __( 'Open in the editor', 'dragon-broken-links' ),
			'openMenu'        => __( 'Open the menu', 'dragon-broken-links' ),
			'openPattern'     => __( 'Open the pattern in the editor', 'dragon-broken-links' ),
			'statusKey'       => __( 'What the statuses mean', 'dragon-broken-links' ),
			'show'            => __( 'Show', 'dragon-broken-links' ),
		);
	}

	/**
	 * The screen's tabs: slug => label. Settings and Bulk tools are for
	 * administrators only, also when editors may use the report.
	 *
	 * @return array<string,string>
	 */
	public static function tabs(): array {
		$tabs = array(
			'report' => __( 'Report', 'dragon-broken-links' ),
		);
		if ( ! current_user_can( 'manage_options' ) ) {
			return $tabs;
		}
		$tabs['settings'] = __( 'Settings', 'dragon-broken-links' );
		if ( ! Plugin::pro_addon_active() ) {
			$tabs['tools'] = __( 'Bulk tools', 'dragon-broken-links' );
		}
		return $tabs;
	}

	/**
	 * Print the screen header: the mark, the title and, on the report, the
	 * scan status and Scan now.
	 *
	 * @param string $current     Current tab slug.
	 * @param string $status_line Scan status line for the report; '' elsewhere.
	 */
	public static function render_header( string $current, string $status_line = '' ): void {
		echo '<div class="dui-head">';
		echo '<span class="dui-mark" aria-hidden="true"></span>';
		echo '<h1>' . esc_html__( 'Dragon Broken Links', 'dragon-broken-links' ) . '</h1>';
		if ( 'report' === $current ) {
			echo '<div class="dui-headright" id="dbl-headright">';
			echo '<span class="dui-status" id="dbl-status" aria-live="polite">' . esc_html( $status_line ) . '</span>';
			echo '<button type="button" class="dui-btn dbl-btn-scan" id="dbl-scan" data-dbl-scan>';
			echo '<svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 12a9 9 0 1 1-3-6.7L21 8"/><path d="M21 3v5h-5"/></svg>';
			echo '<span>' . esc_html__( 'Scan now', 'dragon-broken-links' ) . '</span></button>';
			echo '</div>';
		}
		echo '</div>';
	}

	/**
	 * Print the screen's tab bar.
	 *
	 * @param string $current Current tab slug.
	 */
	public static function render_tabs( string $current ): void {
		$base = admin_url( 'tools.php?page=dragon-broken-links' );
		echo '<nav class="dui-tabs" aria-label="' . esc_attr__( 'Broken Links sections', 'dragon-broken-links' ) . '">';
		foreach ( self::tabs() as $slug => $label ) {
			$url          = 'report' === $slug ? $base : add_query_arg( 'tab', $slug, $base );
			$current_attr = $slug === $current ? ' class="is-active" aria-current="page"' : '';
			echo '<a href="' . esc_url( $url ) . '" data-dbl-tab="' . esc_attr( $slug ) . '"' . $current_attr . '>' . esc_html( $label ) . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $current_attr is static markup.
		}
		echo '</nav>';
	}

	/**
	 * Ask for the Pro add-on to be deactivated while it is active: its own
	 * copies keep the built-in features switched off, none of its settings
	 * are carried over, and its webhook, Slack and history features have no
	 * built-in counterpart.
	 */
	public static function render_pro_addon_notice(): void {
		if ( ! Plugin::pro_addon_active() ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Dragon Broken Links Pro is still active. Scheduled scans, email alerts, custom field and comment scanning, bulk fixes and CSV export are now built into Dragon Broken Links, and stay off while the add-on is active. Deactivate the Pro add-on on the Plugins screen, then turn on email alerts and custom field or comment scanning under Settings if you want them: the add-on\'s settings are not carried over. Webhook and Slack alerts and the scan history chart are not part of Dragon Broken Links.', 'dragon-broken-links' ) . '</p></div>';
	}

	/**
	 * Render the screen (report, settings or bulk tools tab).
	 */
	public function render(): void {
		if ( ! current_user_can( Settings::report_capability() ) ) {
			return;
		}

		$tab = self::current_tab();

		if ( 'settings' === $tab ) {
			require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/settings.php';
			return;
		}

		if ( 'tools' === $tab ) {
			require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/tools.php';
			return;
		}

		require DRAGONBROKENLINKS_PLUGIN_DIR . 'admin/views/report.php';
	}
}
