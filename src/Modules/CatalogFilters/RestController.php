<?php
/**
 * Public REST endpoints for CatalogFilters: versioned size combinations JSON and the tire finder motorcycle lookup.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\ProductIndexRepository;
use Motored\Core\Support\Cache;
use Motored\Core\Support\RateLimiter;
use Motored\Core\Support\RestCache;
use Motored\Core\Support\SearchIntent;
use Motored\Core\Support\SearchText;

defined( 'ABSPATH' ) || exit;

/**
 * Serves cache-friendly public GET endpoints without running LIKE queries against wp_posts.
 */
final class RestController {

	public const NAMESPACE       = 'motored/v1';
	public const MAX_QUERY_CHARS = 60;  // Longer input is not a motorcycle name.
	public const MAX_MODELS      = 40;  // Rows of the finder list (it scrolls).
	public const FINDER_LIMIT    = 120; // Requests per minute per IP (the finder asks once per pause while typing).

	/**
	 * Declares GET /filters/sizes and GET /finder/bikes.
	 */
	public function register_routes(): void {
		if ( ! Config::enabled() ) {
			return;
		}

		register_rest_route(
			self::NAMESPACE,
			'/filters/sizes/(?P<ver>[a-zA-Z0-9_-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_sizes' ),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/filters/sizes',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_sizes' ),
				'permission_callback' => '__return_true',
			)
		);

		if ( ! \Motored\Core\Modules\Compatibility\Config::enabled() ) {
			return;
		}
		register_rest_route(
			self::NAMESPACE,
			'/finder/bikes',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_finder_bikes' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q' => array(
						'required'          => false,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);
	}

	/**
	 * Public GET /motored/v1/filters/sizes — compact versioned Ancho/Perfil/Rodado cascade JSON.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_sizes( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		try {
			$snapshot = FacetEngine::snapshot();
		} catch ( \RuntimeException $exception ) {
			return self::snapshot_error();
		}
		$combos  = FacetEngine::size_combinations( $snapshot, Config::only_in_stock() );
		$version = SnapshotInvalidator::version();
		// Kit sizes live in the Compatibility index (one query, cached per catalog version and capped at an hour).
		$pairs = \Motored\Core\Modules\Compatibility\Config::enabled()
			? Cache::remember( 'kit_pairs_' . $version, array( ProductIndexRepository::class, 'kit_size_pairs' ), HOUR_IN_SECONDS, SnapshotInvalidator::BUCKET )
			: array();
		return RestCache::response(
			$request,
			array(
				'version' => $version,
				'sizes'   => $combos,
				'kits'    => FacetEngine::kit_pairs( $snapshot, Config::only_in_stock(), is_array( $pairs ) ? $pairs : array() ),
				'brands'  => FacetEngine::brand_counts( $snapshot, Config::only_in_stock() ),
			),
			300,
			600
		);
	}

	/**
	 * Public GET /motored/v1/finder/bikes?q= — motorcycle models matching the typed brand or model, with their
	 * published versions (one cached array scanned in PHP, no SQL per request).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_finder_bikes( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! RateLimiter::allow( 'finder', self::FINDER_LIMIT ) ) {
			return RateLimiter::rest_error();
		}
		$raw_q  = mb_substr( (string) $request->get_param( 'q' ), 0, self::MAX_QUERY_CHARS );
		$result = self::find_models( $raw_q, CatalogRepository::finder_model_index() );
		return RestCache::response(
			$request,
			array(
				'q'      => SearchText::normalize( $raw_q ),
				'models' => $result['models'],
				'more'   => $result['more'],
			),
			300,
			600
		);
	}

	/**
	 * Pure finder matcher: every typed word (filler and riding style words aside) must appear in the model's haystack (accent, case and spacing
	 * insensitive). Best first: the model name starts with the query, then "brand model" starts with it, then the
	 * rest, each alphabetical.
	 *
	 * @param string                                                                                                          $raw_q Raw user query.
	 * @param list<array{b:string,m:string,cc:int,y:string,h:string,v:list<array{s:string,y:string,f?:int,t?:int,x:string}>}> $index Output of CatalogRepository::finder_model_index().
	 * @param int                                                                                                             $limit Max models.
	 * @return array{models:list<array{brand:string,model:string,cc:int,years:string,versions:list<array{slug:string,years:string,year_from:int,year_to:int,variant:string}>}>,more:int}
	 */
	public static function find_models( string $raw_q, array $index, int $limit = self::MAX_MODELS ): array {
		// "cubierta royal enfield interceptor con tacos" looks for "royal enfield interceptor" (SearchIntent); a text made
		// only of filler ("moto") is matched as typed, so "Moto Guzzi" is still found.
		$q = SearchIntent::bike_text( $raw_q );
		$q = '' !== $q ? $q : SearchText::normalize( $raw_q );
		if ( mb_strlen( $q ) < 2 ) {
			return array(
				'models' => array(),
				'more'   => 0,
			);
		}
		// An ABS alias can belong to the whole model, including its "Sin ABS" versions.
		$abs     = SearchIntent::abs_variant( $q );
		$compact = SearchText::compact( $q );
		$parts   = SearchText::query_parts( $q );
		$scored  = array();
		foreach ( $index as $i => $row ) {
			if ( ! SearchText::matches_parts( (string) $row['h'], $parts ) ) {
				continue;
			}
			if ( '' !== $abs ) {
				$versions = array_filter(
					$row['v'],
					static fn( array $version ): bool => SearchIntent::abs_variant( $row['m'] . ' ' . $version['x'] ) === $abs
				);
				if ( ! $versions ) {
					continue;
				}
				$index[ $i ]['v'] = array_values( $versions );
			}
			$model_c  = SearchText::compact( (string) $row['m'] );
			$full_c   = SearchText::compact( (string) $row['b'] . ' ' . (string) $row['m'] );
			$score    = str_starts_with( $model_c, $compact ) ? 0 : ( str_starts_with( $full_c, $compact ) ? 1 : 2 );
			$scored[] = array( $score, mb_strtolower( (string) $row['b'] . ' ' . (string) $row['m'] ), $i );
		}
		// "cb 300": the words also match "CB1300" one by one; when some models hold the words written together
		// ("cb300" in "CB300F"), only those answer.
		if ( count( $parts['tokens'] ) > 1 && '' !== $parts['whole'] ) {
			$joined = array_values( array_filter( $scored, static fn( array $hit ): bool => str_contains( (string) $index[ $hit[2] ]['h'], $parts['whole'] ) ) );
			if ( ! empty( $joined ) ) {
				$scored = $joined;
			}
		}
		usort(
			$scored,
			static fn( array $a, array $b ): int => 0 !== ( $a[0] <=> $b[0] ) ? $a[0] <=> $b[0] : strnatcmp( $a[1], $b[1] )
		);
		$models = array();
		foreach ( array_slice( $scored, 0, max( 1, $limit ) ) as $hit ) {
			$row      = $index[ $hit[2] ];
			$versions = array();
			foreach ( $row['v'] as $version ) {
				$versions[] = array(
					'slug'      => (string) $version['s'],
					'years'     => (string) $version['y'],
					'year_from' => (int) ( $version['f'] ?? 0 ),
					'year_to'   => (int) ( $version['t'] ?? 0 ),
					'variant'   => (string) $version['x'],
				);
			}
			$models[] = array(
				'brand'    => (string) $row['b'],
				'model'    => (string) $row['m'],
				'cc'       => (int) $row['cc'],
				'years'    => implode( ', ', array_unique( array_column( $versions, 'years' ) ) ),
				'versions' => $versions,
			);
		}
		return array(
			'models' => $models,
			'more'   => max( 0, count( $scored ) - count( $models ) ),
		);
	}

	/**
	 * Reports temporary catalog failure without caching an empty result.
	 */
	private static function snapshot_error(): \WP_Error {
		return new \WP_Error( 'motored_catalog_unavailable', __( 'Action could not be completed.', 'motored-core' ), array( 'status' => 503 ) );
	}
}
