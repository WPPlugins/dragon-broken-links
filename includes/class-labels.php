<?php
/**
 * Human labels for stored codes (states, link types, check reasons).
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * The store keeps codes; these maps turn them into translated words at
 * display time. Loaded in every request type, so the report, the CSV export
 * and the alert emails (sent from WP-Cron) share one set of labels.
 */
class Labels {

	/**
	 * Labels for the check reason codes.
	 *
	 * @return array<string,string>
	 */
	public static function reasons(): array {
		return array(
			'dns_fail'           => __( 'Domain not found', 'dragon-broken-links' ),
			'connect_fail'       => __( 'Could not connect', 'dragon-broken-links' ),
			'timeout'            => __( 'Timed out', 'dragon-broken-links' ),
			'blocked'            => __( 'Private address, not checked', 'dragon-broken-links' ),
			'unsupported_host'   => __( 'IPv6-only or international domain, not checked', 'dragon-broken-links' ),
			'too_many_redirects' => __( 'Redirect loop', 'dragon-broken-links' ),
			'target_missing'     => __( 'Page is trashed, draft or deleted', 'dragon-broken-links' ),
			'not_found'          => __( 'No page with this address', 'dragon-broken-links' ),
			'file_missing'       => __( 'File missing from uploads', 'dragon-broken-links' ),
			'excluded'           => __( 'Excluded by a rule', 'dragon-broken-links' ),
			'redirected'         => __( 'Redirected', 'dragon-broken-links' ),
			'unknown'            => __( 'No response', 'dragon-broken-links' ),
			'embed_missing'      => __( 'Video or embed not found', 'dragon-broken-links' ),
			'embed_private'      => __( 'Private, or embedding is turned off', 'dragon-broken-links' ),
		);
	}

	/**
	 * Label for a row's HTTP status or reason code: "404 Not Found", a reason
	 * label, the raw code when it is unknown, or '' when there is neither.
	 *
	 * @param array<string,mixed> $item Row with http_status and/or reason.
	 * @return string
	 */
	public static function reason( array $item ): string {
		$reason = (string) ( $item['reason'] ?? '' );
		$status = (int) ( $item['http_status'] ?? 0 );
		if ( $status > 0 ) {
			$desc = get_status_header_desc( $status );
			return '' !== $desc ? $status . ' ' . $desc : (string) $status;
		}
		if ( '' === $reason ) {
			return '';
		}
		return self::reasons()[ $reason ] ?? $reason;
	}

	/**
	 * Labels for the link states.
	 *
	 * @return array<string,string>
	 */
	public static function states(): array {
		return array(
			'broken'    => __( 'Broken', 'dragon-broken-links' ),
			'warning'   => __( 'Needs review', 'dragon-broken-links' ),
			'suspected' => __( 'Suspected', 'dragon-broken-links' ),
			'dismissed' => __( 'Dismissed', 'dragon-broken-links' ),
			'excluded'  => __( 'Excluded', 'dragon-broken-links' ),
			'pending'   => __( 'Not checked yet', 'dragon-broken-links' ),
			'ok'        => __( 'OK', 'dragon-broken-links' ),
		);
	}

	/**
	 * Labels for the link types.
	 *
	 * @return array<string,string>
	 */
	public static function types(): array {
		return array(
			'internal'       => __( 'Internal link', 'dragon-broken-links' ),
			'external'       => __( 'External link', 'dragon-broken-links' ),
			'image_internal' => __( 'Internal image', 'dragon-broken-links' ),
			'image_external' => __( 'External image', 'dragon-broken-links' ),
		);
	}

	/**
	 * The report's summary line: "2 broken · 3 suspected · 1 needs review ·
	 * scanned 6 of 6 posts". Suspected links are counted so a first scan whose
	 * dead links are all external does not read as "0 broken" while they wait
	 * to be confirmed.
	 *
	 * @param int $broken    Broken rows.
	 * @param int $suspected Suspected rows.
	 * @param int $review    Needs-review rows.
	 * @param int $done      Posts scanned.
	 * @param int $total     Posts to scan.
	 * @return string
	 */
	public static function summary( int $broken, int $suspected, int $review, int $done, int $total ): string {
		return sprintf(
			/* translators: 1: broken-links phrase, 2: suspected-links phrase, 3: needs-review phrase, 4: scanned-posts phrase. */
			__( '%1$s · %2$s · %3$s · %4$s', 'dragon-broken-links' ),
			sprintf(
				/* translators: %s: number of broken links. */
				_n( '%s broken', '%s broken', $broken, 'dragon-broken-links' ),
				number_format_i18n( $broken )
			),
			sprintf(
				/* translators: %s: number of suspected links (failed once, not yet confirmed as broken). */
				_n( '%s suspected', '%s suspected', $suspected, 'dragon-broken-links' ),
				number_format_i18n( $suspected )
			),
			sprintf(
				/* translators: %s: number of links needing review. */
				_n( '%s needs review', '%s need review', $review, 'dragon-broken-links' ),
				number_format_i18n( $review )
			),
			sprintf(
				/* translators: 1: posts scanned, 2: total posts. */
				_n( 'scanned %1$s of %2$s post', 'scanned %1$s of %2$s posts', $total, 'dragon-broken-links' ),
				number_format_i18n( $done ),
				number_format_i18n( $total )
			)
		);
	}

	/**
	 * Label for a report state key (the stored state, with warning as
	 * review and a permanently moved working link as redirected).
	 *
	 * @param string $state State key.
	 * @return string
	 */
	public static function state_label( string $state ): string {
		if ( 'redirected' === $state ) {
			return __( 'Redirected', 'dragon-broken-links' );
		}
		if ( 'review' === $state ) {
			$state = 'warning';
		}
		return self::states()[ $state ] ?? __( 'Unknown', 'dragon-broken-links' );
	}

	/**
	 * A short, plain description of what went wrong, for the report's list:
	 * "Page not found (404)", "The site refused the check (403)". Falls back
	 * to reason() for anything without its own wording.
	 *
	 * @param array<string,mixed> $item Row with http_status and/or reason.
	 * @return string
	 */
	public static function problem( array $item ): string {
		$status = (int) ( $item['http_status'] ?? 0 );
		$reason = (string) ( $item['reason'] ?? '' );

		if ( in_array( $status, array( 401, 403 ), true ) ) {
			/* translators: %d: HTTP status code, e.g. 403. */
			return sprintf( __( 'The site refused the check (%d)', 'dragon-broken-links' ), $status );
		}
		if ( 429 === $status ) {
			/* translators: %d: HTTP status code 429. */
			return sprintf( __( 'The site asked us to slow down (%d)', 'dragon-broken-links' ), $status );
		}
		if ( 404 === $status ) {
			/* translators: %d: HTTP status code 404. */
			return sprintf( __( 'Page not found (%d)', 'dragon-broken-links' ), $status );
		}
		if ( 410 === $status ) {
			/* translators: %d: HTTP status code 410. */
			return sprintf( __( 'Page removed (%d)', 'dragon-broken-links' ), $status );
		}
		if ( $status >= 500 && $status < 600 ) {
			/* translators: %d: HTTP status code, e.g. 503. */
			return sprintf( __( 'Server error (%d)', 'dragon-broken-links' ), $status );
		}
		if ( 'timeout' === $reason && 0 === $status ) {
			$seconds = (int) Checker::policy()['timeout'];
			return sprintf(
				/* translators: %s: number of seconds. */
				_n( 'No answer within %s second', 'No answer within %s seconds', $seconds, 'dragon-broken-links' ),
				number_format_i18n( $seconds )
			);
		}
		return self::reason( $item );
	}

	/**
	 * One plain sentence on what a link's state means for visitors and what
	 * to do about it, for the report's reading pane.
	 *
	 * @param array<string,mixed> $item  URL row.
	 * @param string              $state State key (see state_label()).
	 * @param string              $type  link, image or embed.
	 * @return string
	 */
	public static function explanation( array $item, string $state, string $type ): string {
		$status = (int) ( $item['http_status'] ?? 0 );
		$reason = (string) ( $item['reason'] ?? '' );

		switch ( $state ) {
			case 'suspected':
				return __( 'It failed once. It is checked again a few hours apart before it can count as broken, so a site that was only down for a moment does not end up on your list.', 'dragon-broken-links' );
			case 'redirected':
				return __( 'This address still works, but it now sends visitors on to a new one. Pointing straight at the new address saves them the extra hop.', 'dragon-broken-links' );
			case 'dismissed':
				return __( 'You dismissed this address, so it is hidden from the report wherever it appears and is not checked any more.', 'dragon-broken-links' );
			case 'excluded':
				return __( 'This address matches one of your excluded addresses under Settings, so it is never checked.', 'dragon-broken-links' );
		}

		if ( in_array( $status, array( 401, 403 ), true ) ) {
			return __( 'The other site refused our check. Many sites block link checkers but open fine for people, so check it yourself.', 'dragon-broken-links' );
		}
		if ( 429 === $status ) {
			return __( 'The other site asked us to slow down. It usually opens fine for people, so check it yourself.', 'dragon-broken-links' );
		}
		if ( $status >= 500 && $status < 600 ) {
			return __( 'The other site had an error when we checked. It may be a passing problem, so check it yourself.', 'dragon-broken-links' );
		}
		if ( 404 === $status ) {
			return __( 'The other site says this page does not exist, so visitors get a “page not found” error.', 'dragon-broken-links' );
		}
		if ( 410 === $status ) {
			return __( 'The other site says this page was removed on purpose, so visitors get an error.', 'dragon-broken-links' );
		}

		switch ( $reason ) {
			case 'target_missing':
				return __( 'The page this points to is in the trash, a draft or deleted, so visitors get a “page not found” error.', 'dragon-broken-links' );
			case 'not_found':
				return __( 'Nothing on your site lives at this address, so visitors get a “page not found” error.', 'dragon-broken-links' );
			case 'file_missing':
				return 'image' === $type
					? __( 'The image file is no longer in your uploads folder, so the post shows a broken image.', 'dragon-broken-links' )
					: __( 'The file is no longer in your uploads folder, so visitors get a “not found” error.', 'dragon-broken-links' );
			case 'dns_fail':
				return __( 'This web address does not exist any more. The site may have closed.', 'dragon-broken-links' );
			case 'connect_fail':
				return __( 'The other site did not accept a connection. It may be down or gone.', 'dragon-broken-links' );
			case 'timeout':
				return sprintf(
					/* translators: %s: number of seconds. */
					_n( 'The other site took more than %s second to answer. It may be slow or down for a while, so check it yourself.', 'The other site took more than %s seconds to answer. It may be slow or down for a while, so check it yourself.', (int) Checker::policy()['timeout'], 'dragon-broken-links' ),
					number_format_i18n( (int) Checker::policy()['timeout'] )
				);
			case 'embed_missing':
				return __( 'The provider says this video or item no longer exists, so visitors see an empty or error box where it was embedded.', 'dragon-broken-links' );
			case 'embed_private':
				return __( 'The provider says this video or item is private, or its owner turned embedding off, so it may not show on your site. Check it yourself.', 'dragon-broken-links' );
			case 'too_many_redirects':
				return __( 'This address sends visitors round a loop of redirects, so they never reach a page.', 'dragon-broken-links' );
			case 'blocked':
				return __( 'This address points at a private network address, so it is not checked from this server.', 'dragon-broken-links' );
			case 'unsupported_host':
				return __( 'This address uses an IPv6-only or international domain this server cannot check, so check it yourself.', 'dragon-broken-links' );
		}

		return 'warning' === (string) ( $item['state'] ?? '' ) || 'review' === $state
			? __( 'We could not confirm this link works, so check it yourself.', 'dragon-broken-links' )
			: __( 'This link did not work on repeated checks a few hours apart.', 'dragon-broken-links' );
	}
}
