<?php
/**
 * Analytics allowlist and public search rules.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\Analytics;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Analytics\Events;
use Motored\Core\Modules\Analytics\WooCommerce;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Reject unqualified data; preserve only typed public dimensions.
 */
final class EventsTest extends TestCase {

	/** Reject invalid required fields and remove invalid and unlisted optional fields. */
	public function test_schema_normalizes_only_typed_properties(): void {
		self::assertNull( Events::normalize( 'unknown', array() ) );
		self::assertNull( Events::normalize( 'add_to_cart', array( 'product_id' => 1 ) ) );
		self::assertNull(
			Events::normalize( 'add_to_cart', array( 'product_id' => '1', 'quantity' => 2 ) )
		);
		self::assertSame(
			array( 'product_id' => 27, 'price' => 12.3457, 'in_stock' => false ),
			Events::normalize(
				'view_item',
				array(
					'product_id'   => 27,
					'price'        => 12.345678,
					'in_stock'     => false,
					'product_name' => ' =IMPORTXML()',
					'brand'        => 'https://example.test/path',
					'sku'          => 'someone@example.test',
					'variation_id' => 1e14,
					'product_model' => array( 'Nested' ),
					'email'         => 'someone@example.test',
				)
			)
		);
	}

	/** Transactions stay server-only, including when published by mistake. */
	public function test_transaction_contract(): void {
		foreach ( array( 'purchase', 'purchase_item', 'refund', 'order_created', 'order_cancelled' ) as $name ) {
			self::assertSame( 'server', Events::catalog()[ $name ]['transport'] );
			Events::publish( $name, array( 'transaction_ref' => 'reference' ) );
		}
		self::assertSame( array(), Events::drain() );
		self::assertSame(
			array( 'transaction_ref' => 'reference', 'refund_value' => 10.5 ),
			Events::normalize(
				'refund',
				array( 'transaction_ref' => 'reference', 'refund_value' => 10.5, 'ignored' => true )
			)
		);
		self::assertSame(
			array( 'transaction_ref' => 'reference' ),
			Events::normalize( 'purchase', array( 'transaction_ref' => 'reference', 'revenue' => INF, 'order_value' => 1e14 ) )
		);
	}

	/** The parser recognizes exact bounded sizes, not prefixes, phone or account-like tokens. */
	public function test_free_text_search_never_passes_through(): void {
		self::assertSame( '120/70-17', WooCommerce::search_size( '120/70ZR17' ) );
		self::assertSame( '4.10-18', WooCommerce::search_size( '4,10-18' ) );
		self::assertNull( WooCommerce::search_size( '120/70-17 Miles' ) );
		self::assertNull( WooCommerce::search_size( '+54 11 4567 8910' ) );
		self::assertNull( WooCommerce::search_size( '54588718' ) );
		self::assertNull( WooCommerce::search_size( 'customer@example.test' ) );
		self::assertNull( WooCommerce::search_size( '120/10-99' ) );
	}

	/** Eligible browser events alone get a bounded, one-time queue; DNT and disabled groups do not. */
	public function test_browser_queue_checks_privacy_and_group_and_drains_once(): void {
		$this->fake_storage();
		$this->options['motored_analytics'] = array(
			'enabled'       => 'yes',
			'custom_events' => 'yes',
			'search'        => 'yes',
		);
		foreach ( array( 'is_admin', 'wp_doing_cron', 'wp_doing_ajax', 'is_customize_preview', 'did_action' ) as $function ) {
			Functions\when( $function )->justReturn( false );
		}
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.example.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'roles' => array() ) );

		$server = $_SERVER;
		try {
			$_SERVER = array(
				'REQUEST_METHOD'  => 'GET',
				'REQUEST_URI'     => '/',
				'HTTP_HOST'       => 'shop.example.test',
				'HTTP_USER_AGENT' => 'Mozilla/5.0',
				'HTTP_DNT'        => '1',
			);
			Events::publish( 'search', array( 'results_count' => 1 ) );
			self::assertSame( array(), Events::drain() );
			unset( $_SERVER['HTTP_DNT'] );
			Events::publish( 'view_item', array( 'product_id' => 123 ) );
			self::assertSame( array(), Events::drain() );
			for ( $i = 0; $i < 40; ++$i ) {
				Events::publish( 'search', array( 'results_count' => $i, 'query' => 'Never transmit this' ) );
			}
			$events = Events::drain();
			self::assertCount( 32, $events );
			self::assertSame( array( 'name' => 'search', 'data' => array( 'results_count' => 0 ) ), $events[0] );
			self::assertSame( array(), Events::drain() );
		} finally {
			$_SERVER = $server;
		}
	}
}
