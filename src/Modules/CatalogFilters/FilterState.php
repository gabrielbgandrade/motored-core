<?php
/**
 * Pure parser and native WooCommerce URL builder for active catalog filters.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\SizeParser;
use Motored\Core\Modules\Compatibility\TireSpecs;

defined( 'ABSPATH' ) || exit;

/**
 * Reads whitelisted query parameters, keeps every term slug strictly as a string (never int),
 * removes `paged` on filter mutations and preserves unrelated query parameters.
 */
final class FilterState {

	public const MAX_SLUG_LENGTH        = 64;
	public const MAX_EXTRA_PARAMS       = 16;
	public const MAX_EXTRA_VALUE_LENGTH = 200;

	/**
	 * Active attribute slugs keyed by unprefixed attribute slug (e.g. 'ancho' => ['120', '4-10']).
	 *
	 * @var array<string,list<string>>
	 */
	private array $attributes;

	/**
	 * Active product_brand term slugs.
	 *
	 * @var list<string>
	 */
	private array $brands;

	/**
	 * Active motorcycle version slug (?moto=).
	 *
	 * @var string
	 */
	private string $moto;

	/**
	 * Active motorcycle position filter (?pos=front|rear|kit).
	 *
	 * @var string
	 */
	private string $pos;

	/**
	 * Whether ?oferta=1 is active.
	 *
	 * @var bool
	 */
	private bool $on_sale;

	/**
	 * Unknown/unrelated query parameters to preserve across filter toggles (excluding `paged`).
	 *
	 * @var array<string,string>
	 */
	private array $extra;

	/**
	 * Constructor.
	 *
	 * @param array<string,list<string>> $attributes Active pa_* attribute slugs.
	 * @param array<int,string>          $brands     Active product_brand slugs.
	 * @param string                     $moto       Active ?moto= slug.
	 * @param string                     $pos        Active ?pos= key.
	 * @param bool                       $on_sale    Whether ?oferta=1 is set.
	 * @param array<string,string>       $extra      Unrelated scalar query params to preserve.
	 * @param array<string,string>       $operators  Native WooCommerce attribute operators.
	 * @param string                     $kit_size   Canonical size of the "kits with this size" view (?kit_medida=).
	 * @param bool                       $in_stock   Whether ?stock=1 (only products in stock) is set.
	 * @param string                     $kit_rear   Canonical rear tire size for directional kit filtering (?kit_trasera=).
	 * @param string                     $kit_front  Canonical front tire size for directional kit filtering (?kit_delantera=).
	 */
	public function __construct(
		array $attributes = array(),
		array $brands = array(),
		string $moto = '',
		string $pos = '',
		bool $on_sale = false,
		array $extra = array(),
		private array $operators = array(),
		private string $kit_size = '',
		private bool $in_stock = false,
		private string $kit_rear = '',
		private string $kit_front = ''
	) {
		$norm_attrs = array();
		$norm_ops   = array();
		foreach ( Config::ATTRIBUTE_SLUGS as $attr_slug ) {
			if ( empty( $attributes[ $attr_slug ] ) || ! is_array( $attributes[ $attr_slug ] ) ) {
				continue;
			}
			$list = self::normalize_list( $attributes[ $attr_slug ] );
			if ( ! empty( $list ) ) {
				$norm_attrs[ $attr_slug ] = $list;
				$norm_ops[ $attr_slug ]   = 'or' === ( $operators[ $attr_slug ] ?? '' ) ? 'or' : 'and';
			}
		}
		$this->attributes = $norm_attrs;
		$this->operators  = $norm_ops;
		$this->brands     = self::normalize_list( $brands );
		$this->moto       = $moto;
		$this->pos        = $pos;
		$this->on_sale    = $on_sale;
		ksort( $extra, SORT_STRING );
		$this->extra = $extra;
		if ( '' === $this->kit_rear ) {
			$this->kit_front = '';
		}
	}

	/**
	 * Builds a FilterState from the current HTTP query string (or an injected array for tests).
	 *
	 * @param array<string,mixed>|null $query Query parameters (defaults to $_GET).
	 */
	public static function from_query( ?array $query = null ): self {
		if ( null === $query ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public catalog GET filter parameters.
			$query = $_GET;
		}

		$known_keys = array( 'product_brand', 'oferta', 'stock', 'moto', 'pos', 'paged', 'product-page', 'kit_medida', 'kit_trasera', 'kit_delantera' );
		$attrs      = array();
		$operators  = array();

		foreach ( Config::ATTRIBUTE_SLUGS as $attr_slug ) {
			$fk           = 'filter_' . $attr_slug;
			$qk           = 'query_type_' . $attr_slug;
			$known_keys[] = $fk;
			$known_keys[] = $qk;

			if ( isset( $query[ $fk ] ) && is_scalar( $query[ $fk ] ) ) {
				$terms = self::parse_slug_list( (string) wp_unslash( (string) $query[ $fk ] ) );
				if ( ! empty( $terms ) ) {
					$attrs[ $attr_slug ]     = $terms;
					$raw_op                  = isset( $query[ $qk ] ) && is_scalar( $query[ $qk ] ) ? strtolower( trim( (string) wp_unslash( (string) $query[ $qk ] ) ) ) : '';
					$operators[ $attr_slug ] = 'or' === $raw_op ? 'or' : 'and';
				}
			}
		}

		$brands = array();
		if ( isset( $query['product_brand'] ) && is_scalar( $query['product_brand'] ) ) {
			$brands = self::parse_slug_list( (string) wp_unslash( (string) $query['product_brand'] ) );
		}

		$moto = '';
		if ( isset( $query['moto'] ) && is_scalar( $query['moto'] ) ) {
			$moto = sanitize_title( (string) wp_unslash( (string) $query['moto'] ) );
		}

		$pos = '';
		if ( isset( $query['pos'] ) && is_scalar( $query['pos'] ) ) {
			$raw_pos = sanitize_key( (string) wp_unslash( (string) $query['pos'] ) );
			if ( in_array( $raw_pos, array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_KIT ), true ) ) {
				$pos = $raw_pos;
			}
		}

		$kit_size = '';
		if ( isset( $query['kit_medida'] ) && is_scalar( $query['kit_medida'] ) ) {
			$kit_size = self::canonical_kit( sanitize_text_field( (string) wp_unslash( (string) $query['kit_medida'] ) ) );
		}

		$kit_rear = '';
		if ( isset( $query['kit_trasera'] ) && is_scalar( $query['kit_trasera'] ) ) {
			$parsed_rear = SizeParser::canonical( sanitize_text_field( (string) wp_unslash( (string) $query['kit_trasera'] ) ) );
			$kit_rear    = null !== $parsed_rear ? $parsed_rear : '';
		}

		$kit_front = '';
		if ( '' !== $kit_rear && isset( $query['kit_delantera'] ) && is_scalar( $query['kit_delantera'] ) ) {
			$parsed_front = SizeParser::canonical( sanitize_text_field( (string) wp_unslash( (string) $query['kit_delantera'] ) ) );
			$kit_front    = null !== $parsed_front ? $parsed_front : '';
		}

		$on_sale = isset( $query['oferta'] ) && is_scalar( $query['oferta'] )
			&& in_array( strtolower( trim( (string) wp_unslash( (string) $query['oferta'] ) ) ), array( '1', 'true', 'yes' ), true );

		$in_stock = isset( $query['stock'] ) && is_scalar( $query['stock'] )
			&& in_array( strtolower( trim( (string) wp_unslash( (string) $query['stock'] ) ) ), array( '1', 'true', 'yes', 'instock' ), true );

		$extra = array();
		foreach ( $query as $k => $v ) {
			$key = sanitize_key( (string) $k );
			if ( '' === $key || strlen( $key ) > self::MAX_SLUG_LENGTH || in_array( $key, $known_keys, true ) || ! is_scalar( $v ) ) {
				continue;
			}
			// Never preserve unknown filter_* or query_type_* params in generated facet links.
			if ( str_starts_with( $key, 'filter_' ) || str_starts_with( $key, 'query_type_' ) ) {
				continue;
			}
			$val = sanitize_text_field( (string) wp_unslash( (string) $v ) );
			if ( '' !== $val && strlen( $val ) <= self::MAX_EXTRA_VALUE_LENGTH ) {
				$extra[ $key ] = $val;
				if ( count( $extra ) >= self::MAX_EXTRA_PARAMS ) {
					break;
				}
			}
		}
		ksort( $extra, SORT_STRING );

		return new self( $attrs, $brands, $moto, $pos, $on_sale, $extra, $operators, $kit_size, $in_stock, $kit_rear, $kit_front );
	}

	/**
	 * Parses a comma-separated list of term slugs, preserving numeric strings as strings,
	 * deduplicating and sorting canonically with SORT_STRING.
	 *
	 * @param string $raw Raw query value.
	 * @return list<string>
	 */
	public static function parse_slug_list( string $raw ): array {
		$parts = explode( ',', $raw );
		$out   = array();
		$seen  = array();
		foreach ( $parts as $part ) {
			$slug = self::sanitize_term_slug( $part );
			if ( '' !== $slug && strlen( $slug ) <= self::MAX_SLUG_LENGTH && ! isset( $seen[ $slug ] ) ) {
				$seen[ $slug ] = true;
				$out[]         = $slug;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Sanitizes a single attribute/brand term slug while keeping strings like "4-10" or "120" strictly string.
	 *
	 * @param string $raw Raw slug.
	 */
	public static function sanitize_term_slug( string $raw ): string {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			return '';
		}
		return (string) sanitize_title( str_replace( '.', '-', $trimmed ) );
	}

	/**
	 * Returns all active attribute filters.
	 *
	 * @return array<string,list<string>>
	 */
	public function attributes(): array {
		return $this->attributes;
	}

	/**
	 * Returns active term slugs for one attribute.
	 *
	 * @param string $attr_slug Unprefixed attribute slug.
	 * @return list<string>
	 */
	public function attribute_terms( string $attr_slug ): array {
		return $this->attributes[ $attr_slug ] ?? array();
	}

	/**
	 * Returns active product_brand slugs.
	 *
	 * @return list<string>
	 */
	public function brands(): array {
		return $this->brands;
	}

	/**
	 * Returns active motorcycle slug (?moto=).
	 */
	public function moto(): string {
		return $this->moto;
	}

	/**
	 * Returns active motorcycle position (?pos=).
	 */
	public function pos(): string {
		return $this->pos;
	}

	/**
	 * Canonical size of the "kits with this size" view (?kit_medida=130/70-17), or the exact pair of a kit
	 * ("120/80-18+90/90-21", sizes in natural order), or ''.
	 */
	public function kit_size(): string {
		return $this->kit_size;
	}

	/**
	 * Canonical rear tire size for directional kit filtering (?kit_trasera=160/60-17), or ''.
	 */
	public function kit_rear(): string {
		return $this->kit_rear;
	}

	/**
	 * Canonical front tire size for directional kit filtering (?kit_delantera=120/70-17), or ''.
	 * Always '' when kit_rear() is empty.
	 */
	public function kit_front(): string {
		return $this->kit_front;
	}

	/**
	 * Whether the shopper explicitly restricted the catalog to kits.
	 */
	public function is_kit_context(): bool {
		$positions = $this->attribute_terms( TireSpecs::ATTR_POSITION );
		return '' !== $this->kit_size || '' !== $this->kit_rear || ( '' !== $this->moto && TireSpecs::POS_KIT === $this->pos )
			|| ( 1 === count( $positions ) && TireSpecs::POS_KIT === TireSpecs::normalize_position( $positions[0] ) );
	}

	/**
	 * Canonical ?kit_medida= value: one size ("130/70-17") or an exact front + rear pair ("120/80-18+90/90-21").
	 *
	 * The pair accepts "+", "," or spaces between the sizes (a raw "+" in a URL arrives as a space) and is stored in
	 * natural order, so "90/90-21 + 120/80-18" and "120/80-18 + 90/90-21" are the same view. '' when invalid.
	 *
	 * @param string $raw Raw value.
	 */
	public static function canonical_kit( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return '';
		}
		// An explicit "+" or "," always means a pair: both halves must read, or the view is empty (never "any kit
		// with the first size"). Without one, two full sizes split by spaces are a pair, anything else one size.
		$explicit = (bool) preg_match( '/[+,]/', $raw );
		$parts    = preg_split( $explicit ? '/\s*[+,]\s*/' : '/\s+/', $raw, -1, PREG_SPLIT_NO_EMPTY );
		$sizes    = array();
		foreach ( is_array( $parts ) && 2 === count( $parts ) ? $parts : array() as $part ) {
			$canon = SizeParser::canonical( $part );
			if ( null === $canon ) {
				$sizes = array();
				break;
			}
			$sizes[] = $canon;
		}
		if ( 2 === count( $sizes ) ) {
			usort( $sizes, 'strnatcmp' );
			return implode( '+', $sizes );
		}
		if ( $explicit ) {
			return '';
		}
		$single = SizeParser::canonical( $raw );
		return null !== $single ? $single : '';
	}

	/**
	 * Readable ?kit_medida= value for chips and headings: "120/80-18 + 90/90-21".
	 *
	 * @param string $kit Canonical value from canonical_kit().
	 */
	public static function kit_label( string $kit ): string {
		return str_replace( '+', ' + ', $kit );
	}

	/**
	 * Whether ?oferta=1 is active.
	 */
	public function on_sale(): bool {
		return $this->on_sale;
	}

	/**
	 * Whether ?stock=1 (only products in stock) is active.
	 */
	public function in_stock(): bool {
		return $this->in_stock;
	}

	/**
	 * Preserved unrelated query parameters.
	 *
	 * @return array<string,string>
	 */
	public function extra(): array {
		return $this->extra;
	}

	/**
	 * Whether any filter controlled by CatalogFilters or Compatibility is active.
	 */
	public function has_any_filter(): bool {
		return ! empty( $this->attributes )
			|| ! empty( $this->brands )
			|| $this->on_sale
			|| $this->in_stock
			|| '' !== $this->kit_size
			|| '' !== $this->kit_rear
			|| '' !== $this->kit_front
			|| '' !== $this->moto;
	}

	/**
	 * Whether any CatalogFilters-specific filter (attributes, brand, sale) is active.
	 */
	public function has_catalog_filter(): bool {
		return ! empty( $this->attributes )
			|| ! empty( $this->brands )
			|| $this->on_sale
			|| $this->in_stock
			|| '' !== $this->kit_size
			|| '' !== $this->kit_rear
			|| '' !== $this->kit_front;
	}

	/**
	 * Number of active filter facets/groups across attributes, brand, sale, stock, kit sizes and motorcycle.
	 */
	public function filter_group_count(): int {
		$count = count( $this->attributes );
		if ( ! empty( $this->brands ) ) {
			++$count;
		}
		if ( $this->on_sale ) {
			++$count;
		}
		if ( $this->in_stock ) {
			++$count;
		}
		if ( '' !== $this->kit_size ) {
			++$count;
		}
		if ( '' !== $this->kit_rear ) {
			++$count;
		}
		if ( '' !== $this->moto ) {
			++$count;
		}
		return $count;
	}

	/**
	 * Total number of selected values across all active facets.
	 */
	public function total_value_count(): int {
		$total = count( $this->brands );
		foreach ( $this->attributes as $terms ) {
			$total += count( $terms );
		}
		if ( $this->on_sale ) {
			++$total;
		}
		if ( $this->in_stock ) {
			++$total;
		}
		if ( '' !== $this->kit_size ) {
			++$total;
		}
		if ( '' !== $this->kit_rear ) {
			++$total;
			if ( '' !== $this->kit_front ) {
				++$total;
			}
		}
		if ( '' !== $this->moto ) {
			++$total;
			if ( '' !== $this->pos ) {
				++$total;
			}
		}
		return $total;
	}

	/**
	 * Largest number of selected values inside any single attribute or product_brand facet.
	 */
	public function max_values_in_any_facet(): int {
		$max = count( $this->brands );
		foreach ( $this->attributes as $terms ) {
			$n = count( $terms );
			if ( $n > $max ) {
				$max = $n;
			}
		}
		return $max;
	}

	/**
	 * Deterministic cache key representing this normalized filter state combined with archive context.
	 * Semantically equivalent queries (e.g. filter_ancho=140,120 vs 120,140) yield identical keys.
	 *
	 * @param array<string,mixed> $context Optional archive context (cat_slugs, brand_slugs, paged, orderby, only_in_stock).
	 */
	public function canonical_key( array $context = array() ): string {
		$cat_slugs   = array_values( array_unique( array_map( 'strval', (array) ( $context['cat_slugs'] ?? array() ) ) ) );
		$brand_slugs = array_values( array_unique( array_map( 'strval', (array) ( $context['brand_slugs'] ?? array() ) ) ) );
		sort( $cat_slugs, SORT_STRING );
		sort( $brand_slugs, SORT_STRING );

		$args = $this->to_query_args();
		// Exclude unrelated marketing parameters from equivalence keys.
		foreach ( array_keys( $this->extra ) as $extra_key ) {
			if ( ! in_array( $extra_key, array( 'orderby', 's', 'post_type' ), true ) ) {
				unset( $args[ $extra_key ] );
			}
		}

		$payload = array(
			'cats'   => $cat_slugs,
			'brands' => $brand_slugs,
			'paged'  => max( 1, (int) ( $context['paged'] ?? 1 ) ),
			'order'  => isset( $context['orderby'] ) ? (string) $context['orderby'] : ( $this->extra['orderby'] ?? '' ),
			'stock'  => ! empty( $context['only_in_stock'] ) ? 1 : 0,
			'args'   => $args,
		);
		return md5( (string) wp_json_encode( $payload ) );
	}

	/**
	 * Checks if a specific facet value is currently active.
	 *
	 * @param string $facet Facet key (attribute slug, 'product_brand', 'oferta', 'stock', 'kit_medida', 'moto' or 'pos').
	 * @param string $slug  Term slug (ignored for 'oferta' / 'stock' / 'moto').
	 */
	public function is_active( string $facet, string $slug = '' ): bool {
		if ( 'oferta' === $facet ) {
			return $this->on_sale;
		}
		if ( 'stock' === $facet ) {
			return $this->in_stock;
		}
		if ( 'moto' === $facet ) {
			return '' !== $this->moto;
		}
		if ( 'pos' === $facet ) {
			return '' !== $this->moto && '' !== $this->pos && $slug === $this->pos;
		}
		if ( 'kit_medida' === $facet ) {
			return '' !== $this->kit_size && $slug === $this->kit_size;
		}
		if ( 'kit_trasera' === $facet ) {
			return '' !== $this->kit_rear && ( '' === $slug || $slug === $this->kit_rear );
		}
		if ( 'kit_delantera' === $facet ) {
			return '' !== $this->kit_front && ( '' === $slug || $slug === $this->kit_front );
		}
		if ( 'product_brand' === $facet ) {
			return in_array( $slug, $this->brands, true );
		}
		return in_array( $slug, $this->attributes[ $facet ] ?? array(), true );
	}

	/**
	 * Returns a new FilterState with a single facet option toggled (OR within group).
	 *
	 * @param string $facet Facet key (attribute slug, 'product_brand', 'oferta', 'stock', 'kit_medida', 'moto' or 'pos').
	 * @param string $slug  Term slug.
	 */
	public function with_toggled( string $facet, string $slug = '' ): self {
		$attrs     = $this->attributes;
		$brands    = $this->brands;
		$moto      = $this->moto;
		$pos       = $this->pos;
		$on_sale   = $this->on_sale;
		$stock     = $this->in_stock;
		$kit       = $this->kit_size;
		$kit_rear  = $this->kit_rear;
		$kit_front = $this->kit_front;

		if ( 'oferta' === $facet ) {
			$on_sale = ! $on_sale;
		} elseif ( 'stock' === $facet ) {
			$stock = ! $stock;
		} elseif ( 'kit_medida' === $facet ) {
			$clean = self::canonical_kit( $slug );
			$kit   = $clean === $kit ? '' : $clean;
		} elseif ( 'kit_trasera' === $facet ) {
			$parsed = '' !== trim( $slug ) ? SizeParser::canonical( $slug ) : null;
			$clean  = null !== $parsed ? $parsed : '';
			if ( '' === $clean || $clean === $kit_rear ) {
				$kit_rear  = '';
				$kit_front = '';
			} else {
				$kit_rear  = $clean;
				$kit_front = '';
			}
		} elseif ( 'kit_delantera' === $facet ) {
			if ( '' !== $kit_rear ) {
				$parsed    = '' !== trim( $slug ) ? SizeParser::canonical( $slug ) : null;
				$clean     = null !== $parsed ? $parsed : '';
				$kit_front = ( '' === $clean || $clean === $kit_front ) ? '' : $clean;
			} else {
				$kit_front = '';
			}
		} elseif ( 'moto' === $facet ) {
			$moto = '';
			$pos  = '';
		} elseif ( 'pos' === $facet && '' !== $moto && in_array( $slug, array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_KIT ), true ) ) {
			$pos = $pos === $slug ? '' : $slug;
			unset( $attrs[ TireSpecs::ATTR_POSITION ] );
		} elseif ( 'product_brand' === $facet ) {
			$clean  = self::sanitize_term_slug( $slug );
			$brands = self::toggle_in_list( $brands, $clean );
		} elseif ( in_array( $facet, Config::ATTRIBUTE_SLUGS, true ) ) {
			$clean   = self::sanitize_term_slug( $slug );
			$updated = self::toggle_in_list( $attrs[ $facet ] ?? array(), $clean );
			if ( empty( $updated ) ) {
				unset( $attrs[ $facet ] );
			} else {
				$attrs[ $facet ] = $updated;
			}
		}

		return new self( $attrs, $brands, $moto, $pos, $on_sale, $this->extra, $this->operators, $kit, $stock, $kit_rear, $kit_front );
	}

	/**
	 * Returns a new FilterState with directional kit sizes set (clearing rear also clears front).
	 *
	 * @param string $rear  Canonical or raw rear tire size ('' to clear both).
	 * @param string $front Canonical or raw front tire size ('' to clear front only).
	 */
	public function with_kit_sizes( string $rear, string $front = '' ): self {
		$parsed_rear = '' !== trim( $rear ) ? SizeParser::canonical( $rear ) : null;
		$clean_rear  = null !== $parsed_rear ? $parsed_rear : '';
		$clean_front = '';
		if ( '' !== $clean_rear && '' !== trim( $front ) ) {
			$parsed_front = SizeParser::canonical( $front );
			$clean_front  = null !== $parsed_front ? $parsed_front : '';
		}
		return new self(
			$this->attributes,
			$this->brands,
			$this->moto,
			$this->pos,
			$this->on_sale,
			$this->extra,
			$this->operators,
			$this->kit_size,
			$this->in_stock,
			$clean_rear,
			$clean_front
		);
	}

	/**
	 * The "kits with this size" view: unit-tire facets (width, profile, rim, load, speed) never match kits, so they
	 * are dropped; everything else (brand, sale, motorcycle) is kept.
	 *
	 * @param string $canonical Canonical size.
	 */
	public function kits_view( string $canonical ): self {
		$attrs = $this->attributes;
		foreach ( Config::UNIT_ONLY_ATTRIBUTES as $unit_attr ) {
			unset( $attrs[ $unit_attr ] );
		}
		unset( $attrs[ TireSpecs::ATTR_POSITION ] );
		$pos = $this->pos;
		if ( '' !== $this->moto ) {
			$pos = TireSpecs::POS_KIT;
		}
		$extra = $this->extra;
		unset( $extra['s'], $extra['post_type'] );
		return new self( $attrs, $this->brands, $this->moto, $pos, $this->on_sale, $extra, $this->operators, (string) SizeParser::canonical( $canonical ), $this->in_stock );
	}

	/**
	 * Returns a new FilterState with all CatalogFilters + Compatibility filters cleared (preserving extra params).
	 */
	public function cleared(): self {
		return new self( array(), array(), '', '', false, $this->extra );
	}

	/**
	 * Whether any secondary filter is active outside the primary search context (moto, kit size, and optionally a complete tire size).
	 *
	 * @param bool $preserve_size Whether a complete width/profile/rim size counts as primary context.
	 */
	public function has_secondary_filters( bool $preserve_size = false ): bool {
		if ( ! empty( $this->brands ) || $this->on_sale || $this->in_stock || '' !== $this->kit_rear || ( '' !== $this->moto && '' !== $this->pos ) ) {
			return true;
		}
		$size_keys = $preserve_size ? array( TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE, TireSpecs::ATTR_RIM ) : array();
		foreach ( $this->attributes as $slug => $terms ) {
			if ( ! empty( $terms ) && ! in_array( $slug, $size_keys, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Returns a new FilterState with secondary filters cleared while preserving primary context (moto, kit_medida, extra, and optionally size).
	 *
	 * @param bool $preserve_size Whether to preserve width/profile/rim attributes and their operators.
	 */
	public function cleared_secondary( bool $preserve_size = false ): self {
		$attrs = array();
		$ops   = array();
		if ( $preserve_size ) {
			foreach ( array( TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE, TireSpecs::ATTR_RIM ) as $slug ) {
				if ( ! empty( $this->attributes[ $slug ] ) ) {
					$attrs[ $slug ] = $this->attributes[ $slug ];
					if ( isset( $this->operators[ $slug ] ) ) {
						$ops[ $slug ] = $this->operators[ $slug ];
					}
				}
			}
		}
		return new self( $attrs, array(), $this->moto, '', false, $this->extra, $ops, $this->kit_size, false );
	}

	/**
	 * Convenience helper: URL with secondary filters cleared while preserving primary context.
	 *
	 * @param string $base_url      Base URL.
	 * @param bool   $preserve_size Whether to preserve width/profile/rim attributes.
	 */
	public function clear_secondary_url( string $base_url, bool $preserve_size = false ): string {
		return $this->cleared_secondary( $preserve_size )->build_url( $base_url );
	}

	/**
	 * Builds the query parameter map for this state in canonical order (native Woo format, no `paged`).
	 *
	 * @return array<string,string>
	 */
	public function to_query_args(): array {
		$args = $this->extra;
		ksort( $args, SORT_STRING );

		if ( '' !== $this->moto ) {
			$args['moto'] = $this->moto;
			if ( '' !== $this->pos ) {
				$args['pos'] = $this->pos;
			}
		}

		foreach ( Config::ATTRIBUTE_SLUGS as $attr_slug ) {
			if ( ! empty( $this->attributes[ $attr_slug ] ) ) {
				$args[ 'filter_' . $attr_slug ]     = implode( ',', $this->attributes[ $attr_slug ] );
				$args[ 'query_type_' . $attr_slug ] = $this->operator( $attr_slug );
			}
		}

		if ( ! empty( $this->brands ) ) {
			$args['product_brand'] = implode( ',', $this->brands );
		}

		if ( $this->on_sale ) {
			$args['oferta'] = '1';
		}

		if ( $this->in_stock ) {
			$args['stock'] = '1';
		}

		if ( '' !== $this->kit_size ) {
			$args['kit_medida'] = $this->kit_size;
		}

		if ( '' !== $this->kit_rear ) {
			$args['kit_trasera'] = $this->kit_rear;
			if ( '' !== $this->kit_front ) {
				$args['kit_delantera'] = $this->kit_front;
			}
		}

		return $args;
	}

	/**
	 * Builds a full URL from a base path/URL, stripping pagination (/page/N/ and ?paged=).
	 *
	 * @param string $base_url Base shop/archive URL (without query string or with existing query).
	 */
	public function build_url( string $base_url ): string {
		$clean_base = self::strip_query_and_pagination( $base_url );
		$args       = $this->to_query_args();
		if ( empty( $args ) ) {
			return $clean_base;
		}
		return add_query_arg( $args, $clean_base );
	}

	/**
	 * Convenience helper: URL with one option toggled.
	 *
	 * @param string $base_url Base URL.
	 * @param string $facet    Facet key.
	 * @param string $slug     Term slug.
	 */
	public function toggle_url( string $base_url, string $facet, string $slug = '' ): string {
		return $this->with_toggled( $facet, $slug )->build_url( $base_url );
	}

	/**
	 * Convenience helper: URL with all filters cleared.
	 *
	 * @param string $base_url Base URL.
	 */
	public function clear_url( string $base_url ): string {
		return $this->cleared()->build_url( $base_url );
	}

	/**
	 * Removes pagination and mutable filters while preserving routing parameters.
	 *
	 * @param string $url Raw URL.
	 */
	public static function strip_query_and_pagination( string $url ): string {
		$keys = array( 'paged', 'product-page', 'moto', 'pos', 'oferta', 'stock', 'kit_medida', 'kit_trasera', 'kit_delantera' );
		foreach ( Config::ATTRIBUTE_SLUGS as $slug ) {
			$keys[] = 'filter_' . $slug;
			$keys[] = 'query_type_' . $slug;
		}
		$stripped = (string) preg_replace( '#/page/\d+/?(?=\?|\#|$)#', '/', remove_query_arg( $keys, $url ) );
		return '' !== $stripped ? $stripped : '/';
	}

	/**
	 * Returns the attribute operator, defaulting new Motored filters to OR.
	 *
	 * @param string $slug Attribute slug.
	 */
	public function operator( string $slug ): string {
		return $this->operators[ $slug ] ?? 'or';
	}

	/**
	 * The operators explicitly carried by the current URL.
	 *
	 * @return array<string,string>
	 */
	public function operators(): array {
		return $this->operators;
	}

	/**
	 * Deduplicates, bounds length, casts to string and sorts a list canonically with SORT_STRING.
	 *
	 * @param array<int,string> $items Raw list.
	 * @return list<string>
	 */
	private static function normalize_list( array $items ): array {
		$out  = array();
		$seen = array();
		foreach ( $items as $item ) {
			$val = (string) $item;
			if ( '' !== $val && strlen( $val ) <= self::MAX_SLUG_LENGTH && ! isset( $seen[ $val ] ) ) {
				$seen[ $val ] = true;
				$out[]        = $val;
			}
		}
		sort( $out, SORT_STRING );
		return $out;
	}

	/**
	 * Toggles a string value inside a deduplicated, canonically sorted list.
	 *
	 * @param array<int,string> $items Current list.
	 * @param string            $value Value to toggle.
	 * @return list<string>
	 */
	private static function toggle_in_list( array $items, string $value ): array {
		if ( '' === $value ) {
			return self::normalize_list( $items );
		}
		if ( in_array( $value, $items, true ) ) {
			return self::normalize_list( array_values( array_filter( $items, static fn( string $v ): bool => $v !== $value ) ) );
		}
		$out   = array_values( $items );
		$out[] = $value;
		return self::normalize_list( $out );
	}
}
