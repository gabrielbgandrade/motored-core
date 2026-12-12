<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

require_once dirname( __DIR__, 2 ) . '/Fixtures/GoogleLoginDoubles.php';

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\AccountLinker;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Modules\GoogleLogin\OAuthController;
use Motored\Core\Modules\GoogleLogin\StateCookie;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;
use Motored\Core\Support\Secrets;
use Motored\Core\Tests\Unit\TestCase;

final class OAuthControllerTest extends TestCase {

	private const CLIENT   = '123-abc.apps.googleusercontent.com';
	private const SECRET   = 'GOCSPX-very-secret-value';
	private const ACCOUNT  = 'https://shop.test/mi-cuenta/';
	private const CHECKOUT = 'https://shop.test/finalizar-compra/';
	private const CODE     = 'auth-code-4/0AbCdEf';
	private const SUB      = '110169484474386276334';

	/** @var list<array{0:string,1:string,2:array<string,mixed>}> */
	private array $cookies = array();

	/** @var list<array{0:string,1:string,2:array<string,mixed>}> */
	private array $logged = array();

	/** @var list<array{0:string,1:array<string,mixed>}> */
	private array $posts = array();

	/** @var mixed */
	private $token_reply;

	/** @var array<string,string> */
	private array $claims = array();

	/** @var array<string,int> */
	private array $by_sub = array();

	/** @var array<int,list<string>> */
	private array $caps = array();

	protected function setUp(): void {
		parent::setUp();
		if ( ! Secrets::available() ) {
			$this->markTestSkipped( 'libsodium is not available.' );
		}
		$this->fake_storage();
		Secrets::reset();
		$this->cookies = array();
		$this->logged  = array();
		$this->posts   = array();
		$this->by_sub  = array();
		$this->caps    = array();
		$_COOKIE       = array();
		$this->options['motored_general']      = array( 'log_level' => 'debug' );
		$this->options['motored_google_login'] = array( 'enabled' => 'yes', 'client_id' => self::CLIENT );
		$this->options['woocommerce_enable_myaccount_registration'] = 'yes';
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$logger = \Mockery::mock( 'WC_Logger_Fake' );
		$logger->shouldReceive( 'log' )->andReturnUsing(
			function ( $level, $message, $context ) {
				$this->logged[] = array( $level, $message, $context );
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );

		Functions\when( 'wp_salt' )->justReturn( 'salt-one' );
		Secrets::store( Config::SECRET_OPTION, self::SECRET );
		Config::reset();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_ssl' )->justReturn( true );
		Functions\when( 'wp_is_using_https' )->justReturn( true );
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'rest_url' )->alias( fn( $path = '' ) => 'https://shop.test/wp-json/' . ltrim( $path, '/' ) );
		Functions\when( 'wc_get_page_permalink' )->justReturn( self::ACCOUNT );
		Functions\when( 'wp_validate_redirect' )->alias(
			fn( $url, $default = '' ) => ( str_starts_with( $url, 'https://shop.test/' ) || str_starts_with( $url, '/' ) ) ? $url : $default
		);
		Functions\when( 'remove_query_arg' )->alias(
			fn( $key, $url ) => (string) preg_replace( '/([?&])' . preg_quote( $key, '/' ) . '=[^&#]*&?/', '$1', $url )
		);
		Functions\when( 'add_query_arg' )->alias(
			function ( $key, $value, $url ) {
				$url = rtrim( $url, '?&' );
				return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value;
			}
		);
		Functions\when( 'is_wp_error' )->alias( fn( $thing ) => $thing instanceof \WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $r ) => $r['response']['code'] ?? 0 );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $r ) => $r['body'] ?? '' );
		Functions\when( 'wp_remote_post' )->alias(
			function ( $url, $args ) {
				$this->posts[] = array( $url, $args );
				return $this->token_reply;
			}
		);
		// Account linking.
		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'get_users' )->alias( fn( $args ) => isset( $this->by_sub[ $args['meta_value'] ] ) ? array( $this->by_sub[ $args['meta_value'] ] ) : array() );
		Functions\when( 'get_user_by' )->alias(
			fn( $field, $value ) => 'id' === $field ? new \WP_User( (int) $value, 'user' . $value ) : false
		);
		Functions\when( 'user_can' )->alias( fn( $id, $cap ) => in_array( $cap, $this->caps[ $id ] ?? array(), true ) );
		Functions\when( 'update_user_meta' )->justReturn( true );
	}

	protected function tearDown(): void {
		$_COOKIE = array();
		Logger::reset_secrets();
		Secrets::reset();
		Config::reset();
		parent::tearDown();
	}

	private function controller(): OAuthController {
		return new OAuthController(
			new StateCookie(
				function ( string $name, string $value, array $options ): bool {
					$this->cookies[] = array( $name, $value, $options );
					return true;
				}
			),
			new AccountLinker()
		);
	}

	/**
	 * @param array<string,mixed> $params Query parameters.
	 */
	private function request( array $params ): \WP_REST_Request {
		$request = \Mockery::mock( \WP_REST_Request::class );
		$request->shouldReceive( 'get_param' )->andReturnUsing( fn( $key ) => $params[ $key ] ?? null );
		return $request;
	}

	/**
	 * Runs start() and returns its Location query plus the issued cookie in $_COOKIE.
	 *
	 * @return array<string,string>
	 */
	private function begin( string $redirect = self::CHECKOUT ): array {
		$this->cookies = array();
		$response      = $this->controller()->start( $this->request( array( 'redirect_to' => $redirect ) ) );
		$location = $response->headers['Location'];
		parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $query );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->cookies[0][1];
		$this->cookies                = array();
		return $query;
	}

	/**
	 * @return array<string,mixed> Decrypted cookie content.
	 */
	private function stored(): array {
		return (array) json_decode( (string) Secrets::decrypt( (string) $_COOKIE[ StateCookie::cookie_name() ] ), true );
	}

	/**
	 * @param array<string,mixed> $override Claims.
	 */
	private function token( string $nonce, array $override = array() ): string {
		$claims = array_merge(
			array(
				'iss'            => 'https://accounts.google.com',
				'aud'            => self::CLIENT,
				'sub'            => self::SUB,
				'email'          => 'cliente@example.com',
				'email_verified' => true,
				'given_name'     => 'Ana',
				'family_name'    => 'Pérez',
				'nonce'          => $nonce,
				'exp'            => time() + 3000,
			),
			$override
		);
		$enc = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
		return $enc( '{"alg":"RS256"}' ) . '.' . $enc( (string) json_encode( $claims ) ) . '.' . $enc( 'sig' );
	}

	/**
	 * @param string $jwt Id token returned by Google's token endpoint.
	 * @return array<string,mixed>
	 */
	private function ok_reply( string $jwt ): array {
		return array(
			'response' => array( 'code' => 200 ),
			'body'     => (string) json_encode( array( 'access_token' => 'at-secret', 'id_token' => $jwt ) ),
		);
	}

	private function location( \WP_REST_Response $response ): string {
		$this->assertSame( 302, $response->status );
		$this->assertNull( $response->data, 'no body' );
		return $response->headers['Location'];
	}

	public function test_routes_are_public_get_routes_in_the_module_namespace(): void {
		$registered = array();
		Functions\when( 'register_rest_route' )->alias(
			function ( $ns, $route, $args ) use ( &$registered ) {
				$registered[ $ns . $route ] = $args;
			}
		);
		$this->controller()->register_routes();
		$this->assertSame( array( 'motored-core/v1/google/start', 'motored-core/v1/google/callback' ), array_keys( $registered ) );
		foreach ( $registered as $args ) {
			$this->assertSame( 'GET', $args['methods'] );
			$this->assertSame( '__return_true', $args['permission_callback'] );
			$this->assertIsCallable( $args['callback'] );
		}
	}

	public function test_start_when_not_ready_goes_back_with_disabled_and_sets_no_cookie(): void {
		$this->options['motored_google_login']['enabled'] = 'no';
		Options::forget( Config::OPTION_KEY );

		$to = $this->location( $this->controller()->start( $this->request( array( 'redirect_to' => self::CHECKOUT ) ) ) );

		$this->assertSame( self::CHECKOUT . '?motored_google=disabled', $to );
		$this->assertSame( array(), $this->cookies );
	}

	public function test_start_builds_the_google_url_and_sets_the_cookie(): void {
		$response = $this->controller()->start( $this->request( array( 'redirect_to' => self::CHECKOUT ) ) );
		$to       = $this->location( $response );

		$this->assertStringStartsWith( 'https://accounts.google.com/o/oauth2/v2/auth?', $to );
		parse_str( (string) parse_url( $to, PHP_URL_QUERY ), $q );
		$this->assertSame( 'code', $q['response_type'] );
		$this->assertSame( self::CLIENT, $q['client_id'] );
		$this->assertSame( 'https://shop.test/wp-json/motored-core/v1/google/callback', $q['redirect_uri'] );
		$this->assertSame( 'openid email profile', $q['scope'] );
		$this->assertSame( 'S256', $q['code_challenge_method'] );
		$this->assertSame( 'select_account', $q['prompt'] );
		foreach ( array( 'state', 'nonce', 'code_challenge' ) as $key ) {
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9_-]{43}$/', $q[ $key ] );
		}
		$this->assertStringContainsString( 'scope=openid%20email%20profile', $to, 'RFC 3986 encoding' );

		$this->assertCount( 1, $this->cookies );
		$this->assertSame( '__Secure-motored_google_oauth', $this->cookies[0][0] );
		$_COOKIE[ StateCookie::cookie_name() ] = $this->cookies[0][1];
		$stored                       = $this->stored();
		$this->assertSame( $q['state'], $stored['state'] );
		$this->assertSame( $q['nonce'], $stored['nonce'] );
		$this->assertSame( self::CHECKOUT, $stored['redirect'] );
		$this->assertSame( $q['code_challenge'], StateCookie::challenge( $stored['verifier'] ) );
		$this->assertStringNotContainsString( $stored['verifier'], $to, 'the verifier never leaves' );
	}

	public function test_a_foreign_redirect_is_dropped_at_start(): void {
		$this->begin( 'https://evil.example.com/steal' );
		$this->assertSame( '', $this->stored()['redirect'] );
	}

	public function test_callback_access_denied_is_cancelled_and_returns_to_checkout(): void {
		$this->begin();
		$to = $this->location( $this->controller()->callback( $this->request( array( 'error' => 'access_denied' ) ) ) );

		$this->assertSame( self::CHECKOUT . '?motored_google=cancelled', $to );
		$this->assertSame( '', $this->cookies[0][1], 'cookie expired' );
		$this->assertSame( array(), $this->posts, 'no token request' );
	}

	public function test_callback_other_google_error_is_failed(): void {
		$this->begin();
		$to = $this->location( $this->controller()->callback( $this->request( array( 'error' => 'server_error' ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=failed', $to );
	}

	public function test_callback_without_cookie_is_expired_and_goes_to_my_account(): void {
		$to = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => 'x' ) ) ) );
		$this->assertSame( self::ACCOUNT . '?motored_google=expired', $to );
		$this->assertSame( array(), $this->posts );
	}

	public function test_callback_with_an_old_cookie_is_expired_but_keeps_the_checkout_url(): void {
		$old = new StateCookie(
			function ( string $name, string $value ): bool {
				$_COOKIE[ $name ] = $value;
				return true;
			}
		);
		$issued = $old->issue( self::CHECKOUT, time() - 3600 );
		$to     = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $issued['state'] ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=expired', $to );
		$this->assertSame( array(), $this->posts );
	}

	public function test_callback_with_a_wrong_state_is_expired(): void {
		$this->begin();
		$to = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => 'forged' ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=expired', $to );
		$this->assertSame( array(), $this->posts );
	}

	public function test_callback_without_code_is_failed(): void {
		$q  = $this->begin();
		$to = $this->location( $this->controller()->callback( $this->request( array( 'state' => $q['state'] ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=failed', $to );
	}

	public function test_token_http_errors_are_failed(): void {
		foreach ( array(
			new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ),
			array( 'response' => array( 'code' => 400 ), 'body' => '{"error":"invalid_grant"}' ),
			array( 'response' => array( 'code' => 200 ), 'body' => 'not json' ),
			array( 'response' => array( 'code' => 200 ), 'body' => '{"access_token":"x"}' ),
		) as $reply ) {
			$q                = $this->begin();
			$this->token_reply = $reply;
			$to               = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );
			$this->assertSame( self::CHECKOUT . '?motored_google=failed', $to );
		}
	}

	public function test_the_token_request_verifies_tls_and_caps_the_response(): void {
		$q                 = $this->begin();
		$this->token_reply = new \WP_Error( 'x', 'y' );
		$this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) );
		$args = $this->posts[0][1];
		$this->assertTrue( $args['sslverify'] );
		$this->assertSame( 65536, $args['limit_response_size'] );
		$this->assertSame( 0, $args['redirection'] );
	}

	public function test_the_redirect_param_is_not_unslashed_again(): void {
		Functions\expect( 'wp_unslash' )->never();
		$this->begin( 'https://shop.test/a\\b/' );
		$this->assertSame( 'https://shop.test/a\\b/', $this->stored()['redirect'] );
	}

	public function test_the_token_request_carries_the_pkce_verifier_and_a_short_timeout(): void {
		$q                 = $this->begin();
		$verifier          = $this->stored()['verifier'];
		$this->token_reply = new \WP_Error( 'x', 'y' );
		$this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) );

		$this->assertCount( 1, $this->posts );
		[ $url, $args ] = $this->posts[0];
		$this->assertSame( 'https://oauth2.googleapis.com/token', $url );
		$this->assertSame( 10, $args['timeout'] );
		$this->assertSame( 'authorization_code', $args['body']['grant_type'] );
		$this->assertSame( self::CODE, $args['body']['code'] );
		$this->assertSame( self::CLIENT, $args['body']['client_id'] );
		$this->assertSame( self::SECRET, $args['body']['client_secret'] );
		$this->assertSame( 'https://shop.test/wp-json/motored-core/v1/google/callback', $args['body']['redirect_uri'] );
		$this->assertSame( $verifier, $args['body']['code_verifier'] );
	}

	public function test_an_invalid_id_token_is_failed_and_an_unverified_email_is_reported(): void {
		$q                 = $this->begin();
		$this->token_reply = $this->ok_reply( $this->token( 'wrong-nonce' ) );
		$to                = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=failed', $to );

		$q                 = $this->begin();
		$this->token_reply = $this->ok_reply( $this->token( $this->stored()['nonce'], array( 'email_verified' => false ) ) );
		$to                = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=unverified', $to );
	}

	public function test_success_for_a_linked_customer_signs_in_and_returns_to_checkout(): void {
		$this->by_sub[ self::SUB ] = 12;
		$q                         = $this->begin();
		$this->token_reply         = $this->ok_reply( $this->token( $this->stored()['nonce'] ) );
		Functions\expect( 'wc_set_customer_auth_cookie' )->once()->with( 12 );
		Actions\expectDone( 'wp_login' )->once()->with( 'user12', \Mockery::type( \WP_User::class ) );

		$to = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );

		$this->assertSame( self::CHECKOUT . '?motored_google=login', $to );
		$this->assertSame( '', $this->cookies[0][1], 'single use' );
	}

	public function test_success_for_a_new_customer_is_signup(): void {
		$q                 = $this->begin( '' );
		$this->token_reply = $this->ok_reply( $this->token( $this->stored()['nonce'] ) );
		Functions\when( 'get_user_by' )->alias( fn( $field, $value ) => 'id' === $field ? new \WP_User( (int) $value, 'user' . $value ) : false );
		Functions\expect( 'wc_create_new_customer' )->once()->andReturn( 77 );
		Functions\expect( 'wc_set_customer_auth_cookie' )->once()->with( 77 );

		$to = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );

		$this->assertSame( self::ACCOUNT . '?motored_google=signup', $to );
	}

	public function test_staff_is_blocked_and_not_signed_in(): void {
		$this->by_sub[ self::SUB ] = 5;
		$this->caps[5]             = array( 'manage_options' );
		$q                         = $this->begin();
		$this->token_reply         = $this->ok_reply( $this->token( $this->stored()['nonce'] ) );
		Functions\expect( 'wc_set_customer_auth_cookie' )->never();

		$to = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=blocked', $to );
	}

	public function test_registration_closed_is_noaccount(): void {
		unset( $this->options['woocommerce_enable_myaccount_registration'] );
		Functions\when( 'get_user_by' )->alias( fn( $field, $value ) => false );
		$q                 = $this->begin();
		$this->token_reply = $this->ok_reply( $this->token( $this->stored()['nonce'] ) );
		$to                = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );
		$this->assertSame( self::CHECKOUT . '?motored_google=noaccount', $to );
	}

	public function test_a_callback_cannot_be_replayed(): void {
		$this->by_sub[ self::SUB ] = 12;
		$q                         = $this->begin();
		$this->token_reply         = $this->ok_reply( $this->token( $this->stored()['nonce'] ) );
		Functions\when( 'wc_set_customer_auth_cookie' )->justReturn( null );
		$cookie_value = $_COOKIE[ StateCookie::cookie_name() ];

		$this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) );
		$this->assertArrayNotHasKey( StateCookie::cookie_name(), $_COOKIE );
		$to = $this->location( $this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) ) );

		$this->assertSame( self::ACCOUNT . '?motored_google=expired', $to );
		$this->assertCount( 1, $this->posts, 'only one token exchange' );
		$this->assertNotSame( '', $cookie_value );
	}

	public function test_an_existing_result_argument_is_replaced_not_duplicated(): void {
		$q  = $this->begin( self::CHECKOUT . '?motored_google=failed' );
		$to = $this->location( $this->controller()->callback( $this->request( array( 'error' => 'access_denied' ) ) ) );
		$this->assertSame( 1, substr_count( $to, 'motored_google=' ) );
		$this->assertStringEndsWith( 'motored_google=cancelled', $to );
		$this->assertNotEmpty( $q );
	}

	public function test_logs_never_contain_secrets_tokens_codes_state_or_the_email(): void {
		$this->by_sub[ self::SUB ] = 12;
		$q                         = $this->begin();
		$stored                    = $this->stored();
		$jwt                       = $this->token( $stored['nonce'] );
		$this->token_reply         = $this->ok_reply( $jwt );
		Functions\when( 'wc_set_customer_auth_cookie' )->justReturn( null );
		$this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) );

		// A failure path with a transport error that echoes the secret.
		$q                 = $this->begin();
		$stored            = $this->stored();
		$this->token_reply = new \WP_Error( 'http_request_failed', 'oops ' . self::SECRET );
		$this->controller()->callback( $this->request( array( 'code' => self::CODE, 'state' => $q['state'] ) ) );

		$this->assertNotEmpty( $this->logged );
		$dump = (string) json_encode( $this->logged );
		foreach ( array( self::SECRET, self::CODE, $jwt, $q['state'], $q['nonce'], $stored['verifier'], 'cliente@example.com', 'at-secret' ) as $needle ) {
			$this->assertStringNotContainsString( $needle, $dump );
		}
		foreach ( $this->logged as $entry ) {
			$this->assertSame( 'motored-google-login', $entry[2]['source'] );
		}
		$this->assertSame( 12, $this->logged[0][2]['user'] );
		$this->assertSame( 'login', $this->logged[0][2]['result'] );
	}
}
