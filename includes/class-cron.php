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
	 * Wall-clock budget for a single cron run, in seconds. One URL check already
	 * in flight can overrun this by its own timeout; the budget bounds how many
	 * new checks a run will start.
	 */
	private const MAX_RUN_SECONDS = 20.0;

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'add_schedule' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- 15 minutes; each run is bounded to 20 seconds.
		add_action( self::HOOK, array( $this, 'run' ) );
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
	 * Advance the scan by a few bounded ticks.
	 */
	public function run(): void {
		$scanner = new Scanner();

		// Bound the whole cron run: without a wall-clock budget, three ticks of
		// dead hosts (each URL check can wait for a timeout) could hold the cron
		// worker for minutes and starve other scheduled tasks. Remaining URLs
		// stay due for the next run.
		$deadline = microtime( true ) + self::MAX_RUN_SECONDS;

		for ( $i = 0; $i < 3; $i++ ) {
			$progress = $scanner->tick( 'cron', $deadline );
			if ( ! empty( $progress['done'] ) || microtime( true ) >= $deadline ) {
				break;
			}
		}
	}
}
