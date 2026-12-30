<?php
/**
 * Core XML sitemap filters, product image sitemap, <lastmod> entries, Redis caching and robots.txt optimization.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

// Direct SQL queries over WP core tables are bounded and Redis-cached in Support\Cache (seo_sitemap bucket).
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Keeps WordPress' core XML sitemaps clean, fast (Redis-backed), accurate (<lastmod> + product images) and free of thin/private URLs.
 */
final class SitemapFilters {

	public const INDEXABLE_META = '_motored_indexable';
	public const CACHE_BUCKET   = 'seo_sitemap';

	/**
	 * Robots.txt rules inserted inside `User-agent: *`.
	 *
	 * Blocks the faceted catalog crawl traps that FilterState turns into `noindex` views (`filter_*`, `query_type_*`,
	 * `pos`, `kit_medida`, `oferta`, `stock`, sorting, price/rating ranges), internal search, shared cart links and
	 * private REST endpoints, without blocking multi-parameter ad/UTM landing URLs or variation URLs (`/*?*&` removed so
	 * Googlebot/Storebot/AdsBot can verify tagged URLs). A single brand or motorcycle filter (`?product_brand=x`,
	 * `?moto=x`) stays crawlable so its noindex is read (PROJECT.md decision); combined with another parameter it is
	 * blocked (`&product_brand=`, `&moto=`), which is what the former `/*?*&` rule did for them. Short keys that are
	 * suffixes of other names (`pos`, `stock`, `moto`: `purpose=`, `instock=`, `promoto=`) are anchored to `?`/`&`.
	 *
	 * @var list<string>
	 */
	public const ROBOTS_RULES = array(
		'Disallow: /*?*add-to-cart=',
		'Disallow: /*?*filter_',
		'Disallow: /*?*query_type_',
		'Disallow: /*?*orderby=',
		'Disallow: /*?*min_price=',
		'Disallow: /*?*max_price=',
		'Disallow: /*?*rating_filter=',
		'Disallow: /*?*oferta=',
		'Disallow: /*?*kit_medida=',
		'Disallow: /*?*kit_trasera=',
		'Disallow: /*?*kit_delantera=',
		'Disallow: /*?stock=',
		'Disallow: /*&stock=',
		'Disallow: /*?pos=',
		'Disallow: /*&pos=',
		'Disallow: /*&product_brand=',
		'Disallow: /*&moto=',
		// Uncached, per-request work with nothing to index: internal search, shared cart links, our JSON endpoints.
		'Disallow: /*?s=',
		'Disallow: /*&s=',
		'Disallow: /*?*carrito=',
		'Disallow: /wp-json/motored/',
	);

	/**
	 * Registers sitemap and robots.txt hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'handle_sitemap_request' ), 5 );
		add_filter( 'wp_sitemaps_add_provider', array( $this, 'filter_provider' ), 10, 2 );
		add_filter( 'wp_sitemaps_index_entry', array( $this, 'filter_index_entry' ), 10, 4 );
		add_filter( 'wp_sitemaps_posts_query_args', array( $this, 'filter_posts_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_posts_entry', array( $this, 'filter_posts_entry' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies', array( $this, 'filter_taxonomies' ) );
		add_filter( 'wp_sitemaps_taxonomies_query_args', array( $this, 'filter_taxonomies_query_args' ), 10, 2 );
		add_filter( 'wp_sitemaps_taxonomies_entry', array( $this, 'filter_taxonomies_entry' ), 10, 4 );
		add_filter( 'robots_txt', array( $this, 'filter_robots_txt' ), 20, 2 );
	}

	/**
	 * Invalidates cached sitemap lookups and rendered product image XML (Redis only; avoids unused transient writes).
	 */
	public static function invalidate_cache(): void {
		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			Cache::bump( self::CACHE_BUCKET );
		}
	}

	/**
	 * Invalidates sitemap cache only when a managed public post type transitions to/from publish.
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Old post status.
	 * @param mixed  $post       Post object.
	 */
	public static function on_post_status_transition( string $new_status, string $old_status, $post ): void {
		if ( ! is_object( $post ) || empty( $post->post_type ) ) {
			return;
		}
		if ( ! in_array( (string) $post->post_type, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
			return;
		}
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::invalidate_cache();
		}
	}

	/**
	 * Sends proper headers on VALID core sitemap requests and serves the Redis-cached Product Image Sitemap
	 * (`xmlns:image`) when enabled, running before WP core's `WP_Sitemaps::render_sitemaps()` at priority 10.
	 */
	public function handle_sitemap_request(): void {
		if ( ! function_exists( 'get_query_var' ) ) {
			return;
		}
		$sitemap = sanitize_text_field( (string) get_query_var( 'sitemap' ) );
		if ( '' === $sitemap || ! Config::enabled() ) {
			return;
		}

		$subtype  = sanitize_text_field( (string) get_query_var( 'sitemap-subtype' ) );
		$paged    = max( 1, absint( get_query_var( 'paged' ) ) );
		$provider = null;

		if ( function_exists( 'wp_sitemaps_get_server' ) ) {
			$server = wp_sitemaps_get_server();
			if ( ! is_object( $server ) || ! method_exists( $server, 'sitemaps_enabled' ) || ! $server->sitemaps_enabled() ) {
				return;
			}
			if ( 'index' !== $sitemap ) {
				$registry = $server->registry;
				if ( ! is_object( $registry ) || ! method_exists( $registry, 'get_provider' ) ) {
					return;
				}
				$provider = $registry->get_provider( $sitemap );
				if ( ! is_object( $provider ) ) {
					return; // Invalid or disabled provider (e.g. `?sitemap=bogus` or disabled `users`): never emit sitemap headers.
				}
				if ( '' !== $subtype && method_exists( $provider, 'get_object_subtypes' ) ) {
					$subtypes = $provider->get_object_subtypes();
					if ( ! is_array( $subtypes ) || ! array_key_exists( $subtype, $subtypes ) ) {
						return;
					}
				}
			}
		}

		if ( 'posts' === $sitemap && 'product' === $subtype && Config::product_image_sitemap() ) {
			// Guard out-of-range pages before touching Redis so arbitrary `?paged=N` values never create unbounded keys.
			if ( is_object( $provider ) && method_exists( $provider, 'get_max_num_pages' ) && $paged > max( 1, (int) $provider->get_max_num_pages( 'product' ) ) ) {
				return;
			}
			$xml = $this->cached_product_image_sitemap_xml( $paged );
			if ( null === $xml ) {
				return; // Let WP core issue its standard 404 + nocache_headers() for out-of-range pages.
			}
			if ( ! headers_sent() ) {
				header( 'Content-Type: application/xml; charset=UTF-8', true );
				header( 'X-Robots-Tag: noindex, follow', true );
				header( 'Cache-Control: public, max-age=1800', true );
			}
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated XML built via build_product_image_xml().
			echo $xml;
			exit;
		}

		// Add noindex + cache headers ONLY for verified core XML sitemaps (index, valid providers/subtypes).
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, follow', true );
			header( 'Cache-Control: public, max-age=1800', true );
		}
	}

	/**
	 * Removes the `users` XML sitemap provider when enabled (prevents admin username exposure and crawl waste).
	 *
	 * @param mixed  $provider Sitemap provider instance.
	 * @param string $name     Provider name (`posts`, `taxonomies`, `users`).
	 * @return mixed
	 */
	public function filter_provider( $provider, string $name ) {
		if ( 'users' === $name && Config::disable_user_sitemap() ) {
			return false;
		}
		return $provider;
	}

	/**
	 * Adds W3C `<lastmod>` to sitemap index entries (`wp-sitemap.xml`) so crawlers spot updated post/taxonomy sitemaps immediately.
	 *
	 * @param mixed  $entry          Sitemap index entry (`['loc' => ...]`).
	 * @param string $object_type    Provider object type (`post`, `term`, `user`).
	 * @param string $object_subtype Post type or taxonomy slug.
	 * @param int    $page           Sitemap page number.
	 * @return array<string,mixed>
	 */
	public function filter_index_entry( $entry, string $object_type, string $object_subtype, int $page ): array {
		unset( $page );
		$entry = is_array( $entry ) ? $entry : array();
		if ( ! Config::enabled() || '' !== (string) ( $entry['lastmod'] ?? '' ) ) {
			return $entry;
		}
		$lastmod = self::index_lastmod_for( $object_type, $object_subtype );
		if ( '' !== $lastmod ) {
			$entry['lastmod'] = $lastmod;
		}
		return $entry;
	}

	/**
	 * Excludes password-protected posts, non-indexable landing pages, transactional WooCommerce pages, hidden products,
	 * manually noindexed posts and posts with a custom canonical pointing elsewhere (using Redis-cached ID exclusions).
	 *
	 * @param mixed  $args      WP_Query args for the sitemap provider.
	 * @param string $post_type Post type slug.
	 * @return array<string,mixed>
	 */
	public function filter_posts_query_args( $args, string $post_type ): array {
		$args                 = is_array( $args ) ? $args : array();
		$args['has_password'] = false;

		$exclude = array();
		if ( 'page' === $post_type ) {
			$exclude = self::excluded_page_ids();
		}

		if ( ! Config::enabled() ) {
			if ( array() !== $exclude ) {
				$args['post__not_in'] = array_values( array_unique( array_merge( (array) ( $args['post__not_in'] ?? array() ), $exclude ) ) );
			}
			return $args;
		}

		if ( in_array( $post_type, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
			$exclude = array_merge( $exclude, self::excluded_post_ids( $post_type ) );
		}
		if ( array() !== $exclude ) {
			$args['post__not_in'] = array_values( array_unique( array_merge( (array) ( $args['post__not_in'] ?? array() ), $exclude ) ) );
		}

		if ( in_array( $post_type, array( 'motored_bike', 'motored_tire_size' ), true ) ) {
			$meta_query         = isset( $args['meta_query'] ) && is_array( $args['meta_query'] ) ? $args['meta_query'] : array();
			$meta_query[]       = array(
				'key'     => self::INDEXABLE_META,
				'value'   => '1',
				'compare' => '=',
			);
			$args['meta_query'] = $meta_query;
			return $args;
		}

		if ( 'product' === $post_type && Config::site_wide() ) {
			$tax_query         = isset( $args['tax_query'] ) && is_array( $args['tax_query'] ) ? $args['tax_query'] : array();
			$tax_query[]       = array(
				'taxonomy' => 'product_visibility',
				'field'    => 'name',
				'terms'    => array( 'exclude-from-catalog' ),
				'operator' => 'NOT IN',
			);
			$args['tax_query'] = $tax_query;
		}

		return $args;
	}

	/**
	 * Injects W3C `<lastmod>` into XML sitemap post entries so search engines prioritize fresh products and bike pages.
	 *
	 * @param mixed $entry Sitemap URL entry array.
	 * @param mixed $post  WP_Post object.
	 * @return array<string,mixed>
	 */
	public function filter_posts_entry( $entry, $post ): array {
		$entry = is_array( $entry ) ? $entry : array();
		if ( ! Config::enabled() || ! is_object( $post ) || empty( $post->post_modified_gmt ) ) {
			return $entry;
		}
		$iso = self::mysql_gmt_to_iso( (string) $post->post_modified_gmt );
		if ( '' !== $iso ) {
			$entry['lastmod'] = $iso;
		}
		return $entry;
	}

	/**
	 * Removes post formats (and `product_tag` unless explicitly opted in) from the core taxonomy sitemap index.
	 *
	 * @param array<string,\WP_Taxonomy> $taxonomies Sitemap taxonomies.
	 * @return array<string,\WP_Taxonomy>
	 */
	public function filter_taxonomies( array $taxonomies ): array {
		if ( Config::site_wide() ) {
			unset( $taxonomies['post_format'] );
			if ( ! Config::product_tag_sitemap() ) {
				unset( $taxonomies['product_tag'] );
			}
		}
		return $taxonomies;
	}

	/**
	 * Excludes empty/non-indexable brand hubs, manually noindexed/canonicalized terms and thin product tags.
	 *
	 * @param mixed  $args     get_terms() arguments.
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<string,mixed>
	 */
	public function filter_taxonomies_query_args( $args, string $taxonomy ): array {
		$args = is_array( $args ) ? $args : array();
		if ( ! Config::enabled() ) {
			return $args;
		}
		if ( 'product_tag' === $taxonomy && Config::site_wide() ) {
			if ( ! Config::product_tag_sitemap() ) {
				$args['include'] = array( 0 );
				return $args;
			}
			$exclude = array_merge( self::excluded_term_ids( 'product_tag' ), self::thin_tag_term_ids() );
			if ( array() !== $exclude ) {
				$args['exclude'] = array_values( array_unique( array_merge( (array) ( $args['exclude'] ?? array() ), $exclude ) ) );
			}
			return $args;
		}
		if ( in_array( $taxonomy, array( 'product_cat', 'product_brand' ), true ) && Config::site_wide() ) {
			$exclude = self::excluded_term_ids( $taxonomy );
			if ( array() !== $exclude ) {
				$args['exclude'] = array_values( array_unique( array_merge( (array) ( $args['exclude'] ?? array() ), $exclude ) ) );
			}
			return $args;
		}
		if ( 'motored_bike_brand' !== $taxonomy ) {
			return $args;
		}
		$clean           = self::indexable_brand_term_ids();
		$args['include'] = empty( $clean ) ? array( 0 ) : $clean;
		return $args;
	}

	/**
	 * Adds W3C `<lastmod>` to taxonomy sitemap entries (latest published post modification per term, batch-cached).
	 *
	 * @param mixed  $entry    Sitemap entry (`['loc' => ...]`).
	 * @param int    $term_id  Term ID.
	 * @param string $taxonomy Taxonomy slug.
	 * @param mixed  $term     WP_Term object (WP 6.0+).
	 * @return array<string,mixed>
	 */
	public function filter_taxonomies_entry( $entry, int $term_id, string $taxonomy, $term = null ): array {
		unset( $term );
		$entry = is_array( $entry ) ? $entry : array();
		if ( ! Config::enabled() || $term_id <= 0 || '' !== (string) ( $entry['lastmod'] ?? '' ) ) {
			return $entry;
		}
		$map = self::taxonomy_lastmod_map( $taxonomy );
		if ( ! empty( $map[ $term_id ] ) ) {
			$entry['lastmod'] = $map[ $term_id ];
		}
		return $entry;
	}

	/**
	 * Inserts crawl-budget rules strictly inside the `User-agent: *` group (never leaking into other User-agent groups),
	 * preserving all other groups and keeping `Sitemap:` lines at the end.
	 *
	 * @param mixed $output      Existing robots.txt body.
	 * @param mixed $site_public Site visibility (`blog_public`).
	 */
	public function filter_robots_txt( $output, $site_public ): string {
		$text = is_string( $output ) ? $output : '';
		if ( ! $site_public || ! Config::robots_txt_enabled() ) {
			return $text;
		}

		$lines    = preg_split( '/\r\n|\r|\n/', rtrim( $text ) );
		$lines    = false === $lines ? array() : $lines;
		$sitemaps = array();
		$body     = array();
		foreach ( $lines as $line ) {
			if ( 0 === stripos( ltrim( $line ), 'sitemap:' ) ) {
				$sitemaps[] = trim( $line );
			} else {
				$body[] = rtrim( $line );
			}
		}
		while ( array() !== $body && '' === end( $body ) ) {
			array_pop( $body );
		}

		// Locate the `User-agent: *` group boundaries so rules never append to a different User-agent block.
		$star_start = -1;
		$star_end   = count( $body );
		$total      = count( $body );
		for ( $i = 0; $i < $total; ++$i ) {
			$trimmed = trim( $body[ $i ] );
			if ( preg_match( '/^user-agent\s*:\s*(.+)$/i', $trimmed, $m ) ) {
				$agent = trim( $m[1] );
				if ( '*' === $agent && -1 === $star_start ) {
					$star_start = $i;
				} elseif ( -1 !== $star_start ) {
					$star_end = $i;
					break;
				}
			}
		}

		if ( -1 !== $star_start ) {
			$insert_at = $star_end;
			while ( $insert_at > $star_start + 1 && '' === trim( $body[ $insert_at - 1 ] ) ) {
				--$insert_at;
			}
			$group_slice = array_slice( $body, $star_start, $insert_at - $star_start );
			$present     = array_map( 'trim', $group_slice );
			$to_insert   = array();
			foreach ( self::ROBOTS_RULES as $rule ) {
				if ( ! in_array( $rule, $present, true ) ) {
					$to_insert[] = $rule;
				}
			}
			if ( array() !== $to_insert ) {
				array_splice( $body, $insert_at, 0, $to_insert );
			}
		} else {
			if ( array() !== $body ) {
				$body[] = '';
			}
			$body[] = 'User-agent: *';
			foreach ( self::ROBOTS_RULES as $rule ) {
				$body[] = $rule;
			}
		}

		$result = implode( "\n", $body ) . "\n";
		if ( array() !== $sitemaps ) {
			$result .= "\n" . implode( "\n", $sitemaps ) . "\n";
		}
		return $result;
	}

	/**
	 * Builds the Product Image Sitemap XML (`xmlns:image`) from normalized entries (pure, unit-testable).
	 *
	 * @param list<array{loc:string,lastmod:string,images:list<array{loc:string,title:string}>}> $entries Product entries.
	 */
	public static function build_product_image_xml( array $entries ): string {
		$xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
		$xml .= "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:image=\"http://www.google.com/schemas/sitemap-image/1.1\">\n";
		foreach ( $entries as $entry ) {
			$loc = trim( (string) ( $entry['loc'] ?? '' ) );
			if ( '' === $loc ) {
				continue;
			}
			$xml .= "\t<url>\n";
			$xml .= "\t\t<loc>" . self::xml_text( $loc ) . "</loc>\n";
			if ( ! empty( $entry['lastmod'] ) ) {
				$xml .= "\t\t<lastmod>" . self::xml_text( (string) $entry['lastmod'] ) . "</lastmod>\n";
			}
			foreach ( (array) ( $entry['images'] ?? array() ) as $img ) {
				$img_loc = trim( (string) ( $img['loc'] ?? '' ) );
				if ( '' === $img_loc ) {
					continue;
				}
				$xml .= "\t\t<image:image>\n";
				$xml .= "\t\t\t<image:loc>" . self::xml_text( $img_loc ) . "</image:loc>\n";
				if ( ! empty( $img['title'] ) ) {
					$xml .= "\t\t\t<image:title>" . self::xml_text( (string) $img['title'] ) . "</image:title>\n";
				}
				$xml .= "\t\t</image:image>\n";
			}
			$xml .= "\t</url>\n";
		}
		$xml .= "</urlset>\n";
		return $xml;
	}

	/**
	 * Generates or fetches from Redis the Product Image Sitemap XML for `$paged` (null when page is out of range; never caches null).
	 *
	 * @param int $paged 1-based sitemap page.
	 */
	private function cached_product_image_sitemap_xml( int $paged ): ?string {
		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$key   = 'prod_img_xml:p' . $paged;
			$found = false;
			$hit   = Cache::get( $key, self::CACHE_BUCKET, $found );
			if ( $found && is_string( $hit ) ) {
				return $hit;
			}
			$xml = $this->generate_product_image_sitemap_xml( $paged );
			if ( is_string( $xml ) ) {
				Cache::set( $key, $xml, 1800, self::CACHE_BUCKET );
			}
			return $xml;
		}
		return $this->generate_product_image_sitemap_xml( $paged );
	}

	/**
	 * Queries one page of indexable visible products with batch-primed gallery images and builds XML.
	 *
	 * @param int $paged 1-based sitemap page.
	 */
	private function generate_product_image_sitemap_xml( int $paged ): ?string {
		if ( ! class_exists( '\WP_Query' ) ) {
			return null;
		}
		$max_urls = function_exists( 'wp_sitemaps_get_max_urls' ) ? max( 1, (int) wp_sitemaps_get_max_urls( 'post' ) ) : 2000;
		$args     = $this->filter_posts_query_args(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => $max_urls,
				'paged'                  => $paged,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				// Up to 2000 products: never load every meta row of each one; the two image keys are read below in one query.
				'update_post_meta_cache' => false,
			),
			'product'
		);
		$query    = new \WP_Query( $args );
		if ( $paged > max( 1, (int) $query->max_num_pages ) ) {
			return null;
		}

		$posts      = is_array( $query->posts ) ? $query->posts : array();
		$image_meta = self::product_image_meta( $posts );
		$attach_ids = array();
		$post_imgs  = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$ids  = array();
			$main = (int) ( $image_meta[ (int) $post->ID ]['_thumbnail_id'] ?? 0 );
			if ( $main > 0 ) {
				$ids[]               = $main;
				$attach_ids[ $main ] = true;
			}
			$gallery_raw = trim( (string) ( $image_meta[ (int) $post->ID ]['_product_image_gallery'] ?? '' ) );
			if ( '' !== $gallery_raw ) {
				foreach ( array_slice( array_filter( array_map( 'intval', explode( ',', $gallery_raw ) ) ), 0, 5 ) as $gid ) {
					if ( $gid > 0 && ! in_array( $gid, $ids, true ) ) {
						$ids[]              = $gid;
						$attach_ids[ $gid ] = true;
					}
				}
			}
			$post_imgs[ (int) $post->ID ] = $ids;
		}

		if ( function_exists( '_prime_post_caches' ) && ! empty( $attach_ids ) ) {
			_prime_post_caches( array_keys( $attach_ids ), false, true );
		}

		$entries = array();
		foreach ( $posts as $post ) {
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$loc = function_exists( 'get_permalink' ) ? (string) get_permalink( $post ) : '';
			if ( '' === $loc ) {
				continue;
			}
			$title  = trim( wp_strip_all_tags( (string) $post->post_title ) );
			$images = array();
			if ( function_exists( 'wp_get_attachment_image_url' ) ) {
				foreach ( $post_imgs[ (int) $post->ID ] ?? array() as $aid ) {
					$img_url = wp_get_attachment_image_url( $aid, 'large' );
					if ( is_string( $img_url ) && '' !== $img_url ) {
						$images[] = array(
							'loc'   => $img_url,
							'title' => $title,
						);
					}
				}
			}
			$entries[] = array(
				'loc'     => $loc,
				'lastmod' => self::mysql_gmt_to_iso( (string) $post->post_modified_gmt ),
				'images'  => $images,
			);
		}

		return self::build_product_image_xml( $entries );
	}

	/**
	 * Featured image and gallery meta of a page of products in ONE query (instead of priming every meta row).
	 *
	 * @param array<int,mixed> $posts Sitemap page posts.
	 * @return array<int,array<string,string>> Post ID => meta key => value.
	 */
	private static function product_image_meta( array $posts ): array {
		global $wpdb;
		$ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post && $post->ID > 0 ) {
				$ids[] = (int) $post->ID;
			}
		}
		if ( array() === $ids || ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->postmeta ) ) {
			return array();
		}
		$in   = implode( ',', array_map( 'intval', $ids ) );
		$rows = $wpdb->get_results(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
			WHERE post_id IN ({$in}) AND meta_key IN ('_thumbnail_id', '_product_image_gallery')",
			ARRAY_A
		);
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) ) {
				$out[ (int) $row['post_id'] ][ (string) $row['meta_key'] ] = (string) $row['meta_value'];
			}
		}
		return $out;
	}

	/**
	 * Page IDs that must stay out of XML sitemaps (Cart, Checkout, My Account, Mi Garage).
	 *
	 * @return list<int>
	 */
	private static function excluded_page_ids(): array {
		$ids    = array();
		$garage = (int) get_option( 'motored_mi_garage_page_id', 0 );
		if ( $garage > 0 ) {
			$ids[] = $garage;
		}
		if ( function_exists( 'wc_get_page_id' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $wc_page ) {
				$pid = (int) wc_get_page_id( $wc_page );
				if ( $pid > 0 ) {
					$ids[] = $pid;
				}
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Redis-cached post IDs excluded from a post-type sitemap: manually marked noindex OR carrying a custom canonical.
	 * Replaces expensive `LEFT JOIN postmeta ... IS NULL OR NOT IN` clauses on every sitemap render.
	 *
	 * @param string $post_type Post type slug.
	 * @return list<int>
	 */
	private static function excluded_post_ids( string $post_type ): array {
		$producer = static function () use ( $post_type ): array {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->postmeta ) ) {
				return array();
			}
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT pm.post_id
					FROM {$wpdb->postmeta} pm
					INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
					WHERE p.post_type = %s
						AND p.post_status = 'publish'
						AND (
							(pm.meta_key = %s AND pm.meta_value IN ('noindex,follow','noindex,nofollow'))
							OR (pm.meta_key = %s AND pm.meta_value <> '')
						)",
					$post_type,
					HeadRenderer::META_ROBOTS,
					HeadRenderer::META_CANONICAL
				)
			);
			return array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) );
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$cached = Cache::remember_locked( 'excl_posts:' . $post_type, $producer, 3600, self::CACHE_BUCKET );
			return is_array( $cached ) ? $cached : array();
		}
		return $producer();
	}

	/**
	 * Redis-cached term IDs excluded from a taxonomy sitemap: manually marked noindex OR carrying a custom canonical.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return list<int>
	 */
	private static function excluded_term_ids( string $taxonomy ): array {
		$producer = static function () use ( $taxonomy ): array {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->termmeta, $wpdb->term_taxonomy ) ) {
				return array();
			}
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT tm.term_id
					FROM {$wpdb->termmeta} tm
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = tm.term_id
					WHERE tt.taxonomy = %s
						AND (
							(tm.meta_key = %s AND tm.meta_value IN ('noindex,follow','noindex,nofollow'))
							OR (tm.meta_key = %s AND tm.meta_value <> '')
						)",
					$taxonomy,
					HeadRenderer::META_ROBOTS,
					HeadRenderer::META_CANONICAL
				)
			);
			return array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) );
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$cached = Cache::remember_locked( 'excl_terms:' . $taxonomy, $producer, 3600, self::CACHE_BUCKET );
			return is_array( $cached ) ? $cached : array();
		}
		return $producer();
	}

	/**
	 * Redis-cached `product_tag` term IDs with fewer than 2 assigned products (kept out of sitemap even when tag sitemap is on).
	 *
	 * @return list<int>
	 */
	private static function thin_tag_term_ids(): array {
		$producer = static function (): array {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->term_taxonomy ) ) {
				return array();
			}
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT term_id FROM {$wpdb->term_taxonomy} WHERE taxonomy = %s AND count < 2",
					'product_tag'
				)
			);
			return array_values( array_filter( array_map( 'intval', is_array( $ids ) ? $ids : array() ), static fn( int $id ): bool => $id > 0 ) );
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$cached = Cache::remember_locked( 'thin_tags', $producer, 3600, self::CACHE_BUCKET );
			return is_array( $cached ) ? $cached : array();
		}
		return $producer();
	}

	/**
	 * Indexable bike brand term IDs (excluding brands with zero indexable bikes AND brands manually noindexed/canonicalized).
	 *
	 * @return list<int>
	 */
	private static function indexable_brand_term_ids(): array {
		$producer = static function (): array {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships, $wpdb->term_taxonomy ) ) {
				return array();
			}
			if ( isset( $wpdb->termmeta ) ) {
				$term_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT tt.term_id
						FROM {$wpdb->term_taxonomy} tt
						INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
						INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
						INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
						LEFT JOIN {$wpdb->postmeta} bot ON bot.post_id = p.ID AND bot.meta_key = %s
						LEFT JOIN {$wpdb->termmeta} tbot ON tbot.term_id = tt.term_id AND tbot.meta_key = %s
						LEFT JOIN {$wpdb->termmeta} tcan ON tcan.term_id = tt.term_id AND tcan.meta_key = %s
						WHERE tt.taxonomy = %s
							AND p.post_type = 'motored_bike'
							AND p.post_status = 'publish'
							AND pm.meta_value = '1'
							AND (bot.meta_value IS NULL OR bot.meta_value NOT IN ('noindex,follow','noindex,nofollow'))
							AND (tbot.meta_value IS NULL OR tbot.meta_value NOT IN ('noindex,follow','noindex,nofollow'))
							AND (tcan.meta_value IS NULL OR tcan.meta_value = '')",
						self::INDEXABLE_META,
						HeadRenderer::META_ROBOTS,
						HeadRenderer::META_ROBOTS,
						HeadRenderer::META_CANONICAL,
						'motored_bike_brand'
					)
				);
			} else {
				$term_ids = $wpdb->get_col(
					$wpdb->prepare(
						"SELECT DISTINCT tt.term_id
						FROM {$wpdb->term_taxonomy} tt
						INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
						INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
						INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
						LEFT JOIN {$wpdb->postmeta} bot ON bot.post_id = p.ID AND bot.meta_key = %s
						WHERE tt.taxonomy = %s
							AND p.post_type = 'motored_bike'
							AND p.post_status = 'publish'
							AND pm.meta_value = '1'
							AND (bot.meta_value IS NULL OR bot.meta_value NOT IN ('noindex,follow','noindex,nofollow'))",
						self::INDEXABLE_META,
						HeadRenderer::META_ROBOTS,
						'motored_bike_brand'
					)
				);
			}
			return array_values( array_filter( array_map( 'intval', is_array( $term_ids ) ? $term_ids : array() ), static fn( int $id ): bool => $id > 0 ) );
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$cached = Cache::remember_locked( 'brand_terms', $producer, 3600, self::CACHE_BUCKET );
			return is_array( $cached ) ? $cached : array();
		}

		return $producer();
	}

	/**
	 * Latest W3C modification timestamp for a sitemap index entry (`post` subtype or `term` taxonomy), cached in Redis.
	 *
	 * @param string $object_type    Provider object type (`post` or `term`).
	 * @param string $object_subtype Post type or taxonomy slug.
	 */
	private static function index_lastmod_for( string $object_type, string $object_subtype ): string {
		if ( '' === $object_subtype || ! in_array( $object_type, array( 'post', 'term' ), true ) ) {
			return '';
		}
		$producer = static function () use ( $object_type, $object_subtype ): string {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts ) ) {
				return '';
			}
			if ( 'post' === $object_type ) {
				$raw = (string) $wpdb->get_var(
					$wpdb->prepare(
						"SELECT MAX(post_modified_gmt) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
						$object_subtype
					)
				);
				return self::mysql_gmt_to_iso( $raw );
			}
			if ( ! isset( $wpdb->term_relationships, $wpdb->term_taxonomy ) ) {
				return '';
			}
			$raw = (string) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT MAX(p.post_modified_gmt)
					FROM {$wpdb->term_taxonomy} tt
					INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
					INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
					WHERE tt.taxonomy = %s AND p.post_status = 'publish'",
					$object_subtype
				)
			);
			return self::mysql_gmt_to_iso( $raw );
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$cached = Cache::remember_locked( 'idx_lastmod:' . $object_type . ':' . $object_subtype, $producer, 3600, self::CACHE_BUCKET );
			return is_string( $cached ) ? $cached : '';
		}
		return $producer();
	}

	/**
	 * Term ID => latest W3C `lastmod` map for a taxonomy sitemap, computed in one GROUP BY query and cached in Redis.
	 *
	 * @param string $taxonomy Taxonomy slug.
	 * @return array<int,string>
	 */
	private static function taxonomy_lastmod_map( string $taxonomy ): array {
		static $memo = array();
		if ( isset( $memo[ $taxonomy ] ) ) {
			return $memo[ $taxonomy ];
		}
		$producer = static function () use ( $taxonomy ): array {
			global $wpdb;
			if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ) ) {
				return array();
			}
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT tt.term_id, MAX(p.post_modified_gmt) AS lastmod
					FROM {$wpdb->term_taxonomy} tt
					INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
					INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
					WHERE tt.taxonomy = %s AND p.post_status = 'publish'
					GROUP BY tt.term_id",
					$taxonomy
				),
				ARRAY_A
			);
			$map  = array();
			foreach ( is_array( $rows ) ? $rows : array() as $row ) {
				$iso = self::mysql_gmt_to_iso( (string) ( $row['lastmod'] ?? '' ) );
				if ( '' !== $iso ) {
					$map[ (int) $row['term_id'] ] = $iso;
				}
			}
			return $map;
		};

		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$cached            = Cache::remember_locked( 'tax_lastmod:' . $taxonomy, $producer, 3600, self::CACHE_BUCKET );
			$memo[ $taxonomy ] = is_array( $cached ) ? $cached : array();
		} else {
			$memo[ $taxonomy ] = $producer();
		}
		return $memo[ $taxonomy ];
	}

	/**
	 * Converts a MySQL GMT datetime string (`YYYY-MM-DD HH:MM:SS`) into W3C ISO-8601 (`c`).
	 *
	 * @param string $raw MySQL GMT datetime.
	 */
	private static function mysql_gmt_to_iso( string $raw ): string {
		$raw = trim( $raw );
		if ( '' === $raw || '0000-00-00 00:00:00' === $raw ) {
			return '';
		}
		$ts = strtotime( $raw . ' GMT' );
		return false !== $ts ? gmdate( 'c', $ts ) : '';
	}

	/**
	 * Escapes XML special characters.
	 *
	 * @param string $value Raw string.
	 */
	private static function xml_text( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
