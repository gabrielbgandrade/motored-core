<?php
/**
 * Compact catalog facet snapshot, disjunctive counter and versioned size-cascade generator.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Computes exact disjunctive facet counts for all 11 filter groups in O(N) time over parent products.
 * Uses Support\Cache ONLY when persistent object cache (Redis) is active; rebuilds in 1 SQL query on miss.
 */
final class FacetEngine {

	public const SNAPSHOT_KEY        = 'facet_snapshot_v2';
	public const SNAPSHOT_SEARCH_KEY = 'facet_snapshot_search_v2';
	public const KIT_PAIRS_KEY       = 'kit_pairs_v1';
	public const SNAPSHOT_TTL        = 21600; // 6 hours.
	public const REBUILD_HOOK        = 'motored_catalog_snapshot_rebuild';
	private const COLD_WAIT_TRIES    = 4;
	private const COLD_WAIT_US       = 250000;

	/**
	 * Per-request memoized catalog snapshot so multiple widgets/shortcodes share one read.
	 *
	 * @var array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}|null
	 */
	private static ?array $memo_snapshot = null;

	/**
	 * Per-request memoized search snapshot.
	 *
	 * @var array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}|null
	 */
	private static ?array $memo_search_snapshot = null;

	/**
	 * Per-request memoized on-sale product ID map.
	 *
	 * @var array<int,true>|null
	 */
	private static ?array $memo_sale_ids = null;

	/**
	 * Per-request memoized kit size pairs map.
	 *
	 * @var array<int,array{0:string,1:string}>|null
	 */
	private static ?array $memo_kit_pairs = null;

	/**
	 * Returns the compact product facet snapshot (per-request memo -> Redis when persistent -> 1 SQL query).
	 *
	 * @param bool $search Whether to return the search-visibility snapshot instead of the catalog-visibility snapshot.
	 * @return array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}
	 * @throws \Throwable Rethrows builder errors when no cached snapshot is available.
	 */
	public static function snapshot( bool $search = false ): array {
		$memo = $search ? self::$memo_search_snapshot : self::$memo_snapshot;
		if ( null !== $memo ) {
			return $memo;
		}

		$set_memo = static function ( array $snap ) use ( $search ): array {
			if ( $search ) {
				self::$memo_search_snapshot = $snap;
			} else {
				self::$memo_snapshot = $snap;
			}
			return $snap;
		};

		if ( ! Cache::is_persistent() ) {
			return $set_memo( self::build_snapshot_from_db( $search ) );
		}

		$cache_key = $search ? self::SNAPSHOT_SEARCH_KEY : self::SNAPSHOT_KEY;
		$variant   = $search ? 'search' : 'catalog';
		$found     = false;
		$raw       = Cache::get( $cache_key, SnapshotInvalidator::BUCKET, $found );
		$cached    = $found ? self::decode_snapshot( $raw ) : null;
		$valid     = null !== $cached;

		if ( $valid && ! SnapshotInvalidator::should_rebuild_now( $variant ) ) {
			return $set_memo( $cached );
		}
		// Dirty but still valid: customers keep the last snapshot; Action Scheduler rebuilds it in the background.
		if ( $valid && self::schedule_rebuild( $variant ) ) {
			return $set_memo( $cached );
		}

		if ( SnapshotInvalidator::acquire_lock( $variant ) ) {
			$generation = SnapshotInvalidator::generation();
			try {
				$fresh  = self::build_snapshot_from_db( $search );
				$stored = Cache::set( $cache_key, self::encode_snapshot( $fresh ), self::SNAPSHOT_TTL, SnapshotInvalidator::BUCKET );
				SnapshotInvalidator::finish_rebuild( $stored, $generation, $variant );
				return $set_memo( $fresh );
			} catch ( \Throwable $e ) {
				SnapshotInvalidator::finish_rebuild( false, null, $variant );
				if ( $valid ) {
					return $set_memo( $cached );
				}
				throw $e;
			}
		}

		if ( $valid ) {
			return $set_memo( $cached );
		}

		// Cold cache while another worker builds it: wait briefly for its result instead of running the same scan.
		for ( $i = 0; $i < self::COLD_WAIT_TRIES; $i++ ) {
			usleep( self::COLD_WAIT_US );
			$found  = false;
			$raw    = Cache::get( $cache_key, SnapshotInvalidator::BUCKET, $found );
			$cached = $found ? self::decode_snapshot( $raw ) : null;
			if ( null !== $cached ) {
				return $set_memo( $cached );
			}
		}
		return $set_memo( self::build_snapshot_from_db( $search ) );
	}

	/**
	 * Reads snapshot labels from memory or an already-warm Redis cache WITHOUT triggering a DB rebuild.
	 * Also populates the per-request snapshot memo on a cache hit so later callers reuse it with zero extra GET.
	 *
	 * @param bool $search Search snapshot flag.
	 * @return array<string,array<string,string>>
	 */
	public static function peek_cached_labels( bool $search = false ): array {
		$memo = $search ? self::$memo_search_snapshot : self::$memo_snapshot;
		if ( null !== $memo ) {
			return $memo['labels'];
		}
		if ( ! Cache::is_persistent() ) {
			return array();
		}
		$cache_key = $search ? self::SNAPSHOT_SEARCH_KEY : self::SNAPSHOT_KEY;
		$found     = false;
		$raw       = Cache::get( $cache_key, SnapshotInvalidator::BUCKET, $found );
		$decoded   = $found ? self::decode_snapshot( $raw ) : null;
		if ( null === $decoded ) {
			return array();
		}
		if ( $search ) {
			self::$memo_search_snapshot = $decoded;
		} else {
			self::$memo_snapshot = $decoded;
		}
		return $decoded['labels'];
	}

	/**
	 * Compresses a snapshot for Redis storage (cuts network egress ~85-92%).
	 * Falls back to the raw array when zlib is unavailable.
	 *
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $snapshot Snapshot.
	 * @return array<string,mixed>
	 */
	public static function encode_snapshot( array $snapshot ): array {
		if ( function_exists( 'gzcompress' ) ) {
			$json = wp_json_encode( $snapshot );
			if ( is_string( $json ) ) {
				$compressed = gzcompress( $json, 1 );
				if ( is_string( $compressed ) ) {
					return array( 'z' => $compressed );
				}
			}
		}
		return $snapshot;
	}

	/**
	 * Decodes either a compressed `['z' => ...]` snapshot or a legacy raw snapshot array.
	 *
	 * @param mixed $raw Cached payload.
	 * @return array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}|null
	 */
	public static function decode_snapshot( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		if ( isset( $raw['z'] ) && is_string( $raw['z'] ) ) {
			if ( ! function_exists( 'gzuncompress' ) ) {
				return null;
			}
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Corrupt/truncated cache payload behaves as miss.
			$json = @gzuncompress( $raw['z'] );
			if ( ! is_string( $json ) ) {
				return null;
			}
			$decoded = json_decode( $json, true );
			if ( is_array( $decoded ) && isset( $decoded['products'], $decoded['labels'] ) && is_array( $decoded['products'] ) && array_is_list( $decoded['products'] ) && is_array( $decoded['labels'] ) ) {
				/**
				 * Validated decoded snapshot payload.
				 *
				 * @var array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $decoded
				 */
				return $decoded;
			}
			return null;
		}
		if ( isset( $raw['products'], $raw['labels'] ) && is_array( $raw['products'] ) && array_is_list( $raw['products'] ) && is_array( $raw['labels'] ) ) {
			/**
			 * Validated raw snapshot payload.
			 *
			 * @var array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $raw
			 */
			return $raw;
		}
		return null;
	}

	/**
	 * Loads kit size pairs ([front, rear] keyed by product ID) from ONE versioned Redis key (no orphaned keys).
	 *
	 * @return array<int,array{0:string,1:string}>
	 */
	public static function kit_pairs_map(): array {
		if ( null !== self::$memo_kit_pairs ) {
			return self::$memo_kit_pairs;
		}
		if ( ! Cache::is_persistent() ) {
			self::$memo_kit_pairs = \Motored\Core\Modules\Compatibility\ProductIndexRepository::kit_size_pairs();
			return self::$memo_kit_pairs;
		}
		$ver    = SnapshotInvalidator::generation();
		$found  = false;
		$cached = Cache::get( self::KIT_PAIRS_KEY, SnapshotInvalidator::BUCKET, $found );
		if ( $found && is_array( $cached ) && ( $cached['ver'] ?? null ) === $ver && isset( $cached['pairs'] ) && is_array( $cached['pairs'] ) ) {
			self::$memo_kit_pairs = $cached['pairs'];
			return self::$memo_kit_pairs;
		}
		$pairs = \Motored\Core\Modules\Compatibility\ProductIndexRepository::kit_size_pairs();
		Cache::set(
			self::KIT_PAIRS_KEY,
			array(
				'ver'   => $ver,
				'pairs' => $pairs,
			),
			HOUR_IN_SECONDS,
			SnapshotInvalidator::BUCKET
		);
		self::$memo_kit_pairs = $pairs;
		return self::$memo_kit_pairs;
	}

	/**
	 * Queues one background rebuild of a dirty snapshot (at most one per cooldown window).
	 *
	 * @param string $variant 'catalog'|'search'.
	 * @return bool False when Action Scheduler is unavailable (the caller rebuilds inline).
	 */
	public static function schedule_rebuild( string $variant ): bool {
		if ( ! ActionScheduler::available() ) {
			return false;
		}
		if ( Cache::add( 'rebuild_queued_' . $variant, 1, SnapshotInvalidator::REBUILD_COOLDOWN, SnapshotInvalidator::BUCKET ) ) {
			ActionScheduler::schedule( time(), self::REBUILD_HOOK, array( $variant ), true );
		}
		return true;
	}

	/**
	 * Action Scheduler callback: rebuilds one snapshot variant under the rebuild lock.
	 *
	 * @param mixed $variant 'catalog'|'search'.
	 */
	public static function rebuild( $variant = 'catalog' ): void {
		if ( ! Cache::is_persistent() ) {
			return;
		}
		$variant = 'search' === $variant ? 'search' : 'catalog';
		if ( ! SnapshotInvalidator::acquire_lock( $variant ) ) {
			return;
		}
		$generation = SnapshotInvalidator::generation();
		try {
			$fresh  = self::build_snapshot_from_db( 'search' === $variant );
			$stored = Cache::set( 'search' === $variant ? self::SNAPSHOT_SEARCH_KEY : self::SNAPSHOT_KEY, self::encode_snapshot( $fresh ), self::SNAPSHOT_TTL, SnapshotInvalidator::BUCKET );
			SnapshotInvalidator::finish_rebuild( $stored, $generation, $variant );
		} catch ( \Throwable $e ) {
			SnapshotInvalidator::finish_rebuild( false, null, $variant );
		}
		self::reset();
	}

	/**
	 * Builds the compact snapshot from WordPress tables in ONE SQL query (parent products only, visible in catalog).
	 *
	 * Never reads price or on_sale (on_sale is resolved per request via wc_get_product_ids_on_sale()).
	 *
	 * @param bool $search Whether this snapshot is for product search visibility.
	 * @return array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}
	 * @throws \RuntimeException When the snapshot query fails.
	 */
	public static function build_snapshot_from_db( bool $search = false ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array(
				'products' => array(),
				'labels'   => array(),
			);
		}

		$posts    = $wpdb->posts;
		$postmeta = $wpdb->postmeta;
		$tr       = $wpdb->term_relationships;
		$tt       = $wpdb->term_taxonomy;
		$t        = $wpdb->terms;

		$taxes = array( 'product_cat', 'product_brand' );
		foreach ( Config::ATTRIBUTE_SLUGS as $slug ) {
			$taxes[] = 'pa_' . $slug;
		}
		$tax_in   = "'" . implode( "','", array_map( 'esc_sql', $taxes ) ) . "'";
		$excluded = $search ? 'exclude-from-search' : 'exclude-from-catalog';

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Single snapshot scan over fixed WP core tables and whitelisted taxonomy names.
		$rows = $wpdb->get_results(
			"SELECT p.ID AS id,
				COALESCE(pm.meta_value, 'instock') AS stock_status,
				tt.taxonomy AS taxonomy,
				t.slug AS slug,
				t.name AS name
			FROM {$posts} p
			LEFT JOIN {$postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_stock_status'
			LEFT JOIN {$tr} tr ON tr.object_id = p.ID
			LEFT JOIN {$tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ({$tax_in})
			LEFT JOIN {$t} t ON t.term_id = tt.term_id
			WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
				AND p.post_parent = 0
				AND NOT EXISTS (
					SELECT 1
					FROM {$tr} trv
					INNER JOIN {$tt} ttv ON ttv.term_taxonomy_id = trv.term_taxonomy_id AND ttv.taxonomy = 'product_visibility'
					INNER JOIN {$t} tv ON tv.term_id = ttv.term_id AND tv.slug = '{$excluded}'
					WHERE trv.object_id = p.ID
				)",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! empty( $wpdb->last_error ) ) {
			throw new \RuntimeException( 'Could not read the catalog facet snapshot.' );
		}
		return self::assemble_snapshot_rows( is_array( $rows ) ? $rows : array() );
	}

	/**
	 * Pure assembler turning joined product/term SQL rows into the compact snapshot structure.
	 *
	 * @param list<array<string,mixed>> $rows Raw rows (`id`, `stock_status`, `taxonomy`, `slug`, `name`).
	 * @return array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}
	 */
	public static function assemble_snapshot_rows( array $rows ): array {
		$by_id  = array();
		$labels = array();

		foreach ( $rows as $row ) {
			$pid = (int) ( $row['id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			if ( ! isset( $by_id[ $pid ] ) ) {
				$stock_status  = strtolower( trim( (string) ( $row['stock_status'] ?? 'instock' ) ) );
				$by_id[ $pid ] = array(
					'id'       => $pid,
					'in_stock' => 'outofstock' !== $stock_status,
					'is_kit'   => false,
					'cats'     => array(),
					'brands'   => array(),
					'attrs'    => array(),
				);
			}

			$tax  = (string) ( $row['taxonomy'] ?? '' );
			$slug = (string) ( $row['slug'] ?? '' );
			$name = (string) ( $row['name'] ?? '' );
			if ( '' === $tax || '' === $slug ) {
				continue;
			}

			if ( 'product_cat' === $tax ) {
				$by_id[ $pid ]['cats'][ $slug ] = true;
				$labels['product_cat'][ $slug ] = $name;
			} elseif ( 'product_brand' === $tax ) {
				$by_id[ $pid ]['brands'][ $slug ] = true;
				$labels['product_brand'][ $slug ] = $name;
			} elseif ( str_starts_with( $tax, 'pa_' ) ) {
				$attr_slug = substr( $tax, 3 );
				if ( ! in_array( $attr_slug, Config::ATTRIBUTE_SLUGS, true ) ) {
					continue;
				}
				$by_id[ $pid ]['attrs'][ $attr_slug ][ $slug ] = true;
				$labels[ $attr_slug ][ $slug ]                 = $name;

				if ( TireSpecs::ATTR_POSITION === $attr_slug
					&& ( TireSpecs::POS_KIT === TireSpecs::normalize_position( $slug )
						|| TireSpecs::POS_KIT === TireSpecs::normalize_position( $name ) )
				) {
					$by_id[ $pid ]['is_kit'] = true;
				}
			}
		}

		$products = array();
		foreach ( $by_id as $item ) {
			// Kits (Posición = Kit) never enter unit-tire dimension/load/speed facets.
			if ( $item['is_kit'] ) {
				foreach ( Config::UNIT_ONLY_ATTRIBUTES as $unit_attr ) {
					unset( $item['attrs'][ $unit_attr ] );
				}
			}
			$item['cats']   = array_map( 'strval', array_keys( $item['cats'] ) );
			$item['brands'] = array_map( 'strval', array_keys( $item['brands'] ) );
			foreach ( $item['attrs'] as $attr_slug => $slug_map ) {
				$item['attrs'][ $attr_slug ] = array_map( 'strval', array_keys( $slug_map ) );
			}
			$products[] = $item;
		}

		return array(
			'products' => $products,
			'labels'   => $labels,
		);
	}

	/**
	 * Computes exact disjunctive facet counts across all 11 filter groups in a single O(N) pass.
	 *
	 * Context: `cat_slugs` = archive category plus its descendants (WooCommerce lists child-category products on the
	 * parent archive); `universe_ids` = base product set of the main query on search / other taxonomy archives.
	 *
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $snapshot Compact snapshot.
	 * @param FilterState                                                                         $state    Active URL filter state.
	 * @param array<string,mixed>                                                                 $context  Request context (only_in_stock, moto_ids, moto_positions, kit_ids, cat_slug, cat_slugs, universe_ids, sale_ids).
	 * @return array{total:int,in_stock:int,out_of_stock:int,facets:array<string,list<array{slug:string,label:string,count:int,active:bool}>>}
	 */
	public static function compute_facets( array $snapshot, FilterState $state, array $context = array() ): array {
		$only_in_stock   = ! array_key_exists( 'only_in_stock', $context ) || ! empty( $context['only_in_stock'] );
		$moto_ids        = isset( $context['moto_ids'] ) && is_array( $context['moto_ids'] ) ? $context['moto_ids'] : null;
		$moto_positions  = $context['moto_positions'] ?? array();
		$position_counts = array_fill_keys( array_keys( $moto_positions ), 0 );
		$kit_ids         = isset( $context['kit_ids'] ) && is_array( $context['kit_ids'] ) ? $context['kit_ids'] : null;
		$universe        = isset( $context['universe_ids'] ) && is_array( $context['universe_ids'] ) ? $context['universe_ids'] : null;
		$cat_set         = array();
		foreach ( array_merge( array( (string) ( $context['cat_slug'] ?? '' ) ), (array) ( $context['cat_slugs'] ?? array() ) ) as $cs ) {
			if ( '' !== (string) $cs ) {
				$cat_set[ (string) $cs ] = true;
			}
		}
		$brand_set = array();
		foreach ( (array) ( $context['brand_slugs'] ?? array() ) as $bs ) {
			if ( '' !== (string) $bs ) {
				$brand_set[ (string) $bs ] = true;
			}
		}
		$sale_ids = isset( $context['sale_ids'] ) && is_array( $context['sale_ids'] ) ? $context['sale_ids'] : array();

		// Precompute active filter groups as lookup sets for O(1) checks inside the loop.
		$active_groups = array();
		$active_ops    = array();
		foreach ( $state->attributes() as $attr_slug => $slugs ) {
			if ( ! empty( $slugs ) ) {
				$active_groups[ $attr_slug ] = array_fill_keys( $slugs, true );
				$active_ops[ $attr_slug ]    = $state->operator( $attr_slug );
			}
		}
		$active_brands = $state->brands();
		if ( ! empty( $active_brands ) ) {
			$active_groups['product_brand'] = array_fill_keys( $active_brands, true );
		}
		if ( $state->on_sale() ) {
			$active_groups['oferta'] = array( '1' => true );
		}

		$counts = array();
		foreach ( Config::ALL_FACETS as $facet ) {
			$counts[ $facet ] = array();
		}
		$total              = 0;
		$in_stock_total     = 0;
		$out_of_stock_total = 0;

		foreach ( $snapshot['products'] as $p ) {
			if ( $only_in_stock && empty( $p['in_stock'] ) ) {
				continue;
			}
			$pid = (int) $p['id'];
			if ( null !== $moto_ids && ! isset( $moto_ids[ $pid ] ) ) {
				continue;
			}
			if ( null !== $kit_ids && ! isset( $kit_ids[ $pid ] ) ) {
				continue;
			}
			if ( null !== $universe && ! isset( $universe[ $pid ] ) ) {
				continue;
			}
			if ( ! empty( $cat_set ) ) {
				$in_cat = false;
				foreach ( $p['cats'] as $c ) {
					if ( isset( $cat_set[ $c ] ) ) {
						$in_cat = true;
						break;
					}
				}
				if ( ! $in_cat ) {
					continue;
				}
			}
			if ( ! empty( $brand_set ) ) {
				$in_brand = false;
				foreach ( $p['brands'] as $b ) {
					if ( isset( $brand_set[ $b ] ) ) {
						$in_brand = true;
						break;
					}
				}
				if ( ! $in_brand ) {
					continue;
				}
			}

			$is_on_sale   = isset( $sale_ids[ $pid ] );
			$fail_count   = 0;
			$failed_group = '';

			foreach ( $active_groups as $group => $wanted_map ) {
				$matches = false;
				if ( 'oferta' === $group ) {
					$matches = $is_on_sale;
				} elseif ( 'product_brand' === $group ) {
					foreach ( $p['brands'] as $b ) {
						if ( isset( $wanted_map[ $b ] ) ) {
							$matches = true;
							break;
						}
					}
				} else {
					$p_terms = $p['attrs'][ $group ] ?? array();
					if ( ! empty( $p_terms ) ) {
						if ( 'and' === ( $active_ops[ $group ] ?? 'and' ) ) {
							$hit_count = 0;
							$need      = count( $wanted_map );
							foreach ( $p_terms as $t_slug ) {
								if ( isset( $wanted_map[ $t_slug ] ) ) {
									++$hit_count;
									if ( $hit_count === $need ) {
										$matches = true;
										break;
									}
								}
							}
						} else {
							foreach ( $p_terms as $t_slug ) {
								if ( isset( $wanted_map[ $t_slug ] ) ) {
									$matches = true;
									break;
								}
							}
						}
					}
				}
				if ( ! $matches ) {
					++$fail_count;
					$failed_group = $group;
					if ( $fail_count >= 2 ) {
						break;
					}
				}
			}

			if ( $fail_count >= 2 ) {
				continue;
			}

			if ( 0 === $fail_count ) {
				foreach ( $moto_positions as $position => $ids ) {
					if ( isset( $ids[ $pid ] ) ) {
						++$position_counts[ $position ];
					}
				}
			}
			if ( isset( $moto_positions[ $state->pos() ] ) && ! isset( $moto_positions[ $state->pos() ][ $pid ] ) ) {
				continue;
			}

			if ( 0 === $fail_count ) {
				++$total;
				if ( ! empty( $p['in_stock'] ) ) {
					++$in_stock_total;
				} else {
					++$out_of_stock_total;
				}
				foreach ( Config::ATTRIBUTE_SLUGS as $attr_slug ) {
					foreach ( $p['attrs'][ $attr_slug ] ?? array() as $t_slug ) {
						$counts[ $attr_slug ][ $t_slug ] = ( $counts[ $attr_slug ][ $t_slug ] ?? 0 ) + 1;
					}
				}
				foreach ( $p['brands'] as $b_slug ) {
					$counts['product_brand'][ $b_slug ] = ( $counts['product_brand'][ $b_slug ] ?? 0 ) + 1;
				}
				if ( $is_on_sale ) {
					$counts['oferta']['1'] = ( $counts['oferta']['1'] ?? 0 ) + 1;
				}
			} elseif ( 'oferta' === $failed_group ) {
				// Failed only the sale filter -> contributes disjunctively ONLY to oferta.
				if ( $is_on_sale ) {
					$counts['oferta']['1'] = ( $counts['oferta']['1'] ?? 0 ) + 1;
				}
			} elseif ( 'product_brand' === $failed_group ) {
				foreach ( $p['brands'] as $b_slug ) {
					$counts['product_brand'][ $b_slug ] = ( $counts['product_brand'][ $b_slug ] ?? 0 ) + 1;
				}
			} elseif ( 'and' !== $state->operator( $failed_group ) ) {
				foreach ( $p['attrs'][ $failed_group ] ?? array() as $t_slug ) {
					$counts[ $failed_group ][ $t_slug ] = ( $counts[ $failed_group ][ $t_slug ] ?? 0 ) + 1;
				}
			}
		}

		$labels = $snapshot['labels'] ?? array();
		$facets = array();
		foreach ( Config::ALL_FACETS as $facet ) {
			$items = array();
			if ( TireSpecs::ATTR_POSITION === $facet && ! empty( $moto_positions ) ) {
				foreach ( $position_counts as $position => $count ) {
					$active = $state->is_active( 'pos', $position );
					if ( $count > 0 || $active ) {
						$items[] = array(
							'slug'   => $position,
							'label'  => TireSpecs::position_label( $position ),
							'count'  => $count,
							'active' => $active,
						);
					}
				}
				$facets[ $facet ] = $items;
				continue;
			}
			if ( 'oferta' === $facet ) {
				$sale_cnt = (int) ( $counts['oferta']['1'] ?? 0 );
				if ( $sale_cnt > 0 || $state->on_sale() ) {
					$items[] = array(
						'slug'   => '1',
						'label'  => __( 'On sale', 'motored-core' ),
						'count'  => $sale_cnt,
						'active' => $state->on_sale(),
					);
				}
				$facets['oferta'] = $items;
				continue;
			}

			$active_slugs = 'product_brand' === $facet ? $state->brands() : $state->attribute_terms( $facet );
			$seen_slugs   = $counts[ $facet ];
			foreach ( $active_slugs as $as ) {
				if ( ! isset( $seen_slugs[ $as ] ) ) {
					$seen_slugs[ $as ] = 0;
				}
			}

			foreach ( $seen_slugs as $slug => $cnt ) {
				$slug_str = (string) $slug;
				$label    = (string) ( $labels[ $facet ][ $slug_str ] ?? $slug_str );
				$items[]  = array(
					'slug'   => $slug_str,
					'label'  => $label,
					'count'  => (int) $cnt,
					'active' => in_array( $slug_str, $active_slugs, true ),
				);
			}

			$facets[ $facet ] = self::sort_facet_items( $facet, $items );
		}

		return array(
			'total'        => $total,
			'in_stock'     => $in_stock_total,
			'out_of_stock' => $out_of_stock_total,
			'facets'       => $facets,
		);
	}

	/**
	 * Tire brands with their product counts, from the same snapshot and product rules as size_combinations()
	 * (unit tires with width and rim, in stock when requested). Counts products, not variations.
	 *
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $snapshot      Snapshot.
	 * @param bool                                                                                $only_in_stock Filter to in-stock products.
	 * @param int                                                                                 $limit         Max brands.
	 * @return list<array{s:string,l:string,c:int}>
	 */
	public static function brand_counts( array $snapshot, bool $only_in_stock, int $limit = 60 ): array {
		$labels = $snapshot['labels']['product_brand'] ?? array();
		$counts = array();

		foreach ( $snapshot['products'] as $p ) {
			if ( ! empty( $p['is_kit'] ) ) {
				continue;
			}
			if ( $only_in_stock && empty( $p['in_stock'] ) ) {
				continue;
			}
			if ( empty( $p['attrs'][ TireSpecs::ATTR_WIDTH ] ) || empty( $p['attrs'][ TireSpecs::ATTR_RIM ] ) ) {
				continue;
			}
			foreach ( array_unique( array_map( 'strval', $p['brands'] ?? array() ) ) as $slug ) {
				$counts[ $slug ] = ( $counts[ $slug ] ?? 0 ) + 1;
			}
		}

		$out = array();
		foreach ( $counts as $slug => $count ) {
			$slug  = (string) $slug;
			$out[] = array(
				's' => $slug,
				'l' => (string) ( $labels[ $slug ] ?? $slug ),
				'c' => $count,
			);
		}
		usort(
			$out,
			static fn( array $a, array $b ): int => 0 !== ( $b['c'] <=> $a['c'] ) ? $b['c'] <=> $a['c'] : strnatcasecmp( $a['l'], $b['l'] )
		);
		return array_slice( $out, 0, max( 0, $limit ) );
	}

	/**
	 * Builds the compact Ancho / Perfil / Rodado combinations list from real pa_* terms of unit tires.
	 *
	 * Imperial tires (no pa_perfil) emit `p => null` and `pl => ''` so the client cascade disables Perfil cleanly.
	 *
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $snapshot      Snapshot.
	 * @param bool                                                                                $only_in_stock Filter to in-stock products.
	 * @return list<array{w:string,wl:string,p:string|null,pl:string,r:string,rl:string,c:int,d:list<array{l:string,k:string,c:int}>}>
	 */
	public static function size_combinations( array $snapshot, bool $only_in_stock = true ): array {
		$labels = $snapshot['labels'] ?? array();
		$combos = array();

		foreach ( $snapshot['products'] as $p ) {
			if ( ! empty( $p['is_kit'] ) ) {
				continue;
			}
			if ( $only_in_stock && empty( $p['in_stock'] ) ) {
				continue;
			}
			$widths   = $p['attrs'][ TireSpecs::ATTR_WIDTH ] ?? array();
			$profiles = $p['attrs'][ TireSpecs::ATTR_PROFILE ] ?? array();
			$rims     = $p['attrs'][ TireSpecs::ATTR_RIM ] ?? array();
			if ( empty( $widths ) || empty( $rims ) ) {
				continue;
			}
			// Sort multi-valued attribute rows deterministically since the snapshot query has no ORDER BY.
			sort( $widths, SORT_NATURAL | SORT_FLAG_CASE );
			sort( $rims, SORT_NATURAL | SORT_FLAG_CASE );
			if ( ! empty( $profiles ) ) {
				sort( $profiles, SORT_NATURAL | SORT_FLAG_CASE );
			}

			$w_slug = (string) $widths[0];
			$r_slug = (string) $rims[0];
			$p_slug = ! empty( $profiles ) ? (string) $profiles[0] : null;
			$key    = $w_slug . '|' . ( null !== $p_slug ? $p_slug : '' ) . '|' . $r_slug;
			$wl     = (string) ( $labels[ TireSpecs::ATTR_WIDTH ][ $w_slug ] ?? $w_slug );
			$pl     = null !== $p_slug ? (string) ( $labels[ TireSpecs::ATTR_PROFILE ][ $p_slug ] ?? $p_slug ) : '';
			$rl     = (string) ( $labels[ TireSpecs::ATTR_RIM ][ $r_slug ] ?? $r_slug );

			if ( ! isset( $combos[ $key ] ) ) {
				$combos[ $key ] = array(
					'w'  => $w_slug,
					'wl' => $wl,
					'p'  => $p_slug,
					'pl' => $pl,
					'r'  => $r_slug,
					'rl' => $rl,
					'c'  => 0,
					'd'  => array(),
				);
			}
			++$combos[ $key ]['c'];

			$consts     = $p['attrs'][ TireSpecs::ATTR_CONSTRUCTION ] ?? array();
			$const      = ! empty( $consts ) ? TireSpecs::normalize_construction( (string) $consts[0] ) : '';
			$speeds     = $p['attrs'][ TireSpecs::ATTR_SPEED_RATING ] ?? array();
			$speed_slug = ! empty( $speeds ) ? (string) $speeds[0] : '';
			$speed_code = '' !== $speed_slug ? strtoupper( (string) ( $labels[ TireSpecs::ATTR_SPEED_RATING ][ $speed_slug ] ?? $speed_slug ) ) : '';
			if ( 'W-PAR' === $speed_code ) {
				$speed_code = '(W)';
			}
			$d_label = self::format_combo_designation( $wl, $pl, $rl, $const, $speed_code );
			if ( ! isset( $combos[ $key ]['d'][ $d_label ] ) ) {
				$combos[ $key ]['d'][ $d_label ] = array(
					'l' => $d_label,
					'k' => $const,
					'c' => 0,
				);
			}
			++$combos[ $key ]['d'][ $d_label ]['c'];
		}

		foreach ( $combos as &$combo ) {
			$variants = array_values( $combo['d'] );
			usort(
				$variants,
				static function ( array $a, array $b ): int {
					$by_count = $b['c'] <=> $a['c'];
					return 0 !== $by_count ? $by_count : strcmp( $a['l'], $b['l'] );
				}
			);
			$combo['d'] = $variants;
		}
		unset( $combo );

		$list = array_values( $combos );
		usort(
			$list,
			static function ( array $a, array $b ): int {
				$cmp = self::numeric_weight( $a['wl'] ) <=> self::numeric_weight( $b['wl'] );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = self::numeric_weight( $a['pl'] ) <=> self::numeric_weight( $b['pl'] );
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				return self::numeric_weight( $a['rl'] ) <=> self::numeric_weight( $b['rl'] );
			}
		);
		return $list;
	}

	/**
	 * Front + rear pairs of the listed kits (tire finder "kit" rows), most stocked first.
	 *
	 * Only kits the snapshot lists (published, visible in the catalog, in stock when the store hides the rest) count.
	 * The key `k` is the canonical ?kit_medida= pair (sizes in natural order, as FilterState::canonical_kit() makes it).
	 *
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $snapshot      Compact snapshot.
	 * @param bool                                                                                $only_in_stock Count only in-stock kits.
	 * @param array<int,array{0:string,1:string}>                                                 $pairs         ProductIndexRepository::kit_size_pairs().
	 * @return list<array{k:string,f:string,r:string,c:int}> `f` front size, `r` rear size, `c` kits.
	 */
	public static function kit_pairs( array $snapshot, bool $only_in_stock, array $pairs ): array {
		$out = array();
		foreach ( $snapshot['products'] as $p ) {
			$id = (int) ( $p['id'] ?? 0 );
			if ( empty( $p['is_kit'] ) || ! isset( $pairs[ $id ] ) || ( $only_in_stock && empty( $p['in_stock'] ) ) ) {
				continue;
			}
			list( $front, $rear ) = $pairs[ $id ];
			if ( '' === $front || '' === $rear ) {
				continue;
			}
			$sorted = array( $front, $rear );
			usort( $sorted, 'strnatcmp' );
			$key = implode( '+', $sorted );
			if ( ! isset( $out[ $key ] ) ) {
				$out[ $key ] = array(
					'k' => $key,
					'f' => $front,
					'r' => $rear,
					'c' => 0,
				);
			}
			++$out[ $key ]['c'];
		}
		$list = array_values( $out );
		usort(
			$list,
			static function ( array $a, array $b ): int {
				$cmp = $b['c'] <=> $a['c'];
				return 0 !== $cmp ? $cmp : strnatcmp( $a['k'], $b['k'] );
			}
		);
		return $list;
	}

	/**
	 * Computes directional kit size options (rear -> front) strictly from real [front, rear] index pairs,
	 * respecting the archive scope and all other active filters (brand, stock, sale, attributes, motorcycle).
	 *
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>} $snapshot Compact snapshot.
	 * @param FilterState                                                                         $state    Active URL filter state.
	 * @param array<int,array{0:string,1:string}>                                                 $pairs    ProductIndexRepository::kit_size_pairs().
	 * @param array<string,mixed>                                                                 $context  Request context (only_in_stock, moto_ids, moto_positions, kit_ids, cat_slug, cat_slugs, universe_ids, sale_ids).
	 * @return array{has_kits:bool,rear:list<array{size:string,count:int,active:bool}>,front:list<array{size:string,count:int,active:bool}>,pairs_by_rear:array<string,list<array{size:string,count:int}>>}
	 */
	public static function kit_size_options( array $snapshot, FilterState $state, array $pairs, array $context = array() ): array {
		$only_in_stock  = ! array_key_exists( 'only_in_stock', $context ) || ! empty( $context['only_in_stock'] );
		$moto_ids       = isset( $context['moto_ids'] ) && is_array( $context['moto_ids'] ) ? $context['moto_ids'] : null;
		$moto_positions = $context['moto_positions'] ?? array();
		$kit_ids        = isset( $context['kit_ids'] ) && is_array( $context['kit_ids'] ) ? $context['kit_ids'] : null;
		$universe       = isset( $context['universe_ids'] ) && is_array( $context['universe_ids'] ) ? $context['universe_ids'] : null;
		$cat_set        = array();
		foreach ( array_merge( array( (string) ( $context['cat_slug'] ?? '' ) ), (array) ( $context['cat_slugs'] ?? array() ) ) as $cs ) {
			if ( '' !== (string) $cs ) {
				$cat_set[ (string) $cs ] = true;
			}
		}
		$brand_set = array();
		foreach ( (array) ( $context['brand_slugs'] ?? array() ) as $bs ) {
			if ( '' !== (string) $bs ) {
				$brand_set[ (string) $bs ] = true;
			}
		}
		$sale_ids = isset( $context['sale_ids'] ) && is_array( $context['sale_ids'] ) ? $context['sale_ids'] : array();

		$active_groups = array();
		$active_ops    = array();
		foreach ( $state->attributes() as $attr_slug => $slugs ) {
			if ( ! empty( $slugs ) ) {
				$active_groups[ $attr_slug ] = array_fill_keys( $slugs, true );
				$active_ops[ $attr_slug ]    = $state->operator( $attr_slug );
			}
		}
		$active_brands = $state->brands();
		if ( ! empty( $active_brands ) ) {
			$active_groups['product_brand'] = array_fill_keys( $active_brands, true );
		}
		if ( $state->on_sale() ) {
			$active_groups['oferta'] = array( '1' => true );
		}

		$selected_rear  = $state->kit_rear();
		$selected_front = $state->kit_front();
		$rear_counts    = array();
		$front_counts   = array();
		$pairs_by_rear  = array();

		foreach ( $snapshot['products'] as $p ) {
			if ( empty( $p['is_kit'] ) ) {
				continue;
			}
			if ( $only_in_stock && empty( $p['in_stock'] ) ) {
				continue;
			}
			$pid = (int) ( $p['id'] ?? 0 );
			if ( ! isset( $pairs[ $pid ] ) ) {
				continue;
			}
			list( $front, $rear ) = $pairs[ $pid ];
			if ( '' === $front || '' === $rear ) {
				continue;
			}
			if ( null !== $moto_ids && ! isset( $moto_ids[ $pid ] ) ) {
				continue;
			}
			if ( null !== $kit_ids && ! isset( $kit_ids[ $pid ] ) ) {
				continue;
			}
			if ( null !== $universe && ! isset( $universe[ $pid ] ) ) {
				continue;
			}
			if ( ! empty( $cat_set ) ) {
				$in_cat = false;
				foreach ( $p['cats'] as $c ) {
					if ( isset( $cat_set[ $c ] ) ) {
						$in_cat = true;
						break;
					}
				}
				if ( ! $in_cat ) {
					continue;
				}
			}
			if ( ! empty( $brand_set ) ) {
				$in_brand = false;
				foreach ( $p['brands'] as $b ) {
					if ( isset( $brand_set[ $b ] ) ) {
						$in_brand = true;
						break;
					}
				}
				if ( ! $in_brand ) {
					continue;
				}
			}
			if ( isset( $moto_positions[ $state->pos() ] ) && ! isset( $moto_positions[ $state->pos() ][ $pid ] ) ) {
				continue;
			}

			$matches_all = true;
			foreach ( $active_groups as $group => $wanted_map ) {
				$matches = false;
				if ( 'oferta' === $group ) {
					$matches = isset( $sale_ids[ $pid ] );
				} elseif ( 'product_brand' === $group ) {
					foreach ( $p['brands'] as $b ) {
						if ( isset( $wanted_map[ $b ] ) ) {
							$matches = true;
							break;
						}
					}
				} else {
					$p_terms = $p['attrs'][ $group ] ?? array();
					if ( ! empty( $p_terms ) ) {
						if ( 'and' === ( $active_ops[ $group ] ?? 'and' ) ) {
							$hit_count = 0;
							$need      = count( $wanted_map );
							foreach ( $p_terms as $t_slug ) {
								if ( isset( $wanted_map[ $t_slug ] ) ) {
									++$hit_count;
									if ( $hit_count === $need ) {
										$matches = true;
										break;
									}
								}
							}
						} else {
							foreach ( $p_terms as $t_slug ) {
								if ( isset( $wanted_map[ $t_slug ] ) ) {
									$matches = true;
									break;
								}
							}
						}
					}
				}
				if ( ! $matches ) {
					$matches_all = false;
					break;
				}
			}
			if ( ! $matches_all ) {
				continue;
			}

			$rear_counts[ $rear ]             = ( $rear_counts[ $rear ] ?? 0 ) + 1;
			$pairs_by_rear[ $rear ][ $front ] = ( $pairs_by_rear[ $rear ][ $front ] ?? 0 ) + 1;
			if ( '' !== $selected_rear && $rear === $selected_rear ) {
				$front_counts[ $front ] = ( $front_counts[ $front ] ?? 0 ) + 1;
			}
		}

		if ( '' !== $selected_rear && ! isset( $rear_counts[ $selected_rear ] ) ) {
			$rear_counts[ $selected_rear ] = 0;
		}
		if ( '' !== $selected_rear && '' !== $selected_front && ! isset( $front_counts[ $selected_front ] ) ) {
			$front_counts[ $selected_front ] = 0;
		}

		uksort( $rear_counts, 'strnatcmp' );
		uksort( $front_counts, 'strnatcmp' );
		uksort( $pairs_by_rear, 'strnatcmp' );

		$rear_list = array();
		foreach ( $rear_counts as $size => $count ) {
			$size_str    = (string) $size;
			$rear_list[] = array(
				'size'   => $size_str,
				'count'  => (int) $count,
				'active' => $size_str === $selected_rear,
			);
		}

		$front_list = array();
		if ( '' !== $selected_rear ) {
			foreach ( $front_counts as $size => $count ) {
				$size_str     = (string) $size;
				$front_list[] = array(
					'size'   => $size_str,
					'count'  => (int) $count,
					'active' => $size_str === $selected_front,
				);
			}
		}

		$pairs_out = array();
		foreach ( $pairs_by_rear as $rear_size => $fronts ) {
			uksort( $fronts, 'strnatcmp' );
			$items = array();
			foreach ( $fronts as $front_size => $count ) {
				$items[] = array(
					'size'  => (string) $front_size,
					'count' => (int) $count,
				);
			}
			$pairs_out[ (string) $rear_size ] = $items;
		}

		return array(
			'has_kits'      => ! empty( $rear_list ),
			'rear'          => $rear_list,
			'front'         => $front_list,
			'pairs_by_rear' => $pairs_out,
		);
	}

	/**
	 * Resolves on-sale product IDs live once per request (never stored in the facet snapshot).
	 *
	 * @return array<int,true>
	 */
	public static function on_sale_id_map(): array {
		if ( null !== self::$memo_sale_ids ) {
			return self::$memo_sale_ids;
		}
		if ( ! function_exists( 'wc_get_product_ids_on_sale' ) ) {
			self::$memo_sale_ids = array();
			return self::$memo_sale_ids;
		}
		$ids = wc_get_product_ids_on_sale();
		if ( ! is_array( $ids ) || empty( $ids ) ) {
			self::$memo_sale_ids = array();
			return self::$memo_sale_ids;
		}
		$map = array();
		foreach ( $ids as $id ) {
			$pid = (int) $id;
			if ( $pid > 0 ) {
				$map[ $pid ] = true;
			}
		}
		self::$memo_sale_ids = $map;
		return self::$memo_sale_ids;
	}

	/**
	 * Sorts facet options using domain rules: numeric for dimensions/load, ETRTO rank for speed, logical for position.
	 *
	 * @param string                                                      $facet Facet key.
	 * @param list<array{slug:string,label:string,count:int,active:bool}> $items Items.
	 * @return list<array{slug:string,label:string,count:int,active:bool}>
	 */
	public static function sort_facet_items( string $facet, array $items ): array {
		if ( in_array( $facet, array( TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE, TireSpecs::ATTR_RIM, TireSpecs::ATTR_LOAD_INDEX ), true ) ) {
			usort(
				$items,
				static function ( array $a, array $b ): int {
					$cmp = self::numeric_weight( $a['label'] ) <=> self::numeric_weight( $b['label'] );
					return 0 !== $cmp ? $cmp : strcasecmp( $a['label'], $b['label'] );
				}
			);
			return $items;
		}

		if ( TireSpecs::ATTR_SPEED_RATING === $facet ) {
			usort(
				$items,
				static function ( array $a, array $b ): int {
					$ra  = TireSpecs::speed_rank( $a['label'] ) ?? TireSpecs::speed_rank( $a['slug'] ) ?? 999;
					$rb  = TireSpecs::speed_rank( $b['label'] ) ?? TireSpecs::speed_rank( $b['slug'] ) ?? 999;
					$cmp = $ra <=> $rb;
					return 0 !== $cmp ? $cmp : strcasecmp( $a['label'], $b['label'] );
				}
			);
			return $items;
		}

		if ( TireSpecs::ATTR_POSITION === $facet ) {
			$order = array(
				TireSpecs::POS_FRONT => 1,
				TireSpecs::POS_REAR  => 2,
				TireSpecs::POS_BOTH  => 3,
				TireSpecs::POS_KIT   => 4,
			);
			usort(
				$items,
				static function ( array $a, array $b ) use ( $order ): int {
					$oa  = $order[ TireSpecs::normalize_position( $a['slug'] ) ] ?? 99;
					$ob  = $order[ TireSpecs::normalize_position( $b['slug'] ) ] ?? 99;
					$cmp = $oa <=> $ob;
					return 0 !== $cmp ? $cmp : strcasecmp( $a['label'], $b['label'] );
				}
			);
			return $items;
		}

		usort( $items, static fn( array $a, array $b ): int => strcasecmp( $a['label'], $b['label'] ) );
		return $items;
	}

	/**
	 * Converts a label like "4.10", "120", "17" to a float solely for display sorting (never stored or cast as slug).
	 *
	 * @param string $label Term label.
	 */
	private static function numeric_weight( string $label ): float {
		$norm = str_replace( ',', '.', trim( $label ) );
		if ( is_numeric( $norm ) ) {
			return (float) $norm;
		}
		return 999999.0;
	}

	/**
	 * Builds the printed size designation (with construction R / ZR / B / -) for a single product in size_combinations().
	 *
	 * @param string $wl           Width label.
	 * @param string $pl           Aspect ratio label ('' for imperial/alpha).
	 * @param string $rl           Rim diameter label.
	 * @param string $construction Normalized construction ('radial'|'diagonal'|'cinturado'|'').
	 * @param string $speed_code   Uppercase speed rating code ('W', '(W)', 'Y', 'ZR', 'H'...).
	 */
	private static function format_combo_designation( string $wl, string $pl, string $rl, string $construction, string $speed_code ): string {
		if ( '' !== $pl ) {
			$sep = '-';
			if ( in_array( $speed_code, array( 'ZR', '(W)', 'W', 'Y' ), true ) && ( TireSpecs::CONST_RADIAL === $construction || 'ZR' === $speed_code ) ) {
				$sep = 'ZR';
			} elseif ( 'VR' === $speed_code ) {
				$sep = 'VR';
			} elseif ( TireSpecs::CONST_RADIAL === $construction ) {
				$sep = 'R';
			} elseif ( TireSpecs::CONST_BELTED === $construction ) {
				$sep = 'B';
			}
			return $wl . '/' . $pl . $sep . $rl;
		}
		$sep = TireSpecs::CONST_BELTED === $construction ? 'B' : ( TireSpecs::CONST_RADIAL === $construction ? 'R' : '-' );
		return $wl . $sep . $rl;
	}

	/**
	 * Resets per-request memoized snapshot and helper maps (for unit tests).
	 */
	public static function reset(): void {
		self::$memo_snapshot        = null;
		self::$memo_search_snapshot = null;
		self::$memo_sale_ids        = null;
		self::$memo_kit_pairs       = null;
	}
}
