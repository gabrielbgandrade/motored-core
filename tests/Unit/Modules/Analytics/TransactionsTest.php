<?php

namespace Motored\Core\Tests\Unit\Modules\Analytics;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Motored\Core\Modules\Analytics\TransactionData;
use Motored\Core\Modules\Analytics\Transactions;
use Motored\Core\Support\Options;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

// Brain Monkey's once-defined AS stubs must not leak to tests for the missing scheduler.
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class TransactionsTest extends TestCase {

	private const WEBSITE = '12345678-1234-4234-8234-123456789abc';
	private const BASE = 'https://analytics.example.com';

	private array $locks = array();
	private array $settings;
	private array $meta;
	private array $actions = array();
	private array $posts = array();
	private array $errors = array();
	private array $lines = array();
	private int $http_status = 200;
	private int $id = 42;
	private string $status = 'processing';
	private string $gateway = 'bacs';
	private string $origin = 'checkout';
	private string $total = '26000.00';
	private \WC_Order $order;
	private mixed $previous_db;

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Options::reset();
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
		$this->settings = array(
			'enabled' => 'yes',
			'custom_events' => 'yes',
			'ecommerce' => 'yes',
			'revenue' => 'yes',
			'website_id' => self::WEBSITE,
			'base_url' => self::BASE,
		);
		$this->meta = array(
			'_motored_analytics_grant' => array(
				'target' => hash( 'sha256', self::BASE . "\n" . self::WEBSITE ),
				'host' => 'shop.example.com',
				'environment' => 'production',
				'registered' => false,
				'revenue' => true,
			),
		);

		Functions\when( 'get_option' )->alias( fn() => $this->settings );
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.example.com' );
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'wp_salt' )->justReturn( 'test-only-salt' );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( string $str ) => $str );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'get_transient' )->justReturn( array( 'v' => 'test-version' ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( static fn( $response ) => $response['status'] );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( json_encode( array( 'sessionId' => self::WEBSITE, 'visitId' => self::WEBSITE ) ) );
		Functions\when( 'wp_safe_remote_post' )->alias(
			function ( $url, $args ) {
				$this->posts[] = json_decode( $args['body'], true )['payload'];
				return array( 'status' => $this->http_status );
			}
		);
		Functions\when( 'set_transient' )->alias(
			function ( $name, $value ) {
				$this->errors[] = $value['v'];
				return true;
			}
		);
		Functions\when( 'as_schedule_single_action' )->alias(
			function ( $time, $hook, $args, $group ) {
				self::assertSame( 'motored-core', $group );
				self::assertSame( 'motored_analytics_transaction', $hook );
				$this->actions[] = array( 'time' => $time, 'args' => $args );
				return count( $this->actions );
			}
		);

		$this->previous_db = $GLOBALS['wpdb'] ?? null;
		$db = \Mockery::mock();
		$db->options = 'wp_options';
		$db->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, $table, $name ) => $name );
		$db->shouldReceive( 'query' )->andReturnUsing(
			function ( $name ) {
				if ( isset( $this->locks[ $name ] ) ) {
					return 0;
				}
				$this->locks[ $name ] = true;
				return 1;
			}
		);
		$GLOBALS['wpdb'] = $db;
		Functions\when( 'delete_option' )->alias(
			function ( $name ) {
				unset( $this->locks[ $name ] );
				return true;
			}
		);

		$this->order = \Mockery::mock( 'WC_Order' );
		$this->order->shouldReceive( 'get_id' )->andReturnUsing( fn() => $this->id );
		$this->order->shouldReceive( 'get_created_via' )->andReturnUsing( fn() => $this->origin );
		$this->order->shouldReceive( 'get_status' )->andReturnUsing( fn() => $this->status );
		$this->order->shouldReceive( 'get_payment_method' )->andReturnUsing( fn() => $this->gateway );
		$this->order->shouldReceive( 'get_customer_id' )->andReturn( 0 );
		$this->order->shouldReceive( 'read_meta_data', 'save_meta_data' );
		$this->order->shouldReceive( 'get_meta' )->andReturnUsing( fn( $key ) => $this->meta[ $key ] ?? '' );
		$this->order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ) {
				$this->meta[ $key ] = $value;
			}
		);
		$this->order->shouldReceive( 'get_currency' )->andReturn( 'ARS' );
		$this->order->shouldReceive( 'get_total' )->andReturnUsing( fn() => $this->total );
		$this->order->shouldReceive( 'get_shipping_total' )->andReturn( '1500.00' );
		$this->order->shouldReceive( 'get_discount_total' )->andReturn( '500.00' );
		$this->order->shouldReceive( 'get_total_tax' )->andReturn( '1000.00' );
		$this->order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$this->order->shouldReceive( 'get_items' )->andReturnUsing( fn() => $this->lines );
		$this->order->shouldReceive( 'get_item_count' )->andReturn( 0 );
		Functions\when( 'wc_get_order' )->alias( fn( $id ) => 42 === $id ? $this->order : false );
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->previous_db;
		Options::reset();
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_manual_and_async_paid_signals_queue_only_and_deliver_once(): void {
		Transactions::classic_processed( 42, array( 'billing_email' => 'not-collected@example.com' ), $this->order );
		Transactions::status_changed( 42, 'on-hold', 'processing', $this->order );
		Transactions::payment_complete( 42 );
		self::assertSame( array(), $this->posts );
		self::assertSame( array( 'order_created', 'purchase', 'purchase' ), array_column( array_column( $this->actions, 'args' ), 1 ) );

		Transactions::run( 42, 'purchase', 0, 0 );
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertCount( 1, $this->posts );
		$data = $this->posts[0]['data'];
		self::assertEquals( 26000.00, $data['revenue'] );
		self::assertSame( 'unattributed', $data['attribution'] );
		self::assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', $data['transaction_ref'] );
		self::assertStringNotContainsString( 'billing', json_encode( $this->posts[0] ) );
		self::assertSame( 'sent', $this->meta['_motored_analytics_purchase']['status'] );
	}

	public function test_failed_unpaid_cod_and_test_orders_cannot_generate_revenue(): void {
		$this->status = 'failed';
		Transactions::run( 42, 'purchase', 0, 0 );
		$this->status = 'processing';
		$this->gateway = 'cod';
		Transactions::payment_complete( 42 );
		Transactions::run( 42, 'purchase', 0, 0 );
		$this->status = 'completed';
		self::assertTrue( TransactionData::paid( $this->order ) );
		$this->meta['_wcpay_mode'] = 'test';
		Transactions::run( 42, 'purchase', 0, 0 );
		unset( $this->meta['_wcpay_mode'] );
		$this->origin = 'admin';
		Transactions::run( 42, 'purchase', 0, 0 );
		$this->origin = 'checkout';
		unset( $this->meta['_motored_analytics_grant'] );
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertSame( array(), $this->actions );
		self::assertSame( array(), $this->posts );
	}

	public function test_generic_429_is_ambiguous_terminal_no_resend(): void {
		$this->http_status = 429;
		$key = '_motored_analytics_purchase';
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertSame( 'ambiguous', $this->meta[ $key ]['status'] );
		self::assertCount( 1, $this->actions, 'Arm the watchdog before making the HTTP attempt.' );
		// A generic 429 is terminal: no second POST even if the watchdog fires again.
		$this->meta[ $key ]['due'] = time() - 1;
		Transactions::run( ...$this->actions[0]['args'] );
		self::assertCount( 1, $this->posts );
		self::assertSame( 'ambiguous', $this->meta[ $key ]['status'] );
	}

	public function test_ambiguous_http_and_stranded_attempt_never_resend(): void {
		$this->http_status = 503;
		Transactions::run( 42, 'purchase', 0, 0 );
		Transactions::run( ...$this->actions[0]['args'] );
		self::assertSame( 'ambiguous', $this->meta['_motored_analytics_purchase']['status'] );
		self::assertCount( 1, $this->posts );

		$this->meta['_motored_analytics_purchase']['status'] = 'inflight';
		$this->meta['_motored_analytics_purchase']['due'] = time() - 1;
		Transactions::run( ...$this->actions[0]['args'] );
		self::assertCount( 1, $this->posts );
		self::assertSame( array( 'ambiguous', 'ambiguous' ), $this->errors );
	}

	public function test_destination_change_and_disabled_revenue_are_respected(): void {
		$this->settings['base_url'] = 'https://other.example.com';
		Transactions::run( 42, 'purchase', 0, 0 );
		Options::reset();
		$this->settings['base_url'] = self::BASE;
		$this->settings['revenue'] = 'no';
		Transactions::run( 42, 'purchase', 0, 0 );
		Transactions::run( 42, 'order_created', 0, 0 );
		self::assertSame( array( 'purchase', 'order_created' ), array_column( $this->posts, 'name' ) );
		self::assertArrayNotHasKey( 'revenue', $this->posts[0]['data'] );
		self::assertArrayNotHasKey( 'order_value', $this->posts[0]['data'] );
	}

	public function test_zero_value_purchase_still_counts_without_revenue(): void {
		$this->total = '0.00';
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertSame( array( 'purchase' ), array_column( $this->posts, 'name' ) );
		self::assertArrayNotHasKey( 'revenue', $this->posts[0]['data'] );
	}

	public function test_a_queued_order_cannot_cross_wordpress_environments(): void {
		$this->settings['nonproduction'] = 'yes';
		Functions\when( 'wp_get_environment_type' )->justReturn( 'staging' );
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertSame( array(), $this->posts );
	}

	public function test_distinct_refunds_are_sent_once_after_the_original_purchase(): void {
		$first = \Mockery::mock( 'WC_Order_Refund' );
		$first->shouldReceive( 'get_parent_id' )->andReturn( 42 );
		$first->shouldReceive( 'get_amount' )->andReturn( '4500.00' );
		$second = \Mockery::mock( 'WC_Order_Refund' );
		$second->shouldReceive( 'get_parent_id' )->andReturn( 42 );
		$second->shouldReceive( 'get_amount' )->andReturn( '21500.00' );
		Functions\when( 'wc_get_order' )->alias(
			fn( $id ) => match ( $id ) {
				42 => $this->order,
				51 => $first,
				52 => $second,
				default => false,
			}
		);
		Transactions::run( 42, 'refund', 51, 0 );
		self::assertSame( array(), $this->posts );
		self::assertSame( array( 42, 'refund', 51, 1 ), $this->actions[0]['args'] );
		$this->status = 'refunded';
		Transactions::run( 42, 'purchase', 0, 0 );
		Transactions::run( ...$this->actions[0]['args'] );
		Transactions::run( 42, 'refund', 51, 0 );
		Transactions::run( 42, 'refund', 52, 0 );
		self::assertSame( array( 'purchase', 'refund', 'refund' ), array_column( $this->posts, 'name' ) );
		self::assertSame( $this->posts[0]['data']['transaction_ref'], $this->posts[1]['data']['transaction_ref'] );
		self::assertNotSame( $this->posts[1]['data']['refund_ref'], $this->posts[2]['data']['refund_ref'] );
		self::assertEquals( 4500, $this->posts[1]['data']['refund_value'] );
		self::assertEquals( 21500, $this->posts[2]['data']['refund_value'] );
		self::assertArrayNotHasKey( 'revenue', $this->posts[2]['data'] );
	}

	public function test_existing_claim_prevents_a_second_worker_from_sending(): void {
		$this->locks[ 'motored_analytics_lock_' . md5( '42:purchase:1' ) ] = true;
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertSame( array(), $this->posts );
		self::assertSame( array(), $this->actions );
	}

	public function test_blocks_does_not_grant_drafts_or_retry_existing_orders(): void {
		$this->origin = 'store-api';
		unset( $this->meta['_motored_analytics_grant'] );
		Transactions::blocks_processed( $this->order );
		self::assertArrayNotHasKey( '_motored_analytics_grant', $this->meta );
		Functions\when( 'is_admin' )->justReturn( true );
		$this->status = 'pending';
		Transactions::status_changed( 42, 'checkout-draft', 'pending', $this->order );
		Transactions::blocks_processed( $this->order );
		self::assertSame( array( 'denied' => true ), $this->meta['_motored_analytics_grant'] );
		Transactions::status_changed( 42, 'failed', 'pending', $this->order );
		Transactions::blocks_processed( $this->order );
		self::assertSame( array( 'denied' => true ), $this->meta['_motored_analytics_grant'] );
		self::assertSame( array(), $this->actions );
	}

	public function test_checkout_diagnostics_do_not_propagate_internal_exceptions(): void {
		$this->origin = 'store-api';
		Transactions::status_changed( 42, 'checkout-draft', 'pending', $this->order );
		$GLOBALS['wpdb'] = \Mockery::mock();
		$GLOBALS['wpdb']->options = 'wp_options';
		$GLOBALS['wpdb']->shouldReceive( 'prepare' )->andThrow( new \RuntimeException( 'secret' ) );
		Transactions::blocks_processed( $this->order );
		self::assertSame( array( 'storage' ), $this->errors );
		self::assertSame( array(), $this->actions );
	}

	public function test_checkout_grants_store_no_buyer_data_for_classic_and_blocks(): void {
		$server = $_SERVER;
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_unslash' )->alias( static fn( $value ) => $value );
		Functions\when( 'is_customize_preview' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'roles' => array() ) );
		$expected = $this->meta['_motored_analytics_grant'];
		try {
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$_SERVER['REQUEST_URI'] = '/?wc-ajax=checkout';
			$_SERVER['HTTP_HOST'] = 'shop.example.com';
			$_SERVER['HTTP_USER_AGENT'] = 'browser fixture';
			unset( $this->meta['_motored_analytics_grant'] );
			$this->id = 0;
			Transactions::classic_grant( $this->order );
			self::assertSame( $expected, $this->meta['_motored_analytics_grant'] );

			$this->id = 42;
			$this->origin = 'store-api';
			unset( $this->meta['_motored_analytics_grant'] );
			$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout';
			Transactions::status_changed( 42, 'checkout-draft', 'pending', $this->order );
			Transactions::blocks_processed( $this->order );
			self::assertSame( $expected, $this->meta['_motored_analytics_grant'] );
			self::assertSame( array( 42, 'order_created', 0, 0 ), $this->actions[0]['args'] );
			self::assertSame( array(), $this->posts );
		} finally {
			$_SERVER = $server;
		}
	}

	public function test_items_are_queued_only_after_ack_and_once_per_line(): void {
		$line = \Mockery::mock( 'WC_Order_Item_Product' );
		$line->shouldReceive( 'get_id' )->andReturn( 81 );
		$line->shouldReceive( 'get_product_id' )->andReturn( 16 );
		$line->shouldReceive( 'get_variation_id' )->andReturn( 3 );
		$line->shouldReceive( 'get_quantity' )->andReturn( 2 );
		$line->shouldReceive( 'get_total' )->andReturn( '100.00' );
		$line->shouldReceive( 'get_product' )->andReturn( false );
		$line->shouldNotReceive( 'get_name' );
		$this->lines[81] = $line;

		Transactions::run( 42, 'purchase_item', 81, 0 );
		self::assertSame( array(), $this->posts );
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertSame( array( 42, 'purchase_item', 81, 0 ), $this->actions[1]['args'] );
		Transactions::run( ...$this->actions[1]['args'] );
		Transactions::run( ...$this->actions[1]['args'] );
		self::assertSame( array( 'purchase', 'purchase_item' ), array_column( $this->posts, 'name' ) );
		self::assertEquals( 50, $this->posts[1]['data']['unit_price'] );
		self::assertSame( 2, $this->posts[1]['data']['quantity'] );
	}

	public function test_frozen_confirmation_drives_purchase_and_items_after_later_edits(): void {
		$line = \Mockery::mock( 'WC_Order_Item_Product' );
		$line->shouldReceive( 'get_id' )->andReturn( 81 );
		$line->shouldReceive( 'get_product_id' )->andReturn( 16 );
		$line->shouldReceive( 'get_variation_id' )->andReturn( 0 );
		$line->shouldReceive( 'get_quantity' )->andReturn( 4 );
		$line->shouldReceive( 'get_total' )->andReturn( '24000.00' );
		$line->shouldReceive( 'get_product' )->andReturn( false );
		$this->lines[81] = $line;

		Transactions::payment_complete( 42 );
		self::assertTrue( $this->meta['_motored_analytics_grant:confirmation']['confirmed'] );
		// A later edit (line removed, total changed) must not alter the reported sale.
		$this->lines = array();
		$this->total = '1.00';
		Transactions::run( 42, 'purchase', 0, 0 );
		self::assertEquals( 26000.00, $this->posts[0]['data']['revenue'] );
		$items = array_values( array_filter( $this->actions, static fn( $a ) => 'purchase_item' === $a['args'][1] ) );
		self::assertSame( array( 42, 'purchase_item', 81, 0 ), $items[0]['args'] );
		Transactions::run( ...$items[0]['args'] );
		self::assertSame( array( 'purchase', 'purchase_item' ), array_column( $this->posts, 'name' ) );
		self::assertEquals( 6000, $this->posts[1]['data']['unit_price'] );
		self::assertSame( $this->posts[0]['data']['transaction_ref'], $this->posts[1]['data']['transaction_ref'] );
	}
}
