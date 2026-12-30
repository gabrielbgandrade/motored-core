<?php
/**
 * Storefront query filter (?oferta=1, ?stock=1) and robots noindex directive for filtered catalog URLs.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\ProductIndexRepository;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Acts ONLY when filter parameters exist in the URL.
 *
 * - Runs FilterGuard on pre_get_posts (priority 5, before WC_Query) to reject abusive combinations,
 *   canonically redirect unsorted/redundant multi-value URLs, normalize $_GET in place, and skip
 *   WooCommerce lookup SQL when active terms do not exist anywhere in the cached catalog snapshot.
 * - WooCommerce natively applies ?filter_{attr}=a,b&query_type_{attr}=or via its lookup table.
 * - WordPress natively applies ?product_brand=a,b via the product_brand taxonomy query var (verified in VERIFY.md).
 * - ?oferta=1 intersects wc_get_product_ids_on_sale() with existing post__in (preserving ?moto=).
 * - ?kit_medida=130/70-17 intersects the kits whose front or rear tire has that size (Compatibility index).
 */
final class QueryFilter {

	/**
	 * Optional callable replacing `exit` in unit tests.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $exit_handler;

	/**
	 * Whether impossible nonexistent terms disabled WooCommerce attribute lookup clauses for this request.
	 *
	 * @var bool
	 */
	private bool $skip_post_clauses = false;

	/**
	 * Constructor.
	 *
	 * @param \Closure|null $exit_handler Optional exit replacement for isolated tests.
	 */
	public function __construct( ?\Closure $exit_handler = null ) {
		$this->exit_handler = $exit_handler;
	}

	/**
	 * Registers storefront query and robots hooks (zero option reads here).
	 */
	public function register(): void {
		add_action( 'pre_get_posts', array( $this, 'guard_and_normalize_query' ), 5 );
		add_action( 'parse_tax_query', array( $this, 'preserve_category_archive_over_brand_filter' ), 20 );
		add_action( 'woocommerce_product_query', array( $this, 'filter_product_query' ), 25 );
		add_filter( 'posts_search', array( $this, 'bypass_native_search_sql' ), 20, 2 );
		add_action( 'template_redirect', array( $this, 'maybe_reject_abusive_request' ), 2 );
		add_action( 'template_redirect', array( $this, 'send_noindex_header' ), 15 );
		add_filter( 'wp_robots', array( $this, 'robots_noindex' ), 20 );
	}

	/**
	 * Hook: pre_get_posts (priority 5, before WC_Query::pre_get_posts at priority 10).
	 * Rejects structurally abusive filter requests, issues safe canonical 301 redirects for equivalent
	 * permutations, normalizes $_GET for WC_Query, and skips lookup SQL for impossible nonexistent terms.
	 *
	 * @param mixed $query WP_Query instance.
	 */
	public function guard_and_normalize_query( $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		if ( ( function_exists( 'is_admin' ) && is_admin() )
			|| ! $query->is_main_query()
			|| ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() )
			|| $query->is_feed()
		) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog GET filter parameters.
		if ( ! FilterGuard::has_filter_params( $_GET ) || ! $this->is_catalog_query( $query ) || ! Config::enabled() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Length check only.
		$raw_qs = isset( $_SERVER['QUERY_STRING'] ) && is_string( $_SERVER['QUERY_STRING'] ) ? $_SERVER['QUERY_STRING'] : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Structural validation of public GET params.
		$inspection = FilterGuard::inspect_raw_query( $_GET, $raw_qs, (int) $query->get( 'paged' ) );
		if ( ! $inspection['valid'] ) {
			FilterGuard::mark_rejected( $inspection['reason'] );
			// Strip filter_* and query_type_* so WC_Query never builds expensive lookup subqueries.
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended
			foreach ( array_keys( $_GET ) as $raw_key ) {
				if ( is_string( $raw_key ) ) {
					$lower = strtolower( $raw_key );
					if ( str_starts_with( $lower, 'filter_' ) || str_starts_with( $lower, 'query_type_' ) ) {
						// phpcs:ignore WordPress.Security.NonceVerification.Recommended
						unset( $_GET[ $raw_key ] );
					}
				}
			}
			$query->set( 'post__in', array( 0 ) );
			$query->set( 'no_found_rows', true );
			$query->set( 'posts_per_page', 1 );
			return;
		}

		$is_ajax_req = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& 'xmlhttprequest' === strtolower( trim( sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) ) );
		$method      = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_key( wp_unslash( (string) $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$is_preview  = $query->is_preview()
			|| ( function_exists( 'is_preview' ) && is_preview() );

		if ( ! $is_ajax_req && in_array( $method, array( 'GET', 'HEAD' ), true ) && ! $is_preview ) {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Parsed and validated inside FilterGuard.
			$uri           = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
			$archive_brand = $this->archive_brand_slug( $query );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog GET filter parameters.
			$canonical = FilterGuard::canonical_redirect_url( $uri, $_GET, $archive_brand );
			if ( null !== $canonical && '' !== $canonical && function_exists( 'wp_safe_redirect' ) ) {
				if ( wp_safe_redirect( $canonical, 301, 'Motored' ) ) {
					$this->finish();
					return;
				}
			}
		}

		// Normalize $_GET in place before WC_Query::get_layered_nav_chosen_attributes() runs.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog GET filter parameters.
		$_GET = FilterGuard::normalize_get_globals( $_GET );

		// If the catalog snapshot is already warm in Redis, short-circuit impossible nonexistent terms
		// without cold-rebuilding the snapshot inside pre_get_posts and without mutating $_GET (keeps UI chips intact).
		if ( Cache::is_persistent() ) {
			$labels = FacetEngine::peek_cached_labels( $query->is_search() );
			if ( ! empty( $labels ) && FilterGuard::has_impossible_filter_terms( FilterState::from_query(), $labels ) ) {
				$this->skip_post_clauses = true;
				add_filter( 'woocommerce_enable_post_clause_filtering', array( $this, 'disable_post_clause_filtering' ), 20, 2 );
				$query->set( 'post__in', array( 0 ) );
				$query->set( 'no_found_rows', true );
			}
		}
	}

	/**
	 * Filter: woocommerce_enable_post_clause_filtering — skips lookup table subqueries when active terms cannot match anything.
	 *
	 * @param mixed $enabled Current flag.
	 * @param mixed $query   WP_Query instance.
	 */
	public function disable_post_clause_filtering( $enabled, $query = null ): bool {
		if ( $this->skip_post_clauses && $query instanceof \WP_Query && $query->is_main_query() ) {
			return false;
		}
		return (bool) $enabled;
	}

	/**
	 * Hook: template_redirect (priority 2) — returns a cacheable 400 Bad Request for rejected abusive filter URLs.
	 */
	public function maybe_reject_abusive_request(): void {
		if ( ! FilterGuard::is_rejected() ) {
			return;
		}
		if ( function_exists( 'status_header' ) ) {
			status_header( 400 );
		}
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Cache-Control: public, max-age=300', true );
			header( 'Content-Type: text/plain; charset=UTF-8', true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text 400 response.
		echo 'Invalid filter combination.';
		$this->finish();
	}

	/**
	 * Hook: template_redirect (priority 15) — emits X-Robots-Tag: noindex, follow on filtered catalog URLs.
	 */
	public function send_noindex_header(): void {
		if ( headers_sent() ) {
			return;
		}
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || 'product_query' !== $wp_query->get( 'wc_query' ) ) {
			return;
		}
		if ( ! FilterState::from_query()->has_catalog_filter() || ! Config::enabled() || ! Config::noindex_filtered() ) {
			return;
		}
		header( 'X-Robots-Tag: noindex, follow', true );
	}

	/**
	 * Hook: parse_tax_query — when a product_cat archive is filtered with ?product_brand=, keeps product_cat as the
	 * queried archive taxonomy (preserving title, base URL, filter scope and clear link) while keeping the
	 * product_brand tax_query clause active for SQL filtering. Real /marca/... archives are untouched.
	 *
	 * @param mixed $query WP_Query instance.
	 */
	public function preserve_category_archive_over_brand_filter( $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		if ( ( function_exists( 'is_admin' ) && is_admin() ) || ! $query->is_main_query() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog GET filter parameter.
		if ( ! isset( $_GET['product_brand'] ) || ! is_scalar( $_GET['product_brand'] ) || '' === trim( (string) wp_unslash( (string) $_GET['product_brand'] ) ) ) {
			return;
		}
		if ( ! isset( $query->tax_query ) || ! is_object( $query->tax_query ) || ! is_array( $query->tax_query->queried_terms ) ) {
			return;
		}
		$queried = $query->tax_query->queried_terms;
		if ( ! isset( $queried['product_cat'], $queried['product_brand'] ) ) {
			return;
		}
		if ( ! Config::enabled() ) {
			return;
		}
		unset( $queried['product_brand'] );
		$query->tax_query->queried_terms = $queried;
		$query->queried_object           = null;
		$query->queried_object_id        = 0;
	}

	/**
	 * Hook: woocommerce_product_query — powers broad ?s= product searches (kits, sizes, specs, SKUs,
	 * descriptions, motorcycles) and intersects ?oferta=1 / ?kit_medida= with existing post__in.
	 *
	 * @param mixed $query WP_Query instance.
	 */
	public function filter_product_query( $query ): void {
		if ( ! $query instanceof \WP_Query ) {
			return;
		}
		if ( ! $query->is_main_query() || FilterGuard::is_rejected() ) {
			return;
		}
		$state      = FilterState::from_query();
		$raw_search = $query->is_search() ? trim( (string) $query->get( 's' ) ) : '';
		$has_search = strlen( $raw_search ) >= 2;
		if ( ! $has_search && ! $state->on_sale() && ! $state->in_stock() && '' === $state->kit_size() && '' === $state->kit_rear() ) {
			return;
		}
		if ( ! Config::enabled() ) {
			return;
		}

		if ( $has_search ) {
			$matched = ProductSearch::search( $raw_search, Config::grid_hides_out_of_stock(), 200 );
			// Relevance order wins over an earlier ?moto= best-fit order: the shopper typed what they want.
			self::intersect_post_in( $query, $matched, true );
			$query->set( 'motored_smart_search', true );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog sort parameter, read only.
			$chosen_sort = isset( $_GET['orderby'] ) && is_string( $_GET['orderby'] ) && '' !== $_GET['orderby'];
			if ( ! $chosen_sort && ! empty( $matched ) ) {
				$query->set( 'orderby', 'post__in' );
			}
		}

		if ( $state->on_sale() ) {
			self::intersect_post_in( $query, array_keys( FacetEngine::on_sale_id_map() ) );
		}
		if ( $state->in_stock() ) {
			// ?stock=1: same source as the facet snapshot (`_stock_status`, a missing value counts as in stock), so the
			// grid and the sidebar counts always agree.
			$meta_query   = (array) $query->get( 'meta_query' );
			$meta_query[] = array(
				'relation' => 'OR',
				array(
					'key'     => '_stock_status',
					'value'   => 'outofstock',
					'compare' => '!=',
				),
				array(
					'key'     => '_stock_status',
					'compare' => 'NOT EXISTS',
				),
			);
			$query->set( 'meta_query', $meta_query );
		}
		if ( '' !== $state->kit_size() ) {
			self::intersect_post_in( $query, array_keys( ProductIndexRepository::kit_ids_with_size( $state->kit_size() ) ) );
		}
		if ( '' !== $state->kit_rear() ) {
			self::intersect_post_in( $query, array_keys( ProductIndexRepository::kit_ids_by_position( $state->kit_rear(), $state->kit_front() ) ) );
		}
	}

	/**
	 * Hook: posts_search — clears WordPress' rigid title/content LIKE clause for queries already resolved by ProductSearch,
	 * keeping is_search() and get_search_query() intact for theme headings, breadcrumbs and sidebar filters.
	 *
	 * @param mixed $search SQL search clause.
	 * @param mixed $query  WP_Query instance.
	 * @return string
	 */
	public function bypass_native_search_sql( $search, $query ): string {
		if ( $query instanceof \WP_Query && true === $query->get( 'motored_smart_search' ) ) {
			return '';
		}
		return is_string( $search ) ? $search : '';
	}

	/**
	 * Narrows the query to the given IDs, keeping any restriction already set (e.g. ?moto=).
	 *
	 * @param \WP_Query      $query     Query.
	 * @param array<int,int> $ids       Allowed product IDs.
	 * @param bool           $ids_order Keep the order of $ids (search relevance) instead of the existing one.
	 */
	private static function intersect_post_in( \WP_Query $query, array $ids, bool $ids_order = false ): void {
		$existing = $query->get( 'post__in' );
		if ( is_array( $existing ) && $existing ) {
			$existing = array_map( 'intval', $existing );
			$merged   = $ids_order ? array_values( array_intersect( $ids, $existing ) ) : array_values( array_intersect( $existing, $ids ) );
		} else {
			$merged = $ids;
		}
		$query->set( 'post__in', empty( $merged ) ? array( 0 ) : $merged );
	}

	/**
	 * Hook: wp_robots — emits `noindex, follow` on filtered catalog URLs when enabled.
	 *
	 * @param mixed $robots Robots directives.
	 * @return array<string,mixed>
	 */
	public function robots_noindex( $robots ): array {
		$robots = is_array( $robots ) ? $robots : array();
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || 'product_query' !== $wp_query->get( 'wc_query' ) ) {
			return $robots;
		}
		$state = FilterState::from_query();
		if ( ! $state->has_catalog_filter() ) {
			return $robots;
		}
		if ( ! Config::enabled() || ! Config::noindex_filtered() ) {
			return $robots;
		}
		$robots['noindex'] = true;
		return $robots;
	}

	/**
	 * Whether $query targets the shop archive, a product taxonomy archive or a product search.
	 *
	 * @param \WP_Query $query Query instance.
	 */
	private function is_catalog_query( \WP_Query $query ): bool {
		if ( $query->is_post_type_archive( 'product' ) ) {
			return true;
		}
		if ( $query->is_tax( array( 'product_cat', 'product_brand', 'product_tag' ) ) ) {
			return true;
		}
		if ( $query->is_search() && 'product' === $query->get( 'post_type' ) ) {
			return true;
		}
		if ( function_exists( 'wc_get_page_id' ) ) {
			$shop_id = (int) wc_get_page_id( 'shop' );
			if ( $shop_id > 0 && (int) $query->get( 'page_id' ) === $shop_id ) {
				return true;
			}
		}
		return 'product_query' === $query->get( 'wc_query' );
	}

	/**
	 * Current product_brand archive slug when on a real brand archive (not a category filtered by ?product_brand=).
	 *
	 * @param \WP_Query $query Query instance.
	 */
	private function archive_brand_slug( \WP_Query $query ): string {
		if ( ! $query->is_tax( 'product_brand' ) ) {
			return '';
		}
		if ( $query->is_tax( 'product_cat' ) ) {
			return '';
		}
		$slug = (string) $query->get( 'product_brand' );
		if ( '' !== $slug && ! str_contains( $slug, ',' ) ) {
			return sanitize_title( $slug );
		}
		$term = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
		if ( $term instanceof \WP_Term && 'product_brand' === $term->taxonomy ) {
			return (string) $term->slug;
		}
		return '';
	}

	/**
	 * Terminates the request after sending a redirect or 400 rejection (injectable in unit tests).
	 */
	private function finish(): void {
		if ( null !== $this->exit_handler ) {
			( $this->exit_handler )();
			return;
		}
		exit;
	}
}
