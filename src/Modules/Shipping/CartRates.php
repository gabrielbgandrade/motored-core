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
			$dest = is_array( $package ) && isset( $package['destination'] ) && is_array( $package['destination'] ) ? $package['destination'] : null;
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
		unset( $package );
		if ( ! is_array( $rates ) || array() === $rates || ! Config::enabled() ) {
			return $rates;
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
		$head = '' !== $price && 0 === strpos( $label, $escaped )
			? '<span class="motored-ship-rate__head"><span class="motored-ship-rate__name">' . $escaped . '</span> <span class="motored-ship-rate__price">' . $price . '</span></span>'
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
