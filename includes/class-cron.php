<?php
/**
 * WP-Cron recheck driver.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Drains a few scan ticks on each cron run. WP-Cron only fires on traffic, so
 * "Scan now" and WP-CLI are the reliable escape hatches for low-traffic sites;
 * this keeps everything moving on sites that do get traffic.
 */
class Cron {

	/**
	 * The recheck event.
	 */
	public const HOOK = 'dragonbrokenlinks_recheck';

	/**
	 * The custom schedule the event runs on. Hourly was too slow for real
	 * sites: a weekly re-check of ten thousand links needs ~60 checks every
	 * fifteen minutes, not 45 an hour.
	 */
	public const SCHEDULE = 'dragonbrokenlinks_quarter_hourly';

	/**
	 * One-off follow-up run booked while due work is left over.
	 */
	public const BACKLOG_HOOK = 'dragonbrokenlinks_backlog';

	/**
	 * Delay before a follow-up run, in seconds.
	 */
	private const BACKLOG_DELAY = 2 * MINUTE_IN_SECONDS;

	/**
	 * Most ticks in one run; the wall-clock budget normally ends it first.
	 */
	public const MAX_TICKS = 10;

	/**
	 * Wall-clock budget for a single cron run, in seconds. One URL check already
	 * in flight can overrun this by its own timeout; the budget bounds how many
	 * new checks a run will start.
	 */
	private const MAX_RUN_SECONDS = 20.0;

	/**
	 * Runs already made in this request, by site id: whether each one left
	 * work for a follow-up.
	 *
	 * @var array<int,bool>
	 */
	private static array $ran = array();

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes; each run is bounded to 20 seconds.
		add_action( self::HOOK, array( $this, 'run' ) );
		add_action( self::BACKLOG_HOOK, array( $this, 'run' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
	}

	/**
	 * Register the 15-minute schedule.
	 *
	 * @param array<string,array<string,mixed>> $schedules Existing schedules.
	 * @return array<string,array<string,mixed>>
	 */
	public static function add_schedule( array $schedules ): array {
		$schedules[ self::SCHEDULE ] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes (Dragon Broken Links)', 'dragon-broken-links' ),
		);
		return $schedules;
	}

	/**
	 * Make sure the event exists on the current schedule. Runs on admin and
	 * cron requests only (cheap: the cron option is autoloaded), so sites that
	 * never ran the activation hook - copied in, network-activated sub-sites -
	 * still get background re-checks, and an older hourly event is migrated.
	 */
	public static function ensure_scheduled(): void {
		if ( ! is_admin() && ! wp_doing_cron() ) {
			return;
		}
		$event = wp_get_scheduled_event( self::HOOK );
		if ( $event && self::SCHEDULE === $event->schedule ) {
			return;
		}
		if ( $event ) {
			wp_clear_scheduled_hook( self::HOOK );
		}
		wp_schedule_event( time() + MINUTE_IN_SECONDS, self::SCHEDULE, self::HOOK );
	}

	/**
	 * Cron callback: start a scheduled full re-read when one is due, drain
	 * due work within one bounded run, then send alert digests a still-running
	 * scan has held back for too long.
	 */
	public function run(): void {
		// WP-Cron runs every overdue event in one request, so the quarter-hourly
		// run and a follow-up can both be due at once: one budgeted run per
		// site per request is enough. WP-Cron removes a follow-up before calling
		// it, so a skipped call books the follow-up the first run wanted again.
		$site = get_current_blog_id();
		if ( isset( self::$ran[ $site ] ) ) {
			if ( self::$ran[ $site ] ) {
				$this->book_follow_up();
			}
			return;
		}
		$scanner = new Scanner();
		$extras  = ! Plugin::pro_addon_active();
		if ( $extras ) {
			( new Scheduled_Scan() )->maybe_start( $scanner );
		}
		self::$ran[ $site ] = $this->drain( $scanner );
		if ( $extras ) {
			( new Alerts() )->flush_if_waiting();
		}
	}

	/**
	 * Tick until the scan is done or the run's wall-clock budget is spent.
	 * Without a budget, ticks of dead hosts (each URL check can wait for a
	 * timeout) could hold the cron worker for minutes and starve other
	 * scheduled tasks. When work is left, one follow-up run is booked a couple
	 * of minutes out instead of waiting for the next quarter hour, so a large
	 * backlog clears in hours, not days. Each host still gets at most
	 * Scanner::PER_HOST_LIMIT checks per tick.
	 *
	 * @param Scanner $scanner Scanner.
	 * @return bool Whether work is left for a follow-up run.
	 */
	public function drain( Scanner $scanner ): bool {
		$deadline = microtime( true ) + self::MAX_RUN_SECONDS;
		$progress = array();
		$worked   = false;

		for ( $i = 0; $i < self::MAX_TICKS; $i++ ) {
			$progress = $scanner->tick( 'cron', $deadline );
			$worked   = $worked || ! empty( $progress['worked'] );
			if ( ! empty( $progress['done'] ) || ! empty( $progress['locked'] ) || microtime( true ) >= $deadline ) {
				break;
			}
		}

		// A locked tick means another drain (Scan now, WP-CLI) is working. A
		// run that moved nothing forward books no follow-up, so a queue that
		// cannot drain falls back to the quarter-hourly schedule.
		$follow_up = $worked && empty( $progress['done'] ) && empty( $progress['locked'] );
		if ( $follow_up ) {
			$this->book_follow_up();
		}
		return $follow_up;
	}

	/**
	 * Book one follow-up run, unless one is already pending.
	 */
	private function book_follow_up(): void {
		if ( ! wp_next_scheduled( self::BACKLOG_HOOK ) ) {
			wp_schedule_single_event( time() + self::BACKLOG_DELAY, self::BACKLOG_HOOK );
		}
	}
}
