<?php
/**
 * REST routes of the Google sign-in flow: start and callback.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * OAuth 2.0 Authorization Code + PKCE (S256) with OpenID Connect. Both routes answer a 302 with no body.
 *
 * NEVER logged or echoed: authorization code, tokens, client secret, state, verifier, nonce, full e-mail.
 * The WooCommerce session is not loaded in REST requests, so nothing here calls wc_add_notice(): the next page reads
 * the result code from the RESULT_PARAM query argument.
 */
final class OAuthController {

	public const AUTH_URL   = 'https://accounts.google.com/o/oauth2/v2/auth';
	public const TOKEN_URL  = 'https://oauth2.googleapis.com/token';
	public const SCOPE      = 'openid email profile';
	public const LOG_SOURCE = 'motored-google-login';

	/**
	 * Cookie handler.
	 *
	 * @var StateCookie
	 */
	private StateCookie $cookie;

	/**
	 * Account linker.
	 *
	 * @var AccountLinker
	 */
	private AccountLinker $linker;

	/**
	 * Constructor.
	 *
	 * @param StateCookie|null   $cookie Cookie handler.
	 * @param AccountLinker|null $linker Account linker.
	 */
	public function __construct( ?StateCookie $cookie = null, ?AccountLinker $linker = null ) {
		$this->cookie = $cookie ?? new StateCookie();
		$this->linker = $linker ?? new AccountLinker();
	}

	/**
	 * Registers the routes (hooked on rest_api_init, REST requests only).
	 */
	public function register_routes(): void {
		foreach ( array( 'start', 'callback' ) as $route ) {
			register_rest_route(
				Config::REST_NAMESPACE,
				'/google/' . $route,
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, $route ),
					// Public by design: the customer is a visitor. The flow is protected by state, nonce and PKCE.
					'permission_callback' => '__return_true',
				)
			);
		}
	}

	/**
	 * GET /google/start?redirect_to=URL: stores the flow state in the cookie and sends the customer to Google.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function start( \WP_REST_Request $request ): \WP_REST_Response {
		nocache_headers();
		$redirect = $this->clean_redirect( $request->get_param( 'redirect_to' ) );

		if ( ! Config::is_ready() ) {
			$this->log( 'info', Config::RESULT_DISABLED, 'start' );
			return $this->redirect( $this->back_url( $redirect, Config::RESULT_DISABLED ) );
		}
		$issued = $this->cookie->issue( $redirect, time() );
		if ( null === $issued ) {
			$this->log( 'error', Config::RESULT_FAILED, 'start: state could not be stored (libsodium)' );
			return $this->redirect( $this->back_url( $redirect, Config::RESULT_FAILED ) );
		}

		$query = http_build_query(
			array(
				'response_type'         => 'code',
				'client_id'             => Config::client_id(),
				'redirect_uri'          => Config::callback_url(),
				'scope'                 => self::SCOPE,
				'state'                 => $issued['state'],
				'nonce'                 => $issued['nonce'],
				'code_challenge'        => $issued['challenge'],
				'code_challenge_method' => 'S256',
				'prompt'                => 'select_account',
			),
			'',
			'&',
			PHP_QUERY_RFC3986
		);
		return $this->redirect( self::AUTH_URL . '?' . $query );
	}

	/**
	 * GET /google/callback?code&state (or ?error=access_denied): finishes the sign-in.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function callback( \WP_REST_Request $request ): \WP_REST_Response {
		nocache_headers();
		$now     = time();
		$payload = $this->cookie->consume(); // Expired right away: single use, whatever happens next.
		$stored  = null === $payload ? '' : $this->clean_redirect( $payload['redirect'] );

		$error = $request->get_param( 'error' );
		if ( is_string( $error ) && '' !== $error ) {
			$code = 'access_denied' === $error ? Config::RESULT_CANCELLED : Config::RESULT_FAILED;
			$this->log( 'info', $code, 'callback: Google returned an error' );
			return $this->redirect( $this->back_url( $stored, $code ) );
		}

		if ( null === $payload || ! StateCookie::is_fresh( $payload, $now ) ) {
			$this->log( 'info', Config::RESULT_EXPIRED, 'callback: no valid state cookie' );
			return $this->redirect( $this->back_url( $stored, Config::RESULT_EXPIRED ) );
		}
		$state = $request->get_param( 'state' );
		$code  = $request->get_param( 'code' );
		if ( ! is_string( $state ) || ! hash_equals( $payload['state'], $state ) ) {
			$this->log( 'warning', Config::RESULT_EXPIRED, 'callback: state mismatch' );
			return $this->redirect( $this->back_url( $stored, Config::RESULT_EXPIRED ) );
		}
		if ( ! is_string( $code ) || '' === $code || ! Config::is_ready() ) {
			$this->log( 'warning', Config::RESULT_FAILED, 'callback: missing code or module not ready' );
			return $this->redirect( $this->back_url( $stored, Config::RESULT_FAILED ) );
		}

		$jwt = $this->exchange( $code, $payload['verifier'] );
		if ( null === $jwt ) {
			return $this->redirect( $this->back_url( $stored, Config::RESULT_FAILED ) );
		}

		$token = IdToken::validate( $jwt, Config::client_id(), $payload['nonce'], $now );
		if ( ! $token['ok'] ) {
			$result = IdToken::FAIL_UNVERIFIED === $token['reason'] ? Config::RESULT_UNVERIFIED : Config::RESULT_FAILED;
			$this->log( 'warning', $result, 'callback: id_token rejected (' . $token['reason'] . ')' );
			return $this->redirect( $this->back_url( $stored, $result ) );
		}

		$resolved = $this->linker->resolve( $token['claims'] );
		if ( 0 === $resolved['user_id'] ) {
			$this->log( 'warning', $resolved['code'], 'callback: account not resolved' );
			return $this->redirect( $this->back_url( $stored, $resolved['code'] ) );
		}
		if ( ! $this->linker->sign_in( $resolved['user_id'] ) ) {
			$this->log( 'warning', Config::RESULT_FAILED, 'callback: sign-in refused', $resolved['user_id'] );
			return $this->redirect( $this->back_url( $stored, Config::RESULT_FAILED ) );
		}

		$this->log( 'info', $resolved['code'], 'callback: signed in', $resolved['user_id'] );
		return $this->redirect( $this->back_url( $stored, $resolved['code'] ) );
	}

	/**
	 * Exchanges the authorization code for tokens (the module's only synchronous external HTTP call). Returns the
	 * id_token, or null on any failure (already logged without secrets).
	 *
	 * @param string $code     Authorization code.
	 * @param string $verifier PKCE code verifier.
	 */
	private function exchange( string $code, string $verifier ): ?string {
		$response = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout'             => 10,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 65536,
				'headers'             => array( 'Accept' => 'application/json' ),
				'body'                => array(
					'grant_type'    => 'authorization_code',
					'code'          => $code,
					'client_id'     => Config::client_id(),
					'client_secret' => Config::client_secret(),
					'redirect_uri'  => Config::callback_url(),
					'code_verifier' => $verifier,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			$this->log( 'warning', Config::RESULT_FAILED, 'token: transport error (' . $response->get_error_code() . ')' );
			return null;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			$this->log( 'warning', Config::RESULT_FAILED, 'token: HTTP ' . $status );
			return null;
		}
		$body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) || ! isset( $body['id_token'] ) || ! is_string( $body['id_token'] ) || '' === $body['id_token'] ) {
			$this->log( 'warning', Config::RESULT_FAILED, 'token: no id_token in the answer' );
			return null;
		}
		return $body['id_token'];
	}

	/**
	 * Where to send the customer with a result: the stored URL (checkout stays checkout) or My Account.
	 *
	 * @param string $stored Validated stored redirect ('' = unknown).
	 * @param string $result Config::RESULT_*.
	 */
	private function back_url( string $stored, string $result ): string {
		$fallback = (string) wc_get_page_permalink( 'myaccount' );
		$target   = '' !== $stored ? $stored : $fallback;
		$target   = (string) wp_validate_redirect( $target, $fallback );
		return add_query_arg( Config::RESULT_PARAM, $result, remove_query_arg( Config::RESULT_PARAM, $target ) );
	}

	/**
	 * A same-site absolute or relative URL, or '' (invalid, foreign host).
	 *
	 * @param mixed $value Raw value.
	 */
	private function clean_redirect( $value ): string {
		if ( ! is_string( $value ) || '' === $value ) {
			return '';
		}
		$url = esc_url_raw( $value );
		if ( '' === $url ) {
			return '';
		}
		return (string) wp_validate_redirect( $url, '' );
	}

	/**
	 * 302 with a Location header and no body.
	 *
	 * @param string $url Destination.
	 */
	private function redirect( string $url ): \WP_REST_Response {
		$response = new \WP_REST_Response( null, 302 );
		$response->header( 'Location', $url );
		return $response;
	}

	/**
	 * Logs to WooCommerce > Status > Logs (source motored-google-login) honoring the plugin's log level. Result code
	 * and user ID only.
	 *
	 * @param string $level   PSR-3 level.
	 * @param string $result  Config::RESULT_*.
	 * @param string $message Short fixed text (no secrets, no personal data).
	 * @param int    $user_id User ID (0 = none).
	 */
	private function log( string $level, string $result, string $message, int $user_id = 0 ): void {
		if ( ! Logger::should_log( $level, (string) Options::get( 'general', 'log_level', 'warning' ) ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		$context = array(
			'source' => self::LOG_SOURCE,
			'result' => $result,
		);
		if ( $user_id > 0 ) {
			$context['user'] = $user_id;
		}
		wc_get_logger()->log( $level, Logger::redact_string( $message ), $context );
	}
}
