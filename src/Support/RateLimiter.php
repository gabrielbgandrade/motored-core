<?php
/**
 * Per-client request limiter for public endpoints.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Fixed-window counter per client IP and scope, kept in the object cache.
 *
 * - Only enforced with a persistent object cache (Redis): without it a counter would be a DB write per request, which
 *   is the load this class exists to avoid, so every request is allowed.
 * - Fails open when the cache does not answer (Redis down): it protects the server, it never decides correctness.
 * - The client IP comes from WooCommerce (`WC_Geolocation::get_ip_address()`, which reads the proxy headers), so a
 *   reverse proxy does not make every visitor share one counter. The IP is hashed in the key.
 */
final class RateLimiter {

	public const BUCKET = 'ratelimit';

	/**
	 * Registers a hit and tells whether the request may proceed.
	 *
	 * @param string $scope  Endpoint name.
	 * @param int    $limit  Allowed hits per window.
	 * @param int    $window Window in seconds.
	 * @param int    $now    Unix time (injectable for tests).
	 */
	public static function allow( string $scope, int $limit, int $window = 60, int $now = 0 ): bool {
		if ( ! Cache::is_persistent() || $limit <= 0 || $window <= 0 ) {
			return true;
		}
		$now   = $now > 0 ? $now : time();
		$slot  = intdiv( $now, $window );
		$count = Cache::incr( $scope . ':' . md5( self::client_ip() ) . ':' . $slot, 1, $window * 2, self::BUCKET );
		return false === $count || $count <= $limit;
	}

	/**
	 * Sends a 429 JSON answer with Retry-After and stops.
	 *
	 * @param int $retry_after Seconds.
	 */
	public static function reject( int $retry_after = 60 ): void {
		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . max( 1, $retry_after ) );
		}
		wp_send_json_error( array( 'message' => __( 'Too many requests. Try again in a moment.', 'motored-core' ) ), 429 );
	}

	/**
	 * The same answer for REST routes: a 429 error with Retry-After.
	 *
	 * @param int $retry_after Seconds.
	 */
	public static function rest_error( int $retry_after = 60 ): \WP_Error {
		if ( ! headers_sent() ) {
			header( 'Retry-After: ' . max( 1, $retry_after ) );
		}
		return new \WP_Error( 'motored_rate_limited', __( 'Too many requests. Try again in a moment.', 'motored-core' ), array( 'status' => 429 ) );
	}

	/**
	 * Client IP as WooCommerce resolves it (proxy aware), else REMOTE_ADDR.
	 */
	public static function client_ip(): string {
		if ( class_exists( '\WC_Geolocation' ) ) {
			$ip = (string) \WC_Geolocation::get_ip_address();
			if ( '' !== $ip ) {
				return $ip;
			}
		}
		return isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
	}
}
