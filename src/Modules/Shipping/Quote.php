<?php
/**
 * Product-page shipping quote from the native WooCommerce zones.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Builds the real cart shipping state (when the cart has shippable items) and the projected options for adding
 * `$qty` units of a product at a postcode. It asks WooCommerce for the matching zone and lets each native method
 * price each package separately, then applies the Motored "free from" rule. Never subtracts products by ID, so
 * quantities, variations and kits stay exact. No external calls; nothing is stored here.
 *
 * @phpstan-import-type ShipOption from RateRules
 * @phpstan-type ShipCartState array{resolved:bool,amount:float,options:list<ShipOption>,free_from:float,cart_url:string}
 * @phpstan-type ShipProjected array{qty:int,amount:float,options:list<ShipOption>,free_from:float}
 * @phpstan-type ShipQuote array{postcode:string,state:string,state_label:string,zone:string,amount:float,options:list<ShipOption>,free_from:float,mode?:'cart'|'projected',qty?:int,cart?:ShipCartState|null,projected?:ShipProjected|null}
 */
final class Quote {

	/**
	 * Quote for a product at a destination.
	 *
	 * @param \WC_Product $product  Product (or the chosen variation).
	 * @param int         $qty      Quantity.
	 * @param string      $postcode 4-digit postcode.
	 * @param string      $state    WooCommerce state code ('' = unknown).
	 * @return ShipQuote
	 */
	public static function build( \WC_Product $product, int $qty, string $postcode, string $state ): array {
		$qty            = max( 1, min( 99, $qty ) );
		$product_amount = self::product_amount( $product, $qty );
		$cart           = function_exists( 'WC' ) && is_object( WC() ) ? WC()->cart : null;
		$has_cart       = $cart instanceof \WC_Cart && ! $cart->is_empty() && $cart->needs_shipping();

		if ( ! $has_cart ) {
			$proj_package = self::package( $product, $qty, $postcode, $state, $product_amount );
			$zone         = ShippingHooks::zone_for( $proj_package );
			$proj         = self::evaluate_package( $proj_package, $product_amount, $product_amount, null, $zone );
			$projected    = array(
				'qty'       => $qty,
				'amount'    => $product_amount,
				'options'   => $proj['options'],
				'free_from' => $proj['free_from'],
			);

			return array(
				'postcode'    => $postcode,
				'state'       => $state,
				'state_label' => self::state_label( $state ),
				'zone'        => null !== $zone ? (string) $zone->get_zone_name() : '',
				'amount'      => $product_amount,
				'options'     => $proj['options'],
				'free_from'   => $proj['free_from'],
				'mode'        => 'projected',
				'qty'         => $qty,
				'cart'        => null,
				'projected'   => $projected,
			);
		}

		$cart_amount   = self::cart_amount();
		$cart_subtotal = (float) $cart->get_displayed_subtotal();
		$cart_url      = function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : '';
		$packages      = $cart->get_shipping_packages();
		$zone_name     = '';
		$single_pkg    = 1 === count( $packages ) && isset( $packages[0] ) && is_array( $packages[0] );

		if ( $single_pkg ) {
			$real_package                = $packages[0];
			$real_package['destination'] = self::destination( $postcode, $state );
			$real_zone                   = ShippingHooks::zone_for( $real_package );
			$zone_name                   = null !== $real_zone ? (string) $real_zone->get_zone_name() : '';
			$real                        = self::evaluate_package( $real_package, $cart_amount, $cart_subtotal, $cart, $real_zone );
			$cart_state                  = array(
				'resolved'  => $real['resolved'],
				'amount'    => $cart_amount,
				'options'   => $real['resolved'] ? $real['options'] : array(),
				'free_from' => $real['resolved'] ? $real['free_from'] : 0.0,
				'cart_url'  => $cart_url,
			);
		} else {
			$cart_state = array(
				'resolved'  => false,
				'amount'    => $cart_amount,
				'options'   => array(),
				'free_from' => 0.0,
				'cart_url'  => $cart_url,
			);
		}

		$projected = null;
		if ( count( $packages ) <= 1 ) {
			$proj_amount   = $product_amount + $cart_amount;
			$proj_subtotal = $product_amount + $cart_subtotal;
			$proj_package  = self::package( $product, $qty, $postcode, $state, $proj_amount );
			$proj_zone     = ShippingHooks::zone_for( $proj_package );
			if ( '' === $zone_name && null !== $proj_zone ) {
				$zone_name = (string) $proj_zone->get_zone_name();
			}
			$proj = self::evaluate_package( $proj_package, $proj_amount, $proj_subtotal, $cart, $proj_zone );
			if ( $proj['resolved'] ) {
				$projected = array(
					'qty'       => $qty,
					'amount'    => $proj_amount,
					'options'   => $proj['options'],
					'free_from' => $proj['free_from'],
				);
			}
		}

		// Top-level fields strictly reflect the real cart state when the cart has shippable items.
		return array(
			'postcode'    => $postcode,
			'state'       => $state,
			'state_label' => self::state_label( $state ),
			'zone'        => $zone_name,
			'amount'      => $cart_state['amount'],
			'options'     => $cart_state['options'],
			'free_from'   => $cart_state['free_from'],
			'mode'        => 'cart',
			'qty'         => $qty,
			'cart'        => $cart_state,
			'projected'   => $projected,
		);
	}

	/**
	 * Evaluates all enabled methods of a zone against one package.
	 *
	 * @param array<string,mixed>    $package                   Shipping package.
	 * @param float                  $amount                    Subtotal after discounts (matching CartRates).
	 * @param float                  $subtotal_before_discounts Displayed subtotal before discounts (for ignore_discounts).
	 * @param \WC_Cart|null          $cart                      Current cart, when available.
	 * @param \WC_Shipping_Zone|null $zone                      Resolved shipping zone.
	 * @return array{resolved:bool,options:list<ShipOption>,free_from:float}
	 */
	private static function evaluate_package(
		array $package,
		float $amount,
		float $subtotal_before_discounts,
		?\WC_Cart $cart,
		?\WC_Shipping_Zone $zone
	): array {
		$methods = null !== $zone ? ShippingHooks::zone_methods( $zone ) : array();

		// "Free shipping" below its minimum is not offered, but its minimum is the hint of the paid options.
		$fs_threshold = 0.0;
		$available    = array();
		$coupon       = false;
		if ( $cart instanceof \WC_Cart && ! empty( $package['applied_coupons'] ) ) {
			foreach ( $cart->get_coupons() as $discount ) {
				if ( $discount->get_free_shipping() && $discount->is_valid() ) {
					$coupon = true;
					break;
				}
			}
		}
		foreach ( $methods as $method ) {
			if ( 'free_shipping' === $method->id ) {
				$settings                                = ShippingHooks::instance_settings( $method );
				$total                                   = 'yes' === ( $settings['ignore_discounts'] ?? '' ) ? $subtotal_before_discounts : $amount;
				$fs                                      = RateRules::free_shipping( $settings, round( $total, wc_get_price_decimals() ), $coupon );
				$available[ $method->get_instance_id() ] = $fs['offered'];
				if ( ! $fs['offered'] && $fs['threshold'] > 0 && ( 0.0 === $fs_threshold || $fs['threshold'] < $fs_threshold ) ) {
					$fs_threshold = $fs['threshold'];
				}
			}
		}

		$options  = array();
		$kinds    = array();
		$resolved = true;
		foreach ( $methods as $method ) {
			if ( 'free_shipping' === $method->id && empty( $available[ $method->get_instance_id() ] ) ) {
				continue;
			}
			$method_res = self::method_options( $method, $package, $amount, $fs_threshold );
			if ( ! $method_res['ok'] ) {
				$resolved = false;
			}
			foreach ( $method_res['options'] as $option ) {
				$options[ $option['id'] ] = $option;
				$kinds[ $option['id'] ]   = array(
					'method' => (string) $method->id,
					'cost'   => $option['cost'],
				);
			}
		}
		if ( Config::hide_paid() ) {
			foreach ( RateRules::paid_to_hide( $kinds ) as $key ) {
				unset( $options[ $key ] );
			}
		}
		$options = RateRules::sort( array_values( $options ) );

		return array(
			'resolved'  => $resolved,
			'options'   => $options,
			'free_from' => RateRules::next_free_from( $options ),
		);
	}

	/**
	 * Options produced by one method instance.
	 *
	 * @param \WC_Shipping_Method $method       Method.
	 * @param array<string,mixed> $package      Package.
	 * @param float               $amount       Order amount.
	 * @param float               $fs_threshold Minimum of a "Free shipping" method of the zone (0 = none).
	 * @return array{ok:bool,options:list<ShipOption>}
	 */
	private static function method_options( \WC_Shipping_Method $method, array $package, float $amount, float $fs_threshold ): array {
		$settings = ShippingHooks::instance_settings( $method );
		$rate_id  = $method->id . ':' . $method->get_instance_id();
		if ( 'free_shipping' === $method->id ) {
			return array(
				'ok'      => true,
				'options' => array( self::with_arrival( RateRules::option( $rate_id, 'free_shipping', (string) $method->get_title(), 0.0, $settings, 0.0 ), $settings ) ),
			);
		}
		try {
			$rates = $method->get_rates_for_package( $package );
		} catch ( \Throwable $e ) {
			Logger::warning( 'Shipping quote: a method could not price the package.', array( 'method' => $rate_id ) );
			return array(
				'ok'      => false,
				'options' => array(),
			);
		}
		$own_free = 'flat_rate' === $method->id ? RateRules::free_from( $settings ) : 0.0;
		$hint     = $own_free > 0 ? $own_free : ( 'local_pickup' === $method->id ? 0.0 : $fs_threshold );
		$out      = array();
		foreach ( is_array( $rates ) ? $rates : array() as $key => $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			$cost  = (float) $rate->get_cost() + ( self::incl_tax() ? (float) array_sum( (array) $rate->get_taxes() ) : 0.0 );
			$cost  = RateRules::cost( $cost, $own_free, $amount );
			$out[] = self::with_arrival( RateRules::option( (string) $key, (string) $method->id, (string) $rate->get_label(), $cost, $settings, $hint ), $settings );
		}
		return array(
			'ok'      => true,
			'options' => $out,
		);
	}

	/**
	 * Replaces the fixed delivery text with the computed arrival when the method has "Delivery days".
	 *
	 * @param array               $option   Option.
	 * @param array<string,mixed> $settings Instance settings.
	 * @phpstan-param ShipOption $option
	 * @return ShipOption
	 */
	private static function with_arrival( array $option, array $settings ): array {
		$arrival = Arrival::for_settings( $settings, $option['pickup'], current_datetime() );
		if ( null !== $arrival ) {
			$option['eta']  = $arrival['text'];
			$option['when'] = $arrival['when'];
			$option['note'] = $arrival['note'];
		}
		return $option;
	}

	/**
	 * Normalized Argentine destination for package queries.
	 *
	 * @param string $postcode Postcode.
	 * @param string $state    State code.
	 * @return array<string,string>
	 */
	private static function destination( string $postcode, string $state ): array {
		return array(
			'country'   => 'AR',
			'state'     => $state,
			'postcode'  => $postcode,
			'city'      => '',
			'address'   => '',
			'address_1' => '',
			'address_2' => '',
		);
	}

	/**
	 * Build a projected quote package without mutating the real cart.
	 *
	 * @param \WC_Product $product  Product.
	 * @param int         $qty      Quantity.
	 * @param string      $postcode Postcode.
	 * @param string      $state    State.
	 * @param float       $amount   Order amount.
	 * @return array<string,mixed>
	 */
	private static function package( \WC_Product $product, int $qty, string $postcode, string $state, float $amount ): array {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? WC()->cart : null;
		$has  = $cart instanceof \WC_Cart && ! $cart->is_empty() && $cart->needs_shipping();
		$base = $has ? ( $cart->get_shipping_packages()[0] ?? array() ) : array();
		$line = (float) wc_get_price_excluding_tax( $product, array( 'qty' => $qty ) );
		$is_v = $product instanceof \WC_Product_Variation;
		return array(
			'contents'        => array(
				'motored_quote' => array(
					'key'               => 'motored_quote',
					'product_id'        => $is_v ? $product->get_parent_id() : $product->get_id(),
					'variation_id'      => $is_v ? $product->get_id() : 0,
					'variation'         => array(),
					'quantity'          => $qty,
					'data'              => $product,
					'line_total'        => $line,
					'line_tax'          => 0,
					'line_subtotal'     => $line,
					'line_subtotal_tax' => 0,
				),
			) + ( is_array( $base ) && isset( $base['contents'] ) && is_array( $base['contents'] ) ? $base['contents'] : array() ),
			'contents_cost'   => $line + ( is_array( $base ) ? (float) ( $base['contents_cost'] ?? 0 ) : 0.0 ),
			'applied_coupons' => is_array( $base ) && isset( $base['applied_coupons'] ) && is_array( $base['applied_coupons'] ) ? $base['applied_coupons'] : array(),
			'user'            => array( 'ID' => get_current_user_id() ),
			'destination'     => self::destination( $postcode, $state ),
			'cart_subtotal'   => $amount,
		);
	}

	/**
	 * Displayed price of the product times the quantity.
	 *
	 * @param \WC_Product $product Product.
	 * @param int         $qty     Quantity.
	 */
	private static function product_amount( \WC_Product $product, int $qty ): float {
		return (float) wc_get_price_to_display(
			$product,
			array(
				'qty'             => $qty,
				'display_context' => 'cart',
			)
		);
	}

	/**
	 * What is already in the cart, as free shipping reads it (0 without a cart).
	 */
	public static function cart_amount(): float {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? WC()->cart : null;
		if ( ! $cart instanceof \WC_Cart ) {
			return 0.0;
		}
		$discount = (float) $cart->get_discount_total() + ( $cart->display_prices_including_tax() ? (float) $cart->get_discount_tax() : 0.0 );
		return RateRules::amount( (float) $cart->get_displayed_subtotal(), $discount );
	}

	/**
	 * Whether prices are shown with taxes.
	 */
	private static function incl_tax(): bool {
		$cart = function_exists( 'WC' ) && is_object( WC() ) ? WC()->cart : null;
		return $cart instanceof \WC_Cart ? $cart->display_prices_including_tax() : 'incl' === get_option( 'woocommerce_tax_display_shop' );
	}

	/**
	 * Province name ("Buenos Aires").
	 *
	 * @param string $state State code.
	 */
	public static function state_label( string $state ): string {
		if ( '' === $state || ! function_exists( 'WC' ) || ! is_object( WC() ) || ! is_object( WC()->countries ) ) {
			return '';
		}
		$states = WC()->countries->get_states( 'AR' );
		return is_array( $states ) && isset( $states[ $state ] ) ? html_entity_decode( (string) $states[ $state ], ENT_QUOTES, 'UTF-8' ) : '';
	}

	/**
	 * Argentine provinces for the select (code => name).
	 *
	 * @return array<string,string>
	 */
	public static function states(): array {
		if ( ! function_exists( 'WC' ) || ! is_object( WC() ) || ! is_object( WC()->countries ) ) {
			return array();
		}
		$states = WC()->countries->get_states( 'AR' );
		$out    = array();
		foreach ( is_array( $states ) ? $states : array() as $code => $name ) {
			$out[ (string) $code ] = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
		}
		return $out;
	}
}
