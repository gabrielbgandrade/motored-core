<?php
namespace Motored\Core\Tests\Unit\Modules\Backup;

use Brain\Monkey\Functions;
use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Modules\Backup\BackupAdmin;
use Motored\Core\Modules\Backup\BackupModule;
use Motored\Core\Modules\Backup\BackupRunner;
use Motored\Core\Modules\Backup\Config;
use Motored\Core\Plugin;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class BackupModuleTest extends TestCase {

	private function context( bool $admin, bool $ajax = false, bool $cron = false, string $uri = '/producto/cubierta/' ): Context {
		Functions\when( 'is_admin' )->justReturn( $admin );
		Functions\when( 'wp_doing_ajax' )->justReturn( $ajax );
		Functions\when( 'wp_doing_cron' )->justReturn( $cron );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		$_SERVER['REQUEST_URI'] = $admin ? '/wp-admin/admin.php' : $uri;
		return new Context();
	}

	protected function tearDown(): void {
		unset( $_SERVER['REQUEST_URI'], $_GET['wc-ajax'] );
		parent::tearDown();
	}

	public function test_id_defaults_and_registration_in_plugin(): void {
		$this->assertSame( 'backup', ( new BackupModule() )->id() );
		$this->assertContains( BackupModule::class, Plugin::MODULES );
		$this->assertSame( '3', Config::DEFAULTS['keep'] );
		$this->assertSame( '', Config::DEFAULTS['excludes'] );
	}

	public function test_never_loads_on_storefront_requests(): void {
		$module = new BackupModule();
		$this->assertFalse( $module->should_load( $this->context( false ) ), 'public page' );
		$_GET['wc-ajax'] = 'update_order_review';
		$this->assertFalse( $module->should_load( $this->context( false ) ), 'wc-ajax' );
		unset( $_GET['wc-ajax'] );
		$this->assertFalse( $module->should_load( $this->context( false, false, false, '/wp-json/wc/store/cart' ) ), 'REST' );
		$this->assertTrue( $module->should_load( $this->context( true ) ), 'admin' );
		$this->assertTrue( $module->should_load( $this->context( false, false, true ) ), 'cron' );
	}

	public function test_admin_registration_adds_admin_only_section_without_reading_options(): void {
		Functions\expect( 'get_option' )->never();
		$this->context( true );
		( new BackupModule() )->register();

		$section = SectionRegistry::get( BackupAdmin::SECTION );
		$this->assertNotNull( $section );
		$this->assertSame( 'manage_options', $section['capability'] );
		$this->assertNotFalse( has_action( BackupRunner::HOOK ) );
		$this->assertNotFalse( has_action( 'admin_post_' . BackupAdmin::ACTION_DOWNLOAD ) );
		$this->assertNotFalse( has_action( 'admin_post_' . BackupAdmin::ACTION_FULL ) );
		$this->assertNotFalse( has_filter( 'motored_status_rows' ) );
	}

	public function test_cron_registration_only_adds_the_batch_hook(): void {
		Functions\expect( 'get_option' )->never();
		$this->context( false, false, true );
		( new BackupModule() )->register();

		$this->assertNull( SectionRegistry::get( BackupAdmin::SECTION ) );
		$this->assertNotFalse( has_action( BackupRunner::HOOK ) );
		$this->assertFalse( has_action( 'admin_post_' . BackupAdmin::ACTION_DOWNLOAD ) );
	}

	public function test_config_clamps_and_parses_excludes(): void {
		$this->fake_storage();
		$this->options['motored_backup'] = array(
			'keep'     => '99',
			'excludes' => "wp-content/uploads/2019/\r\n\\wp-content\\big\n\n../etc\nwp-content/uploads/2019",
		);
		$this->assertSame( 20, Config::keep() );
		$this->assertSame( array( 'wp-content/uploads/2019', 'wp-content/big' ), Config::excludes() );

		$this->options['motored_backup'] = array( 'keep' => '0' );
		Options::reset();
		$this->assertSame( 3, Config::keep() );
	}
}
