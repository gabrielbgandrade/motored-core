<?php
/**
 * Cart and checkout: the same rules as the product page, applied to WooCommerce's own rates.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Integration\WooCommerce\ShippingHooks;

defined( 'ABSPATH' ) || exit;

/**
 * - A full CPA typed at checkout ("B1900ABC") matches the 4-digit zone ranges and fills an empty province.
 * - Flat rate with "Free from": costs 0 when the cart reaches it; paid flat rates hide when a delivery is free.
 * - The delivery time is saved on the order's shipping line (visible in the order, e-mails and My Account).
 * - The cart/checkout label: name + price (or "Free"), then the arrival pill, benefit and "free from" hint
 *   (`.motored-ship-rate*`).
 */
final class CartRates {

	/**
	 * Version of these rules, stored on each package (see packages()).
	 */
	public const RULES = '2';

	/**
	 * Keeps shipping unselected when multiple options exist until the shopper explicitly picks one.
	 *
	 * @param mixed $fallback Fallback rate id.
	 * @param mixed $rates    Available rates.
	 * @return mixed
	 */
	public function chosen_method( $fallback, $rates ) {
		if ( ! Config::enabled() || ! is_array( $rates ) || count( $rates ) <= 1 ) {
			return $fallback;
		}
		return '';
	}

	/**
	 * Normalizes Argentine destinations.
	 *
	 * @param mixed $packages Packages.
	 * @return mixed
	 */
	public function packages( $packages ) {
		if ( ! is_array( $packages ) || ! Config::enabled() ) {
			return $packages;
		}
		foreach ( $packages as $i => $package ) {
			if ( ! is_array( $package ) ) {
				continue;
			}
			// Part of WooCommerce's package hash: rates cached in a session under older rules are calculated again.
			$packages[ $i ]['motored_rules'] = self::RULES;

			$dest = isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : null;
			if ( null === $dest || 'AR' !== ( $dest['country'] ?? '' ) ) {
				continue;
			}
			$fixed = Postcode::for_destination( is_scalar( $dest['postcode'] ?? '' ) ? (string) ( $dest['postcode'] ?? '' ) : '', is_scalar( $dest['state'] ?? '' ) ? (string) ( $dest['state'] ?? '' ) : '' );

			$packages[ $i ]['destination']['postcode'] = $fixed['postcode'];
			$packages[ $i ]['destination']['state']    = $fixed['state'];
		}
		return $packages;
	}

	/**
	 * Applies "free from", hides paid duplicates and stores the delivery time on each rate.
	 *
	 * @param mixed $rates   Rates keyed by rate id.
	 * @param mixed $package Package.
	 * @return mixed
	 */
	public function rates( $rates, $package ) {
		if ( ! is_array( $rates ) || array() === $rates || ! Config::enabled() ) {
			return $rates;
		}
		// No postcode yet: WooCommerce would quote the shop's own province (its default customer location) and
		// offer methods that may not reach the customer. Nothing until the postcode is known; notice() asks for it.
		if ( '' === self::destination_postcode( $package ) ) {
			return array();
		}
		$amount = Quote::cart_amount();
		$kinds  = array();
		foreach ( $rates as $key => $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			$settings = ShippingHooks::settings_by_instance( (int) $rate->get_instance_id() );
			if ( 'flat_rate' === $rate->get_method_id() && (float) $rate->get_cost() > 0 && 0.0 === RateRules::cost( (float) $rate->get_cost(), RateRules::free_from( $settings ), $amount ) ) {
				$rate->set_cost( '0' );
				$rate->set_taxes( array() );
			}
			$eta = self::eta( $settings, 'local_pickup' === $rate->get_method_id() );
			if ( '' !== $eta ) {
				$rate->add_meta_data( __( 'Delivery', 'motored-core' ), $eta );
			}
			$kinds[ (string) $key ] = array(
				'method' => (string) $rate->get_method_id(),
				'cost'   => (float) $rate->get_cost(),
			);
		}
		if ( Config::hide_paid() ) {
			foreach ( RateRules::paid_to_hide( $kinds ) as $key ) {
				unset( $rates[ $key ] );
			}
		}
		return $rates;
	}

	/**
	 * Adds the Motored details to the rate label (classic cart and checkout).
	 *
	 * @param mixed $label Label HTML.
	 * @param mixed $rate  Rate.
	 * @return mixed
	 */
	public function label( $label, $rate ) {
		if ( ! is_string( $label ) || ! $rate instanceof \WC_Shipping_Rate || ! Config::enabled() ) {
			return $label;
		}
		$settings = ShippingHooks::settings_by_instance( (int) $rate->get_instance_id() );
		$method   = (string) $rate->get_method_id();
		$cost     = (float) $rate->get_cost();
		$name     = (string) $rate->get_label();
		$escaped  = esc_html( $name );
		// WooCommerce prints "Name: $5.000" (price with its tax note): keep its price, drop the colon.
		$price = 0 === strpos( $label, $escaped . ':' ) ? trim( substr( $label, strlen( $escaped ) + 1 ) ) : '';
		if ( '' === $price && $cost <= 0 ) {
			$price = '<span class="motored-ship-rate__free">' . esc_html__( 'Free', 'motored-core' ) . '</span>';
		}
		$is_pickup = PickupCheckout::is_pickup( array( (string) $rate->get_id() ) );
		$kind      = '<span class="motored-ship-rate__kind">' . esc_html( $is_pickup ? __( 'Store pickup', 'motored-core' ) : __( 'Home delivery', 'motored-core' ) ) . '</span>';
		$head_cls  = 'motored-ship-rate__head ' . ( $is_pickup ? 'motored-ship-rate__head--pickup' : 'motored-ship-rate__head--delivery' );
		$head      = '' !== $price && 0 === strpos( $label, $escaped )
			? '<span class="' . esc_attr( $head_cls ) . '"><span class="motored-ship-rate__title"><span class="motored-ship-rate__name">' . $escaped . '</span> ' . $kind . '</span> <span class="motored-ship-rate__price">' . $price . '</span></span>'
			: $label;

		$eta     = self::eta( $settings, 'local_pickup' === $method );
		$details = array();
		$benefit = RateRules::benefit( $settings );
		if ( '' !== $benefit ) {
			$details[] = '<span class="motored-ship-rate__benefit">' . esc_html( $benefit ) . '</span>';
		}
		$free_from = 'flat_rate' === $method ? RateRules::free_from( $settings ) : 0.0;
		if ( $cost > 0 && $free_from > 0 ) {
			/* translators: %s: order amount, e.g. "$150.000". */
			$details[] = '<span class="motored-ship-rate__hint">' . sprintf( esc_html__( 'Free on orders from %s', 'motored-core' ), wp_kses_post( wc_price( $free_from ) ) ) . '</span>';
		}
		if ( '' === $eta && array() === $details ) {
			return $head;
		}
		// Readable without CSS (no plugin stylesheet on checkout): "Envío Flex $5.000 Te llega mañana · Gratis desde …".
		return $head . ' <small class="motored-ship-rate">'
			. ( '' !== $eta ? '<span class="motored-ship-rate__eta">' . esc_html( $eta ) . '</span> ' : '' )
			. ( array() !== $details ? '<span class="motored-ship-rate__detail">' . implode( ' · ', $details ) . '</span>' : '' )
			. '</small>';
	}

	/**
	 * Where the rates go and there are none because the customer has no postcode yet: ask for it.
	 *
	 * @param mixed $html WooCommerce's text.
	 * @return mixed
	 */
	public function notice( $html ) {
		if ( ! Config::enabled() || '' !== ShippingHooks::customer_postcode() ) {
			return $html;
		}
		if ( ShippingHooks::is_cart() ) {
			// The cart has no address form: the theme places its postcode trigger next to this text.
			return '<span class="motored-ship-ask">' . esc_html__( 'Enter your postcode to see the shipping and pickup options.', 'motored-core' ) . '</span>';
		}
		// Checkout: the postcode is a field of WooCommerce's own form, whose change already recalculates the rates.
		// A label (no script) focuses that field and scrolls to it.
		return '<span class="motored-ship-ask"><label class="motored-ship-ask__field" for="billing_postcode">'
			. esc_html__( 'Enter your postcode', 'motored-core' ) . '</label> '
			. esc_html__( 'to see the shipping and pickup options.', 'motored-core' ) . '</span>';
	}

	/**
	 * Postcode of a package destination ('' when missing).
	 *
	 * @param mixed $package Package.
	 */
	private static function destination_postcode( $package ): string {
		$dest = is_array( $package ) && isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : array();
		return isset( $dest['postcode'] ) && is_scalar( $dest['postcode'] ) ? trim( (string) $dest['postcode'] ) : '';
	}

	/**
	 * Computed arrival ("Te llega mañana") when the method has "Delivery days", else its fixed delivery text.
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 * @param bool                $pickup   Local pickup.
	 */
	private static function eta( array $settings, bool $pickup ): string {
		$arrival = Arrival::for_settings( $settings, $pickup, current_datetime() );
		return null !== $arrival ? $arrival['text'] : RateRules::eta( $settings );
	}
}
