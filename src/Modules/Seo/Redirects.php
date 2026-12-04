<?php
/**
 * 301/302 redirect storage, Redis-cached 404 lookup, automatic slug-change redirects and admin CRUD.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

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

	public const CACHE_BUCKET    = 'seo_redirects';
	public const IMPORT_MAX_ROWS = 5000;
	private const CACHE_TTL      = 1800;

	/**
	 * Header cells accepted (and skipped) as the first row of an import file.
	 */
	private const HEADER_CELLS = array( 'source', 'source_path', 'origen', 'from', 'desde', 'old', 'url' );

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
			$ok     = '' !== $source && '' !== $target && ( $dry_run ? self::resolves( $source, $target ) : self::add( $source, $target, $code ) );
			if ( $ok ) {
				++$out['added'];
			} else {
				$out['failed'][] = sprintf( '%d: %s', $index + 1, '' !== $source ? $source : $line );
			}
		}
		return $out;
	}

	/**
	 * Whether a rule would be saved: its target resolves and does not point back to the source.
	 *
	 * @param string $source Source path.
	 * @param string $target Target URL, path or reference.
	 */
	private static function resolves( string $source, string $target ): bool {
		$src = self::normalize_path( $source );
		$dst = self::resolve_target( $target );
		return '/' !== $src && '' !== $dst && self::normalize_path( $dst ) !== $src;
	}

	/**
	 * Number of stored redirect rules.
	 */
	public static function count_rules(): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return 0;
		}
		$table = self::table();
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}

	/**
	 * Redirects table name.
	 */
	public static function table(): string {
		return Db::table( 'seo_redirects' );
	}

	/**
	 * Normalizes a URL path to a leading-slash, lowercase, query-less key (max 191 chars).
	 *
	 * @param string $raw Path or URL.
	 */
	public static function normalize_path( string $raw ): string {
		$path = (string) wp_parse_url( trim( $raw ), PHP_URL_PATH );
		$path = '/' . trim( $path, '/' );
		if ( strlen( $path ) > 191 ) {
			$path = substr( $path, 0, 191 );
		}
		return strtolower( $path );
	}

	/**
	 * Registers or updates a redirect rule (prevents self-loops) and invalidates the Redis bucket.
	 *
	 * @param string $source_path Source path (e.g. /cubiertas-para/old-slug/).
	 * @param string $target_url  Target URL or path.
	 * @param int    $status_code HTTP redirect code (301, 302, 307 or 308).
	 */
	public static function add( string $source_path, string $target_url, int $status_code = 301 ): bool {
		global $wpdb;
		$src = self::normalize_path( $source_path );
		$dst = self::resolve_target( $target_url );
		if ( str_starts_with( $dst, '/' ) && function_exists( 'home_url' ) ) {
			$dst = home_url( $dst );
		}
		$dst = esc_url_raw( $dst );
		if ( '' === $src || '/' === $src || '' === $dst ) {
			return false;
		}
		if ( self::normalize_path( $dst ) === $src ) {
			return false;
		}
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$code  = in_array( $status_code, array( 301, 302, 307, 308 ), true ) ? $status_code : 301;
		$table = self::table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$ok    = $wpdb->query(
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
			self::invalidate_cache();
			return true;
		}
		return false;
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
	 * Lists recent redirect rules for the admin table.
	 *
	 * @param int $limit Max rows to return.
	 * @return list<array{id:int,source_path:string,target_url:string,status_code:int,created_gmt:string}>
	 */
	public static function list_rules( int $limit = 50 ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$limit = max( 1, min( 200, $limit ) );
		$table = self::table();
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, source_path, target_url, status_code, created_gmt FROM {$table} ORDER BY id DESC LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		$out   = array();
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

		$lookup = static function () use ( $src ): ?array {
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

			// Fallback: look up previous slug stored on bike/size posts.
			$slug = sanitize_title( basename( trim( $src, '/' ) ) );
			if ( '' !== $slug && isset( $wpdb->postmeta, $wpdb->posts ) ) {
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
			}

			return null;
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$res = Cache::remember( 'path:' . md5( $src ), $lookup, self::CACHE_TTL, self::CACHE_BUCKET );
			return is_array( $res ) ? $res : null;
		}

		return $lookup();
	}

	/**
	 * Records a 301 redirect automatically when a published product/page/post changes its slug.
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
		$hit = self::find( $uri ) ?? self::find_store_page_alias( $uri );
		if ( null === $hit ) {
			return;
		}
		$target = esc_url_raw( $hit['target_url'] );
		if ( '' === $target ) {
			return;
		}
		if ( wp_safe_redirect( $target, $hit['status_code'] ) ) {
			exit;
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
	 * Carries public catalog and campaign parameters to the configured shop URL.
	 *
	 * @param string $target Configured shop URL.
	 */
	private static function shop_alias_target( string $target ): string {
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
		if ( isset( $args['s'] ) ) {
			$args['post_type'] = 'product';
		}
		// add_query_arg() expects the new values to be URL-encoded.
		return array() === $args ? $target : add_query_arg( array_map( 'rawurlencode', $args ), $target );
	}

	/**
	 * Bumps Redis redirect cache version safely.
	 */
	public static function invalidate_cache(): void {
		if ( function_exists( 'wp_using_ext_object_cache' ) ) {
			Cache::bump( self::CACHE_BUCKET );
		}
	}
}
