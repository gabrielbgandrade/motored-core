<?php
/**
 * Result notices of the Google sign-in.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Analytics\Events;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Modules\GoogleLogin\ResultNotice;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class ResultNoticeTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		$this->fake_storage();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_key' )->alias( static fn( string $key ): string => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', $key ) ) );
		Functions\when( 'wc_has_notice' )->justReturn( false );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_GET                      = array();
		Functions\when( 'is_user_logged_in' )->justReturn( true );
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	/**
	 * @return array<string,array{0:string,1:string|null}>
	 */
	public static function codes(): array {
		return array(
			'login'      => array( 'login', null ),
			'signup'     => array( 'signup', 'success' ),
			'cancelled'  => array( 'cancelled', 'notice' ),
			'expired'    => array( 'expired', 'error' ),
			'failed'     => array( 'failed', 'error' ),
			'unverified' => array( 'unverified', 'error' ),
			'blocked'    => array( 'blocked', 'error' ),
			'noaccount'  => array( 'noaccount', 'error' ),
			'disabled'   => array( 'disabled', 'notice' ),
			'unlinked'   => array( 'unlinked', 'success' ),
		);
	}

	#[DataProvider( 'codes' )]
	public function test_each_code_maps_to_its_notice_type( string $code, ?string $type ): void {
		$_GET[ Config::RESULT_PARAM ] = $code;
		Functions\expect( 'nocache_headers' )->once();
		if ( null === $type ) {
			Functions\expect( 'wc_add_notice' )->never();
		} else {
			Functions\expect( 'wc_add_notice' )->once()->with( \Mockery::on( static fn( $m ) => is_string( $m ) && '' !== $m ), $type );
		}
		ResultNotice::handle();
	}

	public function test_login_and_signup_publish_the_analytics_events(): void {
		$this->options['motored_analytics'] = array(
			'enabled'       => 'yes',
			'custom_events' => 'yes',
			'modules'       => 'yes',
		);
		foreach ( array( 'is_admin', 'wp_doing_cron', 'wp_doing_ajax', 'is_customize_preview', 'did_action' ) as $function ) {
			Functions\when( $function )->justReturn( false );
		}
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_get_environment_type' )->justReturn( 'production' );
		Functions\when( 'home_url' )->justReturn( 'https://shop.example.test' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_get_current_user' )->justReturn( (object) array( 'roles' => array() ) );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'wc_add_notice' )->justReturn( null );

		$server = $_SERVER;
		try {
			$_SERVER = array(
				'REQUEST_METHOD'  => 'GET',
				'REQUEST_URI'     => '/mi-cuenta/',
				'HTTP_HOST'       => 'shop.example.test',
				'HTTP_USER_AGENT' => 'Mozilla/5.0',
			);
			Events::drain();
			foreach ( array( 'login' => 'login', 'signup' => 'sign_up' ) as $code => $event ) {
				$_GET[ Config::RESULT_PARAM ] = $code;
				ResultNotice::handle();
				$this->assertSame(
					array( array( 'name' => $event, 'data' => array( 'method' => 'google' ) ) ),
					Events::drain()
				);
			}
			$_GET[ Config::RESULT_PARAM ] = 'failed';
			ResultNotice::handle();
			$this->assertSame( array(), Events::drain() );
		} finally {
			$_SERVER = $server;
		}
	}

	public function test_unknown_missing_or_array_codes_are_ignored(): void {
		Functions\expect( 'nocache_headers' )->never();
		Functions\expect( 'wc_add_notice' )->never();
		ResultNotice::handle();
		$_GET[ Config::RESULT_PARAM ] = 'drop-table';
		ResultNotice::handle();
		$_GET[ Config::RESULT_PARAM ] = array( 'login' );
		ResultNotice::handle();
	}

	public function test_messages_are_friendly_and_a_pending_notice_is_not_repeated(): void {
		$this->assertSame( 'error', ResultNotice::notice( 'failed' )[0] );
		$this->assertStringNotContainsString( 'token', strtolower( ResultNotice::notice( 'failed' )[1] ) );
		$this->assertNull( ResultNotice::notice( 'login' ) );
		$this->assertNull( ResultNotice::notice( 'unknown' ) );

		$_GET[ Config::RESULT_PARAM ] = 'expired';
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'wc_has_notice' )->justReturn( true );
		Functions\expect( 'wc_add_notice' )->never();
		ResultNotice::handle();
	}

	public function test_a_guest_with_a_crafted_login_or_signup_url_gets_nothing(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\expect( 'nocache_headers' )->never();
		Functions\expect( 'wc_add_notice' )->never();
		Events::drain();
		foreach ( array( 'login', 'signup' ) as $code ) {
			$_GET[ Config::RESULT_PARAM ] = $code;
			ResultNotice::handle();
		}
		$this->assertSame( array(), Events::drain() );
	}

	public function test_a_guest_still_sees_failure_notices(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$_GET[ Config::RESULT_PARAM ] = 'failed';
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\expect( 'wc_add_notice' )->once();
		ResultNotice::handle();
	}
}
