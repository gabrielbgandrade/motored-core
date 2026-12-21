<?php
/**
 * Free-shipping thresholds and the options shown to the customer.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules (no WordPress calls) shared by the product-page quote and the cart/checkout rates.
 *
 * @phpstan-type ShipOption array{id:string,name:string,cost:float,free:bool,pickup:bool,eta:string,when:string,note:string,benefit:string,free_from:float}
 */
final class RateRules {

	/**
	 * Amount compared with "free from": the cart subtotal as WooCommerce's own free shipping reads it
	 * (displayed subtotal minus coupons), never negative.
	 *
	 * @param float $subtotal Displayed subtotal.
	 * @param float $discount Displayed discount.
	 */
	public static function amount( float $subtotal, float $discount ): float {
		return max( 0.0, $subtotal - $discount );
	}

	/**
	 * "Free from" amount saved on a method instance (0 = never free).
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 */
	public static function free_from( array $settings ): float {
		return self::money( $settings[ Config::FIELD_FREE_FROM ] ?? '' );
	}

	/**
	 * Delivery time text of a method instance.
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 */
	public static function eta( array $settings ): string {
		return self::text( $settings[ Config::FIELD_ETA ] ?? '' );
	}

	/**
	 * Benefit text of a method instance.
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 */
	public static function benefit( array $settings ): string {
		return self::text( $settings[ Config::FIELD_BENEFIT ] ?? '' );
	}

	/**
	 * Cost after the "free from" rule.
	 *
	 * @param float $cost      Method cost.
	 * @param float $free_from Threshold (0 = none).
	 * @param float $amount    Order amount.
	 */
	public static function cost( float $cost, float $free_from, float $amount ): float {
		return $free_from > 0 && $amount >= $free_from ? 0.0 : max( 0.0, $cost );
	}

	/**
	 * How WooCommerce's own "Free shipping" method behaves for an amount, including existing coupons.
	 *
	 * - requires nothing: always free.
	 * - "minimum amount" or "minimum amount OR coupon": free when the amount reaches it; below it the method is not
	 *   offered, but its minimum is the "free from" hint of the paid options.
	 * - needs a coupon ("coupon", "minimum AND coupon"): requires a valid free-shipping coupon.
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 * @param float               $amount   Order amount.
	 * @param bool                $coupon   Existing valid free-shipping coupon.
	 * @return array{offered:bool,threshold:float}
	 */
	public static function free_shipping( array $settings, float $amount, bool $coupon = false ): array {
		$requires = isset( $settings['requires'] ) && is_string( $settings['requires'] ) ? $settings['requires'] : '';
		$min      = self::money( $settings['min_amount'] ?? '' );
		if ( '' === $requires || ( $coupon && in_array( $requires, array( 'coupon', 'either' ), true ) ) ) {
			return array(
				'offered'   => true,
				'threshold' => 0.0,
			);
		}
		if ( in_array( $requires, array( 'min_amount', 'either' ), true ) || ( $coupon && 'both' === $requires ) ) {
			return array(
				'offered'   => $amount >= $min,
				'threshold' => $min,
			);
		}
		return array(
			'offered'   => false,
			'threshold' => 0.0,
		);
	}

	/**
	 * One option for the customer.
	 *
	 * @param string              $id        Rate id ("flat_rate:3").
	 * @param string              $method_id Method id.
	 * @param string              $name      Method title.
	 * @param float               $cost      Cost (after "free from").
	 * @param array<string,mixed> $settings  Instance settings.
	 * @param float               $free_from Threshold to show as a hint (0 = none).
	 * @return ShipOption
	 */
	public static function option( string $id, string $method_id, string $name, float $cost, array $settings, float $free_from ): array {
		$cost = max( 0.0, $cost );
		return array(
			'id'        => $id,
			'name'      => $name,
			'cost'      => $cost,
			'free'      => $cost <= 0.0,
			'pickup'    => 'local_pickup' === $method_id,
			'eta'       => self::eta( $settings ),
			'when'      => '',
			'note'      => '',
			'benefit'   => self::benefit( $settings ),
			'free_from' => $cost > 0.0 ? max( 0.0, $free_from ) : 0.0,
		);
	}

	/**
	 * Rate keys to drop when a delivery is already free: paid flat rates go away when a free flat rate or
	 * "Free shipping" is offered (pickup is never dropped).
	 *
	 * @param array<string,array{method:string,cost:float}> $rates Rate key => method id + cost.
	 * @return list<string>
	 */
	public static function paid_to_hide( array $rates ): array {
		$free_delivery = false;
		foreach ( $rates as $rate ) {
			if ( 'local_pickup' !== $rate['method'] && $rate['cost'] <= 0.0 && in_array( $rate['method'], array( 'free_shipping', 'flat_rate' ), true ) ) {
				$free_delivery = true;
				break;
			}
		}
		if ( ! $free_delivery ) {
			return array();
		}
		$drop = array();
		foreach ( $rates as $key => $rate ) {
			if ( 'flat_rate' === $rate['method'] && $rate['cost'] > 0.0 ) {
				$drop[] = (string) $key;
			}
		}
		return $drop;
	}

	/**
	 * Sorts options: free first, then by cost; pickup after deliveries at the same cost. Stable otherwise.
	 *
	 * @param array $options Options.
	 * @phpstan-param list<ShipOption> $options
	 * @return list<ShipOption>
	 */
	public static function sort( array $options ): array {
		$indexed = array();
		foreach ( $options as $i => $option ) {
			$indexed[] = array( $i, $option );
		}
		usort(
			$indexed,
			static function ( array $a, array $b ): int {
				return array( $a[1]['cost'], $a[1]['pickup'] ? 1 : 0, $a[0] ) <=> array( $b[1]['cost'], $b[1]['pickup'] ? 1 : 0, $b[0] );
			}
		);
		return array_map( static fn( array $pair ): array => $pair[1], $indexed );
	}

	/**
	 * Lowest "free from" among paid options (0 = none), for the summary hint.
	 *
	 * @param array $options Options.
	 * @phpstan-param list<ShipOption> $options
	 */
	public static function next_free_from( array $options ): float {
		$min = 0.0;
		foreach ( $options as $option ) {
			if ( $option['free_from'] > 0.0 && ( 0.0 === $min || $option['free_from'] < $min ) ) {
				$min = $option['free_from'];
			}
		}
		return $min;
	}

	/**
	 * Money from a settings value ("150000", "150.000", "150000,50"); 0 when empty or invalid.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function money( $value ): float {
		if ( is_int( $value ) || is_float( $value ) ) {
			return max( 0.0, (float) $value );
		}
		if ( ! is_string( $value ) ) {
			return 0.0;
		}
		$value = trim( $value );
		if ( 1 === preg_match( '/^\d{1,3}(\.\d{3})+(,\d+)?$/', $value ) ) {
			$value = str_replace( array( '.', ',' ), array( '', '.' ), $value );
		} else {
			$value = str_replace( ',', '.', $value );
		}
		return is_numeric( $value ) ? max( 0.0, (float) $value ) : 0.0;
	}

	/**
	 * Single-line text, trimmed and capped.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function text( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
		return function_exists( 'mb_substr' ) ? mb_substr( $value, 0, 120 ) : substr( $value, 0, 120 );
	}
}
