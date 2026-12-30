<?php
/**
 * 301/302 redirect storage, Redis-cached 404 lookup, automatic slug-change redirects and admin CRUD.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Modules\BikePages\Config as BikePagesConfig;
use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

// Table names come from Db::table(); scalar parameters use $wpdb->prepare().
// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

/**
 * Performs zero queries on 200 requests; checks Redis cache then motored_seo_redirects only on 404s.
 */
final class Redirects {

	public const CACHE_BUCKET       = 'seo_redirects';
	public const CACHE_404_BUCKET   = 'seo_404s';
	public const IMPORT_MAX_ROWS    = 5000;
	private const CACHE_TTL         = 1800;
	private const NEG_CACHE_TTL     = 60;
	private const ALL_MAP_MAX_RULES = 2000;
	private const TOP_404_MAX_ITEMS = 50;
	private const TOP_404_TTL       = 604800;

	/**
	 * Header cells accepted (and skipped) as the first row of an import file.
	 *
	 * @var list<string>
	 */
	private const HEADER_CELLS = array( 'source', 'source_path', 'origen', 'from', 'desde', 'old', 'url' );

	/**
	 * Public campaign/attribution parameters preserved across 301/302 redirects.
	 *
	 * @var list<string>
	 */
	private const ATTRIBUTION_PARAMS = array(
		'utm_source',
		'utm_medium',
		'utm_campaign',
		'utm_term',
		'utm_content',
		'utm_id',
		'gclid',
		'fbclid',
	);

	/**
	 * Previous term URLs captured on `edit_terms` before the slug changes, keyed by "taxonomy:term_id".
	 *
	 * @var array<string,string>
	 */
	private static array $pending_term_urls = array();

	/**
	 * Turns a target into a URL on this site. Besides URLs and paths it accepts references that are
	 * resolved against this store at save time, so a map built elsewhere stays valid after the import:
	 * `sku:2504000`, `id:349`, `cat:neumaticos` (product category slug or name) and
	 * `page:shop|cart|checkout|myaccount`. Returns '' when a reference matches nothing published.
	 *
	 * @param string $target Target URL, path or reference.
	 */
	public static function resolve_target( string $target ): string {
		$target = trim( $target );
		if ( 1 !== preg_match( '/^(sku|id|cat|page):(.+)$/Di', $target, $m ) ) {
			// Only paths and http(s) URLs; anything else ("target", "ftp:…") is not a redirect target.
			return str_starts_with( $target, '/' ) || 1 === preg_match( '#^https?://#i', $target ) ? $target : '';
		}
		$kind = strtolower( $m[1] );
		$ref  = trim( $m[2] );
		$url  = '';
		if ( 'sku' === $kind && function_exists( 'wc_get_product_id_by_sku' ) ) {
			$url = self::published_permalink( (int) wc_get_product_id_by_sku( $ref ) );
		} elseif ( 'id' === $kind && ctype_digit( $ref ) ) {
			$url = self::published_permalink( (int) $ref );
		} elseif ( 'page' === $kind && function_exists( 'wc_get_page_id' ) && in_array( $ref, array( 'shop', 'cart', 'checkout', 'myaccount' ), true ) ) {
			$url = self::published_permalink( (int) wc_get_page_id( $ref ) );
		} elseif ( 'cat' === $kind && function_exists( 'get_term_by' ) ) {
			$term = get_term_by( 'slug', sanitize_title( $ref ), 'product_cat' );
			if ( ! is_object( $term ) ) {
				$term = get_term_by( 'name', $ref, 'product_cat' );
			}
			$link = is_object( $term ) ? get_term_link( $term ) : '';
			$url  = is_string( $link ) ? $link : '';
		}
		return $url;
	}

	/**
	 * Permalink of a published post, or ''.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function published_permalink( int $post_id ): string {
		if ( $post_id < 1 || 'publish' !== get_post_status( $post_id ) ) {
			return '';
		}
		$url = get_permalink( $post_id );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Imports redirect rules from CSV text: `source,target[,status]` per line (`,` or `;`), an optional
	 * header row, `#` comments. Targets accept the references of resolve_target(). Existing sources are updated.
	 *
	 * @param string $csv     CSV contents.
	 * @param bool   $dry_run Only resolve the targets, save nothing.
	 * @return array{added:int,failed:list<string>,truncated:bool}
	 */
	public static function import_csv( string $csv, bool $dry_run = false ): array {
		$csv   = (string) preg_replace( '/^\xEF\xBB\xBF/', '', $csv );
		$lines = preg_split( '/\r\n|\r|\n/', $csv );
		$lines = is_array( $lines ) ? $lines : array();
		$out   = array(
			'added'     => 0,
			'failed'    => array(),
			'truncated' => false,
		);
		$rows  = 0;
		foreach ( $lines as $index => $line ) {
			$line = trim( $line );
			if ( '' === $line || str_starts_with( $line, '#' ) ) {
				continue;
			}
			$delimiter = substr_count( $line, ';' ) > substr_count( $line, ',' ) ? ';' : ',';
			$cells     = array_map( 'trim', str_getcsv( $line, $delimiter, '"', '' ) );
			$source    = (string) ( $cells[0] ?? '' );
			if ( 0 === $rows++ && in_array( strtolower( $source ), self::HEADER_CELLS, true ) ) {
				continue;
			}
			if ( $out['added'] + count( $out['failed'] ) >= self::IMPORT_MAX_ROWS ) {
				$out['truncated'] = true;
				break;
			}
			$target = (string) ( $cells[1] ?? '' );
			$code   = isset( $cells[2] ) && ctype_digit( (string) $cells[2] ) ? (int) $cells[2] : 301;
			$ok     = '' !== $source && '' !== $target && ( $dry_run ? '' !== self::destination( self::normalize_path( $source ), $target ) : self::add( $source, $target, $code, false, false ) );
			if ( $ok ) {
				++$out['added'];
			} else {
				$out['failed'][] = sprintf( '%d: %s', $index + 1, '' !== $source ? $source : $line );
			}
		}
		if ( ! $dry_run && $out['added'] > 0 ) {
			self::invalidate_cache();
		}
		return $out;
	}

	/**
	 * Exports stored redirect rules as RFC-4180 CSV (`source,target,status`).
	 *
	 * @param string $search Optional path/target search filter.
	 */
	public static function export_csv( string $search = '' ): string {
		global $wpdb;
		$lines = array( 'source,target,status' );
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return implode( "\n", $lines ) . "\n";
		}
		$table = self::table();
		$like  = '' !== trim( $search ) ? '%' . $wpdb->esc_like( trim( $search ) ) . '%' : '';
		$rows  = '' !== $like
			? $wpdb->get_results(
				$wpdb->prepare(
					"SELECT source_path, target_url, status_code FROM {$table} WHERE source_path LIKE %s OR target_url LIKE %s ORDER BY id DESC LIMIT %d",
					$like,
					$like,
					self::IMPORT_MAX_ROWS
				),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare(
					"SELECT source_path, target_url, status_code FROM {$table} ORDER BY id DESC LIMIT %d",
					self::IMPORT_MAX_ROWS
				),
				ARRAY_A
			);
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$lines[] = sprintf(
				'"%s","%s",%d',
				str_replace( '"', '""', (string) ( $row['source_path'] ?? '' ) ),
				str_replace( '"', '""', (string) ( $row['target_url'] ?? '' ) ),
				(int) ( $row['status_code'] ?? 301 )
			);
		}
		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Resolve and sanitize exactly the same destination for previews and writes.
	 *
	 * @param string $source Normalized source path.
	 * @param string $target Target URL, path or reference.
	 */
	private static function destination( string $source, string $target ): string {
		if ( '' === $source || '/' === $source ) {
			return '';
		}
		$dst = self::resolve_target( $target );
		if ( str_starts_with( $dst, '/' ) && function_exists( 'home_url' ) ) {
			$dst = home_url( $dst );
		}
		$dst = esc_url_raw( $dst );
		return self::normalize_path( $dst ) === $source && self::is_same_host( $dst ) ? '' : $dst;
	}

	/**
	 * Number of stored redirect rules (optionally filtered by search term).
	 *
	 * @param string $search Optional search term.
	 */
	public static function count_rules( string $search = '' ): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$table  = self::table();
		$search = trim( $search );
		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			return (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$table} WHERE source_path LIKE %s OR target_url LIKE %s",
					$like,
					$like
				)
			);
		}
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Redirects table name.
	 */
	public static function table(): string {
		return Db::table( 'seo_redirects' );
	}

	/**
	 * Normalizes a URL path to a decoded, leading-slash, lowercase, query-less key (max 191 bytes).
	 *
	 * @param string $raw Path or URL.
	 */
	public static function normalize_path( string $raw ): string {
		$path = (string) wp_parse_url( trim( $raw ), PHP_URL_PATH );
		$path = rawurldecode( $path );
		$path = (string) preg_replace( '/[\x00-\x1F\x7F]+/', '', $path );
		$path = '/' . trim( $path, '/' );
		$path = function_exists( 'mb_strtolower' ) ? mb_strtolower( $path, 'UTF-8' ) : strtolower( $path );
		if ( strlen( $path ) > 191 ) {
			$path = function_exists( 'mb_strcut' ) ? mb_strcut( $path, 0, 191, 'UTF-8' ) : substr( $path, 0, 191 );
		}
		return $path;
	}

	/**
	 * Registers or updates a redirect rule (prevents self-loops, optionally flattens chains/reverse loops)
	 * and invalidates the Redis bucket.
	 *
	 * @param string $source_path Source path (e.g. /cubiertas-para/old-slug/).
	 * @param string $target_url  Target URL or path.
	 * @param int    $status_code HTTP redirect code (301, 302, 307 or 308).
	 * @param bool   $invalidate  Whether to bump the Redis bucket after saving (false during batch import).
	 * @param bool   $flatten     Whether to flatten multi-hop chains and drop reverse loop rules.
	 */
	public static function add( string $source_path, string $target_url, int $status_code = 301, bool $invalidate = true, bool $flatten = true ): bool {
		global $wpdb;
		$src = self::normalize_path( $source_path );
		$dst = self::destination( $src, $target_url );
		if ( '' === $dst ) {
			return false;
		}
		$dst_path = self::normalize_path( $dst );
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$code  = in_array( $status_code, array( 301, 302, 307, 308 ), true ) ? $status_code : 301;
		$table = self::table();

		// Follow any existing chain starting at $dst_path: preserve intermediate rules, rewrite $dst to the final hop,
		// and remove only an actual reverse loop pointing back to $src.
		if ( $flatten && self::is_same_host( $dst ) ) {
			$dst      = self::resolve_target_chain( $src, $dst, $dst_path );
			$dst_path = self::normalize_path( $dst );
			if ( $dst_path === $src && self::is_same_host( $dst ) ) {
				return false;
			}
		}

		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$table} (source_path, target_url, status_code, created_gmt)
				VALUES (%s, %s, %d, %s)
				ON DUPLICATE KEY UPDATE target_url = VALUES(target_url), status_code = VALUES(status_code)",
				$src,
				$dst,
				$code,
				$now
			)
		);
		if ( false !== $ok ) {
			if ( $flatten ) {
				self::flatten_upstream_rules( $src, $dst );
			}
			if ( $invalidate ) {
				self::invalidate_cache();
			}
			return true;
		}
		return false;
	}

	/**
	 * Follows an existing redirect chain starting at `$dst_path` (bounded at 5 hops):
	 * - If the chain loops back to `$src`, deletes ONLY that reverse loop edge so `$src -> $dst` stays acyclic.
	 * - If `$dst_path` validly redirects to another target `C`, keeps `$dst_path -> C` intact and returns `C`
	 *   so `$src` points directly to `C` in one hop without deleting `$dst_path`'s rule.
	 *
	 * @param string $src      Normalized source path being saved.
	 * @param string $dst      Candidate target URL.
	 * @param string $dst_path Normalized path of `$dst`.
	 */
	private static function resolve_target_chain( string $src, string $dst, string $dst_path ): string {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || '/' === $dst_path || '' === $dst_path ) {
			return $dst;
		}
		$table    = self::table();
		$visited  = array( $src => true );
		$cur_url  = $dst;
		$cur_path = $dst_path;

		for ( $hop = 0; $hop < 5; ++$hop ) {
			if ( isset( $visited[ $cur_path ] ) ) {
				break;
			}
			$visited[ $cur_path ] = true;
			$next_url             = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT target_url FROM {$table} WHERE source_path = %s LIMIT 1",
					$cur_path
				)
			);
			if ( ! is_string( $next_url ) || '' === trim( $next_url ) ) {
				break;
			}
			$next_url = trim( $next_url );
			if ( ! self::is_same_host( $next_url ) ) {
				return $next_url;
			}
			$next_path = self::normalize_path( $next_url );
			if ( $next_path === $src ) {
				// Actual reverse loop (`cur_path -> src` while saving `src -> ... -> cur_path`): delete only the reverse rule.
				$wpdb->query(
					$wpdb->prepare(
						"DELETE FROM {$table} WHERE source_path = %s LIMIT 1",
						$cur_path
					)
				);
				break;
			}
			$cur_url  = $next_url;
			$cur_path = $next_path;
		}

		return $cur_url;
	}

	/**
	 * Collapses upstream multi-hop chains: any existing rule targeting `$src` now points directly to `$dst`.
	 *
	 * @param string $src Normalized source path just saved.
	 * @param string $dst Final target URL just saved.
	 */
	private static function flatten_upstream_rules( string $src, string $dst ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$table    = self::table();
		$old_urls = array( $src, $src . '/' );
		if ( function_exists( 'home_url' ) ) {
			$old_urls[] = untrailingslashit( home_url( $src ) );
			$old_urls[] = trailingslashit( home_url( $src ) );
		}
		$old_urls     = array_values( array_unique( $old_urls ) );
		$placeholders = implode( ', ', array_fill( 0, count( $old_urls ), '%s' ) );
		$params       = array_merge( array( $dst, $src ), $old_urls );
		$wpdb->query(
			// phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Dynamic placeholder count matches $old_urls.
			$wpdb->prepare(
				"UPDATE {$table} SET target_url = %s WHERE source_path <> %s AND target_url IN ({$placeholders})",
				...$params
			)
		);
	}

	/**
	 * Deletes one redirect rule by ID and invalidates the Redis bucket.
	 *
	 * @param int $id Row ID.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		if ( $id < 1 || ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = self::table();
		$ok    = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE id = %d LIMIT 1",
				$id
			)
		);
		if ( false !== $ok ) {
			self::invalidate_cache();
			return true;
		}
		return false;
	}

	/**
	 * Lists redirect rules for the admin table with optional pagination and search.
	 *
	 * @param int    $limit  Max rows to return.
	 * @param int    $offset Zero-based offset.
	 * @param string $search Optional search term matching source_path or target_url.
	 * @return list<array{id:int,source_path:string,target_url:string,status_code:int,created_gmt:string}>
	 */
	public static function list_rules( int $limit = 50, int $offset = 0, string $search = '' ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$limit  = max( 1, min( 200, $limit ) );
		$offset = max( 0, $offset );
		$table  = self::table();
		$search = trim( $search );

		if ( '' !== $search ) {
			$like = '%' . $wpdb->esc_like( $search ) . '%';
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, source_path, target_url, status_code, created_gmt FROM {$table} WHERE source_path LIKE %s OR target_url LIKE %s ORDER BY id DESC LIMIT %d OFFSET %d",
					$like,
					$like,
					$limit,
					$offset
				),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT id, source_path, target_url, status_code, created_gmt FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d",
					$limit,
					$offset
				),
				ARRAY_A
			);
		}

		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$out[] = array(
				'id'          => (int) ( $row['id'] ?? 0 ),
				'source_path' => (string) ( $row['source_path'] ?? '' ),
				'target_url'  => (string) ( $row['target_url'] ?? '' ),
				'status_code' => (int) ( $row['status_code'] ?? 301 ),
				'created_gmt' => (string) ( $row['created_gmt'] ?? '' ),
			);
		}
		return $out;
	}

	/**
	 * Looks up a redirect target for a path (Redis-cached on persistent cache; checks redirect table, then _motored_prev_slug).
	 *
	 * @param string $source_path Request path.
	 * @return array{target_url:string,status_code:int}|null
	 */
	public static function find( string $source_path ): ?array {
		$src = self::normalize_path( $source_path );
		if ( '' === $src || '/' === $src ) {
			return null;
		}

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			// For typical store sizes (<= 2000 rules), one compact Redis map answers every 404 in O(1) with zero DB queries
			// and prevents random 404 bot scans from creating thousands of Redis keys.
			$map = self::cached_rule_map();
			if ( is_array( $map ) ) {
				if ( isset( $map[ $src ] ) ) {
					return $map[ $src ];
				}
				if ( ! self::is_landing_path( $src ) ) {
					return null;
				}
				$prev = Cache::remember(
					'prev:' . md5( $src ),
					static fn(): ?array => self::find_prev_slug_target( $src ),
					self::NEG_CACHE_TTL,
					self::CACHE_BUCKET
				);
				return is_array( $prev ) ? $prev : null;
			}

			// Large table (> 2000 rules): per-path lookup with short TTL on misses and no caching of static probes.
			$cache_key = 'path:' . md5( $src );
			$found     = false;
			$cached    = Cache::get( $cache_key, self::CACHE_BUCKET, $found );
			if ( $found ) {
				return is_array( $cached ) ? $cached : null;
			}
			$hit = self::lookup_db( $src );
			if ( null !== $hit ) {
				Cache::set( $cache_key, $hit, self::CACHE_TTL, self::CACHE_BUCKET );
			} elseif ( ! self::is_static_probe_path( $src ) ) {
				Cache::set( $cache_key, false, self::NEG_CACHE_TTL, self::CACHE_BUCKET );
			}
			return $hit;
		}

		return self::lookup_db( $src );
	}

	/**
	 * Loads all rules into one Redis key when the table has <= ALL_MAP_MAX_RULES rows; returns null if larger.
	 *
	 * @return array<string,array{target_url:string,status_code:int}>|null
	 */
	private static function cached_rule_map(): ?array {
		$producer = static function () {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
				return array();
			}
			$table = self::table();
			$rows  = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT source_path, target_url, status_code FROM {$table} LIMIT %d",
					self::ALL_MAP_MAX_RULES + 1
				),
				ARRAY_A
			);
			if ( ! is_array( $rows ) ) {
				return array();
			}
			if ( count( $rows ) > self::ALL_MAP_MAX_RULES ) {
				return false; // Sentinel: table exceeds compact-map cap.
			}
			$map = array();
			foreach ( $rows as $row ) {
				if ( is_array( $row ) && ! empty( $row['source_path'] ) && ! empty( $row['target_url'] ) ) {
					$map[ (string) $row['source_path'] ] = array(
						'target_url'  => (string) $row['target_url'],
						'status_code' => (int) ( $row['status_code'] ?? 301 ),
					);
				}
			}
			return $map;
		};

		$cached = Cache::remember_locked( 'all_map', $producer, self::CACHE_TTL, self::CACHE_BUCKET );
		return is_array( $cached ) ? $cached : null;
	}

	/**
	 * Direct DB lookup in motored_seo_redirects, followed by scoped _motored_prev_slug fallback.
	 *
	 * @param string $src Normalized path.
	 * @return array{target_url:string,status_code:int}|null
	 */
	private static function lookup_db( string $src ): ?array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}
		$table = self::table();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT target_url, status_code FROM {$table} WHERE source_path = %s LIMIT 1",
				$src
			),
			ARRAY_A
		);
		if ( is_array( $row ) && ! empty( $row['target_url'] ) ) {
			return array(
				'target_url'  => (string) $row['target_url'],
				'status_code' => (int) ( $row['status_code'] ?? 301 ),
			);
		}

		if ( self::is_landing_path( $src ) ) {
			return self::find_prev_slug_target( $src );
		}

		return null;
	}

	/**
	 * Looks up a previous slug stored in `_motored_prev_slug` (scoped to bike/size landing paths only).
	 *
	 * @param string $src Normalized path.
	 * @return array{target_url:string,status_code:int}|null
	 */
	private static function find_prev_slug_target( string $src ): ?array {
		global $wpdb;
		$slug = sanitize_title( basename( trim( $src, '/' ) ) );
		if ( '' === $slug || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->postmeta, $wpdb->posts ) ) {
			return null;
		}
		$pid = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT pm.post_id
				FROM {$wpdb->postmeta} pm
				INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
				WHERE pm.meta_key = '_motored_prev_slug' AND pm.meta_value = %s AND p.post_status = 'publish'
				LIMIT 1",
				$slug
			)
		);
		if ( $pid > 0 && function_exists( 'get_permalink' ) ) {
			$url = get_permalink( $pid );
			if ( is_string( $url ) && '' !== $url && self::normalize_path( $url ) !== $src ) {
				return array(
					'target_url'  => $url,
					'status_code' => 301,
				);
			}
		}
		return null;
	}

	/**
	 * Whether a 404 path falls under the motorcycle or tire-size landing base paths.
	 *
	 * @param string $src Normalized path.
	 */
	private static function is_landing_path( string $src ): bool {
		$root      = function_exists( 'home_url' ) ? rtrim( self::normalize_path( home_url( '/' ) ), '/' ) : '';
		$bike_base = class_exists( BikePagesConfig::class ) ? trim( BikePagesConfig::base_slug(), '/' ) : 'cubiertas-para';
		$size_base = class_exists( SizePages::class ) ? trim( SizePages::BASE_SLUG, '/' ) : 'medidas';

		foreach ( array( $bike_base, $size_base ) as $base ) {
			if ( '' !== $base && str_starts_with( $src, $root . '/' . strtolower( $base ) . '/' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a 404 path looks like a static file or common bot probe (excluded from 404 logging / neg cache).
	 *
	 * @param string $src Normalized path.
	 */
	private static function is_static_probe_path( string $src ): bool {
		if ( 1 === preg_match( '/\.(?:php|env|git|sql|bak|zip|tar|gz|jpg|jpeg|png|gif|webp|avif|svg|ico|css|js|map|woff2?|ttf|xml|txt)$/i', $src ) ) {
			return true;
		}
		return str_contains( $src, 'wp-login' ) || str_contains( $src, 'xmlrpc' ) || str_contains( $src, '/.well-known/' );
	}

	/**
	 * Records a 301 redirect automatically when a published product/page/post/landing changes its slug.
	 *
	 * @param int   $post_id     Post ID.
	 * @param mixed $post_after  Updated WP_Post.
	 * @param mixed $post_before Previous WP_Post.
	 */
	public static function on_post_updated( int $post_id, $post_after, $post_before ): void {
		if ( ! Config::auto_product_redirects() || ! is_object( $post_after ) || ! is_object( $post_before ) ) {
			return;
		}
		if ( 'publish' !== (string) ( $post_before->post_status ?? '' ) || 'publish' !== (string) ( $post_after->post_status ?? '' ) ) {
			return;
		}
		$pt = (string) ( $post_after->post_type ?? '' );
		if ( ! in_array( $pt, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
			return;
		}
		$old_slug = (string) ( $post_before->post_name ?? '' );
		$new_slug = (string) ( $post_after->post_name ?? '' );
		if ( '' === $old_slug || '' === $new_slug || $old_slug === $new_slug || ! function_exists( 'get_permalink' ) ) {
			return;
		}
		$new_url = get_permalink( $post_id );
		if ( ! is_string( $new_url ) || '' === $new_url ) {
			return;
		}
		$old_path = preg_replace( '#/' . preg_quote( $new_slug, '#' ) . '/?$#', '/' . $old_slug . '/', (string) wp_parse_url( $new_url, PHP_URL_PATH ) );
		if ( is_string( $old_path ) && '' !== $old_path && self::normalize_path( $old_path ) !== self::normalize_path( $new_url ) ) {
			self::add( $old_path, $new_url, 301 );
		}
	}

	/**
	 * Captures a managed taxonomy term's current URL right before its slug is edited (`edit_terms`).
	 *
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function capture_term_url( int $term_id, string $taxonomy ): void {
		if ( ! Config::auto_product_redirects() || ! in_array( $taxonomy, HeadRenderer::MANAGED_TAXONOMIES, true ) ) {
			return;
		}
		if ( ! function_exists( 'get_term_link' ) ) {
			return;
		}
		$link = get_term_link( $term_id, $taxonomy );
		if ( is_string( $link ) && '' !== $link ) {
			self::$pending_term_urls[ $taxonomy . ':' . $term_id ] = $link;
		}
	}

	/**
	 * Records a 301 redirect automatically when a managed category/brand term changes its slug (`edited_term`).
	 *
	 * @param int    $term_id  Term ID.
	 * @param int    $tt_id    Term taxonomy ID.
	 * @param string $taxonomy Taxonomy slug.
	 */
	public static function on_term_edited( int $term_id, int $tt_id, string $taxonomy ): void {
		unset( $tt_id );
		$key = $taxonomy . ':' . $term_id;
		if ( ! isset( self::$pending_term_urls[ $key ] ) ) {
			return;
		}
		$old_url = self::$pending_term_urls[ $key ];
		unset( self::$pending_term_urls[ $key ] );
		if ( ! Config::auto_product_redirects() || ! function_exists( 'get_term_link' ) ) {
			return;
		}
		$new_url = get_term_link( $term_id, $taxonomy );
		if ( ! is_string( $new_url ) || '' === $new_url ) {
			return;
		}
		$old_path = self::normalize_path( $old_url );
		$new_path = self::normalize_path( $new_url );
		if ( '/' !== $old_path && $new_path !== $old_path ) {
			self::add( $old_path, $new_url, 301 );
		}
	}

	/**
	 * Hook: template_redirect — resolves redirects ONLY on 404 requests (0 queries on 200 pages).
	 */
	public function maybe_redirect(): void {
		if ( ! function_exists( 'is_404' ) || ! is_404() || ! Config::enabled() ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		if ( ! in_array( $method, array( 'get', 'head' ), true ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Normalized by normalize_path().
		$uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		if ( '' === $uri ) {
			return;
		}
		$hit = self::find( $uri );
		if ( null !== $hit ) {
			$raw_target = esc_url_raw( $hit['target_url'] );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checking whether public query args exist to forward to the shop page.
			$target = ! empty( $_GET ) && self::is_shop_target( $raw_target )
				? self::shop_alias_target( $raw_target )
				: self::carry_attribution_params( $raw_target );
		} else {
			$hit    = self::find_store_page_alias( $uri );
			$target = null !== $hit ? esc_url_raw( $hit['target_url'] ) : '';
		}
		if ( null === $hit || '' === $target ) {
			if ( 'get' === $method ) {
				self::record_404( $uri );
			}
			return;
		}
		if ( self::is_same_host( $target ) && self::normalize_path( $target ) === self::normalize_path( $uri ) ) {
			return;
		}
		if ( self::dispatch_redirect( $target, (int) $hit['status_code'] ) ) {
			exit;
		}
	}

	/**
	 * Dispatches a redirect safely: same-host or explicitly stored http(s) target without ever falling back to /wp-admin/.
	 *
	 * @param string $target      Sanitized target URL.
	 * @param int    $status_code HTTP redirect code.
	 */
	private static function dispatch_redirect( string $target, int $status_code ): bool {
		$host   = (string) wp_parse_url( $target, PHP_URL_HOST );
		$filter = null;
		if ( '' !== $host && ! self::is_same_host( $target ) && function_exists( 'add_filter' ) ) {
			$filter = static function ( $hosts ) use ( $host ): array {
				$hosts   = is_array( $hosts ) ? $hosts : array();
				$hosts[] = $host;
				return $hosts;
			};
			add_filter( 'allowed_redirect_hosts', $filter );
		}
		try {
			return (bool) wp_safe_redirect( $target, $status_code );
		} finally {
			if ( null !== $filter && function_exists( 'remove_filter' ) ) {
				remove_filter( 'allowed_redirect_hosts', $filter );
			}
		}
	}

	/**
	 * Carries public campaign/attribution parameters (utm_*, gclid, fbclid) onto a redirect target.
	 *
	 * @param string $target Target URL.
	 */
	public static function carry_attribution_params( string $target ): string {
		if ( '' === $target || ! function_exists( 'add_query_arg' ) ) {
			return $target;
		}
		$existing_query = (string) wp_parse_url( $target, PHP_URL_QUERY );
		$existing       = array();
		if ( '' !== $existing_query ) {
			parse_str( $existing_query, $existing );
		}
		$carry = array();
		foreach ( self::ATTRIBUTION_PARAMS as $param ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public campaign attribution params only.
			if ( isset( $existing[ $param ] ) || ! isset( $_GET[ $param ] ) || ! is_scalar( $_GET[ $param ] ) ) {
				continue;
			}
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Sanitized below.
			$val = sanitize_text_field( wp_unslash( (string) $_GET[ $param ] ) );
			if ( '' !== $val && strlen( $val ) <= 200 ) {
				$carry[ $param ] = rawurlencode( $val );
			}
		}
		return array() === $carry ? $target : (string) add_query_arg( $carry, $target );
	}

	/**
	 * Whether a URL points to the same host as home_url() (or is a relative path).
	 *
	 * @param string $url URL or path.
	 */
	private static function is_same_host( string $url ): bool {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return true;
		}
		$home_host = function_exists( 'home_url' ) ? strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) ) : '';
		return '' === $home_host || $host === $home_host;
	}

	/**
	 * Tracks top non-static 404 paths in one bounded Redis key (0 DB writes; no-op without persistent cache).
	 *
	 * @param string $uri Request URI.
	 */
	private static function record_404( string $uri ): void {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! Cache::is_persistent() ) {
			return;
		}
		// Skip faceted filter probes and known automated crawlers to avoid churning Redis.
		$raw_query = (string) wp_parse_url( $uri, PHP_URL_QUERY );
		if ( '' !== $raw_query && ( str_contains( $raw_query, 'filter_' ) || str_contains( $raw_query, 'query_type_' ) ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Pattern check only, never stored or printed.
		$agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? strtolower( (string) $_SERVER['HTTP_USER_AGENT'] ) : '';
		if ( '' !== $agent && 1 === preg_match( '/(?:^|[^a-z])(?:googlebot|bingbot|yandexbot|baiduspider|duckduckbot|slurp|ahrefsbot|semrushbot|mj12bot|dotbot|petalbot|bytespider|gptbot|claudebot|applebot|amazonbot|meta-externalagent|facebookexternalhit|twitterbot|linkedinbot|telegrambot|discordbot|crawler|spider|headlesschrome|phantomjs|lighthouse|curl\/|wget\/|python-requests|python-urllib|go-http-client|java\/|libwww-perl|scrapy|httpclient)(?:[^a-z]|$)/', $agent ) ) {
			return;
		}
		$path = self::normalize_path( $uri );
		if ( '' === $path || '/' === $path || self::is_static_probe_path( $path ) ) {
			return;
		}
		$found = false;
		$data  = Cache::get( 'top', self::CACHE_404_BUCKET, $found );
		$list  = $found && is_array( $data ) ? $data : array();
		$now   = time();

		if ( isset( $list[ $path ] ) && is_array( $list[ $path ] ) ) {
			$list[ $path ]['hits'] = (int) ( $list[ $path ]['hits'] ?? 0 ) + 1;
			$list[ $path ]['last'] = $now;
		} else {
			$list[ $path ] = array(
				'hits' => 1,
				'last' => $now,
			);
			if ( count( $list ) > self::TOP_404_MAX_ITEMS ) {
				uasort(
					$list,
					static function ( array $a, array $b ): int {
						$cmp = (int) ( $b['hits'] ?? 0 ) <=> (int) ( $a['hits'] ?? 0 );
						return 0 !== $cmp ? $cmp : ( (int) ( $b['last'] ?? 0 ) <=> (int) ( $a['last'] ?? 0 ) );
					}
				);
				$list = array_slice( $list, 0, self::TOP_404_MAX_ITEMS, true );
			}
		}
		Cache::set( 'top', $list, self::TOP_404_TTL, self::CACHE_404_BUCKET );
	}

	/**
	 * Top recently missed 404 paths stored in Redis (empty when persistent cache is off).
	 *
	 * @param int $limit Max rows to return.
	 * @return list<array{path:string,hits:int,last:int}>
	 */
	public static function top_404s( int $limit = 15 ): array {
		if ( ! function_exists( 'wp_using_ext_object_cache' ) || ! Cache::is_persistent() ) {
			return array();
		}
		$found = false;
		$data  = Cache::get( 'top', self::CACHE_404_BUCKET, $found );
		if ( ! $found || ! is_array( $data ) ) {
			return array();
		}
		uasort(
			$data,
			static fn( $a, $b ): int => ( (int) ( is_array( $b ) ? ( $b['hits'] ?? 0 ) : 0 ) <=> (int) ( is_array( $a ) ? ( $a['hits'] ?? 0 ) : 0 ) )
		);
		$out = array();
		foreach ( array_slice( $data, 0, max( 1, min( 50, $limit ) ), true ) as $path => $row ) {
			if ( is_string( $path ) && is_array( $row ) ) {
				$out[] = array(
					'path' => $path,
					'hits' => (int) ( $row['hits'] ?? 0 ),
					'last' => (int) ( $row['last'] ?? 0 ),
				);
			}
		}
		return $out;
	}

	/**
	 * Clears the Redis 404 monitor list.
	 */
	public static function clear_404s(): void {
		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			Cache::delete( 'top', self::CACHE_404_BUCKET );
		}
	}

	/**
	 * Resolves WooCommerce's default page paths when the store uses localized page slugs.
	 *
	 * @param string $uri Request URI.
	 * @return array{target_url:string,status_code:int}|null
	 */
	private static function find_store_page_alias( string $uri ): ?array {
		if ( ! function_exists( 'wc_get_page_id' ) ) {
			return null;
		}
		$source = self::normalize_path( $uri );
		$root   = rtrim( self::normalize_path( home_url( '/' ) ), '/' );
		$pages  = array(
			$root . '/shop'       => 'shop',
			$root . '/tienda'     => 'shop',
			$root . '/cart'       => 'cart',
			$root . '/checkout'   => 'checkout',
			$root . '/my-account' => 'myaccount',
		);
		if ( ! isset( $pages[ $source ] ) ) {
			return null;
		}
		$page_id = wc_get_page_id( $pages[ $source ] );
		if ( $page_id <= 0 || 'publish' !== get_post_status( $page_id ) ) {
			return null;
		}
		$target = get_permalink( $page_id );
		if ( ! is_string( $target ) || '' === $target || self::normalize_path( $target ) === $source ) {
			return null;
		}
		return array(
			'target_url'  => 'shop' === $pages[ $source ] ? self::shop_alias_target( $target ) : $target,
			'status_code' => 301,
		);
	}

	/**
	 * Whether a redirect target points to the configured WooCommerce shop page (e.g. /catalogo/).
	 *
	 * @param string $target_url Sanitized target URL.
	 */
	private static function is_shop_target( string $target_url ): bool {
		if ( '' === $target_url || ! self::is_same_host( $target_url ) || ! function_exists( 'wc_get_page_id' ) || ! function_exists( 'get_permalink' ) ) {
			return false;
		}
		$shop_id = wc_get_page_id( 'shop' );
		if ( $shop_id <= 0 ) {
			return false;
		}
		$shop_url = get_permalink( $shop_id );
		return is_string( $shop_url ) && '' !== $shop_url && self::normalize_path( $target_url ) === self::normalize_path( $shop_url );
	}

	/**
	 * Carries public catalog and campaign parameters to the configured shop URL without overwriting existing query keys.
	 *
	 * @param string $target Configured shop URL.
	 */
	private static function shop_alias_target( string $target ): string {
		$existing_query = (string) wp_parse_url( $target, PHP_URL_QUERY );
		$existing       = array();
		if ( '' !== $existing_query ) {
			parse_str( $existing_query, $existing );
		}
		$allowed  = array_fill_keys(
			array(
				'moto',
				'pos',
				'kit_medida',
				'product_brand',
				'oferta',
				'stock',
				'orderby',
				'min_price',
				'max_price',
				'rating_filter',
				'paged',
				'product-page',
				's',
				'utm_source',
				'utm_medium',
				'utm_campaign',
				'utm_term',
				'utm_content',
				'utm_id',
				'gclid',
				'fbclid',
			),
			true
		);
		$incoming = array_filter(
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only public catalog/attribution keys are read.
			$_GET,
			static fn( $value, $key ): bool => is_string( $key ) && is_scalar( $value ) &&
				( isset( $allowed[ $key ] ) || 1 === preg_match( '/^(?:filter_|query_type_)[a-z0-9_-]+$/D', $key ) ),
			ARRAY_FILTER_USE_BOTH
		);
		$args = FilterState::from_query( $incoming )->to_query_args();
		foreach ( array( 'paged', 'product-page' ) as $key ) {
			if ( isset( $incoming[ $key ] ) && ctype_digit( (string) $incoming[ $key ] ) && (int) $incoming[ $key ] > 1 ) {
				$args[ $key ] = (string) (int) $incoming[ $key ];
			}
		}
		if ( isset( $args['s'] ) && ! isset( $args['post_type'] ) && ! isset( $existing['post_type'] ) ) {
			$args['post_type'] = 'product';
		}
		foreach ( array_keys( $existing ) as $key ) {
			unset( $args[ $key ] );
		}
		// add_query_arg() expects the new values to be URL-encoded.
		return array() === $args ? $target : add_query_arg( array_map( 'rawurlencode', $args ), $target );
	}

	/**
	 * Bumps Redis redirect cache version safely.
	 */
	public static function invalidate_cache(): void {
		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			Cache::bump( self::CACHE_BUCKET );
		}
	}
}
