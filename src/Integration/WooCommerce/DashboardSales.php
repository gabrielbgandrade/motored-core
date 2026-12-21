<?php
/**
 * Historical dashboard figures from WooCommerce Analytics.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

use DateTimeImmutable;
use Motored\Core\Support\Cache;
use RuntimeException;

defined( 'ABSPATH' ) || exit;

/** Read-only, in-process Analytics adapter. */
final class DashboardSales {

	/**
	 * Import snapshots shared only by a card and its comparison.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $health = array();

	/**
	 * Get up to 90 inclusive store-local calendar days.
	 *
	 * @param DateTimeImmutable $start First day.
	 * @param DateTimeImmutable $end   Last day.
	 * @return array{net:float,orders:int,daily:array<string,float>}
	 * @throws RuntimeException For inaccessible, incomplete or invalid reports.
	 */
	public function report( DateTimeImmutable $start, DateTimeImmutable $end ): array {
		[ $start, $end, $params, $key ] = $this->context( $start, $end );
		$params['interval']             = 'day';
		$params['per_page']             = 100;
		return Cache::remember(
			$key,
			static fn() => self::parse( self::request( 'reports/orders/stats', $params ), $start, $end ),
			90,
			'dashboard_sales'
		);
	}

	/**
	 * Product quantities and revenue net of adjustments recorded by Analytics.
	 *
	 * @param DateTimeImmutable $start First day.
	 * @param DateTimeImmutable $end   Last day.
	 * @return list<array{id:int,units:int,net:float}>
	 */
	public function best_sellers( DateTimeImmutable $start, DateTimeImmutable $end ): array {
		[ , , $params, $key ] = $this->context( $start, $end );
		return Cache::remember(
			'products-v1:' . $key,
			static fn() => self::products( $params ),
			90,
			'dashboard_sales'
		);
	}

	/**
	 * The Products REST schema does not expose status_is. Scope the Analytics query filter to this one dispatch.
	 *
	 * @param array<string,mixed> $params Shared report parameters.
	 * @return list<array{id:int,units:int,net:float}>
	 * @throws RuntimeException For invalid Analytics responses.
	 */
	private static function products( array $params ): array {
		$statuses = $params['status_is'];
		unset( $params['status_is'] );
		$params['orderby']  = 'items_sold';
		$params['order']    = 'desc';
		$params['per_page'] = 5;
		$filter             = static function ( array $args ) use ( $statuses ): array {
			$args['status_is'] = $statuses;
			return $args;
		};
		add_filter( 'woocommerce_analytics_products_query_args', $filter );
		try {
			$rows = self::request( 'reports/products', $params );
		} finally {
			remove_filter( 'woocommerce_analytics_products_query_args', $filter );
		}
		if ( ! array_is_list( $rows ) || count( $rows ) > 5 ) {
			throw new RuntimeException( 'Invalid product ranking.' );
		}
		$products = array();
		foreach ( $rows as $row ) {
			$id    = $row['product_id'] ?? null;
			$units = $row['items_sold'] ?? null;
			$net   = $row['net_revenue'] ?? null;
			if ( ! is_int( $id ) || $id < 1 || ! is_int( $units ) || ! is_numeric( $net ) || ! is_finite( (float) $net ) ) {
				throw new RuntimeException( 'Invalid product totals.' );
			}
			if ( $units > 0 ) {
				$products[] = array(
					'id'    => $id,
					'units' => $units,
					'net'   => (float) $net,
				);
			}
		}
		return $products;
	}

	/**
	 * Verify permissions and import coverage before accessing either cache.
	 *
	 * @param DateTimeImmutable $start First day.
	 * @param DateTimeImmutable $end   Last day.
	 * @return array{DateTimeImmutable,DateTimeImmutable,array<string,mixed>,string}
	 * @throws RuntimeException If unavailable.
	 */
	private function context( DateTimeImmutable $start, DateTimeImmutable $end ): array {
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WC_Install registers view_woocommerce_reports.
		if ( ! current_user_can( 'manage_woocommerce' ) || ! current_user_can( 'view_woocommerce_reports' ) ) {
			throw new RuntimeException( 'Sales report access denied.' );
		}

		try {
			$zone  = wp_timezone();
			$start = $start->setTimezone( $zone )->setTime( 0, 0 );
			$end   = $end->setTimezone( $zone )->setTime( 0, 0 );
			if ( $end < $start || $end > $start->modify( '+89 days' ) ) {
				throw new RuntimeException( 'Invalid sales report dates.' );
			}

			$owner = get_current_blog_id() . ':' . get_current_user_id();
			$sync  = $this->health[ $owner ] ??= self::sync_status();
			// WooCommerce backfills use a GMT creation-date lower bound; -1 denotes all history.
			$from = $sync['history']['imported_from'] ?? -1;
			if ( -1 !== $from && '-1' !== $from ) {
				$utc   = new \DateTimeZone( 'UTC' );
				$limit = is_string( $from ) ? DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $from, $utc ) : false;
				if ( ! $limit || $limit->format( 'Y-m-d H:i:s' ) !== $from || $start < $limit ) {
					throw new RuntimeException( 'Period outside Analytics import coverage.' );
				}
			}
			$params = array(
				'after'               => $start->format( 'Y-m-d\T00:00:00' ),
				'before'              => $end->format( 'Y-m-d\T23:59:59' ),
				'status_is'           => self::statuses(),
				'force_cache_refresh' => true,
			);
			$scope  = wp_json_encode( array( $owner, $zone->getName(), get_option( 'woocommerce_date_type' ), get_option( 'woocommerce_currency' ), $sync, $params ) );
			if ( false === $scope ) {
				throw new RuntimeException( 'Invalid Analytics settings.' );
			}
			return array( $start, $end, $params, hash( 'sha256', $scope ) );
		} catch ( \Throwable $error ) {
			throw new RuntimeException( 'Sales report unavailable.', 0, $error ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Previous exception, not output.
		}
	}

	/**
	 * Explicit REST filters replace Analytics exclusions. Apply both Woo filters
	 * and use registered statuses since REST rejects auto-draft as an exclusion.
	 *
	 * @return list<string>
	 * @throws RuntimeException When there are no reportable statuses.
	 */
	private static function statuses(): array {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce Analytics settings filter.
		$defaults = apply_filters( 'woocommerce_analytics_settings_default_excluded_order_statuses', array( 'pending', 'cancelled', 'failed' ) );
		$excluded = get_option( 'woocommerce_excluded_report_order_statuses', $defaults );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce Analytics report filter.
		$excluded = apply_filters( 'woocommerce_analytics_excluded_order_statuses', array_merge( array( 'auto-draft', 'trash' ), $excluded ) );
		$excluded = array_map( static fn( string $slug ): string => (string) preg_replace( '/^wc-/', '', trim( $slug ) ), $excluded );
		$statuses = array_map( static fn( string $slug ): string => substr( $slug, 3 ), array_keys( wc_get_order_statuses() ) );
		$allowed  = array_diff( $statuses, $excluded, array( 'cancelled', 'failed', 'auto-draft', 'trash' ) );
		if ( ! $allowed ) {
			throw new RuntimeException( 'No reportable order statuses.' );
		}
		return array_values( $allowed );
	}

	/**
	 * Check both historical backfills and scheduled order imports before cache lookup.
	 *
	 * @return array<string,mixed>
	 * @throws RuntimeException When Analytics reports an incomplete import.
	 */
	private static function sync_status(): array {
		if ( 'yes' !== get_option( 'woocommerce_analytics_enabled', 'yes' ) ) {
			throw new RuntimeException( 'Analytics disabled.' );
		}
		$history = self::request( 'reports/import/status' );
		$sync    = self::request( 'imports/status' );
		$mode    = $sync['mode'] ?? null;
		if ( false !== ( $history['is_importing'] ?? null )
			|| ( $history['orders']['imported'] ?? 0 ) < ( $history['orders']['total'] ?? 0 )
			|| ! in_array( $mode, array( 'scheduled', 'immediate' ), true )
			|| 0 !== ( $sync['failed_count'] ?? null ) || 0 !== ( $sync['failed_overflow_count'] ?? null )
			|| ( 'scheduled' === $mode && ( empty( $sync['last_processed_date'] ) || false !== ( $sync['import_in_progress_or_due'] ?? null ) ) )
		) {
			throw new RuntimeException( 'Analytics import incomplete.' );
		}
		return array(
			'history' => $history,
			'sync'    => $sync,
		);
	}

	/**
	 * Dispatch a GET as the current user.
	 *
	 * @param string              $route  Analytics route.
	 * @param array<string,mixed> $params Query parameters.
	 * @return array<array-key,mixed>
	 * @throws RuntimeException For failed REST requests.
	 */
	private static function request( string $route, array $params = array() ): array {
		$request = rest_ensure_request( '/wc-analytics/' . $route );
		$request->set_query_params( $params );
		$response = rest_do_request( $request );
		if ( 200 !== $response->get_status() || ! is_array( $response->get_data() ) ) {
			throw new RuntimeException( 'Analytics request failed.' );
		}
		return $response->get_data();
	}

	/**
	 * Preserve native net revenue (including negative refund days) and order count.
	 *
	 * @param array<string,mixed> $data  Analytics response.
	 * @param DateTimeImmutable   $start First day.
	 * @param DateTimeImmutable   $end   Last day.
	 * @return array{net:float,orders:int,daily:array<string,float>}
	 * @throws RuntimeException For malformed or inconsistent figures.
	 */
	private static function parse( array $data, DateTimeImmutable $start, DateTimeImmutable $end ): array {
		$net    = $data['totals']['net_revenue'] ?? null;
		$orders = $data['totals']['orders_count'] ?? null;
		if ( ! is_numeric( $net ) || ! is_finite( (float) $net ) || ! is_int( $orders ) || $orders < 0 || ! is_array( $data['intervals'] ?? null ) ) {
			throw new RuntimeException( 'Invalid Analytics totals.' );
		}
		$daily = array();
		for ( $day = $start; $day <= $end; $day = $day->modify( '+1 day' ) ) {
			$daily[ $day->format( 'Y-m-d' ) ] = 0.0;
		}
		$seen = array();
		foreach ( $data['intervals'] as $row ) {
			$date      = $row['interval'] ?? null;
			$subtotals = (array) ( $row['subtotals'] ?? null );
			$value     = $subtotals['net_revenue'] ?? null;
			if ( ! is_string( $date ) || ! isset( $daily[ $date ] ) || isset( $seen[ $date ] ) || ! is_numeric( $value ) || ! is_finite( (float) $value ) ) {
				throw new RuntimeException( 'Invalid Analytics interval.' );
			}
			$seen[ $date ]  = true;
			$daily[ $date ] = (float) $value;
		}
		if ( ( $orders && ! $seen ) || abs( array_sum( $daily ) - (float) $net ) > 0.00001 ) {
			throw new RuntimeException( 'Incomplete Analytics intervals.' );
		}
		return array(
			'net'    => (float) $net,
			'orders' => $orders,
			'daily'  => $daily,
		);
	}
}
