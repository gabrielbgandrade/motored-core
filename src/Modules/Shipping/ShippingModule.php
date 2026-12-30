<?php
/**
 * Shipping module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Contracts\Module;
use Motored\Core\Integration\WooCommerce\ProductPageHooks;
use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Shipping estimate on the native WooCommerce zones: the visitor's postcode (header trigger + dialog, remembered in
 * the browser), a postcode box on the product page (cost or "Free", arrival and benefit per method), "Free shipping"
 * tags on cards, a floating zone benefit, "free from" on flat rates, and the same details in cart and checkout.
 * No carrier API and no tables: one option plus five fields saved by WooCommerce on each method instance.
 */
final class ShippingModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return Config::OPTION_KEY;
	}

	/**
	 * Frontend (box, cart/checkout labels), wc-ajax (quote, checkout refresh), REST (Store API rates) and admin.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_frontend() || $context->is_ajax() || $context->is_rest() || $context->is_admin();
	}

	/**
	 * Registers hooks only (no I/O).
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$context = new Context();

		$rates = new CartRates();
		ShippingHooks::register_packages( array( $rates, 'packages' ) );
		ShippingHooks::register_package_rates( array( $rates, 'rates' ) );
		ShippingHooks::register_chosen_method( array( $rates, 'chosen_method' ) );
		ShippingHooks::register_rate_label( array( $rates, 'label' ) );
		ShippingHooks::register_no_rates_notice( array( $rates, 'notice' ) );

		if ( $context->is_frontend() || $context->is_ajax() ) {
			// Pickup orders: no street address; es_AR address labels (checkout page and its wc-ajax requests).
			( new PickupCheckout() )->register();

			$progress = new FreeShippingProgress();
			ShippingHooks::register_cart_progress( array( $progress, 'render_cart' ) );
			ShippingHooks::register_mini_cart_progress( array( $progress, 'render_mini' ) );
			ShippingHooks::register_checkout_progress( array( $progress, 'render_checkout_row' ) );
			ShippingHooks::register_checkout_live( array( $progress, 'render_checkout_live' ) );
		}
		if ( $context->is_frontend() ) {
			$widget = new ProductWidget();
			ProductPageHooks::register_after_add_to_cart( array( $widget, 'render' ) );
			add_shortcode( ProductWidget::SHORTCODE, array( $widget, 'shortcode' ) );

			$location = new Location();
			ShippingHooks::register_location_trigger( array( $location, 'trigger' ) );
			ShippingHooks::register_loop_tag( array( $location, 'loop_tag' ) );
			add_shortcode( Location::SHORTCODE, array( $location, 'shortcode' ) );
		}
		if ( $context->is_ajax() ) {
			// WooCommerce redraws the cart totals by wc-ajax (shipping method, quantities): a theme that checks
			// `shortcode_exists()` / fires the trigger there must keep its postcode link (markup only, no assets).
			$location = new Location();
			ShippingHooks::register_location_trigger( array( $location, 'trigger' ) );
			add_shortcode( Location::SHORTCODE, array( $location, 'shortcode' ) );

			$endpoint = new QuoteEndpoint();
			ShippingHooks::register_quote_endpoint( array( $endpoint, 'handle' ) );
			ShippingHooks::register_zone_endpoint( array( $endpoint, 'zone' ) );
		}
		if ( $context->is_admin() ) {
			( new ShippingAdmin() )->register();
		} elseif ( $context->is_rest() ) {
			// WooCommerce's shipping zones REST API reads and saves instance settings through the same fields.
			ShippingHooks::register_method_fields( array( new ShippingAdmin(), 'method_fields' ) );
		}
	}
}
