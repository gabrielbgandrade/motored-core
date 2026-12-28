<?php
/**
 * Build server events exclusively from WooCommerce commerce data.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Transaction policy and privacy-safe payload construction.
 */
final class TransactionData {

	private const MONEY = array( 'revenue', 'order_value', 'shipping_value', 'discount_value', 'tax_value', 'unit_price', 'item_value', 'refund_value' );

	/**
	 * Orders must originate in checkout, never admin/import/REST-created orders.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function commerce_order( \WC_Order $order ): bool {
		return in_array( $order->get_created_via( 'edit' ), array( 'checkout', 'store-api' ), true )
			&& 'test' !== $order->get_meta( '_wcpay_mode', true, 'edit' )
			&& ! in_array( $order->get_meta( '_motored_analytics_test', true, 'edit' ), array( 'yes', '1', 1, true ), true );
	}

	/**
	 * Treat Woo processing/completed as confirmation (manual or gateway), except COD
	 * processing, which Woo uses before collecting money. Date paid alone is not proof.
	 *
	 * @param \WC_Order $order Order.
	 */
	public static function paid( \WC_Order $order ): bool {
		$status = $order->get_status( 'edit' );
		return 'completed' === $status || ( 'processing' === $status && 'cod' !== $order->get_payment_method( 'edit' ) );
	}

	/**
	 * Build the allowlisted fields, with no order key, gateway transaction ID, or buyer data.
	 *
	 * @param \WC_Order                $order Order.
	 * @param string                   $event Event name.
	 * @param int                      $subject_id Refund or line ID (zero for order-level events).
	 * @param bool                     $monetary Include optional monetary fields.
	 * @param array<string,mixed>|null $confirmed_base Frozen transaction reference and currency.
	 * @return array<string,string|int|float|bool>|null
	 */
	public static function payload( \WC_Order $order, string $event, int $subject_id, bool $monetary, ?array $confirmed_base = null ): ?array {
		$base = $confirmed_base ?? self::base( $order );
		switch ( $event ) {
			case 'order_created':
			case 'order_cancelled':
				return Events::normalize( $event, $base );
			case 'purchase':
				return Events::normalize( $event, $base + self::purchase( $order, $monetary ) );
			case 'purchase_item':
				foreach ( $order->get_items( 'line_item' ) as $line ) {
					if ( $line instanceof \WC_Order_Item_Product && $line->get_id() === $subject_id ) {
						$fields = self::item( $line, $monetary );
						return null === $fields ? null : Events::normalize( $event, $base + $fields );
					}
				}
				return null;
			case 'refund':
				$refund = wc_get_order( $subject_id );
				if ( ! $refund instanceof \WC_Order_Refund || $refund->get_parent_id( 'edit' ) !== $order->get_id() || (float) $refund->get_amount( 'edit' ) <= 0 ) {
					return null;
				}
				return Events::normalize(
					$event,
					$base + array( 'refund_ref' => self::ref( 'refund', $subject_id ) ) +
					( $monetary ? array( 'refund_value' => (float) $refund->get_amount( 'edit' ) ) : array() )
				);
			default:
				return null;
		}
	}

	/**
	 * Build the non-monetary purchase event for the buyer's browser session.
	 *
	 * @param \WC_Order $order Paid checkout order.
	 * @return array<string,string|int|float|bool>|null
	 */
	public static function browser_purchase( \WC_Order $order ): ?array {
		$data = array(
			'transaction_ref' => self::ref( 'order', $order->get_id() ),
			'currency'        => $order->get_currency( 'edit' ),
		) + self::purchase( $order, false );
		return Events::normalize( 'purchase', $data );
	}

	/**
	 * Freeze a clean sale and its lines before another order update can change them.
	 *
	 * @param \WC_Order $order    Order at payment confirmation.
	 * @param bool      $monetary Include optional monetary fields.
	 * @return array<string,mixed>|null
	 */
	public static function confirmation( \WC_Order $order, bool $monetary ): ?array {
		$base     = Events::normalize( 'order_created', self::base( $order ) );
		$purchase = null === $base ? null : Events::normalize( 'purchase', $base + self::purchase( $order, $monetary ) );
		if ( null === $base || null === $purchase ) {
			return null;
		}
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $line ) {
			$fields = $line instanceof \WC_Order_Item_Product ? self::item( $line, $monetary ) : null;
			$item   = null === $fields ? null : Events::normalize( 'purchase_item', $base + $fields );
			if ( null !== $item && $line->get_id() > 0 ) {
				$items[ $line->get_id() ] = array_diff_key( $item, $base );
			}
		}
		return array(
			'confirmed' => true,
			'base'      => $base,
			'purchase'  => $purchase,
			'items'     => $items,
		);
	}

	/**
	 * Validate the restored snapshot and drop amounts if revenue is now disabled.
	 *
	 * @param string              $event Event name.
	 * @param array<string,mixed> $facts Persisted facts.
	 * @param bool                $monetary Include optional monetary fields.
	 * @return array<string,string|int|float|bool>|null
	 */
	public static function restore( string $event, array $facts, bool $monetary ): ?array {
		return Events::normalize( $event, $monetary ? $facts : array_diff_key( $facts, array_fill_keys( self::MONEY, true ) ) );
	}

	/**
	 * Fields shared by all events for one order.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,string>
	 */
	private static function base( \WC_Order $order ): array {
		return array(
			'transaction_ref' => self::ref( 'order', $order->get_id() ),
			'currency'        => $order->get_currency( 'edit' ),
			'attribution'     => 'unattributed',
		);
	}

	/**
	 * Order total includes tax and shipping; line totals are post-discount and ex-tax.
	 *
	 * @param \WC_Order $order    Order.
	 * @param bool      $monetary Include optional monetary fields.
	 * @return array<string,int|float|string>
	 */
	private static function purchase( \WC_Order $order, bool $monetary ): array {
		$shipping = array();
		foreach ( $order->get_shipping_methods() as $method ) {
			if ( $method instanceof \WC_Order_Item_Shipping ) {
				$shipping[] = sanitize_key( $method->get_method_id( 'edit' ) );
			}
		}
		$data            = array(
			'items_count'    => count( $order->get_items( 'line_item' ) ),
			'total_quantity' => $order->get_item_count(),
			'payment_method' => sanitize_key( $order->get_payment_method( 'edit' ) ),
		);
		$shipping_method = implode( ',', array_unique( array_filter( $shipping ) ) );
		if ( '' !== $shipping_method ) {
			$data['shipping_method'] = $shipping_method;
		}
		if ( $monetary ) {
			$data += array(
				'order_value'    => max( 0.0, (float) $order->get_total( 'edit' ) ),
				'shipping_value' => (float) $order->get_shipping_total( 'edit' ),
				'discount_value' => (float) $order->get_discount_total( 'edit' ),
				'tax_value'      => (float) $order->get_total_tax( 'edit' ),
			);
			if ( $data['order_value'] > 0 ) {
				$data['revenue'] = $data['order_value'];
			}
		}
		return $data;
	}

	/**
	 * Never use an order item name or arbitrary item meta (may be personalized).
	 *
	 * @param \WC_Order_Item_Product $item     Order line.
	 * @param bool                   $monetary Include optional monetary fields.
	 * @return array<string,mixed>|null
	 */
	private static function item( \WC_Order_Item_Product $item, bool $monetary ): ?array {
		$quantity = (int) $item->get_quantity( 'edit' );
		if ( $quantity < 1 || $item->get_product_id( 'edit' ) < 1 ) {
			return null;
		}
		$product = $item->get_product();
		$data    = array(
			'product_id'   => $item->get_product_id( 'edit' ),
			'variation_id' => $item->get_variation_id( 'edit' ),
			'quantity'     => $quantity,
		) + ( $product instanceof \WC_Product ? ProductContext::from_product( $product ) : array() );
		if ( $monetary ) {
			$value              = (float) $item->get_total( 'edit' );
			$data['item_value'] = $value;
			$data['unit_price'] = $value / $quantity;
		}
		return $data;
	}

	/**
	 * Stable within a site/salt, opaque outside it; never a visitor/session ID.
	 *
	 * @param string $kind Reference namespace.
	 * @param int    $id   Object ID.
	 */
	private static function ref( string $kind, int $id ): string {
		return substr( hash_hmac( 'sha256', 'motored-analytics:' . get_current_blog_id() . ':' . $kind . ':' . $id, wp_salt( 'auth' ) ), 0, 32 );
	}
}
