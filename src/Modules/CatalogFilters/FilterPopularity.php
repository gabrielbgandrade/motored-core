<?php
/**
 * How often each catalog filter value is used (ranking hint for the quick filters).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Every catalog view with filters counts its active values ("product_brand:pirelli", "rodado:17", "oferta:1") in the
 * persistent object cache (Redis), one atomic increment each, kept 60 days. The quick filters rank their suggestions by
 * these counts. Only a hint: without a persistent cache nothing is written (no database writes on customer requests)
 * and, like after a cache flush, the ranking falls back to the size of each option.
 */
final class FilterPopularity {

	public const BUCKET = 'catalog_filter_pop';
	public const TTL    = 5184000; // 60 days.

	/**
	 * Most values counted by one request: a real shopper rarely has more filters on, and a crafted URL with thousands
	 * of values must not turn into thousands of cache writes.
	 */
	public const MAX_KEYS = 10;

	/**
	 * Whether this request already counted.
	 *
	 * @var bool
	 */
	private static bool $recorded = false;

	/**
	 * Counts the active filter values of this catalog view once per request. Only values the catalog really has
	 * (`$labels`, the facet snapshot's facet => slug => name) count, at most MAX_KEYS, and never for crawlers or HEAD
	 * requests: the URL is visitor input, so made-up slugs must not create cache keys or skew the ranking.
	 *
	 * @param FilterState                        $state  Current filters.
	 * @param array<string,array<string,string>> $labels Known values by facet (FacetEngine snapshot `labels`).
	 */
	public static function record( FilterState $state, array $labels ): void {
		if ( self::$recorded || ! Cache::is_persistent() || ! self::countable_request() ) {
			return;
		}
		self::$recorded = true;
		foreach ( self::known_keys( $state, $labels ) as $key ) {
			Cache::incr( self::cache_key( $key ), 1, self::TTL, self::BUCKET );
		}
	}

	/**
	 * The keys of the active filters that exist in the catalog, capped at MAX_KEYS.
	 *
	 * @param FilterState                        $state  Current filters.
	 * @param array<string,array<string,string>> $labels Known values by facet.
	 * @return list<string>
	 */
	public static function known_keys( FilterState $state, array $labels ): array {
		$out = array();
		foreach ( self::keys( $state ) as $key ) {
			[ $facet, $slug ] = explode( ':', $key, 2 ) + array( '', '' );
			if ( 'oferta' !== $facet && ! isset( $labels[ $facet ][ $slug ] ) ) {
				continue;
			}
			$out[] = $key;
			if ( count( $out ) >= self::MAX_KEYS ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Whether this request is a shopper's page view: not HEAD, not a known crawler.
	 */
	public static function countable_request(): bool {
		// phpcs:disable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared, never stored or printed.
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
		$agent  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) $_SERVER['HTTP_USER_AGENT'] ) : '';
		// phpcs:enable WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( 'GET' !== $method || '' === $agent ) {
			return false;
		}
		return ! preg_match( '/bot|crawl|spider|slurp|facebookexternalhit|preview|headless|lighthouse|curl|wget|python|http-client/', $agent );
	}

	/**
	 * Usage counts for the given "facet:slug" keys (0 when unknown).
	 *
	 * @param array<int,string> $keys Keys.
	 * @return array<string,int>
	 */
	public static function scores( array $keys ): array {
		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = Cache::is_persistent() ? Cache::counter( self::cache_key( $key ), self::BUCKET ) : 0;
		}
		return $out;
	}

	/**
	 * The "facet:slug" keys of the active filters (brands, attributes, offers; not the motorcycle or position).
	 *
	 * @param FilterState $state Current filters.
	 * @return list<string>
	 */
	public static function keys( FilterState $state ): array {
		$keys = array();
		foreach ( $state->brands() as $slug ) {
			$keys[] = self::key( 'product_brand', (string) $slug );
		}
		foreach ( $state->attributes() as $facet => $slugs ) {
			foreach ( $slugs as $slug ) {
				$keys[] = self::key( (string) $facet, (string) $slug );
			}
		}
		if ( $state->on_sale() ) {
			$keys[] = self::key( 'oferta', '1' );
		}
		return $keys;
	}

	/**
	 * One option's key.
	 *
	 * @param string $facet Facet.
	 * @param string $slug  Value slug.
	 */
	public static function key( string $facet, string $slug ): string {
		return $facet . ':' . $slug;
	}

	/**
	 * Cache key of an option (short and safe whatever the slug holds).
	 *
	 * @param string $key Option key.
	 */
	private static function cache_key( string $key ): string {
		return 'p_' . md5( $key );
	}
}
