<?php
/**
 * Dedicated filesystem storage for Stories (wp-content/uploads/motored-stories/).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps ephemeral 24-hour story media isolated from the WordPress Media Library and ERP images so
 * expiration deletes files completely without leaving orphaned attachments or thumbnails.
 */
final class Storage {

	public const SUBDIR = 'motored-stories';

	/**
	 * Absolute path to the stories root directory.
	 */
	public static function base_dir(): string {
		$upload = wp_upload_dir();
		$base   = isset( $upload['basedir'] ) && is_string( $upload['basedir'] ) ? $upload['basedir'] : '';
		return '' !== $base ? trailingslashit( $base ) . self::SUBDIR : '';
	}

	/**
	 * Public URL to the stories root directory.
	 */
	public static function base_url(): string {
		$upload = wp_upload_dir();
		$base   = isset( $upload['baseurl'] ) && is_string( $upload['baseurl'] ) ? $upload['baseurl'] : '';
		return '' !== $base ? trailingslashit( $base ) . self::SUBDIR : '';
	}

	/**
	 * Ensures the stories root and current YYYY/MM subdirectory exist with index.php guards.
	 *
	 * @return array{ok:bool,dir:string,rel_prefix:string,error:string}
	 */
	public static function ensure_month_dir(): array {
		$root = self::base_dir();
		if ( '' === $root ) {
			return array(
				'ok'         => false,
				'dir'        => '',
				'rel_prefix' => '',
				'error'      => 'upload_dir_unavailable',
			);
		}

		$rel_prefix = gmdate( 'Y/m' );
		$target     = trailingslashit( $root ) . $rel_prefix;

		if ( ! wp_mkdir_p( $target ) ) {
			return array(
				'ok'         => false,
				'dir'        => '',
				'rel_prefix' => '',
				'error'      => 'mkdir_failed',
			);
		}

		self::write_guard_files( $root );
		self::write_index_file( $target );

		return array(
			'ok'         => true,
			'dir'        => $target,
			'rel_prefix' => $rel_prefix,
			'error'      => '',
		);
	}

	/**
	 * Resolves a stored relative path into a safe absolute path inside base_dir(), or '' if invalid.
	 *
	 * @param string $relative Relative path (e.g. "2026/12/st_abc123.mp4").
	 */
	public static function resolve_path( string $relative ): string {
		$clean = self::sanitize_relative( $relative );
		$root  = self::base_dir();
		if ( '' === $clean || '' === $root ) {
			return '';
		}
		return trailingslashit( $root ) . $clean;
	}

	/**
	 * Public URL for a stored relative path, or '' if empty/invalid.
	 *
	 * @param string $relative Relative path.
	 */
	public static function resolve_url( string $relative ): string {
		$clean = self::sanitize_relative( $relative );
		$url   = self::base_url();
		if ( '' === $clean || '' === $url ) {
			return '';
		}
		return trailingslashit( $url ) . $clean;
	}

	/**
	 * Resolves public media and poster URLs for a story row (supports both isolated story files
	 * and native WordPress Media Library attachments without duplicating files).
	 *
	 * @param array<string,mixed> $story Story DB row.
	 * @return array{file_url:string,poster_url:string}
	 */
	public static function media_urls( array $story ): array {
		$attachment_id = isset( $story['attachment_id'] ) ? absint( $story['attachment_id'] ) : 0;
		$media_type    = isset( $story['media_type'] ) && is_string( $story['media_type'] ) ? $story['media_type'] : 'image';

		if ( $attachment_id > 0 && function_exists( 'wp_get_attachment_url' ) ) {
			$file_url   = (string) wp_get_attachment_url( $attachment_id );
			$poster_url = '';
			if ( 'image' === $media_type && function_exists( 'wp_get_attachment_image_url' ) ) {
				$thumb      = wp_get_attachment_image_url( $attachment_id, 'medium_large' );
				$poster_url = is_string( $thumb ) && '' !== $thumb ? $thumb : '';
				if ( '' === $poster_url ) {
					$large      = wp_get_attachment_image_url( $attachment_id, 'large' );
					$poster_url = is_string( $large ) && '' !== $large ? $large : $file_url;
				}
			} elseif ( function_exists( 'get_the_post_thumbnail_url' ) ) {
				$thumb      = get_the_post_thumbnail_url( $attachment_id, 'medium_large' );
				$poster_url = is_string( $thumb ) && '' !== $thumb ? $thumb : '';
				if ( '' === $poster_url ) {
					$large      = get_the_post_thumbnail_url( $attachment_id, 'large' );
					$poster_url = is_string( $large ) ? $large : '';
				}
			}
			return array(
				'file_url'   => $file_url,
				'poster_url' => $poster_url,
			);
		}

		$file_rel   = (string) ( $story['file_path'] ?? '' );
		$poster_rel = (string) ( $story['poster_path'] ?? '' );
		$file_url   = self::resolve_url( $file_rel );
		$poster_url = self::resolve_url( $poster_rel );

		if ( '' !== $poster_url ) {
			$poster_abs = self::resolve_path( $poster_rel );
			if ( '' !== $poster_abs && is_file( $poster_abs ) ) {
				// Fall back to the full-resolution image for legacy small square thumbnails on photo stories.
				if ( 'image' === $media_type && '' !== $file_url && $poster_rel !== $file_rel ) {
					$info = @getimagesize( $poster_abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable header falls back to poster URL.
					if ( is_array( $info ) && (int) $info[0] < 360 ) {
						$poster_url = $file_url;
						$poster_abs = self::resolve_path( $file_rel );
					}
				}
				if ( '' !== $poster_abs && is_file( $poster_abs ) ) {
					$mtime = @filemtime( $poster_abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					if ( false !== $mtime ) {
						$poster_url .= ( false === strpos( $poster_url, '?' ) ? '?' : '&' ) . 'v=' . $mtime;
					}
				}
			}
		} elseif ( 'image' === $media_type ) {
			$poster_url = $file_url;
		}

		return array(
			'file_url'   => $file_url,
			'poster_url' => $poster_url,
		);
	}

	/**
	 * Sanitizes a relative storage path, rejecting traversal or leading slashes.
	 *
	 * @param string $relative Raw relative path.
	 */
	public static function sanitize_relative( string $relative ): string {
		$clean = str_replace( '\\', '/', trim( $relative ) );
		$clean = ltrim( $clean, '/' );
		if ( '' === $clean || false !== strpos( $clean, '..' ) || false !== strpos( $clean, "\0" ) ) {
			return '';
		}
		if ( 1 !== preg_match( '#^[a-zA-Z0-9/_.-]+$#', $clean ) ) {
			return '';
		}
		return $clean;
	}

	/**
	 * Permanently deletes a story's media file and poster file from disk, pruning empty month dirs.
	 *
	 * @param string $file_path   Relative media path.
	 * @param string $poster_path Relative poster path.
	 */
	public static function delete_files( string $file_path, string $poster_path = '' ): void {
		$dirs = array();
		foreach ( array( $file_path, $poster_path ) as $rel ) {
			$abs = self::resolve_path( $rel );
			if ( '' === $abs ) {
				continue;
			}
			if ( is_file( $abs ) ) {
				wp_delete_file( $abs );
			}
			$dirs[] = dirname( $abs );
		}

		$root = rtrim( str_replace( '\\', '/', self::base_dir() ), '/' );
		foreach ( array_unique( $dirs ) as $dir ) {
			self::prune_empty_dir( $dir, $root );
		}
	}

	/**
	 * Generates a collision-resistant random filename stem (no extension).
	 *
	 * @param string $prefix Prefix (e.g. 'st' or 'st_poster').
	 */
	public static function random_stem( string $prefix = 'st' ): string {
		try {
			$hex = bin2hex( random_bytes( 8 ) );
		} catch ( \Throwable $e ) {
			$hex = md5( uniqid( $prefix, true ) );
		}
		return $prefix . '_' . gmdate( 'Ymd_His' ) . '_' . $hex;
	}

	/**
	 * Total bytes currently occupied by story media files (for admin stats).
	 */
	public static function total_bytes(): int {
		$root = self::base_dir();
		if ( '' === $root || ! is_dir( $root ) ) {
			return 0;
		}
		$bytes = 0;
		try {
			$it = new \RecursiveIteratorIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $it as $file ) {
				if ( ! $file instanceof \SplFileInfo || ! $file->isFile() ) {
					continue;
				}
				$name = $file->getFilename();
				if ( 'index.php' === $name || '.htaccess' === $name ) {
					continue;
				}
				$bytes += (int) $file->getSize();
			}
		} catch ( \Throwable $e ) {
			return 0;
		}
		return $bytes;
	}

	/**
	 * Writes index.php and .htaccess in the stories root to prevent directory listing and PHP execution.
	 *
	 * @param string $root Absolute stories root.
	 */
	private static function write_guard_files( string $root ): void {
		self::write_index_file( $root );
		$htaccess = trailingslashit( $root ) . '.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			$rules = "Options -Indexes\n<FilesMatch \"\\.(php|phtml|phar)$\">\n\tRequire all denied\n</FilesMatch>\n";
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Small static security guard file in our own uploads subdir.
			@file_put_contents( $htaccess, $rules );
		}
	}

	/**
	 * Writes a silent index.php file if missing.
	 *
	 * @param string $dir Directory path.
	 */
	private static function write_index_file( string $dir ): void {
		$index = trailingslashit( $dir ) . 'index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.PHP.NoSilencedErrors.Discouraged -- Small static silence file in our own uploads subdir.
			@file_put_contents( $index, "<?php\n// Silence is golden.\n" );
		}
	}

	/**
	 * Removes a subdirectory if it only contains nothing or index.php, never touching the stories root.
	 *
	 * @param string $dir  Directory to inspect.
	 * @param string $root Normalized stories root path.
	 */
	private static function prune_empty_dir( string $dir, string $root ): void {
		$norm = rtrim( str_replace( '\\', '/', $dir ), '/' );
		if ( '' === $root || $norm === $root || 0 !== strpos( $norm, $root . '/' ) || ! is_dir( $dir ) ) {
			return;
		}
		$entries = @scandir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! is_array( $entries ) ) {
			return;
		}
		$real = array_values( array_diff( $entries, array( '.', '..', 'index.php' ) ) );
		if ( array() !== $real ) {
			return;
		}
		$index = trailingslashit( $dir ) . 'index.php';
		if ( is_file( $index ) ) {
			wp_delete_file( $index );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- Cleaning empty date subdir inside our own uploads folder.
		@rmdir( $dir );
	}
}
