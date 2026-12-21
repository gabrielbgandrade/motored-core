<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

use Brain\Monkey\Functions;
use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Modules\AdminExperience\AdminBar;
use Motored\Core\Modules\AdminExperience\AdminExperienceModule;
use Motored\Core\Modules\AdminExperience\Config;
use Motored\Core\Modules\AdminExperience\Dashboard;
use Motored\Core\Modules\AdminExperience\Navigation;
use Motored\Core\Plugin;
use Motored\Core\Support\Context;
use Motored\Core\Tests\Unit\TestCase;

final class AdminExperienceModuleTest extends TestCase {

	private function context( bool $admin, bool $ajax = false, bool $cron = false, string $uri = '' ): Context {
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_ajax' )->justReturn( $ajax );
		Functions\when( 'wp_doing_cron' )->justReturn( $cron );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		$_SERVER['REQUEST_URI'] = '' !== $uri ? $uri : ( $admin ? '/wp-admin/index.php' : '/tienda/' );
		return new Context();
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $_GET['wc-ajax'] );
		parent::tearDown();
	}

	public function test_module_is_registered_with_its_id(): void {
		$this->assertContains( AdminExperienceModule::class, Plugin::MODULES );
		$this->assertSame( 'admin_experience', ( new AdminExperienceModule() )->id() );
	}

	public function test_nothing_changes_until_the_master_switch_is_turned_on(): void {
		$this->assertSame( 'no', Config::DEFAULTS['enabled'], 'install or update never changes the admin by itself' );
		$this->assertSame( 'yes', Config::DEFAULTS['customize_menu'] );
		$this->assertSame( Config::MODE_ORIGINAL, Config::DEFAULTS[ Config::MODE_KEY ] );
		$this->assertArrayNotHasKey( 'dashboard_type', Config::DEFAULTS, 'absence preserves legacy settings' );
		$this->assertSame( 'no', Config::DEFAULTS['customize_admin_bar'] );
	}

	public function test_default_menu_choice_hides_only_posts_and_general_comments_of_core(): void {
		$hidden = array();
		foreach ( Config::DEFAULTS as $key => $value ) {
			if ( str_starts_with( $key, Config::MENU_PREFIX ) && 'yes' === $value ) {
				$hidden[] = substr( $key, strlen( Config::MENU_PREFIX ) );
			}
		}
		// The portfolio is a theme content type: the theme declares it hidden through the contract (VisibilityTest).
		$this->assertSame( array( 'posts', 'comments' ), $hidden );
	}

	public function test_every_dashboard_and_toolbar_item_has_a_default(): void {
		foreach ( array_keys( Dashboard::WIDGETS ) as $id ) {
			$this->assertArrayHasKey( Config::WIDGET_PREFIX . $id, Config::DEFAULTS );
		}
		foreach ( array_keys( AdminBar::NODES ) as $id ) {
			$this->assertArrayHasKey( Config::BAR_PREFIX . $id, Config::DEFAULTS );
		}
	}

	public function test_loads_only_on_interactive_admin_requests(): void {
		$module = new AdminExperienceModule();
		$this->assertFalse( $module->should_load( $this->context( false ) ), 'storefront' );
		$this->assertTrue( $module->should_load( $this->context( true ) ), 'wp-admin' );
		$this->assertFalse( $module->should_load( $this->context( true, true ) ), 'admin-ajax' );
		$this->assertFalse( $module->should_load( $this->context( false, false, true ) ), 'cron' );
		$this->assertFalse( $module->should_load( $this->context( false, false, false, '/wp-json/wc/v3/orders' ) ), 'REST' );
		$_GET['wc-ajax'] = 'update_order_review';
		$this->assertFalse( $module->should_load( $this->context( false ) ), 'wc-ajax' );
	}

	public function test_register_adds_hooks_and_an_admin_only_section_without_reading_options(): void {
		Functions\expect( 'get_option' )->never();
		Functions\when( '__' )->returnArg();
		$this->context( true );
		( new AdminExperienceModule() )->register();

		$this->assertSame( Navigation::PRIORITY, has_action( 'admin_menu', array( Navigation::class, 'apply' ) ) );
		$this->assertSame( Navigation::PRIORITY, has_filter( 'custom_menu_order', array( Navigation::class, 'custom_order_enabled' ) ) );
		$this->assertSame( Navigation::PRIORITY, has_filter( 'menu_order', array( Navigation::class, 'order' ) ) );
		$this->assertSame( Dashboard::PRIORITY, has_action( 'wp_dashboard_setup', array( Dashboard::class, 'apply' ) ) );
		$this->assertSame( AdminBar::PRIORITY, has_action( 'admin_bar_menu', array( AdminBar::class, 'apply' ) ) );
		$this->assertNotFalse( has_action( 'admin_post_motored_admin_experience_restore' ) );
		$this->assertNotFalse( has_action( 'admin_post_motored_admin_experience_restore_navigation' ) );
		$this->assertNotFalse( has_action( 'woocommerce_admin_field_' . Config::RESTORE_TYPE ) );

		$section = SectionRegistry::get( 'admin_experience' );
		$this->assertNotNull( $section );
		$this->assertSame( 'manage_options', $section['capability'] );
	}
}
