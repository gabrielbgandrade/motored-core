<?php
/**
 * Data access for motored_compat_product_index and reverse motorcycle queries.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

use Motored\Core\Support\Cache;
use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

// Table names come from Db::table() (validated); all values are bound with $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Fast product-side index reads/writes (product_id PK; simple products only).
 */
final class ProductIndexRepository {

	public const CACHE_BUCKET = 'compat_fit';
	public const CACHE_TTL    = 3600;

	/**
	 * Index table name.
	 */
	public static function table(): string {
		return Db::table( 'compat_product_index' );
	}

	/**
	 * Counts all indexed tire products.
	 */
	public static function count_indexed(): int {
		global $wpdb;
		$idx = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$idx}" );
	}

	/**
	 * Reads a single product's index row joined with canonical sizes.
	 *
	 * @param int $product_id Product ID.
	 * @return array<string,mixed>|null
	 */
	public static function find( int $product_id ): ?array {
		$rows = self::find_many( array( $product_id ) );
		return $rows[ $product_id ] ?? null;
	}

	/**
	 * Batch-loads index rows for multiple product IDs in a single query (zero N+1 in shop loops).
	 *
	 * @param array<int,int> $product_ids Product IDs.
	 * @return array<int,array<string,mixed>> Keyed by product_id.
	 */
	public static function find_many( array $product_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( empty( $ids ) ) {
			return array();
		}
		if ( ! Cache::is_persistent() ) {
			return self::query_many( $ids );
		}
		// Per-product rows in Redis (one MGET per loop); `false` remembers "not a tire" so non-tire cards cost no SQL.
		$keys = array();
		foreach ( $ids as $id ) {
			$keys[] = 'row:' . $id;
		}
		$cached = Cache::get_many( $keys, self::CACHE_BUCKET );
		$map    = array();
		$misses = array();
		foreach ( $ids as $id ) {
			if ( ! array_key_exists( 'row:' . $id, $cached ) ) {
				$misses[] = $id;
			} elseif ( is_array( $cached[ 'row:' . $id ] ) ) {
				$map[ $id ] = $cached[ 'row:' . $id ];
			}
		}
		if ( $misses ) {
			$fresh = self::query_many( $misses );
			foreach ( $misses as $id ) {
				Cache::set( 'row:' . $id, $fresh[ $id ] ?? false, self::CACHE_TTL, self::CACHE_BUCKET );
				if ( isset( $fresh[ $id ] ) ) {
					$map[ $id ] = $fresh[ $id ];
				}
			}
		}
		return $map;
	}

	/**
	 * Drops the cached row of a product (after any write to it).
	 *
	 * @param int $product_id Product ID.
	 */
	public static function forget( int $product_id ): void {
		if ( Cache::is_persistent() ) {
			Cache::delete( 'row:' . $product_id, self::CACHE_BUCKET );
		}
	}

	/**
	 * Loads index rows straight from the table in one query.
	 *
	 * @param array<int,int> $ids Positive product IDs.
	 * @return array<int,array<string,mixed>> Keyed by product_id.
	 */
	private static function query_many( array $ids ): array {
		global $wpdb;
		$idx = self::table();
		$s   = CatalogRepository::sizes_table();
		$in  = implode( ',', $ids );

		$rows = $wpdb->get_results(
			"SELECT i.product_id, i.position, i.front_size_id, fs.canonical AS front_canonical,
				i.rear_size_id, rs.canonical AS rear_canonical,
				i.front_load, i.rear_load, i.front_speed_rank, i.rear_speed_rank, i.construction, i.front_construction, i.rear_construction, i.in_stock, i.terms_hash
			FROM {$idx} i
			LEFT JOIN {$s} fs ON fs.id = i.front_size_id
			LEFT JOIN {$s} rs ON rs.id = i.rear_size_id
			WHERE i.product_id IN ({$in})",
			ARRAY_A
		);

		$map = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pid         = (int) $row['product_id'];
			$map[ $pid ] = array(
				'product_id'         => $pid,
				'position'           => (string) $row['position'],
				'front_size_id'      => null !== $row['front_size_id'] ? (int) $row['front_size_id'] : null,
				'front_canonical'    => null !== $row['front_canonical'] ? (string) $row['front_canonical'] : null,
				'rear_size_id'       => null !== $row['rear_size_id'] ? (int) $row['rear_size_id'] : null,
				'rear_canonical'     => null !== $row['rear_canonical'] ? (string) $row['rear_canonical'] : null,
				'front_load'         => null !== $row['front_load'] ? (int) $row['front_load'] : null,
				'rear_load'          => null !== $row['rear_load'] ? (int) $row['rear_load'] : null,
				'front_speed_rank'   => null !== $row['front_speed_rank'] ? (int) $row['front_speed_rank'] : null,
				'rear_speed_rank'    => null !== $row['rear_speed_rank'] ? (int) $row['rear_speed_rank'] : null,
				'construction'       => null !== $row['construction'] ? (string) $row['construction'] : null,
				'front_construction' => isset( $row['front_construction'] ) ? (string) $row['front_construction'] : null,
				'rear_construction'  => isset( $row['rear_construction'] ) ? (string) $row['rear_construction'] : null,
				'in_stock'           => isset( $row['in_stock'] ) ? ( 0 !== (int) $row['in_stock'] ) : true,
				'terms_hash'         => (string) $row['terms_hash'],
			);
		}
		return $map;
	}

	/**
	 * Reads only the stored terms_hash for fast no-op checks during ERP price/stock saves.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function get_hash( int $product_id ): string {
		global $wpdb;
		$idx = self::table();
		$val = $wpdb->get_var( $wpdb->prepare( "SELECT terms_hash FROM {$idx} WHERE product_id = %d LIMIT 1", $product_id ) );
		return is_string( $val ) ? $val : '';
	}

	/**
	 * Inserts or replaces a product index row.
	 *
	 * @param array{product_id:int,position:string,front_size_id:int|null,rear_size_id:int|null,front_load:int|null,rear_load:int|null,front_speed_rank:int|null,rear_speed_rank:int|null,construction:string|null,front_construction?:string|null,rear_construction?:string|null,in_stock?:int,terms_hash:string} $row Index row.
	 */
	public static function upsert( array $row ): bool {
		global $wpdb;
		$idx      = self::table();
		$pid      = (int) $row['product_id'];
		$pos      = (string) $row['position'];
		$fs       = null === $row['front_size_id'] ? 'NULL' : $wpdb->prepare( '%d', $row['front_size_id'] );
		$rs       = null === $row['rear_size_id'] ? 'NULL' : $wpdb->prepare( '%d', $row['rear_size_id'] );
		$fl       = null === $row['front_load'] ? 'NULL' : $wpdb->prepare( '%d', $row['front_load'] );
		$rl       = null === $row['rear_load'] ? 'NULL' : $wpdb->prepare( '%d', $row['rear_load'] );
		$fsr      = null === $row['front_speed_rank'] ? 'NULL' : $wpdb->prepare( '%d', $row['front_speed_rank'] );
		$rsr      = null === $row['rear_speed_rank'] ? 'NULL' : $wpdb->prepare( '%d', $row['rear_speed_rank'] );
		$const    = null === $row['construction'] ? 'NULL' : $wpdb->prepare( '%s', $row['construction'] );
		$f_const  = empty( $row['front_construction'] ) ? 'NULL' : $wpdb->prepare( '%s', $row['front_construction'] );
		$r_const  = empty( $row['rear_construction'] ) ? 'NULL' : $wpdb->prepare( '%s', $row['rear_construction'] );
		$in_stock = isset( $row['in_stock'] ) ? ( 0 !== (int) $row['in_stock'] ? 1 : 0 ) : 1;
		$hash     = (string) $row['terms_hash'];
		$now      = gmdate( 'Y-m-d H:i:s' );

		$ok = $wpdb->query(
			$wpdb->prepare(
				// Update in place (REPLACE deleted and re-inserted the row, rewriting every secondary index).
				"INSERT INTO {$idx}
					(product_id, position, front_size_id, rear_size_id, front_load, rear_load, front_speed_rank, rear_speed_rank, construction, front_construction, rear_construction, in_stock, terms_hash, updated_gmt)
				VALUES (%d, %s, {$fs}, {$rs}, {$fl}, {$rl}, {$fsr}, {$rsr}, {$const}, {$f_const}, {$r_const}, %d, %s, %s)
				ON DUPLICATE KEY UPDATE position = VALUES(position), front_size_id = VALUES(front_size_id),
					rear_size_id = VALUES(rear_size_id), front_load = VALUES(front_load), rear_load = VALUES(rear_load),
					front_speed_rank = VALUES(front_speed_rank), rear_speed_rank = VALUES(rear_speed_rank),
					construction = VALUES(construction), front_construction = VALUES(front_construction),
					rear_construction = VALUES(rear_construction), in_stock = VALUES(in_stock),
					terms_hash = VALUES(terms_hash), updated_gmt = VALUES(updated_gmt)",
				$pid,
				$pos,
				$in_stock,
				$hash,
				$now
			)
		);
		if ( false !== $ok ) {
			self::forget( $pid );
			CompatCache::bump_matches();
			if ( function_exists( 'do_action' ) ) {
				do_action( 'motored_compat_product_index_changed', $pid );
			}
			return true;
		}
		return false;
	}

	/**
	 * Updates only the in_stock column when the product's stock status actually changed.
	 *
	 * @param int  $product_id Product ID.
	 * @param bool $in_stock   Whether the product is currently in stock (instock / onbackorder).
	 */
	public static function update_stock_status( int $product_id, bool $in_stock ): bool {
		if ( $product_id <= 0 ) {
			return false;
		}
		global $wpdb;
		$idx     = self::table();
		$flag    = $in_stock ? 1 : 0;
		$now     = gmdate( 'Y-m-d H:i:s' );
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$idx} SET in_stock = %d, updated_gmt = %s WHERE product_id = %d AND in_stock != %d",
				$flag,
				$now,
				$product_id,
				$flag
			)
		);
		if ( is_int( $updated ) && $updated > 0 ) {
			self::forget( $product_id );
			CompatCache::bump_matches();
			if ( function_exists( 'do_action' ) ) {
				do_action( 'motored_compat_product_index_changed', $product_id );
			}
			return true;
		}
		return false;
	}

	/**
	 * Deletes a product from the compatibility index.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function delete( int $product_id ): bool {
		global $wpdb;
		$deleted = $wpdb->delete( self::table(), array( 'product_id' => $product_id ), array( '%d' ) );
		if ( is_int( $deleted ) && $deleted > 0 ) {
			self::forget( $product_id );
			CompatCache::bump_matches();
			if ( function_exists( 'do_action' ) ) {
				do_action( 'motored_compat_product_index_changed', $product_id );
			}
		}
		return false !== $deleted;
	}

	/**
	 * Batch-checks which product IDs are currently available in the catalog (same criteria as CatalogFilters:
	 * published top-level product, not excluded from catalog, and _stock_status != 'outofstock').
	 *
	 * @param array<int,int> $product_ids Product IDs.
	 * @return array<int,bool> Map of in-stock product_id => true.
	 */
	public static function catalog_in_stock_ids( array $product_ids ): array {
		$ids = array_values( array_unique( array_filter( array_map( 'intval', $product_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		if ( empty( $ids ) || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return array();
		}
		global $wpdb;
		$in       = implode( ',', $ids );
		$posts    = $wpdb->posts;
		$postmeta = $wpdb->postmeta;
		$tr       = $wpdb->term_relationships;
		$tt       = $wpdb->term_taxonomy;
		$t        = $wpdb->terms;

		$found = $wpdb->get_col(
			"SELECT p.ID
			FROM {$posts} p
			LEFT JOIN {$postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = '_stock_status'
			WHERE p.ID IN ({$in})
				AND p.post_type = 'product'
				AND p.post_status = 'publish'
				AND p.post_parent = 0
				AND LOWER(TRIM(COALESCE(pm.meta_value, 'instock'))) != 'outofstock'
				AND NOT EXISTS (
					SELECT 1
					FROM {$tr} trv
					INNER JOIN {$tt} ttv ON ttv.term_taxonomy_id = trv.term_taxonomy_id AND ttv.taxonomy = 'product_visibility'
					INNER JOIN {$t} tv ON tv.term_id = ttv.term_id AND tv.slug = 'exclude-from-catalog'
					WHERE trv.object_id = p.ID
				)"
		);

		$map = array();
		foreach ( is_array( $found ) ? $found : array() as $pid ) {
			$id = (int) $pid;
			if ( $id > 0 ) {
				$map[ $id ] = true;
			}
		}
		return $map;
	}

	/**
	 * Queries candidate product rows matching front/rear accepted size IDs (indexed lookup, no term joins).
	 *
	 * @param array<int,int> $front_size_ids Accepted front size IDs.
	 * @param array<int,int> $rear_size_ids  Accepted rear size IDs.
	 * @param string         $pos_filter     Optional filter: '' | 'front' | 'rear' | 'kit'.
	 * @return list<array<string,mixed>>
	 */
	public static function query_candidates_for_sizes( array $front_size_ids, array $rear_size_ids, string $pos_filter = '' ): array {
		global $wpdb;
		$idx    = self::table();
		$s      = CatalogRepository::sizes_table();
		$f_ids  = array_values( array_unique( array_filter( array_map( 'intval', $front_size_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$r_ids  = array_values( array_unique( array_filter( array_map( 'intval', $rear_size_ids ), static fn( int $id ): bool => $id > 0 ) ) );
		$select = "SELECT i.product_id, i.position, i.front_size_id, fs.canonical AS front_canonical,
				i.rear_size_id, rs.canonical AS rear_canonical,
				i.front_load, i.rear_load, i.front_speed_rank, i.rear_speed_rank, i.construction, i.front_construction, i.rear_construction
			FROM {$idx} i
			LEFT JOIN {$s} fs ON fs.id = i.front_size_id
			LEFT JOIN {$s} rs ON rs.id = i.rear_size_id";

		$parts = array();

		if ( ( '' === $pos_filter || TireSpecs::POS_FRONT === $pos_filter ) && ! empty( $f_ids ) ) {
			$f_in    = implode( ',', $f_ids );
			$parts[] = "{$select} WHERE i.position IN ('front', 'both') AND i.front_size_id IN ({$f_in})";
		}
		if ( ( '' === $pos_filter || TireSpecs::POS_REAR === $pos_filter ) && ! empty( $r_ids ) ) {
			$r_in    = implode( ',', $r_ids );
			$parts[] = "{$select} WHERE i.position IN ('rear', 'both') AND i.rear_size_id IN ({$r_in})";
		}
		if ( ( '' === $pos_filter || TireSpecs::POS_KIT === $pos_filter ) && ! empty( $f_ids ) && ! empty( $r_ids ) ) {
			$f_in    = implode( ',', $f_ids );
			$r_in    = implode( ',', $r_ids );
			$parts[] = "{$select} WHERE i.position = 'kit' AND i.front_size_id IN ({$f_in}) AND i.rear_size_id IN ({$r_in})";
		}

		if ( empty( $parts ) ) {
			return array();
		}

		$sql  = implode( ' UNION ALL ', $parts );
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$deduped = array();
		foreach ( $rows as $row ) {
			$pid             = (int) $row['product_id'];
			$deduped[ $pid ] = array(
				'product_id'         => $pid,
				'position'           => (string) $row['position'],
				'front_size_id'      => null !== $row['front_size_id'] ? (int) $row['front_size_id'] : null,
				'front_canonical'    => null !== $row['front_canonical'] ? (string) $row['front_canonical'] : null,
				'rear_size_id'       => null !== $row['rear_size_id'] ? (int) $row['rear_size_id'] : null,
				'rear_canonical'     => null !== $row['rear_canonical'] ? (string) $row['rear_canonical'] : null,
				'front_load'         => null !== $row['front_load'] ? (int) $row['front_load'] : null,
				'rear_load'          => null !== $row['rear_load'] ? (int) $row['rear_load'] : null,
				'front_speed_rank'   => null !== $row['front_speed_rank'] ? (int) $row['front_speed_rank'] : null,
				'rear_speed_rank'    => null !== $row['rear_speed_rank'] ? (int) $row['rear_speed_rank'] : null,
				'construction'       => null !== $row['construction'] ? (string) $row['construction'] : null,
				'front_construction' => isset( $row['front_construction'] ) ? (string) $row['front_construction'] : null,
				'rear_construction'  => isset( $row['rear_construction'] ) ? (string) $row['rear_construction'] : null,
			);
		}
		return array_values( $deduped );
	}

	/**
	 * Queries published motorcycle versions + fitments accepting a given size ID on an axle (including 1-hop equivalences).
	 *
	 * @param int    $target_size_id Size ID of the tire.
	 * @param string $position       'front' or 'rear'.
	 * @return list<array<string,mixed>>
	 */
	public static function query_version_fitments_for_tire_size( int $target_size_id, string $position ): array {
		if ( $target_size_id <= 0 ) {
			return array();
		}
		global $wpdb;
		$f = CatalogRepository::fitments_table();
		$v = CatalogRepository::versions_table();
		$m = CatalogRepository::models_table();
		$b = CatalogRepository::brands_table();

		// Direct OEM or ALT fitments on this axle.
		$direct_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.id AS version_id, v.slug AS version_slug, v.year_from, v.year_to, v.variant,
					m.id AS model_id, m.name AS model_name, m.aliases,
					b.id AS brand_id, b.name AS brand_name,
					f.fit_type, f.min_load, f.min_speed_rank, f.req_construction, '0' AS is_equiv, '' AS equiv_from
				FROM {$f} f
				INNER JOIN {$v} v ON v.id = f.version_id AND v.status = 'published'
				INNER JOIN {$m} m ON m.id = v.model_id
				INNER JOIN {$b} b ON b.id = m.brand_id
				WHERE f.size_id = %d AND f.position = %s",
				$target_size_id,
				$position
			),
			ARRAY_A
		);

		$rows = is_array( $direct_rows ) ? $direct_rows : array();

		// 1-hop equivalences originating from OEM fitments.
		$equivs = CatalogRepository::equivalences_to_size( $target_size_id, $position );
		if ( ! empty( $equivs ) ) {
			$src_map = array();
			foreach ( $equivs as $eq ) {
				$id = $eq['source_size_id'];
				if ( ! isset( $src_map[ $id ] ) || $eq['is_approximate'] < $src_map[ $id ]['is_approximate'] ) {
					$src_map[ $id ] = $eq;
				}
			}
			$src_in     = implode( ',', array_map( 'intval', array_keys( $src_map ) ) );
			$equiv_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT v.id AS version_id, v.slug AS version_slug, v.year_from, v.year_to, v.variant,
						m.id AS model_id, m.name AS model_name, m.aliases,
						b.id AS brand_id, b.name AS brand_name,
						f.size_id, f.fit_type, f.min_load, f.min_speed_rank, f.req_construction
					FROM {$f} f
					INNER JOIN {$v} v ON v.id = f.version_id AND v.status = 'published'
					INNER JOIN {$m} m ON m.id = v.model_id
					INNER JOIN {$b} b ON b.id = m.brand_id
					WHERE f.size_id IN ({$src_in}) AND f.position = %s AND f.fit_type = 'oem'",
					$position
				),
				ARRAY_A
			);
			foreach ( is_array( $equiv_rows ) ? $equiv_rows : array() as $row ) {
				$sid               = (int) $row['size_id'];
				$row['fit_type']   = TireSpecs::FIT_EQUIV;
				$row['is_equiv']   = '1';
				$row['equiv_from'] = $src_map[ $sid ]['source_canonical'];
				$row['approx']     = $src_map[ $sid ]['is_approximate'];
				$rows[]            = $row;
			}
		}

		return $rows;
	}

	/**
	 * Finds published products that have a tire-position attribute or size term but failed indexing / lack valid size.
	 *
	 * @param int $limit  Batch limit.
	 * @param int $offset Offset.
	 * @return array{items:list<array{product_id:int,title:string,reason:string}>,total:int}
	 */
	public static function find_products_with_invalid_sizes( int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		$idx   = self::table();
		$posts = $wpdb->posts;
		$tr    = $wpdb->term_relationships;
		$tt    = $wpdb->term_taxonomy;
		$t     = $wpdb->terms;

		$tax_in = "'" . implode(
			"','",
			array_map(
				'esc_sql',
				array(
					'pa_' . TireSpecs::ATTR_POSITION,
					'pa_' . TireSpecs::ATTR_FRONT_SIZE,
					'pa_' . TireSpecs::ATTR_REAR_SIZE,
				)
			)
		) . "'";

		$total = (int) $wpdb->get_var(
			"SELECT COUNT(DISTINCT p.ID)
			FROM {$posts} p
			INNER JOIN {$tr} tr ON tr.object_id = p.ID
			INNER JOIN {$tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ({$tax_in})
			LEFT JOIN {$idx} i ON i.product_id = p.ID
			WHERE p.post_type = 'product' AND p.post_status = 'publish' AND i.product_id IS NULL"
		);

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID AS product_id, p.post_title AS title,
					GROUP_CONCAT(DISTINCT CONCAT(tt.taxonomy, ':', t.name) SEPARATOR ' | ') AS raw_terms
				FROM {$posts} p
				INNER JOIN {$tr} tr ON tr.object_id = p.ID
				INNER JOIN {$tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ({$tax_in})
				INNER JOIN {$t} t ON t.term_id = tt.term_id
				LEFT JOIN {$idx} i ON i.product_id = p.ID
				WHERE p.post_type = 'product' AND p.post_status = 'publish' AND i.product_id IS NULL
				GROUP BY p.ID, p.post_title
				ORDER BY p.ID DESC
				LIMIT %d OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_A
		);

		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = array(
				'product_id' => (int) $row['product_id'],
				'title'      => (string) $row['title'],
				'reason'     => (string) $row['raw_terms'],
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Kits whose front OR rear tire has the given canonical size (Catalog Filters "kits with this size"), or, for a
	 * pair "120/80-18+90/90-21", only the kits made of exactly those two sizes (either axle).
	 *
	 * @param string $canonical Canonical size (e.g. "130/70-17") or pair (e.g. "120/80-18+90/90-21").
	 * @return array<int,bool> Product ID => in stock.
	 */
	public static function kit_ids_with_size( string $canonical ): array {
		global $wpdb;
		$idx = self::table();
		if ( str_contains( $canonical, '+' ) ) {
			$parts = explode( '+', $canonical, 2 );
			$one   = CatalogRepository::find_size_by_canonical( $parts[0] );
			$two   = CatalogRepository::find_size_by_canonical( $parts[1] );
			if ( null === $one || null === $two ) {
				return array();
			}
			$sql = $wpdb->prepare(
				"SELECT product_id, in_stock FROM {$idx} WHERE position = 'kit'
					AND ( ( front_size_id = %d AND rear_size_id = %d ) OR ( front_size_id = %d AND rear_size_id = %d ) )",
				$one['id'],
				$two['id'],
				$two['id'],
				$one['id']
			);
		} else {
			$size = CatalogRepository::find_size_by_canonical( $canonical );
			if ( null === $size ) {
				return array();
			}
			$sql = $wpdb->prepare(
				"SELECT product_id, in_stock FROM {$idx} WHERE position = 'kit' AND ( front_size_id = %d OR rear_size_id = %d )",
				$size['id'],
				$size['id']
			);
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['product_id'] ] = 0 !== (int) $row['in_stock'];
		}
		return $out;
	}

	/**
	 * Kits matching a specific rear size, and optionally a specific front size (strictly by real axle position).
	 *
	 * @param string $rear_canonical  Canonical rear tire size (required).
	 * @param string $front_canonical Optional canonical front tire size.
	 * @return array<int,bool> Product ID => in stock.
	 */
	public static function kit_ids_by_position( string $rear_canonical, string $front_canonical = '' ): array {
		if ( '' === $rear_canonical ) {
			return array();
		}
		global $wpdb;
		$idx  = self::table();
		$rear = CatalogRepository::find_size_by_canonical( $rear_canonical );
		if ( null === $rear ) {
			return array();
		}
		if ( '' !== $front_canonical ) {
			$front = CatalogRepository::find_size_by_canonical( $front_canonical );
			if ( null === $front ) {
				return array();
			}
			$sql = $wpdb->prepare(
				"SELECT product_id, in_stock FROM {$idx} WHERE position = 'kit' AND rear_size_id = %d AND front_size_id = %d",
				$rear['id'],
				$front['id']
			);
		} else {
			$sql = $wpdb->prepare(
				"SELECT product_id, in_stock FROM {$idx} WHERE position = 'kit' AND rear_size_id = %d",
				$rear['id']
			);
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['product_id'] ] = 0 !== (int) $row['in_stock'];
		}
		return $out;
	}

	/**
	 * Front and rear sizes of every indexed kit (the tire finder's kit list), in one query.
	 *
	 * @return array<int,array{0:string,1:string}> Product ID => [front canonical, rear canonical].
	 */
	public static function kit_size_pairs(): array {
		global $wpdb;
		$idx  = self::table();
		$s    = CatalogRepository::sizes_table();
		$rows = $wpdb->get_results(
			"SELECT i.product_id, fs.canonical AS front_canonical, rs.canonical AS rear_canonical
			FROM {$idx} i
			INNER JOIN {$s} fs ON fs.id = i.front_size_id
			INNER JOIN {$s} rs ON rs.id = i.rear_size_id
			WHERE i.position = 'kit'",
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$out[ (int) $row['product_id'] ] = array( (string) $row['front_canonical'], (string) $row['rear_canonical'] );
		}
		return $out;
	}

	/**
	 * Indexed kits without any per-axle rating (load, speed or construction): filled in before the kit sheet existed.
	 *
	 * @param int $limit  Page size.
	 * @param int $offset Offset.
	 * @return array{items:list<array{product_id:int,title:string}>,total:int}
	 */
	public static function kits_without_axle_sheet( int $limit = 30, int $offset = 0 ): array {
		global $wpdb;
		$idx   = self::table();
		$where = "i.position = 'kit' AND i.front_load IS NULL AND i.rear_load IS NULL AND i.front_speed_rank IS NULL
			AND i.rear_speed_rank IS NULL AND i.front_construction IS NULL AND i.rear_construction IS NULL";
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$idx} i WHERE {$where}" );
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT i.product_id, p.post_title AS title FROM {$idx} i
				INNER JOIN {$wpdb->posts} p ON p.ID = i.product_id
				WHERE {$where}
				ORDER BY i.product_id DESC
				LIMIT %d OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_A
		);
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$items[] = array(
				'product_id' => (int) $row['product_id'],
				'title'      => (string) $row['title'],
			);
		}
		return array(
			'items' => $items,
			'total' => $total,
		);
	}
}
