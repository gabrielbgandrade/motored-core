<?php
/**
 * WooCommerce shipping hooks and zone/method reads (names read in WooCommerce 11.3 source, see docs/VERIFY.md #139).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Single place that knows the WooCommerce shipping hook names and zone/method internals used by Modules\Shipping.
 */
final class ShippingHooks {

	public const QUOTE_ACTION = 'motored_shipping_quote';
	public const ZONE_ACTION  = 'motored_shipping_zone';

	/** Fired by a theme where it renders a location trigger (`[data-motored-location-open]`), docs/THEME-CONTRACT.md. */
	public const LOCATION_TRIGGER = 'motored_location_trigger';

	/**
	 * Native methods that get the Motored fields (delivery time, benefit; flat rate also "free from").
	 *
	 * @var list<string>
	 */
	public const METHODS = array( 'flat_rate', 'free_shipping', 'local_pickup' );

	/**
	 * Adds fields to the settings modal of each native method instance (WooCommerce > Settings > Shipping > zone).
	 * Values are saved by WooCommerce itself in the instance option (`woocommerce_{method}_{instance}_settings`).
	 *
	 * @param callable $callback fn( array $fields, string $method_id ): array.
	 */
	public static function register_method_fields( callable $callback ): void {
		foreach ( self::METHODS as $method_id ) {
			add_filter(
				'woocommerce_shipping_instance_form_fields_' . $method_id,
				static fn( $fields ) => $callback( is_array( $fields ) ? $fields : array(), $method_id )
			);
		}
	}

	/**
	 * Filters the rates of each calculated package (cart, checkout).
	 *
	 * @param callable $callback fn( array $rates, array $package ): array.
	 */
	public static function register_package_rates( callable $callback ): void {
		add_filter( 'woocommerce_package_rates', $callback, 20, 2 );
	}

	/**
	 * Filters the fallback shipping method when the shopper has not explicitly chosen one yet.
	 *
	 * @param callable $callback Handler.
	 */
	public static function register_chosen_method( callable $callback ): void {
		add_filter( 'woocommerce_shipping_chosen_method', $callback, 10, 2 );
	}

	/**
	 * Filters the cart/checkout label of a rate (classic templates).
	 *
	 * @param callable $callback fn( string $label, \WC_Shipping_Rate $rate ): string.
	 */
	public static function register_rate_label( callable $callback ): void {
		add_filter( 'woocommerce_cart_shipping_method_full_label', $callback, 10, 2 );
	}

	/**
	 * Filters the classic cart/checkout text shown where the rates go when there are none (WooCommerce
	 * `cart/cart-shipping.php`: calculator off, address missing, no rates in the cart, no rates at checkout).
	 *
	 * @param callable $callback fn( string $html ): string.
	 */
	public static function register_no_rates_notice( callable $callback ): void {
		foreach ( array( 'woocommerce_shipping_not_enabled_on_cart_html', 'woocommerce_shipping_may_be_available_html', 'woocommerce_cart_no_shipping_available_html', 'woocommerce_no_shipping_available_html' ) as $hook ) {
			add_filter( $hook, $callback, 20 );
		}
	}

	/**
	 * Classic cart totals: free-shipping progress bar right under the summary heading (refreshed with cart totals).
	 *
	 * @param callable $callback Callback.
	 */
	public static function register_cart_progress( callable $callback ): void {
		add_action( 'woocommerce_before_cart_totals', $callback, 15 );
	}

	/**
	 * Mini-cart: free-shipping progress bar above the action buttons (only when non-empty; refreshed with fragments).
	 *
	 * @param callable $callback Callback.
	 */
	public static function register_mini_cart_progress( callable $callback ): void {
		add_action( 'woocommerce_widget_shopping_cart_before_buttons', $callback, 5 );
	}

	/**
	 * Classic checkout order review: discrete single-line free-shipping status after the shipping row.
	 *
	 * @param callable $callback Callback.
	 */
	public static function register_checkout_progress( callable $callback ): void {
		add_action( 'woocommerce_review_order_after_shipping', $callback, 10 );
	}

	/**
	 * Classic checkout: persistent polite live region rendered outside the refreshed order review fragment.
	 *
	 * @param callable $callback Callback.
	 */
	public static function register_checkout_live( callable $callback ): void {
		add_action( 'woocommerce_after_checkout_form', $callback, 20 );
	}

	/**
	 * Shipping postcode of the current customer, as WooCommerce will calculate it ('' when none was given).
	 * WooCommerce fills country and province from the shop base for new visitors, never the postcode.
	 */
	public static function customer_postcode(): string {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! is_object( $wc ) || ! $wc->customer instanceof \WC_Customer ) {
			return '';
		}
		return trim( (string) $wc->customer->get_shipping_postcode() );
	}

	/**
	 * Filters the cart shipping packages before rates are calculated.
	 *
	 * @param callable $callback fn( array $packages ): array.
	 */
	public static function register_packages( callable $callback ): void {
		add_filter( 'woocommerce_cart_shipping_packages', $callback, 20 );
	}

	/**
	 * Registers the public quote endpoint ("?wc-ajax=motored_shipping_quote").
	 *
	 * @param callable $handler Handler.
	 */
	public static function register_quote_endpoint( callable $handler ): void {
		add_action( 'wc_ajax_' . self::QUOTE_ACTION, $handler );
	}

	/**
	 * Registers the public zone endpoint ("?wc-ajax=motored_shipping_zone").
	 *
	 * @param callable $handler Handler.
	 */
	public static function register_zone_endpoint( callable $handler ): void {
		add_action( 'wc_ajax_' . self::ZONE_ACTION, $handler );
	}

	/**
	 * Theme location trigger (see LOCATION_TRIGGER).
	 *
	 * @param callable $callback Callback.
	 */
	public static function register_location_trigger( callable $callback ): void {
		add_action( self::LOCATION_TRIGGER, $callback );
	}

	/**
	 * Product cards: right above the price (WooCommerce prints it at 10) so price, installments and transfer stay grouped.
	 *
	 * @param callable $callback Callback.
	 */
	public static function register_loop_tag( callable $callback ): void {
		add_action( 'woocommerce_after_shop_loop_item_title', $callback, 9 );
	}

	/**
	 * URL of the quote endpoint.
	 */
	public static function quote_url(): string {
		return self::endpoint( self::QUOTE_ACTION );
	}

	/**
	 * URL of the zone endpoint.
	 */
	public static function zone_url(): string {
		return self::endpoint( self::ZONE_ACTION );
	}

	/**
	 * Whether the current request renders the cart page.
	 */
	public static function is_cart(): bool {
		return function_exists( 'is_cart' ) && is_cart();
	}

	/**
	 * Whether the current request renders the checkout (or an order-received page).
	 */
	public static function is_checkout(): bool {
		return function_exists( 'is_checkout' ) && is_checkout();
	}

	/**
	 * Shipping postcode explicitly calculated in the visitor's WooCommerce session ('' when none, default base or not Argentine).
	 */
	public static function session_postcode(): string {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if (
			! is_object( $wc )
			|| ! $wc->customer instanceof \WC_Customer
			|| ! $wc->customer->has_calculated_shipping()
			|| 'AR' !== $wc->customer->get_shipping_country()
		) {
			return '';
		}
		return (string) $wc->customer->get_shipping_postcode();
	}

	/**
	 * A wc-ajax endpoint URL.
	 *
	 * @param string $action Action.
	 */
	private static function endpoint( string $action ): string {
		return class_exists( \WC_AJAX::class )
			? (string) \WC_AJAX::get_endpoint( $action )
			: add_query_arg( 'wc-ajax', $action, home_url( '/' ) );
	}

	/**
	 * The zone WooCommerce picks for a destination (zone 0 = "Locations not covered by your other zones").
	 * Zone matching is cached by WooCommerce in the `shipping_zones` object cache group.
	 *
	 * @param array<string,mixed> $package Package with `destination`.
	 */
	public static function zone_for( array $package ): ?\WC_Shipping_Zone {
		if ( ! class_exists( \WC_Shipping_Zones::class ) ) {
			return null;
		}
		return \WC_Shipping_Zones::get_zone_matching_package( $package );
	}

	/**
	 * Enabled methods of a zone, in the zone's order.
	 *
	 * @param \WC_Shipping_Zone $zone Zone.
	 * @return list<\WC_Shipping_Method>
	 */
	public static function zone_methods( \WC_Shipping_Zone $zone ): array {
		return self::only_methods( $zone->get_shipping_methods( true, 'values' ) );
	}

	/**
	 * Raw saved settings of a method instance (empty array when unknown).
	 *
	 * @param \WC_Shipping_Method $method Method instance.
	 * @return array<string,mixed>
	 */
	public static function instance_settings( \WC_Shipping_Method $method ): array {
		$settings = $method->instance_settings;
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Saved settings of a method instance by its id (memoized per request; empty array when unknown).
	 *
	 * @param int $instance_id Instance id.
	 * @return array<string,mixed>
	 */
	public static function settings_by_instance( int $instance_id ): array {
		static $memo = array();
		if ( $instance_id <= 0 || ! class_exists( \WC_Shipping_Zones::class ) ) {
			return array();
		}
		if ( ! array_key_exists( $instance_id, $memo ) ) {
			$method               = \WC_Shipping_Zones::get_shipping_method( $instance_id );
			$memo[ $instance_id ] = $method instanceof \WC_Shipping_Method ? self::instance_settings( $method ) : array();
		}
		return $memo[ $instance_id ];
	}

	/**
	 * All zones with their methods for the admin summary (zone 0 last).
	 *
	 * @return list<array{id:int,name:string,locations:list<string>,methods:list<\WC_Shipping_Method>}>
	 */
	public static function all_zones(): array {
		if ( ! class_exists( \WC_Shipping_Zones::class ) ) {
			return array();
		}
		$out = array();
		foreach ( \WC_Shipping_Zones::get_zones( 'admin' ) as $raw ) {
			$out[] = self::describe( new \WC_Shipping_Zone( is_array( $raw ) && isset( $raw['id'] ) ? (int) $raw['id'] : 0 ) );
		}
		$out[] = self::describe( new \WC_Shipping_Zone( 0 ) );
		return $out;
	}

	/**
	 * Admin description of one zone.
	 *
	 * @param \WC_Shipping_Zone $zone Zone.
	 * @return array{id:int,name:string,locations:list<string>,methods:list<\WC_Shipping_Method>}
	 */
	private static function describe( \WC_Shipping_Zone $zone ): array {
		$locations = array();
		foreach ( (array) $zone->get_zone_locations() as $location ) {
			if ( is_object( $location ) && isset( $location->code ) && is_scalar( $location->code ) && '' !== (string) $location->code ) {
				$locations[] = (string) $location->code;
			}
		}
		return array(
			'id'        => (int) $zone->get_id(),
			'name'      => (string) $zone->get_zone_name(),
			'locations' => $locations,
			'methods'   => self::only_methods( $zone->get_shipping_methods( false, 'admin' ) ),
		);
	}

	/**
	 * Keeps only method objects.
	 *
	 * @param mixed $methods Raw list.
	 * @return list<\WC_Shipping_Method>
	 */
	private static function only_methods( $methods ): array {
		return array_values( array_filter( is_array( $methods ) ? $methods : array(), static fn( $m ): bool => $m instanceof \WC_Shipping_Method ) );
	}
}
