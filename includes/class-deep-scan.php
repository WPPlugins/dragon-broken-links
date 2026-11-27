<?php
/**
 * Deep scan: links held in custom fields and approved comments.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Appends a post's custom-field URLs and approved comments to the HTML the
 * extractor reads (through dragonbrokenlinks_scan_content), when switched on
 * under Settings. Both are off by default: each adds a query per post read.
 *
 * The fixer only edits post content, so links found here are reported and
 * the report says to fix them where they are stored.
 */
class Deep_Scan {

	/**
	 * Most approved comments read per post.
	 */
	const MAX_COMMENTS = 200;

	/**
	 * Posts whose comments changed during this request, re-read on shutdown.
	 *
	 * @var array<int,bool>
	 */
	private array $pending = array();

	/**
	 * Re-reads one post's links (injected for tests).
	 *
	 * @var callable|null
	 */
	private $rescan;

	/**
	 * Constructor.
	 *
	 * @param callable|null $rescan Called with a post id to re-read its links; defaults to the scanner's save-time re-read.
	 */
	public function __construct( ?callable $rescan = null ) {
		$this->rescan = $rescan;
	}

	/**
	 * Register hooks.
	 */
	public function init_hooks(): void {
		add_filter( 'dragonbrokenlinks_scan_content', array( $this, 'content' ), 10, 2 );

		// A post's links include its approved comments, so the post is re-read
		// whenever one is added approved, approved, unapproved, edited or
		// deleted. wp_insert_comment also covers comments added through the
		// REST API or wp_insert_comment(), which never fire comment_post.
		add_action( 'comment_post', array( $this, 'on_comment_posted' ), 10, 2 );
		add_action( 'wp_insert_comment', array( $this, 'on_comment_inserted' ), 10, 2 );
		add_action( 'transition_comment_status', array( $this, 'on_comment_transition' ), 10, 3 );
		add_action( 'edit_comment', array( $this, 'on_comment_changed' ), 10, 1 );
		add_action( 'deleted_comment', array( $this, 'on_comment_changed' ), 10, 2 );
	}

	/**
	 * Whether custom fields are scanned.
	 *
	 * @return bool
	 */
	public static function meta_enabled(): bool {
		return ! empty( Settings::get()['scan_meta'] );
	}

	/**
	 * Whether approved comments are scanned.
	 *
	 * @return bool
	 */
	public static function comments_enabled(): bool {
		return ! empty( Settings::get()['scan_comments'] );
	}

	/**
	 * A new comment: its links count once it is approved.
	 *
	 * @param int        $comment_id Comment id.
	 * @param int|string $approved   1, 0, 'spam' or 'trash'.
	 */
	public function on_comment_posted( $comment_id, $approved = 0 ): void {
		if ( 1 === (int) $approved ) {
			$this->queue_comment( get_comment( (int) $comment_id ) );
		}
	}

	/**
	 * A comment row was inserted: its links count when it went in approved.
	 *
	 * @param int   $comment_id Comment id.
	 * @param mixed $comment    The inserted comment.
	 */
	public function on_comment_inserted( $comment_id, $comment = null ): void {
		$comment = is_object( $comment ) ? $comment : get_comment( (int) $comment_id );
		if ( is_object( $comment ) && '1' === (string) ( $comment->comment_approved ?? '' ) ) {
			$this->queue_comment( $comment );
		}
	}

	/**
	 * A comment moved into or out of the approved state.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param mixed  $comment    Comment object.
	 */
	public function on_comment_transition( $new_status, $old_status, $comment ): void {
		if ( $new_status !== $old_status && in_array( 'approved', array( (string) $new_status, (string) $old_status ), true ) ) {
			$this->queue_comment( $comment );
		}
	}

	/**
	 * An approved comment was edited or deleted.
	 *
	 * @param int   $comment_id Comment id.
	 * @param mixed $comment    The comment (passed by deleted_comment, which runs after the row is gone).
	 */
	public function on_comment_changed( $comment_id, $comment = null ): void {
		$comment = is_object( $comment ) ? $comment : get_comment( (int) $comment_id );
		if ( is_object( $comment ) && '1' === (string) ( $comment->comment_approved ?? '' ) ) {
			$this->queue_comment( $comment );
		}
	}

	/**
	 * Queue the comment's post for a re-read at the end of the request, once
	 * per post however many of its comments changed.
	 *
	 * @param mixed $comment Comment object.
	 */
	private function queue_comment( $comment ): void {
		if ( ! self::comments_enabled() || ! is_object( $comment ) ) {
			return;
		}
		$post_id = (int) ( $comment->comment_post_ID ?? 0 );
		if ( $post_id <= 0 ) {
			return;
		}
		if ( empty( $this->pending ) ) {
			add_action( 'shutdown', array( $this, 'flush_comment_rescans' ) );
		}
		$this->pending[ $post_id ] = true;
	}

	/**
	 * Re-read every post queued by a comment change.
	 */
	public function flush_comment_rescans(): void {
		$post_ids      = array_keys( $this->pending );
		$this->pending = array();
		if ( empty( $post_ids ) ) {
			return;
		}

		$rescan = $this->rescan ?? self::scanner_rescan();
		foreach ( $post_ids as $post_id ) {
			$rescan( (int) $post_id );
		}
	}

	/**
	 * The scanner's save-time re-read (it checks the post is published and of
	 * a scanned type).
	 *
	 * @return callable
	 */
	private static function scanner_rescan(): callable {
		$scanner = new Scanner();
		return static function ( int $post_id ) use ( $scanner ): void {
			$post = get_post( $post_id );
			if ( $post instanceof \WP_Post ) {
				$scanner->on_save_post( $post_id, $post );
			}
		};
	}

	/**
	 * Append links from custom fields and comments to the scanned content.
	 *
	 * @param string   $content The content so far.
	 * @param \WP_Post $post    The post.
	 * @return string
	 */
	public function content( $content, $post ): string {
		$content = (string) $content;
		if ( ! $post instanceof \WP_Post ) {
			return $content;
		}

		if ( self::meta_enabled() ) {
			$content .= $this->meta_links( (int) $post->ID );
		}

		if ( self::comments_enabled() ) {
			$content .= $this->comment_links( (int) $post->ID );
		}

		return $content;
	}

	/**
	 * Anchors for every URL found in a post's public custom fields.
	 *
	 * Protected (underscore-prefixed) meta is skipped, so internal references
	 * (edit locks, field-plugin pointers and the like) are not scanned.
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function meta_links( int $post_id ): string {
		return implode( '', self::meta_links_by_key( $post_id ) );
	}

	/**
	 * The anchors meta_links() builds, by custom field name.
	 *
	 * @param int $post_id Post id.
	 * @return array<string,string>
	 */
	private static function meta_links_by_key( int $post_id ): array {
		$out  = array();
		$meta = get_post_meta( $post_id );
		if ( ! is_array( $meta ) ) {
			return array();
		}

		foreach ( $meta as $key => $values ) {
			if ( is_string( $key ) && str_starts_with( $key, '_' ) ) {
				continue;
			}
			foreach ( (array) $values as $value ) {
				if ( ! is_string( $value ) || false === stripos( $value, 'http' ) ) {
					continue;
				}
				if ( preg_match_all( '#https?://[^\s"\'<>\]]+#i', $value, $matches ) ) {
					foreach ( $matches[0] as $url ) {
						$out[ (string) $key ] = ( $out[ (string) $key ] ?? '' ) . '<a href="' . esc_url( self::trim_url( $url ) ) . '"></a>';
					}
				}
			}
		}
		return $out;
	}

	/**
	 * Where a link recorded for a post sits when it is not in the post's
	 * content: in one of its custom fields, or in one of its approved
	 * comments, read the way the scan reads them.
	 *
	 * @param int       $post_id   Post id.
	 * @param string    $raw_url   The link exactly as the scan recorded it.
	 * @param Extractor $extractor Extractor.
	 * @return array{source:string,field:string,comment_id:int,author:string} source is field, comment or ''.
	 */
	public static function locate( int $post_id, string $raw_url, Extractor $extractor ): array {
		$none      = array(
			'source'     => '',
			'field'      => '',
			'comment_id' => 0,
			'author'     => '',
		);
		$base_url  = home_url();
		$site_host = (string) wp_parse_url( $base_url, PHP_URL_HOST );
		$holds     = static function ( string $html ) use ( $extractor, $raw_url, $base_url, $site_host ): bool {
			foreach ( $extractor->extract_links( $html, $base_url, $site_host ) as $link ) {
				if ( $raw_url === $link['raw'] ) {
					return true;
				}
			}
			return false;
		};

		if ( self::meta_enabled() ) {
			foreach ( self::meta_links_by_key( $post_id ) as $key => $html ) {
				if ( $holds( $html ) ) {
					return array(
						'source' => 'field',
						'field'  => (string) $key,
					) + $none;
				}
			}
		}

		if ( self::comments_enabled() ) {
			$comments = get_comments(
				array(
					'post_id' => $post_id,
					'status'  => 'approve',
					'number'  => self::MAX_COMMENTS,
				)
			);
			foreach ( (array) $comments as $comment ) {
				if ( is_object( $comment ) && $holds( (string) ( $comment->comment_content ?? '' ) ) ) {
					return array(
						'source'     => 'comment',
						'comment_id' => (int) ( $comment->comment_ID ?? 0 ),
						'author'     => (string) ( $comment->comment_author ?? '' ),
					) + $none;
				}
			}
		}

		return $none;
	}

	/**
	 * A URL found in plain text without the punctuation that follows it, the
	 * way WordPress makes plain URLs clickable: trailing . , ; : ! ? are
	 * dropped, and a closing parenthesis only when it has no opening one in
	 * the URL.
	 *
	 * @param string $url URL as matched.
	 * @return string
	 */
	public static function trim_url( string $url ): string {
		do {
			$before = $url;
			$url    = rtrim( $url, '.,;:!?' );
			if ( str_ends_with( $url, ')' ) && substr_count( $url, '(' ) < substr_count( $url, ')' ) ) {
				$url = substr( $url, 0, -1 );
			}
		} while ( $url !== $before );
		return $url;
	}

	/**
	 * The approved comments' HTML for a post (the extractor finds their links).
	 *
	 * @param int $post_id Post id.
	 * @return string
	 */
	private function comment_links( int $post_id ): string {
		$comments = get_comments(
			array(
				'post_id' => $post_id,
				'status'  => 'approve',
				'number'  => self::MAX_COMMENTS,
			)
		);

		$out = '';
		foreach ( (array) $comments as $comment ) {
			if ( is_object( $comment ) ) {
				$out .= ' ' . (string) ( $comment->comment_content ?? '' );
			}
		}
		return $out;
	}
}
