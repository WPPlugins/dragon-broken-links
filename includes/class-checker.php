<?php
/**
 * Link checking: internal DB resolution and external HTTP dispatch.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * Decides whether a stored URL is ok, broken or needs review, and writes the
 * result back to the store.
 *
 * Internal links are resolved through the database - never fetched over HTTP,
 * which would be a loopback request that deadlocks single-worker hosts and
 * false-404s on drafts. External links go through the throttled, SSRF-safe
 * Http_Probe, as does a Media Library file that a plugin serves from another
 * host (see offloaded_verdict()).
 */
class Checker {

	/**
	 * "Never re-check" sentinel: a hundred years from now.
	 */
	public const NEVER_SECONDS = 100 * 365 * DAY_IN_SECONDS;

	/**
	 * The store.
	 *
	 * @var Url_Store
	 */
	private Url_Store $store;

	/**
	 * Constructor.
	 *
	 * @param Url_Store|null $store Store (injected for tests).
	 */
	public function __construct( ?Url_Store $store = null ) {
		$this->store = $store ?? new Url_Store();
	}

	/**
	 * The check policy (retry threshold/backoff, recheck interval, timeout).
	 *
	 * @return array<string,int>
	 */
	public static function policy(): array {
		$defaults = array(
			'retry_threshold'  => 3,
			'retry_backoff'    => 6 * HOUR_IN_SECONDS,
			'recheck_interval' => WEEK_IN_SECONDS,
			'timeout'          => 10,
			'max_redirects'    => 5,
		);

		/**
		 * Filter the check policy (the request timeout setting uses it).
		 *
		 * @param array<string,int> $defaults Policy values.
		 */
		return array_merge( $defaults, (array) apply_filters( 'dragonbrokenlinks_check_policy', $defaults ) );
	}

	/**
	 * The interval, in seconds, before a settled URL is re-checked.
	 *
	 * @return int
	 */
	public static function recheck_interval(): int {
		$policy = self::policy();
		/**
		 * Filter the recheck interval (the re-check cadence setting uses it).
		 *
		 * @param int $seconds Interval.
		 */
		return (int) apply_filters( 'dragonbrokenlinks_recheck_interval', (int) $policy['recheck_interval'] );
	}

	/**
	 * Hours, rounded up, from a link's first hard failure until it is
	 * confirmed as broken: the re-checks still owed, each a backoff apart.
	 * 0 when a single failure already confirms it.
	 *
	 * @return int
	 */
	public static function confirm_hours(): int {
		$policy  = self::policy();
		$waits   = max( 0, (int) $policy['retry_threshold'] - 1 );
		$seconds = $waits * max( 0, (int) $policy['retry_backoff'] );
		return (int) ceil( $seconds / HOUR_IN_SECONDS );
	}

	/**
	 * Most URL rows one exclusion sync reads in each direction.
	 */
	const MAX_SYNC_ROWS = 200000;

	/**
	 * URL rows read per query during an exclusion sync.
	 */
	const SYNC_PAGE = 1000;

	/**
	 * Whether the check filter allows a URL to be checked (the exclusion
	 * rules from Settings apply through it).
	 *
	 * @param string $url The URL.
	 * @return bool
	 */
	public static function allows( string $url ): bool {
		return self::should_check( $url );
	}

	/**
	 * Bring stored URLs in line with the check filter right away, without
	 * fetching anything: a URL the filter now refuses becomes excluded (a
	 * dismissed one stays dismissed), and every excluded URL is reviewed, so
	 * one whose rule was removed goes back into the queue and is checked next.
	 *
	 * @return array{excluded:int,reviewed:int}
	 */
	public function apply_exclusion_rules(): array {
		$excluded = 0;
		$after    = 0;
		for ( $read = 0; $read < self::MAX_SYNC_ROWS; $read += self::SYNC_PAGE ) {
			$rows = $this->store->exclusion_review_rows( $after, self::SYNC_PAGE, false );
			$ids  = array();
			foreach ( $rows as $row ) {
				$after = max( $after, (int) $row['id'] );
				if ( ! self::should_check( (string) $row['url'] ) ) {
					$ids[] = (int) $row['id'];
				}
			}
			if ( ! empty( $ids ) ) {
				$this->store->mark_excluded( $ids, $this->future( self::recheck_interval() ) );
				$excluded += count( $ids );
			}
			if ( count( $rows ) < self::SYNC_PAGE ) {
				break;
			}
		}

		$reviewed = 0;
		$after    = 0;
		for ( $read = 0; $read < self::MAX_SYNC_ROWS; $read += self::SYNC_PAGE ) {
			$rows = $this->store->exclusion_review_rows( $after, self::SYNC_PAGE, true );
			foreach ( $rows as $row ) {
				$after = max( $after, (int) $row['id'] );
				$this->reconsider_excluded( $row );
				++$reviewed;
			}
			if ( count( $rows ) < self::SYNC_PAGE ) {
				break;
			}
		}

		return array(
			'excluded' => $excluded,
			'reviewed' => $reviewed,
		);
	}

	/**
	 * Whether the check filter allows a URL to be checked.
	 *
	 * @param string $url The URL.
	 * @return bool
	 */
	private static function should_check( string $url ): bool {
		/**
		 * Filter whether a URL should be checked at all. Returning false excludes
		 * it (for allowlists and ignore rules).
		 *
		 * @param bool   $check Whether to check.
		 * @param string $url   The URL.
		 */
		return (bool) apply_filters( 'dragonbrokenlinks_should_check_url', true, $url );
	}

	/**
	 * Review an excluded URL without fetching it: when the check filter now
	 * allows it (the exclusion rule was lifted) it goes back into the queue and
	 * is checked next; otherwise its next review waits one re-check interval.
	 * A URL no post links to any more is deleted instead: fetching it could
	 * only report a broken link (and fire its alerts) that nobody has.
	 *
	 * @param array<string,mixed> $url_row A row from the urls table.
	 * @return bool True when the URL was put back into the queue.
	 */
	public function reconsider_excluded( array $url_row ): bool {
		$url_id = (int) $url_row['id'];
		if ( $this->store->delete_if_orphaned( $url_id ) ) {
			return false;
		}
		if ( self::should_check( (string) $url_row['url'] ) ) {
			$this->store->restore_url( $url_id );
			return true;
		}
		$this->store->set_state( $url_id, array( 'next_check_at' => $this->future( self::recheck_interval() ) ) );
		return false;
	}

	/**
	 * Check a single stored URL row and persist the outcome.
	 *
	 * @param array<string,mixed> $url_row A row from the urls table.
	 */
	public function check_url_row( array $url_row ): void {
		$previous  = (string) $url_row['state'];
		$link_type = (string) $url_row['link_type'];
		$url       = (string) $url_row['url'];

		if ( ! self::should_check( $url ) ) {
			// A distinct 'excluded' state (not 'dismissed', which is a user action)
			// so an exclusion rule can be lifted later and these rows reset without
			// disturbing links the user chose to ignore. The row is reviewed again
			// after one re-check interval (see reconsider_excluded()).
			$this->store->set_state(
				(int) $url_row['id'],
				array(
					'state'           => 'excluded',
					'reason'          => 'excluded',
					'last_checked_at' => current_time( 'mysql', true ),
					'next_check_at'   => $this->future( self::recheck_interval() ),
				)
			);
			return;
		}

		// Push the row's due time out before checking, so a fatal mid-check
		// (memory, timeout, a bad path) cannot leave it at the head of every
		// future batch.
		$this->store->set_state( (int) $url_row['id'], array( 'next_check_at' => $this->future( (int) self::policy()['retry_backoff'] ) ) );

		if ( 'internal' === $link_type || 'image_internal' === $link_type ) {
			$result = $this->check_internal( $url );
			$fields = array(
				'state'             => $result['state'],
				'reason'            => $result['reason'],
				'http_status'       => isset( $result['http_status'] ) ? (int) $result['http_status'] : null,
				'moved_permanently' => 0,
				'retry_count'       => 0,
				'last_checked_at'   => current_time( 'mysql', true ),
				'next_check_at'     => $this->future( self::recheck_interval() ),
			);
		} else {
			$fields = $this->check_external( $url, $url_row );
		}

		// A user may have dismissed the URL while this check was in flight; that
		// decision wins over the result.
		$current = $this->store->get_url( (int) $url_row['id'] );
		if ( null === $current || in_array( (string) $current['state'], array( 'dismissed', 'excluded' ), true ) ) {
			return;
		}

		$this->store->set_state( (int) $url_row['id'], $fields );

		$new_state = (string) $fields['state'];
		$updated   = array_merge( $url_row, $fields );

		/**
		 * Fires after any URL is checked.
		 *
		 * @param array<string,mixed> $url_row  The URL row, with the new check fields applied.
		 * @param string              $previous Previous state.
		 */
		do_action( 'dragonbrokenlinks_url_checked', $updated, $previous );

		// A link confirmed broken that answered unclearly in between kept its
		// failed-check count (see kept_failures()): failing again confirms the
		// same break, which was already reported, so it is not a new one.
		$reconfirmed = 'warning' === $previous && (int) ( $url_row['retry_count'] ?? 0 ) >= (int) self::policy()['retry_threshold'];
		if ( 'broken' === $new_state && 'broken' !== $previous && ! $reconfirmed ) {
			/**
			 * Fires when a URL transitions into the broken state (for alerts).
			 *
			 * @param array<string,mixed> $url_row The URL row, with the new check fields applied.
			 */
			do_action( 'dragonbrokenlinks_link_broken', $updated );
		}
	}

	/**
	 * Resolve an internal URL against the database - never over HTTP.
	 *
	 * Policy (false-positive-averse, but honest about the common cases):
	 * - resolves to viewable content (published, private, attachment, or a
	 *   scheduled post) → ok;
	 * - resolves to trashed / draft / pending content → broken (target_missing);
	 * - a permalink shaped like a single post/page/attachment whose slug matches
	 *   nothing, not even an old slug → broken (not_found);
	 * - an internal image under the uploads folder whose file is gone → broken
	 *   (file_missing) - sized variants (-300x200) are matched to their file;
	 * - anything else (archives, terms, feeds, custom routes) → ok, never flagged.
	 *
	 * @param string $url Normalized internal URL.
	 * @return array{state:string,reason:?string}
	 */
	public function check_internal( string $url ): array {
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( ( '' === $path || '/' === $path ) && '' === $query ) {
			return self::verdict( 'ok' ); // Homepage.
		}

		$upload = $this->uploads_file_state( $url );
		if ( null !== $upload ) {
			return $this->unless_redirected( $upload, $url );
		}

		if ( $this->belongs_to_another_site( $url ) ) {
			/** This filter is documented below. */
			return (array) apply_filters( 'dragonbrokenlinks_internal_verdict', self::verdict( 'ok' ), $url, 0 );
		}

		$post_id = url_to_postid( $url );
		if ( 0 === $post_id ) {
			$post_id = attachment_url_to_postid( $url );
		}

		$singular = 0 === $post_id ? $this->looks_singular( $url ) : true;
		if ( 0 === $post_id && $singular ) {
			$post_id = $this->post_id_by_slug( $url );
		}

		if ( $post_id > 0 ) {
			$status  = get_post_status( $post_id );
			$verdict = in_array( $status, array( 'publish', 'private', 'inherit', 'future' ), true )
				? self::verdict( 'ok' )
				: self::verdict( 'broken', 'target_missing' );
		} elseif ( $singular ) {
			$verdict = self::verdict( 'broken', 'not_found' );
		} else {
			// Unresolved and not shaped like a single post: an archive, term or
			// custom route. Do not falsely flag.
			$verdict = self::verdict( 'ok' );
		}

		$verdict = $this->unless_redirected( $verdict, $url );

		/**
		 * Filter the verdict for an internal URL. Lets a site whose routes live
		 * outside WordPress (a reverse-proxied app, a multilingual plugin's
		 * language prefixes) mark paths it knows are served as ok.
		 *
		 * @since 1.1.0
		 *
		 * @param array{state:string,reason:?string} $verdict The verdict.
		 * @param string                              $url     The internal URL.
		 * @param int                                 $post_id The resolved post id, or 0.
		 */
		return (array) apply_filters( 'dragonbrokenlinks_internal_verdict', $verdict, $url, $post_id );
	}

	/**
	 * A broken verdict becomes ok (reason "redirected") when a Redirect Manager
	 * rule catches the URL's path, since visitors following the link land on
	 * the redirect target instead of an error.
	 *
	 * @param array{state:string,reason:?string} $verdict Verdict so far.
	 * @param string                              $url     Normalized internal URL.
	 * @return array{state:string,reason:?string}
	 */
	protected function unless_redirected( array $verdict, string $url ): array {
		if ( 'broken' !== ( $verdict['state'] ?? '' ) ) {
			return $verdict;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === trim( $path, '/' ) || ! class_exists( Redirect_Bridge::class ) || ! Redirect_Bridge::has_redirect( $path ) ) {
			return $verdict;
		}
		return self::verdict( 'ok', 'redirected' );
	}

	/**
	 * Whether an internal URL is served by something other than this site:
	 * a path outside the home path (WordPress in a subfolder), or on a
	 * subdirectory multisite, a path that belongs to another site of the
	 * network. Neither can be resolved against this site's posts.
	 *
	 * @param string $url Normalized internal URL.
	 * @return bool
	 */
	protected function belongs_to_another_site( string $url ): bool {
		if ( Url_Tools::outside_home_path( $url, home_url() ) ) {
			return true;
		}
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() || is_subdomain_install() ) {
			return false;
		}
		$host = (string) wp_parse_url( $url, PHP_URL_HOST );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$site = get_site_by_path( $host, '' === $path ? '/' : $path );
		return is_object( $site ) && get_current_blog_id() !== (int) $site->blog_id;
	}

	/**
	 * Build a check verdict.
	 *
	 * @param string      $state  ok|broken.
	 * @param string|null $reason Reason code.
	 * @return array{state:string,reason:?string}
	 */
	private static function verdict( string $state, ?string $reason = null ): array {
		return array(
			'state'  => $state,
			'reason' => $reason,
		);
	}

	/**
	 * For a URL under the uploads folder, whether its file exists on disk.
	 *
	 * Sized variants (photo-1024x683.jpg) are checked as themselves first and
	 * then as their original, since a regenerated thumbnail set can drop a size
	 * while the image itself is fine.
	 *
	 * @param string $url Normalized internal URL.
	 * @return array{state:string,reason:?string}|null Null when not an uploads URL.
	 */
	private function uploads_file_state( string $url ): ?array {
		$uploads = wp_get_upload_dir();
		$baseurl = (string) ( $uploads['baseurl'] ?? '' );
		$basedir = (string) ( $uploads['basedir'] ?? '' );
		if ( '' === $baseurl || '' === $basedir ) {
			return null;
		}

		$base_path = rtrim( (string) wp_parse_url( $baseurl, PHP_URL_PATH ), '/' );
		$path      = rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '' === $base_path || ! str_starts_with( $path, $base_path . '/' ) ) {
			return null;
		}

		$relative = substr( $path, strlen( $base_path ) + 1 );
		if ( '' === $relative || str_contains( $relative, '..' ) || str_contains( $relative, "\0" ) ) {
			return null;
		}

		$file = wp_normalize_path( $basedir . '/' . $relative );
		if ( file_exists( $file ) ) {
			return self::verdict( 'ok' );
		}
		$original = preg_replace( '/-\d+x\d+(\.[a-z0-9]+)$/i', '$1', $file );
		if ( is_string( $original ) && $original !== $file && file_exists( $original ) ) {
			return self::verdict( 'ok' );
		}

		return $this->offloaded_verdict( $url, $relative, $baseurl ) ?? self::verdict( 'broken', 'file_missing' );
	}

	/**
	 * Verdict for an uploads URL whose file is not on this server but whose
	 * Media Library item WordPress now serves from another host (an offload or
	 * CDN plugin moved the file and rewrites its links when the page is shown).
	 * The file is then requested at that address, through the same guarded
	 * probe as any external link, so a file that is gone there too, or a pull
	 * CDN that fetches from this server, still reads as missing.
	 *
	 * @param string $url      Normalized internal uploads URL.
	 * @param string $relative Decoded path below the uploads folder.
	 * @param string $baseurl  Uploads base URL.
	 * @return array{state:string,reason:?string}|null Null when the URL is not
	 *                                                  such a library item.
	 */
	private function offloaded_verdict( string $url, string $relative, string $baseurl ): ?array {
		if ( ! function_exists( 'attachment_url_to_postid' ) || ! function_exists( 'wp_get_attachment_url' ) ) {
			return null;
		}
		$attachment_id = (int) attachment_url_to_postid( (string) strtok( $url, '?' ) );
		// Core matches the stored file name with the database's case- and
		// accent-insensitive collation; only the exact file counts.
		if ( $attachment_id <= 0 || (string) get_post_meta( $attachment_id, '_wp_attached_file', true ) !== $relative ) {
			return null;
		}
		$public = wp_get_attachment_url( $attachment_id );
		if ( ! is_string( $public ) || '' === $public ) {
			return null;
		}
		$host = static fn( string $u ): string => (string) preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
		if ( '' === $host( $public ) || $host( $public ) === $host( $baseurl ) || $host( $public ) === $host( $url ) ) {
			return null;
		}

		$probe  = $this->probe_public( $public );
		$status = $probe['status'] ?? null;
		if ( is_int( $status ) && $status >= 200 && $status < 300 ) {
			return self::verdict( 'ok' );
		}
		if ( is_int( $status ) && in_array( $status, array( 404, 410 ), true ) ) {
			return self::verdict( 'broken', 'file_missing' );
		}
		// An unreachable or refusing host is not proof the file is gone: needs review.
		$error  = (string) ( $probe['error'] ?? 'unknown' );
		$reason = is_int( $status ) ? 'http_' . $status : ( in_array( $error, array( 'dns', 'connect' ), true ) ? $error . '_fail' : $error );
		return self::verdict( 'warning', $reason ) + ( is_int( $status ) ? array( 'http_status' => $status ) : array() );
	}

	/**
	 * Request a Media Library file at the address WordPress serves it from.
	 *
	 * @param string $url Public file URL.
	 * @return array{status:?int,final_url:?string,error:?string}
	 */
	protected function probe_public( string $url ): array {
		$policy = self::policy();
		return ( new Http_Probe() )->probe( $url, (int) $policy['timeout'], (int) $policy['max_redirects'] );
	}

	/**
	 * Find a post by the URL's last path segment in ANY status (core's
	 * url_to_postid() only sees viewable posts for the current user), including
	 * a trashed post's renamed slug and the old slugs WordPress remembers.
	 *
	 * @param string $url Normalized internal URL.
	 * @return int Post id, or 0.
	 */
	private function post_id_by_slug( string $url ): int {
		global $wpdb;

		$path = trim( rawurldecode( (string) wp_parse_url( $url, PHP_URL_PATH ) ), '/' );
		if ( '' === $path ) {
			return 0;
		}
		$segments = explode( '/', $path );
		$slug     = sanitize_title( (string) end( $segments ) );
		if ( '' === $slug ) {
			return 0;
		}

		$types = array_values( array_filter( get_post_types( array(), 'names' ), 'is_post_type_viewable' ) );
		if ( empty( $types ) ) {
			return 0;
		}
		$type_in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// Any-status lookup over viewable types (WP_Query hides non-public posts
		// from anonymous checks). The IN() list is all %s and every value is bound.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		$sql = "SELECT ID FROM {$wpdb->posts} WHERE post_name IN ( %s, %s ) AND post_type IN ( {$type_in} ) ORDER BY FIELD( post_status, 'publish', 'private', 'inherit', 'future' ) DESC, ID DESC LIMIT 1";
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built above.
		$id = (int) $wpdb->get_var( $wpdb->prepare( $sql, array_merge( array( $slug, $slug . '__trashed' ), $types ) ) );
		if ( $id > 0 ) {
			return $id;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Old-slug lookup mirrors wp_old_slug_redirect().
		return (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_old_slug' AND meta_value = %s ORDER BY post_id DESC LIMIT 1",
				$slug
			)
		);
	}

	/**
	 * Whether a request path is WordPress itself or a real file/directory in the
	 * site root (wp-admin/, wp-login.php, robots.txt, a custom subfolder): such
	 * URLs never resolve to a post but are not broken either.
	 *
	 * @param string $request Path relative to the site root, no leading slash.
	 * @return bool
	 */
	private function is_site_file_path( string $request ): bool {
		$first = strtolower( (string) strtok( $request, '/' ) );
		if ( in_array( $first, array( 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'wp-login.php', 'xmlrpc.php', 'wp-cron.php', 'feed', 'comments', 'embed' ), true ) ) {
			return true;
		}
		// The web server serves a path with %2F or %5C in it as a literal name
		// (or refuses it), never as a subfolder, so such a path is read as written.
		$decoded = preg_match( '/%(2f|5c)/i', $request ) ? $request : rawurldecode( $request );
		if ( str_contains( $decoded, '..' ) || str_contains( $decoded, "\0" ) ) {
			return false;
		}
		$root = self::site_root( (string) ABSPATH, (string) home_url(), (string) site_url() );
		foreach ( array_unique( array( $request, $decoded ) ) as $relative ) {
			if ( file_exists( wp_normalize_path( $root . $relative ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The folder that serves the home URL. It is the WordPress folder unless
	 * WordPress lives in its own subfolder (site URL https://example.com/wp,
	 * home https://example.com), in which case files linked from the site
	 * root sit one or more folders above it. Mirrors get_home_path() without
	 * relying on the current request's script path, which cron and WP-CLI do
	 * not have.
	 *
	 * @param string $abspath WordPress folder, with a trailing slash.
	 * @param string $home    Home URL.
	 * @param string $siteurl Site URL.
	 * @return string Folder with a trailing slash.
	 */
	public static function site_root( string $abspath, string $home, string $siteurl ): string {
		$abspath = rtrim( wp_normalize_path( $abspath ), '/' ) . '/';
		$host    = static fn( string $u ): string => strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) );
		if ( $host( $home ) !== $host( $siteurl ) ) {
			return $abspath;
		}
		$home_path = trim( (string) wp_parse_url( $home, PHP_URL_PATH ), '/' );
		$site_path = trim( (string) wp_parse_url( $siteurl, PHP_URL_PATH ), '/' );
		if ( $site_path === $home_path ) {
			return $abspath;
		}
		$prefix = '' === $home_path ? '' : $home_path . '/';
		if ( '' !== $prefix && ! str_starts_with( $site_path, $prefix ) ) {
			return $abspath;
		}
		$below = substr( $site_path, strlen( $prefix ) );
		if ( '' === $below || ! str_ends_with( rtrim( $abspath, '/' ), '/' . $below ) ) {
			return $abspath;
		}
		return substr( rtrim( $abspath, '/' ), 0, -strlen( $below ) );
	}

	/**
	 * Whether a URL is shaped like a single post/page/attachment permalink
	 * according to the site's rewrite rules (or a ?p=/?page_id=/?attachment_id=
	 * query), as opposed to an archive, term, feed or custom route.
	 *
	 * @param string $url Normalized internal URL.
	 * @return bool
	 */
	private function looks_singular( string $url ): bool {
		global $wp_rewrite;

		$singular_vars = array( 'p', 'page_id', 'attachment_id', 'name', 'pagename', 'attachment' );

		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		if ( '' !== $query ) {
			parse_str( $query, $vars );
			foreach ( $singular_vars as $var ) {
				if ( isset( $vars[ $var ] ) && '' !== $vars[ $var ] ) {
					return true;
				}
			}
		}

		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return false;
		}
		$rules = $wp_rewrite->wp_rewrite_rules();
		if ( empty( $rules ) ) {
			return false;
		}

		$home_path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		$request   = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		if ( '' !== $home_path && str_starts_with( $request, $home_path ) ) {
			$request = trim( substr( $request, strlen( $home_path ) ), '/' );
		}
		if ( '' === $request || $this->is_site_file_path( $request ) ) {
			return false;
		}

		foreach ( $rules as $match => $rewrite ) {
			if ( ! preg_match( '#^' . $match . '#', $request, $matches ) && ! preg_match( '#^' . $match . '#', urldecode( $request ), $matches ) ) {
				continue;
			}
			$query_string = \WP_MatchesMapRegex::apply( preg_replace( '!^.+\?!', '', $rewrite ), $matches );
			parse_str( $query_string, $vars );
			foreach ( $singular_vars as $var ) {
				if ( isset( $vars[ $var ] ) && '' !== $vars[ $var ] ) {
					return true;
				}
			}
			return false; // First matching rule wins, as in WP::parse_request().
		}

		return false;
	}

	/**
	 * A UTC MySQL datetime `$seconds` in the future.
	 *
	 * @param int $seconds Offset.
	 * @return string
	 */
	protected function future( int $seconds ): string {
		return gmdate( 'Y-m-d H:i:s', time() + $seconds );
	}

	/**
	 * Check an external URL over HTTP and classify the outcome.
	 *
	 * @param string              $url     Normalized URL.
	 * @param array<string,mixed> $url_row Current row.
	 * @return array<string,mixed> Fields for set_state().
	 */
	protected function check_external( string $url, array $url_row ): array {
		$policy = self::policy();

		// A deleted YouTube or Vimeo video's page still answers 200: ask the
		// provider's oEmbed endpoint instead, and check the page only when its
		// answer says nothing either way.
		$endpoint = self::oembed_endpoint( $url );
		if ( '' !== $endpoint ) {
			$answer = $this->probe_oembed( $endpoint, (int) $policy['timeout'], (int) $policy['max_redirects'] );
			$fields = self::classify_oembed( $answer, $url, $url_row );
			if ( null !== $fields ) {
				return $fields;
			}
		}

		$probe = ( new Http_Probe() )->probe( $url, (int) $policy['timeout'], (int) $policy['max_redirects'] );

		return self::classify_external( $probe, $url_row );
	}

	/**
	 * Ask an oEmbed endpoint, through the same safe probe as every link
	 * check (address checks, pinned connections, size cap).
	 *
	 * @param string $endpoint Endpoint request URL.
	 * @param int    $timeout  Timeout seconds.
	 * @param int    $max_hops Redirect hops.
	 * @return array<string,mixed>
	 */
	protected function probe_oembed( string $endpoint, int $timeout, int $max_hops ): array {
		return ( new Http_Probe() )->probe( $endpoint, $timeout, $max_hops, true );
	}

	/**
	 * The video providers checked through their oEmbed endpoint, by provider:
	 * only these, because their endpoint answers "not found" exactly when
	 * the video is gone. Other oEmbed providers (stores, photo and music
	 * sites) answer 404 for ordinary pages that simply cannot be embedded,
	 * so their links get the normal page check.
	 */
	const VIDEO_ENDPOINTS = array(
		'youtube' => 'https://www.youtube.com/oembed',
		'vimeo'   => 'https://vimeo.com/api/oembed.json',
	);

	/**
	 * Which allowlisted video a URL is, as [ provider, canonical video URL ],
	 * or null. YouTube: watch, youtu.be, shorts, live and embed forms (also
	 * m., music. and youtube-nocookie.com); Vimeo: vimeo.com/<id> and
	 * player.vimeo.com/video/<id> (an unlisted video's address, which carries
	 * its hash, is left to the page check).
	 *
	 * @param string $url URL.
	 * @return array{0:string,1:string}|null
	 */
	public static function video_of( string $url ): ?array {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! in_array( strtolower( (string) ( $parts['scheme'] ?? '' ) ), array( 'http', 'https' ), true ) ) {
			return null;
		}
		$host = strtolower( (string) ( $parts['host'] ?? '' ) );
		$host = (string) preg_replace( '/^(www|m|music)\./', '', $host );
		$path = (string) ( $parts['path'] ?? '' );
		$id   = '';

		if ( 'youtu.be' === $host ) {
			$id = (string) preg_replace( '#^/([^/]+).*$#', '$1', $path );
		} elseif ( in_array( $host, array( 'youtube.com', 'youtube-nocookie.com' ), true ) ) {
			if ( '/watch' === rtrim( $path, '/' ) ) {
				parse_str( (string) ( $parts['query'] ?? '' ), $query );
				$id = is_string( $query['v'] ?? null ) ? $query['v'] : '';
			} elseif ( preg_match( '#^/(?:shorts|live|embed|v)/([^/?]+)#', $path, $m ) ) {
				$id = $m[1];
			}
		}
		// A playlist or channel live player (embed/videoseries?list=,
		// embed/live_stream?channel=) is not a video: asked as one, the
		// endpoint answers "not found", so it gets the page check.
		if ( '' !== $id ) {
			return 1 === preg_match( '/^[A-Za-z0-9_-]{6,20}$/', $id ) && ! in_array( strtolower( $id ), array( 'videoseries', 'live_stream' ), true ) ? array( 'youtube', 'https://www.youtube.com/watch?v=' . $id ) : null;
		}

		if ( 'vimeo.com' === $host && preg_match( '#^/(\d{1,12})/?$#', $path, $m ) ) {
			return array( 'vimeo', 'https://vimeo.com/' . $m[1] );
		}
		// An unlisted video's player address carries its hash (h=); asked
		// without it the endpoint answers 404, so it gets the page check.
		parse_str( (string) ( $parts['query'] ?? '' ), $query );
		if ( 'player.vimeo.com' === $host && ! isset( $query['h'] ) && preg_match( '#^/video/(\d{1,12})/?$#', $path, $m ) ) {
			return array( 'vimeo', 'https://vimeo.com/' . $m[1] );
		}
		return null;
	}

	/**
	 * The oEmbed endpoint request for an allowlisted video ('' otherwise).
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function oembed_endpoint( string $url ): string {
		$video = self::video_of( $url );
		if ( null === $video ) {
			return '';
		}
		return add_query_arg(
			array(
				'url'    => rawurlencode( $video[1] ),
				'format' => 'json',
			),
			self::VIDEO_ENDPOINTS[ $video[0] ]
		);
	}

	/**
	 * The host a URL's checks count against for the per-host politeness cap:
	 * an allowlisted video counts against its provider's oEmbed endpoint, so
	 * youtube.com, www., m. and youtu.be links share one cap.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function politeness_host( string $url ): string {
		$endpoint = self::oembed_endpoint( $url );
		return strtolower( (string) wp_parse_url( '' !== $endpoint ? $endpoint : $url, PHP_URL_HOST ) );
	}

	/**
	 * Turn an oEmbed endpoint's answer into store fields, or null when the
	 * page should be checked instead.
	 *
	 * - 200 with an oEmbed object (it has type and version): the video exists.
	 * - Not found (YouTube 400 or 404, Vimeo 404) or 410: gone; the usual
	 *   repeated-check rules apply before it counts as broken (embed_missing).
	 * - 401 or 403: private, or embedding turned off (needs review, embed_private).
	 * - 429, a server error, or no answer at all: an ordinary passing failure
	 *   (needs review, retried), never a page check, since a deleted video's
	 *   page still answers 200.
	 * - Anything else: null (page check).
	 *
	 * @param array<string,mixed> $answer Probe result, with its body.
	 * @param string              $url    The link's own URL.
	 * @param array<string,mixed> $prev   The current URL row.
	 * @return array<string,mixed>|null
	 */
	public static function classify_oembed( array $answer, string $url, array $prev ): ?array {
		$video    = self::video_of( $url );
		$provider = null !== $video ? $video[0] : '';
		$status   = $answer['status'] ?? null;
		$missing  = 'youtube' === $provider ? array( 400, 404, 410 ) : array( 404, 410 );

		if ( ! is_int( $status ) ) {
			// No answer from the endpoint (timeout, refused, no such host).
			return array(
				'state'             => 'warning',
				'reason'            => in_array( $answer['error'] ?? '', array( 'dns', 'connect' ), true ) ? $answer['error'] . '_fail' : (string) ( $answer['error'] ?? 'unknown' ),
				'http_status'       => null,
				'final_url'         => null,
				'moved_permanently' => 0,
				'retry_count'       => self::kept_failures( $prev ),
				'last_checked_at'   => current_time( 'mysql', true ),
				'next_check_at'     => gmdate( 'Y-m-d H:i:s', time() + self::recheck_interval() ),
			);
		}
		if ( 200 === $status ) {
			$data = json_decode( (string) ( $answer['body'] ?? '' ), true );
			if ( ! is_array( $data ) || ! isset( $data['type'], $data['version'] ) ) {
				return null;
			}
			return self::classify_external(
				array(
					'status'    => 200,
					'final_url' => $url,
					'error'     => null,
					'permanent' => false,
				),
				$prev
			);
		}
		$fake = array(
			'final_url' => null,
			'error'     => null,
			'permanent' => false,
		);
		if ( in_array( $status, $missing, true ) ) {
			$fields                = self::classify_external( array( 'status' => 404 ) + $fake, $prev );
			$fields['reason']      = 'embed_missing';
			$fields['http_status'] = null;
			return $fields;
		}
		if ( in_array( $status, array( 401, 403 ), true ) ) {
			$fields                = self::classify_external( array( 'status' => $status ) + $fake, $prev );
			$fields['reason']      = 'embed_private';
			$fields['http_status'] = null;
			return $fields;
		}
		if ( 429 === $status || $status >= 500 ) {
			return self::classify_external( array( 'status' => $status ) + $fake, $prev );
		}
		return null;
	}

	/**
	 * Turn a probe result into store fields, applying the 3-bucket + retry policy.
	 *
	 * Pure and static so the whole state machine is unit-testable.
	 *
	 * broken  = a hard 404/410 or DNS/connection failure confirmed over
	 *           `retry_threshold` consecutive checks.
	 * warning = 401/403/429/5xx/timeout - ambiguous (bot-blocking or transient);
	 *           surfaced for review and never auto-promoted to broken.
	 * ok      = a 2xx (possibly after following redirects); moved_permanently
	 *           is set when every redirect was a 301 or 308 to an address
	 *           worth updating to.
	 *
	 * @param array{status:?int,final_url:?string,error:?string,permanent?:bool} $probe The probe result.
	 * @param array<string,mixed>                                $prev  The current URL row.
	 * @return array<string,mixed>
	 */
	public static function classify_external( array $probe, array $prev ): array {
		$policy    = self::policy();
		$threshold = (int) $policy['retry_threshold'];
		$backoff   = (int) $policy['retry_backoff'];
		$interval  = self::recheck_interval();
		$now       = current_time( 'mysql', true );
		$future    = static fn( int $s ): string => gmdate( 'Y-m-d H:i:s', time() + $s );

		$status    = $probe['status'];
		$error     = $probe['error'];
		$final_url = $probe['final_url'] ?? null;

		// Listed under Redirected: a working link whose every redirect was
		// permanent (the probe only says so for a 2xx reached that way) and
		// whose final address differs by more than https, www. or a slash.
		$moved = ! empty( $probe['permanent'] ) && is_string( $final_url ) && Url_Tools::worth_updating( (string) ( $prev['url'] ?? '' ), $final_url );

		$base = array(
			'http_status'       => is_int( $status ) ? $status : null,
			'final_url'         => $final_url,
			'moved_permanently' => $moved ? 1 : 0,
			'last_checked_at'   => $now,
		);

		// Success - including a redirect that landed back on this site, which
		// the internal (DB) check owns from here.
		if ( ( is_int( $status ) && $status >= 200 && $status < 300 ) || 'internal_redirect' === $error ) {
			return $base + array(
				'state'         => 'ok',
				'reason'        => null,
				'retry_count'   => 0,
				'next_check_at' => $future( $interval ),
			);
		}

		// Hard failures: confirmed-broken after repeated confirmation.
		$is_hard = ( is_int( $status ) && in_array( $status, array( 404, 410 ), true ) )
			|| in_array( $error, array( 'dns', 'connect' ), true );

		if ( $is_hard ) {
			$retry  = min( $threshold, (int) ( $prev['retry_count'] ?? 0 ) + 1 ); // Capped: the column is a TINYINT and the count only needs to reach the threshold.
			$reason = is_int( $status ) ? 'http_' . $status : $error . '_fail';

			if ( $retry >= $threshold ) {
				return $base + array(
					'state'         => 'broken',
					'reason'        => $reason,
					'retry_count'   => $retry,
					'next_check_at' => $future( $interval ),
				);
			}

			return $base + array(
				'state'         => 'suspected',
				'reason'        => $reason,
				'retry_count'   => $retry,
				'next_check_at' => $future( $backoff ),
			);
		}

		// Everything else (401/403/429/5xx/timeout/blocked/unknown) is ambiguous.
		$reason = is_int( $status ) ? 'http_' . $status : ( $error ?? 'unknown' );

		return $base + array(
			'state'         => 'warning',
			'reason'        => $reason,
			'retry_count'   => self::kept_failures( $prev ),
			'next_check_at' => $future( $interval ),
		);
	}

	/**
	 * The failed-check count an unclear answer keeps: a link already
	 * confirmed broken keeps its count, so its next hard failure confirms it
	 * again at once instead of starting the hours-apart checks over; any other
	 * link starts from zero.
	 *
	 * @param array<string,mixed> $prev The current URL row.
	 * @return int
	 */
	public static function kept_failures( array $prev ): int {
		$threshold = (int) self::policy()['retry_threshold'];
		return (int) ( $prev['retry_count'] ?? 0 ) >= $threshold ? $threshold : 0;
	}
}
