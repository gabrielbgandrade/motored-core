<?php
/**
 * Cache-busting version for the plugin's own static assets.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * One source of truth for the `ver` query argument of every plugin asset.
 *
 * The version is the file's modification time, so a changed file always gets a new URL (page caches and CDNs never
 * keep serving a stale copy) and nobody has to bump a hand-written suffix. Falls back to MOTORED_CORE_VERSION when
 * the file cannot be read. One stat() per file and request (memoized).
 */
final class Assets {

	/**
	 * Per-request memo: relative path => version.
	 *
	 * @var array<string,string>
	 */
	private static array $memo = array();

	/**
	 * Version string for an asset.
	 *
	 * @param string $relative Path from the plugin root, e.g. assets/js/shipping.js.
	 */
	public static function version( string $relative ): string {
		if ( isset( self::$memo[ $relative ] ) ) {
			return self::$memo[ $relative ];
		}
		$version = MOTORED_CORE_VERSION;
		if ( defined( 'MOTORED_CORE_PATH' ) ) {
			$path = MOTORED_CORE_PATH . ltrim( $relative, '/' );
			if ( is_file( $path ) ) {
				$mtime = filemtime( $path );
				if ( false !== $mtime ) {
					$version = (string) $mtime;
				}
			}
		}
		self::$memo[ $relative ] = $version;
		return $version;
	}

	/**
	 * Public URL of an asset with its version query argument (for URLs handed to JS, not enqueued by WordPress).
	 *
	 * @param string $relative Path from the plugin root.
	 */
	public static function versioned_url( string $relative ): string {
		return MOTORED_CORE_URL . ltrim( $relative, '/' ) . '?ver=' . rawurlencode( self::version( $relative ) );
	}

	/**
	 * Clears the memo (tests).
	 */
	public static function reset(): void {
		self::$memo = array();
	}
}
