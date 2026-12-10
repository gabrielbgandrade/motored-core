<?php
/**
 * Settings accessors for the Seo module (option motored_seo, autoload=false).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Strongly typed accessors for site-wide Motored SEO behavior.
 */
final class Config {

	public const OPTION_KEY = 'seo';

	/**
	 * Allowed title separators.
	 *
	 * @var list<string>
	 */
	public const SEPARATORS = array( '|', '–', '-', '·' );

	/**
	 * Option defaults.
	 *
	 * @var array<string,string>
	 */
	public const DEFAULTS = array(
		'enabled'                   => 'yes',
		'site_wide'                 => 'yes',
		'title_separator'           => '|',
		'home_title'                => '',
		'home_description'          => '',
		'noindex_paged'             => 'no',
		'noindex_search'            => 'yes',
		'noindex_author_date'       => 'yes',
		'og_enabled'                => 'yes',
		'schema_enabled'            => 'yes',
		'enhance_wc_product_schema' => 'yes',
		'default_og_image'          => '',
		'org_name'                  => '',
		'org_logo'                  => '',
		'org_phone'                 => '',
		'org_email'                 => '',
		'org_street'                => '',
		'org_city'                  => '',
		'org_region'                => '',
		'org_postcode'              => '',
		'org_country'               => 'AR',
		'org_lat'                   => '',
		'org_lng'                   => '',
		'org_hours'                 => '',
		'social_profiles'           => '',
		'robots_txt_enabled'        => 'yes',
		'disable_user_sitemap'      => 'yes',
		'product_tag_sitemap'       => 'no',
		'product_image_sitemap'     => 'yes',
		'head_cleanup'              => 'yes',
		'auto_product_redirects'    => 'yes',
		'merchant_feed_enabled'     => 'yes',
		'merchant_google_category'  => '913',
		'return_days'               => '10',
		'shipping_cost'             => '',
		'shipping_handling_days'    => '1',
		'shipping_transit_days'     => '5',
		'verify_google'             => '',
		'verify_bing'               => '',
		'verify_pinterest'          => '',
		'verify_meta'               => '',
		'indexnow_enabled'          => 'no',
		'indexnow_key'              => '',
		'llms_txt_enabled'          => 'yes',
	);

	/**
	 * Whether the Seo module is enabled.
	 */
	public static function enabled(): bool {
		return 'yes' === (string) Options::get( self::OPTION_KEY, 'enabled', 'yes' );
	}

	/**
	 * Whether full-site SEO (home, products, categories, brands, pages, blog) is enabled.
	 */
	public static function site_wide(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'site_wide', 'yes' );
	}

	/**
	 * Document title separator.
	 */
	public static function title_separator(): string {
		$sep = trim( (string) Options::get( self::OPTION_KEY, 'title_separator', '|' ) );
		return in_array( $sep, self::SEPARATORS, true ) ? $sep : '|';
	}

	/**
	 * Custom home page SEO title (empty = automatic).
	 */
	public static function home_title(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'home_title', '' ) );
	}

	/**
	 * Custom home page meta description (empty = site tagline).
	 */
	public static function home_description(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'home_description', '' ) );
	}

	/**
	 * Whether paginated archive pages (?paged=2+ / /page/2/) emit noindex, follow.
	 */
	public static function noindex_paged(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'noindex_paged', 'no' );
	}

	/**
	 * Whether WordPress search result pages emit noindex, follow.
	 */
	public static function noindex_search(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'noindex_search', 'yes' );
	}

	/**
	 * Whether thin author, date and attachment archives emit noindex, follow.
	 */
	public static function noindex_author_date(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'noindex_author_date', 'yes' );
	}

	/**
	 * Whether Open Graph and Twitter meta tags are emitted on managed pages.
	 */
	public static function og_enabled(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'og_enabled', 'yes' );
	}

	/**
	 * Whether JSON-LD structured data is emitted on managed pages.
	 */
	public static function schema_enabled(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'schema_enabled', 'yes' );
	}

	/**
	 * Whether WooCommerce's native Product JSON-LD is enriched with brand, condition and tire specs.
	 */
	public static function enhance_wc_product_schema(): bool {
		return self::schema_enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'enhance_wc_product_schema', 'yes' );
	}

	/**
	 * Fallback Open Graph image URL when a page does not supply its own image.
	 */
	public static function default_og_image(): string {
		return esc_url_raw( trim( (string) Options::get( self::OPTION_KEY, 'default_og_image', '' ) ) );
	}

	/**
	 * Business / organization display name for JSON-LD.
	 */
	public static function org_name(): string {
		$name = trim( (string) Options::get( self::OPTION_KEY, 'org_name', '' ) );
		if ( '' !== $name ) {
			return $name;
		}
		return function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'name' ) ) : '';
	}

	/**
	 * Short brand for document titles and copy ("Producto | Motored"): the organization name up to its first
	 * " - ", " – ", " | " or " · ", so a site named "Motored - Neumáticos para Motos" does not repeat its tagline in
	 * every title.
	 */
	public static function brand_name(): string {
		$name  = self::org_name();
		$parts = preg_split( '/\s+[-–|·]\s+/u', $name, 2 );
		$short = is_array( $parts ) ? trim( (string) $parts[0] ) : '';
		return '' !== $short ? $short : $name;
	}

	/**
	 * Organization logo URL for JSON-LD (option -> WP custom_logo -> theme contract filter -> site icon).
	 */
	public static function org_logo(): string {
		$url = esc_url_raw( trim( (string) Options::get( self::OPTION_KEY, 'org_logo', '' ) ) );
		if ( '' !== $url ) {
			return $url;
		}
		if ( function_exists( 'get_theme_mod' ) && function_exists( 'wp_get_attachment_image_url' ) ) {
			$logo_id = (int) get_theme_mod( 'custom_logo', 0 );
			if ( $logo_id > 0 ) {
				$img = wp_get_attachment_image_url( $logo_id, 'full' );
				if ( is_string( $img ) && '' !== $img ) {
					return $img;
				}
			}
		}
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Lets the active theme supply its logo URL when neither Motored SEO nor WP custom_logo defines one (contract 1.32).
			 *
			 * @param string $logo_url Default empty string.
			 */
			$filtered = apply_filters( 'motored_seo_org_logo', '' );
			if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
				$clean = esc_url_raw( trim( $filtered ) );
				if ( '' !== $clean ) {
					return $clean;
				}
			}
		}
		if ( function_exists( 'get_site_icon_url' ) ) {
			$icon = esc_url_raw( trim( (string) get_site_icon_url( 512 ) ) );
			if ( '' !== $icon ) {
				return $icon;
			}
		}
		return '';
	}

	/**
	 * Contact phone number for Organization / AutoPartsStore JSON-LD.
	 */
	public static function org_phone(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'org_phone', '' ) );
	}

	/**
	 * Public contact email for Organization JSON-LD.
	 */
	public static function org_email(): string {
		$email = trim( (string) Options::get( self::OPTION_KEY, 'org_email', '' ) );
		return '' !== $email && is_email( $email ) ? $email : '';
	}

	/**
	 * Street address for LocalBusiness / AutoPartsStore PostalAddress JSON-LD.
	 */
	public static function org_street(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'org_street', '' ) );
	}

	/**
	 * Business city for PostalAddress JSON-LD.
	 */
	public static function org_city(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'org_city', '' ) );
	}

	/**
	 * Business state/province for PostalAddress JSON-LD.
	 */
	public static function org_region(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'org_region', '' ) );
	}

	/**
	 * Postal code for LocalBusiness / AutoPartsStore PostalAddress JSON-LD.
	 */
	public static function org_postcode(): string {
		return trim( (string) Options::get( self::OPTION_KEY, 'org_postcode', '' ) );
	}

	/**
	 * Business ISO-2 country code (default AR).
	 */
	public static function org_country(): string {
		$country = strtoupper( trim( (string) Options::get( self::OPTION_KEY, 'org_country', 'AR' ) ) );
		return preg_match( '/^[A-Z]{2}$/', $country ) ? $country : 'AR';
	}

	/**
	 * Optional GeoCoordinates latitude ('' when empty or invalid).
	 */
	public static function org_lat(): string {
		$raw = trim( str_replace( ',', '.', (string) Options::get( self::OPTION_KEY, 'org_lat', '' ) ) );
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return '';
		}
		$val = (float) $raw;
		return $val >= -90.0 && $val <= 90.0 ? (string) $val : '';
	}

	/**
	 * Optional GeoCoordinates longitude ('' when empty or invalid).
	 */
	public static function org_lng(): string {
		$raw = trim( str_replace( ',', '.', (string) Options::get( self::OPTION_KEY, 'org_lng', '' ) ) );
		if ( '' === $raw || ! is_numeric( $raw ) ) {
			return '';
		}
		$val = (float) $raw;
		return $val >= -180.0 && $val <= 180.0 ? (string) $val : '';
	}

	/**
	 * Optional opening hours lines (e.g. "Mo-Fr 09:00-18:00").
	 *
	 * @return list<string>
	 */
	public static function org_hours(): array {
		$raw = trim( (string) Options::get( self::OPTION_KEY, 'org_hours', '' ) );
		if ( '' === $raw ) {
			return array();
		}
		$parts = preg_split( '/[\r\n;]+/', $raw );
		$out   = array();
		foreach ( is_array( $parts ) ? $parts : array() as $line ) {
			$clean = trim( $line );
			if ( '' !== $clean ) {
				$out[] = $clean;
			}
		}
		return $out;
	}

	/**
	 * Validated social profile URLs for Organization `sameAs`.
	 *
	 * @return list<string>
	 */
	public static function social_profiles(): array {
		$raw = (string) Options::get( self::OPTION_KEY, 'social_profiles', '' );
		if ( '' === trim( $raw ) ) {
			return array();
		}
		$urls  = array();
		$lines = preg_split( '/[\r\n,]+/', $raw );
		foreach ( is_array( $lines ) ? $lines : array() as $line ) {
			$clean = esc_url_raw( trim( $line ) );
			if ( '' !== $clean && preg_match( '#^https?://#i', $clean ) ) {
				$urls[ $clean ] = $clean;
			}
		}
		return array_values( $urls );
	}

	/**
	 * Whether virtual robots.txt blocks cart actions.
	 */
	public static function robots_txt_enabled(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'robots_txt_enabled', 'yes' );
	}

	/**
	 * Whether the WordPress users XML sitemap provider is removed (prevents username leak and bloat).
	 */
	public static function disable_user_sitemap(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'disable_user_sitemap', 'yes' );
	}

	/**
	 * Whether product_tag archives with >= 2 products are included in the XML sitemap.
	 */
	public static function product_tag_sitemap(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'product_tag_sitemap', 'no' );
	}

	/**
	 * Whether the product XML sitemap includes <image:image> entries for Google Images.
	 */
	public static function product_image_sitemap(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'product_image_sitemap', 'yes' );
	}

	/**
	 * Whether unnecessary <head> links (shortlink, generator, RSD, product comment feeds) are trimmed.
	 */
	public static function head_cleanup(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'head_cleanup', 'yes' );
	}

	/**
	 * Whether changing the slug of a published product/page/post automatically records a 301 redirect.
	 */
	public static function auto_product_redirects(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'auto_product_redirects', 'yes' );
	}

	/**
	 * Whether the native Google Merchant Center XML feed (`/feed/motored-merchant/`) is enabled.
	 */
	public static function merchant_feed_enabled(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'merchant_feed_enabled', 'yes' );
	}

	/**
	 * Google Product Taxonomy ID or path for the Merchant feed (default 913 = Motor Vehicle Tires).
	 */
	public static function merchant_google_category(): string {
		$val = trim( (string) Options::get( self::OPTION_KEY, 'merchant_google_category', '913' ) );
		return '' !== $val ? $val : '913';
	}

	/**
	 * Return window in days for `hasMerchantReturnPolicy` (default 10 for Argentina; 0 disables).
	 */
	public static function return_days(): int {
		$raw = Options::get( self::OPTION_KEY, 'return_days', '10' );
		$num = is_scalar( $raw ) ? (int) $raw : 10;
		return max( 0, min( 365, $num ) );
	}

	/**
	 * Flat/free shipping cost in store currency for `shippingDetails` and Merchant feed ('' = omit, '0' = free).
	 */
	public static function shipping_cost(): string {
		$raw = trim( str_replace( ',', '.', (string) Options::get( self::OPTION_KEY, 'shipping_cost', '' ) ) );
		if ( '' === $raw || ! is_numeric( $raw ) || (float) $raw < 0 ) {
			return '';
		}
		return (string) (float) $raw;
	}

	/**
	 * Max handling business days before shipment (`shippingDetails.deliveryTime`).
	 */
	public static function shipping_handling_days(): int {
		$raw = Options::get( self::OPTION_KEY, 'shipping_handling_days', '1' );
		return max( 0, min( 30, is_scalar( $raw ) ? (int) $raw : 1 ) );
	}

	/**
	 * Max transit business days for delivery (`shippingDetails.deliveryTime`).
	 */
	public static function shipping_transit_days(): int {
		$raw = Options::get( self::OPTION_KEY, 'shipping_transit_days', '5' );
		return max( 1, min( 60, is_scalar( $raw ) ? (int) $raw : 5 ) );
	}

	/**
	 * Webmaster verification tokens keyed by meta tag name (only non-empty values; extracts `content="..."` if full meta tag pasted).
	 *
	 * @return array<string,string>
	 */
	public static function verification_tags(): array {
		$map = array(
			'google-site-verification'     => 'verify_google',
			'msvalidate.01'                => 'verify_bing',
			'p:domain_verify'              => 'verify_pinterest',
			'facebook-domain-verification' => 'verify_meta',
		);
		$out = array();
		foreach ( $map as $meta => $key ) {
			$token = self::extract_verification_token( (string) Options::get( self::OPTION_KEY, $key, '' ) );
			if ( '' !== $token ) {
				$out[ $meta ] = $token;
			}
		}
		return $out;
	}

	/**
	 * Extracts the raw verification token from either a plain code or a pasted `<meta name="..." content="...">` tag.
	 *
	 * @param string $raw Stored setting value.
	 */
	private static function extract_verification_token( string $raw ): string {
		$val = trim( $raw );
		if ( '' === $val ) {
			return '';
		}
		if ( str_contains( $val, '<' ) || str_contains( $val, '>' ) ) {
			if ( 1 === preg_match( '/\bcontent\s*=\s*(["\'])(.*?)\1/i', $val, $m ) ) {
				$val = trim( $m[2] );
			} else {
				return '';
			}
		}
		$clean = (string) preg_replace( '/[\x00-\x1F\x7F<>"\']+/', '', $val );
		return trim( $clean );
	}

	/**
	 * Whether asynchronous IndexNow notifications (Action Scheduler) are enabled.
	 */
	public static function indexnow_enabled(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'indexnow_enabled', 'no' );
	}

	/**
	 * IndexNow verification key (prefers MOTORED_INDEXNOW_KEY constant, then stored option).
	 */
	public static function indexnow_key(): string {
		if ( defined( 'MOTORED_INDEXNOW_KEY' ) && is_string( MOTORED_INDEXNOW_KEY ) ) {
			$const = trim( MOTORED_INDEXNOW_KEY );
			if ( 1 === preg_match( '/^[a-zA-Z0-9-]{8,128}$/', $const ) ) {
				return $const;
			}
		}
		$saved = trim( (string) Options::get( self::OPTION_KEY, 'indexnow_key', '' ) );
		return 1 === preg_match( '/^[a-zA-Z0-9-]{8,128}$/', $saved ) ? $saved : '';
	}

	/**
	 * Whether dynamic Markdown /llms.txt is enabled for AI search crawlers.
	 */
	public static function llms_txt_enabled(): bool {
		return self::enabled() && 'yes' === (string) Options::get( self::OPTION_KEY, 'llms_txt_enabled', 'yes' );
	}
}
