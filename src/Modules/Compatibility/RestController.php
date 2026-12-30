<?php
/**
 * REST API endpoints for the vehicle cascade selector, product tab lazy-load.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

use Motored\Core\Support\Cache;
use Motored\Core\Support\RestCache;

defined( 'ABSPATH' ) || exit;

/**
 * Registers cacheable public catalog endpoints under motored/v1.
 */
final class RestController {

	public const NAMESPACE = 'motored/v1';

	/**
	 * Registers REST routes.
	 */
	public function register(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Declares all compatibility routes when Compatibility is enabled.
	 */
	public function register_routes(): void {
		if ( ! Config::enabled() ) {
			return;
		}
		register_rest_route(
			self::NAMESPACE,
			'/compat/brands',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_brands' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/compat/brands/(?P<brand_id>\d+)/models',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_models' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/compat/models',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_models' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'brand_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/compat/models/(?P<model_id>\d+)/years',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_years' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/compat/years',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_years' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'model_id' => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
						'validate_callback' => static fn( $v ): bool => is_numeric( $v ) && (int) $v > 0,
					),
				),
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/compat/bike/(?P<slug>[a-z0-9-]+)',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_bike' ),
				'permission_callback' => '__return_true',
			)
		);
		register_rest_route(
			self::NAMESPACE,
			'/compat/product/(?P<id>\d+)/motos',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_product_motos' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Public GET /compat/brands.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_brands( \WP_REST_Request $request ): \WP_REST_Response {
		$items = CompatCache::remember(
			'rest_brands',
			static fn(): array => CatalogRepository::brands( true ),
			CompatCache::BUCKET_CATALOG,
			CompatCache::TTL_CATALOG
		);
		return self::public_response( $request, array( 'brands' => $items ) );
	}

	/**
	 * Public GET /compat/models?brand_id=X.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_models( \WP_REST_Request $request ): \WP_REST_Response {
		$brand_id = absint( $request->get_param( 'brand_id' ) );
		if ( $brand_id <= 0 ) {
			return self::public_response( $request, array( 'models' => array() ) );
		}
		// Validate against already-cached published brand IDs so arbitrary bogus IDs never create Redis keys or hit SQL.
		$brands    = CompatCache::remember(
			'rest_brands',
			static fn(): array => CatalogRepository::brands( true ),
			CompatCache::BUCKET_CATALOG,
			CompatCache::TTL_CATALOG
		);
		$brand_ids = array_map( 'intval', array_column( $brands, 'id' ) );
		if ( ! in_array( $brand_id, $brand_ids, true ) ) {
			return self::public_response( $request, array( 'models' => array() ) );
		}
		$items = CompatCache::remember(
			'rest_models_v2_' . $brand_id,
			static fn(): array => self::disambiguate_models(
				array_map(
					static fn( array $m ): array => array(
						'id'   => $m['id'],
						'name' => $m['name'],
						'slug' => $m['slug'],
					),
					CatalogRepository::models( $brand_id, true )
				),
				static function ( int $model_id ): string {
					$from = 0;
					$to   = -1;
					foreach ( CatalogRepository::published_versions_for_model( $model_id ) as $v ) {
						$from = ( 0 === $from || $v['year_from'] < $from ) ? $v['year_from'] : $from;
						$to   = ( 0 === $v['year_to'] || 0 === $to ) ? 0 : max( $to, $v['year_to'] );
					}
					return $from > 0 ? MatchEngine::format_years( $from, max( 0, $to ) ) : '';
				}
			),
			CompatCache::BUCKET_CATALOG,
			CompatCache::TTL_CATALOG
		);
		return self::public_response( $request, array( 'models' => $items ) );
	}

	/**
	 * Models that share a name in one brand are generations ("ZX-6R" 2003–2004 and 2005–2006): their label gets
	 * the year span, so the list never shows two identical options. Unique names stay as they are.
	 *
	 * @param list<array{id:int,name:string,slug:string}> $models   Models of one brand.
	 * @param callable(int): string                       $years_of Year span label of a model ("2005–2006", "2017+").
	 * @return list<array{id:int,name:string,slug:string}>
	 */
	public static function disambiguate_models( array $models, callable $years_of ): array {
		$counts = array_count_values( array_map( static fn( array $m ): string => strtolower( $m['name'] ), $models ) );
		$out    = array();
		foreach ( $models as $m ) {
			if ( ( $counts[ strtolower( $m['name'] ) ] ?? 0 ) > 1 ) {
				$years = (string) $years_of( (int) $m['id'] );
				if ( '' !== $years ) {
					$m['name'] .= ' (' . $years . ')';
				}
			}
			$out[] = $m;
		}
		usort( $out, static fn( array $a, array $b ): int => strnatcasecmp( $a['name'], $b['name'] ) );
		return $out;
	}

	/**
	 * Public GET /compat/years?model_id=X.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_years( \WP_REST_Request $request ): \WP_REST_Response {
		$model_id = absint( $request->get_param( 'model_id' ) );
		if ( $model_id <= 0 ) {
			return self::public_response( $request, array( 'versions' => array() ) );
		}
		$key = 'rest_years_' . $model_id;
		if ( Cache::is_persistent() ) {
			$found  = false;
			$cached = Cache::get( $key, CompatCache::BUCKET_CATALOG, $found );
			if ( $found && is_array( $cached ) ) {
				return self::public_response( $request, array( 'versions' => $cached ) );
			}
		}
		$items = array();
		foreach ( CatalogRepository::published_versions_for_model( $model_id ) as $v ) {
			$items[] = array(
				'slug'      => $v['slug'],
				'year_from' => $v['year_from'],
				'year_to'   => $v['year_to'],
				'years'     => MatchEngine::format_years( $v['year_from'], $v['year_to'] ),
				'variant'   => $v['variant'],
			);
		}
		// Never persist empty results for nonexistent model IDs (prevents Redis key growth from enumeration).
		if ( ! empty( $items ) && Cache::is_persistent() ) {
			Cache::set( $key, $items, CompatCache::TTL_CATALOG, CompatCache::BUCKET_CATALOG );
		}
		return self::public_response( $request, array( 'versions' => $items ) );
	}

	/**
	 * Public GET /compat/bike/{slug}.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_bike( \WP_REST_Request $request ): \WP_REST_Response {
		$slug    = sanitize_title( (string) $request->get_param( 'slug' ) );
		$profile = MatchEngine::bike_profile( $slug );
		if ( null === $profile ) {
			return new \WP_REST_Response( array( 'error' => __( 'Motorcycle not found.', 'motored-core' ) ), 404 );
		}
		return self::public_response( $request, self::client_profile( $profile ) );
	}

	/**
	 * Public GET /compat/product/{id}/motos (lazy-loaded when the Compatibility product tab opens).
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_product_motos( \WP_REST_Request $request ): \WP_REST_Response {
		$product_id = absint( $request->get_param( 'id' ) );
		$product    = $product_id > 0 ? wc_get_product( $product_id ) : false;
		$eligible   = $product instanceof \WC_Product && 'publish' === $product->get_status()
			&& $product->is_visible() && $product->is_type( 'simple' )
			&& '' === (string) get_post_field( 'post_password', $product_id, 'raw' );
		$data       = $eligible ? MatchEngine::compatible_motos_for_product( $product_id ) : null;
		$response   = new \WP_REST_Response(
			array(
				'position' => $data['position'] ?? '',
				'motos'    => $data['items'] ?? array(),
				'rows'     => null === $data ? array() : CompatListRenderer::build_rows( $data['items'], (string) $data['position'] ),
			),
			$eligible ? 200 : 404
		);
		$response->header( 'Cache-Control', 'no-store' );
		return $response;
	}

	/**
	 * Strips unnecessary server fields before sending bike profile maps to localStorage.
	 *
	 * @param array<string,array<string,mixed>> $axis Axis map from MatchEngine::bike_profile().
	 * @return array<string,array{t:string,f:string,l:int|null,s:int|null,c:string|null}>
	 */
	private static function compact_axis_map( array $axis ): array {
		$out = array();
		foreach ( $axis as $canon => $entry ) {
			$out[ (string) $canon ] = array(
				't' => (string) $entry['type'],
				'f' => (string) ( $entry['from'] ?? '' ),
				'l' => isset( $entry['min_load'] ) ? (int) $entry['min_load'] : null,
				's' => isset( $entry['min_speed'] ) ? (int) $entry['min_speed'] : null,
				'c' => isset( $entry['req_const'] ) && '' !== (string) $entry['req_const'] ? (string) $entry['req_const'] : null,
			);
		}
		return $out;
	}

	/**
	 * Extracts factory (OEM) tire designations for front and rear axles from a bike profile.
	 *
	 * @param array<string,mixed> $profile Output of MatchEngine::bike_profile().
	 * @return array{f:string,r:string}
	 */
	private static function extract_oem_sizes( array $profile ): array {
		$out = array();
		foreach ( array(
			'f' => TireSpecs::POS_FRONT,
			'r' => TireSpecs::POS_REAR,
		) as $key => $axis ) {
			$oem = array();
			foreach ( is_array( $profile[ $axis ] ?? null ) ? $profile[ $axis ] : array() as $canon => $entry ) {
				if ( is_array( $entry ) && TireSpecs::FIT_OEM === ( $entry['type'] ?? '' ) ) {
					$oem[] = (string) ( $entry['desig'] ?? $canon );
				}
			}
			$out[ $key ] = implode( ' / ', array_unique( array_filter( $oem ) ) );
		}
		return $out;
	}

	/**
	 * Cached per-position matching product counts for a motorcycle slug.
	 *
	 * @param string $slug Version slug.
	 * @return array{all:int,front:int,rear:int,kit:int}|null
	 */
	public static function bike_counts( string $slug ): ?array {
		$clean = sanitize_title( $slug );
		if ( '' === $clean || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return null;
		}
		return MatchEngine::matching_product_counts( $clean );
	}

	/**
	 * Cached per-position matching in-stock product counts for a motorcycle slug.
	 *
	 * @param string $slug Version slug.
	 * @return array{all:int,front:int,rear:int,kit:int}|null
	 */
	public static function bike_in_stock_counts( string $slug ): ?array {
		$clean = sanitize_title( $slug );
		if ( '' === $clean || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return null;
		}
		return MatchEngine::matching_in_stock_counts( $clean );
	}

	/**
	 * Compact client-side profile consumed by compat-garage.js (`ev()` mirrors MatchEngine::evaluate_product()).
	 *
	 * @param array<string,mixed> $profile Output of MatchEngine::bike_profile().
	 * @return array<string,mixed>
	 */
	public static function client_profile( array $profile ): array {
		$slug            = (string) ( $profile['slug'] ?? '' );
		$counts          = self::bike_counts( $slug );
		$in_stock_counts = null !== $counts ? self::bike_in_stock_counts( $slug ) : null;
		$page_url        = '' !== $slug && function_exists( 'apply_filters' )
			? (string) apply_filters( 'motored_compat_bike_page_url', '', $slug )
			: '';

		$out = self::fit_profile( $profile );
		if ( null !== $counts ) {
			$out['counts'] = $counts;
			if ( null !== $in_stock_counts ) {
				$out['inStockCounts'] = $in_stock_counts;
			}
			// Compatible tires per riding style ("dual" = mixed, "knobby"), only the styles the bike has: the finder's
			// "Tire type" choice after the position.
			$usage = $counts['all'] > 0 ? MatchEngine::matching_usage_counts( $slug ) : array();
			if ( ! empty( $usage ) ) {
				$out['usageCounts'] = $usage;
			}
		}
		if ( '' !== $page_url ) {
			$out['pageUrl'] = $page_url;
		}
		return $out;
	}

	/**
	 * Profile for catalog badges, without finder counts, URLs or extra lookups.
	 *
	 * @param array<string,mixed> $profile Output of MatchEngine::bike_profile().
	 * @return array<string,mixed>
	 */
	public static function fit_profile( array $profile ): array {
		$slug  = (string) ( $profile['slug'] ?? '' );
		$label = (string) ( $profile['label'] ?? '' );
		$short = (string) ( $profile['short_label'] ?? '' );
		if ( '' === $short ) {
			$short = MatchEngine::short_label(
				(string) ( $profile['brand'] ?? '' ),
				(string) ( $profile['model'] ?? '' ),
				$label
			);
		}

		$style = BikeStyle::sanitize_icon( (string) ( $profile['style'] ?? '' ) );
		if ( '' === $style ) {
			$style = BikeStyle::resolve(
				(string) ( $profile['usage'] ?? $profile['style'] ?? '' ),
				(string) ( $profile['brand'] ?? '' ),
				(string) ( $profile['model'] ?? '' ),
				is_array( $profile['front'] ?? null ) ? $profile['front'] : array(),
				is_array( $profile['rear'] ?? null ) ? $profile['rear'] : array()
			);
		}

		return array(
			'schema'     => 2,
			'slug'       => $slug,
			'label'      => $label,
			'shortLabel' => $short,
			'style'      => $style,
			'oem'        => self::extract_oem_sizes( $profile ),
			'front'      => self::compact_axis_map( is_array( $profile['front'] ?? null ) ? $profile['front'] : array() ),
			'rear'       => self::compact_axis_map( is_array( $profile['rear'] ?? null ) ? $profile['rear'] : array() ),
		);
	}

	/**
	 * Returns a public cache-friendly REST response with short TTL and ETag for prompt catalog updates.
	 *
	 * @param \WP_REST_Request    $request Request (its If-None-Match gets a 304 when unchanged).
	 * @param array<string,mixed> $data    Response payload.
	 */
	private static function public_response( \WP_REST_Request $request, array $data ): \WP_REST_Response {
		return RestCache::response( $request, $data, 60, 300 );
	}
}
