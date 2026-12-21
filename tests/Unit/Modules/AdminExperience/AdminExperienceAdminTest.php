<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

require_once dirname( __DIR__, 2 ) . '/Fixtures/AdminExperienceDoubles.php';

use Brain\Monkey\Functions;
use Motored\Core\Modules\AdminExperience\AdminExperienceAdmin;
use Motored\Core\Modules\AdminExperience\Config;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Settings fields, the "Restore the original admin" action and who may use them.
 */
final class AdminExperienceAdminTest extends TestCase {

	/** @var list<string> */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		$this->fake_logger();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$_POST = array();
		$_GET  = array();
		foreach ( array( '__', 'esc_html__', 'esc_html', 'esc_attr', 'esc_url', 'sanitize_key', 'wp_unslash' ) as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-admin/' . $path );
		Functions\when( 'get_post_types' )->justReturn( array( 'blocks' => new \WP_Post_Type( 'blocks', 'UX Blocks' ) ) );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps, true ) );
		Functions\when( 'wp_nonce_field' )->alias(
			function ( $action, $name ) {
				echo '<input type="hidden" name="' . $name . '" value="nonce-ok" />';
			}
		);
		Functions\when( 'check_admin_referer' )->alias(
			function ( $action, $field ) {
				if ( ! in_array( $action, array( AdminExperienceAdmin::RESTORE_NONCE, AdminExperienceAdmin::RESTORE_NAVIGATION_NONCE ), true ) || 'nonce-ok' !== ( $_POST[ $field ] ?? '' ) ) {
					throw new \RuntimeException( 'bad nonce' );
				}
				return 1;
			}
		);
		Functions\when( 'wp_die' )->alias(
			function () {
				throw new \RuntimeException( 'wp_die' );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			function ( $url ) {
				throw new \RuntimeException( 'redirect:' . $url );
			}
		);
	}

	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		parent::tearDown();
	}

	private function outcome( callable $call ): string {
		try {
			$call();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_settings_are_for_administrators_only(): void {
		$this->caps = array( 'manage_woocommerce' );
		$this->assertSame( array(), Config::settings(), 'shop managers get no fields' );
	}

	public function test_settings_fields_are_one_non_autoloaded_option_with_every_default(): void {
		$this->caps = array( 'manage_options' );
		$fields     = Config::settings();
		$ids        = array();
		$defaults   = array();
		foreach ( $fields as $field ) {
			if ( isset( $field['id'] ) && str_starts_with( $field['id'], 'motored_admin_experience[' ) ) {
				$this->assertFalse( $field['autoload'] );
			}
			if ( ! in_array( $field['type'], array( 'checkbox', 'select' ), true ) || ! isset( $field['id'] ) || ! str_starts_with( $field['id'], 'motored_admin_experience[' ) ) {
				continue;
			}
			$key              = substr( $field['id'], strlen( 'motored_admin_experience[' ), -1 );
			if ( isset( Config::DEFAULTS[ $key ] ) || str_starts_with( $key, Config::MENU_PREFIX ) ) {
				$this->assertMatchesRegularExpression( '/^motored_admin_experience\[[a-z_]+\]$/', $field['id'] );
				$ids[]            = $key;
				$defaults[ $key ] = $field['default'];
			}
		}
		$this->assertEqualsCanonicalizing( array_merge( array_keys( Config::DEFAULTS ), array( 'hide_menu_type_blocks' ) ), $ids, 'every key has exactly one field' );
		$this->assertSame( 'no', $defaults['hide_menu_type_blocks'], 'detected content types start visible' );
		$this->assertSame( 'yes', $defaults['hide_menu_posts'] );
		$this->assertSame( 'no', $defaults['enabled'] );
		$this->assertSame( Config::MODE_ORIGINAL, $defaults[ Config::MODE_KEY ] );
		$this->assertContains( Config::RESTORE_TYPE, array_column( $fields, 'type' ) );
		$this->assertContains( AdminExperienceAdmin::RESTORE_NAVIGATION_TYPE, array_column( $fields, 'type' ) );
		$this->assertNotContains( 'css', array_merge( ...array_map( 'array_keys', $fields ) ) );
	}

	public function test_restore_row_is_rendered_for_administrators_only(): void {
		$admin = new AdminExperienceAdmin();
		$this->caps = array( 'manage_woocommerce' );
		ob_start();
		$admin->render_restore();
		$this->assertSame( '', (string) ob_get_clean() );

		$this->caps = array( 'manage_options' );
		ob_start();
		$admin->render_restore();
		$admin->render_restore_navigation();
		$admin->restore_forms();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'form="motored-reset-navigation"', $html );
		$this->assertStringContainsString( 'form="motored-reset-admin"', $html );
		$this->assertStringContainsString( 'name="motored_admin_experience_nonce"', $html );
		$this->assertStringContainsString( 'name="motored_admin_experience_confirm"', $html );
		$this->assertStringContainsString( 'value="motored_admin_experience_restore"', $html );
		$this->assertStringContainsString( 'formaction="https://shop.test/wp-admin/admin-post.php"', $html );
	}

	public function test_restore_needs_the_capability_and_the_nonce(): void {
		$this->options['motored_admin_experience'] = array( 'enabled' => 'yes' );
		$_POST = array(
			AdminExperienceAdmin::NONCE_FIELD   => 'nonce-ok',
			AdminExperienceAdmin::CONFIRM_FIELD => '1',
		);
		$this->caps = array( 'manage_woocommerce' );
		$this->assertSame( 'wp_die', $this->outcome( array( new AdminExperienceAdmin(), 'handle_restore' ) ) );

		$this->caps = array( 'manage_options' );
		$_POST[ AdminExperienceAdmin::NONCE_FIELD ] = 'forged';
		$this->assertSame( 'bad nonce', $this->outcome( array( new AdminExperienceAdmin(), 'handle_restore' ) ) );
		$this->assertSame( array( 'enabled' => 'yes' ), $this->options['motored_admin_experience'] );
	}

	public function test_restore_without_confirmation_changes_nothing(): void {
		$this->caps                                = array( 'manage_options' );
		$this->options['motored_admin_experience'] = array( 'enabled' => 'yes' );
		$_POST                                     = array( AdminExperienceAdmin::NONCE_FIELD => 'nonce-ok' );
		$this->assertStringEndsWith( 'motored_admin_experience_notice=unconfirmed', $this->outcome( array( new AdminExperienceAdmin(), 'handle_restore' ) ) );
		$this->assertSame( array( 'enabled' => 'yes' ), $this->options['motored_admin_experience'] );
	}

	public function test_restore_navigation_keeps_visibility_dashboard_and_toolbar_settings(): void {
		$this->caps = array( 'manage_options' );
		$this->options['motored_admin_experience'] = array(
			'enabled'           => 'yes',
			'hide_menu_posts'   => 'yes',
			'simplify_dashboard' => 'yes',
			'menu_mode'         => Config::MODE_CUSTOM,
			'menu_group_posts'  => 'commercial',
			'menu_order_posts'  => '20',
			'menu_title_posts'  => 'Articles',
		);
		$_POST = array( AdminExperienceAdmin::RESTORE_NAVIGATION_NONCE_FIELD => 'nonce-ok' );
		$this->assertStringEndsWith(
			'admin.php?page=wc-settings&tab=motored&section=admin_experience&motored_admin_experience_notice=navigation_restored',
			$this->outcome( array( new AdminExperienceAdmin(), 'handle_restore_navigation' ) )
		);
		$this->assertSame(
			array( 'enabled' => 'yes', 'hide_menu_posts' => 'yes', 'simplify_dashboard' => 'yes' ),
			$this->options['motored_admin_experience']
		);
	}

	public function test_restore_deletes_only_this_modules_option(): void {
		$this->caps                                = array( 'manage_options' );
		$this->options['motored_admin_experience'] = array( 'enabled' => 'yes', 'hide_menu_tools' => 'yes' );
		$this->options['motored_general']          = array( 'log_level' => 'warning' );
		$this->options['motored_whatsapp_button']  = array( 'enabled' => 'yes' );
		$_POST = array(
			AdminExperienceAdmin::NONCE_FIELD   => 'nonce-ok',
			AdminExperienceAdmin::CONFIRM_FIELD => '1',
		);
		$this->assertSame(
			'redirect:https://shop.test/wp-admin/admin.php?page=wc-settings&tab=motored&section=admin_experience&motored_admin_experience_notice=restored',
			$this->outcome( array( new AdminExperienceAdmin(), 'handle_restore' ) )
		);
		$this->assertArrayNotHasKey( 'motored_admin_experience', $this->options );
		$this->assertSame( array( 'log_level' => 'warning' ), $this->options['motored_general'] );
		$this->assertSame( array( 'enabled' => 'yes' ), $this->options['motored_whatsapp_button'] );
		$this->assertFalse( Config::enabled(), 'back to the original admin' );
	}

	public function test_status_row_shows_the_state(): void {
		$admin = new AdminExperienceAdmin();
		$this->assertSame( array( 'Admin experience' => 'Off' ), $admin->status_rows( array() ) );
		Options::update( Config::OPTION_KEY, array( 'enabled' => 'yes' ) );
		$this->assertSame( array( 'Admin experience' => 'On' ), $admin->status_rows( 'garbage' ) );
	}
}
