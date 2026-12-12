<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;
use Motored\Core\Support\Secrets;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ConfigTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Secrets::reset();
		Config::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'wp_salt' )->justReturn( 'salt-one' );
		Functions\when( '__' )->returnArg();
		Functions\when( 'rest_url' )->alias( fn( $path = '' ) => 'https://motored.ar/wp-json/' . ltrim( $path, '/' ) );
		Functions\when( 'add_query_arg' )->alias( fn( $key, $value, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value );
	}

	protected function tearDown(): void {
		Logger::reset_secrets();
		Secrets::reset();
		Config::reset();
		parent::tearDown();
	}

	private function need_sodium(): void {
		if ( ! Secrets::available() ) {
			$this->markTestSkipped( 'libsodium is not available.' );
		}
	}

	public function test_the_fixed_interface(): void {
		$this->assertSame( 'google_login', Config::OPTION_KEY );
		$this->assertSame( 'motored_google_login_secret', Config::SECRET_OPTION );
		$this->assertSame( 'MOTORED_GOOGLE_CLIENT_ID', Config::CONSTANT_ID );
		$this->assertSame( 'MOTORED_GOOGLE_CLIENT_SECRET', Config::CONSTANT_SECRET );
		$this->assertSame( 'motored-core/v1', Config::REST_NAMESPACE );
		$this->assertSame( 'motored_google_sub', Config::USER_META_SUB );
		$this->assertSame( 'motored_google', Config::RESULT_PARAM );
		$this->assertSame(
			array( 'login', 'signup', 'cancelled', 'expired', 'failed', 'unverified', 'blocked', 'noaccount', 'disabled', 'unlinked' ),
			Config::RESULTS
		);
		$this->assertSame( array( 'enabled' => 'no', 'client_id' => '', 'checkout_card' => 'yes' ), Config::DEFAULTS );
	}

	public function test_defaults_off_and_checkout_card_on(): void {
		$this->assertFalse( Config::enabled() );
		$this->assertTrue( Config::checkout_card() );
		$this->assertFalse( Config::is_ready() );
	}

	public function test_callback_url_is_the_registered_one(): void {
		$this->assertSame( 'https://motored.ar/wp-json/motored-core/v1/google/callback', Config::callback_url() );
	}

	public function test_start_url_encodes_the_redirect_once(): void {
		$this->assertSame( 'https://motored.ar/wp-json/motored-core/v1/google/start', Config::start_url( '' ) );
		$this->assertSame(
			'https://motored.ar/wp-json/motored-core/v1/google/start?redirect_to=https%3A%2F%2Fmotored.ar%2Ffinalizar-compra%2F%3Fa%3D1%26b%3D2',
			Config::start_url( 'https://motored.ar/finalizar-compra/?a=1&b=2' )
		);
	}

	public function test_is_ready_needs_the_switch_the_id_and_the_secret(): void {
		$this->need_sodium();
		$this->options['motored_google_login'] = array( 'enabled' => 'yes', 'client_id' => 'id-1' );
		Options::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->assertFalse( Config::is_ready(), 'no secret yet' );
		$this->assertSame( Config::SOURCE_NONE, Config::secret_source() );

		Secrets::store( Config::SECRET_OPTION, 'panel-secret-1' );
		Config::reset();
		$this->assertTrue( Config::is_ready() );
		$this->assertSame( 'panel-secret-1', Config::client_secret() );
		$this->assertSame( Config::SOURCE_PANEL, Config::secret_source() );
		$this->assertStringNotContainsString( 'panel-secret-1', Logger::redact_string( 'x panel-secret-1' ), 'registered for log redaction' );

		$this->options['motored_google_login']['enabled'] = 'no';
		Options::forget( Config::OPTION_KEY );
		$this->assertFalse( Config::is_ready() );
	}

	public function test_an_unreadable_secret_counts_as_not_configured(): void {
		$this->need_sodium();
		Secrets::store( Config::SECRET_OPTION, 'panel-secret-1' );
		Functions\when( 'wp_salt' )->justReturn( 'salt-two' );
		Secrets::reset();
		Config::reset();
		$this->assertSame( '', Config::client_secret() );
		$this->assertSame( Config::SOURCE_UNREADABLE, Config::secret_source() );
	}

	public function test_the_secret_is_resolved_once_per_request_until_reset(): void {
		$this->need_sodium();
		Secrets::store( Config::SECRET_OPTION, 'first-secret' );
		Config::reset();
		$this->assertSame( 'first-secret', Config::client_secret() );

		Secrets::store( Config::SECRET_OPTION, 'second-secret' );
		Secrets::reset();
		$this->assertSame( 'first-secret', Config::client_secret(), 'memoized' );
		Config::reset();
		$this->assertSame( 'second-secret', Config::client_secret() );
	}

	public function test_a_disabled_module_never_reads_the_secret(): void {
		Functions\expect( 'get_option' )->never()->with( Config::SECRET_OPTION, \Mockery::any() );
		$this->options['motored_google_login'] = array( 'enabled' => 'no', 'client_id' => 'id-1' );
		$this->assertFalse( Config::is_ready() );
	}

	public function test_the_panel_client_id_is_trimmed(): void {
		$this->options['motored_google_login'] = array( 'client_id' => '  abc.apps.googleusercontent.com ' );
		$this->assertSame( 'abc.apps.googleusercontent.com', Config::client_id() );
		$this->assertFalse( Config::client_id_locked() );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_constants_win_over_the_panel_values(): void {
		$this->options['motored_google_login'] = array( 'enabled' => 'yes', 'client_id' => 'panel-id' );
		if ( Secrets::available() ) {
			Secrets::store( Config::SECRET_OPTION, 'panel-secret-1' );
		}
		define( 'MOTORED_GOOGLE_CLIENT_ID', 'constant-id' );
		define( 'MOTORED_GOOGLE_CLIENT_SECRET', 'constant-secret' );

		$this->assertSame( 'constant-id', Config::client_id() );
		$this->assertSame( 'constant-secret', Config::client_secret() );
		$this->assertSame( Config::SOURCE_CONSTANT, Config::secret_source() );
		$this->assertTrue( Config::client_id_locked() );
		$this->assertTrue( Config::secret_locked() );
		$this->assertTrue( Config::is_ready() );
	}

	public function test_settings_lists_the_fields_and_a_read_only_row_for_the_callback(): void {
		$ids   = array_map( fn( $f ) => (string) ( $f['id'] ?? $f['type'] ), Config::settings() );
		$this->assertContains( 'motored_google_login[enabled]', $ids );
		$this->assertContains( 'motored_google_login[client_id]', $ids );
		$this->assertContains( 'motored_google_login[checkout_card]', $ids );
		$this->assertContains( 'motored_google_secret', $ids );
		$this->assertContains( 'motored_google_callback', $ids );
		$this->assertNotContains( 'motored_google_login[client_secret]', $ids, 'the secret is not a Settings API field' );
		foreach ( Config::settings() as $field ) {
			if ( isset( $field['id'] ) && str_contains( (string) $field['id'], '[' ) ) {
				$this->assertFalse( $field['autoload'] );
			}
		}
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_a_constant_client_id_replaces_the_input_field(): void {
		define( 'MOTORED_GOOGLE_CLIENT_ID', 'constant-id' );
		$ids = array_map( fn( $f ) => (string) ( $f['id'] ?? $f['type'] ), Config::settings() );
		$this->assertNotContains( 'motored_google_login[client_id]', $ids );
		$this->assertContains( 'motored_google_client_id_locked', $ids );
	}
}
