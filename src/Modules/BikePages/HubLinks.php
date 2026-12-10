<?php
/**
 * Internal link graph and archive/brand hub integration for BikePages (S1-2, S1-3).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\BikePages;

use Motored\Core\Modules\Compatibility\CompatCache;
use Motored\Core\Modules\Seo\Config as SeoConfig;
use Motored\Core\Modules\Seo\SeoContext;
use Motored\Core\Modules\Seo\SitemapFilters;

defined( 'ABSPATH' ) || exit;

// Cached lookup over wp_posts/wp_postmeta; table names come from $wpdb.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Resolves version slugs -> bike page URLs in O(1) and renders brand/archive hubs.
 */
final class HubLinks {

	/**
	 * Per-request memo of version_slug => permalink.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $slug_url_map = null;

	public const HUB_SHORTCODE = 'motored_bike_hub';

	/**
	 * Registers filter and archive hub hooks.
	 */
	public function register(): void {
		$this->register_url_filter();
		add_action( 'wp', array( $this, 'prepare_hub_seo_context' ) );
		// Classic themes print the archive description; block themes use the plugin hub templates + shortcode.
		add_filter( 'get_the_archive_description', array( $this, 'append_hub_directory' ) );
		add_filter( 'get_the_archive_title', array( $this, 'filter_archive_title' ) );
		add_shortcode( self::HUB_SHORTCODE, array( $this, 'hub_shortcode' ) );
		add_action( 'pre_get_posts', array( $this, 'shape_hub_query' ) );
		add_action( 'template_redirect', array( $this, 'redirect_paged_hub' ) );
	}

	/**
	 * Whether a query is one of the hubs that print their whole directory on one page (`/cubiertas-para/`, brand hubs,
	 * `/medidas/`).
	 *
	 * @param \WP_Query $query Query.
	 */
	private static function is_hub_query( \WP_Query $query ): bool {
		return $query->is_post_type_archive( array( PostType::POST_TYPE, SizePages::POST_TYPE ) ) || $query->is_tax( PostType::BRAND_TAXONOMY );
	}

	/**
	 * Hubs render their directory from the shortcodes, so the main query only needs one post and no row count: no
	 * `max_num_pages`, hence no `rel="next"` and no `/page/N/` duplicates, under any theme.
	 *
	 * @param mixed $query Query.
	 */
	public function shape_hub_query( $query ): void {
		if ( ! $query instanceof \WP_Query || ! $query->is_main_query() || ( function_exists( 'is_admin' ) && is_admin() ) || ! Config::enabled() ) {
			return;
		}
		if ( self::is_hub_query( $query ) ) {
			$query->set( 'posts_per_page', 1 );
			$query->set( 'no_found_rows', true );
		}
	}

	/**
	 * `/page/N/` of a hub (the old blog-style pagination, still in search indexes) moves permanently to the first page.
	 */
	public function redirect_paged_hub(): void {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ! Config::enabled() || ! self::is_hub_query( $wp_query ) || (int) get_query_var( 'paged' ) < 2 ) {
			return;
		}
		$first = $wp_query->is_tax() ? get_term_link( get_queried_object() ) : get_post_type_archive_link( (string) get_query_var( 'post_type' ) );
		if ( is_string( $first ) && '' !== $first ) {
			wp_safe_redirect( $first, 301 );
			exit;
		}
	}

	/**
	 * H1 of the hubs: "Cubiertas por moto" / "Cubiertas para motos Benelli" instead of "Archivo: Páginas de moto".
	 *
	 * @param mixed $title Archive title.
	 */
	public function filter_archive_title( $title ): string {
		$title = is_string( $title ) ? $title : '';
		if ( ! Config::enabled() ) {
			return $title;
		}
		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( PostType::POST_TYPE ) ) {
			return __( 'Tires by motorcycle', 'motored-core' );
		}
		if ( function_exists( 'is_tax' ) && is_tax( PostType::BRAND_TAXONOMY ) && function_exists( 'get_queried_object' ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				/* translators: %s: motorcycle brand name. */
				return sprintf( __( 'Tires for %s motorcycles', 'motored-core' ), $term->name );
			}
		}
		return $title;
	}

	/**
	 * Shortcode [motored_bike_hub]: the hub body used by the hub templates (archive: brands + every bike page;
	 * brand hub: model cards with factory sizes, the brand's most used sizes and a short FAQ). Empty outside those
	 * two views. Contract 1.34: `part="head"` prints the breadcrumb + H1 + one-sentence answer (a theme template
	 * places it), `part="directory|sizes|faq"` one section alone; no `part` = every section but the head.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function hub_shortcode( $atts = array() ): string {
		if ( ! Config::enabled() ) {
			return '';
		}
		$atts = shortcode_atts( array( 'part' => '' ), is_array( $atts ) ? $atts : array(), self::HUB_SHORTCODE );
		$part = sanitize_key( (string) $atts['part'] );
		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( PostType::POST_TYPE ) ) {
			switch ( $part ) {
				case 'head':
					return HubPage::head_html( null );
				case '':
				case 'directory':
					return self::render_archive_brands_directory() . self::render_all_bikes_directory();
			}
			return '';
		}
		if ( function_exists( 'is_tax' ) && is_tax( PostType::BRAND_TAXONOMY ) && function_exists( 'get_queried_object' ) ) {
			$term = get_queried_object();
			if ( ! $term instanceof \WP_Term ) {
				return '';
			}
			switch ( $part ) {
				case 'head':
					return HubPage::head_html( $term );
				case 'directory':
					return HubPage::models_html( $term );
				case 'sizes':
					return HubPage::sizes_html( $term );
				case 'faq':
					return HubPage::faq_html( HubPage::brand_faq( $term ) );
				case '':
					return HubPage::models_html( $term ) . HubPage::sizes_html( $term ) . HubPage::faq_html( HubPage::brand_faq( $term ) );
			}
		}
		return '';
	}

	/**
	 * Every published bike page grouped by brand (crawl path from the hub to each page): 1 posts query + 1 terms query.
	 */
	private static function render_all_bikes_directory(): string {
		if ( ! function_exists( 'get_posts' ) ) {
			return '';
		}
		$posts = get_posts(
			array(
				'post_type'              => PostType::POST_TYPE,
				'post_status'            => 'publish',
				'posts_per_page'         => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded hub directory (~50–250 bike pages), one query.
				'no_found_rows'          => true,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
			)
		);
		if ( empty( $posts ) ) {
			return '';
		}
		$by_brand = array();
		foreach ( $posts as $p ) {
			$terms = get_the_terms( $p, PostType::BRAND_TAXONOMY );
			$brand = is_array( $terms ) && isset( $terms[0] ) && $terms[0] instanceof \WP_Term ? $terms[0] : null;
			$key   = null !== $brand ? $brand->name : '';
			if ( ! isset( $by_brand[ $key ] ) ) {
				$by_brand[ $key ] = array(
					'term'  => $brand,
					'posts' => array(),
				);
			}
			$by_brand[ $key ]['posts'][] = $p;
		}
		ksort( $by_brand, SORT_NATURAL | SORT_FLAG_CASE );
		$out = '<div class="motored-bike-hub motored-bike-hub--all">';
		foreach ( $by_brand as $name => $group ) {
			$term_link = $group['term'] instanceof \WP_Term ? get_term_link( $group['term'] ) : '';
			$out      .= '<h2>' . ( is_string( $term_link ) && '' !== $term_link
				? '<a href="' . esc_url( $term_link ) . '">' . esc_html( (string) $name ) . '</a>'
				: esc_html( (string) $name ) ) . '</h2><ul class="motored-bike-hub__models">';
			foreach ( $group['posts'] as $p ) {
				$out .= '<li><a href="' . esc_url( (string) get_permalink( $p ) ) . '">' . esc_html( get_the_title( $p ) ) . '</a></li>';
			}
			$out .= '</ul>';
		}
		return $out . '</div>';
	}

	/**
	 * Registers only the slug -> bike page URL filter. REST needs it too: the product banner, the garage and
	 * the hydrated compatibility tab get their profiles/rows from REST, and without it they fall back to ?moto=.
	 */
	public function register_url_filter(): void {
		add_filter( 'motored_compat_bike_page_url', array( $this, 'filter_bike_page_url' ), 10, 2 );
	}

	/**
	 * Resolves a motorcycle version slug to its published `motored_bike` permalink.
	 *
	 * @param mixed  $url          Incoming URL.
	 * @param string $version_slug Version slug.
	 */
	public function filter_bike_page_url( $url, string $version_slug ): string {
		if ( ! Config::enabled() ) {
			return is_string( $url ) ? $url : '';
		}
		$clean = sanitize_title( $version_slug );
		if ( '' === $clean ) {
			return is_string( $url ) ? $url : '';
		}
		$map = self::version_slug_url_map();
		return $map[ $clean ] ?? ( is_string( $url ) ? $url : '' );
	}

	/**
	 * Builds and caches the full version_slug -> bike page permalink map in 1 query (0 with Redis).
	 *
	 * @return array<string,string>
	 */
	public static function version_slug_url_map(): array {
		if ( null !== self::$slug_url_map ) {
			return self::$slug_url_map;
		}
		self::$slug_url_map = CompatCache::remember(
			'bike_page_urls_v2',
			static function (): array {
				global $wpdb;
				if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->postmeta ) ) {
					return array();
				}
				// Full post rows in the same query, so get_permalink() below is served from the post cache
				// (it was 1 query per bike page — 46 extra queries on every product page without Redis).
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT p.*, pm.meta_value AS motored_slugs_json
						FROM {$wpdb->posts} p
						INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
						WHERE p.post_type = %s AND p.post_status = 'publish'",
						BikePageSync::META_VERSION_SLUGS,
						PostType::POST_TYPE
					),
					ARRAY_A
				);
				$map  = array();
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$pid   = (int) $row['ID'];
					$slugs = json_decode( (string) $row['motored_slugs_json'], true );
					if ( ! is_array( $slugs ) || empty( $slugs ) ) {
						continue;
					}
					if ( function_exists( 'update_post_cache' ) && class_exists( '\WP_Post' ) ) {
						unset( $row['motored_slugs_json'] );
						$post_obj = new \WP_Post( (object) $row );
						$posts    = array( $post_obj );
						update_post_cache( $posts );
					}
					$link = function_exists( 'get_permalink' ) ? get_permalink( $pid ) : '';
					if ( ! is_string( $link ) || '' === $link ) {
						$link = home_url( '/' . Config::base_slug() . '/' . (string) $row['post_name'] . '/' );
					}
					foreach ( $slugs as $vs ) {
						$clean = sanitize_title( (string) $vs );
						if ( '' !== $clean ) {
							$map[ $clean ] = $link;
						}
					}
				}
				return $map;
			},
			CompatCache::BUCKET_CATALOG,
			CompatCache::TTL_CATALOG
		);
		return self::$slug_url_map;
	}

	/**
	 * Populates SeoContext on `/cubiertas-para/` archive and `/cubiertas-para/marca/{brand}/` hub.
	 */
	public function prepare_hub_seo_context(): void {
		if ( ! Config::enabled() || is_admin() ) {
			return;
		}
		$sep      = SeoConfig::title_separator();
		$brand    = SeoConfig::brand_name();
		$paged    = function_exists( 'get_query_var' ) ? max( 1, (int) get_query_var( 'paged' ) ) : 1;
		$site_ref = home_url( '/' ) . '#website';

		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( PostType::POST_TYPE ) ) {
			$archive_url = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( PostType::POST_TYPE ) : home_url( '/' . Config::base_slug() . '/' );
			$counts      = BikePageSync::preview_counts();
			$base_title  = __( 'Tires by motorcycle model · Size catalog', 'motored-core' );
			if ( $paged > 1 ) {
				/* translators: %d: archive page number. */
				$base_title .= ' — ' . sprintf( __( 'Page %d', 'motored-core' ), $paged );
			}
			$full_title = '' !== $brand ? $base_title . ' ' . $sep . ' ' . $brand : $base_title;
			$desc       = __( 'Find OEM, alternative and equivalent tire sizes for every motorcycle model.', 'motored-core' );
			$page_url   = $paged > 1 && function_exists( 'get_pagenum_link' ) ? (string) get_pagenum_link( $paged ) : $archive_url;
			$brands     = array();
			$terms      = function_exists( 'get_terms' ) ? get_terms(
				array(
					'taxonomy'   => PostType::BRAND_TAXONOMY,
					'hide_empty' => true,
					'orderby'    => 'name',
				)
			) : array();
			foreach ( is_array( $terms ) ? $terms : array() as $t ) {
				$t_link = $t instanceof \WP_Term ? get_term_link( $t ) : '';
				if ( $t instanceof \WP_Term && is_string( $t_link ) ) {
					$brands[] = array(
						'name' => $t->name,
						'url'  => $t_link,
					);
				}
			}
			$archive_list = HubPage::item_list_node( $page_url, $brands );
			SeoContext::set(
				array(
					'title'       => $full_title,
					'description' => $desc,
					'canonical'   => 'self',
					'robots'      => $counts['indexable'] > 0 ? 'index,follow' : 'noindex,follow',
					'schema'      => array(
						array(
							'@type'       => 'CollectionPage',
							'@id'         => $page_url . '#webpage',
							'url'         => $page_url,
							'name'        => $full_title,
							'description' => $desc,
							'isPartOf'    => array( '@id' => $site_ref ),
							'breadcrumb'  => array( '@id' => $page_url . '#breadcrumb' ),
						),
						array(
							'@type'           => 'BreadcrumbList',
							'@id'             => $page_url . '#breadcrumb',
							'itemListElement' => array(
								array(
									'@type'    => 'ListItem',
									'position' => 1,
									'name'     => __( 'Home', 'motored-core' ),
									'item'     => home_url( '/' ),
								),
								array(
									'@type'    => 'ListItem',
									'position' => 2,
									'name'     => __( 'Tires by motorcycle', 'motored-core' ),
									'item'     => $archive_url,
								),
							),
						),
						...self::nodes( $archive_list ),
					),
				)
			);
			return;
		}

		if ( function_exists( 'is_tax' ) && is_tax( PostType::BRAND_TAXONOMY ) && function_exists( 'get_queried_object' ) ) {
			$term = get_queried_object();
			if ( ! $term instanceof \WP_Term ) {
				return;
			}
			$term_url   = function_exists( 'get_term_link' ) ? (string) get_term_link( $term ) : '';
			$has_index  = self::brand_has_indexable_bikes( (int) $term->term_id );
			$archive    = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( PostType::POST_TYPE ) : home_url( '/' . Config::base_slug() . '/' );
			$base_title = sprintf(
				/* translators: %s: motorcycle brand name. */
				__( 'Tires for %s motorcycles · Models and sizes', 'motored-core' ),
				$term->name
			);
			if ( $paged > 1 ) {
				/* translators: %d: archive page number. */
				$base_title .= ' — ' . sprintf( __( 'Page %d', 'motored-core' ), $paged );
			}
			$full_title = '' !== $brand ? $base_title . ' ' . $sep . ' ' . $brand : $base_title;
			$desc       = HubPage::brand_description( $term );
			$page_url   = $paged > 1 && function_exists( 'get_pagenum_link' ) ? (string) get_pagenum_link( $paged ) : $term_url;
			$models     = array_map(
				static fn( array $m ): array => array(
					'name' => $m['name'],
					'url'  => $m['url'],
				),
				HubPage::brand_data( $term )['models']
			);
			SeoContext::set(
				array(
					'title'       => $full_title,
					'description' => $desc,
					'canonical'   => 'self',
					'robots'      => $has_index ? 'index,follow' : 'noindex,follow',
					'schema'      => array(
						array(
							'@type'       => 'CollectionPage',
							'@id'         => $page_url . '#webpage',
							'url'         => $page_url,
							'name'        => $full_title,
							'description' => $desc,
							'isPartOf'    => array( '@id' => $site_ref ),
							'breadcrumb'  => array( '@id' => $page_url . '#breadcrumb' ),
						),
						array(
							'@type'           => 'BreadcrumbList',
							'@id'             => $page_url . '#breadcrumb',
							'itemListElement' => array(
								array(
									'@type'    => 'ListItem',
									'position' => 1,
									'name'     => __( 'Home', 'motored-core' ),
									'item'     => home_url( '/' ),
								),
								array(
									'@type'    => 'ListItem',
									'position' => 2,
									'name'     => __( 'Tires by motorcycle', 'motored-core' ),
									'item'     => $archive,
								),
								array(
									'@type'    => 'ListItem',
									'position' => 3,
									'name'     => $term->name,
									'item'     => $term_url,
								),
							),
						),
						...self::nodes( HubPage::item_list_node( $page_url, $models ), HubPage::faq_node( $page_url, HubPage::brand_faq( $term ) ) ),
					),
				)
			);
		}
	}

	/**
	 * Optional JSON-LD nodes without the missing ones.
	 *
	 * @param array<string,mixed>|null ...$nodes Nodes or null.
	 * @return list<array<string,mixed>>
	 */
	private static function nodes( ?array ...$nodes ): array {
		return array_values( array_filter( $nodes, static fn( ?array $n ): bool => null !== $n ) );
	}

	/**
	 * Enhances CPT archive and brand hub descriptions with a clean directory of brands/models and OEM sizes.
	 *
	 * @param mixed $description Existing archive description.
	 */
	public function append_hub_directory( $description ): string {
		$desc = is_string( $description ) ? $description : '';
		if ( ! Config::enabled() || is_admin() ) {
			return $desc;
		}
		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( PostType::POST_TYPE ) ) {
			return $desc . self::render_archive_brands_directory();
		}
		if ( function_exists( 'is_tax' ) && is_tax( PostType::BRAND_TAXONOMY ) && function_exists( 'get_queried_object' ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				return $desc . HubPage::models_html( $term );
			}
		}
		return $desc;
	}

	/**
	 * Renders brand pills on the `/cubiertas-para/` archive hub.
	 */
	private static function render_archive_brands_directory(): string {
		if ( ! function_exists( 'get_terms' ) ) {
			return '';
		}
		$terms = get_terms(
			array(
				'taxonomy'   => PostType::BRAND_TAXONOMY,
				'hide_empty' => true,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		);
		if ( ! is_array( $terms ) || empty( $terms ) ) {
			return '';
		}
		$out = '<div class="motored-bike-hub"><h2>' . esc_html__( 'Browse by motorcycle brand', 'motored-core' ) . '</h2><ul class="motored-bike-hub__brands">';
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			$link = get_term_link( $term );
			if ( ! is_string( $link ) || '' === $link ) {
				continue;
			}
			$out .= '<li><a href="' . esc_url( $link ) . '">' . esc_html( $term->name ) . ' <span class="motored-bike-hub__cnt">(' . esc_html( (string) $term->count ) . ')</span></a></li>';
		}
		$out .= '</ul></div>';
		return $out;
	}

	/**
	 * Checks whether a brand term contains at least one indexable bike post.
	 *
	 * @param int $term_id Brand term ID.
	 */
	private static function brand_has_indexable_bikes( int $term_id ): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->term_taxonomy ) ) {
			return false;
		}
		$cnt = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*)
				FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				WHERE tt.taxonomy = %s AND tt.term_id = %d
					AND p.post_type = %s AND p.post_status = 'publish' AND pm.meta_value = '1'",
				SitemapFilters::INDEXABLE_META,
				PostType::BRAND_TAXONOMY,
				$term_id,
				PostType::POST_TYPE
			)
		);
		return $cnt > 0;
	}

	/**
	 * Resets per-request memoized URL map (for unit tests or post updates).
	 */
	public static function reset(): void {
		self::$slug_url_map = null;
		HubPage::reset();
	}
}
