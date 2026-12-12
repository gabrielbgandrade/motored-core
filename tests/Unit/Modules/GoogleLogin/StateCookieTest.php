<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\StateCookie;
use Motored\Core\Support\Secrets;
use Motored\Core\Tests\Unit\TestCase;

final class StateCookieTest extends TestCase {

	private const NOW = 1800000000;

	/** @var list<array{0:string,1:string,2:array<string,mixed>}> */
	private array $sent = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! Secrets::available() ) {
			$this->markTestSkipped( 'libsodium is not available.' );
		}
		$this->fake_storage();
		Secrets::reset();
		$this->sent = array();
		$_COOKIE    = array();
		Functions\when( 'wp_salt' )->justReturn( 'salt-one' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'is_ssl' )->justReturn( true );
		Functions\when( 'wp_is_using_https' )->justReturn( true );
		Functions\when( 'rest_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-json/' . ltrim( $path, '/' ) );
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		Secrets::reset();
		parent::tearDown();
	}

	private function cookie(): StateCookie {
		return new StateCookie(
			function ( string $name, string $value, array $options ): bool {
				$this->sent[] = array( $name, $value, $options );
				return true;
			}
		);
	}

	public function test_pkce_challenge_matches_the_rfc_7636_vector(): void {
		$this->assertSame(
			'E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM',
			StateCookie::challenge( 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk' )
		);
	}

	public function test_issue_sends_one_hardened_cookie_and_returns_url_safe_values(): void {
		$issued = $this->cookie()->issue( 'https://shop.test/finalizar-compra/', self::NOW );

		$this->assertNotNull( $issued );
		foreach ( array( 'state', 'nonce', 'challenge' ) as $key ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $issued[ $key ] );
		}
		$this->assertCount( 1, $this->sent );
		[ $name, $value, $options ] = $this->sent[0];
		$this->assertSame( '__Secure-motored_google_oauth', $name );
		$this->assertStringStartsWith( 'v1:', $value, 'encrypted' );
		$this->assertSame( self::NOW + 600, $options['expires'] );
		$this->assertSame( '/wp-json/motored-core/v1/google/', $options['path'] );
		$this->assertTrue( $options['secure'] );
		$this->assertTrue( $options['httponly'] );
		$this->assertSame( 'Lax', $options['samesite'] );
		$this->assertStringNotContainsString( $issued['state'], $value, 'nothing readable in the cookie' );
		$this->assertStringNotContainsString( 'checkout', $value );
	}

	public function test_the_cookie_is_not_marked_secure_over_http_and_loses_the_prefix(): void {
		Functions\when( 'is_ssl' )->justReturn( false );
		Functions\when( 'wp_is_using_https' )->justReturn( false );
		$this->cookie()->issue( '', self::NOW );
		$this->assertFalse( $this->sent[0][2]['secure'] );
		$this->assertSame( 'motored_google_oauth', $this->sent[0][0] );

		$_COOKIE['motored_google_oauth'] = $this->sent[0][1];
		$this->assertNotNull( $this->cookie()->consume(), 'read with the same name' );
	}

	public function test_behind_a_tls_proxy_the_cookie_is_secure_and_prefixed(): void {
		Functions\when( 'is_ssl' )->justReturn( false );
		Functions\when( 'wp_is_using_https' )->justReturn( true );
		$this->cookie()->issue( '', self::NOW );
		$this->assertTrue( $this->sent[0][2]['secure'] );
		$this->assertSame( '__Secure-motored_google_oauth', $this->sent[0][0] );

		$_COOKIE['__Secure-motored_google_oauth'] = $this->sent[0][1];
		$this->assertNotNull( $this->cookie()->consume() );
		$this->assertArrayNotHasKey( '__Secure-motored_google_oauth', $_COOKIE );
	}

	public function test_an_oversized_redirect_is_dropped_not_truncated(): void {
		$long = 'https://shop.test/' . str_repeat( 'a', 1100 );
		$this->cookie()->issue( $long, self::NOW );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->sent[0][1];
		$this->assertSame( '', $this->cookie()->consume()['redirect'] );

		$ok = 'https://shop.test/' . str_repeat( 'a', 900 );
		$this->cookie()->issue( $ok, self::NOW );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->sent[2][1];
		$this->assertSame( $ok, $this->cookie()->consume()['redirect'] );
	}

	public function test_the_path_is_the_root_without_pretty_permalinks(): void {
		Functions\when( 'rest_url' )->justReturn( 'https://shop.test/?rest_route=/motored-core/v1/google/' );
		$this->cookie()->issue( '', self::NOW );
		$this->assertSame( '/', $this->sent[0][2]['path'] );
	}

	public function test_round_trip_returns_the_stored_data_and_the_challenge_matches_the_verifier(): void {
		$issued = $this->cookie()->issue( 'https://shop.test/finalizar-compra/', self::NOW );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->sent[0][1];

		$data = $this->cookie()->consume();
		$this->assertNotNull( $data );
		$this->assertSame( $issued['state'], $data['state'] );
		$this->assertSame( $issued['nonce'], $data['nonce'] );
		$this->assertSame( 'https://shop.test/finalizar-compra/', $data['redirect'] );
		$this->assertSame( self::NOW, $data['time'] );
		$this->assertSame( $issued['challenge'], StateCookie::challenge( $data['verifier'] ) );
		$this->assertNotSame( $data['state'], $data['verifier'] );
		$this->assertNotSame( $data['state'], $data['nonce'] );
	}

	public function test_consume_is_single_use_and_expires_the_cookie(): void {
		$this->cookie()->issue( '', self::NOW );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->sent[0][1];
		$this->sent = array();

		$cookie = $this->cookie();
		$this->assertNotNull( $cookie->consume() );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( '', $this->sent[0][1] );
		$this->assertLessThan( time(), $this->sent[0][2]['expires'] );
		$this->assertArrayNotHasKey( StateCookie::cookie_name(), $_COOKIE );
		$this->assertNull( $cookie->consume(), 'a second read finds nothing' );
	}

	public function test_a_missing_cookie_is_null_and_sends_nothing(): void {
		$this->assertNull( $this->cookie()->consume() );
		$this->assertSame( array(), $this->sent );
	}

	public function test_tampered_or_forged_cookies_are_rejected(): void {
		$this->cookie()->issue( '', self::NOW );
		$valid = $this->sent[0][1];

		foreach ( array(
			substr( $valid, 0, -4 ) . 'AAAA',
			'v1:' . base64_encode( str_repeat( 'x', 80 ) ),
			'not-a-cookie',
			base64_encode( (string) json_encode( array( 'state' => 'a', 'verifier' => 'b', 'nonce' => 'c', 'redirect' => '', 'time' => self::NOW ) ) ),
		) as $forged ) {
			$_COOKIE[ StateCookie::cookie_name() ] = $forged;
			$this->assertNull( $this->cookie()->consume() );
		}
	}

	public function test_a_cookie_made_with_other_salts_is_rejected(): void {
		$this->cookie()->issue( '', self::NOW );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->sent[0][1];
		Functions\when( 'wp_salt' )->justReturn( 'salt-two' );
		$this->assertNull( $this->cookie()->consume() );
	}

	public function test_freshness_window_is_ten_minutes(): void {
		$payload = array( 'time' => self::NOW );
		$this->assertTrue( StateCookie::is_fresh( $payload, self::NOW ) );
		$this->assertTrue( StateCookie::is_fresh( $payload, self::NOW + 600 ) );
		$this->assertFalse( StateCookie::is_fresh( $payload, self::NOW + 601 ) );
		$this->assertTrue( StateCookie::is_fresh( $payload, self::NOW - 60 ), 'small clock skew' );
		$this->assertFalse( StateCookie::is_fresh( $payload, self::NOW - 61 ) );
	}

	public function test_every_issue_is_unique(): void {
		$one = $this->cookie()->issue( '', self::NOW );
		$two = $this->cookie()->issue( '', self::NOW );
		$this->assertNotSame( $one['state'], $two['state'] );
		$this->assertNotSame( $one['challenge'], $two['challenge'] );
	}
}
