<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Modules\GoogleLogin\GoogleLoginModule;
use Motored\Core\Support\Context;
use Motored\Core\Tests\Unit\TestCase;

final class GoogleLoginModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
	}

	private function context( bool $admin = false, ?string $uri = null ): Context {
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		unset( $_GET['rest_route'] );
		$_SERVER['REQUEST_URI'] = $uri ?? '/tienda/';
		return new Context();
	}

	public function test_id_is_the_option_key(): void {
		$this->assertSame( 'google_login', ( new GoogleLoginModule() )->id() );
	}

	public function test_loads_on_frontend_rest_and_admin_only(): void {
		$module = new GoogleLoginModule();
		$this->assertTrue( $module->should_load( $this->context() ), 'frontend' );
		$this->assertTrue( $module->should_load( $this->context( false, '/wp-json/motored-core/v1/google/start' ) ), 'rest' );
		$this->assertTrue( $module->should_load( $this->context( true ) ), 'admin' );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		$this->assertFalse( $module->should_load( new Context() ), 'cron' );
	}

	public function test_it_is_registered_in_the_plugin_module_list(): void {
		$this->assertContains( GoogleLoginModule::class, \Motored\Core\Plugin::MODULES );
		$this->assertSame( 'motored_google_login', \Motored\Core\Support\Options::option_name( Config::OPTION_KEY ) );
	}

	public function test_the_module_option_is_not_autoloaded(): void {
		$this->assertFalse( \Motored\Core\Support\Options::autoload( Config::OPTION_KEY ) );
	}

	public function test_the_frontend_registers_the_storefront_hooks_and_the_shortcode(): void {
		$this->context();
		$hooks = array();
		Functions\when( 'add_action' )->alias(
			function ( $hook, $callback, $priority = 10 ) use ( &$hooks ) {
				$hooks[] = $hook;
			}
		);
		$shortcodes = array();
		Functions\when( 'add_shortcode' )->alias(
			function ( $tag ) use ( &$shortcodes ) {
				$shortcodes[] = $tag;
			}
		);

		( new GoogleLoginModule() )->register();

		$this->assertSame(
			array(
				'woocommerce_login_form_start',
				'woocommerce_register_form_start',
				'woocommerce_before_checkout_form',
				'template_redirect',
				'template_redirect',
				'woocommerce_after_edit_account_form',
			),
			$hooks
		);
		$this->assertSame( array( 'motored_google_login' ), $shortcodes );
	}

	public function test_a_rest_request_registers_only_the_routes_hook(): void {
		$this->context( false, '/wp-json/motored-core/v1/google/start' );
		Functions\expect( 'add_action' )->once()->with( 'rest_api_init', \Mockery::type( 'array' ) );

		( new GoogleLoginModule() )->register();

		$this->assertSame( 'yes', \Motored\Core\Support\Options::get( Config::OPTION_KEY, 'checkout_card' ), 'defaults registered in memory' );
	}
}
