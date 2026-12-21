<?php
/**
 * ProductBanner configuration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\ProductBanner;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_product_banner` (autoload=false) and the product meta `_motored_banner`.
 */
final class Config {

	public const OPTION_KEY = 'product_banner';
	public const META_KEY   = '_motored_banner';

	/** End date of a designed banner (`motored_banner` post meta, "Y-m-d H:i" site time; edited in the builder). */
	public const META_UNTIL = '_motored_banner_until';
	/** Countdown band under a designed banner: "yes" | "no" (`motored_banner` post meta). */
	public const META_COUNTDOWN = '_motored_banner_countdown';

	public const MODE_DEFAULT = 'default';
	public const MODE_OWN     = 'own';
	public const MODE_NONE    = 'none';

	public const DEFAULTS = array(
		'enabled'   => 'no',
		'image_id'  => '',
		'design_id' => '',
		'link'      => '',
		'until'     => '',
		'countdown' => 'yes',
	);

	/**
	 * The general banner as resolver input. `design_id`: its designed `motored_banner` post (not validated here).
	 *
	 * @return array{enabled:bool,image_id:int,design_id:int,link:string,until:int,countdown:bool}
	 */
	public static function general(): array {
		$design = self::int( Options::get( self::OPTION_KEY, 'design_id', '' ) );
		$out    = array(
			'enabled'   => Options::is_enabled( self::OPTION_KEY, 'enabled' ),
			'image_id'  => self::int( Options::get( self::OPTION_KEY, 'image_id', '' ) ),
			'design_id' => $design,
			'link'      => self::str( Options::get( self::OPTION_KEY, 'link', '' ) ),
			'until'     => self::timestamp( self::str( Options::get( self::OPTION_KEY, 'until', '' ) ) ),
			'countdown' => Options::is_enabled( self::OPTION_KEY, 'countdown' ),
		);
		// A design carries its own end date and countdown (edited in the builder); image / link / until / countdown
		// of the option are the pre-design (legacy) values, moved into a design by BannerMigration.
		return $design > 0 ? array_merge( $out, self::design_settings( $design ) ) : $out;
	}

	/**
	 * End date and countdown of a designed banner (its post meta, edited in the theme's builder).
	 *
	 * @param int $design_id `motored_banner` post.
	 * @return array{until:int,countdown:bool}
	 */
	public static function design_settings( int $design_id ): array {
		$until = get_post_meta( $design_id, self::META_UNTIL, true );
		return array(
			'until'     => self::timestamp( is_string( $until ) ? $until : '' ),
			'countdown' => 'yes' === get_post_meta( $design_id, self::META_COUNTDOWN, true ),
		);
	}

	/**
	 * The product's own settings as resolver input. `design_id`: its designed `motored_banner` post (not validated).
	 *
	 * @param \WC_Product $product Product.
	 * @return array{mode:string,image_id:int,design_id:int,link:string,until:int,countdown:bool}
	 */
	public static function own( \WC_Product $product ): array {
		$raw    = $product->get_meta( self::META_KEY );
		$raw    = is_array( $raw ) ? $raw : array();
		$design = self::int( $raw['design_id'] ?? 0 );
		$out    = array(
			'mode'      => self::mode( $raw['mode'] ?? '' ),
			'image_id'  => self::int( $raw['image_id'] ?? 0 ),
			'design_id' => $design,
			'link'      => self::str( $raw['link'] ?? '' ),
			'until'     => self::timestamp( self::str( $raw['until'] ?? '' ) ),
			'countdown' => ! empty( $raw['countdown'] ),
		);
		// Same as general(): the design's own end date and countdown win over the legacy meta values.
		return $design > 0 && self::MODE_OWN === $out['mode'] ? array_merge( $out, self::design_settings( $design ) ) : $out;
	}

	/**
	 * A valid mode (default when unknown).
	 *
	 * @param mixed $value Raw value.
	 */
	public static function mode( $value ): string {
		return in_array( $value, array( self::MODE_DEFAULT, self::MODE_OWN, self::MODE_NONE ), true ) ? (string) $value : self::MODE_DEFAULT;
	}

	/**
	 * Local date (and time) in the site timezone to a Unix timestamp (0 when empty or invalid). Accepts the date
	 * input format "2026-12-01T23:59" and what a person types in a text field: "2026-12-01 23:59", "01/12/2026 23:59"
	 * (day first, as in Argentina) or a date alone, which ends at 23:59 of that day.
	 *
	 * @param string $local Local date and time.
	 */
	public static function timestamp( string $local ): int {
		$local = trim( (string) preg_replace( '/\s+/', ' ', str_replace( 'T', ' ', $local ) ) );
		if ( '' === $local ) {
			return 0;
		}
		// "!" zeroes the fields the format lacks (otherwise the current seconds leak into the end time). "d" / "m" take
		// one or two digits; an impossible date (31/02) or trailing text is a parse warning / error and is refused.
		$formats = array(
			'!Y-m-d H:i'   => false,
			'!Y-m-d H:i:s' => false,
			'!d/m/Y H:i'   => false,
			'!d-m-Y H:i'   => false,
			'!Y-m-d'       => true,
			'!d/m/Y'       => true,
			'!d-m-Y'       => true,
		);
		foreach ( $formats as $format => $date_only ) {
			$date   = \DateTimeImmutable::createFromFormat( $format, $local, wp_timezone() );
			$errors = \DateTimeImmutable::getLastErrors();
			$clean  = false === $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] );
			if ( $date instanceof \DateTimeImmutable && $clean ) {
				return ( $date_only ? $date->setTime( 23, 59 ) : $date )->getTimestamp();
			}
		}
		return 0;
	}

	/**
	 * Positive integer or 0.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function int( $value ): int {
		return is_scalar( $value ) ? max( 0, (int) $value ) : 0;
	}

	/**
	 * Trimmed string or ''.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function str( $value ): string {
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}
}
