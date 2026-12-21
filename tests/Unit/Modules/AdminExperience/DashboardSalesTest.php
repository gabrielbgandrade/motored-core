<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use Motored\Core\Integration\WooCommerce\DashboardSales;
use Motored\Core\Tests\Unit\TestCase;
use RuntimeException;

final class DashboardSalesTest extends TestCase {

	private int $user = 4;
	private int $site = 1;
	private string $timezone = 'America/Argentina/Buenos_Aires';
	private string $denied = '';
	private int $status = 200;
	private array $queries = array();
	private array $products = array();
	private array $productQueries = array();
	private array $history = array( 'is_importing' => false );
	private array $sync = array(
		'mode' => 'scheduled',
		'last_processed_date' => '2026-06-04 00:00:00',
		'import_in_progress_or_due' => false,
		'failed_count' => 0,
		'failed_overflow_count' => 0,
	);
	private array $data = array(
		'totals' => array( 'net_revenue' => 0, 'orders_count' => 0 ),
		'intervals' => array(),
	);

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => $cap !== $this->denied );
		Functions\when( 'get_current_user_id' )->alias( fn() => $this->user );
		Functions\when( 'get_current_blog_id' )->alias( fn() => $this->site );
		Functions\when( 'wp_timezone' )->alias( fn() => new DateTimeZone( $this->timezone ) );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wc_get_order_statuses' )->justReturn(
			array_fill_keys( array( 'wc-pending', 'wc-processing', 'wc-completed', 'wc-cancelled', 'wc-failed', 'wc-refunded', 'wc-checkout-draft' ), '' )
		);
		Filters\expectApplied( 'woocommerce_analytics_excluded_order_statuses' )->andReturnUsing(
			static fn( $excluded ) => array_merge( $excluded, array( 'checkout-draft' ) )
		);
		Functions\when( 'rest_ensure_request' )->alias(
			static fn( $route ) => new class( $route ) {
				public array $params;
				public function __construct( public string $route ) {}
				public function set_query_params( array $params ): void {
					$this->params = $params;
				}
			}
		);
		Functions\when( 'rest_do_request' )->alias(
			function ( $request ) {
				$status = 200;
				switch ( $request->route ) {
					case '/wc-analytics/reports/import/status':
						$data = $this->history;
						break;
					case '/wc-analytics/imports/status':
						$data = $this->sync;
						break;
					case '/wc-analytics/reports/orders/stats':
						$this->queries[] = $request->params;
						$data = $this->data;
						$status = $this->status;
						break;
					case '/wc-analytics/reports/products':
						$this->productQueries[] = $request->params;
						$data = $this->products;
						$status = $this->status;
						break;
					default:
						$this->fail( $request->route );
				}
				$response = \Mockery::mock();
				$response->allows( 'get_status' )->andReturn( $status );
				$response->allows( 'get_data' )->andReturn( $data );
				return $response;
			}
		);
	}

	private function report( string $end = '2026-06-03' ): array {
		return ( new DashboardSales() )->report( new DateTimeImmutable( '2026-06-01 12:00 UTC' ), new DateTimeImmutable( $end . ' 12:00 UTC' ) );
	}

	public function test_ranking_is_bounded_net_of_returns_and_cached_separately(): void {
		$this->products = array(
			array( 'product_id' => 8, 'items_sold' => 3, 'net_revenue' => '24.5' ),
			array( 'product_id' => 9, 'items_sold' => 0, 'net_revenue' => 0 ),
			array( 'product_id' => 10, 'items_sold' => -1, 'net_revenue' => -5 ),
		);
		$day   = new DateTimeImmutable( '2026-06-01 12:00 UTC' );
		$sales = new DashboardSales();
		$sales->report( $day, $day );
		$result = $sales->best_sellers( $day, $day );
		$this->assertSame( array( array( 'id' => 8, 'units' => 3, 'net' => 24.5 ) ), $result );
		$this->assertSame( $result, $sales->best_sellers( $day, $day ) );
		$this->assertCount( 1, $this->productQueries );
		$this->assertSame( 5, $this->productQueries[0]['per_page'] );
		$this->assertSame( 'items_sold', $this->productQueries[0]['orderby'] );
		$this->assertSame( 'desc', $this->productQueries[0]['order'] );
		$this->assertSame( $this->queries[0]['after'], $this->productQueries[0]['after'] );
		$this->assertSame( $this->queries[0]['before'], $this->productQueries[0]['before'] );
		++$this->user;
		$this->products = array();
		$this->assertSame( array(), $sales->best_sellers( $day, $day ) );
		$this->denied = 'view_woocommerce_reports';
		$this->expectException( RuntimeException::class );
		$sales->best_sellers( $day, $day );
	}

	public function test_products_endpoint_failure_does_not_poison_the_ranking(): void {
		$day = new DateTimeImmutable( '2026-06-01 12:00 UTC' );
		$sales = new DashboardSales();
		$this->status = 403;
		try {
			$sales->best_sellers( $day, $day );
			$this->fail( 'Expected unavailable products.' );
		} catch ( RuntimeException $error ) {
			$this->assertNotSame( '', $error->getMessage() );
		}
		$this->status = 200;
		$this->assertSame( array(), $sales->best_sellers( $day, $day ) );
		$this->assertCount( 2, $this->productQueries );
	}

	public function test_native_refund_day_and_sparse_intervals_in_calendar_order(): void {
		$this->options['woocommerce_excluded_report_order_statuses'] = array( 'wc-processing' );
		$this->data = array(
			'totals' => array( 'net_revenue' => '75.25', 'orders_count' => 1, 'refunds' => 25 ),
			'intervals' => array(
				array( 'interval' => '2026-06-03', 'subtotals' => (object) array( 'net_revenue' => -25 ) ),
				array( 'interval' => '2026-06-01', 'subtotals' => array( 'net_revenue' => '100.25' ) ),
			),
		);
		$this->assertSame(
			array(
				'net' => 75.25,
				'orders' => 1,
				'daily' => array( '2026-06-01' => 100.25, '2026-06-02' => 0.0, '2026-06-03' => -25.0 ),
			),
			$this->report()
		);
		$query = $this->queries[0];
		$this->assertSame( '2026-06-01T00:00:00', $query['after'] );
		$this->assertSame( '2026-06-03T23:59:59', $query['before'] );
		$this->assertSame( array( 'pending', 'completed', 'refunded' ), $query['status_is'] );
	}

	public function test_empty_ninety_day_range_and_limit(): void {
		$result = $this->report( '2026-08-29' );
		$this->assertCount( 90, $result['daily'] );
		$this->assertSame( 0.0, $result['daily']['2026-08-29'] );
		$this->assertSame( 0, $result['orders'] );
		$this->assertGreaterThanOrEqual( 90, $this->queries[0]['per_page'] );
		$this->expectException( RuntimeException::class );
		$this->report( '2026-08-30' );
	}

	public function test_cache_is_scoped_to_user_site_zone_dates_settings_and_import(): void {
		$this->report();
		$this->report();
		$this->assertCount( 1, $this->queries );
		$this->assertContains( 90, $this->transient_ttls );
		++$this->user;
		$this->report();
		++$this->site;
		$this->report();
		$this->timezone = 'UTC';
		$this->report();
		$this->options['woocommerce_date_type'] = 'date_created';
		$this->report();
		$this->options['woocommerce_excluded_report_order_statuses'] = array();
		$this->report();
		$this->sync['last_processed_date'] = '2026-06-05 00:00:00';
		$this->report();
		$this->report( '2026-06-02' );
		$this->assertCount( 8, $this->queries );
	}

	public function test_revoked_access_or_incomplete_import_blocks_warm_cache(): void {
		$this->report();
		foreach ( array( 'manage_woocommerce', 'view_woocommerce_reports' ) as $cap ) {
			$this->denied = $cap;
			$this->assert_unavailable();
		}
		$this->denied = '';
		$this->history['is_importing'] = true;
		$this->assert_unavailable();
		$this->history['is_importing'] = false;
		$this->sync['failed_count'] = 1;
		$this->assert_unavailable();
		$this->sync['failed_count'] = 0;
		$this->sync['import_in_progress_or_due'] = true;
		$this->assert_unavailable();
		$this->assertCount( 1, $this->queries );
	}

	public function test_errors_and_invalid_payloads_are_never_cached_as_zero(): void {
		$this->status = 403;
		$this->assert_unavailable();
		$this->status = 200;
		$empty = $this->data;
		$this->data = array();
		$this->assert_unavailable();
		$this->data = $empty;
		$this->data['totals']['orders_count'] = -1;
		$this->assert_unavailable();
		$this->data = $empty;
		$this->data['totals']['net_revenue'] = 10;
		$this->assert_unavailable();
		$this->data['intervals'][] = array( 'interval' => '2026-06-01', 'subtotals' => array( 'net_revenue' => 'bad' ) );
		$this->assert_unavailable();
		$this->data = $empty;
		$this->assertSame( 0.0, $this->report()['net'] );
		$this->assertCount( 6, $this->queries );
	}

	public function test_completed_partial_import_does_not_imply_older_days_are_empty(): void {
		$this->history['imported_from'] = '2026-06-02 00:00:00';
		$this->assert_unavailable();
		$this->assertSame( array(), $this->queries );
		$this->history['imported_from'] = '2026-06-01 00:00:00';
		$this->assertSame( 0, $this->report()['orders'] );
		$this->history['imported_from'] = -1;
		$this->assertSame( 0, $this->report()['orders'] );
	}

	private function assert_unavailable(): void {
		try {
			$this->report();
			$this->fail( 'Expected unavailable report.' );
		} catch ( RuntimeException $error ) {
			$this->assertNotSame( '', $error->getMessage() );
		}
	}
}
