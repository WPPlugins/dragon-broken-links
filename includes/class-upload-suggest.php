<?php
/**
 * "Did you mean" for a file missing from uploads.
 *
 * @package DragonBrokenLinks
 */

namespace DragonBrokenLinks;

defined( 'ABSPATH' ) || exit;

/**
 * When a link or image points at a file that is no longer in the uploads
 * folder, finds the same file name elsewhere in the Media Library (another
 * month's folder, a re-upload, the original of a resized copy) to suggest as
 * the replacement.
 */
class Upload_Suggest {

	/**
	 * Most attachments looked at for one missing file.
	 */
	const CANDIDATES = 20;

	/**
	 * A suggestion for a URL row, or null.
	 *
	 * @param array<string,mixed> $url_row URL row.
	 * @return array{url:string,label:string}|null
	 */
	public static function for_row( array $url_row ): ?array {
		if ( 'broken' !== (string) ( $url_row['state'] ?? '' ) || 'file_missing' !== (string) ( $url_row['reason'] ?? '' ) ) {
			return null;
		}
		if ( ! in_array( (string) ( $url_row['link_type'] ?? '' ), array( 'internal', 'image_internal' ), true ) ) {
			return null;
		}
		return self::for_url( (string) ( $url_row['url'] ?? '' ) );
	}

	/**
	 * A suggestion for a missing upload's URL, or null.
	 *
	 * @param string $url The missing file's URL.
	 * @return array{url:string,label:string}|null
	 */
	public static function for_url( string $url ): ?array {
		$relative = self::uploads_relative( $url );
		if ( null === $relative ) {
			return null;
		}
		$basename = basename( $relative );
		if ( '' === $basename || ! str_contains( $basename, '.' ) ) {
			return null;
		}

		$names = self::candidate_names( $basename );
		$found = self::attachments_named( $names, $relative );
		if ( empty( $found ) ) {
			return null;
		}

		$size = self::size_suffix( $basename );
		foreach ( $found as $attachment ) {
			$target = self::target_url( $attachment, $size );
			if ( '' === $target || $target === $url || ! Url_Tools::is_writable_url( $target ) ) {
				continue;
			}
			$time = strtotime( (string) $attachment['date'] . ' UTC' );
			return array(
				'url'   => $target,
				'label' => sprintf(
					/* translators: 1: file name, 2: month and year the file was uploaded, e.g. "May 2024". */
					__( '%1$s from %2$s', 'dragon-broken-links' ),
					rawurldecode( basename( (string) wp_parse_url( $target, PHP_URL_PATH ) ) ),
					wp_date( 'F Y', false !== $time ? $time : null )
				),
			);
		}
		return null;
	}

	/**
	 * The path of a URL inside the uploads folder ("2024/03/x.jpg",
	 * decoded), or null when the URL is not under the uploads URL.
	 *
	 * @param string $url URL.
	 * @return string|null
	 */
	public static function uploads_relative( string $url ): ?string {
		$uploads = wp_get_upload_dir();
		$base    = is_array( $uploads ) ? (string) ( $uploads['baseurl'] ?? '' ) : '';
		if ( '' === $base ) {
			return null;
		}
		$base_host = strtolower( (string) wp_parse_url( $base, PHP_URL_HOST ) );
		$base_path = rtrim( (string) wp_parse_url( $base, PHP_URL_PATH ), '/' ) . '/';
		$host      = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path      = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( '' === $host || $host !== $base_host || ! str_starts_with( $path, $base_path ) ) {
			return null;
		}
		$relative = rawurldecode( substr( $path, strlen( $base_path ) ) );
		if ( '' === $relative || str_contains( $relative, '..' ) || str_contains( $relative, "\0" ) ) {
			return null;
		}
		return $relative;
	}

	/**
	 * The file names to look for: the name itself, without a size suffix
	 * ("-300x200") or "-scaled", and the "-scaled" form of the original.
	 *
	 * @param string $basename File name.
	 * @return array<int,string>
	 */
	public static function candidate_names( string $basename ): array {
		$names = array( $basename );
		$dot   = strrpos( $basename, '.' );
		$stem  = false === $dot ? $basename : substr( $basename, 0, $dot );
		$ext   = false === $dot ? '' : substr( $basename, $dot );

		$original = (string) preg_replace( '/-(?:\d+x\d+|scaled)$/', '', $stem );
		if ( '' !== $original && $original !== $stem ) {
			$names[] = $original . $ext;
		}
		$names[] = $original . '-scaled' . $ext;

		return array_values( array_unique( array_filter( $names ) ) );
	}

	/**
	 * The "WIDTHxHEIGHT" size a file name carries, or ''.
	 *
	 * @param string $basename File name.
	 * @return string
	 */
	public static function size_suffix( string $basename ): string {
		return preg_match( '/-(\d+x\d+)\.[^.]+$/', $basename, $m ) ? $m[1] : '';
	}

	/**
	 * Attachments stored under one of these file names whose file exists,
	 * newest first, never the missing path itself.
	 *
	 * @param array<int,string> $names    File names.
	 * @param string            $missing  The missing file's path inside uploads.
	 * @return array<int,array{id:int,file:string,date:string}>
	 */
	private static function attachments_named( array $names, string $missing ): array {
		global $wpdb;

		$where  = array();
		$params = array( $wpdb->postmeta, $wpdb->posts );
		foreach ( $names as $name ) {
			$where[]  = '( m.meta_value = %s OR m.meta_value LIKE %s )';
			$params[] = $name;
			$params[] = '%/' . $wpdb->esc_like( $name );
		}
		$params[] = self::CANDIDATES;

		// Every value is a placeholder; the OR list is built from fixed text.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$sql = "SELECT m.post_id, m.meta_value, p.post_date_gmt FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = '_wp_attached_file' AND p.post_type = 'attachment' AND p.post_status <> 'trash' AND ( " . implode( ' OR ', $where ) . ' ) ORDER BY p.post_date_gmt DESC, m.post_id DESC LIMIT %d';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Placeholders built above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A );

		$uploads = wp_get_upload_dir();
		$basedir = is_array( $uploads ) ? rtrim( (string) ( $uploads['basedir'] ?? '' ), '/' ) : '';
		$out     = array();
		foreach ( (array) $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$file = (string) $row['meta_value'];
			if ( '' === $file || $file === $missing || str_contains( $file, '..' ) ) {
				continue;
			}
			if ( '' === $basedir || ! file_exists( $basedir . '/' . $file ) ) {
				continue;
			}
			$out[] = array(
				'id'   => (int) $row['post_id'],
				'file' => $file,
				'date' => (string) $row['post_date_gmt'],
			);
		}
		return $out;
	}

	/**
	 * The URL to suggest for an attachment: the resized copy of the size the
	 * missing file had, when the attachment has one, else the full file.
	 *
	 * @param array{id:int,file:string,date:string} $attachment Attachment.
	 * @param string                                $size       "WIDTHxHEIGHT" or ''.
	 * @return string
	 */
	private static function target_url( array $attachment, string $size ): string {
		$full = wp_get_attachment_url( $attachment['id'] );
		if ( ! is_string( $full ) || '' === $full ) {
			return '';
		}
		if ( '' === $size ) {
			return $full;
		}
		list( $width, $height ) = array_map( 'intval', explode( 'x', $size ) );
		$meta                   = wp_get_attachment_metadata( $attachment['id'] );
		foreach ( (array) ( is_array( $meta ) ? ( $meta['sizes'] ?? array() ) : array() ) as $variant ) {
			if ( ! is_array( $variant ) || (int) ( $variant['width'] ?? 0 ) !== $width || (int) ( $variant['height'] ?? 0 ) !== $height ) {
				continue;
			}
			$name = (string) ( $variant['file'] ?? '' );
			// A size's file sits beside the full file: a bare file name only.
			if ( '' === $name || str_contains( $name, '/' ) || str_contains( $name, '\\' ) || str_contains( $name, '..' ) || str_contains( $name, "\0" ) ) {
				continue;
			}
			$uploads = wp_get_upload_dir();
			$basedir = is_array( $uploads ) ? rtrim( (string) ( $uploads['basedir'] ?? '' ), '/' ) : '';
			$dir     = dirname( $attachment['file'] );
			$rel     = ( '.' === $dir ? '' : $dir . '/' ) . $name;
			if ( '' !== $basedir && file_exists( $basedir . '/' . $rel ) ) {
				$sized = trailingslashit( dirname( $full ) ) . rawurlencode( $name );
				return Url_Tools::is_writable_url( $sized ) ? $sized : $full;
			}
		}
		return $full;
	}
}
