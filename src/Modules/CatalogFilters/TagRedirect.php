<?php
/**
 * Old riding style tag URLs → the "Uso" attribute filter.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\AttributeInstaller;
use Motored\Core\Modules\Compatibility\TireSpecs;

defined( 'ABSPATH' ) || exit;

/**
 * The riding style used to live in product tags ("Trail / Adventure"…); the catalog now filters by the `pa_uso`
 * attribute (one source for tiles, sidebar, search and Mi Garage). A tag archive (`/etiqueta-producto/adventure/`) or
 * `?product_tag=adventure` on the shop or a category whose tag NAME equals an "Uso" value name (stored or shown, see
 * AttributeInstaller::fixed_term_sets()) answers 302 (temporary, see maybe_redirect()) to the same
 * catalog with `?filter_uso=<slug>&query_type_uso=or`, keeping `moto` / `pos`. Data-driven: no slug list to maintain,
 * and a tag that names no riding style (a future "Novedad") keeps its own page. Costs nothing elsewhere: it only runs
 * on requests that carry a product tag.
 */
final class TagRedirect {

	/**
	 * Hooks the redirect.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 5 );
	}

	/**
	 * Sends a riding style tag request to the attribute filter.
	 */
	public function maybe_redirect(): void {
		$tag_slug = sanitize_title( (string) get_query_var( 'product_tag' ) );
		if ( '' === $tag_slug || is_admin() || ! taxonomy_exists( 'pa_' . TireSpecs::ATTR_USAGE ) ) {
			return;
		}
		$tag = get_term_by( 'slug', $tag_slug, 'product_tag' );
		if ( ! $tag instanceof \WP_Term ) {
			return;
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'pa_' . TireSpecs::ATTR_USAGE,
				'hide_empty' => false,
			)
		);
		$names = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			if ( $term instanceof \WP_Term ) {
				$names[ $term->name ] = $term->slug;
			}
		}
		// The names the store shows ("Trail / Adventure"), whatever the stored term name still says.
		foreach ( AttributeInstaller::fixed_term_sets()[ TireSpecs::ATTR_USAGE ] ?? array() as $slug => $label ) {
			$names[ (string) $label ] = (string) $slug;
		}
		$usage = self::usage_for_tag( $tag->name, $names );
		if ( '' === $usage ) {
			return;
		}

		$cat  = self::category_slug( (string) get_query_var( 'product_cat' ) );
		$base = '' !== $cat ? get_term_link( $cat, 'product_cat' ) : wc_get_page_permalink( 'shop' );
		if ( is_wp_error( $base ) || '' === (string) $base ) {
			return;
		}
		$args = array(
			'filter_' . TireSpecs::ATTR_USAGE     => $usage,
			'query_type_' . TireSpecs::ATTR_USAGE => 'or',
		);
		foreach ( array( 'moto', 'pos' ) as $key ) {
			if ( isset( $_GET[ $key ] ) && is_scalar( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only redirect target.
				$args[ $key ] = sanitize_title( wp_unslash( (string) $_GET[ $key ] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		// 302 while the tag → "Uso" mapping is new: a 301 is cached by browsers and search engines for good, so a
		// mapping corrected later could never be undone for them.
		wp_safe_redirect( add_query_arg( $args, (string) $base ), 302, 'Motored' );
		exit;
	}

	/**
	 * The category slug of the `product_cat` query var: a subcategory arrives as its path ("neumaticos/calle") and a
	 * list as "a,b"; the last path segment of the first item is the category itself.
	 *
	 * @param string $query_var Raw `product_cat` query var.
	 */
	public static function category_slug( string $query_var ): string {
		$first = explode( ',', $query_var )[0];
		$parts = array_values( array_filter( explode( '/', trim( $first, '/' ) ), static fn( string $p ): bool => '' !== $p ) );
		return empty( $parts ) ? '' : sanitize_title( (string) end( $parts ) );
	}

	/**
	 * The "Uso" slug whose name equals the tag name (case, accents and spaces ignored), or ''.
	 *
	 * @param string               $tag_name Tag name, e.g. "Trail / Adventure".
	 * @param array<string,string> $names    Uso term names => slugs.
	 */
	public static function usage_for_tag( string $tag_name, array $names ): string {
		$key = self::fold( $tag_name );
		if ( '' === $key ) {
			return '';
		}
		foreach ( $names as $name => $slug ) {
			if ( self::fold( (string) $name ) === $key ) {
				return (string) $slug;
			}
		}
		return '';
	}

	/**
	 * Lowercase, accent-free, single-spaced text for name comparison.
	 *
	 * @param string $text Text.
	 */
	private static function fold( string $text ): string {
		$text = function_exists( 'remove_accents' ) ? remove_accents( $text ) : $text;
		return trim( (string) preg_replace( '/\s+/', ' ', strtolower( $text ) ) );
	}
}
