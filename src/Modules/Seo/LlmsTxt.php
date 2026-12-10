<?php
/**
 * Opt-in `/llms.txt` Markdown catalog summary for AI assistants and search crawlers (Redis-cached).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Modules\BikePages\Config as BikePagesConfig;
use Motored\Core\Modules\BikePages\PostType as BikePostType;
use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Serves `/llms.txt` as `text/markdown; charset=UTF-8` on 404 requests when enabled (0 overhead on normal 200 pages).
 */
final class LlmsTxt {

	private const CACHE_TTL = 3600;

	/**
	 * Registers the 404-only route hook.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 2 );
	}

	/**
	 * Public URL of `/llms.txt`.
	 */
	public static function url(): string {
		return trailingslashit( home_url( '/' ) ) . 'llms.txt';
	}

	/**
	 * Checks whether the request path matches `/llms.txt` under the site's home URL path.
	 *
	 * @param string $request_uri Raw REQUEST_URI.
	 * @param string $home_url    Site home URL.
	 */
	public static function matches_request( string $request_uri, string $home_url ): bool {
		if ( '' === $request_uri ) {
			return false;
		}
		$req_path  = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$home_path = rtrim( (string) wp_parse_url( $home_url, PHP_URL_PATH ), '/' );
		return $req_path === $home_path . '/llms.txt';
	}

	/**
	 * Serves `/llms.txt` on 404 requests when opted in (cached in Redis in the `seo_sitemap` bucket).
	 */
	public function maybe_serve(): void {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return;
		}
		if ( ! Config::enabled() || ! Config::llms_txt_enabled() ) {
			return;
		}
		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		if ( ! self::matches_request( $raw_uri, home_url( '/' ) ) ) {
			return;
		}

		$producer = fn(): string => $this->generate_markdown();
		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$body = Cache::remember_locked( 'llms_txt:v2', $producer, self::CACHE_TTL, SitemapFilters::CACHE_BUCKET );
			$body = is_string( $body ) ? $body : $producer();
		} else {
			$body = $producer();
		}

		if ( function_exists( 'status_header' ) ) {
			status_header( 200 );
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/markdown; charset=UTF-8', true );
			header( 'X-Robots-Tag: noindex, follow', true );
			header( 'Cache-Control: public, max-age=' . self::CACHE_TTL, true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text/markdown document (no HTML context).
		echo $body;
		exit;
	}

	/**
	 * Builds clean Markdown following the llmstxt.org layout (pure, unit-testable).
	 *
	 * @param array<string,mixed> $data Normalized site/catalog data.
	 * @phpstan-param array{
	 *   name:string,
	 *   summary?:string,
	 *   location?:string,
	 *   links?:list<array{label:string,url:string,note?:string}>,
	 *   categories?:list<array{label:string,url:string}>,
	 *   brands?:list<array{label:string,url:string}>,
	 *   bike_brands?:list<array{label:string,url:string}>,
	 *   bikes?:list<array{label:string,url:string}>,
	 *   sizes?:list<array{label:string,url:string}>
	 * } $data
	 */
	public static function build_markdown( array $data ): string {
		$lines   = array();
		$lines[] = '# ' . self::clean_line( (string) $data['name'] );
		$summary = self::clean_line( (string) ( $data['summary'] ?? '' ) );
		if ( '' !== $summary ) {
			$lines[] = '';
			$lines[] = '> ' . $summary;
		}
		$location = self::clean_line( (string) ( $data['location'] ?? '' ) );
		if ( '' !== $location ) {
			$lines[] = '';
			$lines[] = $location;
		}

		if ( ! empty( $data['links'] ) ) {
			$lines[] = '';
			$lines[] = '## Store & Catalog';
			foreach ( $data['links'] as $item ) {
				$label = self::clean_line( (string) ( $item['label'] ?? '' ) );
				$url   = trim( (string) ( $item['url'] ?? '' ) );
				if ( '' === $label || '' === $url ) {
					continue;
				}
				$note    = self::clean_line( (string) ( $item['note'] ?? '' ) );
				$lines[] = '- [' . $label . '](' . $url . ')' . ( '' !== $note ? ': ' . $note : '' );
			}
		}

		$sections = array(
			'categories'  => '## Product Categories',
			'brands'      => '## Tire Brands',
			'bike_brands' => '## Motorcycles by Brand',
			'bikes'       => '## Tires by Motorcycle Model',
			'sizes'       => '## Motorcycle Tire Sizes',
		);
		foreach ( $sections as $key => $heading ) {
			if ( empty( $data[ $key ] ) || ! is_array( $data[ $key ] ) ) {
				continue;
			}
			$lines[] = '';
			$lines[] = $heading;
			foreach ( $data[ $key ] as $item ) {
				$label = self::clean_line( (string) ( $item['label'] ?? '' ) );
				$url   = trim( (string) ( $item['url'] ?? '' ) );
				if ( '' === $label || '' === $url ) {
					continue;
				}
				$lines[] = '- [' . $label . '](' . $url . ')';
			}
		}

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Collects store links, categories, tire brands and bike brands from WordPress and compiles Markdown.
	 */
	private function generate_markdown(): string {
		$name    = Config::org_name();
		$summary = Config::home_description();
		if ( '' === $summary && function_exists( 'get_bloginfo' ) ) {
			$summary = trim( (string) get_bloginfo( 'description' ) );
		}

		$loc_parts = array_filter(
			array(
				Config::org_street(),
				Config::org_city(),
				Config::org_region(),
				Config::org_country(),
			)
		);
		$location  = array() !== $loc_parts ? implode( ', ', $loc_parts ) : '';
		if ( '' !== Config::org_phone() ) {
			$location = '' !== $location ? $location . ' · ' . Config::org_phone() : Config::org_phone();
		}

		$links = array(
			array(
				'label' => __( 'Home', 'motored-core' ),
				'url'   => home_url( '/' ),
			),
		);
		if ( function_exists( 'wc_get_page_id' ) ) {
			$shop_id = (int) wc_get_page_id( 'shop' );
			if ( $shop_id > 0 && function_exists( 'get_permalink' ) ) {
				$shop_url = (string) get_permalink( $shop_id );
				if ( '' !== $shop_url ) {
					$links[] = array(
						'label' => __( 'Shop', 'motored-core' ),
						'url'   => $shop_url,
						'note'  => __( 'Complete catalog of motorcycle tires in stock.', 'motored-core' ),
					);
				}
			}
		}
		if ( BikePagesConfig::enabled() ) {
			$bike_archive = function_exists( 'get_post_type_archive_link' )
				? (string) get_post_type_archive_link( BikePostType::POST_TYPE )
				: home_url( '/' . BikePagesConfig::base_slug() . '/' );
			if ( '' !== $bike_archive ) {
				$links[] = array(
					'label' => __( 'Tires by motorcycle', 'motored-core' ),
					'url'   => $bike_archive,
					'note'  => __( 'Factory OEM, alternative and equivalent tire sizes by motorcycle model.', 'motored-core' ),
				);
			}
		}
		if ( BikePagesConfig::dimension_pages() ) {
			$size_archive = function_exists( 'get_post_type_archive_link' )
				? (string) get_post_type_archive_link( SizePages::POST_TYPE )
				: home_url( '/' . SizePages::BASE_SLUG . '/' );
			if ( '' !== $size_archive ) {
				$links[] = array(
					'label' => __( 'Tire sizes', 'motored-core' ),
					'url'   => $size_archive,
					'note'  => __( 'Browse tires grouped by exact dimension.', 'motored-core' ),
				);
			}
		}
		$links[] = array(
			'label' => 'XML Sitemap',
			'url'   => home_url( '/wp-sitemap.xml' ),
		);

		return self::build_markdown(
			array(
				'name'        => $name,
				'summary'     => $summary,
				'location'    => $location,
				'links'       => $links,
				'categories'  => self::top_terms( 'product_cat', 20 ),
				'brands'      => self::top_terms( 'product_brand', 25 ),
				'bike_brands' => BikePagesConfig::enabled() ? self::top_terms( BikePostType::BRAND_TAXONOMY, 25 ) : array(),
				// Each indexable landing answers one question ("which tires fit the X", "what is 120/70-17"):
				// listing them lets AI crawlers reach every answer page directly.
				'bikes'       => BikePagesConfig::enabled() ? self::indexable_pages( BikePostType::POST_TYPE, 400 ) : array(),
				'sizes'       => BikePagesConfig::dimension_pages() ? self::indexable_pages( SizePages::POST_TYPE, 300 ) : array(),
			)
		);
	}

	/**
	 * Published, indexable landing pages of a post type (`_motored_indexable` = 1), by title. One bounded query;
	 * the whole document is cached.
	 *
	 * @param string $post_type Post type.
	 * @param int    $limit     Max entries.
	 * @return list<array{label:string,url:string}>
	 */
	private static function indexable_pages( string $post_type, int $limit ): array {
		if ( ! function_exists( 'get_posts' ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'              => $post_type,
				'post_status'            => 'publish',
				'posts_per_page'         => $limit,
				'no_found_rows'          => true,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'update_post_term_cache' => false,
				'meta_key'               => SitemapFilters::INDEXABLE_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Bounded, cached document.
				'meta_value'             => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Bounded, cached document.
			)
		);
		$out   = array();
		foreach ( $posts as $p ) {
			$url = get_permalink( $p );
			if ( is_string( $url ) && '' !== $url ) {
				$out[] = array(
					'label' => get_the_title( $p ),
					'url'   => $url,
				);
			}
		}
		return $out;
	}

	/**
	 * Fetches top non-empty, indexable terms of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @param int    $limit    Max entries.
	 * @return list<array{label:string,url:string}>
	 */
	private static function top_terms( string $taxonomy, int $limit ): array {
		if ( ! function_exists( 'get_terms' ) || ! function_exists( 'taxonomy_exists' ) || ! taxonomy_exists( $taxonomy ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => $limit,
			)
		);
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$out = array();
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			if ( in_array( $term->slug, array( 'uncategorized', 'sin-categorizar' ), true ) ) {
				continue;
			}
			$robots = (string) get_term_meta( (int) $term->term_id, HeadRenderer::META_ROBOTS, true );
			if ( str_contains( $robots, 'noindex' ) ) {
				continue;
			}
			$url = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$out[] = array(
				'label' => $term->name,
				'url'   => $url,
			);
		}
		return $out;
	}

	/**
	 * Normalizes a string into a single Markdown-safe line.
	 *
	 * @param string $text Raw text.
	 */
	private static function clean_line( string $text ): string {
		$plain = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $text ) : strip_tags( $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback.
		$plain = (string) preg_replace( '/\s+/u', ' ', $plain );
		return trim( $plain );
	}
}
