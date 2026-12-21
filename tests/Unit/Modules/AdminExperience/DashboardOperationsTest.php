<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

use Automattic\WooCommerce\Utilities\OrderUtil;
use Brain\Monkey\Functions;
use Motored\Core\Modules\AdminExperience\DashboardOperations;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use RuntimeException;

final class DashboardOperationsTest extends TestCase {

	public static function missing_capabilities(): iterable {
		foreach ( array( 'manage_woocommerce', 'edit_shop_orders', 'edit_others_shop_orders' ) as $cap ) {
			yield array( 'statuses', $cap );
			yield array( 'recent', $cap );
		}
		foreach ( array( 'manage_woocommerce', 'edit_products', 'edit_others_products', 'read_private_products', 'view_woocommerce_reports' ) as $cap ) {
			yield array( 'inventory', $cap );
		}
	}

	#[DataProvider( 'missing_capabilities' )]
	public function test_access_denied_before_queries( string $method, string $missing ): void {
		Functions\when( 'current_user_can' )->alias( static fn( $cap ) => $cap !== $missing );
		foreach ( array( 'wc_get_orders', 'wc_get_order_statuses', 'wc_get_products', 'rest_do_request' ) as $query ) {
			Functions\expect( $query )->never();
		}
		$this->expectException( RuntimeException::class );
		DashboardOperations::$method();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_order_links_follow_native_screen_and_status_parameters(): void {
		Functions\when( 'admin_url' )->alias( static fn( $path ) => '/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias( static fn( $key, $value, $url ) => "$url&$key=$value" );
		Functions\expect( 'wc_get_page_screen_id' )->with( 'shop-order' )->times( 4 )
			->andReturn( 'shop_order', 'shop_order', 'woocommerce_page_wc-orders', 'admin_page_wc-orders' );
		self::assertSame( '/wp-admin/edit.php?post_type=shop_order', DashboardOperations::orders_url() );
		self::assertSame( '/wp-admin/edit.php?post_type=shop_order&post_status=wc-packed', DashboardOperations::orders_url( 'packed' ) );
		self::assertSame( '/wp-admin/admin.php?page=wc-orders', DashboardOperations::orders_url() );
		self::assertSame( '/wp-admin/admin.php?page=wc-orders&status=wc-packed', DashboardOperations::orders_url( 'wc-packed' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_registered_custom_and_empty_statuses_are_included(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wc_get_order_statuses' )->justReturn( array( 'wc-processing' => 'Processing', 'wc-packed' => 'Packed' ) );
		\Mockery::mock( 'alias:' . OrderUtil::class )->shouldReceive( 'get_count_for_type' )->once()->with( 'shop_order' )
			->andReturn( array( 'trash' => 9, 'wc-packed' => '8', 'wc-processing' => 0, 'wc-obsolete' => 12 ) );
		self::assertSame( array( 'wc-processing' => 0, 'wc-packed' => 8 ), DashboardOperations::statuses() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_order_count_exception_reaches_the_widget(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wc_get_order_statuses' )->justReturn( array( 'wc-packed' => 'Packed' ) );
		\Mockery::mock( 'alias:' . OrderUtil::class )->shouldReceive( 'get_count_for_type' )->once()->with( 'shop_order' )
			->andThrow( new RuntimeException( 'Order storage unavailable.' ) );
		$this->expectException( RuntimeException::class );
		$this->expectExceptionMessage( 'Order storage unavailable.' );
		DashboardOperations::statuses();
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_missing_registered_status_is_not_reported_as_zero(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wc_get_order_statuses' )->justReturn( array( 'wc-packed' => 'Packed' ) );
		\Mockery::mock( 'alias:' . OrderUtil::class )->shouldReceive( 'get_count_for_type' )->once()->with( 'shop_order' )
			->andReturn( array( 'trash' => 1 ) );
		$this->expectException( RuntimeException::class );
		DashboardOperations::statuses();
	}

	public function test_recent_only_returns_editable_orders_in_newest_first_order(): void {
		$orders = array();
		foreach ( array( 81, 80, 77 ) as $id ) {
			$order = \Mockery::mock( 'WC_Order' );
			$order->shouldReceive( 'get_id' )->andReturn( $id );
			$orders[] = $order;
			Functions\expect( 'current_user_can' )->once()->with( 'edit_shop_order', $id )->andReturn( 80 !== $id );
		}
		foreach ( array( 'manage_woocommerce', 'edit_shop_orders', 'edit_others_shop_orders' ) as $cap ) {
			Functions\expect( 'current_user_can' )->with( $cap )->andReturn( true );
		}
		Functions\expect( 'wc_get_orders' )->once()->andReturnUsing(
			static function ( $args ) use ( $orders ) {
				self::assertSame( 'shop_order', $args['type'] );
				self::assertSame( 5, $args['limit'] );
				self::assertSame( 'date', $args['orderby'] );
				self::assertSame( 'DESC', $args['order'] );
				return $orders;
			}
		);
		self::assertSame( array( $orders[0], $orders[2] ), DashboardOperations::recent() );
	}

	public static function stock_reports(): iterable {
		yield 'products and variations' => array( true, 200, 3, 3 );
		yield 'real zero' => array( true, 200, 0, 0 );
		yield 'management disabled' => array( false, 200, 3, null );
		yield 'missing report' => array( true, 404, 3, null );
		yield 'invalid report' => array( true, 200, -1, null );
	}

	#[DataProvider( 'stock_reports' )]
	public function test_stock_counts_keep_variable_parent_separate_from_analytics( bool $enabled, int $status, int $low, ?int $expected ): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'get_option' )->with( 'woocommerce_manage_stock' )->andReturn( $enabled ? 'yes' : 'no' );
		Functions\expect( 'wc_get_products' )->times( 3 )->andReturnUsing(
			static function ( $args ) {
				self::assertSame( 'publish', $args['status'] );
				self::assertTrue( $args['paginate'] );
				self::assertSame( 'ids', $args['return'] );
				self::assertSame( 1, $args['limit'] );
				// Simulate WC's default product types: a variable parent, two children and a simple product.
				$types = $args['type'] ?? array( 'simple', 'variable', 'grouped', 'external' );
				$items = array(
					array( 'variable', 'instock' ),
					array( 'variation', 'outofstock' ),
					array( 'variation', 'onbackorder' ),
					array( 'simple', 'outofstock' ),
				);
				$matches = array_filter(
					$items,
					static fn( $item ) => in_array( $item[0], (array) $types, true ) && ( $args['stock_status'] ?? $item[1] ) === $item[1]
				);
				return (object) array( 'total' => count( $matches ) );
			}
		);
		if ( $enabled ) {
			$response = \Mockery::mock();
			$response->shouldReceive( 'get_status' )->andReturn( $status );
			$response->shouldReceive( 'get_data' )->andReturn( array( 'totals' => array( 'lowstock' => $low ) ) );
			Functions\expect( 'rest_do_request' )->once()->with( '/wc-analytics/reports/stock/stats' )->andReturn( $response );
		} else {
			Functions\expect( 'rest_do_request' )->never();
		}
		self::assertSame(
			array( 'published' => 2, 'outofstock' => 1, 'lowstock' => $expected, 'onbackorder' => 0 ),
			DashboardOperations::inventory()
		);
	}

	public function test_missing_product_total_is_not_reported_as_zero(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wc_get_products' )->justReturn( array() );
		$this->expectException( RuntimeException::class );
		DashboardOperations::inventory();
	}
}
