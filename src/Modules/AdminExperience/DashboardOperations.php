<?php
/**
 * Dashboard order and stock queries.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Motored\Core\Integration\WooCommerce\DashboardInventory;
use Motored\Core\Integration\WooCommerce\OrderHooks;
use RuntimeException;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/** Store-wide data requires access to other authors' records. */
final class DashboardOperations {

	// phpcs:disable WordPress.WP.Capabilities.Unknown -- WooCommerce order, product and report capabilities.
	/** Can the user see store-wide order data? */
	public static function orders_allowed(): bool {
		return current_user_can( 'manage_woocommerce' )
			&& current_user_can( 'edit_shop_orders' )
			&& current_user_can( 'edit_others_shop_orders' );
	}

	/** Stock analytics includes private products. */
	public static function inventory_allowed(): bool {
		return current_user_can( 'manage_woocommerce' )
			&& current_user_can( 'edit_products' )
			&& current_user_can( 'edit_others_products' )
			&& current_user_can( 'read_private_products' )
			&& current_user_can( 'view_woocommerce_reports' );
	}
	// phpcs:enable WordPress.WP.Capabilities.Unknown

	/**
	 * Native order list URL for the active data store.
	 *
	 * @param string $status Optional status slug with or without the wc- prefix.
	 */
	public static function orders_url( string $status = '' ): string {
		$hpos = str_ends_with( OrderHooks::order_screen_id(), '_page_wc-orders' );
		$url  = admin_url( $hpos ? 'admin.php?page=wc-orders' : 'edit.php?post_type=shop_order' );
		if ( '' === $status ) {
			return $url;
		}
		return add_query_arg( $hpos ? 'status' : 'post_status', str_starts_with( $status, 'wc-' ) ? $status : 'wc-' . $status, $url );
	}

	/**
	 * WooCommerce caches the counts together by order type, including custom statuses.
	 *
	 * @return array<string,int>
	 * @throws RuntimeException When access is denied or counts are unavailable.
	 */
	public static function statuses(): array {
		if ( ! self::orders_allowed() ) {
			throw new RuntimeException( 'Order access denied.' );
		}
		$statuses = wc_get_order_statuses();
		// Unlike wc_orders_count(), the bulk API lets query exceptions reach the widget.
		$totals = OrderUtil::get_count_for_type( 'shop_order' );
		$counts = array();
		foreach ( array_keys( $statuses ) as $status ) {
			// WooCommerce supplies explicit zeroes; legacy wp_count_posts() can return numeric strings.
			$count = $totals[ $status ] ?? null;
			if ( ! is_numeric( $count ) || false === filter_var( $count, FILTER_VALIDATE_INT ) || $count < 0 ) {
				throw new RuntimeException( 'Invalid order count.' );
			}
			$counts[ $status ] = (int) $count;
		}
		return $counts;
	}

	/**
	 * Never cache order objects or expose orders denied by an object-specific policy.
	 *
	 * @return list<WC_Order>
	 * @throws RuntimeException When access is denied or the order query fails.
	 */
	public static function recent(): array {
		if ( ! self::orders_allowed() ) {
			throw new RuntimeException( 'Order access denied.' );
		}
		$orders = wc_get_orders(
			array(
				'type'    => 'shop_order',
				'limit'   => 5,
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'objects',
			)
		);
		if ( ! is_array( $orders ) ) {
			throw new RuntimeException( 'Order query failed.' );
		}
		$visible = array();
		foreach ( $orders as $order ) {
			// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce order meta capability.
			if ( $order instanceof WC_Order && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
				$visible[] = $order;
				if ( 5 === count( $visible ) ) {
					break;
				}
			}
		}
		return $visible;
	}

	/**
	 * Published products, except low stock which follows the WooCommerce Analytics report.
	 *
	 * @return array{published:int,outofstock:int,lowstock:?int,onbackorder:int}
	 * @throws RuntimeException When access is denied or a product query fails.
	 */
	public static function inventory(): array {
		if ( ! self::inventory_allowed() ) {
			throw new RuntimeException( 'Inventory access denied.' );
		}
		return array(
			'published'   => self::products(),
			'outofstock'  => self::products( 'outofstock' ),
			'lowstock'    => DashboardInventory::low_stock(),
			'onbackorder' => self::products( 'onbackorder' ),
		);
	}

	/**
	 * The default product types include variable parents, not individual variations.
	 *
	 * @param string $stock_status Optional stock filter.
	 * @throws RuntimeException When WooCommerce cannot provide a total.
	 */
	private static function products( string $stock_status = '' ): int {
		$args = array(
			'status'   => 'publish',
			'limit'    => 1,
			'paginate' => true,
			'return'   => 'ids',
		);
		if ( '' !== $stock_status ) {
			$args['stock_status'] = $stock_status;
		}
		$result = wc_get_products( $args );
		if ( ! is_object( $result ) || ! is_numeric( $result->total ?? null ) || $result->total < 0 ) {
			throw new RuntimeException( 'Product count unavailable.' );
		}
		return (int) $result->total;
	}
}
