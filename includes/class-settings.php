<?php
/**
 * Plugin settings: storage, sanitization and policy wiring.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Owns the single settings option and applies it to the check policy on every
 * request (front, cron and admin), so scan behaviour honours the site's choices.
 */
class Settings {

	/**
	 * Option name and Settings-API group (4+ char prefix, WP.org compliant).
	 */
	const OPTION = 'dragonbrokenlinks_settings';

	/**
	 * Defaults.
	 *
	 * The scanned post types are deliberately absent: until the site chooses,
	 * every public post type is scanned (see post_types()), and that list is
	 * only known once post types are registered.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			'timeout'          => 10,
			'recheck_interval' => 'weekly',
			'full_scan'        => 'weekly',
			'alerts_enabled'   => 0,
			'alert_recipients' => '',
			'scan_meta'        => 0,
			'scan_comments'    => 0,
			'scan_menus'       => 1,
			'scan_templates'   => 1,
			'exclusions'       => '',
			'report_access'    => 'admins',
		);
	}

	/**
	 * Who may use the report, keyed by setting value: the capability each
	 * choice requires.
	 *
	 * @return array<string,string>
	 */
	public static function report_access_levels(): array {
		return array(
			'admins'  => 'manage_options',
			'editors' => 'edit_others_posts',
		);
	}

	/**
	 * The capability that opens the report and its per-link actions:
	 * manage_options, or edit_others_posts when editors may use it.
	 * Settings, Bulk tools, the CSV export and the import always need
	 * manage_options.
	 *
	 * @return string
	 */
	public static function report_capability(): string {
		$levels = self::report_access_levels();
		$chosen = (string) self::get()['report_access'];
		return $levels[ $chosen ] ?? 'manage_options';
	}

	/**
	 * The non-public post types the "Also scan" boxes add: classic menu items
	 * and the site editor's templates, template parts and navigation menus.
	 *
	 * @param array<string,mixed>|null $settings Settings (null = the saved ones).
	 * @return array<int,string>
	 */
	public static function extra_post_types( ?array $settings = null ): array {
		$settings = $settings ?? self::get();
		$types    = array();
		if ( ! empty( $settings['scan_menus'] ) ) {
			$types[] = Site_Sources::MENU_ITEM;
		}
		if ( ! empty( $settings['scan_templates'] ) ) {
			$types = array_merge( $types, Site_Sources::SITE_EDITOR_TYPES );
		}
		return $types;
	}

	/**
	 * Every post type the scan reads: the chosen public types plus the menu
	 * and template types switched on under "Also scan".
	 *
	 * @return array<int,string>
	 */
	public static function scanned_post_types(): array {
		return array_values( array_unique( array_merge( self::post_types(), self::extra_post_types() ) ) );
	}

	/**
	 * Most addresses one alert digest goes to.
	 */
	const MAX_RECIPIENTS = 20;

	/**
	 * The full re-read cadences a site can choose, keyed by setting value.
	 *
	 * @return array<string,int> Seconds per cadence (0 = off).
	 */
	public static function full_scan_intervals(): array {
		return array(
			'daily'  => DAY_IN_SECONDS,
			'weekly' => WEEK_IN_SECONDS,
			'off'    => 0,
		);
	}

	/**
	 * Seconds between full re-reads of every post (0 = off).
	 *
	 * @return int
	 */
	public static function full_scan_seconds(): int {
		$map = self::full_scan_intervals();
		$key = (string) self::get()['full_scan'];
		return isset( $map[ $key ] ) ? (int) $map[ $key ] : WEEK_IN_SECONDS;
	}

	/**
	 * Clean a list of email addresses typed into one field (separated by
	 * commas, semicolons, spaces or new lines): valid addresses only, each
	 * once, at most MAX_RECIPIENTS.
	 *
	 * @param mixed $raw Field value.
	 * @return array<int,string>
	 */
	public static function parse_recipients( $raw ): array {
		if ( ! is_string( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( (array) preg_split( '/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$email = sanitize_email( (string) $part );
			if ( '' !== $email && is_email( $email ) && ! in_array( strtolower( $email ), array_map( 'strtolower', $out ), true ) ) {
				$out[] = $email;
			}
			if ( count( $out ) >= self::MAX_RECIPIENTS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Where alert digests go: the saved addresses, or the site admin email
	 * when none is saved.
	 *
	 * @return array<int,string>
	 */
	public static function alert_recipients(): array {
		$saved = self::parse_recipients( (string) self::get()['alert_recipients'] );
		if ( ! empty( $saved ) ) {
			return $saved;
		}
		$admin = (string) get_option( 'admin_email', '' );
		return '' !== $admin && is_email( $admin ) ? array( $admin ) : array();
	}

	/**
	 * The re-check cadences a site can choose, keyed by setting value.
	 *
	 * @return array<string,int> Seconds per cadence (0 = never re-check).
	 */
	public static function recheck_intervals(): array {
		return array(
			'daily'   => DAY_IN_SECONDS,
			'weekly'  => WEEK_IN_SECONDS,
			'monthly' => 30 * DAY_IN_SECONDS,
			'off'     => 0,
		);
	}

	/**
	 * The current settings, merged over defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function get(): array {
		$saved = (array) get_option( self::OPTION, array() );

		// Settings saved before 1.1.3 held a weekly on/off checkbox.
		if ( ! isset( $saved['recheck_interval'] ) && array_key_exists( 'weekly_recheck', $saved ) ) {
			$saved['recheck_interval'] = empty( $saved['weekly_recheck'] ) ? 'off' : 'weekly';
		}

		return array_merge( self::defaults(), $saved );
	}

	/**
	 * The re-check interval in seconds (0 = never).
	 *
	 * @return int
	 */
	public static function recheck_seconds(): int {
		$map = self::recheck_intervals();
		$key = (string) self::get()['recheck_interval'];
		return isset( $map[ $key ] ) ? (int) $map[ $key ] : WEEK_IN_SECONDS;
	}

	/**
	 * A plain-language note on how often links are re-checked, for an interval
	 * in seconds (Checker::recheck_interval(), so a filtered interval is reflected).
	 *
	 * @param int $seconds Re-check interval; 0 or the "never" sentinel means off.
	 * @return string
	 */
	public static function recheck_note( int $seconds ): string {
		if ( $seconds <= 0 || $seconds >= Checker::NEVER_SECONDS ) {
			return __( 'Links are not re-checked automatically. Click "Scan now" to check them again, or choose a re-check cadence under Settings.', 'dragon-broken-links' );
		}
		if ( DAY_IN_SECONDS === $seconds ) {
			return __( 'Links are re-checked automatically about once a day.', 'dragon-broken-links' );
		}
		if ( WEEK_IN_SECONDS === $seconds ) {
			return __( 'Links are re-checked automatically about once a week.', 'dragon-broken-links' );
		}
		if ( 30 * DAY_IN_SECONDS === $seconds ) {
			return __( 'Links are re-checked automatically about once a month.', 'dragon-broken-links' );
		}
		$days = max( 1, (int) round( $seconds / DAY_IN_SECONDS ) );
		if ( $seconds < DAY_IN_SECONDS ) {
			$hours = max( 1, (int) round( $seconds / HOUR_IN_SECONDS ) );
			return sprintf(
				/* translators: %s: number of hours. */
				_n( 'Links are re-checked automatically about every %s hour.', 'Links are re-checked automatically about every %s hours.', $hours, 'dragon-broken-links' ),
				number_format_i18n( $hours )
			);
		}
		return sprintf(
			/* translators: %s: number of days. */
			_n( 'Links are re-checked automatically about every %s day.', 'Links are re-checked automatically about every %s days.', $days, 'dragon-broken-links' ),
			number_format_i18n( $days )
		);
	}

	/**
	 * Every public post type that holds scannable content (attachments are
	 * files, not content, and are reached through the posts that embed them).
	 *
	 * @return array<int,string>
	 */
	public static function available_post_types(): array {
		$types = (array) get_post_types( array( 'public' => true ), 'names' );
		unset( $types['attachment'] );
		return array_values( array_map( 'strval', $types ) );
	}

	/**
	 * The post types to scan: the site's selection, or every public post type
	 * until a selection has been saved. Types that are no longer registered
	 * (a deactivated plugin's) drop out automatically.
	 *
	 * @return array<int,string>
	 */
	public static function post_types(): array {
		$available = self::available_post_types();
		$saved     = get_option( self::OPTION, array() );

		if ( ! is_array( $saved ) || ! array_key_exists( 'post_types', $saved ) ) {
			return $available;
		}

		return array_values( array_intersect( $available, array_map( 'strval', (array) $saved['post_types'] ) ) );
	}

	/**
	 * The exclusion rules from Settings, applied to the check filter: a URL a
	 * rule matches is not checked.
	 *
	 * @param mixed $check Whether to check, so far.
	 * @param mixed $url   The URL.
	 * @return bool
	 */
	public static function filter_should_check( $check, $url ): bool {
		return (bool) $check && ! Exclusions::excludes( (string) self::get()['exclusions'], (string) $url );
	}

	/**
	 * Apply the settings to the check policy filters (called on every request).
	 */
	public static function apply_policy_filters(): void {
		add_filter( 'dragonbrokenlinks_should_check_url', array( __CLASS__, 'filter_should_check' ), 10, 2 );

		add_filter(
			'dragonbrokenlinks_check_policy',
			static function ( array $policy ): array {
				$policy['timeout'] = (int) self::get()['timeout'];
				return $policy;
			}
		);

		add_filter(
			'dragonbrokenlinks_recheck_interval',
			static function ( int $seconds ): int {
				unset( $seconds ); // The interval is derived from settings, not the incoming value.
				$chosen = self::recheck_seconds();
				return $chosen > 0 ? $chosen : Checker::NEVER_SECONDS;
			}
		);
	}

	/**
	 * Register the setting with the Settings API (admin only).
	 */
	public static function register(): void {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize' ),
				'default'           => self::defaults(),
			)
		);

		register_setting(
			self::OPTION,
			'dragonbrokenlinks_delete_data_on_uninstall',
			array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
				'default'           => false,
			)
		);

		// Applied once the new rules are stored, so the check filter reads
		// them. A first save adds the option instead of updating it.
		add_action( 'update_option_' . self::OPTION, array( __CLASS__, 'after_update' ), 10, 2 );
		add_action( 'add_option_' . self::OPTION, array( __CLASS__, 'after_add' ), 10, 2 );
	}

	/**
	 * The settings were saved over earlier ones: apply changed exclusion rules.
	 *
	 * @param mixed $old_value Previous value.
	 * @param mixed $value     New value.
	 */
	public static function after_update( $old_value, $value ): void {
		$old = is_array( $old_value ) ? (string) ( $old_value['exclusions'] ?? '' ) : '';
		$new = is_array( $value ) ? (string) ( $value['exclusions'] ?? '' ) : '';
		if ( $old !== $new ) {
			( new Checker() )->apply_exclusion_rules();
		}
	}

	/**
	 * The settings were saved for the first time: apply any exclusion rules.
	 *
	 * @param string $option Option name.
	 * @param mixed  $value  Value.
	 */
	public static function after_add( $option, $value ): void {
		unset( $option );
		if ( is_array( $value ) && '' !== (string) ( $value['exclusions'] ?? '' ) ) {
			( new Checker() )->apply_exclusion_rules();
		}
	}

	/**
	 * Show a notice on the settings screen, once per request (core runs the
	 * sanitize callback twice on the first save).
	 *
	 * @param string $code    Notice code.
	 * @param string $message Message, already escaped (settings_errors() prints it as given).
	 */
	private static function notice( string $code, string $message ): void {
		if ( ! function_exists( 'add_settings_error' ) ) {
			return;
		}
		global $wp_settings_errors;
		foreach ( (array) $wp_settings_errors as $error ) {
			if ( is_array( $error ) && ( $error['code'] ?? '' ) === $code && ( $error['message'] ?? '' ) === $message ) {
				return;
			}
		}
		add_settings_error( self::OPTION, $code, $message, 'warning' );
	}

	/**
	 * Clean the exclusion rules typed into Settings. Lines that are not a rule
	 * are not saved, and a notice names them; so does a list over the cap.
	 *
	 * @param mixed $raw Field value.
	 * @return string The rules kept, one per line.
	 */
	public static function sanitize_exclusions( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		$parsed = Exclusions::parse( $raw );

		if ( ! empty( $parsed['invalid'] ) ) {
			$shown = array_slice( $parsed['invalid'], 0, 10 );
			$more  = count( $parsed['invalid'] ) - count( $shown );
			$list  = implode( wp_get_list_item_separator(), $shown );
			if ( $more > 0 ) {
				$list .= ' ' . sprintf(
					/* translators: %s: number of further items not listed. */
					_n( '(and %s more)', '(and %s more)', $more, 'dragon-broken-links' ),
					number_format_i18n( $more )
				);
			}
			self::notice(
				'dragonbrokenlinks_exclusions_invalid',
				esc_html(
					sprintf(
						/* translators: %s: the refused lines, separated by commas. */
						_n(
							'This line under "Do not check these links" was not saved because it is not a full URL, a domain or a URL pattern: %s',
							'These lines under "Do not check these links" were not saved because they are not full URLs, domains or URL patterns: %s',
							count( $parsed['invalid'] ),
							'dragon-broken-links'
						),
						$list
					)
				)
			);
		}

		if ( $parsed['over_limit'] > 0 ) {
			self::notice(
				'dragonbrokenlinks_exclusions_limit',
				esc_html(
					sprintf(
						/* translators: 1: most rules kept, 2: number of rules not saved. */
						_n(
							'"Do not check these links" holds up to %1$s rules, so %2$s rule at the end was not saved.',
							'"Do not check these links" holds up to %1$s rules, so %2$s rules at the end were not saved.',
							$parsed['over_limit'],
							'dragon-broken-links'
						),
						number_format_i18n( Exclusions::MAX_RULES ),
						number_format_i18n( $parsed['over_limit'] )
					)
				)
			);
		}

		return implode( "\n", $parsed['rules'] );
	}

	/**
	 * Sanitize submitted settings.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string,mixed>
	 */
	public static function sanitize( $input ): array {
		$input   = is_array( $input ) ? $input : array();
		$before  = self::get();
		$cadence = isset( $input['recheck_interval'] ) ? sanitize_key( (string) $input['recheck_interval'] ) : 'weekly';
		if ( ! isset( self::recheck_intervals()[ $cadence ] ) ) {
			$cadence = 'weekly';
		}

		$submitted  = isset( $input['post_types'] ) ? array_map( 'sanitize_key', (array) $input['post_types'] ) : array();
		$post_types = array_values( array_intersect( self::available_post_types(), $submitted ) );

		$full_scan = isset( $input['full_scan'] ) && is_scalar( $input['full_scan'] ) ? sanitize_key( (string) $input['full_scan'] ) : 'weekly';
		if ( ! isset( self::full_scan_intervals()[ $full_scan ] ) ) {
			$full_scan = 'weekly';
		}

		$access = isset( $input['report_access'] ) && is_scalar( $input['report_access'] ) ? sanitize_key( (string) $input['report_access'] ) : 'admins';
		if ( ! isset( self::report_access_levels()[ $access ] ) ) {
			$access = 'admins';
		}

		$clean = array(
			'timeout'          => min( 60, max( 3, isset( $input['timeout'] ) ? absint( $input['timeout'] ) : 10 ) ),
			'recheck_interval' => $cadence,
			'post_types'       => $post_types,
			'full_scan'        => $full_scan,
			'alerts_enabled'   => empty( $input['alerts_enabled'] ) ? 0 : 1,
			'alert_recipients' => implode( ', ', self::parse_recipients( $input['alert_recipients'] ?? '' ) ),
			'scan_meta'        => empty( $input['scan_meta'] ) ? 0 : 1,
			'scan_comments'    => empty( $input['scan_comments'] ) ? 0 : 1,
			'scan_menus'       => empty( $input['scan_menus'] ) ? 0 : 1,
			'scan_templates'   => empty( $input['scan_templates'] ) ? 0 : 1,
			'exclusions'       => self::sanitize_exclusions( $input['exclusions'] ?? '' ),
			'report_access'    => $access,
		);

		// A shorter cadence has to pull links parked further out (including
		// those parked at "never" while re-checks were off) back into the cycle.
		$seconds = self::recheck_intervals()[ $cadence ];
		if ( $seconds > 0 && $cadence !== $before['recheck_interval'] ) {
			( new Url_Store() )->rearm_rechecks( $seconds );
		}

		// A changed selection (post types, menus, templates) means posts of a
		// newly chosen type below the extraction cursor would otherwise never
		// be read: rewind it, and drop what was found in types that are no
		// longer scanned.
		$scanned_before = self::scanned_post_types();
		$scanned_after  = array_values( array_unique( array_merge( $post_types, self::extra_post_types( $clean ) ) ) );
		sort( $scanned_before );
		$sorted_after = $scanned_after;
		sort( $sorted_after );
		if ( $scanned_before !== $sorted_after ) {
			delete_option( Scanner::CURSOR_OPTION );
			( new Url_Store() )->clear_occurrences_outside_post_types( $scanned_after );
		}

		// Custom fields or comments switched on or off: every post is read
		// again so their links are added, or dropped, in the background.
		if ( (int) $before['scan_meta'] !== $clean['scan_meta'] || (int) $before['scan_comments'] !== $clean['scan_comments'] ) {
			delete_option( Scanner::CURSOR_OPTION );
		}

		return $clean;
	}
}
