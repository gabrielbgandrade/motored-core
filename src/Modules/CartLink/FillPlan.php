<?php
/**
 * What a shared cart link can actually add, decided before the visitor's cart is touched.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CartLink;

defined( 'ABSPATH' ) || exit;

/**
 * Pure: given the link lines and an availability lookup, returns the lines to add (quantities reduced to what can be
 * bought), the unavailable products and the reduced ones. The adapter only empties the cart when something can be
 * added, so a link whose products are all sold out never wipes the cart the visitor already had.
 */
final class FillPlan {

	/**
	 * Builds the plan.
	 *
	 * @param array<int,int>      $items     Product or variation id => quantity (from `Link::parse()`).
	 * @param callable(int): ?int $available Max purchasable quantity for an id: null when it cannot be bought (missing,
	 *                                       not purchasable, out of stock), a negative number when unlimited.
	 * @return array{add:array<int,int>,unavailable:list<int>,reduced:array<int,int>} `reduced`: id => quantity added.
	 */
	public static function build( array $items, callable $available ): array {
		$plan = array(
			'add'         => array(),
			'unavailable' => array(),
			'reduced'     => array(),
		);
		foreach ( $items as $id => $qty ) {
			$id  = (int) $id;
			$qty = (int) $qty;
			if ( $id <= 0 || $qty <= 0 ) {
				continue;
			}
			$max = $available( $id );
			if ( null === $max || 0 === $max ) {
				$plan['unavailable'][] = $id;
				continue;
			}
			if ( $max > 0 && $qty > $max ) {
				$qty                    = $max;
				$plan['reduced'][ $id ] = $max;
			}
			$plan['add'][ $id ] = $qty;
		}
		return $plan;
	}

	/**
	 * Whether filling the cart with `$add` discards lines the visitor already had (a different, non-empty cart).
	 *
	 * @param array<int,int> $current Current cart lines, id => quantity.
	 * @param array<int,int> $add     Lines the link adds, id => quantity.
	 */
	public static function replaces( array $current, array $add ): bool {
		if ( array() === $current ) {
			return false;
		}
		ksort( $current );
		ksort( $add );
		return $current !== $add;
	}
}
