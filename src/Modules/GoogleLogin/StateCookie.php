<?php
/**
 * Encrypted single-use cookie that carries the OAuth state between "start" and "callback".
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Support\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Holds `{state, verifier, nonce, redirect, time}` as JSON encrypted with Support\Secrets (libsodium secretbox:
 * authenticated, so a tampered or forged cookie never decrypts). HttpOnly, Secure on HTTPS, SameSite=Lax (the
 * callback is a top-level GET navigation from Google, which Lax sends), 10 minutes, scoped to the path of the
 * module's REST routes. No transient and no database write. consume() expires the cookie immediately: single use.
 */
final class StateCookie {

	public const NAME        = 'motored_google_oauth';
	public const SECURE_NAME = '__Secure-motored_google_oauth';
	public const TTL         = 600;

	/** Clock skew tolerated for a cookie stamped slightly in the future. */
	private const SKEW = 60;

	private const MAX_REDIRECT = 1000;

	/**
	 * Sends a cookie: (name, value, options). Replaceable in tests.
	 *
	 * @var callable
	 */
	private $emit;

	/**
	 * Constructor.
	 *
	 * @param callable|null $emit Cookie sender with the signature of setcookie( $name, $value, $options ).
	 */
	public function __construct( ?callable $emit = null ) {
		$this->emit = $emit ?? 'setcookie';
	}

	/**
	 * Generates state, PKCE verifier and OIDC nonce, stores them in the cookie and returns what Google needs.
	 * Null when the data cannot be encrypted (libsodium missing).
	 *
	 * @param string $redirect Validated URL to return to ('' = none).
	 * @param int    $now      Unix time.
	 * @return array{state:string,nonce:string,challenge:string}|null
	 */
	public function issue( string $redirect, int $now ): ?array {
		$state    = self::random();
		$nonce    = self::random();
		$verifier = self::random();

		$json   = wp_json_encode(
			array(
				'state'    => $state,
				'verifier' => $verifier,
				'nonce'    => $nonce,
				'redirect' => strlen( $redirect ) > self::MAX_REDIRECT ? '' : $redirect,
				'time'     => $now,
			)
		);
		$sealed = is_string( $json ) ? Secrets::encrypt( $json ) : null;
		if ( null === $sealed ) {
			return null;
		}
		$this->send( $sealed, $now + self::TTL );
		return array(
			'state'     => $state,
			'nonce'     => $nonce,
			'challenge' => self::challenge( $verifier ),
		);
	}

	/**
	 * Reads the cookie and expires it right away (single use). Null when missing, forged or unreadable.
	 * The age is NOT checked here: use is_fresh() (an expired cookie still tells where the customer came from).
	 *
	 * @return array{state:string,verifier:string,nonce:string,redirect:string,time:int}|null
	 */
	public function consume(): ?array {
		$name = self::cookie_name();
		$raw  = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? wp_unslash( $_COOKIE[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Authenticated by decryption below.
		if ( '' === $raw ) {
			return null;
		}
		unset( $_COOKIE[ $name ] );
		$this->send( '', 1 );

		$plain = Secrets::decrypt( $raw );
		$data  = null !== $plain ? json_decode( $plain, true ) : null;
		if ( ! is_array( $data ) ) {
			return null;
		}
		foreach ( array( 'state', 'verifier', 'nonce' ) as $key ) {
			if ( ! isset( $data[ $key ] ) || ! is_string( $data[ $key ] ) || '' === $data[ $key ] ) {
				return null;
			}
		}
		if ( ! isset( $data['time'] ) || ! is_int( $data['time'] ) ) {
			return null;
		}
		return array(
			'state'    => $data['state'],
			'verifier' => $data['verifier'],
			'nonce'    => $data['nonce'],
			'redirect' => isset( $data['redirect'] ) && is_string( $data['redirect'] ) ? $data['redirect'] : '',
			'time'     => $data['time'],
		);
	}

	/**
	 * Whether a consumed payload is still inside its 10-minute window.
	 *
	 * @param array{time:int} $payload Payload of consume().
	 * @param int             $now     Unix time.
	 */
	public static function is_fresh( array $payload, int $now ): bool {
		$age = $now - $payload['time'];
		return $age >= -self::SKEW && $age <= self::TTL;
	}

	/**
	 * PKCE S256 code challenge: base64url( sha256( verifier ) ) (RFC 7636, section 4.2).
	 *
	 * @param string $verifier Code verifier.
	 */
	public static function challenge( string $verifier ): string {
		return self::base64url( hash( 'sha256', $verifier, true ) );
	}

	/**
	 * 256 random bits, base64url (43 characters): valid as state, nonce and PKCE verifier (RFC 7636: 43-128).
	 */
	private static function random(): string {
		return self::base64url( random_bytes( 32 ) );
	}

	/**
	 * Base64url without padding.
	 *
	 * @param string $binary Raw bytes.
	 */
	private static function base64url( string $binary ): string {
		return rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Binary to text, not obfuscation.
	}

	/**
	 * Sends (or expires, with an empty value) the cookie.
	 *
	 * @param string $value   Cookie value.
	 * @param int    $expires Unix time.
	 */
	private function send( string $value, int $expires ): void {
		( $this->emit )(
			self::cookie_name(),
			$value,
			array(
				'expires'  => $expires,
				'path'     => self::path(),
				'secure'   => self::secure(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/**
	 * Whether the site is served over HTTPS: is_ssl() is false behind a TLS-terminating proxy that does not forward
	 * the scheme, wp_is_using_https() reads the site URL instead.
	 */
	private static function secure(): bool {
		return is_ssl() || wp_is_using_https();
	}

	/**
	 * Cookie name for this request: the `__Secure-` prefix (which browsers only accept with the Secure flag) over
	 * HTTPS, the plain name otherwise. Writing and reading use the same rule.
	 */
	public static function cookie_name(): string {
		return self::secure() ? self::SECURE_NAME : self::NAME;
	}

	/**
	 * Path of the REST routes (the cookie is only sent to them); "/" when the URL has none (plain permalinks).
	 */
	private static function path(): string {
		$path = wp_parse_url( rest_url( Config::REST_NAMESPACE . '/google/' ), PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
