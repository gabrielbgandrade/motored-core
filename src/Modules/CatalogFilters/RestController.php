<?php
/**
 * Public REST endpoints for CatalogFilters: versioned size combinations JSON and the tire finder motorcycle lookup.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\Config as CompatConfig;
use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\ProductIndexRepository;
use Motored\Core\Modules\Compatibility\Storefront as CompatStorefront;
use Motored\Core\Modules\Compatibility\TireCard;
use Motored\Core\Modules\Seo\ProductLabel;
use Motored\Core\Modules\Seo\ProductSchemaEnhancer;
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
	 * Declares the public size and suggestion endpoints.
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

		register_rest_route(
			self::NAMESPACE,
			'/finder/products',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_finder_products' ),
				'permission_callback' => '__return_true',
				'args'                => array(
					'q' => array(
						'required'          => true,
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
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
	 * Returns a small preview from the same ranked search used by the full catalog.
	 *
	 * @param \WP_REST_Request $request Request.
	 */
	public function get_finder_products( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		if ( ! RateLimiter::allow( 'finder_products', self::FINDER_LIMIT ) ) {
			return RateLimiter::rest_error();
		}
		$query   = trim( mb_substr( (string) $request->get_param( 'q' ), 0, ProductSearch::MAX_QUERY_CHARS ) );
		$payload = array(
			'products'    => array(),
			'suggestions' => array(),
			'categories'  => array(),
			'bike'        => null,
		);
		if ( mb_strlen( $query ) < 2 ) {
			return RestCache::response( $request, $payload, 60, 60 );
		}

		$in_stock = Config::grid_hides_out_of_stock();
		$ids      = ProductSearch::search( $query, $in_stock, 25, ProductSearch::index( true ), null, true );
		if ( $ids ) {
			_prime_post_caches( $ids );
			CompatStorefront::prime_product_ids( $ids );
		}
		$products_by_id = array();
		$stock_map      = array();
		$in_stock_ids   = array();
		$out_stock_ids  = array();
		foreach ( $ids as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product instanceof \WC_Product || 'publish' !== $product->get_status() || post_password_required( $id ) ||
				in_array( $product->get_catalog_visibility(), array( 'catalog', 'hidden' ), true )
			) {
				continue;
			}
			$is_available = $product->is_in_stock();
			if ( $in_stock && ! $is_available ) {
				continue;
			}
			$products_by_id[ $id ] = $product;
			$stock_map[ $id ]      = $is_available;
			if ( $is_available ) {
				$in_stock_ids[] = $id;
			} else {
				$out_stock_ids[] = $id;
			}
		}
		$ids = array_merge( $in_stock_ids, $out_stock_ids );

		$bike_slug  = '';
		$bike_label = '';
		$kit_ids    = array();
		$front_ids  = array();
		$rear_ids   = array();
		$bike_hits  = ProductSearch::bike_hits( $query );
		if ( CompatConfig::enabled() && 1 === count( $bike_hits ) && ! empty( $ids ) ) {
			$bike_slug = (string) $bike_hits[0];
			foreach ( CatalogRepository::published_bike_search_index() as $bk ) {
				if ( (string) ( $bk['slug'] ?? '' ) === $bike_slug ) {
					$bike_label = trim( (string) ( $bk['label'] ?? '' ) );
					break;
				}
			}
			$kit_ids   = array_flip( MatchEngine::matching_product_ids( $bike_slug, 'kit' ) );
			$front_ids = array_flip( MatchEngine::matching_product_ids( $bike_slug, 'front' ) );
			$rear_ids  = array_flip( MatchEngine::matching_product_ids( $bike_slug, 'rear' ) );
			$ids       = self::balance_bike_products( $ids, $kit_ids, $front_ids, $rear_ids );
			if ( '' !== $bike_label ) {
				$payload['bike'] = array(
					'slug'  => $bike_slug,
					'label' => $bike_label,
				);
			}
		}
		$parts = SearchText::query_parts( $query );
		$seen  = array();
		foreach ( $ids as $id ) {
			$product      = $products_by_id[ $id ];
			$is_available = $stock_map[ $id ];
			$card         = TireCard::for_product( $product );
			$size         = $card['size'] ?? '';
			$model        = $card['model'] ?? '';
			$brand        = ProductSchemaEnhancer::resolve_brand( $product );
			$label        = trim( str_starts_with( SearchText::normalize( $model ), SearchText::normalize( $brand ) . ' ' ) ? $model : $brand . ' ' . $model );
			if ( '' !== $model && SearchText::matches_parts( SearchText::haystack( $label ), $parts ) ) {
				$skey = SearchText::normalize( $label );
				if ( '' !== $skey && ! isset( $payload['suggestions'][ $skey ] ) ) {
					$payload['suggestions'][ $skey ] = array(
						'label' => $label,
						'url'   => add_query_arg(
							array(
								's'                     => rawurlencode( $label ),
								'post_type'             => 'product',
								'motored_search_source' => 'header',
							),
							home_url( '/' )
						),
					);
				}
			}
			if ( count( $payload['products'] ) >= 5 ) {
				continue;
			}
			$url   = (string) $product->get_permalink();
			$title = trim( html_entity_decode( '' === $size ? wp_strip_all_tags( $product->get_name() ) : ProductLabel::compose( $card['kit'] ?? false, $brand, $size, $model ), ENT_QUOTES, 'UTF-8' ) );
			if ( '' === $title || '' === $url || isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$row          = array(
				'label'    => $title,
				'url'      => $url,
				'in_stock' => $is_available,
			);
			$meta_parts   = array();
			if ( '' !== $bike_slug ) {
				if ( isset( $kit_ids[ $id ] ) ) {
					$meta_parts[] = __( 'Complete kit', 'motored-core' );
				} elseif ( isset( $front_ids[ $id ] ) && isset( $rear_ids[ $id ] ) ) {
					$meta_parts[] = __( 'Front / Rear', 'motored-core' );
				} elseif ( isset( $front_ids[ $id ] ) ) {
					$meta_parts[] = __( 'Front', 'motored-core' );
				} elseif ( isset( $rear_ids[ $id ] ) ) {
					$meta_parts[] = __( 'Rear', 'motored-core' );
				}
			}
			if ( ! $is_available ) {
				$meta_parts[] = __( 'Out of stock', 'motored-core' );
			}
			if ( ! empty( $meta_parts ) ) {
				$row['meta'] = implode( ' · ', $meta_parts );
			}
			$payload['products'][] = $row;
		}
		$payload['suggestions'] = array_slice( array_values( $payload['suggestions'] ), 0, 4 );
		$payload['categories']  = self::search_categories( $query );
		return RestCache::response( $request, $payload, 60, 60 );
	}

	/**
	 * Balances compatible product suggestions across kit, front and rear buckets while preserving search rank.
	 *
	 * @param array<int,int> $ids       Ranked product IDs.
	 * @param array<int,int> $kit_ids   Flipped compatible kit IDs.
	 * @param array<int,int> $front_ids Flipped compatible front IDs.
	 * @param array<int,int> $rear_ids  Flipped compatible rear IDs.
	 * @return list<int>
	 */
	private static function balance_bike_products( array $ids, array $kit_ids, array $front_ids, array $rear_ids ): array {
		$kits   = array();
		$fronts = array();
		$rears  = array();
		foreach ( $ids as $id ) {
			if ( isset( $kit_ids[ $id ] ) && count( $kits ) < 2 ) {
				$kits[] = $id;
			} elseif ( isset( $front_ids[ $id ] ) && ! isset( $kit_ids[ $id ] ) && count( $fronts ) < 1 ) {
				$fronts[] = $id;
			} elseif ( isset( $rear_ids[ $id ] ) && ! isset( $kit_ids[ $id ] ) && count( $rears ) < 1 ) {
				$rears[] = $id;
			}
		}
		$picked = array_merge( $kits, $fronts, $rears );
		$seen   = array_flip( $picked );
		foreach ( $ids as $id ) {
			if ( ! isset( $seen[ $id ] ) ) {
				$picked[] = $id;
			}
		}
		return $picked;
	}

	/**
	 * Looks up real product category archives using the term query cache.
	 *
	 * @param string $query Typed search.
	 * @return list<array{label:string,url:string}>
	 */
	private static function search_categories( string $query ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'search'     => $query,
				'number'     => 3,
				'orderby'    => 'count',
				'order'      => 'DESC',
			)
		);
		$rows  = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$url = get_term_link( $term );
			if ( is_string( $url ) ) {
				$rows[] = array(
					'label' => html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' ),
					'url'   => $url,
				);
			}
		}
		return $rows;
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
		$only_in_stock = Config::only_in_stock();
		$combos        = FacetEngine::size_combinations( $snapshot, $only_in_stock );
		$version       = SnapshotInvalidator::version();
		// Kit sizes live in the Compatibility index (one query, cached per catalog version and capped at an hour when persistent).
		$pairs = array();
		if ( \Motored\Core\Modules\Compatibility\Config::enabled() ) {
			$pairs = Cache::is_persistent()
				? Cache::remember( 'kit_pairs_' . $version, array( ProductIndexRepository::class, 'kit_size_pairs' ), HOUR_IN_SECONDS, SnapshotInvalidator::BUCKET )
				: ProductIndexRepository::kit_size_pairs();
		}
		return RestCache::response(
			$request,
			array(
				'version'     => $version,
				'inStockOnly' => $only_in_stock,
				'sizes'       => $combos,
				'kits'        => FacetEngine::kit_pairs( $snapshot, $only_in_stock, is_array( $pairs ) ? $pairs : array() ),
				'brands'      => FacetEngine::brand_counts( $snapshot, $only_in_stock ),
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
