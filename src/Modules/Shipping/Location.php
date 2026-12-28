<?php
/**
 * Storefront location: the "Enviar a CP …" trigger, its dialog, the "Free shipping" tags and the floating benefit.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

/**
 * The customer's postcode lives in their browser (localStorage, like Mi Garage) and in their WooCommerce session
 * (so cart and checkout start with it). Pages stay cache-safe: everything that depends on the postcode is hidden
 * markup that `shipping.js` fills. Assets load only where a trigger, a tag or the product box is printed, never on
 * checkout (performance budget).
 */
final class Location {

	public const SHORTCODE     = 'motored_ubicacion';
	public const STYLE_HANDLE  = 'motored-shipping';
	public const SCRIPT_HANDLE = 'motored-shipping';

	/**
	 * Whether the assets and the footer dialog are queued.
	 *
	 * @var bool
	 */
	private static bool $queued = false;

	/**
	 * `do_action( 'motored_location_trigger' )`: a theme renders its own `[data-motored-location-open]` link.
	 */
	public function trigger(): void {
		self::enqueue();
	}

	/**
	 * `[motored_ubicacion]` (optional `layout="inline|bar"`): a ready-made trigger for any theme.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode( $atts ): string {
		if ( ! Config::enabled() || ShippingHooks::is_checkout() ) {
			return '';
		}
		$atts   = shortcode_atts( array( 'layout' => 'inline' ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$layout = in_array( $atts['layout'], array( 'inline', 'bar' ), true ) ? $atts['layout'] : 'inline';
		self::enqueue();
		$empty = __( 'Enter your postcode', 'motored-core' );
		return '<button type="button" class="motored-loc motored-loc--' . esc_attr( $layout ) . '" data-motored-location data-motored-location-open>'
			. '<span class="motored-loc__icon" aria-hidden="true">' . self::pin() . '</span>'
			. '<span class="motored-loc__text"><span class="motored-loc__lead">' . esc_html__( 'Ship to', 'motored-core' ) . '</span> '
			. '<span class="motored-loc__value" data-motored-location-label data-empty="' . esc_attr( $empty ) . '">' . esc_html( $empty ) . '</span></span>'
			. '</button>';
	}

	/**
	 * Card tag (above the price in the loop, priority 9).
	 */
	public function loop_tag(): void {
		$this->tag( 'loop' );
	}

	/**
	 * Hidden "Free shipping · Arrives tomorrow" slot; shipping.js shows it when the price reaches a free delivery.
	 *
	 * @param string $where loop (product cards; the product page shows the shipping button instead).
	 */
	private function tag( string $where ): void {
		if ( ! Config::loop_tags() ) {
			return;
		}
		$product = $GLOBALS['product'] ?? null;
		if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() || ! $product->is_in_stock() ) {
			return;
		}
		$price = (float) wc_get_price_to_display( $product );
		if ( $price <= 0 ) {
			return;
		}
		self::enqueue();
		echo '<p class="motored-ship-tag motored-ship-tag--' . esc_attr( $where ) . '" data-motored-ship-tag data-price="' . esc_attr( (string) round( $price, 2 ) ) . '" hidden></p>';
	}

	/**
	 * CSS + one deferred script + the footer dialog, once per request, never on checkout.
	 */
	public static function enqueue(): void {
		// AJAX fragments (cart totals redrawn by wc-ajax) only print markup: the page already has the assets and dialog.
		if ( self::$queued || ! Config::enabled() || ShippingHooks::is_checkout() || wp_doing_ajax() ) {
			return;
		}
		self::$queued = true;
		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/shipping.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/shipping.css' ) );
		\Motored\Core\Support\StorefrontAssets::inline_when_small( self::STYLE_HANDLE, 'assets/css/shipping.css' );
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MOTORED_CORE_URL . 'assets/js/shipping.js',
			array(),
			\Motored\Core\Support\Assets::version( 'assets/js/shipping.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.motoredShipCfg=' . wp_json_encode( self::config() ) . ';', 'before' );
		add_action( 'wp_footer', array( self::class, 'footer' ), 15 );
	}

	/**
	 * Script settings. Page-cache safe: nothing about the visitor, except on the (never cached) cart page.
	 *
	 * @return array<string,mixed>
	 */
	private static function config(): array {
		$cart = ShippingHooks::is_cart();
		return array(
			'quote'   => ShippingHooks::quote_url(),
			'zone'    => ShippingHooks::zone_url(),
			'geo'     => Config::geolocate() ? Config::GEO_URL : '',
			'cart'    => $cart,
			'session' => $cart ? ShippingHooks::session_postcode() : null,
			'perk'    => ! $cart && Config::perk(),
			'money'   => array(
				'symbol'   => html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ),
				'pos'      => (string) get_option( 'woocommerce_currency_pos', 'left' ),
				'decimals' => wc_get_price_decimals(),
				'dec'      => wc_get_price_decimal_separator(),
				'thou'     => wc_get_price_thousand_separator(),
			),
			'i18n'    => array(
				'loading'  => __( 'Loading...', 'motored-core' ),
				'choose'   => __( 'Choose a product option to calculate shipping.', 'motored-core' ),
				'error'    => __( 'We could not calculate shipping right now. Try again in a moment.', 'motored-core' ),
				'invalid'  => __( 'Enter a valid postcode: 4 numbers, e.g. 1425.', 'motored-core' ),
				/* translators: %s: postcode. */
				'where'    => __( 'CP %s', 'motored-core' ),
				'free'     => __( 'Free shipping', 'motored-core' ),
				/* translators: %s: order amount, e.g. "$150.000". */
				'freeFrom' => __( 'Free shipping on orders from %s', 'motored-core' ),
				'paid'     => __( 'Home delivery', 'motored-core' ),
				'none'     => __( 'We do not ship to this postcode yet, but you can pick it up at our shop.', 'motored-core' ),
				'noZone'   => __( 'We do not ship to this postcode yet. Write to us and we will find a way.', 'motored-core' ),
				'geoNo'    => __( 'We could not find your location. Type your postcode.', 'motored-core' ),
				'geoWait'  => __( 'Finding your location…', 'motored-core' ),
				'title'    => __( 'Where do you want to get your order?', 'motored-core' ),
				'shipping' => __( 'Shipping and pickup', 'motored-core' ),
				'done'     => __( 'Done', 'motored-core' ),
				'more'     => __( 'Continue shopping', 'motored-core' ),
			),
		);
	}

	/**
	 * Location dialog + floating benefit (empty shells filled by shipping.js).
	 */
	public static function footer(): void {
		$help = Config::help_url();
		$link = Config::perk_url();
		$html = '<dialog class="motored-loc-dialog" id="motored-loc-dialog" aria-labelledby="motored-loc-title">'
			. '<form method="dialog" class="motored-loc-dialog__dismiss"><button class="motored-loc-dialog__x" aria-label="' . esc_attr__( 'Close', 'motored-core' ) . '">' . StorefrontAssets::CLOSE_ICON . '</button></form>'
			. '<p class="motored-loc-dialog__title" id="motored-loc-title">' . esc_html__( 'Where do you want to get your order?', 'motored-core' ) . '</p>'
			. '<div class="motored-loc-dialog__ask">'
			. '<p class="motored-loc-dialog__lead">' . esc_html__( 'See shipping costs, delivery times and the benefits of your area.', 'motored-core' ) . '</p>'
			. '<form class="motored-loc-dialog__form" novalidate>'
			. '<label class="motored-loc-dialog__label" for="motored-loc-pc">' . esc_html__( 'Postcode', 'motored-core' ) . '</label>'
			. '<span class="motored-loc-dialog__row"><input class="motored-loc-dialog__postcode" id="motored-loc-pc" type="text" name="postcode" inputmode="numeric" autocomplete="postal-code" maxlength="10" placeholder="' . esc_attr__( 'E.g. 1425', 'motored-core' ) . '" required />'
			. '<button type="submit" class="motored-loc-dialog__submit">' . esc_html__( 'Use', 'motored-core' ) . '</button></span>'
			. '<p class="motored-loc-dialog__error" role="alert" hidden></p>'
			. '</form>'
			. ( Config::geolocate()
				? '<button type="button" class="motored-loc-dialog__geo" data-motored-location-geo><span class="motored-loc-dialog__geo-icon" aria-hidden="true">' . self::crosshair() . '</span><span class="motored-loc-dialog__geo-text">' . esc_html__( 'Use my current location', 'motored-core' ) . '</span></button>'
				: '' )
			. ( '' !== $help ? '<a class="motored-loc-dialog__help" href="' . esc_url( $help ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'I don\'t know my postcode', 'motored-core' ) . '</a>' : '' )
			. '</div>'
			. '<div class="motored-loc-dialog__result" aria-live="polite" hidden></div>'
			. '<div class="motored-loc-dialog__quote" aria-live="polite" hidden></div>'
			. '<p class="motored-loc-dialog__actions" hidden><button type="button" class="motored-loc-dialog__done" data-motored-location-done>' . esc_html__( 'Continue shopping', 'motored-core' ) . '</button>'
			. '<button type="button" class="motored-loc-dialog__clear" data-motored-location-clear>' . esc_html__( 'Remove postcode', 'motored-core' ) . '</button></p>'
			. '</dialog>';
		if ( Config::perk() && ! ShippingHooks::is_cart() ) {
			$label = Config::perk_label();
			$html .= '<div class="motored-ship-perk" data-motored-ship-perk role="status" hidden>'
				. '<span class="motored-ship-perk__icon" aria-hidden="true">' . self::gift() . '</span>'
				. '<p class="motored-ship-perk__text"><span class="motored-ship-perk__title">' . esc_html__( 'Benefit in your area', 'motored-core' ) . '</span>'
				. '<span class="motored-ship-perk__body" data-motored-perk-text></span>'
				. ( '' !== $link ? '<a class="motored-ship-perk__link" href="' . esc_url( $link ) . '">' . esc_html( '' !== $label ? $label : __( 'See how to get there', 'motored-core' ) ) . '</a>' : '' )
				. '</p>'
				. '<button type="button" class="motored-ship-perk__close" aria-label="' . esc_attr__( 'Close', 'motored-core' ) . '">' . StorefrontAssets::CLOSE_ICON . '</button>'
				. '</div>';
		}
		$html .= '<div class="motored-ship-progress__live" data-motored-ship-progress-live role="status" aria-live="polite" aria-atomic="true"></div>';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Every value escaped above; SVG icons are static.
		echo $html;
	}

	/**
	 * Map pin, outline, currentColor.
	 */
	private static function pin(): string {
		return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/></svg>';
	}

	/**
	 * Crosshair (current location), outline, currentColor.
	 */
	private static function crosshair(): string {
		return '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" focusable="false"><circle cx="12" cy="12" r="7"/><circle cx="12" cy="12" r="2.5"/><path d="M12 2v3M12 19v3M2 12h3M19 12h3"/></svg>';
	}

	/**
	 * Gift, outline, currentColor.
	 */
	private static function gift(): string {
		return '<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M4 11h16v10H4zM3 7h18v4H3zM12 7v14M12 7S10.5 3 8 3.5 7 7 12 7zM12 7s1.5-4 4-3.5S17 7 12 7z"/></svg>';
	}
}
