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
}
