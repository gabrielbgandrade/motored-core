<?php
/**
 * How often each catalog filter value is used (ranking hint for the quick filters).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Counts popular quick-filter values ("product_brand:pirelli", "rodado:17", "oferta:1") in Redis with
 * strict write amplification guards:
 * - Only facets consumed by quick filters are counted (TRACKED_FACETS).
 * - Combinatorial/deep states (> 2 active groups or > 2 values in a facet) are skipped.
 * - Counts are sampled (1 in SAMPLE_RATE shallow shopper hits).
 * - Reads batch all keys in a single MGET via Cache::counters().
 */
final class FilterPopularity {

	public const BUCKET                      = 'catalog_filter_pop';
	public const TTL                         = 5184000; // 60 days.
	public const SAMPLE_RATE                 = 10;
	public const MAX_RECORD_GROUPS           = 2;
	public const MAX_RECORD_VALUES_PER_GROUP = 2;

	/**
	 * Only facets actually consumed by FilterRenderer::quick_items() are counted in Redis.
	 *
	 * @var list<string>
	 */
	public const TRACKED_FACETS = array(
		'product_brand',
		TireSpecs::ATTR_RIM,
		TireSpecs::ATTR_WIDTH,
		TireSpecs::ATTR_PROFILE,
		TireSpecs::ATTR_CONSTRUCTION,
		TireSpecs::ATTR_TUBE,
		'oferta',
	);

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
	 * Per-request memo of read popularity scores keyed by "facet:slug".
	 *
	 * @var array<string,int>
	 */
	private static array $scores_memo = array();

	/**
	 * Counts tracked shallow filter values once per request using probabilistic sampling.
	 * Only values present in the catalog snapshot count; crawlers, HEAD, deep combos and high-cardinality facets are skipped.
	 *
	 * @param FilterState                        $state   Current filters.
	 * @param array<string,array<string,string>> $labels  Known values by facet (FacetEngine snapshot `labels`).
	 * @param callable|null                      $sampler Optional callable():bool overriding 1-in-SAMPLE_RATE sampling (tests).
	 */
	public static function record( FilterState $state, array $labels, ?callable $sampler = null ): void {
		if ( self::$recorded || ! Cache::is_persistent() || ! self::countable_request() ) {
			return;
		}
		self::$recorded = true;
		$groups         = $state->filter_group_count();
		if ( 0 === $groups || $groups > self::MAX_RECORD_GROUPS || $state->max_values_in_any_facet() > self::MAX_RECORD_VALUES_PER_GROUP ) {
			return;
		}
		$tracked = array();
		foreach ( self::known_keys( $state, $labels ) as $key ) {
			[ $facet ] = explode( ':', $key, 2 ) + array( '' );
			if ( in_array( $facet, self::TRACKED_FACETS, true ) ) {
				$tracked[] = $key;
			}
		}
		if ( empty( $tracked ) ) {
			return;
		}
		$should_sample = null !== $sampler
			? (bool) $sampler()
			: ( 1 === ( function_exists( 'wp_rand' ) ? wp_rand( 1, self::SAMPLE_RATE ) : random_int( 1, self::SAMPLE_RATE ) ) );
		if ( ! $should_sample ) {
			return;
		}
		foreach ( $tracked as $key ) {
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
	 * Usage counts for the given "facet:slug" keys (0 when unknown), fetched in one MGET and memoized per request.
	 *
	 * @param array<int,string> $keys Keys.
	 * @return array<string,int>
	 */
	public static function scores( array $keys ): array {
		$out     = array();
		$missing = array();
		foreach ( $keys as $key ) {
			if ( array_key_exists( $key, self::$scores_memo ) ) {
				$out[ $key ] = self::$scores_memo[ $key ];
			} elseif ( ! Cache::is_persistent() ) {
				$out[ $key ] = 0;
			} else {
				$missing[ self::cache_key( $key ) ] = $key;
			}
		}
		if ( ! empty( $missing ) ) {
			$fetched = Cache::counters( array_keys( $missing ), self::BUCKET );
			foreach ( $missing as $ck => $orig_key ) {
				$score                          = (int) ( $fetched[ $ck ] ?? 0 );
				self::$scores_memo[ $orig_key ] = $score;
				$out[ $orig_key ]               = $score;
			}
		}
		return $out;
	}

	/**
	 * Resets per-request memoized state (unit tests and long-running processes).
	 */
	public static function reset(): void {
		self::$recorded    = false;
		self::$scores_memo = array();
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
