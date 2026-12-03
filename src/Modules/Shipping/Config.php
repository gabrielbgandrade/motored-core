<?php
/**
 * Shipping configuration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_shipping` (autoload=false). Zones, methods, costs and the per-method Motored fields are
 * NOT here: they live in WooCommerce's own shipping zones (WooCommerce > Settings > Shipping).
 */
final class Config {

	public const OPTION_KEY = 'shipping';

	/** Instance setting keys added to the native methods (saved by WooCommerce). */
	public const FIELD_ETA       = 'motored_eta';
	public const FIELD_BENEFIT   = 'motored_benefit';
	public const FIELD_FREE_FROM = 'motored_free_from';
	public const FIELD_DAYS      = 'motored_days';
	public const FIELD_CUTOFF    = 'motored_cutoff';

	/** Reverse geocoding used by "Use my location" (called by the browser, only on that click). */
	public const GEO_URL = 'https://nominatim.openstreetmap.org/reverse';

	public const DEFAULTS = array(
		'enabled'        => 'yes',
		'product_widget' => 'yes',
		'loop_tags'      => 'yes',
		'hide_paid'      => 'yes',
		'geolocate'      => 'yes',
		'perk'           => 'yes',
		'perk_url'       => '',
		'perk_label'     => '',
		'help_url'       => 'https://www.correoargentino.com.ar/formularios/cpa',
	);

	/**
	 * Whether the module is on.
	 */
	public static function enabled(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'enabled' );
	}

	/**
	 * Whether the product page shows the postcode box.
	 */
	public static function product_widget(): bool {
		return self::enabled() && Options::is_enabled( self::OPTION_KEY, 'product_widget' );
	}

	/**
	 * Whether product cards and the product price get the "Free shipping" tag once a postcode is known.
	 */
	public static function loop_tags(): bool {
		return self::enabled() && Options::is_enabled( self::OPTION_KEY, 'loop_tags' );
	}

	/**
	 * Whether paid flat rates hide when a delivery is already free.
	 */
	public static function hide_paid(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'hide_paid' );
	}

	/**
	 * Whether the location dialog offers "Use my location".
	 */
	public static function geolocate(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'geolocate' );
	}

	/**
	 * Whether the zone benefit shows as a floating notice.
	 */
	public static function perk(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'perk' );
	}

	/**
	 * Link of the floating benefit notice: a page id or a URL ('' = no link).
	 */
	public static function perk_url(): string {
		$url = Options::get( self::OPTION_KEY, 'perk_url', '' );
		if ( is_numeric( $url ) && (int) $url > 0 ) {
			$link = get_permalink( (int) $url );
			return is_string( $link ) ? $link : '';
		}
		return is_string( $url ) ? trim( $url ) : '';
	}

	/**
	 * Text of that link ('' = default text).
	 */
	public static function perk_label(): string {
		$label = Options::get( self::OPTION_KEY, 'perk_label', '' );
		return is_string( $label ) ? trim( $label ) : '';
	}

	/**
	 * "I don't know my postcode" link ('' hides it).
	 */
	public static function help_url(): string {
		$url = Options::get( self::OPTION_KEY, 'help_url', '' );
		return is_string( $url ) ? trim( $url ) : '';
	}
}
