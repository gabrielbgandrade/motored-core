<?php
/**
 * What a postcode gets, without a product: free-shipping thresholds, arrival and benefits of its zone.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Feeds the location dialog, the "Free shipping" tags of product cards and the floating benefit. It reads the
 * method settings of the matching native zone (no rates are calculated: card prices decide "free" in the browser
 * with `from`). Shipping classes and cost formulas are not looked at; the product box and checkout are exact.
 *
 * @phpstan-type ZoneDelivery array{name:string,from:float,text:string,when:string,offset:int}
 * @phpstan-type ZonePickup array{name:string,text:string,when:string,benefit:string}
 * @phpstan-type ZoneData array{postcode:string,state:string,place:string,zone:string,deliveries:list<ZoneDelivery>,pickup:ZonePickup|null,perk:string,expires:int}
 */
final class ZoneSummary {

	/**
	 * Summary for a parsed postcode.
	 *
	 * @param string $postcode 4-digit postcode.
	 * @param string $state    State code ('' = unknown).
	 * @return ZoneData
	 */
	public static function build( string $postcode, string $state ): array {
		$now        = current_datetime();
		$expires    = $now->getTimestamp() + 6 * HOUR_IN_SECONDS;
		$zone       = ShippingHooks::zone_for(
			array(
				'destination' => array(
					'country'  => 'AR',
					'state'    => $state,
					'postcode' => $postcode,
				),
			)
		);
		$deliveries = array();
		$pickup     = null;
		$perk       = '';
		foreach ( null !== $zone ? ShippingHooks::zone_methods( $zone ) : array() as $method ) {
			$settings = ShippingHooks::instance_settings( $method );
			$is_pick  = 'local_pickup' === $method->id;
			$arrival  = Arrival::for_settings( $settings, $is_pick, $now );
			$text     = null !== $arrival ? $arrival['text'] : RateRules::eta( $settings );
			$benefit  = RateRules::benefit( $settings );
			if ( null !== $arrival ) {
				$expires = min( $expires, $arrival['expires'] );
			}
			if ( '' !== $benefit && ( '' === $perk || $is_pick ) ) {
				$perk = $benefit; // The pickup benefit (fitting at the shop) wins.
			}
			if ( $is_pick ) {
				$pickup = $pickup ?? array(
					'name'    => (string) $method->get_title(),
					'text'    => $text,
					'when'    => null !== $arrival ? $arrival['when'] : '',
					'benefit' => $benefit,
				);
				continue;
			}
			$from = self::free_from( (string) $method->id, $settings );
			if ( null === $from ) {
				continue;
			}
			$deliveries[] = array(
				'name'   => (string) $method->get_title(),
				'from'   => $from,
				'text'   => $text,
				'when'   => null !== $arrival ? $arrival['when'] : '',
				'offset' => null !== $arrival ? $arrival['offset'] : 99,
			);
		}

		return array(
			'postcode'   => $postcode,
			'state'      => $state,
			'place'      => 'C' === $state ? 'CABA' : Quote::state_label( $state ),
			'zone'       => null !== $zone ? (string) $zone->get_zone_name() : '',
			'deliveries' => $deliveries,
			'pickup'     => $pickup,
			'perk'       => $perk,
			'expires'    => $expires,
		);
	}

	/**
	 * The shop's pickup (first enabled local pickup of any zone), shown on the product page before the postcode is
	 * known. Cached until WooCommerce's shipping version changes (zones or methods saved); computed again when the
	 * cache is empty.
	 *
	 * @return array{name:string,free:bool,benefit:string}|null
	 */
	public static function store_pickup(): ?array {
		$cached = Cache::remember(
			'pickup_' . ShippingHooks::shipping_version(),
			static function (): array {
				$method = ShippingHooks::store_pickup();
				if ( null === $method ) {
					return array( 'none' => true );
				}
				$settings = ShippingHooks::instance_settings( $method );
				$cost     = isset( $settings['cost'] ) && is_scalar( $settings['cost'] ) ? trim( (string) $settings['cost'] ) : '';
				return array(
					'name'    => (string) $method->get_title(),
					'free'    => '' === $cost || ( is_numeric( $cost ) && (float) $cost <= 0 ),
					'benefit' => RateRules::benefit( $settings ),
				);
			},
			DAY_IN_SECONDS,
			'shipping'
		);
		return is_array( $cached ) && isset( $cached['name'] ) ? array(
			'name'    => (string) $cached['name'],
			'free'    => ! empty( $cached['free'] ),
			'benefit' => (string) ( $cached['benefit'] ?? '' ),
		) : null;
	}

	/**
	 * Order amount from which a delivery method is free: 0 = always, -1 = never (paid), null = never offered
	 * without a coupon. Pure.
	 *
	 * @param string              $method_id Method id.
	 * @param array<string,mixed> $settings  Instance settings.
	 */
	public static function free_from( string $method_id, array $settings ): ?float {
		if ( 'free_shipping' === $method_id ) {
			$requires = isset( $settings['requires'] ) && is_string( $settings['requires'] ) ? $settings['requires'] : '';
			if ( '' === $requires ) {
				return 0.0;
			}
			$min = RateRules::money( $settings['min_amount'] ?? '' );
			// WooCommerce treats an empty or zero minimum as reached by any cart: free from $0.
			return in_array( $requires, array( 'min_amount', 'either' ), true ) ? max( 0.0, $min ) : null;
		}
		if ( 'flat_rate' === $method_id ) {
			$cost = isset( $settings['cost'] ) && is_scalar( $settings['cost'] ) ? trim( (string) $settings['cost'] ) : '';
			if ( '' === $cost || ( is_numeric( $cost ) && (float) $cost <= 0 ) ) {
				return 0.0;
			}
			$from = RateRules::free_from( $settings );
			return $from > 0 ? $from : -1.0;
		}
		return -1.0;
	}
}
