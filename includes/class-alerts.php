<?php
/**
 * Email alerts for newly broken links, sent as a digest.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Collects links as they become broken and emails them as one digest when the
 * scan finishes. A link that breaks outside a scan (a manual Re-check or
 * Restore) is sent at once, and links left waiting by a scan that never
 * finishes are sent by the background run once the oldest has waited
 * MAX_WAIT. Nothing is sent when nothing new broke.
 */
class Alerts {

	/**
	 * Option holding the links waiting for the next digest (not autoloaded).
	 */
	const BUFFER_OPTION = 'dragonbrokenlinks_alert_buffer';

	/**
	 * Most links held for one digest while delivery keeps failing.
	 */
	const BUFFER_MAX = 500;

	/**
	 * Longest a buffered link waits for its scan to finish, in seconds.
	 */
	const MAX_WAIT = HOUR_IN_SECONDS;

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_action( 'dragonbrokenlinks_link_broken', array( $this, 'buffer' ), 10, 1 );
		add_action( 'dragonbrokenlinks_scan_finished', array( $this, 'flush' ), 10, 0 );
	}

	/**
	 * Whether alerts are switched on.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return ! empty( Settings::get()['alerts_enabled'] );
	}

	/**
	 * Add a newly broken link to the digest.
	 *
	 * @param array<string,mixed> $url_row The URL row.
	 */
	public function buffer( array $url_row ): void {
		if ( ! self::enabled() ) {
			return;
		}

		$url = (string) ( $url_row['url'] ?? '' );
		if ( '' === $url ) {
			return;
		}

		$buffer = self::read_buffer();
		if ( ! in_array( $url, array_column( $buffer['links'], 'url' ), true ) && count( $buffer['links'] ) < self::BUFFER_MAX ) {
			$buffer['links'][] = array(
				'url'    => $url,
				'status' => Labels::reason( $url_row ),
			);
		}
		if ( $buffer['since'] <= 0 ) {
			$buffer['since'] = time();
		}
		update_option( self::BUFFER_OPTION, $buffer, false );

		if ( ! get_transient( Scanner::SCANNING_FLAG ) ) {
			$this->flush();
		}
	}

	/**
	 * Send the digest when the oldest waiting link has waited MAX_WAIT (a
	 * scan that keeps running would otherwise hold it back).
	 *
	 * @param int|null $now Current time (injected for tests).
	 */
	public function flush_if_waiting( ?int $now = null ): void {
		$buffer = self::read_buffer();
		if ( empty( $buffer['links'] ) ) {
			return;
		}
		if ( ( $now ?? time() ) - $buffer['since'] >= self::MAX_WAIT ) {
			$this->flush();
		}
	}

	/**
	 * Send the digest, if any links are waiting. The links are taken before
	 * sending, so a second flush cannot send them twice; when the mail is not
	 * accepted, or there is no valid recipient, they are put back to go out
	 * with the next digest.
	 */
	public function flush(): void {
		$buffer = self::read_buffer();
		delete_option( self::BUFFER_OPTION );

		if ( empty( $buffer['links'] ) || ! self::enabled() ) {
			return;
		}

		if ( true !== $this->send_email( $buffer['links'] ) ) {
			$this->requeue( $buffer );
		}
	}

	/**
	 * The waiting links and when the oldest arrived.
	 *
	 * @return array{since:int,links:array<int,array{url:string,status:string}>}
	 */
	private static function read_buffer(): array {
		$stored = get_option( self::BUFFER_OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		$links  = array();
		foreach ( (array) ( $stored['links'] ?? array() ) as $link ) {
			if ( is_array( $link ) && '' !== (string) ( $link['url'] ?? '' ) ) {
				$links[] = array(
					'url'    => (string) $link['url'],
					'status' => (string) ( $link['status'] ?? '' ),
				);
			}
		}
		return array(
			'since' => (int) ( $stored['since'] ?? 0 ),
			'links' => $links,
		);
	}

	/**
	 * Put undelivered links back in front of any buffered since.
	 *
	 * @param array{since:int,links:array<int,array{url:string,status:string}>} $undelivered Links that were not delivered.
	 */
	private function requeue( array $undelivered ): void {
		$current = self::read_buffer();
		$links   = $undelivered['links'];
		foreach ( $current['links'] as $link ) {
			if ( ! in_array( $link['url'], array_column( $links, 'url' ), true ) ) {
				$links[] = $link;
			}
		}
		update_option(
			self::BUFFER_OPTION,
			array(
				'since' => time(),
				'links' => array_slice( $links, 0, self::BUFFER_MAX ),
			),
			false
		);
	}

	/**
	 * Email the digest.
	 *
	 * @param array<int,array{url:string,status:string}> $links Newly broken links.
	 * @return bool|null Whether the mail was accepted, or null when there is no valid recipient.
	 */
	protected function send_email( array $links ): ?bool {
		$to = Settings::alert_recipients();
		if ( empty( $to ) ) {
			return null;
		}

		return (bool) wp_mail( $to, self::subject(), self::body( $links ) );
	}

	/**
	 * The digest's subject line.
	 *
	 * @return string
	 */
	public static function subject(): string {
		return sprintf(
			/* translators: %s: site name. */
			__( '[%s] Broken links found', 'dragon-broken-links' ),
			self::site_name()
		);
	}

	/**
	 * The digest's plain-text body.
	 *
	 * @param array<int,array{url:string,status:string}> $links Newly broken links.
	 * @return string
	 */
	public static function body( array $links ): string {
		$count = count( $links );
		$lines = array(
			sprintf(
				/* translators: 1: number of links, 2: site name. */
				_n( '%1$s newly broken link on %2$s:', '%1$s newly broken links on %2$s:', $count, 'dragon-broken-links' ),
				number_format_i18n( $count ),
				self::site_name()
			),
			'',
		);
		foreach ( $links as $link ) {
			$lines[] = '- ' . ( '' !== $link['status']
				? sprintf(
					/* translators: 1: broken URL, 2: HTTP status or failure reason. */
					__( '%1$s (%2$s)', 'dragon-broken-links' ),
					$link['url'],
					$link['status']
				)
				: $link['url'] );
		}
		$lines[] = '';
		$lines[] = __( 'See where each link is used and fix it:', 'dragon-broken-links' );
		$lines[] = admin_url( 'tools.php?page=dragon-broken-links' );
		$lines[] = '';
		$lines[] = __( 'You receive this email because broken-link alerts are switched on under Tools > Broken Links > Settings.', 'dragon-broken-links' );

		return implode( "\n", $lines );
	}

	/**
	 * The site's name for the digest, decoded from the HTML-escaped form
	 * WordPress stores; the site's host when no name is set.
	 *
	 * @return string
	 */
	public static function site_name(): string {
		$name = trim( wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ) );
		return '' !== $name ? $name : (string) wp_parse_url( home_url(), PHP_URL_HOST );
	}
}
