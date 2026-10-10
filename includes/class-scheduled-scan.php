<?php
/**
 * Scheduled full re-read of every post.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Starts a full re-read of every post on the cadence chosen under Settings
 * (daily or weekly), so links that reached a post without a save (an import,
 * a custom field, a direct database change) are found. It only rewinds the
 * extraction cursor: the background re-check (Cron) does the reading and
 * checking within its own time budget, and link re-checks keep their own
 * cadence.
 */
class Scheduled_Scan {

	/**
	 * Option holding when the last full re-read was started (Unix time).
	 */
	const LAST_OPTION = 'dragonbrokenlinks_full_scan_last';

	/**
	 * Rewind the extraction cursor when a full re-read is due.
	 *
	 * The first run after install or update only starts the clock. A session
	 * still reading posts carries on, and the re-read is tried again on the
	 * next run; a session that has read every post and is only checking links
	 * is rewound, because on a busy site it may never reach the end. The
	 * start time is written and read back before the cursor is touched, so a
	 * failed write can never rewind on every run.
	 *
	 * @param Scanner  $scanner Scanner.
	 * @param int|null $now     Current time (injected for tests).
	 * @return bool Whether a full re-read was started.
	 */
	public function maybe_start( Scanner $scanner, ?int $now = null ): bool {
		$interval = Settings::full_scan_seconds();
		if ( $interval <= 0 ) {
			return false;
		}

		$now  = $now ?? time();
		$last = get_option( self::LAST_OPTION, null );
		if ( ! is_numeric( $last ) ) {
			update_option( self::LAST_OPTION, $now, false );
			return false;
		}
		if ( $now - (int) $last < $interval ) {
			return false;
		}

		if ( get_transient( Scanner::SCANNING_FLAG ) && ! self::extraction_done( $scanner ) ) {
			return false;
		}

		if ( ! $this->record_start( $now ) ) {
			return false;
		}

		$scanner->reset_extraction();
		return true;
	}

	/**
	 * Store the start time of a full re-read and confirm it by reading it back
	 * (update_option() also returns false for an unchanged value).
	 *
	 * @param int $now Start time.
	 * @return bool Whether the stored value is now $now.
	 */
	protected function record_start( int $now ): bool {
		update_option( self::LAST_OPTION, $now, false );
		return (int) get_option( self::LAST_OPTION, 0 ) === $now;
	}

	/**
	 * Whether the scanner has read every post in this session.
	 *
	 * @param Scanner $scanner Scanner.
	 * @return bool
	 */
	private static function extraction_done( Scanner $scanner ): bool {
		$progress = $scanner->progress();
		if ( ! isset( $progress['posts_total'], $progress['posts_scanned'] ) ) {
			return false;
		}
		return (int) $progress['posts_scanned'] >= (int) $progress['posts_total'];
	}
}
