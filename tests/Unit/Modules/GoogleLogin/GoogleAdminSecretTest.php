<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

require_once dirname( __DIR__, 2 ) . '/Fixtures/WcSettingsDoubles.php';

use Brain\Monkey\Functions;
use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Modules\GoogleLogin\GoogleAdmin;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;
use Motored\Core\Support\Secrets;
use Motored\Core\Tests\Unit\TestCase;

final class GoogleAdminSecretTest extends TestCase {

	private const SECRET = 'GOCSPX-panel-secret-123';

	/** @var list<string> */
	private array $caps = array();

	/** @var list<array{0:string,1:string,2:array<string,mixed>}> */
	private array $logged = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! Secrets::available() ) {
			$this->markTestSkipped( 'libsodium is not available.' );
		}
		$this->fake_storage();
		Secrets::reset();
		\WC_Admin_Settings::$errors       = array();
		$_POST                            = array();
		$_GET                             = array();
		$this->logged                     = array();
		$this->options['motored_general'] = array( 'log_level' => 'debug' );
		Config::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );

		$logger = \Mockery::mock( 'WC_Logger_Fake' );
		$logger->shouldReceive( 'log' )->andReturnUsing(
			function ( $level, $message, $context ) {
				$this->logged[] = array( $level, $message, $context );
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		Functions\when( 'wp_salt' )->justReturn( 'salt-one' );
		foreach ( array( '__', 'esc_html__', 'esc_html', 'esc_attr', 'esc_url', 'sanitize_text_field', 'sanitize_key', 'wp_unslash' ) as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		Functions\when( 'rest_url' )->alias( fn( $path = '' ) => 'https://motored.ar/wp-json/' . ltrim( $path, '/' ) );
		Functions\when( 'admin_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-admin/' . $path );
		Functions\when( 'wp_kses' )->returnArg();
		Functions\when( 'get_current_user_id' )->justReturn( 5 );
		Functions\when( 'wp_nonce_field' )->alias(
			function ( $action, $name ) {
				echo '<input type="hidden" name="' . $name . '" value="nonce-ok" />';
			}
		);
		Functions\when( 'wp_verify_nonce' )->alias( fn( $nonce ) => 'nonce-ok' === $nonce ? 1 : false );
		Functions\when( 'check_admin_referer' )->alias(
			function () {
				if ( 'nonce-ok' !== ( $_POST['motored_google_secret_nonce'] ?? '' ) ) {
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
		Functions\when( 'current_user_can' )->alias( fn( $cap ) => in_array( $cap, $this->caps, true ) );
	}

	protected function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		Logger::reset_secrets();
		Secrets::reset();
		parent::tearDown();
	}

	private function as_admin(): GoogleAdmin {
		$this->caps = array( 'manage_woocommerce', 'manage_options' );
		return new GoogleAdmin();
	}

	private function as_manager(): GoogleAdmin {
		$this->caps = array( 'manage_woocommerce' );
		return new GoogleAdmin();
	}

	private function html( GoogleAdmin $admin ): string {
		ob_start();
		$admin->render_secret();
		return (string) ob_get_clean();
	}

	private function redirected( callable $call ): string {
		try {
			$call();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		return '';
	}

	public function test_the_section_is_for_administrators_only(): void {
		$this->as_admin()->register();
		$section = SectionRegistry::get( 'google_login' );
		$this->assertNotNull( $section );
		$this->assertSame( 'manage_options', $section['capability'] );
		$this->assertSame( array( Config::class, 'settings' ), $section['settings'] );
		$this->assertSame( 'Google sign-in', ( $section['label'] )() );
	}

	public function test_shop_managers_never_see_the_secret_row(): void {
		$this->assertSame( '', $this->html( $this->as_manager() ) );
	}

	public function test_the_empty_state_asks_for_a_secret_in_a_password_input(): void {
		$html = $this->html( $this->as_admin() );
		$this->assertStringContainsString( 'No secret saved.', $html );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringContainsString( 'autocomplete="new-password"', $html );
		$this->assertStringNotContainsString( 'Delete secret', $html );
		$this->assertStringContainsString( 'motored_google_secret_nonce', $html );
	}

	public function test_a_saved_secret_is_never_rendered_neither_plain_nor_encrypted(): void {
		Secrets::store( Config::SECRET_OPTION, self::SECRET );
		$html = $this->html( $this->as_admin() );

		$this->assertStringContainsString( 'Secret saved', $html );
		$this->assertStringContainsString( 'Replace', $html );
		$this->assertStringContainsString( 'Delete secret', $html );
		$this->assertStringNotContainsString( self::SECRET, $html );
		$this->assertStringNotContainsString( 'GOCSPX', $html );
		$this->assertStringNotContainsString( (string) $this->options[ Config::SECRET_OPTION ], $html );
		$this->assertStringNotContainsString( 'v1:', $html );
		$this->assertStringNotContainsString( 'value=""', $html );
		$this->assertDoesNotMatchRegularExpression( '/<input[^>]*type="password"[^>]*\svalue=/', $html );
	}

	public function test_a_failed_validation_never_repopulates_what_was_typed(): void {
		$_POST = array(
			'motored_google_secret_nonce' => 'nonce-ok',
			'motored_google_new_secret'   => 'bad secret with spaces',
		);
		$admin = $this->as_admin();
		$admin->save_secret();
		$this->assertCount( 1, \WC_Admin_Settings::$errors );
		$this->assertStringNotContainsString( 'bad secret', \WC_Admin_Settings::$errors[0] );
		$this->assertStringNotContainsString( 'bad secret', $this->html( $admin ) );
		$this->assertSame( 'none', Secrets::state( Config::SECRET_OPTION ) );
	}

	public function test_an_unreadable_secret_shows_the_enter_again_warning(): void {
		Secrets::store( Config::SECRET_OPTION, self::SECRET );
		Functions\when( 'wp_salt' )->justReturn( 'salt-two' );
		Secrets::reset();
		$html = $this->html( $this->as_admin() );
		$this->assertStringContainsString( 'could not be read. Enter it again.', $html );
		$this->assertStringContainsString( 'type="password"', $html );
		$this->assertStringNotContainsString( 'Secret saved', $html );
	}

	public function test_saving_a_new_secret_stores_it_encrypted_and_audits_without_the_value(): void {
		$_POST = array(
			'motored_google_secret_nonce' => 'nonce-ok',
			'motored_google_new_secret'   => self::SECRET,
		);
		$this->as_admin()->save_secret();

		$this->assertSame( array(), \WC_Admin_Settings::$errors );
		$this->assertSame( self::SECRET, Secrets::read( Config::SECRET_OPTION ) );
		$this->assertStringStartsWith( 'v1:', (string) $this->options[ Config::SECRET_OPTION ] );
		$this->assertFalse( $this->autoload[ Config::SECRET_OPTION ] );
		$this->assertArrayNotHasKey( 'client_secret', (array) ( $this->options['motored_google_login'] ?? array() ) );
		$this->assertSame( 'info', $this->logged[0][0] );
		$this->assertSame( 'Google Client Secret saved.', $this->logged[0][1] );
		$this->assertSame( 5, $this->logged[0][2]['user'] );
		$this->assertStringNotContainsString( self::SECRET, (string) json_encode( $this->logged ) );
	}

	public function test_an_empty_field_keeps_the_current_secret(): void {
		Secrets::store( Config::SECRET_OPTION, self::SECRET );
		$_POST = array(
			'motored_google_secret_nonce' => 'nonce-ok',
			'motored_google_new_secret'   => '   ',
		);
		$this->as_admin()->save_secret();
		$this->assertSame( self::SECRET, Secrets::read( Config::SECRET_OPTION ) );
		$this->assertSame( array(), $this->logged );
	}

	public function test_replacing_changes_the_secret_and_audits_a_replacement(): void {
		Secrets::store( Config::SECRET_OPTION, self::SECRET );
		$_POST = array(
			'motored_google_secret_nonce' => 'nonce-ok',
			'motored_google_new_secret'   => 'GOCSPX-second-456',
		);
		$this->as_admin()->save_secret();
		Secrets::reset();
		$this->assertSame( 'GOCSPX-second-456', Secrets::read( Config::SECRET_OPTION ) );
		$this->assertSame( 'Google Client Secret replaced.', $this->logged[0][1] );
		$this->assertStringNotContainsString( 'GOCSPX-second-456', (string) json_encode( $this->logged ) );
	}

	public function test_a_bad_nonce_or_a_shop_manager_cannot_save_a_secret(): void {
		$_POST = array(
			'motored_google_secret_nonce' => 'forged',
			'motored_google_new_secret'   => self::SECRET,
		);
		$this->as_admin()->save_secret();
		$this->assertSame( 'none', Secrets::state( Config::SECRET_OPTION ) );
		$this->assertCount( 1, \WC_Admin_Settings::$errors );

		\WC_Admin_Settings::$errors         = array();
		$_POST['motored_google_secret_nonce'] = 'nonce-ok';
		$this->as_manager()->save_secret();
		$this->assertSame( 'none', Secrets::state( Config::SECRET_OPTION ) );
		$this->assertCount( 1, \WC_Admin_Settings::$errors );
	}

	public function test_saving_other_sections_without_the_row_does_nothing(): void {
		$_POST = array( 'motored_google_new_secret' => self::SECRET );
		$this->as_admin()->save_secret();
		$this->assertSame( 'none', Secrets::state( Config::SECRET_OPTION ) );
		$this->assertSame( array(), \WC_Admin_Settings::$errors );
	}

	public function test_delete_needs_the_confirmation_the_nonce_and_the_capability(): void {
		Secrets::store( Config::SECRET_OPTION, self::SECRET );

		// No confirmation: kept.
		$_POST = array( 'motored_google_secret_nonce' => 'nonce-ok' );
		$this->assertStringContainsString( 'motored_google_notice=unconfirmed', $this->redirected( fn() => $this->as_admin()->handle_delete_secret() ) );
		$this->assertSame( 'ok', Secrets::state( Config::SECRET_OPTION ) );

		// Shop manager: blocked before anything else.
		$_POST['motored_google_confirm_delete'] = '1';
		$this->assertSame( 'wp_die', $this->redirected( fn() => $this->as_manager()->handle_delete_secret() ) );
		$this->assertSame( 'ok', Secrets::state( Config::SECRET_OPTION ) );

		// Forged nonce.
		$_POST['motored_google_secret_nonce'] = 'forged';
		$this->assertSame( 'bad nonce', $this->redirected( fn() => $this->as_admin()->handle_delete_secret() ) );
		$this->assertSame( 'ok', Secrets::state( Config::SECRET_OPTION ) );

		// Administrator, nonce and confirmation: deleted and audited.
		$_POST['motored_google_secret_nonce'] = 'nonce-ok';
		$this->assertStringContainsString( 'motored_google_notice=deleted', $this->redirected( fn() => $this->as_admin()->handle_delete_secret() ) );
		$this->assertSame( 'none', Secrets::state( Config::SECRET_OPTION ) );
		$this->assertSame( 'Google Client Secret deleted.', $this->logged[0][1] );
		$this->assertSame( 5, $this->logged[0][2]['user'] );
	}

	public function test_the_delete_notice_is_picked_from_a_fixed_list(): void {
		$_GET['motored_google_notice'] = '<script>alert(1)</script>';
		$this->assertStringNotContainsString( 'alert(1)', $this->html( $this->as_admin() ) );
		$_GET['motored_google_notice'] = 'deleted';
		$this->assertStringContainsString( 'Client Secret deleted.', $this->html( $this->as_admin() ) );
	}

	public function test_the_callback_url_is_shown_read_only(): void {
		ob_start();
		$this->as_admin()->render_callback();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'value="https://motored.ar/wp-json/motored-core/v1/google/callback"', $html );
		$this->assertStringContainsString( 'readonly', $html );
		$this->assertStringContainsString( 'exactly', $html );
	}

	public function test_status_rows_show_only_the_state(): void {
		$admin = $this->as_admin();
		$rows  = $admin->status_rows( array() );
		$this->assertSame( 'Off', $rows['Google sign-in'] );
		$this->assertSame( 'Not configured', $rows['Google Client Secret'] );

		$this->options['motored_google_login'] = array( 'enabled' => 'yes', 'client_id' => 'id' );
		Options::forget( Config::OPTION_KEY );
		Secrets::store( Config::SECRET_OPTION, self::SECRET );
		$rows = $admin->status_rows( array() );
		$this->assertSame( 'Ready', $rows['Google sign-in'] );
		$this->assertSame( 'Configured (panel)', $rows['Google Client Secret'] );
		$this->assertStringNotContainsString( self::SECRET, (string) json_encode( $rows ) );
		$this->assertStringNotContainsString( 'v1:', (string) json_encode( $rows ) );
	}

	public function test_uninstall_removes_the_secret_and_the_user_meta(): void {
		$source = (string) file_get_contents( dirname( __DIR__, 4 ) . '/uninstall.php' );
		$this->assertStringContainsString( "delete_option( 'motored_google_login_secret' )", $source );
		$this->assertStringContainsString( "'motored_google_sub'", $source );
	}
}
