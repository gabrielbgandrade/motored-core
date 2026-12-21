<?php
/**
 * Safe, deterministic catalog URL, title and dimension context for Umami analytics.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Modules\CatalogFilters\Config as CatalogConfig;
use Motored\Core\Modules\CatalogFilters\FilterRenderer;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Modules\Compatibility\Config as CompatConfig;
use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\Seo\Config as SeoConfig;
use Motored\Core\Modules\Seo\SeoContext;

defined( 'ABSPATH' ) || exit;

/**
 * Builds privacy-safe URLs, server-validated titles and structured catalog dimensions without reading raw user input.
 */
final class CatalogContext {

	private const ALLOWED_SORTS = array( 'menu_order', 'popularity', 'rating', 'date', 'price', 'price-desc' );

	/**
	 * Builds the deterministic query string of validated commercial catalog parameters only.
	 *
	 * @param FilterState $state            Parsed catalog filter state.
	 * @param string      $validated_moto   Validated public motorcycle slug (empty if invalid/unknown).
	 * @param string      $archive_brand    Current product_brand archive slug when viewing a brand archive.
	 * @param int         $page             Current 1-based archive page.
	 */
	public static function safe_query( FilterState $state, string $validated_moto, string $archive_brand = '', int $page = 1 ): string {
		$params = array();

		if ( '' !== $validated_moto ) {
			$params['moto'] = $validated_moto;
			if ( in_array( $state->pos(), array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_KIT ), true ) ) {
				$params['pos'] = $state->pos();
			}
		}

		if ( '' !== $state->kit_size() ) {
			$params['kit_medida'] = $state->kit_size();
		}

		foreach ( CatalogConfig::ATTRIBUTE_SLUGS as $attr_slug ) {
			$terms = $state->attribute_terms( $attr_slug );
			if ( ! empty( $terms ) ) {
				sort( $terms, SORT_STRING );
				$params[ 'filter_' . $attr_slug ] = implode( ',', $terms );
			}
		}

		$brands = $state->brands();
		if ( ! empty( $brands ) ) {
			sort( $brands, SORT_STRING );
			if ( '' === $archive_brand || array( $archive_brand ) !== $brands ) {
				$params['product_brand'] = implode( ',', $brands );
			}
		}

		if ( $state->on_sale() ) {
			$params['oferta'] = '1';
		}

		if ( $state->in_stock() ) {
			$params['stock'] = '1';
		}

		$sort = $state->extra()['orderby'] ?? '';
		if ( in_array( $sort, self::ALLOWED_SORTS, true ) ) {
			$params['orderby'] = $sort;
		}

		if ( $page > 1 ) {
			$params['paged'] = (string) $page;
		}

		ksort( $params, SORT_STRING );
		$parts = array();
		foreach ( $params as $key => $value ) {
			if ( '' === $value ) {
				continue;
			}
			$encoded = str_replace( array( '%2F', '%2C' ), array( '/', ',' ), rawurlencode( $value ) );
			$parts[] = rawurlencode( $key ) . '=' . $encoded;
		}

		return implode( '&', $parts );
	}

	/**
	 * Resolves a validated public motorcycle slug, or '' when absent, invalid or Compatibility is disabled.
	 *
	 * @param string $raw_slug Slug from FilterState.
	 */
	public static function validate_moto( string $raw_slug ): string {
		if ( '' === $raw_slug || ! class_exists( CompatConfig::class ) || ! CompatConfig::enabled() ) {
			return '';
		}
		$profile = MatchEngine::bike_profile( $raw_slug );
		return is_array( $profile ) && ! empty( $profile['slug'] ) ? (string) $profile['slug'] : '';
	}

	/**
	 * Scrubs a server-generated page title before exposing it to the analytics bridge.
	 * Rejects control characters, URLs, emails, formula prefixes and phone-like digit sequences while keeping tire sizes (e.g. 150/70-17) and years (2021+).
	 *
	 * @param string $raw Server-generated title string.
	 */
	public static function safe_title( string $raw ): string {
		$decoded = html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' );
		$plain   = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $decoded ) : (string) preg_replace( '/<[^>]*>/', '', $decoded );
		$clean   = trim( (string) preg_replace( '/\s+/u', ' ', $plain ) );
		if ( '' === $clean || strlen( $clean ) > 160 ) {
			return '';
		}
		if ( preg_match( '/[\x00-\x1f\x7f<>@]|:\/\/|^[\p{Z}\s]*[=+\-@]/u', $clean ) ) {
			return '';
		}
		// Block standalone 7+ digit tokens (account IDs, order IDs, unformatted phones) and formatted phone sequences,
		// without matching tire sizes like "150/70-17" or "90/90-21 + 120/80-18".
		if ( preg_match( '/\b\d{7,}\b/', $clean ) || preg_match( '/(?:\+?\d{2,}[\s\-().]+){2,}\d{2,}/', $clean ) ) {
			return '';
		}
		return $clean;
	}

	/**
	 * Returns the server-validated contextual title for the current request.
	 */
	public static function current_title(): string {
		$ctx = class_exists( SeoContext::class ) ? SeoContext::get() : array();
		if ( ! empty( $ctx['title'] ) ) {
			return self::safe_title( (string) $ctx['title'] );
		}
		if ( class_exists( FilterRenderer::class ) && ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) ) ) {
			$subject = FilterRenderer::catalog_subject();
			if ( ! empty( $subject['heading'] ) ) {
				$brand = class_exists( SeoConfig::class ) ? SeoConfig::brand_name() : 'Motored';
				return self::safe_title( $subject['heading'] . ' | ' . $brand );
			}
		}
		if ( function_exists( 'wp_get_document_title' ) ) {
			return self::safe_title( (string) wp_get_document_title() );
		}
		return '';
	}

	/**
	 * Builds structured public catalog dimensions for view_item_list, result_count, compatibility_search and AJAX pageviews.
	 *
	 * @param \WP_Query $query Main catalog/search query.
	 * @return array<string,string|int|bool>
	 */
	public static function from_query( \WP_Query $query ): array {
		$state          = FilterState::from_query();
		$validated_moto = self::validate_moto( $state->moto() );
		$product_search = function_exists( 'is_search' ) && is_search() && ( 'product' === $query->get( 'post_type' ) || 'product_query' === $query->get( 'wc_query' ) );
		$term           = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
		$is_term        = $term instanceof \WP_Term;
		$archive_brand  = $is_term && 'product_brand' === $term->taxonomy ? (string) $term->slug : '';
		$subject        = class_exists( FilterRenderer::class ) ? FilterRenderer::catalog_subject() : array();

		$kit_size  = $state->kit_size();
		$tire_size = ! empty( $subject['kit'] ) ? (string) $subject['kit'] : ( '' !== $kit_size ? FilterState::kit_label( $kit_size ) : (string) ( $subject['size'] ?? '' ) );

		$position = '';
		if ( '' !== $validated_moto && '' !== $state->pos() ) {
			$position = $state->pos();
		} elseif ( '' !== $kit_size ) {
			$position = TireSpecs::POS_KIT;
		} else {
			$pos_terms = $state->attribute_terms( TireSpecs::ATTR_POSITION );
			if ( 1 === count( $pos_terms ) ) {
				$position = TireSpecs::normalize_position( $pos_terms[0] );
			}
		}

		$brands = $state->brands();
		if ( '' !== $archive_brand && ! in_array( $archive_brand, $brands, true ) ) {
			$brands[] = $archive_brand;
		}
		sort( $brands, SORT_STRING );
		$brand_str = implode( ',', $brands );

		$facet_keys = array_keys( $state->attributes() );
		if ( ! empty( $state->brands() ) ) {
			$facet_keys[] = 'product_brand';
		}
		if ( $state->on_sale() ) {
			$facet_keys[] = 'oferta';
		}
		if ( $state->in_stock() ) {
			$facet_keys[] = 'stock';
		}
		if ( '' !== $validated_moto && '' !== $state->pos() ) {
			$facet_keys[] = 'pos';
		}
		if ( '' !== $kit_size ) {
			$facet_keys[] = 'kit_medida';
		}
		sort( $facet_keys, SORT_STRING );
		$facet_keys = array_values( array_unique( $facet_keys ) );

		$unit_size    = (string) ( $subject['size'] ?? '' );
		$catalog_type = match ( true ) {
			'' !== $kit_size || ( '' !== $validated_moto && TireSpecs::POS_KIT === $state->pos() ) => 'kit',
			'' !== $validated_moto => 'moto',
			'' !== $unit_size => 'size',
			$product_search => 'search',
			$is_term && 'product_brand' === $term->taxonomy => 'brand',
			$is_term && 'product_cat' === $term->taxonomy => 'category',
			! empty( $brands ) => 'brand',
			default => 'shop',
		};

		$page = max( 1, (int) $query->get( 'paged' ) );
		if ( 1 === $page && function_exists( 'get_query_var' ) ) {
			$page = max( 1, (int) get_query_var( 'paged' ) );
		}

		$out = array(
			'results_count' => max( 0, (int) $query->found_posts ),
			'list_type'     => $product_search ? 'search' : ( $is_term ? (string) $term->taxonomy : 'shop' ),
			'catalog_type'  => $catalog_type,
			'facets_count'  => count( $facet_keys ),
			'page'          => $page,
		);
		if ( $is_term ) {
			$out['term_id'] = (int) $term->term_id;
		}
		if ( '' !== $tire_size ) {
			$out['tire_size'] = $tire_size;
		}
		if ( '' !== $validated_moto ) {
			$out['moto'] = $validated_moto;
		}
		if ( '' !== $position ) {
			$out['position'] = $position;
		}
		if ( '' !== $brand_str ) {
			$out['brand'] = $brand_str;
		}
		if ( ! empty( $facet_keys ) ) {
			$out['facets'] = implode( ',', $facet_keys );
		}

		return $out;
	}
}
