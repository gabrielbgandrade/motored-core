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
	 * Registers REST routes.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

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
	 */
	public function get_sizes(): \WP_REST_Response|\WP_Error {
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
		return self::public_response(
			array(
				'version' => $version,
				'sizes'   => $combos,
				'kits'    => FacetEngine::kit_pairs( $snapshot, Config::only_in_stock(), is_array( $pairs ) ? $pairs : array() ),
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
		return self::public_response(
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
	 * Pure finder matcher: every typed word must appear in the model's haystack (accent, case and spacing
	 * insensitive). Best first: the model name starts with the query, then "brand model" starts with it, then the
	 * rest, each alphabetical.
	 *
	 * @param string                                                                                            $raw_q Raw user query.
	 * @param list<array{b:string,m:string,cc:int,y:string,h:string,v:list<array{s:string,y:string,x:string}>}> $index Output of CatalogRepository::finder_model_index().
	 * @param int                                                                                               $limit Max models.
	 * @return array{models:list<array{brand:string,model:string,cc:int,years:string,versions:list<array{slug:string,years:string,variant:string}>}>,more:int}
	 */
	public static function find_models( string $raw_q, array $index, int $limit = self::MAX_MODELS ): array {
		$q = SearchText::normalize( $raw_q );
		if ( mb_strlen( $q ) < 2 ) {
			return array(
				'models' => array(),
				'more'   => 0,
			);
		}
		$compact = SearchText::compact( $raw_q );
		$scored  = array();
		foreach ( $index as $i => $row ) {
			if ( ! SearchText::matches( (string) $row['h'], $raw_q ) ) {
				continue;
			}
			$model_c  = SearchText::compact( (string) $row['m'] );
			$full_c   = SearchText::compact( (string) $row['b'] . ' ' . (string) $row['m'] );
			$score    = str_starts_with( $model_c, $compact ) ? 0 : ( str_starts_with( $full_c, $compact ) ? 1 : 2 );
			$scored[] = array( $score, mb_strtolower( (string) $row['b'] . ' ' . (string) $row['m'] ), $i );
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
					'slug'    => (string) $version['s'],
					'years'   => (string) $version['y'],
					'variant' => (string) $version['x'],
				);
			}
			$models[] = array(
				'brand'    => (string) $row['b'],
				'model'    => (string) $row['m'],
				'cc'       => (int) $row['cc'],
				'years'    => (string) $row['y'],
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

	/**
	 * Builds a public HTTP-cacheable REST response with ETag.
	 *
	 * @param array<string,mixed> $data   Payload.
	 * @param int                 $max_age Max-age seconds.
	 * @param int                 $swr    Stale-while-revalidate seconds.
	 */
	private static function public_response( array $data, int $max_age, int $swr ): \WP_REST_Response {
		$res  = new \WP_REST_Response( $data, 200 );
		$etag = '"' . substr( md5( (string) wp_json_encode( $data ) ), 0, 16 ) . '"';
		$res->header( 'Cache-Control', 'public, max-age=' . $max_age . ', stale-while-revalidate=' . $swr );
		$res->header( 'ETag', $etag );
		return $res;
	}
}
