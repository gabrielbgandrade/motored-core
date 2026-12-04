<?php
/**
 * Backup configuration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_backup` (autoload=false).
 */
final class Config {

	public const OPTION_KEY = 'backup';

	public const DEFAULTS = array(
		'keep'     => '3',
		'excludes' => '',
	);

	/**
	 * Archives kept per backup type (1-20); older ones are deleted after a new one is finished.
	 */
	public static function keep(): int {
		$value = Options::get( self::OPTION_KEY, 'keep', self::DEFAULTS['keep'] );
		$value = is_scalar( $value ) ? (int) $value : 0;
		return $value < 1 ? (int) self::DEFAULTS['keep'] : min( 20, $value );
	}

	/**
	 * Extra paths to skip, relative to the WordPress root (one per line).
	 *
	 * @return list<string>
	 */
	public static function excludes(): array {
		$raw = Options::get( self::OPTION_KEY, 'excludes', '' );
		return self::parse_excludes( is_string( $raw ) ? $raw : '' );
	}

	/**
	 * Normalizes the excludes textarea: forward slashes, no leading/trailing slash, no "..", no empties.
	 *
	 * @param string $raw Textarea value.
	 * @return list<string>
	 */
	public static function parse_excludes( string $raw ): array {
		$out   = array();
		$lines = preg_split( '/\R/', $raw );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), " \t/" );
			if ( '' === $line || str_contains( $line, '..' ) || str_contains( $line, "\0" ) ) {
				continue;
			}
			$out[] = $line;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Seconds of work per batch: half of max_execution_time, between 5 and 20 (20 when unlimited, e.g. WP-CLI).
	 */
	public static function time_budget(): float {
		$limit = (int) ini_get( 'max_execution_time' );
		if ( $limit <= 0 ) {
			return 20.0;
		}
		return (float) max( 5, min( 20, intdiv( $limit, 2 ) ) );
	}
}
