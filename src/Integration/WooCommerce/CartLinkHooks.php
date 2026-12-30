<?php
/**
 * WooCommerce cart access for the CartLink module (template hook names are NOT in the stubs, see docs/VERIFY.md).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

use Motored\Core\Modules\CartLink\FillPlan;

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
	 * Replaces the visitor's cart with the given lines and coupons. Availability is checked first: unavailable
	 * products get a notice, quantities above the stock are reduced (with a notice), and when nothing can be added
	 * the current cart is left untouched. Replacing a different, non-empty cart says so.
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
		/**
		 * Loaded products keyed by ID.
		 *
		 * @var array<int,\WC_Product|null> $products
		 */
		$products = array();
		$plan     = FillPlan::build(
			$items,
			static function ( int $id ) use ( &$products ): ?int {
				$product         = wc_get_product( $id );
				$products[ $id ] = $product instanceof \WC_Product ? $product : null;
				if ( ! $product instanceof \WC_Product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
					return null;
				}
				return (int) $product->get_max_purchase_quantity(); // -1: no limit.
			}
		);
		foreach ( $plan['unavailable'] as $id ) {
			wc_add_notice(
				sprintf(
					/* translators: %s: product name */
					__( '"%s" is no longer available and was not added to your cart.', 'motored-core' ),
					null !== $products[ $id ] ? $products[ $id ]->get_name() : '#' . $id
				),
				'notice'
			);
		}
		if ( array() === $plan['add'] ) {
			wc_add_notice( __( 'None of the products in this link can be bought right now, so your cart was not changed.', 'motored-core' ), 'notice' );
			return 0;
		}
		$previous          = self::current();
		$previous['lines'] = $cart->get_cart();
		$cart->empty_cart();
		$added = 0;
		foreach ( $plan['add'] as $id => $qty ) {
			$added += self::add_line( $cart, $products[ $id ] ?? null, $qty ) ? 1 : 0;
		}
		if ( 0 === $added ) {
			// WooCommerce refused every line (e.g. stock held by pending orders): put the visitor's cart back.
			foreach ( $previous['lines'] as $line ) {
				$product_id   = (int) ( $line['product_id'] ?? 0 );
				$quantity     = (int) ( $line['quantity'] ?? 0 );
				$variation_id = (int) ( $line['variation_id'] ?? 0 );
				$variation    = isset( $line['variation'] ) && is_array( $line['variation'] ) ? $line['variation'] : array();
				if ( $product_id > 0 && $quantity > 0 ) {
					$cart->add_to_cart( $product_id, $quantity, $variation_id, $variation, self::restorable_item_data( $line ) );
				}
			}
			foreach ( $previous['coupons'] as $code ) {
				$cart->apply_coupon( $code );
			}
			return 0;
		}
		foreach ( $plan['reduced'] as $id => $qty ) {
			wc_add_notice(
				sprintf(
					/* translators: 1: quantity added, 2: product name */
					__( 'Only %1$d of "%2$s" are available, so we added that quantity.', 'motored-core' ),
					$qty,
					null !== $products[ $id ] ? $products[ $id ]->get_name() : '#' . $id
				),
				'notice'
			);
		}
		foreach ( $coupons as $code ) {
			$cart->apply_coupon( wc_format_coupon_code( $code ) );
		}
		if ( FillPlan::replaces( $previous['items'], $plan['add'] ) ) {
			wc_add_notice( __( 'This link replaced the products you had in your cart.', 'motored-core' ), 'notice' );
		}
		return $added;
	}

	/**
	 * Adds one product or variation line.
	 *
	 * @param \WC_Cart         $cart    Cart.
	 * @param \WC_Product|null $product Product or variation.
	 * @param int              $qty     Quantity.
	 */
	private static function add_line( \WC_Cart $cart, ?\WC_Product $product, int $qty ): bool {
		if ( null === $product || $qty <= 0 ) {
			return false;
		}
		$key = $product instanceof \WC_Product_Variation
			? $cart->add_to_cart( $product->get_parent_id(), $qty, $product->get_id(), $product->get_variation_attributes() )
			: $cart->add_to_cart( $product->get_id(), $qty );
		return false !== $key;
	}

	/**
	 * Removes WooCommerce's calculated fields while keeping custom cart item data for the rollback.
	 *
	 * @param array<string,mixed> $line Cart line snapshot.
	 * @return array<string,mixed>
	 */
	private static function restorable_item_data( array $line ): array {
		$core_keys = array_fill_keys(
			array(
				'key',
				'product_id',
				'variation_id',
				'variation',
				'quantity',
				'data',
				'data_hash',
				'line_tax_data',
				'line_subtotal',
				'line_subtotal_tax',
				'line_total',
				'line_tax',
			),
			true
		);
		return array_diff_key( $line, $core_keys );
	}

	/**
	 * The session cart, or null outside a storefront request.
	 */
	private static function cart(): ?\WC_Cart {
		$wc = function_exists( 'WC' ) ? WC() : null;
		return null !== $wc && $wc->cart instanceof \WC_Cart ? $wc->cart : null;
	}
}
