<?php
/**
 * Umami collection API and manual script health check.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Uses the public collection protocol without administrative credentials.
 */
final class Umami {

	/**
	 * Standard browser User-Agent so Umami's isbot filter does not discard server-side transactions.
	 */
	private const USER_AGENT = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

	/**
	 * Validate an administrator-configured HTTPS endpoint, without network I/O.
	 *
	 * @param string $url URL to validate.
	 * @return string Normalized URL, or an empty string.
	 */
	public static function destination( string $url ): string {
		if ( strlen( $url ) > 512 || ! preg_match( '~\Ahttps://([a-z0-9.-]+)(?::443)?(/[a-z0-9._/-]*)?\z~i', $url, $matches ) ) {
			return '';
		}

		$host = strtolower( $matches[1] );
		$path = $matches[2] ?? '';
		if ( strlen( $host ) > 253 ||
			! preg_match( '/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])\z/', $host ) ||
			preg_match( '~(?:^|/)\.\.?(?:/|$)|//~', $path ) ) {
			return '';
		}

		return 'https://' . $host . rtrim( $path, '/' );
	}

	/**
	 * Validate the public Website ID.
	 *
	 * @param string $id Website identifier.
	 */
	public static function website_id( string $id ): bool {
		return 1 === preg_match( '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $id );
	}

	/**
	 * Check only script availability; never write data to the website.
	 *
	 * @param string $url Configured script URL.
	 */
	public static function script_available( string $url ): bool {
		$url = self::destination( $url );
		if ( '' === $url ) {
			return false;
		}

		$response = wp_safe_remote_get( $url, self::request_args() );
		$status   = (int) wp_remote_retrieve_response_code( $response );
		$type     = wp_remote_retrieve_header( $response, 'content-type' );

		return 200 <= $status && 300 > $status && is_string( $type ) &&
			1 === preg_match( '~^(?:application|text)/(?:x-)?(?:java|ecma)script(?:;|$)~i', $type );
	}

	/**
	 * Deliver a previously validated transactional event from a background worker.
	 *
	 * @param array<string,mixed> $settings Saved analytics settings.
	 * @param string              $name     Catalog event name.
	 * @param array<string,mixed> $data     Normalized scalar event data.
	 * @param string              $hostname Optional validated storefront host from the checkout grant.
	 * @return 'sent'|'ambiguous'|'rejected' Safe delivery outcome.
	 */
	public static function send( array $settings, string $name, array $data, string $hostname = '' ): string {
		$base = self::destination( (string) ( $settings['base_url'] ?? '' ) );
		$id   = (string) ( $settings['website_id'] ?? '' );
		$host = '' !== $hostname ? strtolower( trim( $hostname ) ) : wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === $base || ! self::website_id( $id ) || ! is_string( $host ) || '' === $host || strlen( $host ) > 100 ) {
			return 'rejected';
		}

		$body = wp_json_encode(
			array(
				'type'    => 'event',
				'payload' => array(
					'website'  => $id,
					'hostname' => $host,
					'url'      => '/analytics/transactions',
					'name'     => $name,
					'data'     => $data,
				),
			)
		);
		if ( ! is_string( $body ) || strlen( $body ) > 4096 ) {
			return 'rejected';
		}

		$response = wp_safe_remote_post(
			$base . '/api/send',
			array_merge(
				self::request_args(),
				array(
					'headers'    => array( 'Content-Type' => 'application/json' ),
					'user-agent' => self::USER_AGENT,
					'body'       => $body,
				)
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'ambiguous';
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		// A proxy can respond with 429 after forwarding the POST. Umami does not document
		// a pre-commit acknowledgement for this response or an idempotency key for a resend.
		if ( 400 <= $status && 500 > $status && ! in_array( $status, array( 408, 429, 499 ), true ) ) {
			return 'rejected';
		}
		if ( 200 <= $status && 300 > $status ) {
			$ack = json_decode( wp_remote_retrieve_body( $response ), true, 4 );
			if ( is_array( $ack ) && isset( $ack['sessionId'], $ack['visitId'] ) &&
				is_string( $ack['sessionId'] ) && is_string( $ack['visitId'] ) &&
				self::website_id( $ack['sessionId'] ) && self::website_id( $ack['visitId'] ) ) {
				return 'sent';
			}
			if ( is_array( $ack ) && 'boop' === ( $ack['beep'] ?? null ) ) {
				return 'rejected';
			}
		}

		return 'ambiguous';
	}

	/**
	 * Shared safe HTTP arguments; follow no redirects and never store responses.
	 *
	 * @return array<string,mixed>
	 */
	private static function request_args(): array {
		return array(
			'timeout'             => 5,
			'redirection'         => 0,
			'sslverify'           => true,
			'limit_response_size' => 4096,
		);
	}
}
