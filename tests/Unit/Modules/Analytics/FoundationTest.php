<?php

namespace Motored\Core\Tests\Unit\Modules\Analytics;

use Brain\Monkey\Functions;
use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Modules\Analytics\AnalyticsModule;
use Motored\Core\Modules\Analytics\CatalogContext;
use Motored\Core\Modules\Analytics\Eligibility;
use Motored\Core\Modules\Analytics\Events;
use Motored\Core\Modules\Analytics\Settings;
use Motored\Core\Modules\Analytics\StaffBrowser;
use Motored\Core\Modules\Analytics\Tracker;
use Motored\Core\Modules\Analytics\WooCommerce;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class FoundationTest extends TestCase {

	private array $globals;

	protected function setUp(): void {
		parent::setUp();
		$this->globals = array( $_SERVER, $_GET, $_COOKIE );
		$_SERVER = array(
			'REQUEST_URI'     => '/shop/',
			'REQUEST_METHOD'  => 'GET',
			'HTTP_HOST'       => 'shop.example.test',
			'HTTP_USER_AGENT' => 'Mozilla/5.0',
		);
		$_GET = $_COOKIE = array();
		$this->fake_storage();
		foreach ( array( 'is_admin', 'wp_doing_ajax', 'wp_doing_cron', 'is_customize_preview', 'is_ssl', 'is_user_logged_in', 'is_cart', 'is_checkout', 'is_account_page', 'is_wc_endpoint_url' ) as $function ) {
			Functions\when( $function )->justReturn( false );
		}
		Functions\when( 'WC' )->justReturn( (object) array( 'session' => null ) );
		Functions\when( 'home_url' )->justReturn( 'http://shop.example.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'roles' => array() ) );
		Events::drain();
	}

	protected function tearDown(): void {
		[ $_SERVER, $_GET, $_COOKIE ] = $this->globals;
		Events::drain();
		parent::tearDown();
	}

	public function test_staff_browsers_are_marked_out_also_while_logged_out(): void {
		StaffBrowser::register();
		self::assertNotFalse( has_action( 'wp_login', array( StaffBrowser::class, 'on_login' ) ) );
		self::assertNotFalse( has_action( 'admin_init', array( StaffBrowser::class, 'on_admin' ) ) );

		unset( $_COOKIE[ Eligibility::PRIVACY_COOKIE ] );
		self::assertTrue( StaffBrowser::should_mark( array( 'administrator' ) ) );
		self::assertTrue( StaffBrowser::should_mark( array( 'shop_manager' ) ) );
		self::assertFalse( StaffBrowser::should_mark( array( 'customer' ) ), 'customers stay measured' );
		self::assertFalse( StaffBrowser::should_mark( array() ), 'guests are never marked' );

		$_COOKIE[ Eligibility::PRIVACY_COOKIE ] = 'off';
		self::assertFalse( StaffBrowser::should_mark( array( 'administrator' ) ), 'already marked: no option read, no header' );

		// The marked browser, logged out (guest roles), is excluded by the server checks.
		Options::update( 'analytics', array( 'enabled' => 'yes' ) );
		self::assertFalse( Eligibility::allows() );
	}

	public function test_defaults_and_admin_capability(): void {
		Functions\when( 'is_admin' )->justReturn( true );
		( new AnalyticsModule() )->register();
		self::assertSame( 'manage_options', SectionRegistry::get( 'analytics' )['capability'] );
		self::assertSame( 'no', Settings::get()['enabled'] );
		self::assertSame( 'yes', Settings::get()['respect_gpc'] );
		self::assertFalse( has_action( 'wp_enqueue_scripts', array( Tracker::class, 'enqueue' ) ) );
	}

	public function test_destination_accepts_only_same_origin_https_script(): void {
		$settings = Settings::DEFAULTS;
		$settings['website_id'] = '7801d46c-afd2-424c-8680-4ea713b2002a';
		$settings['base_url'] = 'https://stats.example.test:443/analytics/';
		self::assertSame( 'https://stats.example.test/analytics/script.js', Settings::destination( $settings )['script'] );
		$settings['script_url'] = 'https://stats.example.test/asset.js';
		self::assertSame( $settings['script_url'], Settings::destination( $settings )['script'] );
		$settings['script_url'] = 'https://other.example.test/asset.js';
		self::assertNull( Settings::destination( $settings ) );
		$settings['script_url'] = 'https://stats.example.test/a.js?token=foo';
		self::assertNull( Settings::destination( $settings ) );
	}

	public function test_customer_request_and_privacy_checks(): void {
		Options::update( 'analytics', array( 'enabled' => 'yes' ) );
		self::assertTrue( Eligibility::allows() );
		self::assertFalse( Eligibility::roles_allowed( array( 'subscriber', 'shop_manager' ) ) );
		self::assertTrue( Eligibility::roles_allowed( array( 'customer' ) ) );
		$_SERVER['HTTP_DNT'] = '1';
		self::assertFalse( Eligibility::allows() );
		unset( $_SERVER['HTTP_DNT'] );
		$_SERVER['HTTP_SEC_GPC'] = '1';
		self::assertFalse( Eligibility::allows() );
		unset( $_SERVER['HTTP_SEC_GPC'] );
		$_COOKIE[ Eligibility::PRIVACY_COOKIE ] = 'off';
		Options::update( 'analytics', array( 'respect_dnt' => 'no', 'respect_gpc' => 'no' ) );
		self::assertFalse( Eligibility::allows(), 'Manual opt-out cannot be overridden by browser-signal switches.' );
		unset( $_COOKIE[ Eligibility::PRIVACY_COOKIE ] );
		Functions\when( 'apply_filters' )->justReturn( false );
		self::assertFalse( Eligibility::allows(), 'CMP veto.' );
	}

	public function test_only_real_same_origin_commerce_requests_allowed(): void {
		Options::update( 'analytics', array( 'enabled' => 'yes' ) );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_SERVER['REQUEST_URI'] = '/?wc-ajax=checkout';
		$_GET['wc-ajax'] = 'checkout';
		self::assertTrue( Eligibility::allows() );
		$_SERVER['HTTP_ORIGIN'] = 'https://foreign.example.test';
		self::assertFalse( Eligibility::allows() );
		unset( $_SERVER['HTTP_ORIGIN'], $_GET['wc-ajax'] );
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/store/v1/checkout';
		self::assertTrue( Eligibility::allows() );
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/orders';
		self::assertFalse( Eligibility::allows() );
		$_SERVER['REQUEST_URI'] = '/shop/';
		$_GET['uxb_iframe'] = '';
		self::assertFalse( Eligibility::allows() );
		unset( $_GET['uxb_iframe'] );
		$_SERVER['HTTP_SEC_PURPOSE'] = 'prefetch';
		self::assertFalse( Eligibility::allows() );
		unset( $_SERVER['HTTP_SEC_PURPOSE'] );
		$_SERVER['HTTP_HOST'] = 'staging.example.test';
		self::assertFalse( Eligibility::allows() );
	}

	public function test_shared_footer_can_only_contain_public_page_events(): void {
		Options::update( 'analytics', array( 'enabled' => 'yes', 'custom_events' => 'yes', 'ecommerce' => 'yes' ) );
		Functions\when( 'wp_script_is' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		$inline = '';
		Functions\when( 'wp_add_inline_script' )->alias( static function ( $handle, $data ) use ( &$inline ): void { $inline = $data; } );
		Events::publish( 'view_item', array( 'product_id' => 34 ) );
		Events::publish( 'add_to_cart', array( 'product_id' => 34, 'quantity' => 7 ) );
		Tracker::attach_events();
		self::assertStringContainsString( '"name":"view_item"', $inline );
		self::assertStringNotContainsString( 'add_to_cart', $inline );

		$_COOKIE['wp_woocommerce_session_test'] = 'visitor-session';
		Events::publish( 'add_to_cart', array( 'product_id' => 34, 'quantity' => 7 ) );
		Tracker::attach_events();
		self::assertStringNotContainsString( '"name":"add_to_cart"', $inline, 'A session cookie alone is not proof that the response was marked private.' );
		self::assertStringNotContainsString( 'visitor-session', $inline );
	}

	public function test_catalog_context_normalizes_urls_and_scrubs_titles(): void {
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		$state = FilterState::from_query(
			array(
				'filter_rodado'   => '17',
				'filter_perfil'   => '70',
				'filter_ancho'    => '150',
				'query_type_ancho' => 'or',
				'product_brand'   => 'pirelli,metzeler',
				'email'           => 'juan@example.com',
				'phone'           => '1155667788',
				'token'           => 'secret123',
				'unknown'         => 'ignored',
				'orderby'         => 'price',
			)
		);
		$query = CatalogContext::safe_query( $state, '', '', 2 );
		self::assertSame(
			'filter_ancho=150&filter_perfil=70&filter_rodado=17&orderby=price&paged=2&product_brand=metzeler,pirelli',
			$query
		);
		self::assertStringNotContainsString( 'email', $query );
		self::assertStringNotContainsString( 'phone', $query );
		self::assertStringNotContainsString( 'token', $query );
		self::assertStringNotContainsString( 'unknown', $query );

		$kit_state = FilterState::from_query( array( 'kit_medida' => '120/80-18+90/90-21' ) );
		self::assertSame( 'kit_medida=90/90-21%2B120/80-18', CatalogContext::safe_query( $kit_state, '' ) );

		self::assertSame( 'Kits de cubiertas 150/70-17 | Motored', CatalogContext::safe_title( 'Kits de cubiertas 150/70-17 | Motored' ) );
		self::assertSame( 'Kits de cubiertas para Benelli 302S 2021+ | Motored', CatalogContext::safe_title( 'Kits de cubiertas para Benelli 302S 2021+ | Motored' ) );
		self::assertSame( '', CatalogContext::safe_title( 'Buscar juan@example.com | Motored' ) );
		self::assertSame( '', CatalogContext::safe_title( 'Tel +54 11 4567 8910 | Motored' ) );
		self::assertSame( '', CatalogContext::safe_title( 'Pedido 12345678 | Motored' ) );
		self::assertSame( '', CatalogContext::safe_title( '=HYPERLINK("https://evil.test")' ) );
	}

	public function test_browser_schemas_expose_non_monetary_purchase_only(): void {
		Options::update(
			'analytics',
			array(
				'enabled'       => 'yes',
				'custom_events' => 'yes',
				'ecommerce'     => 'yes',
				'website_id'    => '7801d46c-afd2-424c-8680-4ea713b2002a',
				'base_url'      => 'https://stats.example.test',
			)
		);
		Functions\when( 'is_feed' )->justReturn( false );
		Functions\when( 'is_trackback' )->justReturn( false );
		Functions\when( 'is_robots' )->justReturn( false );
		Functions\when( 'is_favicon' )->justReturn( false );
		Functions\when( 'is_product' )->justReturn( false );
		Functions\when( 'is_singular' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'is_product_taxonomy' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( false );
		Functions\when( 'is_404' )->justReturn( false );
		Functions\when( 'is_home' )->justReturn( false );
		Functions\when( 'get_queried_object' )->justReturn( null );
		Functions\when( 'wp_register_script' )->justReturn( true );
		Functions\when( 'wp_enqueue_script' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		$inline = '';
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $data ) use ( &$inline ): void {
				$inline = $data;
			}
		);

		Tracker::enqueue();

		self::assertStringStartsWith( 'window.motoredAnalyticsConfig=', $inline );
		$json   = substr( $inline, strlen( 'window.motoredAnalyticsConfig=' ), -1 );
		$config = json_decode( $json, true );
		self::assertIsArray( $config );
		self::assertArrayHasKey( 'purchase', $config['schemas'] );
		self::assertArrayHasKey( 'transaction_ref', $config['schemas']['purchase']['required'] );
		foreach ( array( 'revenue', 'order_value', 'shipping_value', 'discount_value', 'tax_value' ) as $money_key ) {
			self::assertArrayNotHasKey( $money_key, $config['schemas']['purchase']['optional'] );
			self::assertArrayNotHasKey( $money_key, $config['schemas']['purchase']['required'] );
		}
		foreach ( array( 'purchase_item', 'refund', 'order_created', 'order_cancelled' ) as $server_only ) {
			self::assertArrayNotHasKey( $server_only, $config['schemas'] );
		}
	}

	public function test_order_received_route_uses_dedicated_mask(): void {
		$endpoint = '';
		Functions\when( 'is_wc_endpoint_url' )->alias(
			static function ( string $name = '' ) use ( &$endpoint ): bool {
				return '' === $name ? '' !== $endpoint : $name === $endpoint;
			}
		);
		Functions\when( 'is_checkout' )->justReturn( true );

		$endpoint = 'order-received';
		self::assertSame(
			array(
				'path'     => '/checkout/order-received',
				'url'      => '/checkout/order-received',
				'title'    => '',
				'verified' => false,
			),
			Tracker::route()
		);

		$endpoint = 'order-pay';
		self::assertSame( '/checkout', Tracker::route()['path'] );

		$endpoint = '';
		self::assertSame( '/checkout', Tracker::route()['path'] );
	}

	public function test_thankyou_emits_browser_purchase_once_for_paid_commerce_orders(): void {
		Options::update(
			'analytics',
			array(
				'enabled'       => 'yes',
				'custom_events' => 'yes',
				'ecommerce'     => 'yes',
				'revenue'       => 'yes',
				'website_id'    => '7801d46c-afd2-424c-8680-4ea713b2002a',
				'base_url'      => 'https://stats.example.test',
			)
		);
		$endpoint = 'order-received';
		Functions\when( 'is_wc_endpoint_url' )->alias(
			static function ( string $name = '' ) use ( &$endpoint ): bool {
				return '' === $name ? '' !== $endpoint : $name === $endpoint;
			}
		);
		Functions\when( 'get_current_blog_id' )->justReturn( 1 );
		Functions\when( 'wp_salt' )->justReturn( 'test-only-salt' );
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ) => preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $key ) ) );

		$previous_db = $GLOBALS['wpdb'] ?? null;
		$locks       = array();
		$db          = \Mockery::mock();
		$db->options = 'wp_options';
		$db->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql, $table, $name ) => $name );
		$db->shouldReceive( 'query' )->andReturnUsing(
			static function ( $name ) use ( &$locks ): int {
				if ( isset( $locks[ $name ] ) ) {
					return 0;
				}
				$locks[ $name ] = true;
				return 1;
			}
		);
		$GLOBALS['wpdb'] = $db;
		Functions\when( 'delete_option' )->alias(
			static function ( $name ) use ( &$locks ): bool {
				unset( $locks[ $name ] );
				return true;
			}
		);

		$meta    = array();
		$status  = 'processing';
		$gateway = 'woo-mercado-pago-basic';
		$origin  = 'checkout';
		$order   = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'get_id' )->andReturn( 99 );
		$order->shouldReceive( 'get_created_via' )->andReturnUsing( static function () use ( &$origin ): string { return $origin; } );
		$order->shouldReceive( 'get_status' )->andReturnUsing( static function () use ( &$status ): string { return $status; } );
		$order->shouldReceive( 'get_payment_method' )->andReturnUsing( static function () use ( &$gateway ): string { return $gateway; } );
		$order->shouldReceive( 'get_currency' )->andReturn( 'ARS' );
		$order->shouldReceive( 'get_total' )->andReturn( '150000.00' );
		$order->shouldReceive( 'get_shipping_total' )->andReturn( '5000.00' );
		$order->shouldReceive( 'get_discount_total' )->andReturn( '0.00' );
		$order->shouldReceive( 'get_total_tax' )->andReturn( '0.00' );
		$order->shouldReceive( 'get_shipping_methods' )->andReturn( array() );
		$order->shouldReceive( 'get_items' )->andReturn( array( 'line1' ) );
		$order->shouldReceive( 'get_item_count' )->andReturn( 2 );
		$order->shouldReceive( 'read_meta_data', 'save_meta_data' );
		$order->shouldReceive( 'get_meta' )->andReturnUsing( static function ( string $key ) use ( &$meta ) { return $meta[ $key ] ?? ''; } );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			static function ( string $key, $value ) use ( &$meta ): void {
				$meta[ $key ] = $value;
			}
		);
		Functions\when( 'wc_get_order' )->alias( static fn( $id ) => 99 === $id ? $order : false );

		try {
			// Negative cases must neither emit nor mark the order.
			foreach ( array(
				array( 'pending', 'woo-mercado-pago-basic', 'checkout', 'order-received', array() ),
				array( 'failed', 'woo-mercado-pago-basic', 'checkout', 'order-received', array() ),
				array( 'processing', 'cod', 'checkout', 'order-received', array() ),
				array( 'processing', 'woo-mercado-pago-basic', 'admin', 'order-received', array() ),
				array( 'processing', 'woo-mercado-pago-basic', 'checkout', 'order-pay', array() ),
				array( 'processing', 'woo-mercado-pago-basic', 'checkout', 'order-received', array( '_motored_analytics_test' => 'yes' ) ),
				array( 'processing', 'woo-mercado-pago-basic', 'checkout', 'order-received', array( '_wcpay_mode' => 'test' ) ),
			) as [ $case_status, $case_gateway, $case_origin, $case_endpoint, $case_meta ] ) {
				$status   = $case_status;
				$gateway  = $case_gateway;
				$origin   = $case_origin;
				$endpoint = $case_endpoint;
				$meta     = $case_meta;
				WooCommerce::thankyou( 99 );
				self::assertSame( array(), Events::drain() );
				self::assertArrayNotHasKey( '_motored_analytics_browser_purchase', $meta );
			}

			// Privacy / disabled group checks.
			$status   = 'completed';
			$gateway  = 'cod';
			$origin   = 'checkout';
			$endpoint = 'order-received';
			$meta     = array();
			$_SERVER['HTTP_DNT'] = '1';
			WooCommerce::thankyou( 99 );
			self::assertSame( array(), Events::drain() );
			self::assertArrayNotHasKey( '_motored_analytics_browser_purchase', $meta );
			unset( $_SERVER['HTTP_DNT'] );

			$_COOKIE[ Eligibility::PRIVACY_COOKIE ] = 'off';
			WooCommerce::thankyou( 99 );
			self::assertSame( array(), Events::drain() );
			self::assertArrayNotHasKey( '_motored_analytics_browser_purchase', $meta );
			unset( $_COOKIE[ Eligibility::PRIVACY_COOKIE ] );

			Options::update( 'analytics', array( 'ecommerce' => 'no' ) );
			WooCommerce::thankyou( 99 );
			self::assertSame( array(), Events::drain() );
			self::assertArrayNotHasKey( '_motored_analytics_browser_purchase', $meta );

			// Eligible paid COD-completed order emits once without revenue, and reload emits nothing.
			Options::update( 'analytics', array( 'ecommerce' => 'yes' ) );
			WooCommerce::thankyou( 99 );
			$events = Events::drain();
			self::assertCount( 1, $events );
			self::assertSame( 'purchase', $events[0]['name'] );
			self::assertMatchesRegularExpression( '/^[a-f0-9]{32}$/', (string) $events[0]['data']['transaction_ref'] );
			self::assertSame( 'ARS', $events[0]['data']['currency'] );
			self::assertSame( 1, $events[0]['data']['items_count'] );
			self::assertSame( 2, $events[0]['data']['total_quantity'] );
			self::assertSame( 'cod', $events[0]['data']['payment_method'] );
			foreach ( array( 'revenue', 'order_value', 'shipping_value', 'discount_value', 'tax_value', 'attribution' ) as $forbidden ) {
				self::assertArrayNotHasKey( $forbidden, $events[0]['data'] );
			}
			self::assertSame( array( 'queued' => true ), $meta['_motored_analytics_browser_purchase'] );

			// Reloading the thank-you page must not emit a second purchase.
			WooCommerce::thankyou( 99 );
			self::assertSame( array(), Events::drain() );

			// Non-COD processing checkout order also emits once.
			$status  = 'processing';
			$gateway = 'woo-mercado-pago-basic';
			$meta    = array();
			WooCommerce::thankyou( 99 );
			$processing_events = Events::drain();
			self::assertCount( 1, $processing_events );
			self::assertSame( 'purchase', $processing_events[0]['name'] );
			self::assertSame( 'woo-mercado-pago-basic', $processing_events[0]['data']['payment_method'] );
			self::assertArrayNotHasKey( 'revenue', $processing_events[0]['data'] );
		} finally {
			$GLOBALS['wpdb'] = $previous_db;
		}
	}
}
