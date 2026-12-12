<?php
/**
 * Claims of a Google ID token (OpenID Connect).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Pure: no WordPress calls, no I/O. Decodes the payload of the JWT and validates its claims.
 *
 * The signature is intentionally NOT verified: the token is received straight from Google's token endpoint over
 * TLS in answer to our own authenticated request (client secret + PKCE verifier), so OpenID Connect Core 3.1.3.7
 * item 6 allows trusting the TLS server validation instead. The token never travels through the browser.
 */
final class IdToken {

	public const FAIL_MALFORMED  = 'malformed';
	public const FAIL_ISSUER     = 'issuer';
	public const FAIL_AUDIENCE   = 'audience';
	public const FAIL_EXPIRED    = 'expired';
	public const FAIL_NONCE      = 'nonce';
	public const FAIL_UNVERIFIED = 'unverified';
	public const FAIL_INCOMPLETE = 'incomplete';

	/** Seconds of clock skew tolerated on `exp`. */
	public const SKEW = 60;

	private const ISSUERS = array( 'accounts.google.com', 'https://accounts.google.com' );

	/**
	 * Validates the token.
	 *
	 * @param string $jwt       Compact JWT (header.payload.signature).
	 * @param string $client_id Our OAuth client ID (expected audience).
	 * @param string $nonce     Nonce stored when the flow started.
	 * @param int    $now       Unix time (injected for tests).
	 * @return array{ok:bool,reason:string,claims:array{sub:string,email:string,given_name:string,family_name:string}}
	 */
	public static function validate( string $jwt, string $client_id, string $nonce, int $now ): array {
		$empty  = array(
			'sub'         => '',
			'email'       => '',
			'given_name'  => '',
			'family_name' => '',
		);
		$fail   = static fn( string $reason ): array => array(
			'ok'     => false,
			'reason' => $reason,
			'claims' => $empty,
		);
		$claims = self::payload( $jwt );
		if ( null === $claims || '' === $client_id || '' === $nonce ) {
			return $fail( self::FAIL_MALFORMED );
		}

		if ( ! isset( $claims['iss'] ) || ! is_string( $claims['iss'] ) || ! in_array( $claims['iss'], self::ISSUERS, true ) ) {
			return $fail( self::FAIL_ISSUER );
		}
		if ( ! self::audience_ok( $claims, $client_id ) ) {
			return $fail( self::FAIL_AUDIENCE );
		}
		if ( ! isset( $claims['exp'] ) || ! is_int( $claims['exp'] ) || $claims['exp'] + self::SKEW <= $now ) {
			return $fail( self::FAIL_EXPIRED );
		}
		if ( ! isset( $claims['nonce'] ) || ! is_string( $claims['nonce'] ) || ! hash_equals( $nonce, $claims['nonce'] ) ) {
			return $fail( self::FAIL_NONCE );
		}
		// Strictly the boolean true: a string "true", 1 or a missing claim is not a verified address.
		if ( ! isset( $claims['email_verified'] ) || true !== $claims['email_verified'] ) {
			return $fail( self::FAIL_UNVERIFIED );
		}
		$sub   = isset( $claims['sub'] ) && is_string( $claims['sub'] ) ? $claims['sub'] : '';
		$email = isset( $claims['email'] ) && is_string( $claims['email'] ) ? trim( $claims['email'] ) : '';
		if ( '' === $sub || strlen( $sub ) > 255 || '' === $email || false === filter_var( $email, FILTER_VALIDATE_EMAIL ) ) {
			return $fail( self::FAIL_INCOMPLETE );
		}

		return array(
			'ok'     => true,
			'reason' => '',
			'claims' => array(
				'sub'         => $sub,
				'email'       => $email,
				'given_name'  => self::text( $claims, 'given_name' ),
				'family_name' => self::text( $claims, 'family_name' ),
			),
		);
	}

	/**
	 * Decoded payload of a compact JWT (no signature check), or null when it is not one.
	 *
	 * @param string $jwt Compact JWT.
	 * @return array<string,mixed>|null
	 */
	public static function payload( string $jwt ): ?array {
		$parts = explode( '.', $jwt );
		if ( 3 !== count( $parts ) || '' === $parts[1] ) {
			return null;
		}
		$json = base64_decode( strtr( $parts[1], '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Text to binary, not obfuscation.
		if ( false === $json ) {
			return null;
		}
		$data = json_decode( $json, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * `aud` is our client ID, or a list that contains it with `azp` equal to it.
	 *
	 * @param array<string,mixed> $claims    Claims.
	 * @param string              $client_id Our client ID.
	 */
	private static function audience_ok( array $claims, string $client_id ): bool {
		$aud = $claims['aud'] ?? null;
		if ( is_string( $aud ) ) {
			return hash_equals( $client_id, $aud );
		}
		if ( is_array( $aud ) && in_array( $client_id, $aud, true ) ) {
			return isset( $claims['azp'] ) && is_string( $claims['azp'] ) && hash_equals( $client_id, $claims['azp'] );
		}
		return false;
	}

	/**
	 * Short plain text claim (names), '' when missing.
	 *
	 * @param array<string,mixed> $claims Claims.
	 * @param string              $key    Claim name.
	 */
	private static function text( array $claims, string $key ): string {
		$value = $claims[ $key ] ?? '';
		return is_string( $value ) ? trim( mb_substr( $value, 0, 100 ) ) : '';
	}
}
