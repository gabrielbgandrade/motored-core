<?php
/**
 * Public PHP API for the store theme (engine/skin contract).
 *
 * @package Motored\Core
 */

namespace Motored\Core;

use Motored\Core\Modules\MiGarage\GarageAssets;

defined( 'ABSPATH' ) || exit;

/**
 * The only plugin class a theme may call (see docs/THEME-CONTRACT.md). It is autoloaded on first use, so it
 * costs nothing on requests where the theme does not call it. Themes check `class_exists( '\Motored\Core\Api' )`
 * first and must degrade when it is missing. Everything else in the plugin is private to the plugin.
 */
final class Api {

	/**
	 * Contract version. Bump the minor for additions, the major for breaking changes
	 * (and update docs/THEME-CONTRACT.md plus the theme in the same change).
	 */
	public const CONTRACT = '2.26';

	/**
	 * The current page's configured WhatsApp button target, empty when hidden.
	 */
	public static function whatsapp_url(): string {
		return (string) apply_filters( 'motored_whatsapp_url', '' );
	}

	/**
	 * Whether the given contract major version is the one this plugin implements.
	 *
	 * @param string $major Major version the theme was written for (e.g. '1').
	 */
	public static function supports( string $major ): bool {
		return strtok( self::CONTRACT, '.' ) === $major;
	}

	/**
	 * Mounts the full-screen tire finder for a theme element carrying `[data-motored-search-open]` (2.3), exactly
	 * like `do_action( 'motored_search_trigger' )`, and tells whether it is available. False where the plugin
	 * mounts nothing (module off, checkout, AJAX fragments, after the footer): the theme then keeps its plain
	 * search instead of a trigger for a dialog that does not exist. Idempotent within a request.
	 */
	public static function search_finder(): bool {
		return \Motored\Core\Modules\CatalogFilters\SearchFinder::mount();
	}

	/**
	 * Mi Garage URL for the current visitor ('' when WooCommerce cannot build one).
	 */
	public static function garage_url(): string {
		return GarageAssets::garage_url();
	}

	/**
	 * Plain values of the catalog filters active in this request, in the order of the sidebar chips
	 * (e.g. "Michelin", "Rodado 17", "En stock"), for catalog headings. Empty when no filter is active or the
	 * catalog filters are off.
	 *
	 * @return list<string>
	 */
	public static function active_filter_labels(): array {
		return \Motored\Core\Modules\CatalogFilters\FilterRenderer::active_labels();
	}

	/**
	 * What the catalog shows, for its heading (2.12): `moto` (motorcycle label), `size` (complete size "110/70-17"),
	 * `kit` (kit size pair label), `search` (product search text) and `labels` (values of the other active filters,
	 * e.g. "Delantera", "Pirelli"). Empty strings / array when the catalog filters are off or nothing applies.
	 *
	 * @return array{heading:string,moto:string,size:string,kit:string,search:string,labels:list<string>,in_stock:int,out_of_stock:int}
	 */
	public static function catalog_subject(): array {
		return \Motored\Core\Modules\CatalogFilters\FilterRenderer::catalog_subject();
	}

	/**
	 * Contextual link to front + rear kits matching the currently filtered single tire size, or null when not applicable.
	 *
	 * @return array{label:string,url:string,count:int}|null
	 */
	public static function catalog_kits_hint(): ?array {
		return \Motored\Core\Modules\CatalogFilters\FilterRenderer::current_kits_hint();
	}

	/**
	 * Riding style tiles for the catalog (2.12): the `pa_uso` values ("Trail / Adventure", "Sport / Pista"…) found in
	 * the current results, each with `count`, `active` and the `url` that toggles it (several can be on). Empty when
	 * the catalog filters are off or this is not a catalog page. A theme printing them declares
	 * `add_theme_support( 'motored-usage-tiles' )` so the filter sidebar leaves out its own "Uso" group.
	 *
	 * @return list<array{slug:string,label:string,count:int,active:bool,url:string}>
	 */
	public static function usage_tiles(): array {
		return \Motored\Core\Modules\CatalogFilters\FilterRenderer::usage_tiles();
	}

	/**
	 * Short technical title of a tire for product cards (1.5): `size` "160/60R17 69H TL" (kits: "120/70ZR17 +
	 * 160/60ZR17"), `model` "MT60 RS" (may be ''), `kit`. Empty array when the product is not an indexed tire or
	 * compatibility is off; the product name itself never changes. 1.9: `load` {code "69", kg 325} and `speed`
	 * {code "H", kmh 210} of a single tire (empty arrays for kits or missing data).
	 *
	 * @param \WC_Product|int $product Product or product ID.
	 * @return array{size:string,model:string,kit:bool,load:array{code?:string,kg?:int|float},speed:array{code?:string,kmh?:int}}|array{}
	 */
	public static function tire_card( $product ): array {
		$product = is_numeric( $product ) && function_exists( 'wc_get_product' ) ? wc_get_product( (int) $product ) : $product;
		return $product instanceof \WC_Product ? \Motored\Core\Modules\Compatibility\TireCard::for_product( $product ) : array();
	}

	/**
	 * Display name of a product for cards and the product page (2.6): the same standardized name the SEO module
	 * gives search engines, "Cubierta Pirelli 110/80-18 58T TT MT60" / "Kit de cubiertas Metzeler 120/70ZR17 +
	 * 160/60ZR17 Roadtec SE 01" (front size first), built from the tire attributes whatever the catalog name looks
	 * like. Products that are not indexed tires (or with compatibility off) get their plain name. Plain text: the
	 * theme escapes it. The product name itself never changes. Call after init (it translates).
	 *
	 * @param \WC_Product|int $product Product or product ID.
	 */
	public static function product_title( $product ): string {
		$product = is_numeric( $product ) && function_exists( 'wc_get_product' ) ? wc_get_product( (int) $product ) : $product;
		return $product instanceof \WC_Product ? \Motored\Core\Modules\Seo\ProductLabel::label( $product ) : '';
	}

	/**
	 * Catalog motorcycle bar (1.7): with `?moto=` the active-bike bar (`.motored-compat-bar`), otherwise the
	 * cache-safe Mi Garage CTA mount (`.motored-garage-cta`); '' when it does not apply. Printed once per request:
	 * a theme that prints it above the catalog (before the loop) takes it from its default place above the grid.
	 */
	public static function active_bike_bar(): string {
		return \Motored\Core\Modules\Compatibility\Storefront::active_bike_bar_html();
	}

	/**
	 * Values of the current motorcycle page for a page builder's own elements (1.33): `{moto}`, `{marca}`,
	 * `{modelo}`, `{anos}`, `{medidas}`, `{stock}`, `{precio_desde}`, `{cuotas}`, `{catalogo_url}`, `{url}`.
	 * Raw values (the theme escapes them where it prints them). Empty array outside a motorcycle page, unless the
	 * theme previews one through `motored_bike_page_preview` (then the preview motorcycle's values).
	 *
	 * @param int $post_id Motorcycle page ID (0 = the queried page).
	 * @return array<string,string>
	 */
	public static function bike_page_tokens( int $post_id = 0 ): array {
		return \Motored\Core\Modules\BikePages\BikeRenderer::page_tokens( $post_id );
	}

	/**
	 * Public media & editable metadata for a Story (1.25 / 1.28), used by a theme's page builder
	 * to render the story's photo/video as a live 9:16 canvas and edit all story fields directly.
	 *
	 * @param int $story_id Story ID.
	 * @return array{id:int,media_type:string,url:string,poster_url:string,author_name:string,overlay_id:int,overlay_pos:string,caption:string,product_id:int,link_url:string,link_label:string,duration_sec:int,mute_video:bool,is_pinned:bool,never_expires:bool,status:string,sort_order:int}|array{}
	 */
	public static function story_media( int $story_id ): array {
		$story = \Motored\Core\Modules\Stories\StoryRepository::find( $story_id );
		if ( null === $story ) {
			return array();
		}
		$urls = \Motored\Core\Modules\Stories\Storage::media_urls( $story );
		return array(
			'id'            => (int) ( $story['id'] ?? 0 ),
			'media_type'    => (string) ( $story['media_type'] ?? 'image' ),
			'url'           => $urls['file_url'],
			'poster_url'    => $urls['poster_url'],
			'author_name'   => (string) ( $story['author_name'] ?? '' ),
			'overlay_id'    => (int) ( $story['overlay_id'] ?? 0 ),
			'overlay_pos'   => \Motored\Core\Modules\Stories\StoryRepository::sanitize_pos( (string) ( $story['overlay_pos'] ?? 'bottom' ) ),
			'caption'       => (string) ( $story['caption'] ?? '' ),
			'product_id'    => (int) ( $story['product_id'] ?? 0 ),
			'link_url'      => (string) ( $story['link_url'] ?? '' ),
			'link_label'    => (string) ( $story['link_label'] ?? '' ),
			'duration_sec'  => (int) ( $story['duration_sec'] ?? \Motored\Core\Modules\Stories\Config::image_duration() ),
			'mute_video'    => ! empty( $story['mute_video'] ),
			'is_pinned'     => ! empty( $story['is_pinned'] ),
			'never_expires' => ! empty( $story['never_expires'] ),
			'status'        => (string) ( $story['status'] ?? \Motored\Core\Modules\Stories\StoryRepository::STATUS_DRAFT ),
			'sort_order'    => (int) ( $story['sort_order'] ?? 0 ),
		);
	}

	/**
	 * Ensures a Story has its own internal `motored_story` WP post for visual builder editing (1.28)
	 * without creating reusable theme blocks, returning its post ID (0 on failure or without manage_woocommerce).
	 *
	 * @param int $story_id Story ID.
	 */
	public static function story_ensure_canvas_post( int $story_id ): int {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return 0;
		}
		return \Motored\Core\Modules\Stories\StoryPostType::ensure_for_story( $story_id );
	}

	/**
	 * Updates a Story's metadata and status from a visual page builder save (1.28). Needs manage_woocommerce.
	 *
	 * @param int                 $story_id Story ID.
	 * @param array<string,mixed> $fields   Editable story fields (author_name, caption, product_id, link_url, link_label, overlay_pos, is_pinned, never_expires, duration_sec, mute_video, status).
	 */
	public static function story_update_from_builder( int $story_id, array $fields ): bool {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		$existing = \Motored\Core\Modules\Stories\StoryRepository::find( $story_id );
		if ( null === $existing ) {
			return false;
		}
		$was_mute = ! empty( $existing['mute_video'] );
		$ok       = \Motored\Core\Modules\Stories\StoryRepository::update_details( $story_id, $fields, false );
		if ( $ok && 'video' === ( $existing['media_type'] ?? '' ) && ! $was_mute && ! empty( $fields['mute_video'] ) && 0 === (int) ( $existing['attachment_id'] ?? 0 ) ) {
			\Motored\Core\Modules\Stories\MediaProcessor::schedule_video_optimization( $story_id );
		}
		return $ok;
	}

	/**
	 * Links a theme/page-builder overlay post ID to a Story (1.25). Needs manage_woocommerce.
	 *
	 * @param int $story_id   Story ID.
	 * @param int $overlay_id Overlay post ID.
	 */
	public static function story_set_overlay( int $story_id, int $overlay_id ): bool {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return false;
		}
		return \Motored\Core\Modules\Stories\StoryRepository::set_overlay( $story_id, $overlay_id );
	}

	/**
	 * Reusable Story audio tracks from the native Media Library (1.26), keyed by attachment ID.
	 *
	 * @return array<string,string>
	 */
	public static function story_audio_options(): array {
		return \Motored\Core\Modules\Stories\AudioLibrary::options();
	}
}
