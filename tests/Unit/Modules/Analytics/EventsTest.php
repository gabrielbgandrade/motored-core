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

	/** Server-only transaction events stay blocked; dual-transport purchase strips monetary fields in browser. */
	public function test_transaction_contract(): void {
		foreach ( array( 'purchase_item', 'refund', 'order_created', 'order_cancelled' ) as $name ) {
			self::assertSame( 'server', Events::catalog()[ $name ]['transport'] );
			self::assertNull( Events::browser_schema( $name ) );
			Events::publish( $name, array( 'transaction_ref' => 'reference' ) );
		}
		self::assertSame( array(), Events::drain() );

		self::assertSame( 'both', Events::catalog()['purchase']['transport'] );
		$browser_purchase = Events::browser_schema( 'purchase' );
		self::assertNotNull( $browser_purchase );
		self::assertArrayHasKey( 'transaction_ref', $browser_purchase['required'] );
		foreach ( array( 'revenue', 'order_value', 'shipping_value', 'discount_value', 'tax_value' ) as $money_key ) {
			self::assertArrayNotHasKey( $money_key, $browser_purchase['optional'] );
			self::assertArrayNotHasKey( $money_key, $browser_purchase['required'] );
		}

		$this->fake_storage();
		$this->options['motored_analytics'] = array(
			'enabled'       => 'yes',
			'custom_events' => 'yes',
			'ecommerce'     => 'yes',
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
				'REQUEST_URI'     => '/checkout/order-received/1/',
				'HTTP_HOST'       => 'shop.example.test',
				'HTTP_USER_AGENT' => 'Mozilla/5.0',
			);
			Events::publish(
				'purchase',
				array(
					'transaction_ref' => 'reference',
					'currency'        => 'ARS',
					'revenue'         => 1000,
					'order_value'     => 1000,
					'shipping_value'  => 100,
					'discount_value'  => 50,
					'tax_value'       => 200,
					'items_count'     => 2,
				)
			);
			self::assertSame(
				array(
					array(
						'name' => 'purchase',
						'data' => array(
							'transaction_ref' => 'reference',
							'currency'        => 'ARS',
							'items_count'     => 2,
						),
					),
				),
				Events::drain()
			);
		} finally {
			$_SERVER = $server;
		}

		self::assertSame(
			array( 'transaction_ref' => 'reference', 'refund_value' => 10.5 ),
			Events::normalize(
				'refund',
				array( 'transaction_ref' => 'reference', 'refund_value' => 10.5, 'ignored' => true )
			)
		);
		self::assertSame(
			array( 'transaction_ref' => 'reference', 'revenue' => 1500 ),
			Events::normalize(
				'purchase',
				array( 'transaction_ref' => 'reference', 'revenue' => 1500 )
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

	/** A search page event says what the text asked for, beyond the raw term. */
	public function test_search_context_reads_the_intent_of_the_text(): void {
		$this->fake_storage();
		\Motored\Core\Modules\CatalogFilters\SearchBikeSuggest::reset();
		self::assertSame( array( 'search_intent' => 'size' ), WooCommerce::search_context( 'cubierta 120/70-17' ) );
		self::assertSame( array( 'search_intent' => 'kit' ), WooCommerce::search_context( '120/70-17 + 160/60-17' ) );
		self::assertSame(
			array(
				'search_intent' => 'usage',
				'usage'         => 'dual',
			),
			WooCommerce::search_context( 'cubiertas doble propósito' )
		);
		self::assertSame(
			array(
				'search_intent' => 'text',
				'usage'         => 'knobby',
			),
			WooCommerce::search_context( 'interceptor con tacos' )
		);
		$schema = Events::catalog()['search_abandon'];
		self::assertSame( array( 'source' => 'string' ), $schema['required'] );
		self::assertArrayHasKey( 'search_intent', Events::catalog()['search']['optional'] );
		self::assertArrayHasKey( 'catalog_type', Events::catalog()['view_item_list']['optional'] );
		self::assertArrayHasKey( 'tire_size', Events::catalog()['view_item_list']['optional'] );
		self::assertArrayHasKey( 'catalog_type', Events::catalog()['result_count']['optional'] );
		self::assertArrayHasKey( 'tire_size', Events::catalog()['result_count']['optional'] );
		self::assertArrayHasKey( 'catalog_type', Events::catalog()['compatibility_search']['optional'] );
		self::assertArrayHasKey( 'tire_size', Events::catalog()['compatibility_search']['optional'] );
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

	/** Google sign-in events carry only the method; identity data never passes the allowlist. */
	public function test_google_sign_in_events_carry_only_the_method(): void {
		foreach ( array( 'login', 'sign_up' ) as $name ) {
			self::assertSame( 'browser', Events::catalog()[ $name ]['transport'] );
			self::assertSame( 'modules', Events::catalog()[ $name ]['group'] );
			self::assertSame(
				array( 'method' => 'google' ),
				Events::normalize( $name, array( 'method' => 'google', 'email' => 'someone@example.test', 'sub' => '123' ) )
			);
			self::assertNull( Events::normalize( $name, array() ) );
		}
	}

	/** Enriched module events accept only allowlisted public catalog and coarse shipping dimensions. */
	public function test_module_event_schemas_accept_public_dimensions(): void {
		self::assertSame(
			array( 'type' => 'trending_size', 'value' => '120/70-17', 'source' => 'header' ),
			Events::normalize( 'search_suggestion_select', array( 'type' => 'trending_size', 'value' => '120/70-17', 'source' => 'header', 'query' => 'ignored' ) )
		);
		self::assertSame(
			array( 'changes' => 1, 'mode' => 'instant', 'facet' => 'brand', 'value' => 'pirelli' ),
			Events::normalize( 'filter_add', array( 'changes' => 1, 'mode' => 'instant', 'facet' => 'brand', 'value' => 'pirelli' ) )
		);
		self::assertSame(
			array( 'product_id' => 42, 'moto' => 'honda-cb190r-2022', 'fits' => true ),
			Events::normalize( 'compatibility_check', array( 'product_id' => 42, 'moto' => 'honda-cb190r-2022', 'fits' => true ) )
		);
		self::assertSame(
			array( 'moto' => 'honda-cb190r-2022', 'source' => 'drawer' ),
			Events::normalize( 'garage_switch', array( 'moto' => 'honda-cb190r-2022', 'source' => 'drawer' ) )
		);
		self::assertSame(
			array( 'moto' => 'honda-cb190r-2022' ),
			Events::normalize( 'garage_remove', array( 'moto' => 'honda-cb190r-2022' ) )
		);
		self::assertSame(
			array( 'has_delivery' => true, 'destination_region' => 'AR-C', 'has_free_shipping' => true, 'has_pickup' => true, 'source' => 'header' ),
			Events::normalize(
				'shipping_location_set',
				array( 'has_delivery' => true, 'destination_region' => 'AR-C', 'has_free_shipping' => true, 'has_pickup' => true, 'source' => 'header', 'postcode' => '1425' )
			)
		);
		self::assertSame( array(), Events::normalize( 'shipping_location_clear', array( 'postcode' => '1425' ) ) );
		self::assertSame(
			array( 'product_id' => 42, 'destination_region' => 'AR-B', 'options_count' => 2, 'has_free_shipping' => false, 'has_pickup' => true ),
			Events::normalize(
				'shipping_quote_success',
				array( 'product_id' => 42, 'destination_region' => 'AR-B', 'options_count' => 2, 'has_free_shipping' => false, 'has_pickup' => true )
			)
		);
	}

	/** Search events carry source/kind/kit_sizes so finder, home box and search page can be told apart. */
	public function test_search_events_distinguish_source_and_kind(): void {
		self::assertSame(
			array( 'tire_size' => '120/80-18 + 90/90-21', 'source' => 'finder', 'kind' => 'kit', 'kit_sizes' => '120/80-18 + 90/90-21' ),
			Events::normalize(
				'size_search',
				array( 'source' => 'finder', 'kind' => 'kit', 'kit_sizes' => '120/80-18 + 90/90-21', 'tire_size' => '120/80-18 + 90/90-21', 'extra' => 'x' )
			)
		);
		self::assertSame(
			array( 'width' => '120', 'rim' => '18', 'source' => 'search', 'kind' => 'size' ),
			Events::normalize( 'size_search', array( 'width' => '120', 'profile' => '', 'rim' => '18', 'source' => 'search', 'kind' => 'size' ) )
		);
		self::assertSame( array( 'source' => 'finder', 'kind' => 'kit' ), Events::normalize( 'size_search', array( 'source' => 'finder', 'kind' => 'kit', 'kit_sizes' => '+120/80-18' ) ) );
		self::assertSame( array(), Events::normalize( 'size_search', array( 'tire_size' => '=120/80-18', 'kit_sizes' => '-1' ) ) );
		self::assertSame(
			array( 'moto' => 'honda-cb190r-2022', 'source' => 'finder', 'position' => 'rear' ),
			Events::normalize( 'moto_select', array( 'moto' => 'honda-cb190r-2022', 'source' => 'finder', 'position' => 'rear', 'other' => 1 ) )
		);
		self::assertSame(
			array( 'search_term' => 'xr 150', 'source' => 'finder', 'moto' => 'honda-xr150' ),
			Events::normalize( 'search_no_results', array( 'search_term' => 'xr 150', 'source' => 'finder', 'moto' => 'honda-xr150', 'q' => 'x' ) )
		);
		self::assertSame(
			array( 'results_count' => 0, 'source' => 'search_page' ),
			Events::normalize( 'search', array( 'results_count' => 0, 'source' => 'search_page' ) )
		);
		self::assertSame( array( 'tab' => 'moto' ), Events::normalize( 'finder_open', array( 'tab' => 'moto', 'x' => 1 ) ) );
		self::assertNull( Events::normalize( 'finder_open', array() ) );
		self::assertNull( Events::normalize( 'finder_open', array( 'tab' => '' ) ) );
	}

	/** Sanitized search terms allow product/brand/size queries and scrub PII-like inputs. */
	public function test_search_term_scrubs_pii_and_keeps_catalog_queries(): void {
		self::assertSame( 'pirelli angel', WooCommerce::search_term( '  Pirelli   Angel ' ) );
		self::assertSame( '120 70 17', WooCommerce::search_term( '120 70 17' ) );
		self::assertSame( '120/70-17', WooCommerce::search_term( '120/70-17' ) );
		self::assertSame( 'honda cb 190 2022', WooCommerce::search_term( 'Honda CB 190 2022' ) );
		self::assertNull( WooCommerce::search_term( 'a' ) );
		self::assertNull( WooCommerce::search_term( 'customer@example.test' ) );
		self::assertNull( WooCommerce::search_term( '+54 11 4567 8910' ) );
		self::assertNull( WooCommerce::search_term( '30-12345678-9' ) );
		self::assertNull( WooCommerce::search_term( '54588718' ) );
		self::assertNull( WooCommerce::search_term( 'https://example.test/p' ) );
		self::assertNull( WooCommerce::search_term( '=IMPORTXML()' ) );
		self::assertSame(
			array( 'results_count' => 4, 'search_term' => 'pirelli angel' ),
			Events::normalize( 'search', array( 'results_count' => 4, 'search_term' => 'pirelli angel' ) )
		);
		self::assertSame(
			array( 'search_term' => 'cubierta xr 150' ),
			Events::normalize( 'search_no_results', array( 'search_term' => 'cubierta xr 150' ) )
		);
	}
}
