<?php
/**
 * WooCommerce cart access for the CartLink module (template hook names are NOT in the stubs, see docs/VERIFY.md).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Adapter: hook names, reading the current cart and filling it from a link.
 */
final class CartLinkHooks {

	/**
	 * Runs before the template is chosen, with the session and the cart loaded (like Recovery's link handler).
	 *
	 * @param callable $callback fn(): void.
	 */
	public static function register_restore( callable $callback ): void {
		add_action( 'template_redirect', $callback, 5 );
	}

	/**
	 * Below "Finalizar compra" in the cart totals (`woocommerce_proceed_to_checkout`: pay buttons 10, checkout button
	 * 20, the theme's secure note 30), so the AJAX cart update refreshes the link.
	 *
	 * @param callable $callback fn(): void.
	 */
	public static function register_share_box( callable $callback ): void {
		add_action( 'woocommerce_proceed_to_checkout', $callback, 40 );
	}

	/**
	 * Assets hook.
	 *
	 * @param callable $callback fn(): void.
	 */
	public static function register_assets( callable $callback ): void {
		add_action( 'wp_enqueue_scripts', $callback );
	}

	/**
	 * Classic cart page.
	 */
	public static function is_cart(): bool {
		return function_exists( 'is_cart' ) && is_cart();
	}

	/**
	 * Cart page URL.
	 */
	public static function cart_url(): string {
		return function_exists( 'wc_get_cart_url' ) ? (string) wc_get_cart_url() : home_url( '/' );
	}

	/**
	 * Current cart lines as product or variation id => quantity, and its coupons.
	 *
	 * @return array{items:array<int,int>,coupons:list<string>}
	 */
	public static function current(): array {
		$cart  = self::cart();
		$items = array();
		if ( null === $cart ) {
			return array(
				'items'   => array(),
				'coupons' => array(),
			);
		}
		foreach ( $cart->get_cart() as $line ) {
			$id = (int) ( ! empty( $line['variation_id'] ) ? $line['variation_id'] : ( $line['product_id'] ?? 0 ) );
			if ( $id > 0 ) {
				$items[ $id ] = ( $items[ $id ] ?? 0 ) + (int) ( $line['quantity'] ?? 0 );
			}
		}
		return array(
			'items'   => $items,
			'coupons' => array_values( array_map( 'strval', $cart->get_applied_coupons() ) ),
		);
	}

	/**
	 * Replaces the visitor's cart with the given lines and coupons. Unavailable products get a notice.
	 *
	 * @param array<int,int> $items   Product or variation id => quantity.
	 * @param string[]       $coupons Coupon codes.
	 * @return int Lines added.
	 */
	public static function fill( array $items, array $coupons ): int {
		$cart = self::cart();
		if ( null === $cart ) {
			return 0;
		}
		$cart->empty_cart();
		$added = 0;
		foreach ( $items as $id => $qty ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				wc_add_notice(
					sprintf(
						/* translators: %s: product name */
						__( '"%s" is no longer available and was not added to your cart.', 'motored-core' ),
						$product instanceof \WC_Product ? $product->get_name() : '#' . $id
					),
					'notice'
				);
				continue;
			}
			$key    = $product instanceof \WC_Product_Variation
				? $cart->add_to_cart( $product->get_parent_id(), $qty, $id, $product->get_variation_attributes() )
				: $cart->add_to_cart( $id, $qty );
			$added += false !== $key ? 1 : 0;
		}
		foreach ( $coupons as $code ) {
			$cart->apply_coupon( wc_format_coupon_code( $code ) );
		}
		return $added;
	}

	/**
	 * The session cart, or null outside a storefront request.
	 */
	private static function cart(): ?\WC_Cart {
		$wc = function_exists( 'WC' ) ? WC() : null;
		return null !== $wc && $wc->cart instanceof \WC_Cart ? $wc->cart : null;
	}
}
