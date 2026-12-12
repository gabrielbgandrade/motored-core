<?php
/**
 * What each backup type contains.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Backup types, the folders each one walks and what is always skipped.
 *
 * - `full`: the whole WordPress install under `wordpress/` + `database.sql` (restore anywhere, e.g. XAMPP).
 * - `mine`: only `wp-content/` (plugins, themes, uploads, mu-plugins, languages) + `database.sql`, for a host
 *   that already installs a clean WordPress (EasyPanel template).
 */
final class Scope {

	public const FULL = 'full';
	public const MINE = 'mine';

	/**
	 * Entry names skipped at any depth.
	 */
	public const SKIP_NAMES = array( 'node_modules', '.git', '.svn', '.hg', '.codegraph', '.DS_Store', 'Thumbs.db' );

	/**
	 * Paths under wp-content skipped in every backup: caches, update leftovers, other backup tools, logs and
	 * server-specific drop-ins that their plugins recreate (Redis object cache, page cache, database drop-ins).
	 */
	public const CONTENT_SKIPS = array(
		'cache',
		'upgrade',
		'upgrade-temp-backup',
		'updraft',
		'ai1wm-backups',
		'backups-dup-lite',
		'backups-dup-pro',
		'wpvividbackups',
		'wflogs',
		'et-cache',
		'litespeed',
		'database',
		'debug.log',
		'object-cache.php',
		'advanced-cache.php',
		'db.php',
		'uploads/wc-logs',
		'uploads/cache',
	);

	/**
	 * Valid type ids.
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return array( self::FULL, self::MINE );
	}

	/**
	 * Folders to walk: list of [absolute dir, prefix inside the archive].
	 *
	 * @param string $type        Backup type.
	 * @param string $abspath     WordPress root (ABSPATH).
	 * @param string $content_dir WP_CONTENT_DIR.
	 * @return list<array{0:string,1:string}>
	 */
	public static function roots( string $type, string $abspath, string $content_dir ): array {
		$root    = self::norm( $abspath );
		$content = self::norm( $content_dir );
		if ( self::MINE === $type ) {
			return array( array( $content, 'wp-content/' ) );
		}
		$roots = array( array( $root, 'wordpress/' ) );
		if ( ! str_starts_with( $content . '/', $root . '/' ) ) {
			$roots[] = array( $content, 'wordpress/wp-content/' );
		}
		return $roots;
	}

	/**
	 * Absolute paths never archived.
	 *
	 * @param string            $abspath     WordPress root.
	 * @param string            $content_dir WP_CONTENT_DIR.
	 * @param string            $backup_dir  Folder that holds the backups.
	 * @param array<int,string> $user  Extra paths relative to the WordPress root (Config::excludes()).
	 * @return list<string>
	 */
	public static function excluded( string $abspath, string $content_dir, string $backup_dir, array $user ): array {
		$root    = self::norm( $abspath );
		$content = self::norm( $content_dir );
		$out     = array( self::norm( $backup_dir ) );
		foreach ( self::CONTENT_SKIPS as $rel ) {
			$out[] = $content . '/' . $rel;
		}
		foreach ( $user as $rel ) {
			$out[] = $root . '/' . $rel;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Forward slashes, no trailing slash.
	 *
	 * @param string $path Path.
	 */
	public static function norm( string $path ): string {
		$path = str_replace( '\\', '/', $path );
		return '/' === $path ? $path : rtrim( $path, '/' );
	}
}
