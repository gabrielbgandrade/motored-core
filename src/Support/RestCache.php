<?php
/**
 * HTTP cache helper for public REST GET responses (Cache-Control + ETag + real 304 revalidation).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Builds cacheable REST responses and answers `If-None-Match` with an empty 304.
 */
final class RestCache {

	/**
	 * 304 responses produced here (they must not get a JSON body from the REST server).
	 *
	 * @var \WeakMap<object,bool>|null
	 */
	private static ?\WeakMap $not_modified = null;

	/**
	 * Whether the `rest_pre_serve_request` filter is registered for this request.
	 *
	 * @var bool
	 */
	private static bool $hooked = false;

	/**
	 * Builds a public cacheable response; returns a bodyless 304 when the client's ETag still matches.
	 *
	 * @param \WP_REST_Request    $request Request.
	 * @param array<string,mixed> $data    Payload.
	 * @param int                 $max_age Max-age seconds.
	 * @param int                 $swr     Stale-while-revalidate seconds.
	 */
	public static function response( \WP_REST_Request $request, array $data, int $max_age, int $swr ): \WP_REST_Response {
		$etag  = '"' . substr( md5( (string) wp_json_encode( $data ) ), 0, 16 ) . '"';
		$cache = 'public, max-age=' . $max_age . ', stale-while-revalidate=' . $swr;

		// Minimal request doubles in isolated tests may lack get_header(); treat them as "no validator".
		$sent = is_callable( array( $request, 'get_header' ) ) ? (string) $request->get_header( 'if_none_match' ) : '';
		if ( self::etag_matches( $sent, $etag ) ) {
			$res = new \WP_REST_Response( null, 304 );
			self::mark( $res );
		} else {
			$res = new \WP_REST_Response( $data, 200 );
		}
		$res->header( 'Cache-Control', $cache );
		$res->header( 'ETag', $etag );
		return $res;
	}

	/**
	 * Weak comparison of an `If-None-Match` header (list, `W/` prefix or `*`) against an ETag.
	 *
	 * @param string $header If-None-Match header value.
	 * @param string $etag   Quoted ETag.
	 */
	public static function etag_matches( string $header, string $etag ): bool {
		$header = trim( $header );
		if ( '' === $header ) {
			return false;
		}
		if ( '*' === $header ) {
			return true;
		}
		foreach ( explode( ',', $header ) as $candidate ) {
			$candidate = trim( $candidate );
			if ( str_starts_with( $candidate, 'W/' ) ) {
				$candidate = substr( $candidate, 2 );
			}
			if ( '' !== $candidate && $candidate === $etag ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Filter callback: WordPress already sent status and headers; marking the 304 as served skips the JSON body.
	 *
	 * @param mixed $served Whether the request was already served.
	 * @param mixed $result Response about to be echoed.
	 * @return mixed
	 */
	public static function skip_body( $served, $result ) {
		if ( null !== self::$not_modified && is_object( $result ) && isset( self::$not_modified[ $result ] ) ) {
			return true;
		}
		return $served;
	}

	/**
	 * Remembers a 304 response and registers the serve filter once per request.
	 *
	 * @param \WP_REST_Response $res 304 response.
	 */
	private static function mark( \WP_REST_Response $res ): void {
		if ( null === self::$not_modified ) {
			self::$not_modified = new \WeakMap();
		}
		self::$not_modified[ $res ] = true;
		if ( ! self::$hooked ) {
			self::$hooked = true;
			add_filter( 'rest_pre_serve_request', array( self::class, 'skip_body' ), 10, 2 );
		}
	}
}
