<?php
/**
 * Undo for the report's content changes.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a short-lived, per-user record of one change made from the report
 * (a link edited, pointed at its final address, removed, or dismissed) so the
 * change can be undone from the notice that confirms it.
 *
 * A content change is undone by putting the post content back exactly as it
 * was, and only while the post still holds exactly what the fix wrote: an
 * edit made since (in the editor, or another fix) is never overwritten. The
 * link's check state is restored with it, so an undone fix lists the link
 * where it was instead of as new.
 *
 * A dismissal is undone by putting the link's check state back exactly as it
 * was, without checking it again, so no alert is sent twice for it.
 */
class Undo {

	/**
	 * Transient key prefix; the token follows.
	 */
	const PREFIX = 'dragonbrokenlinks_undo_';

	/**
	 * How long a change can be undone, in seconds.
	 */
	const TTL = 600;

	/**
	 * Content larger than this is not kept for undo (the transient would be
	 * written to the options table).
	 */
	const MAX_BYTES = 1048576;

	/**
	 * URL row fields restored with an undo.
	 */
	const STATE_FIELDS = array( 'state', 'http_status', 'final_url', 'moved_permanently', 'reason', 'retry_count', 'last_checked_at', 'next_check_at' );

	/**
	 * Record a change just written to a post, for undo.
	 *
	 * @param int                 $post_id Post the fix changed.
	 * @param string              $before  The post content before the fix.
	 * @param array<string,mixed> $url_row The URL row the fix acted on, read before the fix.
	 * @return string Token, or '' when the change cannot be undone.
	 */
	public static function record( int $post_id, string $before, array $url_row ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || strlen( $before ) > self::MAX_BYTES ) {
			return '';
		}
		$after = (string) $post->post_content;
		if ( $after === $before ) {
			return '';
		}

		return self::store(
			array(
				'kind'   => 'content',
				'post'   => $post_id,
				'before' => $before,
				'after'  => hash( 'sha256', $after ),
				'url'    => (string) ( $url_row['url'] ?? '' ),
				'state'  => self::state_of( $url_row ),
			)
		);
	}

	/**
	 * Record a dismissal about to be made, for undo.
	 *
	 * @param array<string,mixed> $url_row The URL row as it is before the dismissal.
	 * @return string Token, or '' when it cannot be undone.
	 */
	public static function record_dismiss( array $url_row ): string {
		$url_id = (int) ( $url_row['id'] ?? 0 );
		if ( $url_id <= 0 || 'dismissed' === (string) ( $url_row['state'] ?? '' ) ) {
			return '';
		}
		return self::store(
			array(
				'kind'   => 'dismiss',
				'url_id' => $url_id,
				'state'  => self::state_of( $url_row ),
			)
		);
	}

	/**
	 * The check-state fields of a URL row.
	 *
	 * @param array<string,mixed> $url_row URL row.
	 * @return array<string,mixed>
	 */
	private static function state_of( array $url_row ): array {
		$state = array();
		foreach ( self::STATE_FIELDS as $field ) {
			if ( array_key_exists( $field, $url_row ) ) {
				$state[ $field ] = $url_row[ $field ];
			}
		}
		return $state;
	}

	/**
	 * Store a record for the current user under a new token.
	 *
	 * @param array<string,mixed> $record Record.
	 * @return string Token, or '' when it could not be stored.
	 */
	private static function store( array $record ): string {
		$token  = bin2hex( random_bytes( 16 ) );
		$stored = set_transient( self::PREFIX . $token, array( 'user' => (int) get_current_user_id() ) + $record, self::TTL );
		return $stored ? $token : '';
	}

	/**
	 * Undo a recorded change.
	 *
	 * @param string    $token Token from record().
	 * @param Url_Store $store Store.
	 * @param Fixer     $fixer Fixer.
	 * @return array{ok:bool,message:string,url_id:int}
	 */
	public static function apply( string $token, Url_Store $store, Fixer $fixer ): array {
		$expired = array(
			'ok'      => false,
			'message' => __( 'This change can no longer be undone here. Restore an earlier revision of the post instead.', 'dragon-broken-links' ),
			'url_id'  => 0,
		);
		if ( 1 !== preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			return $expired;
		}

		$record = get_transient( self::PREFIX . $token );
		if ( ! is_array( $record ) || (int) ( $record['user'] ?? -1 ) !== (int) get_current_user_id() ) {
			return $expired;
		}
		if ( 'dismiss' === ( $record['kind'] ?? '' ) ) {
			return self::undo_dismiss( $token, $record, $store );
		}

		$post_id = (int) ( $record['post'] ?? 0 );
		$post    = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			delete_transient( self::PREFIX . $token );
			return $expired;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) || ( Site_Sources::is_theme_type( (string) $post->post_type ) && ! current_user_can( 'edit_theme_options' ) ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'You cannot edit that post.', 'dragon-broken-links' ),
				'url_id'  => 0,
			);
		}
		if ( hash( 'sha256', (string) $post->post_content ) !== (string) ( $record['after'] ?? '' ) ) {
			delete_transient( self::PREFIX . $token );
			return array(
				'ok'      => false,
				'message' => __( 'The post has changed since, so nothing was undone. Restore an earlier revision of the post if you need the old link back.', 'dragon-broken-links' ),
				'url_id'  => 0,
			);
		}

		if ( ! $fixer->restore_content( $post_id, (string) ( $record['before'] ?? '' ) ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Nothing was undone: the post could not be saved.', 'dragon-broken-links' ),
				'url_id'  => 0,
			);
		}
		delete_transient( self::PREFIX . $token );

		// Saving the post read its links again. A URL that had no other place
		// was deleted by the fix and is back as new: give it its check state.
		$url_id = '' !== (string) ( $record['url'] ?? '' ) ? $store->id_for_url( (string) $record['url'] ) : 0;
		if ( $url_id > 0 ) {
			$now = $store->get_url( $url_id );
			if ( is_array( $now ) && 'pending' === (string) $now['state'] && ! empty( $record['state'] ) && 'pending' !== (string) ( $record['state']['state'] ?? 'pending' ) ) {
				$store->set_state( $url_id, (array) $record['state'] );
			}
		}

		return array(
			'ok'      => true,
			'message' => __( 'Undone. The post is back as it was.', 'dragon-broken-links' ),
			'url_id'  => $url_id,
		);
	}

	/**
	 * Undo a dismissal: the link's check state goes back exactly as it was,
	 * without a new check, while it is still dismissed.
	 *
	 * @param string              $token  Token.
	 * @param array<string,mixed> $record Record.
	 * @param Url_Store           $store  Store.
	 * @return array{ok:bool,message:string,url_id:int}
	 */
	private static function undo_dismiss( string $token, array $record, Url_Store $store ): array {
		$url_id = (int) ( $record['url_id'] ?? 0 );
		$row    = $url_id > 0 ? $store->get_url( $url_id ) : null;
		if ( null === $row || 'dismissed' !== (string) $row['state'] || empty( $record['state'] ) ) {
			delete_transient( self::PREFIX . $token );
			return array(
				'ok'      => false,
				'message' => __( 'This link is no longer dismissed, so nothing was undone.', 'dragon-broken-links' ),
				'url_id'  => $url_id,
			);
		}
		if ( ! $store->set_state( $url_id, (array) $record['state'] ) ) {
			// Kept, so the Undo can be tried again.
			return array(
				'ok'      => false,
				'message' => __( 'The link could not be put back: the database refused the change. Try Undo again.', 'dragon-broken-links' ),
				'url_id'  => $url_id,
			);
		}
		delete_transient( self::PREFIX . $token );
		return array(
			'ok'      => true,
			'message' => __( 'Undone. The link is back in the report.', 'dragon-broken-links' ),
			'url_id'  => $url_id,
		);
	}
}
