<?php
/**
 * WooCommerce Analytics stock report adapter.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

defined( 'ABSPATH' ) || exit;

/** Local REST dispatch preserves WooCommerce's report permissions and native caching. */
final class DashboardInventory {

	/**
	 * Published and private in-stock products AND variations with a quantity above the
	 * out-of-stock threshold and at or below the item-specific or default low threshold.
	 * An unavailable report is distinct from zero items.
	 */
	public static function low_stock(): ?int {
		if ( 'yes' !== get_option( 'woocommerce_manage_stock' ) ) {
			return null;
		}
		try {
			$response = rest_do_request( '/wc-analytics/reports/stock/stats' );
			if ( 200 !== $response->get_status() ) {
				return null;
			}
			$count = $response->get_data()['totals']['lowstock'] ?? null;
			return is_int( $count ) && $count >= 0 ? $count : null;
		} catch ( \Throwable ) {
			return null;
		}
	}
}
