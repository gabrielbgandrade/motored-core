<?php
/**
 * Early structural guard and URL canonicalizer for faceted catalog requests.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

defined( 'ABSPATH' ) || exit;

/**
 * Rejects malformed or abusively combinatorial filter queries before WooCommerce lookup SQL or Redis reads run,
 * and canonicalizes equivalent multi-value URLs (sorted slugs, deterministic parameter order) so Nginx FastCGI Cache
 * and WooCommerce query caches can coalesce permutations cleanly.
 */
final class FilterGuard {

	public const MAX_QUERY_STRING_BYTES    = 2048;
	public const MAX_QUERY_PARAMS          = 36;
	public const MAX_FILTER_GROUPS         = 13;
	public const MAX_VALUES_PER_FACET      = 8;
	public const MAX_TOTAL_VALUES          = 20;
	public const MAX_UNKNOWN_FILTER_PARAMS = 3;
	public const MAX_SLUG_LENGTH           = FilterState::MAX_SLUG_LENGTH;
	public const MAX_FILTERED_PAGE         = 50;

	/**
	 * Exact non-attribute filter/pagination keys validated as scalar values.
	 *
	 * @var list<string>
	 */
	private const SCALAR_KEYS = array(
		'product_brand',
		'oferta',
		'stock',
		'moto',
		'pos',
		'kit_medida',
		'kit_trasera',
		'kit_delantera',
		'paged',
		'product-page',
	);

	/**
	 * Whether the current request was rejected as structurally abusive.
	 *
	 * @var bool
	 */
	private static bool $rejected = false;

	/**
	 * Rejection reason code for the current request.
	 *
	 * @var string
	 */
	private static string $rejection_reason = '';

	/**
	 * Fast O(k) check whether $query contains any catalog filter parameter.
	 *
	 * @param array<string,mixed> $query Query array (typically $_GET).
	 */
	public static function has_filter_params( array $query ): bool {
		if ( empty( $query ) ) {
			return false;
		}
		foreach ( array_keys( $query ) as $raw_key ) {
			if ( ! is_string( $raw_key ) ) {
				continue;
			}
			$key = strtolower( $raw_key );
			if ( str_starts_with( $key, 'filter_' ) || str_starts_with( $key, 'query_type_' ) ) {
				return true;
			}
			if ( in_array( $key, array( 'product_brand', 'oferta', 'stock', 'kit_medida', 'kit_trasera', 'kit_delantera', 'moto', 'pos' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validates structural complexity of a raw filter query before executing SQL or cache reads.
	 *
	 * @param array<string,mixed> $query            Raw query parameters.
	 * @param string              $raw_query_string Optional raw QUERY_STRING for byte-length check.
	 * @param int                 $paged            Optional query-var page number (covers pretty /page/N/ URLs).
	 * @return array{valid:bool,reason:string}
	 */
	public static function inspect_raw_query( array $query, string $raw_query_string = '', int $paged = 0 ): array {
		if ( ! self::has_filter_params( $query ) ) {
			return array(
				'valid'  => true,
				'reason' => '',
			);
		}
		if ( $paged > self::MAX_FILTERED_PAGE ) {
			return self::invalid( 'excessive_pagination' );
		}
		if ( strlen( $raw_query_string ) > self::MAX_QUERY_STRING_BYTES ) {
			return self::invalid( 'query_too_long' );
		}
		if ( count( $query ) > self::MAX_QUERY_PARAMS ) {
			return self::invalid( 'too_many_params' );
		}

		$allowed         = array_fill_keys( Config::ATTRIBUTE_SLUGS, true );
		$groups          = 0;
		$total_values    = 0;
		$unknown_filters = 0;

		foreach ( $query as $raw_key => $raw_val ) {
			if ( ! is_string( $raw_key ) ) {
				return self::invalid( 'malformed_param' );
			}
			$key       = strtolower( $raw_key );
			$is_filter = str_starts_with( $key, 'filter_' );
			$is_qtype  = str_starts_with( $key, 'query_type_' );
			$is_brand  = 'product_brand' === $key;
			$is_known  = $is_filter || $is_qtype || in_array( $key, self::SCALAR_KEYS, true );

			if ( ! $is_known ) {
				continue;
			}
			if ( ! is_scalar( $raw_val ) ) {
				return self::invalid( 'malformed_param' );
			}

			$val = (string) wp_unslash( (string) $raw_val );
			if ( 'paged' === $key || 'product-page' === $key ) {
				$page = (int) $val;
				if ( $page > self::MAX_FILTERED_PAGE ) {
					return self::invalid( 'excessive_pagination' );
				}
				continue;
			}

			if ( $is_qtype ) {
				if ( strlen( $val ) > self::MAX_SLUG_LENGTH ) {
					return self::invalid( 'slug_too_long' );
				}
				continue;
			}

			if ( $is_filter ) {
				$attr = substr( $key, 7 );
				if ( ! isset( $allowed[ $attr ] ) ) {
					++$unknown_filters;
					if ( $unknown_filters > self::MAX_UNKNOWN_FILTER_PARAMS ) {
						return self::invalid( 'unknown_filter_param' );
					}
					continue;
				}
			}

			if ( $is_filter || $is_brand ) {
				$trimmed = trim( $val );
				if ( '' === $trimmed ) {
					continue;
				}
				$parts = explode( ',', $trimmed );
				$count = 0;
				foreach ( $parts as $part ) {
					$seg = trim( $part );
					if ( '' === $seg ) {
						continue;
					}
					if ( strlen( $seg ) > self::MAX_SLUG_LENGTH ) {
						return self::invalid( 'slug_too_long' );
					}
					++$count;
				}
				if ( $count > self::MAX_VALUES_PER_FACET ) {
					return self::invalid( 'too_many_values_in_facet' );
				}
				if ( $count > 0 ) {
					++$groups;
					$total_values += $count;
				}
				continue;
			}

			if ( '' !== trim( $val ) ) {
				if ( strlen( trim( $val ) ) > self::MAX_SLUG_LENGTH ) {
					return self::invalid( 'slug_too_long' );
				}
				if ( 'pos' !== $key && 'kit_delantera' !== $key ) {
					++$groups;
				}
				++$total_values;
			}
		}

		if ( $groups > self::MAX_FILTER_GROUPS ) {
			return self::invalid( 'too_many_groups' );
		}
		if ( $total_values > self::MAX_TOTAL_VALUES ) {
			return self::invalid( 'too_many_total_values' );
		}

		return array(
			'valid'  => true,
			'reason' => '',
		);
	}

	/**
	 * Normalizes a $_GET array in place before WooCommerce reads layered-nav parameters:
	 * sorts and deduplicates multi-value lists, drops empty/unknown filter_* and dangling query_type_*.
	 *
	 * @param array<string,mixed> $query Raw $_GET array.
	 * @return array<string,mixed>
	 */
	public static function normalize_get_globals( array $query ): array {
		$allowed = array_fill_keys( Config::ATTRIBUTE_SLUGS, true );
		$out     = array();
		$active  = array();

		// First pass: keep non-filter parameters untouched and normalize filter_{attr} / product_brand.
		foreach ( $query as $raw_key => $raw_val ) {
			if ( ! is_string( $raw_key ) ) {
				continue;
			}
			$key = strtolower( $raw_key );
			if ( str_starts_with( $key, 'query_type_' ) ) {
				continue;
			}
			if ( str_starts_with( $key, 'filter_' ) ) {
				$attr = substr( $key, 7 );
				if ( ! isset( $allowed[ $attr ] ) || ! is_scalar( $raw_val ) ) {
					continue;
				}
				$terms = FilterState::parse_slug_list( (string) wp_unslash( (string) $raw_val ) );
				if ( ! empty( $terms ) ) {
					$out[ 'filter_' . $attr ] = implode( ',', $terms );
					$active[ $attr ]          = true;
				}
				continue;
			}
			if ( 'product_brand' === $key ) {
				if ( ! is_scalar( $raw_val ) ) {
					continue;
				}
				$brands = FilterState::parse_slug_list( (string) wp_unslash( (string) $raw_val ) );
				if ( ! empty( $brands ) ) {
					$out['product_brand'] = implode( ',', $brands );
				}
				continue;
			}
			$out[ $raw_key ] = $raw_val;
		}

		// Second pass: attach normalized query_type_{attr} only for active allowed attributes.
		foreach ( $query as $raw_key => $raw_val ) {
			if ( ! is_string( $raw_key ) ) {
				continue;
			}
			$key = strtolower( $raw_key );
			if ( ! str_starts_with( $key, 'query_type_' ) ) {
				continue;
			}
			$attr = substr( $key, 11 );
			if ( ! isset( $active[ $attr ] ) || ! is_scalar( $raw_val ) ) {
				continue;
			}
			$raw_op                       = strtolower( trim( (string) wp_unslash( (string) $raw_val ) ) );
			$out[ 'query_type_' . $attr ] = 'or' === $raw_op ? 'or' : 'and';
		}

		return $out;
	}

	/**
	 * Builds a canonical relative redirect URL when filter parameters are unnormalized, duplicated, empty,
	 * dangling, unknown, or redundant on a brand archive. Returns null when the URL is already canonical.
	 *
	 * @param string              $request_uri        Current REQUEST_URI.
	 * @param array<string,mixed> $query              Current query array ($_GET).
	 * @param string              $archive_brand_slug Current product_brand archive slug, if any.
	 */
	public static function canonical_redirect_url( string $request_uri, array $query, string $archive_brand_slug = '' ): ?string {
		if ( ! self::has_filter_params( $query ) ) {
			return null;
		}
		// Let Compatibility\Storefront::normalize_position_url() handle legacy ?moto=&filter_posicion= cleanly.
		if ( isset( $query['moto'], $query['filter_posicion'] ) ) {
			return null;
		}
		$raw_query = (string) wp_parse_url( $request_uri, PHP_URL_QUERY );
		$path      = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		if ( '' === $path ) {
			$path = '/';
		}
		if ( ! self::inspect_raw_query( $query, $raw_query )['valid'] ) {
			return null;
		}

		$state          = FilterState::from_query( $query );
		$canonical_args = $state->to_query_args();

		// Drop redundant ?product_brand=<current> on its own /marca/<current>/ archive.
		$clean_archive_brand = sanitize_title( $archive_brand_slug );
		if ( '' !== $clean_archive_brand && array( $clean_archive_brand ) === $state->brands() ) {
			unset( $canonical_args['product_brand'] );
		}

		// Preserve explicit pagination (> 1) that FilterState intentionally strips from facet toggle URLs.
		foreach ( array( 'paged', 'product-page' ) as $page_key ) {
			if ( isset( $query[ $page_key ] ) && is_scalar( $query[ $page_key ] ) ) {
				$page = absint( (string) wp_unslash( (string) $query[ $page_key ] ) );
				if ( $page > 1 ) {
					$canonical_args[ $page_key ] = (string) $page;
				}
			}
		}

		// Preserve exact FilterState::to_query_args() order (with paged/product-page > 1 appended) so internal URL builders never 301.
		// Compare structurally (tolerating both literal "," and "%2C", "/" and "%2F") to guarantee zero redirect loops.
		if ( self::raw_query_matches_canonical( $raw_query, $canonical_args ) ) {
			return null;
		}

		if ( empty( $canonical_args ) ) {
			return $path;
		}

		$parts = array();
		foreach ( $canonical_args as $k => $v ) {
			$search  = 'kit_medida' === $k ? array( '%2C', '%2F', '%2B' ) : array( '%2C', '%2F' );
			$replace = 'kit_medida' === $k ? array( ',', '/', '+' ) : array( ',', '/' );
			$encoded = str_replace( $search, $replace, rawurlencode( $v ) );
			$parts[] = rawurlencode( $k ) . '=' . $encoded;
		}
		return $path . '?' . implode( '&', $parts );
	}

	/**
	 * Checks whether an active attribute/brand filter requests terms that do not exist anywhere in the catalog
	 * snapshot labels (which include out-of-stock published products, so valid out-of-stock terms stay valid).
	 *
	 * @param FilterState                        $state  Parsed normalized filter state.
	 * @param array<string,array<string,string>> $labels Snapshot `labels` map (facet => slug => name).
	 */
	public static function has_impossible_filter_terms( FilterState $state, array $labels ): bool {
		if ( empty( $labels ) ) {
			return false;
		}
		foreach ( $state->attributes() as $attr_slug => $terms ) {
			$known = $labels[ $attr_slug ] ?? null;
			if ( ! is_array( $known ) || empty( $known ) ) {
				return true;
			}
			$matched = 0;
			foreach ( $terms as $term ) {
				if ( isset( $known[ $term ] ) ) {
					++$matched;
				} elseif ( 'and' === $state->operator( $attr_slug ) ) {
					return true;
				}
			}
			if ( 0 === $matched ) {
				return true;
			}
		}
		$brands = $state->brands();
		if ( ! empty( $brands ) ) {
			$known_brands = $labels['product_brand'] ?? null;
			if ( ! is_array( $known_brands ) || empty( $known_brands ) ) {
				return true;
			}
			$matched = 0;
			foreach ( $brands as $brand ) {
				if ( isset( $known_brands[ $brand ] ) ) {
					++$matched;
				}
			}
			if ( 0 === $matched ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Marks the current request as structurally rejected.
	 *
	 * @param string $reason Machine-readable reason code.
	 */
	public static function mark_rejected( string $reason ): void {
		self::$rejected         = true;
		self::$rejection_reason = $reason;
	}

	/**
	 * Whether the current request was rejected by the structural guard.
	 */
	public static function is_rejected(): bool {
		return self::$rejected;
	}

	/**
	 * Machine-readable rejection reason code for the current request.
	 */
	public static function rejection_reason(): string {
		return self::$rejection_reason;
	}

	/**
	 * Resets per-request state (tests and long-running workers).
	 */
	public static function reset(): void {
		self::$rejected         = false;
		self::$rejection_reason = '';
	}

	/**
	 * Compares a raw query string against canonical args without penalizing harmless `%2C` / `%2F` / `%2B` encoding
	 * or trailing commercial/tracking/search/sort/pagination params when filter-owned keys are already in canonical order.
	 *
	 * @param string               $raw_query      Raw query string without leading "?".
	 * @param array<string,string> $canonical_args Canonical key => decoded value map from FilterState::to_query_args().
	 */
	private static function raw_query_matches_canonical( string $raw_query, array $canonical_args ): bool {
		if ( '' === $raw_query ) {
			return empty( $canonical_args );
		}
		$segments = explode( '&', $raw_query );
		if ( count( $segments ) !== count( $canonical_args ) ) {
			return false;
		}
		$seen             = array();
		$raw_filter_order = array();
		foreach ( $segments as $segment ) {
			if ( '' === $segment || ! str_contains( $segment, '=' ) ) {
				return false;
			}
			[ $rk, $rv ] = explode( '=', $segment, 2 );
			$key         = rawurldecode( $rk );
			if ( isset( $seen[ $key ] ) || ! array_key_exists( $key, $canonical_args ) ) {
				return false;
			}
			$seen[ $key ] = true;
			$val          = rawurldecode( str_replace( '+', ' ', $rv ) );
			if ( $val !== $canonical_args[ $key ] ) {
				// Allow literal "+" inside kit_medida when passed raw.
				if ( 'kit_medida' !== $key || rawurldecode( $rv ) !== $canonical_args[ $key ] ) {
					return false;
				}
			}
			if ( self::is_filter_owned_key( $key ) ) {
				$raw_filter_order[] = $key;
			}
		}
		$canon_filter_order = array();
		foreach ( array_keys( $canonical_args ) as $ckey ) {
			if ( self::is_filter_owned_key( $ckey ) ) {
				$canon_filter_order[] = $ckey;
			}
		}
		return $raw_filter_order === $canon_filter_order;
	}

	/**
	 * Whether a query parameter belongs to the faceted filter state (strict canonical order enforced).
	 * Commercial/tracking/search/sort/pagination params are intentionally excluded so trailing tags never trigger a 301.
	 *
	 * @param string $key Decoded query parameter name.
	 */
	private static function is_filter_owned_key( string $key ): bool {
		if ( str_starts_with( $key, 'filter_' ) || str_starts_with( $key, 'query_type_' ) ) {
			return true;
		}
		return in_array( $key, array( 'moto', 'pos', 'product_brand', 'oferta', 'stock', 'kit_medida', 'kit_trasera', 'kit_delantera' ), true );
	}

	/**
	 * Helper building an invalid inspection payload.
	 *
	 * @param string $reason Reason code.
	 * @return array{valid:bool,reason:string}
	 */
	private static function invalid( string $reason ): array {
		return array(
			'valid'  => false,
			'reason' => $reason,
		);
	}
}
