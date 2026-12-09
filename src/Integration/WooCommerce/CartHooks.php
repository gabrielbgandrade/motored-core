<?php
/**
 * WooCommerce cart/checkout hooks and cart reading (unverified names, see docs/VERIFY.md).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

defined( 'ABSPATH' ) || exit;

/**
 * Single place that knows the WooCommerce hook names and cart internals used by Recovery.
 */
final class CartHooks {

	public const CAPTURE_ACTION = 'motored_capture';

	/**
	 * Listener for add to cart, item removed / restored ("Undo") and quantity changed (args vary by hook; ignore them).
	 *
	 * @param callable $listener Listener.
	 */
	public static function register_cart_changes( callable $listener ): void {
		add_action( 'woocommerce_add_to_cart', $listener, 10, 0 );
		add_action( 'woocommerce_cart_item_removed', $listener, 10, 0 );
		add_action( 'woocommerce_cart_item_restored', $listener, 10, 0 );
		add_action( 'woocommerce_after_cart_item_quantity_update', $listener, 10, 0 );
	}

	/**
	 * Listeners for order creation: classic shortcode checkout and Store API checkout.
	 *
	 * @param callable(int,mixed,mixed):void $classic   Receives ($order_id, $posted_data, $order).
	 * @param callable(mixed):void           $store_api Receives ($order).
	 */
	public static function register_order_created( callable $classic, callable $store_api ): void {
		add_action( 'woocommerce_checkout_order_processed', $classic, 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', $store_api, 10, 1 );
	}

	/**
	 * Registers the wc-ajax endpoint ("?wc-ajax=motored_capture").
	 *
	 * @param callable $handler Handler.
	 */
	public static function register_capture_endpoint( callable $handler ): void {
		add_action( 'wc_ajax_' . self::CAPTURE_ACTION, $handler );
	}

	/**
	 * URL of the wc-ajax capture endpoint.
	 */
	public static function capture_url(): string {
		return class_exists( \WC_AJAX::class )
			? (string) \WC_AJAX::get_endpoint( self::CAPTURE_ACTION )
			: add_query_arg( 'wc-ajax', self::CAPTURE_ACTION, home_url( '/' ) );
	}

	/**
	 * True on the checkout page, except the order-received (thank you) endpoint.
	 */
	public static function is_capture_page(): bool {
		return function_exists( 'is_checkout' ) && is_checkout()
			&& ! ( function_exists( 'is_order_received_page' ) && is_order_received_page() );
	}

	/**
	 * Identifier of the current shopper session ('' when there is none).
	 */
	public static function session_key(): string {
		$session = self::session();
		if ( null === $session ) {
			return '';
		}
		$id = $session->get_customer_id();
		return is_scalar( $id ) ? substr( (string) $id, 0, 64 ) : '';
	}

	/**
	 * The shopper's WooCommerce session, or null outside storefront/ajax/Store API requests.
	 */
	private static function session(): ?\WC_Session {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		return ( is_object( $wc ) && $wc->session instanceof \WC_Session ) ? $wc->session : null;
	}

	/**
	 * Raw cart lines read on the server: product_id, variation_id, quantity, variation attributes.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function cart_lines(): array {
		$cart = self::cart();
		if ( null === $cart ) {
			return array();
		}
		$lines = array();
		foreach ( $cart->get_cart() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$lines[] = array(
				'product_id'   => $item['product_id'] ?? 0,
				'variation_id' => $item['variation_id'] ?? 0,
				'quantity'     => $item['quantity'] ?? 0,
				'variation'    => is_array( $item['variation'] ?? null ) ? $item['variation'] : array(),
			);
		}
		return $lines;
	}

	/**
	 * Cart total at capture time. WooCommerce only stores the total after calculate_totals(): right after an add to
	 * cart (shutdown of the same request) it is still the previous total or 0, so the lines are summed instead.
	 */
	public static function cart_total(): float {
		$cart = self::cart();
		if ( null === $cart ) {
			return 0.0;
		}
		$total = (float) $cart->get_total( 'edit' );
		$lines = array();
		foreach ( $cart->get_cart() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$product = $item['data'] ?? null;
			$lines[] = array(
				'line_total' => (float) ( $item['line_total'] ?? 0 ) + (float) ( $item['line_tax'] ?? 0 ),
				'price'      => $product instanceof \WC_Product ? (float) $product->get_price( 'edit' ) : 0.0,
				'quantity'   => (float) ( $item['quantity'] ?? 0 ),
			);
		}
		return self::lines_total( $total, $lines );
	}

	/**
	 * Total of a cart (pure): the calculated total when it is current, otherwise the sum of the lines (calculated
	 * line totals, or price x quantity for lines added in this request).
	 *
	 * @param float                                                    $calculated WooCommerce total ('edit' context).
	 * @param list<array{line_total:float,price:float,quantity:float}> $lines      Cart lines.
	 */
	public static function lines_total( float $calculated, array $lines ): float {
		$sum     = 0.0;
		$current = true;
		foreach ( $lines as $line ) {
			if ( $line['line_total'] > 0 ) {
				$sum += $line['line_total'];
				continue;
			}
			$current = false; // A line without calculated totals: added after the last calculate_totals().
			$sum    += max( 0.0, $line['price'] ) * max( 0.0, $line['quantity'] );
		}
		return ( $current && $calculated > 0 ) ? $calculated : round( $sum, 4 );
	}

	/**
	 * Value stored in the shopper's WooCommerce session (null when there is no session or no value).
	 *
	 * @param string $key Session key.
	 * @return mixed
	 */
	public static function session_get( string $key ) {
		$session = self::session();
		return null === $session ? null : $session->get( $key );
	}

	/**
	 * Stores (or, with null, removes) a value in the shopper's WooCommerce session; saved by WooCommerce at shutdown.
	 *
	 * @param string $key   Session key.
	 * @param mixed  $value Value (null removes it).
	 */
	public static function session_set( string $key, $value ): void {
		$session = self::session();
		if ( null !== $session ) {
			$session->set( $key, $value );
		}
	}

	/**
	 * Store currency.
	 */
	public static function currency(): string {
		return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
	}

	/**
	 * Checks if an order was placed by the given email or user_id after the specified GMT datetime.
	 *
	 * @param string            $email      Customer billing email.
	 * @param int               $user_id    Customer user ID.
	 * @param string            $after_gmt  GMT datetime.
	 * @param array<int,string> $statuses   Order statuses ("wc-" prefixed); default: any placed order.
	 * @param int               $exclude_id Order to ignore (the one being recovered).
	 * @return int|null Order ID if found, null otherwise.
	 */
	public static function find_order_after( string $email, int $user_id, string $after_gmt, array $statuses = array( 'wc-processing', 'wc-completed', 'wc-on-hold', 'wc-pending' ), int $exclude_id = 0 ): ?int {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}

		$timestamp = strtotime( $after_gmt . ' UTC' );
		if ( false === $timestamp || $timestamp <= 0 ) {
			return null;
		}

		$args = array(
			'limit'        => 1,
			'status'       => array_values( $statuses ),
			'date_created' => '>' . $timestamp,
			'return'       => 'ids',
		);
		if ( $exclude_id > 0 ) {
			$args['exclude'] = array( $exclude_id );
		}

		if ( $user_id > 0 ) {
			$args['customer_id'] = $user_id;
			$orders              = wc_get_orders( $args );
			if ( is_array( $orders ) && array() !== $orders ) {
				$first = reset( $orders );
				return $first instanceof \WC_Order ? (int) $first->get_id() : ( is_numeric( $first ) ? (int) $first : null );
			}
		}

		if ( '' !== trim( $email ) ) {
			unset( $args['customer_id'] );
			$args['billing_email'] = trim( $email );
			$orders                = wc_get_orders( $args );
			if ( is_array( $orders ) && array() !== $orders ) {
				$first = reset( $orders );
				return $first instanceof \WC_Order ? (int) $first->get_id() : ( is_numeric( $first ) ? (int) $first : null );
			}
		}

		return null;
	}

	/**
	 * The current cart, or null when WooCommerce did not load one (admin, some REST/cron requests).
	 */
	private static function cart(): ?\WC_Cart {
		if ( ! function_exists( 'WC' ) ) {
			return null;
		}
		$wc = WC();
		return ( is_object( $wc ) && $wc->cart instanceof \WC_Cart ) ? $wc->cart : null;
	}
}
