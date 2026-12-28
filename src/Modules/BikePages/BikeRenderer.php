<?php
/**
 * Server-side, page-cache-safe motorcycle landing page renderer ([motored_moto]).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\BikePages;

use Motored\Core\Integration\WooCommerce\AttributeHooks;
use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\CompatCache;
use Motored\Core\Modules\Compatibility\Config as CompatConfig;
use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\MiGarage\GarageAssets;
use Motored\Core\Modules\PaymentPlans\Config as PaymentPlansConfig;
use Motored\Core\Modules\PaymentPlans\Plan;
use Motored\Core\Modules\Seo\Config as SeoConfig;
use Motored\Core\Modules\Seo\SeoContext;
use Motored\Core\Modules\Seo\SitemapFilters;
use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

// Queries over motored_compat_* and wp_posts are cached or bounded to single-page loads.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

/**
 * Renders the conversion-ordered motorcycle page anatomy (§10.9) and feeds Modules\Seo.
 */
final class BikeRenderer {

	public const SHORTCODE = 'motored_moto';

	/**
	 * Max `<title>` length (characters) before shorter variants are used.
	 */
	public const SEO_TITLE_MAX = 65;

	/**
	 * Max meta description length (characters).
	 */
	public const SEO_DESC_MAX = 155;

	/**
	 * Per-request memo of resolved page data keyed by post ID.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private static array $page_data = array();

	/**
	 * Parts of the page, in whole-page order (`[motored_moto part="…"]`, contract 1.22).
	 *
	 * @var list<string>
	 */
	public const PARTS = array( 'hero', 'sizes', 'versions', 'front', 'rear', 'kits', 'pair', 'legend', 'trust', 'faq', 'links' );

	/**
	 * Header part (breadcrumb, kicker and the page H1, contract 1.33). Only rendered when asked for by name: the
	 * whole page never prints an H1, so a theme that prints its own title keeps one.
	 */
	public const PART_HEAD = 'head';

	/**
	 * Pieces of the summary part (`[motored_moto part="hero" show="…"]`, contract 1.33), in render order.
	 *
	 * @var list<string>
	 */
	public const HERO_PIECES = array( 'stock', 'price', 'installments', 'shipping', 'jumps', 'garage', 'shop' );

	/**
	 * Most compatible products a section lists (the rest is one click away in the filtered catalog).
	 */
	public const GRID_MAX = 24;

	/**
	 * Products per axis the "Complete the set" block weighs to pair a front and a rear tire of the same brand.
	 */
	public const PAIR_CANDIDATES = 8;

	/**
	 * Bike slugs already announced through `motored_bike_page_resolved` in this request.
	 *
	 * @var array<string,true>
	 */
	private static array $resolved_slugs = array();

	/**
	 * Guards against double rendering via both shortcode and the_content filter.
	 *
	 * @var array<int,true>
	 */
	private static array $rendered_posts = array();

	/**
	 * Marks the first product image rendered on the page so only the LCP card uses loading="eager".
	 *
	 * @var bool
	 */
	private static bool $lcp_marked = false;

	/**
	 * Registers shortcode, asset enqueuing, SEO context preparation and singular content fallback.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_action( 'wp', array( $this, 'prepare_seo_context' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'the_content', array( $this, 'ensure_singular_rendered' ), 20 );
	}

	/**
	 * Enqueues shared storefront CSS and Mi Garage hydration script in <head> on BikePages views.
	 */
	public function enqueue_assets(): void {
		if ( ! Config::enabled() ) {
			return;
		}
		$owned = ( function_exists( 'is_singular' ) && is_singular( PostType::POST_TYPE ) )
			|| ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( PostType::POST_TYPE ) )
			|| ( function_exists( 'is_tax' ) && is_tax( PostType::BRAND_TAXONOMY ) );
		if ( $owned ) {
			StorefrontAssets::enqueue_compat_css();
			GarageAssets::enqueue();
		}
	}

	/**
	 * Populates SeoContext at `wp` hook before `wp_head` runs on singular motorcycle pages.
	 */
	public function prepare_seo_context(): void {
		if ( ! Config::enabled() || is_admin() || ! function_exists( 'is_singular' ) || ! is_singular( PostType::POST_TYPE ) ) {
			return;
		}
		$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $post_id <= 0 ) {
			return;
		}
		$data = $this->page_data( $post_id );
		if ( null === $data ) {
			return;
		}

		// Query modifiers (?pos=, ?v=, ?paged > 1) are never indexed.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public query var inspection for robots.
		$has_pos = isset( $_GET['pos'] ) && '' !== (string) wp_unslash( $_GET['pos'] );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public query var inspection for robots.
		$has_var   = isset( $_GET['v'] ) && '' !== (string) wp_unslash( $_GET['v'] );
		$indexable = ! empty( $data['indexable'] ) && ! $has_pos && ! $has_var;

		SeoContext::set(
			array(
				'title'       => $data['seo_title'],
				'description' => $data['seo_desc'],
				'canonical'   => $data['permalink'],
				'robots'      => $indexable ? 'index,follow' : 'noindex,follow',
				'og_image'    => $data['og_image'],
				'og_image_id' => (int) ( $data['og_image_id'] ?? 0 ),
				'og_type'     => 'website',
				'schema'      => $data['schema'],
			)
		);
	}

	/**
	 * Shortcode callback for [motored_moto].
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		if ( ! Config::enabled() ) {
			return '';
		}
		$atts = shortcode_atts(
			array(
				'slug'        => '',
				'brand'       => '',
				'model'       => '',
				'part'        => '',
				'title'       => '',
				// Contract 1.33: per-section options for page builders (each part reads the ones it uses).
				'show'        => '',
				'layout'      => '',
				'columns'     => '',
				'columns__md' => '',
				'columns__sm' => '',
				'text'        => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		$post_id = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		$slug    = sanitize_title( (string) ( $atts['slug'] ?? '' ) );
		// Archive/search/brand listings print every post's content: there a bike page is a 0-query summary card,
		// never the full page (10 full pages = 10 product grids and ~175 extra queries on /cubiertas-para/).
		$is_own_page = function_exists( 'is_singular' ) && is_singular( PostType::POST_TYPE );
		if ( $is_own_page && '' === $slug ) {
			// When rendered from a reusable template block on a singular bike page, resolve the queried bike post.
			if ( ( $post_id <= 0 || ( function_exists( 'get_post_type' ) && PostType::POST_TYPE !== get_post_type( $post_id ) ) ) && function_exists( 'get_queried_object_id' ) ) {
				$post_id = (int) get_queried_object_id();
			}
		} elseif ( '' === $slug ) {
			$is_bike_post = $post_id > 0 && ( ! function_exists( 'get_post_type' ) || PostType::POST_TYPE === get_post_type( $post_id ) );
			if ( $is_bike_post ) {
				return self::listing_card_html( $post_id );
			}
			/**
			 * Whether a section placed outside a bike page (a layout template being edited in a page builder)
			 * previews a real motorcycle instead of rendering nothing (contract 1.22). Default false.
			 *
			 * @param bool   $preview Default false.
			 * @param string $part    Requested section ('' = whole page).
			 */
			$preview = '' !== (string) $atts['part'] && apply_filters( 'motored_bike_page_preview', false, (string) $atts['part'] );
			$post_id = $preview ? self::preview_post_id() : 0;
			if ( $post_id <= 0 ) {
				return '';
			}
		}
		if ( $post_id > 0 && '' === $slug ) {
			self::$rendered_posts[ $post_id ] = true;
			$data                             = $this->page_data( $post_id );
		} else {
			$data = $this->page_data_for_slug( $slug, $post_id );
		}
		if ( null === $data ) {
			return '';
		}
		$part = sanitize_key( (string) ( $atts['part'] ?? '' ) );
		if ( '' !== $part && self::PART_HEAD !== $part && ! in_array( $part, self::PARTS, true ) ) {
			return '';
		}
		StorefrontAssets::enqueue_compat_css();
		GarageAssets::enqueue();
		return $this->render_html( $data, $part, sanitize_text_field( (string) ( $atts['title'] ?? '' ) ), self::part_args( $atts ) );
	}

	/**
	 * Normalizes the per-section shortcode options (contract 1.33).
	 *
	 * @param array<string,mixed> $atts Shortcode attributes.
	 * @return array{show:list<string>,layout:string,columns:int,columns__md:int,columns__sm:int,text:string}
	 */
	public static function part_args( array $atts ): array {
		$show = array_values( array_filter( array_map( 'sanitize_key', explode( ',', (string) ( $atts['show'] ?? '' ) ) ) ) );
		$cols = static fn( string $key ): int => max( 0, min( 6, absint( $atts[ $key ] ?? 0 ) ) );
		return array(
			'show'        => $show,
			'layout'      => sanitize_key( (string) ( $atts['layout'] ?? '' ) ),
			'columns'     => $cols( 'columns' ),
			'columns__md' => $cols( 'columns__md' ),
			'columns__sm' => $cols( 'columns__sm' ),
			'text'        => sanitize_text_field( (string) ( $atts['text'] ?? '' ) ),
		);
	}

	/**
	 * Values a page builder may print in its own elements on a motorcycle page (contract 1.33, `Api::bike_page_tokens()`):
	 * `{moto}`, `{marca}`, `{modelo}`, `{anos}`, `{medidas}`, `{stock}`, `{precio_desde}`, `{cuotas}`, `{catalogo_url}`
	 * and `{url}`. Raw values: the caller escapes them for where it prints them. Empty array when the post is not a
	 * motorcycle page with data.
	 *
	 * @param int $post_id Motorcycle page ID (0 = the queried page, or the builder preview motorcycle).
	 * @return array<string,string>
	 */
	public static function page_tokens( int $post_id = 0 ): array {
		if ( ! Config::enabled() ) {
			return array();
		}
		if ( $post_id <= 0 && function_exists( 'is_singular' ) && is_singular( PostType::POST_TYPE ) && function_exists( 'get_queried_object_id' ) ) {
			$post_id = (int) get_queried_object_id();
		}
		if ( $post_id <= 0 && apply_filters( 'motored_bike_page_preview', false, 'tokens' ) ) {
			$post_id = self::preview_post_id();
		}
		$data = $post_id > 0 ? ( new self() )->page_data( $post_id ) : null;
		if ( null === $data ) {
			return array();
		}
		$min = $data['summary']['min_price'] ?? null;
		return array(
			'{moto}'         => (string) $data['display'],
			'{marca}'        => (string) $data['brand'],
			'{modelo}'       => (string) $data['model'],
			'{anos}'         => (string) $data['years_label'],
			'{medidas}'      => implode( ' · ', array_merge( (array) $data['oem_front'], (array) $data['oem_rear'] ) ),
			'{stock}'        => (string) (int) ( $data['summary']['in_stock_count'] ?? 0 ),
			'{precio_desde}' => null !== $min ? self::format_price( (float) $min ) : '',
			'{cuotas}'       => self::installment_label(),
			'{catalogo_url}' => self::catalog_url( (string) $data['slug'] ),
			'{url}'          => (string) $data['permalink'],
		);
	}

	/**
	 * Shop URL filtered by a motorcycle (`?moto=`), optionally by axis (`&pos=`).
	 *
	 * @param string $slug     Motorcycle version slug.
	 * @param string $position Tire position ('' = every position).
	 */
	private static function catalog_url( string $slug, string $position = '' ): string {
		$args = array( 'moto' => $slug );
		if ( '' !== $position ) {
			$args['pos'] = $position;
		}
		return (string) add_query_arg( $args, CompatConfig::shop_url() );
	}

	/**
	 * Sample bike page for template previews: the most recently updated published page with tires in stock
	 * (indexable), else any published one. One query, memoized per request; only runs when a theme asks.
	 */
	private static function preview_post_id(): int {
		static $id = null;
		if ( null !== $id ) {
			return $id;
		}
		$id = 0;
		if ( ! function_exists( 'get_posts' ) ) {
			return $id;
		}
		foreach ( array( true, false ) as $only_indexable ) {
			$args = array(
				'post_type'      => PostType::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'no_found_rows'  => true,
			);
			if ( $only_indexable ) {
				$args['meta_key']   = SitemapFilters::INDEXABLE_META; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Builder preview only.
				$args['meta_value'] = '1'; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Builder preview only.
			}
			$found = get_posts( $args );
			if ( ! empty( $found ) ) {
				$id = (int) $found[0];
				break;
			}
		}
		return $id;
	}

	/**
	 * Ensures singular `motored_bike` pages render even if the post content marker was cleared.
	 *
	 * @param mixed $content Post content.
	 */
	public function ensure_singular_rendered( $content ): string {
		$html = is_string( $content ) ? $content : '';
		if ( ! Config::enabled() || is_admin() || ! function_exists( 'is_singular' ) || ! is_singular( PostType::POST_TYPE ) ) {
			return $html;
		}
		$post_id = function_exists( 'get_the_ID' ) ? (int) get_the_ID() : 0;
		if ( $post_id <= 0 || isset( self::$rendered_posts[ $post_id ] ) ) {
			return $html;
		}
		if ( str_contains( $html, 'motored-bike-page' ) ) {
			return $html;
		}
		/**
		 * Whether a bike page whose content lost the [motored_moto] marker still gets the whole page appended
		 * (contract 1.22). A theme returns false while a page builder edits the content, so the builder only
		 * shows the elements it can edit instead of a fixed copy of the page.
		 *
		 * @param bool $append  Default true.
		 * @param int  $post_id Bike page ID.
		 */
		if ( ! apply_filters( 'motored_bike_page_fallback', true, $post_id ) ) {
			return $html;
		}
		$data = $this->page_data( $post_id );
		if ( null === $data ) {
			return $html;
		}
		self::$rendered_posts[ $post_id ] = true;
		return $html . $this->render_html( $data );
	}

	/**
	 * Listing card for a bike page (archives, search): OEM sizes from post meta written by the sync + link.
	 * Reads only primed post meta and the permalink, so a listing of N bike pages adds 0 queries.
	 *
	 * @param int $post_id Bike page post ID.
	 */
	public static function listing_card_html( int $post_id ): string {
		$raw   = json_decode( (string) get_post_meta( $post_id, BikePageSync::META_OEM_SIZES, true ), true );
		$parts = array();
		foreach ( array(
			'f' => TireSpecs::POS_FRONT,
			'r' => TireSpecs::POS_REAR,
		) as $key => $axis ) {
			$list = is_array( $raw ) && is_array( $raw[ $key ] ?? null ) ? array_filter( array_map( 'strval', $raw[ $key ] ) ) : array();
			if ( ! empty( $list ) ) {
				$parts[] = TireSpecs::position_label( $axis ) . ' ' . implode( ' / ', $list );
			}
		}
		$link = function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
		$out  = '<div class="motored-bike-card">';
		if ( ! empty( $parts ) ) {
			$out .= '<p class="motored-bike-card__sizes">' . esc_html__( 'Factory tire sizes:', 'motored-core' ) . ' <strong>' . esc_html( implode( ' · ', $parts ) ) . '</strong></p>';
		}
		if ( '' !== $link ) {
			$out .= '<p><a class="motored-bike-card__link" href="' . esc_url( $link ) . '">' . esc_html__( 'View tires', 'motored-core' ) . '</a></p>';
		}
		return $out . '</div>';
	}

	/**
	 * Renders a standalone "Complete the set" suggestion card for any motorcycle slug.
	 *
	 * @param string $bike_slug          Published motorcycle version slug.
	 * @param int    $exclude_product_id Optional current product ID to avoid recommending itself.
	 * @param string $title              Heading override ('' keeps "Complete the set (Front + Rear)").
	 */
	public static function pair_block_html( string $bike_slug, int $exclude_product_id = 0, string $title = '' ): string {
		$front = self::pair_candidates( MatchEngine::matching_product_ids( $bike_slug, TireSpecs::POS_FRONT ), $exclude_product_id );
		$rear  = self::pair_candidates( MatchEngine::matching_product_ids( $bike_slug, TireSpecs::POS_REAR ), $exclude_product_id );
		if ( empty( $front ) || empty( $rear ) ) {
			return '';
		}
		// A set of the same brand first (the best-fit front tire whose brand also has a compatible rear tire).
		$front_p = $front[0];
		$rear_p  = $rear[0];
		foreach ( $front as $f ) {
			$match = '' !== $f['brand'] ? array_values( array_filter( $rear, static fn( array $r ): bool => $r['brand'] === $f['brand'] ) ) : array();
			if ( ! empty( $match ) ) {
				$front_p = $f;
				$rear_p  = $match[0];
				break;
			}
		}
		$total = (float) $front_p['price'] + (float) $rear_p['price'];
		$out   = '<section class="motored-bike-pair" aria-labelledby="motored-pair-heading">';
		$out  .= '<h2 id="motored-pair-heading">' . esc_html( '' !== $title ? $title : __( 'Complete the set (Front + Rear)', 'motored-core' ) ) . '</h2>';
		$out  .= '<div class="motored-bike-pair__grid">';
		foreach ( array(
			TireSpecs::POS_FRONT => $front_p,
			TireSpecs::POS_REAR  => $rear_p,
		) as $pos => $item ) {
			$out .= '<article class="motored-bike-pair__card">';
			if ( '' !== $item['image'] ) {
				$out .= '<a class="motored-bike-pair__media" href="' . esc_url( $item['url'] ) . '" tabindex="-1" aria-hidden="true">' . $item['image'] . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WC_Product::get_image() escapes its attributes.
			}
			$out .= '<span class="motored-bike-pair__body">';
			$out .= '<span class="motored-bike-pair__pos">' . esc_html( TireSpecs::position_label( $pos ) ) . '</span>';
			$out .= '<a class="motored-bike-pair__title" href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['name'] ) . '</a>';
			$out .= '<span class="motored-bike-pair__price">' . self::format_price( $item['price'] ) . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Formatted by wc_price() / escaped fallback.
			$out .= '</span></article>';
		}
		$out .= '</div>';
		$out .= '<p class="motored-bike-pair__total"><strong>' . esc_html__( 'Estimated pair total:', 'motored-core' ) . '</strong> ' . self::format_price( $total ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Formatted by wc_price() / escaped fallback.
		$out .= '</section>';
		return $out;
	}

	/**
	 * Builds and caches all structured data needed by both SeoContext and render_html() for a CPT post.
	 *
	 * @param int $post_id CPT post ID.
	 * @return array<string,mixed>|null
	 */
	private function page_data( int $post_id ): ?array {
		if ( isset( self::$page_data[ $post_id ] ) ) {
			return self::$page_data[ $post_id ];
		}
		$primary_slug = (string) get_post_meta( $post_id, BikePageSync::META_PRIMARY_SLUG, true );
		if ( '' === $primary_slug ) {
			return null;
		}
		$data = $this->page_data_for_slug( $primary_slug, $post_id );
		if ( null !== $data ) {
			self::$page_data[ $post_id ] = $data;
		}
		return $data;
	}

	/**
	 * Builds full page data from a primary motorcycle version slug.
	 *
	 * @param string $primary_slug Version slug.
	 * @param int    $post_id      Post ID (0 when shortcode used outside CPT).
	 * @return array<string,mixed>|null
	 */
	private function page_data_for_slug( string $primary_slug, int $post_id ): ?array {
		$profile = MatchEngine::bike_profile( $primary_slug );
		if ( null === $profile ) {
			return null;
		}
		$years_label = $post_id > 0 ? (string) get_post_meta( $post_id, BikePageSync::META_YEARS_LABEL, true ) : '';
		if ( '' === $years_label ) {
			$years_label = (string) ( $profile['years'] ?? '' );
		}
		$brand_name = (string) ( $profile['brand'] ?? '' );
		$model_name = (string) ( $profile['model'] ?? '' );
		$display    = trim( $brand_name . ' ' . $model_name . ( '' !== $years_label ? ' (' . $years_label . ')' : '' ) );

		// One candidate pass for every section; kits are never in the front/rear lists (same buckets as ?pos=).
		$lists         = MatchEngine::matching_ids_by_position( $primary_slug );
		$all_ids       = Availability::ids( $lists['all'] );
		$available_map = array_fill_keys( $all_ids, true );
		$front_units   = array_values( array_filter( $lists['front'], static fn( int $id ): bool => isset( $available_map[ $id ] ) ) );
		$rear_units    = array_values( array_filter( $lists['rear'], static fn( int $id ): bool => isset( $available_map[ $id ] ) ) );
		$kit_ids       = array_values( array_filter( $lists['kit'], static fn( int $id ): bool => isset( $available_map[ $id ] ) ) );

		$product_summary = self::summarize_products( $all_ids );
		$min_products    = Config::index_min_products();
		// Never expose stale index robots while the asynchronous availability sweep is waiting.
		$indexable = $product_summary['in_stock_count'] >= $min_products;

		$oem_front = self::extract_oem_list( $profile[ TireSpecs::POS_FRONT ] ?? array() );
		$oem_rear  = self::extract_oem_list( $profile[ TireSpecs::POS_REAR ] ?? array() );
		$faq       = Config::faq_enabled() ? self::build_faq( $display, $oem_front, $oem_rear, ! empty( $front_units ) && ! empty( $rear_units ), ! empty( $kit_ids ), $product_summary ) : array();

		$permalink = $post_id > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
		if ( '' === $permalink ) {
			$permalink = home_url( '/' );
		}

		$siblings    = $post_id > 0 ? self::sibling_pages( $post_id ) : array();
		$brand_link  = self::brand_hub_link( $post_id, $brand_name );
		$other_bikes = self::other_bikes_same_size(
			$post_id,
			trim( $brand_name . ' ' . $model_name ),
			array_merge( self::extract_oem_canonicals( $profile[ TireSpecs::POS_FRONT ] ?? array() ), self::extract_oem_canonicals( $profile[ TireSpecs::POS_REAR ] ?? array() ) )
		);
		$size_links  = Config::dimension_pages() ? self::size_page_links( array_merge( $oem_front, $oem_rear ) ) : array();

		$base_name = trim( $brand_name . ' ' . $model_name );
		$seo_title = self::seo_title( $display, SeoConfig::brand_name(), SeoConfig::title_separator(), $base_name );
		$seo_desc  = self::seo_description(
			$display,
			self::format_oem_summary( $oem_front, $oem_rear ),
			(int) $product_summary['in_stock_count'],
			isset( $product_summary['min_price'] ) && is_numeric( $product_summary['min_price'] ) ? (float) $product_summary['min_price'] : null,
			implode( ' / ', $oem_front ),
			implode( ' / ', $oem_rear )
		);

		$crumbs = self::breadcrumbs( $display, $brand_name, $permalink, $brand_link );
		$schema = self::build_schema(
			$display,
			$brand_name,
			$model_name,
			$permalink,
			$crumbs,
			$product_summary['items'],
			$faq
		);

		return array(
			'post_id'     => $post_id,
			'slug'        => $primary_slug,
			'profile'     => $profile,
			'brand'       => $brand_name,
			'model'       => $model_name,
			'years_label' => $years_label,
			'display'     => $display,
			'permalink'   => $permalink,
			'indexable'   => $indexable,
			'oem_front'   => $oem_front,
			'oem_rear'    => $oem_rear,
			'front_ids'   => $front_units,
			'rear_ids'    => $rear_units,
			'kit_ids'     => $kit_ids,
			'all_ids'     => $all_ids,
			'summary'     => $product_summary,
			'faq'         => $faq,
			'siblings'    => $siblings,
			'brand_link'  => $brand_link,
			'crumbs'      => $crumbs,
			'other_bikes' => $other_bikes,
			'size_links'  => $size_links,
			'seo_title'   => $seo_title,
			'seo_desc'    => trim( $seo_desc ),
			'og_image'    => $product_summary['og_image'],
			'og_image_id' => $product_summary['og_image_id'],
			'schema'      => $schema,
		);
	}

	/**
	 * Renders the motorcycle landing page HTML, whole or one part.
	 *
	 * The whole page is every part in PARTS order inside one `.motored-bike-page` root and never prints an <h1> (a
	 * theme prints its own title). A single part (`[motored_moto part="sizes"]`, contract 1.22) gets its own root
	 * with `.motored-bike-page--part` and `.motored-bike-page--{part}`, so a page builder can place each part in its
	 * own row or column; `part="head"` (contract 1.33) is the only part that prints the H1.
	 *
	 * @param array<string,mixed> $data  Page data built by page_data_for_slug().
	 * @param string              $part  One of PARTS, PART_HEAD, or '' for the whole page.
	 * @param string              $title Heading override for the part ('' keeps the default; `{count}` = products, `{moto}` = motorcycle).
	 * @param array<string,mixed> $args  Per-part options (see part_args(); defaults when empty).
	 */
	private function render_html( array $data, string $part = '', string $title = '', array $args = array() ): string {
		$slug = (string) $data['slug'];
		if ( ! isset( self::$resolved_slugs[ $slug ] ) ) {
			// Once per page: a template made of parts renders the same bike several times.
			self::$resolved_slugs[ $slug ] = true;
			self::$lcp_marked              = false;
			do_action( 'motored_bike_page_resolved', $slug );
		}

		$defaults = self::part_args( array() );
		$args     = '' === $part ? $defaults : array_merge( $defaults, $args );
		$title    = '' === $part ? '' : str_replace( '{moto}', (string) $data['display'], $title );
		$body     = '';
		foreach ( '' === $part ? self::PARTS : array( $part ) as $p ) {
			$body .= $this->render_part( $p, $data, $title, $args );
		}
		if ( '' === $body ) {
			return '';
		}
		$classes = 'motored-bike-page' . ( '' === $part ? '' : ' motored-bike-page--part motored-bike-page--' . $part );
		return '<div class="' . esc_attr( $classes ) . '" data-motored-bike-page data-moto="' . esc_attr( $slug ) . '" data-label="' . esc_attr( (string) $data['display'] ) . '">'
			. $body . '</div>';
	}

	/**
	 * Renders one part of the motorcycle page ('' when it has nothing to show, e.g. no kits or no FAQ).
	 *
	 * @param string              $part  Part key (see PARTS and PART_HEAD).
	 * @param array<string,mixed> $data  Page data.
	 * @param string              $title Heading override ('' keeps the default).
	 * @param array<string,mixed> $args  Per-part options (see part_args()).
	 */
	private function render_part( string $part, array $data, string $title, array $args ): string {
		switch ( $part ) {
			case self::PART_HEAD:
				return $this->part_head( $data, $args );
			case 'hero':
				return $this->part_hero( $data, $args );
			case 'sizes':
				return $this->part_sizes( $data, $title, $args );
			case 'versions':
				return $this->part_versions( $data );
			case 'front':
			case 'rear':
			case 'kits':
				return $this->part_products( $part, $data, $title, $args );
			case 'pair':
				// Ready-made kits already sell the set: the suggestion only shows next to them when asked for.
				if ( ! empty( $data['kit_ids'] ) && ! in_array( 'kits', (array) $args['show'], true ) ) {
					return '';
				}
				return self::pair_block_html( (string) $data['slug'], 0, $title );
			case 'legend':
				return $this->part_legend( $title );
			case 'trust':
				return $this->part_trust( $args );
			case 'faq':
				return $this->part_faq( $data, $title );
			case 'links':
				return $this->part_links( $data );
		}
		return '';
	}

	/**
	 * Whether a part shows one of its pieces: every piece when `show` is empty, else only the listed ones.
	 *
	 * @param array<string,mixed> $args  Per-part options.
	 * @param string              $piece Piece key.
	 */
	private static function shows( array $args, string $piece ): bool {
		$show = (array) ( $args['show'] ?? array() );
		return empty( $show ) || in_array( $piece, $show, true );
	}

	/**
	 * Header: breadcrumb trail, kicker and the page H1 (contract 1.33, only as `part="head"`).
	 *
	 * @param array<string,mixed> $data Page data.
	 * @param array<string,mixed> $args Per-part options: `show` pieces `crumbs`, `title`, `answer` (all by default), `text` the kicker.
	 */
	private function part_head( array $data, array $args ): string {
		$kicker = '' !== (string) $args['text'] ? (string) $args['text'] : __( 'Tires for', 'motored-core' );
		$crumbs = self::shows( $args, 'crumbs' ) ? (array) ( $data['crumbs'] ?? array() ) : array();
		$last   = count( $crumbs ) - 1;
		// Direct answer under the H1 (contract 1.34): the factory sizes in one quotable sentence (the stock line lives in
		// the hero facts and the FAQ). `show` without `answer` leaves it out.
		$answer = self::shows( $args, 'answer' )
			? self::fitment_sentence( (string) $data['display'], (array) ( $data['oem_front'] ?? array() ), (array) ( $data['oem_rear'] ?? array() ) )
			: '';
		ob_start();
		?>
		<header class="motored-bike-head">
			<?php if ( $last > 0 ) : ?>
				<nav class="motored-bike-crumbs" aria-label="<?php esc_attr_e( 'Breadcrumb', 'motored-core' ); ?>">
					<ol class="motored-bike-crumbs__list">
						<?php foreach ( $crumbs as $i => $crumb ) : ?>
							<li class="motored-bike-crumbs__item">
								<?php if ( $i === $last ) : ?>
									<span aria-current="page"><?php echo esc_html( (string) $crumb['name'] ); ?></span>
								<?php else : ?>
									<a href="<?php echo esc_url( (string) $crumb['url'] ); ?>"><?php echo esc_html( (string) $crumb['name'] ); ?></a>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ol>
				</nav>
			<?php endif; ?>
			<h1 class="motored-bike-head__title"><span class="motored-bike-head__kicker"><?php echo esc_html( $kicker ); ?></span> <?php echo esc_html( self::heading_name( $data ) ); ?></h1>
			<?php if ( '' !== $answer ) : ?>
				<p class="motored-bike-head__answer"><?php echo esc_html( $answer ); ?></p>
			<?php endif; ?>
		</header>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Motorcycle name for the H1: the page title without its "Cubiertas para" lead (the kicker prints it), so a
	 * title edited in the admin still wins; the brand + model + years label otherwise.
	 *
	 * @param array<string,mixed> $data Page data.
	 */
	private static function heading_name( array $data ): string {
		$post_id = (int) ( $data['post_id'] ?? 0 );
		$title   = $post_id > 0 && function_exists( 'get_post_field' ) ? trim( (string) get_post_field( 'post_title', $post_id ) ) : '';
		$title   = trim( (string) preg_replace( '/^(?:cubiertas|neum[aá]ticos|tires)\s+(?:para|for)\s+/iu', '', $title ) );
		return '' !== $title ? $title : (string) $data['display'];
	}

	/**
	 * Summary: stock, lowest price, installments, shipping (facts), position jump links, "Save to My Garage" and the
	 * filtered catalog link. `show="…"` (contract 1.33) keeps only the listed pieces (HERO_PIECES), so a template can
	 * split them into different rows.
	 *
	 * @param array<string,mixed> $data Page data.
	 * @param array<string,mixed> $args Per-part options.
	 */
	private function part_hero( array $data, array $args ): string {
		$slug      = (string) $data['slug'];
		$summary   = (array) $data['summary'];
		$in_stock  = (int) ( $summary['in_stock_count'] ?? 0 );
		$min_price = $summary['min_price'] ?? null;
		$facts     = array();
		if ( self::shows( $args, 'stock' ) ) {
			$facts['stock'] = sprintf(
				/* translators: %s: in-stock compatible tire count (wrapped in <strong>). */
				esc_html( _n( '%s tire in stock', '%s tires in stock', $in_stock, 'motored-core' ) ),
				'<strong class="motored-bike-hero__num">' . $in_stock . '</strong>'
			);
		}
		if ( self::shows( $args, 'price' ) && null !== $min_price ) {
			$facts['price'] = esc_html__( 'From', 'motored-core' ) . ' <strong>' . self::format_price( (float) $min_price ) . '</strong>';
		}
		$cuotas = self::shows( $args, 'installments' ) ? self::installment_label() : '';
		if ( '' !== $cuotas ) {
			$facts['installments'] = esc_html( $cuotas );
		}
		if ( self::shows( $args, 'shipping' ) ) {
			$facts['shipping'] = esc_html__( 'Shipping across the country', 'motored-core' );
		}
		$jumps  = self::shows( $args, 'jumps' );
		$garage = self::shows( $args, 'garage' );
		$shop   = self::shows( $args, 'shop' ) && $in_stock > 0;
		if ( empty( $facts ) && ! $jumps && ! $garage && ! $shop ) {
			return '';
		}
		$positions = array(
			'delanteras' => array( TireSpecs::POS_FRONT, count( (array) $data['front_ids'] ) ),
			'traseras'   => array( TireSpecs::POS_REAR, count( (array) $data['rear_ids'] ) ),
			'kits'       => array( TireSpecs::POS_KIT, count( (array) $data['kit_ids'] ) ),
		);
		ob_start();
		?>
		<div class="motored-bike-hero">
			<?php if ( ! empty( $facts ) ) : ?>
				<div class="motored-bike-hero__badges">
					<?php foreach ( $facts as $key => $html ) : ?>
						<span class="motored-bike-hero__stat motored-bike-hero__stat--<?php echo esc_attr( $key ); ?>"><?php echo $html; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above; prices come from wc_price(). ?></span>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<?php if ( $jumps || $garage || $shop ) : ?>
				<div class="motored-bike-hero__nav">
					<?php if ( $jumps ) : ?>
						<nav class="motored-bike-hero__jumps" aria-label="<?php esc_attr_e( 'Tires by position', 'motored-core' ); ?>">
							<?php foreach ( $positions as $anchor => $row ) : ?>
								<?php
								if ( TireSpecs::POS_KIT === $row[0] && 0 === $row[1] ) {
									continue;
								}
								?>
								<a class="motored-bike-hero__jump" href="#<?php echo esc_attr( $anchor ); ?>"><?php echo esc_html( sprintf( '%s (%d)', TireSpecs::position_label( $row[0], true ), $row[1] ) ); ?></a>
							<?php endforeach; ?>
						</nav>
					<?php endif; ?>
					<?php if ( $garage || $shop ) : ?>
						<div class="motored-bike-hero__actions">
							<?php if ( $garage ) : ?>
								<button type="button" class="button wp-element-button motored-bike-hero__garage" data-motored-use-bike="<?php echo esc_attr( $slug ); ?>">
									<?php esc_html_e( 'Save to My Garage', 'motored-core' ); ?>
								</button>
								<span class="motored-bike-hero__chip" data-motored-bike-chip data-slug="<?php echo esc_attr( $slug ); ?>" tabindex="-1" hidden>
									<span aria-hidden="true">&#10003;</span> <?php esc_html_e( 'In your garage', 'motored-core' ); ?>
								</span>
							<?php endif; ?>
							<?php if ( $shop ) : ?>
								<a class="motored-bike-hero__shop" href="<?php echo esc_url( self::catalog_url( $slug ) ); ?>"><?php esc_html_e( 'Filter in the shop', 'motored-core' ); ?></a>
							<?php endif; ?>
						</div>
					<?php endif; ?>
				</div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Factory tire sizes: a compact line (`layout="inline"`, default since contract 1.33) or the table
	 * (`layout="table"`, empty columns hidden). '' when the motorcycle has no factory sizes.
	 *
	 * @param array<string,mixed> $data  Page data.
	 * @param string              $title Heading override.
	 * @param array<string,mixed> $args  Per-part options.
	 */
	private function part_sizes( array $data, string $title, array $args ): string {
		$rows = self::oem_rows( (array) $data['profile'] );
		if ( empty( $rows ) ) {
			return '';
		}
		$heading = '' !== $title ? $title : __( 'Factory tire sizes', 'motored-core' );
		if ( 'table' !== (string) $args['layout'] ) {
			ob_start();
			?>
			<section class="motored-bike-sizes motored-bike-sizes--inline">
				<h2 class="motored-bike-sizes__label"><?php echo esc_html( $heading ); ?></h2>
				<ul class="motored-bike-sizes__list">
					<?php foreach ( $rows as $r ) : ?>
						<?php $meta = implode( ' · ', array_filter( array( $r['const'], $r['index'] ) ) ); ?>
						<li class="motored-bike-sizes__item">
							<span class="motored-bike-sizes__axis"><?php echo esc_html( $r['axis'] ); ?></span>
							<strong class="motored-bike-sizes__size"><?php echo esc_html( $r['size'] ); ?></strong>
							<?php if ( '' !== $meta ) : ?>
								<span class="motored-bike-sizes__meta"><?php echo esc_html( $meta ); ?></span>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</section>
			<?php
			return (string) ob_get_clean();
		}
		ob_start();
		?>
		<section class="motored-bike-sizes" aria-labelledby="motored-sizes-heading">
			<h2 id="motored-sizes-heading"><?php echo esc_html( $heading ); ?></h2>
			<?php echo self::render_sizes_table( $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside helper. ?>
			<?php if ( in_array( 'hint', (array) $args['show'], true ) ) : ?>
				<p class="motored-bike-sizes__hint">
					<a href="#por-que-sirve"><?php esc_html_e( 'Understand the compatibility types', 'motored-core' ); ?></a>
				</p>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * "Is this your version?" links to sibling year ranges ('' without siblings).
	 *
	 * @param array<string,mixed> $data Page data.
	 */
	private function part_versions( array $data ): string {
		if ( empty( $data['siblings'] ) ) {
			return '';
		}
		ob_start();
		?>
		<nav class="motored-bike-versions" aria-label="<?php esc_attr_e( 'Is this your version?', 'motored-core' ); ?>">
			<span class="motored-bike-versions__label"><?php esc_html_e( 'Is this your version?', 'motored-core' ); ?></span>
			<span class="motored-bike-versions__cur"><?php echo esc_html( $data['years_label'] ); ?></span>
			<?php foreach ( $data['siblings'] as $sib ) : ?>
				<a class="motored-bike-versions__link" href="<?php echo esc_url( $sib['url'] ); ?>"><?php echo esc_html( $sib['label'] ); ?></a>
			<?php endforeach; ?>
		</nav>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Compatible products of one position: front, rear or kits (kits print nothing when there are none).
	 *
	 * @param string              $part  `front`, `rear` or `kits`.
	 * @param array<string,mixed> $data  Page data.
	 * @param string              $title Heading override (`{count}` is replaced by the product count).
	 * @param array<string,mixed> $args  Per-part options: `layout`, `columns*` (theme grid), `text` (empty state,
	 *                                   `{moto}`), `show="more"` (catalog link even under GRID_MAX products).
	 */
	private function part_products( string $part, array $data, string $title, array $args ): string {
		$map     = array(
			'front' => array( 'delanteras', TireSpecs::POS_FRONT, 'front_ids' ),
			'rear'  => array( 'traseras', TireSpecs::POS_REAR, 'rear_ids' ),
			'kits'  => array( 'kits', TireSpecs::POS_KIT, 'kit_ids' ),
		);
		$anchor  = $map[ $part ][0];
		$pos     = $map[ $part ][1];
		$ids     = (array) $data[ $map[ $part ][2] ];
		$count   = count( $ids );
		$display = (string) $data['display'];
		$slug    = (string) $data['slug'];
		if ( 'kits' === $part && 0 === $count ) {
			return '';
		}
		$heading = '' !== $title
			? str_replace( '{count}', (string) $count, $title )
			: sprintf( '%s (%d)', TireSpecs::position_label( $pos, true ), $count );
		$empty   = '';
		if ( '' !== (string) $args['text'] ) {
			$empty = str_replace( '{moto}', $display, (string) $args['text'] );
		} elseif ( 'front' === $part ) {
			/* translators: %s: motorcycle model display name. */
			$empty = sprintf( __( 'We do not have front tires for %s yet. Leave your contact and we will notify you when they arrive.', 'motored-core' ), $display );
		} elseif ( 'rear' === $part ) {
			/* translators: %s: motorcycle model display name. */
			$empty = sprintf( __( 'We do not have rear tires for %s yet. Leave your contact and we will notify you when they arrive.', 'motored-core' ), $display );
		}
		$grid = array(
			'layout'      => in_array( (string) $args['layout'], array( 'grid', 'slider' ), true ) ? (string) $args['layout'] : '',
			'columns'     => (int) $args['columns'],
			'columns__md' => (int) $args['columns__md'],
			'columns__sm' => (int) $args['columns__sm'],
		);
		$more = $count > self::GRID_MAX || in_array( 'more', (array) $args['show'], true );
		ob_start();
		?>
		<section class="motored-bike-section" id="<?php echo esc_attr( $anchor ); ?>">
			<h2><?php echo esc_html( $heading ); ?></h2>
			<?php if ( $count > 0 ) : ?>
				<?php echo self::render_product_grid( $ids, (string) $pos, $grid ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Rendered via WooCommerce product loop templates or theme contract filter. ?>
				<?php if ( $more ) : ?>
					<p class="motored-bike-section__more"><a href="<?php echo esc_url( self::catalog_url( $slug, (string) $pos ) ); ?>"><?php esc_html_e( 'View all compatible tires', 'motored-core' ); ?></a></p>
				<?php endif; ?>
			<?php elseif ( '' !== $empty ) : ?>
				<p class="motored-bike-section__empty"><?php echo esc_html( $empty ); ?></p>
				<?php if ( Config::notify_enabled() ) : ?>
					<div class="motored-bike-notify" data-motored-notify data-moto="<?php echo esc_attr( $slug ); ?>" data-pos="<?php echo esc_attr( $pos ); ?>" data-label="<?php echo esc_attr( $display ); ?>"></div>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Why each option fits (OEM / approved alternative / equivalent).
	 *
	 * @param string $title Heading override.
	 */
	private function part_legend( string $title ): string {
		ob_start();
		?>
		<section class="motored-bike-legend" id="por-que-sirve">
			<h2><?php echo esc_html( '' !== $title ? $title : __( 'Why each option fits your motorcycle', 'motored-core' ) ); ?></h2>
			<ul>
				<li><strong><?php esc_html_e( 'Original (OEM)', 'motored-core' ); ?>:</strong> <?php esc_html_e( 'Exact factory size specified by the motorcycle manufacturer.', 'motored-core' ); ?></li>
				<li><strong><?php esc_html_e( 'Approved alternative size', 'motored-core' ); ?>:</strong> <?php esc_html_e( 'Validated fitment size accepted for this model without modifications.', 'motored-core' ); ?></li>
				<li><strong><?php esc_html_e( 'Equivalent to factory size', 'motored-core' ); ?>:</strong> <?php esc_html_e( 'Approved dimensional equivalent maintaining rim diameter and load/speed safety margins.', 'motored-core' ); ?></li>
			</ul>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Compatibility note: the disclaimer of the Compatibility settings, after an optional builder text
	 * (`text="…"`, contract 1.33). '' when both are empty.
	 *
	 * @param array<string,mixed> $args Per-part options.
	 */
	private function part_trust( array $args ): string {
		$text       = (string) $args['text'];
		$disclaimer = CompatConfig::disclaimer();
		if ( '' === $text && '' === $disclaimer ) {
			return '';
		}
		ob_start();
		?>
		<section class="motored-bike-trust">
			<?php if ( '' !== $text ) : ?>
				<p><?php echo esc_html( $text ); ?></p>
			<?php endif; ?>
			<?php if ( '' !== $disclaimer ) : ?>
				<p class="motored-compat-disclaimer"><small><?php echo esc_html( $disclaimer ); ?></small></p>
			<?php endif; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Frequently asked questions ('' without questions).
	 *
	 * @param array<string,mixed> $data  Page data.
	 * @param string              $title Heading override.
	 */
	private function part_faq( array $data, string $title ): string {
		if ( empty( $data['faq'] ) ) {
			return '';
		}
		ob_start();
		?>
		<section class="motored-bike-faq" id="faq">
			<h2><?php echo esc_html( '' !== $title ? $title : __( 'Frequently asked questions', 'motored-core' ) ); ?></h2>
			<?php foreach ( $data['faq'] as $item ) : ?>
				<details class="motored-bike-faq__item">
					<summary><?php echo esc_html( $item['q'] ); ?></summary>
					<p><?php echo esc_html( $item['a'] ); ?></p>
				</details>
			<?php endforeach; ?>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Related links: brand catalog, size pages and other motorcycles on the same sizes. Each group is
	 * `p.motored-bike-links__group` > `span.__label` + `a.__link` (contract 1.33; no text separators, so a theme
	 * can show the links as tags).
	 *
	 * @param array<string,mixed> $data Page data.
	 */
	private function part_links( array $data ): string {
		$groups = array();
		if ( ! empty( $data['brand_link'] ) ) {
			$groups[] = array( __( 'Brand catalog:', 'motored-core' ), array( $data['brand_link'] ) );
		}
		$groups[] = array( __( 'Tire sizes for this bike:', 'motored-core' ), (array) ( $data['size_links'] ?? array() ) );
		$groups[] = array( __( 'Other motorcycles using these tire sizes:', 'motored-core' ), (array) ( $data['other_bikes'] ?? array() ) );
		$groups   = array_values( array_filter( $groups, static fn( array $g ): bool => ! empty( $g[1] ) ) );
		if ( empty( $groups ) ) {
			return '';
		}
		ob_start();
		?>
		<nav class="motored-bike-links" aria-label="<?php esc_attr_e( 'Related links', 'motored-core' ); ?>">
			<?php foreach ( $groups as $group ) : ?>
				<p class="motored-bike-links__group">
					<span class="motored-bike-links__label"><?php echo esc_html( $group[0] ); ?></span>
					<?php foreach ( $group[1] as $link ) : ?>
						<a class="motored-bike-links__link" href="<?php echo esc_url( (string) $link['url'] ); ?>"><?php echo esc_html( (string) $link['label'] ); ?></a>
					<?php endforeach; ?>
				</p>
			<?php endforeach; ?>
		</nav>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renders the theme-agnostic WooCommerce product grid for an ordered list of product IDs.
	 *
	 * Themes may override the grid markup (e.g. a responsive horizontal slider) via the
	 * `motored_bike_product_grid_html` contract filter; returning null keeps the default loop.
	 *
	 * @param array<int,int>      $product_ids Ordered product IDs.
	 * @param string              $position    Section position context (`front`, `rear`, `kit`, or empty).
	 * @param array<string,mixed> $args        Layout asked for by the page builder (contract 1.33): `layout`
	 *                                         (`grid`|`slider`|'' = theme default), `columns`, `columns__md`,
	 *                                         `columns__sm` (0 = theme default).
	 */
	public static function render_product_grid( array $product_ids, string $position = '', array $args = array() ): string {
		$ids = array_values( array_filter( array_map( 'intval', $product_ids ), static fn( int $id ): bool => $id > 0 ) );
		if ( empty( $ids ) ) {
			return '';
		}
		$ids  = array_slice( $ids, 0, self::GRID_MAX );
		$args = array_merge(
			array(
				'layout'      => '',
				'columns'     => 0,
				'columns__md' => 0,
				'columns__sm' => 0,
			),
			$args
		);

		/**
		 * Allows the active theme to render the compatible product list (e.g. horizontal slider).
		 *
		 * @param string|null         $html     Rendered HTML, or null to use the default WooCommerce loop.
		 * @param list<int>           $ids      Ordered compatible product IDs (capped at GRID_MAX).
		 * @param string              $position Section position (`front`, `rear`, `kit`, or empty).
		 * @param array<string,mixed> $args     Layout asked for by the page builder (contract 1.33).
		 */
		$custom = apply_filters( 'motored_bike_product_grid_html', null, $ids, $position, $args );
		if ( is_string( $custom ) ) {
			return $custom;
		}
		$query = new \WP_Query(
			array(
				'post_type'           => 'product',
				'post_status'         => 'publish',
				'post__in'            => $ids,
				'orderby'             => 'post__in',
				'posts_per_page'      => count( $ids ),
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
		if ( ! $query->have_posts() ) {
			return '';
		}

		$eager_filter = static function ( array $attr ): array {
			if ( ! self::$lcp_marked ) {
				self::$lcp_marked      = true;
				$attr['loading']       = 'eager';
				$attr['fetchpriority'] = 'high';
			}
			return $attr;
		};
		add_filter( 'wp_get_attachment_image_attributes', $eager_filter );

		ob_start();
		if ( function_exists( 'woocommerce_product_loop_start' ) ) {
			woocommerce_product_loop_start();
		} else {
			echo '<ul class="products columns-4">';
		}
		while ( $query->have_posts() ) {
			$query->the_post();
			if ( function_exists( 'wc_get_template_part' ) ) {
				wc_get_template_part( 'content', 'product' );
			} else {
				echo '<li class="product"><a href="' . esc_url( (string) get_permalink() ) . '">' . esc_html( get_the_title() ) . '</a></li>';
			}
		}
		if ( function_exists( 'woocommerce_product_loop_end' ) ) {
			woocommerce_product_loop_end();
		} else {
			echo '</ul>';
		}
		wp_reset_postdata();
		remove_filter( 'wp_get_attachment_image_attributes', $eager_filter );

		return (string) ob_get_clean();
	}

	/**
	 * Factory (OEM) size rows for front and rear: axis label, printed size, construction label and minimum
	 * load/speed index ('' when the catalog does not say).
	 *
	 * @param array<string,mixed> $profile Bike profile.
	 * @return list<array{axis:string,size:string,index:string,const:string}>
	 */
	private static function oem_rows( array $profile ): array {
		$rows = array();
		foreach ( array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR ) as $axis ) {
			foreach ( is_array( $profile[ $axis ] ?? null ) ? $profile[ $axis ] : array() as $canon => $entry ) {
				if ( ! is_array( $entry ) || TireSpecs::FIT_OEM !== ( $entry['type'] ?? '' ) ) {
					continue;
				}
				$load   = isset( $entry['min_load'] ) ? (int) $entry['min_load'] : null;
				$speed  = isset( $entry['min_speed'] ) ? TireSpecs::speed_code_for_rank( (int) $entry['min_speed'] ) : '';
				$rows[] = array(
					'axis'  => TireSpecs::position_label( $axis ),
					'size'  => (string) ( $entry['desig'] ?? $canon ),
					'index' => TireSpecs::format_load_speed( $load, $speed ),
					'const' => self::construction_label( (string) ( $entry['req_const'] ?? '' ) ),
				);
			}
		}
		return $rows;
	}

	/**
	 * Readable construction ("Radial") for a normalized construction key ("radial").
	 *
	 * @param string $construction Normalized key (TireSpecs::CONST_*) or a raw value.
	 */
	private static function construction_label( string $construction ): string {
		switch ( TireSpecs::normalize_construction( $construction ) ) {
			case TireSpecs::CONST_RADIAL:
				return __( 'Radial', 'motored-core' );
			case TireSpecs::CONST_DIAGONAL:
				return __( 'Diagonal', 'motored-core' );
			case TireSpecs::CONST_BELTED:
				return __( 'Belted', 'motored-core' );
		}
		$construction = trim( $construction );
		return '' !== $construction && function_exists( 'mb_convert_case' ) ? mb_convert_case( $construction, MB_CASE_TITLE, 'UTF-8' ) : $construction;
	}

	/**
	 * Renders the OEM factory sizes table; a column no row has data for (index, construction) is left out.
	 *
	 * @param list<array{axis:string,size:string,index:string,const:string}> $rows Rows from oem_rows().
	 */
	private static function render_sizes_table( array $rows ): string {
		if ( empty( $rows ) ) {
			return '';
		}
		$cols = array(
			'axis'  => __( 'Position', 'motored-core' ),
			'size'  => __( 'Factory size', 'motored-core' ),
			'index' => __( 'Minimum index', 'motored-core' ),
			'const' => __( 'Construction', 'motored-core' ),
		);
		foreach ( array( 'index', 'const' ) as $optional ) {
			if ( array() === array_filter( array_column( $rows, $optional ) ) ) {
				unset( $cols[ $optional ] );
			}
		}
		$out = '<div class="motored-bike-sizes__scroll" tabindex="0" role="region" aria-label="' . esc_attr__( 'Factory tire sizes', 'motored-core' ) . '"><table class="motored-bike-sizes__table"><thead><tr>';
		foreach ( $cols as $label ) {
			$out .= '<th>' . esc_html( $label ) . '</th>';
		}
		$out .= '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			$out .= '<tr>';
			foreach ( array_keys( $cols ) as $key ) {
				$cell = '' !== $r[ $key ] ? esc_html( $r[ $key ] ) : '—';
				$out .= '<td>' . ( 'size' === $key ? '<strong>' . $cell . '</strong>' : $cell ) . '</td>';
			}
			$out .= '</tr>';
		}
		return $out . '</tbody></table></div>';
	}

	/**
	 * Extracts unique OEM tire designations for one axis.
	 *
	 * @param array<string,mixed> $axis_map Profile front/rear map.
	 * @return list<string>
	 */
	private static function extract_oem_list( array $axis_map ): array {
		$list = array();
		foreach ( $axis_map as $canon => $entry ) {
			if ( is_array( $entry ) && TireSpecs::FIT_OEM === ( $entry['type'] ?? '' ) ) {
				$list[] = (string) ( $entry['desig'] ?? $canon );
			}
		}
		return array_values( array_unique( array_filter( $list ) ) );
	}

	/**
	 * Formats single-line factory tire sizes text for SEO meta descriptions and FAQs.
	 *
	 * @param array<int,string> $oem_front Front OEM sizes.
	 * @param array<int,string> $oem_rear  Rear OEM sizes.
	 */
	private static function format_oem_summary( array $oem_front, array $oem_rear ): string {
		$parts = array();
		if ( ! empty( $oem_front ) ) {
			$parts[] = TireSpecs::position_label( TireSpecs::POS_FRONT ) . ' ' . implode( ' / ', $oem_front );
		}
		if ( ! empty( $oem_rear ) ) {
			$parts[] = TireSpecs::position_label( TireSpecs::POS_REAR ) . ' ' . implode( ' / ', $oem_rear );
		}
		if ( empty( $parts ) ) {
			return '';
		}
		return __( 'Factory sizes:', 'motored-core' ) . ' ' . implode( ', ', $parts );
	}

	/**
	 * Summarizes compatible in-stock products (count, min price, OG image and ItemList entries).
	 *
	 * The IDs come from Availability::ids() (already filtered and primed in this request), so the availability rule
	 * is not evaluated a second time per product.
	 *
	 * @param array<int,int> $product_ids Ordered AVAILABLE product IDs.
	 * @return array{in_stock_count:int,min_price:float|null,og_image:string,og_image_id:int,items:list<array{name:string,url:string}>,brands:list<string>}
	 */
	private static function summarize_products( array $product_ids ): array {
		$out = array(
			'in_stock_count' => 0,
			'min_price'      => null,
			'og_image'       => '',
			'og_image_id'    => 0,
			'items'          => array(),
			'brands'         => array(),
		);
		if ( empty( $product_ids ) || ! function_exists( 'wc_get_product' ) ) {
			return $out;
		}
		foreach ( $product_ids as $pid ) {
			$product = wc_get_product( $pid );
			if ( ! $product instanceof \WC_Product ) {
				continue;
			}
			++$out['in_stock_count'];
			$price = (float) wc_get_price_to_display( $product );
			if ( $price > 0 && ( null === $out['min_price'] || $price < $out['min_price'] ) ) {
				$out['min_price'] = $price;
			}
			if ( '' === $out['og_image'] && function_exists( 'wp_get_attachment_image_url' ) ) {
				$img_id = (int) $product->get_image_id();
				if ( $img_id > 0 ) {
					$img = wp_get_attachment_image_url( $img_id, 'large' );
					if ( is_string( $img ) && '' !== $img ) {
						$out['og_image']    = $img;
						$out['og_image_id'] = $img_id;
					}
				}
			}
			if ( count( $out['items'] ) < 12 ) {
				$out['items'][] = array(
					'name' => $product->get_name(),
					'url'  => (string) get_permalink( $pid ),
				);
				foreach ( AttributeHooks::product_brand_names( (int) $pid ) as $brand ) {
					$out['brands'][ $brand ] = true;
				}
			}
		}
		$out['brands'] = array_slice( array_keys( $out['brands'] ), 0, 4 );
		return $out;
	}

	/**
	 * Best-fit in-stock, priced products of one axis, in match order (excluding an optional current product).
	 * Bounded to PAIR_CANDIDATES products: enough to find a same-brand set without loading the whole list.
	 *
	 * @param array<int,int> $product_ids Ordered compatible IDs.
	 * @param int            $exclude_id  Product ID to exclude.
	 * @return list<array{id:int,name:string,url:string,price:float,brand:string,image:string}>
	 */
	private static function pair_candidates( array $product_ids, int $exclude_id = 0 ): array {
		$out = array();
		if ( empty( $product_ids ) || ! function_exists( 'wc_get_product' ) ) {
			return $out;
		}
		foreach ( $product_ids as $pid ) {
			if ( $pid === $exclude_id ) {
				continue;
			}
			$product = wc_get_product( $pid );
			if ( ! Availability::is_available( $product ) ) {
				continue;
			}
			$price = (float) wc_get_price_to_display( $product );
			if ( $price <= 0 ) {
				continue;
			}
			$brands = AttributeHooks::product_brand_names( (int) $pid );
			$out[]  = array(
				'id'    => (int) $pid,
				'name'  => $product->get_name(),
				'url'   => (string) get_permalink( $pid ),
				'price' => $price,
				'brand' => (string) ( $brands[0] ?? '' ),
				'image' => $product->get_image_id() ? (string) $product->get_image( 'woocommerce_thumbnail', array( 'class' => 'motored-bike-pair__img' ) ) : '',
			);
			if ( count( $out ) >= self::PAIR_CANDIDATES ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Builds data-driven FAQ entries (rendered visibly AND emitted as FAQPage JSON-LD).
	 *
	 * @param string              $display   Motorcycle display label.
	 * @param array<int,string>   $oem_front Front OEM sizes.
	 * @param array<int,string>   $oem_rear  Rear OEM sizes.
	 * @param bool                $has_pair  Whether both front and rear products are available.
	 * @param bool                $has_kits  Whether combo kits are available.
	 * @param array<string,mixed> $summary Stock summary (in_stock_count, min_price, brands).
	 * @return list<array{q:string,a:string}>
	 */
	private static function build_faq( string $display, array $oem_front, array $oem_rear, bool $has_pair, bool $has_kits, array $summary = array() ): array {
		$faq      = array();
		$size_txt = self::format_oem_summary( $oem_front, $oem_rear );
		// The question shoppers actually type ("qué cubiertas van en la …"), answered in one self-contained paragraph
		// that search engines and AI answers can quote as is.
		$answer = trim( self::fitment_sentence( $display, $oem_front, $oem_rear ) . ' ' . self::stock_sentence( $summary, true ) );
		if ( '' !== $answer ) {
			$faq[] = array(
				'q' => sprintf(
					/* translators: %s: motorcycle model display name. */
					__( 'Which tires fit the %s?', 'motored-core' ),
					$display
				),
				'a' => $answer,
			);
		}
		if ( '' !== $size_txt ) {
			$faq[] = array(
				'q' => sprintf(
					/* translators: %s: motorcycle model display name. */
					__( 'What tire size does the %s use?', 'motored-core' ),
					$display
				),
				'a' => $size_txt . '. ' . CompatConfig::disclaimer(),
			);
		}
		$faq[] = array(
			'q' => __( 'Can I use an equivalent or alternative tire size?', 'motored-core' ),
			'a' => __( 'Yes. Besides the original (OEM) size, this page lists approved alternative sizes validated for this model and dimensional equivalents: all keep the rim diameter and a load index and speed rating equal to or above the factory specification.', 'motored-core' ),
		);
		$faq[] = array(
			'q' => __( 'Do you sell the complete front and rear tire set?', 'motored-core' ),
			'a' => ( $has_pair || $has_kits )
				? __( 'Yes, you can combine a compatible front and rear tire or choose a ready-to-fit kit listed on this page.', 'motored-core' )
				: __( 'Availability varies by axle; if one axle is currently out of stock, you can leave your contact on this page to be notified as soon as it arrives.', 'motored-core' ),
		);
		$faq[] = array(
			'q' => __( 'How do I know if a tire fits my exact year and version?', 'motored-core' ),
			'a' => __( 'Check the sidewall markings on your current tires and compare them with the factory sizes on this page, or save your motorcycle in My Garage to see compatibility badges across the store.', 'motored-core' ),
		);
		return $faq;
	}

	/**
	 * "The Benelli TRK 251 (2019+) uses a 110/70R17 front tire and a 150/60R17 rear tire from the factory." ('' without
	 * factory sizes). Plain text: callers escape it.
	 *
	 * @param string            $display   Motorcycle display label.
	 * @param array<int,string> $oem_front Front OEM sizes.
	 * @param array<int,string> $oem_rear  Rear OEM sizes.
	 */
	private static function fitment_sentence( string $display, array $oem_front, array $oem_rear ): string {
		$front = implode( ' / ', $oem_front );
		$rear  = implode( ' / ', $oem_rear );
		if ( '' !== $front && '' !== $rear ) {
			/* translators: 1: motorcycle, 2: front tire size(s), 3: rear tire size(s). */
			return sprintf( __( 'The %1$s uses a %2$s front tire and a %3$s rear tire from the factory.', 'motored-core' ), $display, $front, $rear );
		}
		if ( '' !== $front ) {
			/* translators: 1: motorcycle, 2: front tire size(s). */
			return sprintf( __( 'The %1$s uses a %2$s front tire from the factory.', 'motored-core' ), $display, $front );
		}
		if ( '' !== $rear ) {
			/* translators: 1: motorcycle, 2: rear tire size(s). */
			return sprintf( __( 'The %1$s uses a %2$s rear tire from the factory.', 'motored-core' ), $display, $rear );
		}
		return '';
	}

	/**
	 * Stock line of the direct answer: "We have 12 compatible tires in stock, from $ 85.000." (+ the tire brands when
	 * asked), or the "leave your contact" line when nothing is in stock. Plain text: callers escape it.
	 *
	 * @param array<string,mixed> $summary     Stock summary (in_stock_count, min_price, brands).
	 * @param bool                $with_brands Whether to name the tire brands in stock.
	 */
	private static function stock_sentence( array $summary, bool $with_brands = false ): string {
		$count = (int) ( $summary['in_stock_count'] ?? 0 );
		if ( $count <= 0 ) {
			return __( 'There are no compatible tires in stock right now: leave your contact on this page and we will let you know when they arrive.', 'motored-core' );
		}
		$min = $summary['min_price'] ?? null;
		if ( null !== $min && (float) $min > 0 ) {
			/* translators: 1: number of compatible tires in stock, 2: lowest price. */
			$line = sprintf( _n( 'We have %1$s compatible tire in stock, from %2$s.', 'We have %1$s compatible tires in stock, from %2$s.', $count, 'motored-core' ), number_format_i18n( $count ), html_entity_decode( self::format_price( (float) $min ), ENT_QUOTES, 'UTF-8' ) );
		} else {
			/* translators: %s: number of compatible tires in stock. */
			$line = sprintf( _n( 'We have %s compatible tire in stock.', 'We have %s compatible tires in stock.', $count, 'motored-core' ), number_format_i18n( $count ) );
		}
		$brands = $with_brands ? array_values( array_filter( array_map( 'strval', (array) ( $summary['brands'] ?? array() ) ) ) ) : array();
		if ( ! empty( $brands ) ) {
			/* translators: %s: comma-separated tire brands. */
			$line .= ' ' . sprintf( __( 'Brands available: %s.', 'motored-core' ), implode( ', ', $brands ) );
		}
		return $line;
	}

	/**
	 * Breadcrumb trail of a motorcycle page (Home > Tires by motorcycle > Brand > Motorcycle), shared by the visible
	 * `head` part and the BreadcrumbList JSON-LD so both always agree.
	 *
	 * @param string                              $display    Motorcycle display label.
	 * @param string                              $brand_name Brand name.
	 * @param string                              $permalink  Current page URL.
	 * @param array{label:string,url:string}|null $brand_link Brand hub link.
	 * @return list<array{name:string,url:string}>
	 */
	private static function breadcrumbs( string $display, string $brand_name, string $permalink, ?array $brand_link ): array {
		$archive = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( PostType::POST_TYPE ) : home_url( '/' . Config::base_slug() . '/' );
		$crumbs  = array(
			array(
				'name' => __( 'Home', 'motored-core' ),
				'url'  => home_url( '/' ),
			),
			array(
				'name' => __( 'Tires by motorcycle', 'motored-core' ),
				'url'  => $archive,
			),
		);
		if ( null !== $brand_link ) {
			$crumbs[] = array(
				'name' => $brand_name,
				'url'  => $brand_link['url'],
			);
		}
		$crumbs[] = array(
			'name' => $display,
			'url'  => $permalink,
		);
		return $crumbs;
	}

	/**
	 * Builds JSON-LD nodes: BreadcrumbList, CollectionPage (linked to ItemList with Thing subject, never Motorcycle/Product),
	 * ItemList, and optional FAQPage.
	 *
	 * @param string                              $display    Motorcycle display label.
	 * @param string                              $brand_name Brand name.
	 * @param string                              $model_name Model name.
	 * @param string                              $permalink  Current page URL.
	 * @param list<array{name:string,url:string}> $crumbs     Breadcrumb trail (see breadcrumbs()).
	 * @param list<array{name:string,url:string}> $items      Compatible products.
	 * @param list<array{q:string,a:string}>      $faq        Visible FAQ entries.
	 * @return list<array<string,mixed>>
	 */
	private static function build_schema( string $display, string $brand_name, string $model_name, string $permalink, array $crumbs, array $items, array $faq ): array {
		$elements = array();
		foreach ( $crumbs as $i => $crumb ) {
			$elements[] = array(
				'@type'    => 'ListItem',
				'position' => $i + 1,
				'name'     => $crumb['name'],
				'item'     => $crumb['url'],
			);
		}

		$page_node = array(
			'@type'      => 'CollectionPage',
			'@id'        => $permalink . '#webpage',
			'name'       => $display,
			'url'        => $permalink,
			'isPartOf'   => array( '@id' => home_url( '/' ) . '#website' ),
			'breadcrumb' => array( '@id' => $permalink . '#breadcrumb' ),
			'about'      => array(
				'@type' => 'Thing',
				'name'  => trim( $brand_name . ' ' . $model_name ),
			),
		);
		if ( ! empty( $items ) ) {
			$page_node['mainEntity'] = array( '@id' => $permalink . '#itemlist' );
		}

		$nodes = array(
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $permalink . '#breadcrumb',
				'itemListElement' => $elements,
			),
			$page_node,
		);

		if ( ! empty( $items ) ) {
			$list_elements = array();
			foreach ( $items as $i => $item ) {
				$list_elements[] = array(
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => $item['name'],
					'url'      => $item['url'],
				);
			}
			$nodes[] = array(
				'@type'           => 'ItemList',
				'@id'             => $permalink . '#itemlist',
				'itemListElement' => $list_elements,
			);
		}

		if ( ! empty( $faq ) ) {
			$entities = array();
			foreach ( $faq as $row ) {
				$entities[] = array(
					'@type'          => 'Question',
					'name'           => $row['q'],
					'acceptedAnswer' => array(
						'@type' => 'Answer',
						'text'  => $row['a'],
					),
				);
			}
			$nodes[] = array(
				'@type'      => 'FAQPage',
				'@id'        => $permalink . '#faq',
				'mainEntity' => $entities,
			);
		}

		return $nodes;
	}

	/**
	 * Resolves sibling signature pages for the same model_id (`¿Es tu versión?`).
	 *
	 * @param int $post_id Current bike post ID.
	 * @return list<array{label:string,url:string}>
	 */
	private static function sibling_pages( int $post_id ): array {
		$model_id = (int) get_post_meta( $post_id, BikePageSync::META_MODEL_ID, true );
		if ( $model_id <= 0 ) {
			return array();
		}
		// Bike pages change only through BikePageSync / manual edits, which bump the catalog bucket.
		return CompatCache::remember(
			'bike_siblings_' . $post_id . '_' . $model_id,
			static function () use ( $post_id, $model_id ): array {
				return self::query_sibling_pages( $post_id, $model_id );
			}
		);
	}

	/**
	 * Uncached body of sibling_pages().
	 *
	 * @param int $post_id  Current post ID (excluded).
	 * @param int $model_id Catalog model ID.
	 * @return list<array{label:string,url:string}>
	 */
	private static function query_sibling_pages( int $post_id, int $model_id ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->postmeta ) ) {
			return array();
		}
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, pm_yr.meta_value AS years_label
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm_mod ON pm_mod.post_id = p.ID AND pm_mod.meta_key = %s
				LEFT JOIN {$wpdb->postmeta} pm_yr ON pm_yr.post_id = p.ID AND pm_yr.meta_key = %s
				WHERE p.post_type = %s AND p.post_status = 'publish' AND pm_mod.meta_value = %s AND p.ID != %d
				ORDER BY p.post_title ASC",
				BikePageSync::META_MODEL_ID,
				BikePageSync::META_YEARS_LABEL,
				PostType::POST_TYPE,
				(string) $model_id,
				$post_id
			),
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$pid  = (int) $row['ID'];
			$link = function_exists( 'get_permalink' ) ? get_permalink( $pid ) : '';
			if ( is_string( $link ) && '' !== $link ) {
				$lbl   = trim( (string) ( $row['years_label'] ?? '' ) );
				$out[] = array(
					'label' => '' !== $lbl ? $lbl : get_the_title( $pid ),
					'url'   => $link,
				);
			}
		}
		return $out;
	}

	/**
	 * Resolves the brand taxonomy hub link for a bike post.
	 *
	 * @param int    $post_id    Post ID.
	 * @param string $brand_name Brand name.
	 * @return array{label:string,url:string}|null
	 */
	private static function brand_hub_link( int $post_id, string $brand_name ): ?array {
		if ( $post_id <= 0 || ! function_exists( 'wp_get_post_terms' ) || ! function_exists( 'get_term_link' ) ) {
			return null;
		}
		$terms = wp_get_post_terms( $post_id, PostType::BRAND_TAXONOMY );
		if ( ! is_array( $terms ) || empty( $terms ) || ! $terms[0] instanceof \WP_Term ) {
			return null;
		}
		$url = get_term_link( $terms[0] );
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		return array(
			'label' => sprintf(
				/* translators: %s: brand name. */
				__( 'All %s motorcycles', 'motored-core' ),
				$brand_name
			),
			'url'   => $url,
		);
	}

	/**
	 * Canonical keys (`120/70-17`) of the OEM sizes of one axis: the catalog stores sizes by canonical, while
	 * extract_oem_list() returns the printed designation (`120/70ZR17`) for display.
	 *
	 * @param array<string,mixed> $axis_map Profile front/rear map.
	 * @return list<string>
	 */
	private static function extract_oem_canonicals( array $axis_map ): array {
		$list = array();
		foreach ( $axis_map as $canon => $entry ) {
			if ( is_array( $entry ) && TireSpecs::FIT_OEM === ( $entry['type'] ?? '' ) && '' !== (string) $canon ) {
				$list[] = (string) $canon;
			}
		}
		return array_values( array_unique( $list ) );
	}

	/**
	 * Finds up to 8 other motorcycles with a page that share the OEM sizes of this one: the ones sharing more sizes
	 * first (same front AND rear before a single axle), then newer models, never the same model again. Cached in the
	 * catalog bucket, which catalog edits and manual page changes bump.
	 *
	 * @param int               $post_id Current post ID.
	 * @param string            $label   Current "Brand Model" label (excluded).
	 * @param array<int,string> $canons  Canonical OEM sizes of both axles.
	 * @return list<array{label:string,url:string}>
	 */
	private static function other_bikes_same_size( int $post_id, string $label, array $canons ): array {
		global $wpdb;
		$canons = array_values( array_unique( array_filter( $canons ) ) );
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || empty( $canons ) ) {
			return array();
		}
		sort( $canons );
		$key = 'bike_others_' . $post_id . '_' . md5( $label . '|' . implode( ',', $canons ) );
		return CompatCache::remember(
			$key,
			static function () use ( $post_id, $label, $canons ): array {
				return self::query_other_bikes( $post_id, $label, $canons );
			}
		);
	}

	/**
	 * Uncached body of other_bikes_same_size().
	 *
	 * @param int               $post_id Current post ID.
	 * @param string            $label   Current "Brand Model" label (excluded).
	 * @param array<int,string> $canons  Canonical OEM sizes.
	 * @return list<array{label:string,url:string}>
	 */
	private static function query_other_bikes( int $post_id, string $label, array $canons ): array {
		global $wpdb;
		$size_ids = array();
		foreach ( $canons as $canon ) {
			$size = CatalogRepository::find_size_by_canonical( $canon );
			if ( null !== $size ) {
				$size_ids[] = (int) $size['id'];
			}
		}
		if ( empty( $size_ids ) ) {
			return array();
		}
		$f            = CatalogRepository::fitments_table();
		$v            = CatalogRepository::versions_table();
		$m            = CatalogRepository::models_table();
		$b            = CatalogRepository::brands_table();
		$placeholders = implode( ',', array_fill( 0, count( $size_ids ), '%d' ) ); // One %d per size ID.
		$rows         = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT v.slug, b.name AS brand_name, m.name AS model_name, COUNT( DISTINCT f.size_id ) AS shared, MAX( v.year_from ) AS newest
				FROM {$f} f
				INNER JOIN {$v} v ON v.id = f.version_id
				INNER JOIN {$m} m ON m.id = v.model_id
				INNER JOIN {$b} b ON b.id = m.brand_id
				WHERE f.size_id IN ({$placeholders}) AND f.fit_type = 'oem' AND v.status = 'published'
				GROUP BY v.id, v.slug, b.name, m.name
				ORDER BY shared DESC, newest DESC, b.name ASC, m.name ASC
				LIMIT 60",
				...$size_ids
			),
			ARRAY_A
		);
		$urls         = HubLinks::version_slug_url_map();
		$current_url  = $post_id > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '';
		$seen_urls    = array( $current_url => true );
		$seen_labels  = array( strtolower( $label ) => true );
		$out          = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$u        = $urls[ (string) $row['slug'] ] ?? '';
			$row_name = trim( (string) $row['brand_name'] . ' ' . (string) $row['model_name'] );
			if ( '' === $u || isset( $seen_urls[ $u ] ) || isset( $seen_labels[ strtolower( $row_name ) ] ) ) {
				continue;
			}
			$seen_urls[ $u ]                        = true;
			$seen_labels[ strtolower( $row_name ) ] = true;
			$out[]                                  = array(
				'label' => $row_name,
				'url'   => $u,
			);
			if ( count( $out ) >= 8 ) {
				break;
			}
		}
		return $out;
	}

	/**
	 * Resolves links to Stage-6 dimension pages when enabled.
	 *
	 * @param array<int,string> $sizes Canonical/printed sizes.
	 * @return list<array{label:string,url:string}>
	 */
	private static function size_page_links( array $sizes ): array {
		$out = array();
		foreach ( array_unique( $sizes ) as $sz ) {
			$url = (string) apply_filters( 'motored_compat_size_page_url', '', $sz );
			if ( '' !== $url ) {
				$out[] = array(
					'label' => $sz,
					'url'   => $url,
				);
			}
		}
		return $out;
	}

	/**
	 * "Up to N interest-free installments": the most installments of an active card plan without surcharge.
	 */
	private static function installment_label(): string {
		if ( ! PaymentPlansConfig::enabled() ) {
			return '';
		}
		$max = 0;
		foreach ( PaymentPlansConfig::plans()->active() as $plan ) {
			if ( Plan::TYPE_CASH !== $plan->type && $plan->pct <= 0.0 && $plan->max_installments > $max ) {
				$max = $plan->max_installments;
			}
		}
		if ( $max <= 1 ) {
			return '';
		}
		return sprintf(
			/* translators: %d: maximum interest-free installments. */
			__( 'Up to %d interest-free installments', 'motored-core' ),
			$max
		);
	}

	/**
	 * `<title>` for a bike page: keyword first, keeping `| Motored` whenever possible within SEO_TITLE_MAX (65 chars).
	 *
	 * 1. "Cubiertas para Benelli TRK 502 (2017+) | Medidas y Precios | Motored"
	 * 2. "Cubiertas para Benelli TRK 502 (2017+) | Motored"
	 * 3. "Cubiertas para Benelli TRK 502 | Motored"
	 * 4. "Cubiertas para Benelli TRK 502" (last-resort fallback for very long model names)
	 *
	 * @param string $display   Brand + model + year range.
	 * @param string $site_name Site name.
	 * @param string $separator Title separator (`|` by default).
	 * @param string $base_name Brand + model without year range (auto-derived when empty).
	 */
	public static function seo_title( string $display, string $site_name, string $separator = '|', string $base_name = '' ): string {
		$display   = trim( $display );
		$site_name = trim( $site_name );
		$sep       = '' !== trim( $separator ) ? trim( $separator ) : '|';
		$base_name = '' !== trim( $base_name ) ? trim( $base_name ) : self::strip_years_suffix( $display );
		/* translators: %s: brand + model (+ optional year range). */
		$full_lead  = sprintf( __( 'Tires for %s', 'motored-core' ), $display );
		$short_lead = '' !== $base_name && $base_name !== $display
			/* translators: %s: brand + model. */
			? sprintf( __( 'Tires for %s', 'motored-core' ), $base_name )
			: '';
		$topic = __( 'Sizes and Prices', 'motored-core' );

		$candidates = array();
		if ( '' !== $site_name ) {
			$candidates[] = $full_lead . ' ' . $sep . ' ' . $topic . ' ' . $sep . ' ' . $site_name;
			$candidates[] = $full_lead . ' ' . $sep . ' ' . $site_name;
			if ( '' !== $short_lead ) {
				$candidates[] = $short_lead . ' ' . $sep . ' ' . $site_name;
			}
		} else {
			$candidates[] = $full_lead . ' ' . $sep . ' ' . $topic;
			$candidates[] = $full_lead;
			if ( '' !== $short_lead ) {
				$candidates[] = $short_lead;
			}
		}
		foreach ( $candidates as $title ) {
			if ( self::text_length( $title ) <= self::SEO_TITLE_MAX ) {
				return $title;
			}
		}
		return '' !== $short_lead ? $short_lead : $full_lead;
	}

	/**
	 * Meta description <= 155 chars using real OEM sizes, in-stock count and lowest price (never claims stock when 0).
	 *
	 * @param string     $display   Brand + model + year range.
	 * @param string     $size_desc Factory sizes summary fallback ('' when unknown).
	 * @param int        $count     Available compatible products.
	 * @param float|null $min_price Lowest real display price (null when unavailable).
	 * @param string     $front_str Front OEM size string (e.g. "120/70ZR17").
	 * @param string     $rear_str  Rear OEM size string (e.g. "160/60ZR17").
	 */
	public static function seo_description( string $display, string $size_desc, int $count, ?float $min_price = null, string $front_str = '', string $rear_str = '' ): string {
		$display   = trim( $display );
		$base_name = self::strip_years_suffix( $display );
		$sizes     = self::compact_sizes_phrase( $front_str, $rear_str, $size_desc );
		$shipping  = __( 'Shipping nationwide.', 'motored-core' );

		if ( $count <= 0 ) {
			$candidates = array();
			foreach ( array_unique( array( $display, $base_name ) ) as $name ) {
				if ( '' === $name ) {
					continue;
				}
				if ( '' !== $sizes ) {
					$candidates[] = sprintf(
						/* translators: 1: motorcycle name, 2: factory tire sizes. */
						__( 'Tires for %1$s: %2$s. Check compatible options with shipping nationwide.', 'motored-core' ),
						$name,
						$sizes
					);
				}
				$candidates[] = sprintf(
					/* translators: %s: motorcycle name. */
					__( 'Tires for %s. Check compatible options with shipping nationwide.', 'motored-core' ),
					$name
				);
			}
			foreach ( $candidates as $candidate ) {
				if ( self::text_length( $candidate ) <= self::SEO_DESC_MAX ) {
					return $candidate;
				}
			}
			return self::trim_desc( $candidates[0] ?? '' );
		}

		$price_part = null !== $min_price && $min_price > 0
			/* translators: %s: lowest formatted price. */
			? ' ' . sprintf( __( 'from %s', 'motored-core' ), self::plain_price( $min_price ) )
			: '';
		$stock_full = sprintf(
			/* translators: 1: product count, 2: optional " from $X" suffix. */
			_n( '%1$d compatible option in stock%2$s.', '%1$d compatible options in stock%2$s.', $count, 'motored-core' ),
			$count,
			$price_part
		);
		$stock_short = sprintf(
			/* translators: 1: product count, 2: optional " from $X" suffix. */
			_n( '%1$d option in stock%2$s.', '%1$d options in stock%2$s.', $count, 'motored-core' ),
			$count,
			$price_part
		);

		$candidates = array();
		foreach ( array_unique( array( $display, $base_name ) ) as $name ) {
			if ( '' === $name ) {
				continue;
			}
			$lead = '' !== $sizes
				/* translators: 1: motorcycle name, 2: factory tire sizes. */
				? sprintf( __( 'Tires for %1$s: %2$s.', 'motored-core' ), $name, $sizes )
				/* translators: %s: motorcycle name. */
				: sprintf( __( 'Tires for %s.', 'motored-core' ), $name );
			$candidates[] = $lead . ' ' . $stock_full . ' ' . $shipping;
			$candidates[] = $lead . ' ' . $stock_short . ' ' . $shipping;
			$candidates[] = $lead . ' ' . $stock_short;
		}
		if ( '' !== $sizes ) {
			/* translators: 1: motorcycle name, 2: factory tire sizes. */
			$candidates[] = sprintf( __( 'Tires for %1$s: %2$s.', 'motored-core' ), '' !== $base_name ? $base_name : $display, $sizes );
		}
		foreach ( $candidates as $candidate ) {
			if ( self::text_length( $candidate ) <= self::SEO_DESC_MAX ) {
				return $candidate;
			}
		}
		return self::trim_desc( $candidates[0] ?? '' );
	}

	/**
	 * Removes a trailing " (2017+)" year range suffix from a bike display label.
	 *
	 * @param string $display Display label.
	 */
	private static function strip_years_suffix( string $display ): string {
		$clean = preg_replace( '/\s*\([^)]*\)\s*$/u', '', trim( $display ) );
		return is_string( $clean ) && '' !== trim( $clean ) ? trim( $clean ) : trim( $display );
	}

	/**
	 * Compact OEM size phrase ("delantera 120/70ZR17 y trasera 160/60ZR17").
	 *
	 * @param string $front_str Front OEM size(s).
	 * @param string $rear_str  Rear OEM size(s).
	 * @param string $fallback  Fallback summary string.
	 */
	private static function compact_sizes_phrase( string $front_str, string $rear_str, string $fallback ): string {
		$front_str = trim( $front_str );
		$rear_str  = trim( $rear_str );
		if ( '' !== $front_str && '' !== $rear_str ) {
			/* translators: 1: front tire size, 2: rear tire size. */
			return sprintf( __( 'front %1$s and rear %2$s', 'motored-core' ), $front_str, $rear_str );
		}
		if ( '' !== $front_str ) {
			/* translators: %s: front tire size. */
			return sprintf( __( 'front %s', 'motored-core' ), $front_str );
		}
		if ( '' !== $rear_str ) {
			/* translators: %s: rear tire size. */
			return sprintf( __( 'rear %s', 'motored-core' ), $rear_str );
		}
		return rtrim( trim( $fallback ), '.' );
	}

	/**
	 * Trims a description on a word boundary to fit SEO_DESC_MAX.
	 *
	 * @param string $text Raw description.
	 */
	private static function trim_desc( string $text ): string {
		$text = trim( $text );
		if ( '' === $text || self::text_length( $text ) <= self::SEO_DESC_MAX ) {
			return $text;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, self::SEO_DESC_MAX - 1, 'UTF-8' ) : substr( $text, 0, self::SEO_DESC_MAX - 1 );
		$pos = strrpos( $cut, ' ' );
		return rtrim( false !== $pos ? substr( $cut, 0, $pos ) : $cut, ' ,.·;:-' ) . '…';
	}

	/**
	 * Formats a price as plain single-line text with regular spaces (never NBSP).
	 *
	 * @param float $amount Numeric price.
	 */
	private static function plain_price( float $amount ): string {
		$raw = self::format_price( $amount );
		$out = preg_replace( '/\x{00A0}+|\s+/u', ' ', html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) );
		return is_string( $out ) ? trim( $out ) : trim( $raw );
	}

	/**
	 * Character length (multibyte-safe when mbstring is available).
	 *
	 * @param string $text Text.
	 */
	private static function text_length( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Formats a price cleanly using WooCommerce if loaded.
	 *
	 * @param float $amount Numeric price.
	 */
	private static function format_price( float $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			return wp_strip_all_tags( (string) wc_price( $amount ) );
		}
		return '$' . number_format( $amount, 0, ',', '.' );
	}

	/**
	 * Resets per-request memos (for unit tests).
	 */
	public static function reset(): void {
		self::$page_data      = array();
		self::$rendered_posts = array();
		self::$lcp_marked     = false;
	}
}
