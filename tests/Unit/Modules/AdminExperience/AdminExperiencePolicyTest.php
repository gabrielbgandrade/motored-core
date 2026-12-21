<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

use Brain\Monkey\Functions;
use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Modules\AdminExperience\AdminExperienceAdmin;
use Motored\Core\Modules\AdminExperience\AdminExperienceModule;
use Motored\Core\Modules\AdminExperience\Config;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AdminExperiencePolicyTest extends TestCase {

	public function test_policy_replaces_even_previously_memoized_custom_settings(): void {
		$this->fake_storage();
		$name = 'motored_admin_experience';
		$this->options[ $name ] = array( 'enabled' => 'no', 'menu_title_posts' => 'Old', 'show_bestsellers' => 'no' );
		$this->assertFalse( Config::enabled() );
		require dirname( __DIR__, 4 ) . '/bin/mu-plugins/motored-admin-experience.php';
		( new AdminExperienceModule() )->register();

		$callback = array( AdminExperienceModule::class, 'policy' );
		$this->assertSame( PHP_INT_MAX, has_filter( 'pre_option_' . $name, $callback ) );
		$this->assertSame( PHP_INT_MAX, has_filter( 'pre_update_option_' . $name, $callback ) );
		Functions\when( 'get_option' )->alias( $callback );
		$this->assertTrue( Config::enabled() );
		$this->assertSame( 'commercial', Config::mode() );
		$this->assertSame( 'motored', Config::dashboard_type() );
		$this->assertSame( 'month', Options::get( Config::OPTION_KEY, 'dashboard_period' ) );
		$this->assertArrayNotHasKey( 'menu_title_posts', Options::all( Config::OPTION_KEY ) );
		$this->assertSame( array(), array_diff_key( Config::DEFAULTS, AdminExperienceModule::policy() ) );
		foreach ( array( 'summary', 'trend', 'bestsellers', 'statuses', 'inventory', 'recent', 'shortcuts' ) as $section ) {
			$this->assertTrue( Config::on( 'show_' . $section ) );
		}
		$this->assertTrue( Config::applies( 'customize_admin_bar' ) );
		$this->assertTrue( Config::on( 'hide_menu_portfolio' ) );
		$this->assertFalse( Config::on( 'hide_menu_type_blocks' ) );
		$this->assertSame( 'no', $this->options[ $name ]['enabled'] );
	}

	public function test_locked_admin_has_no_section_save_or_restore_even_with_all_capabilities(): void {
		require dirname( __DIR__, 4 ) . '/bin/mu-plugins/motored-admin-experience.php';
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'delete_option' )->never();
		Functions\expect( 'update_option' )->never();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'wp_die' )->alias( static function ( $message, $title, $args ) {
			throw new \RuntimeException( $message, $args['response'] );
		} );
		$admin = new AdminExperienceAdmin();
		$admin->register();
		$this->assertFalse( SectionRegistry::allowed( AdminExperienceAdmin::SECTION ) );
		$this->assertFalse( has_action( 'admin_post_' . AdminExperienceAdmin::ACTION_RESTORE ) );
		$this->assertFalse( has_action( 'admin_post_' . AdminExperienceAdmin::ACTION_RESTORE_NAVIGATION ) );
		$this->assertFalse( has_action( 'woocommerce_admin_field_' . Config::RESTORE_TYPE ) );
		$GLOBALS['hide_save_button'] = false;
		$GLOBALS['current_section']  = 'other';
		$admin->hide_locked_save();
		$this->assertEmpty( $GLOBALS['hide_save_button'] );
		$GLOBALS['current_section'] = AdminExperienceAdmin::SECTION;
		$admin->hide_locked_save();
		$this->assertTrue( $GLOBALS['hide_save_button'] );
		foreach ( array( 'handle_restore', 'handle_restore_navigation' ) as $handler ) {
			try {
				$admin->$handler();
				$this->fail( 'Expected the locked handler to deny access.' );
			} catch ( \RuntimeException $error ) {
				$this->assertSame( 403, $error->getCode() );
			}
		}
	}
}
