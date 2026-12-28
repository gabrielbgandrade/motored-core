<?php
/**
 * Core SEO head renderer: document title, meta description, canonical, wp_robots, OG/Twitter, verification, rel=prev/next and JSON-LD.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Attaches to native WordPress hooks only; executes zero extra SQL queries on normal page views.
 */
final class HeadRenderer {

	public const META_TITLE     = '_motored_seo_title';
	public const META_DESC      = '_motored_seo_desc';
	public const META_ROBOTS    = '_motored_seo_robots';
	public const META_CANONICAL = '_motored_seo_canonical';

	/**
	 * Post types owned by Motored landing pages (never emit Product schema on these).
	 *
	 * @var list<string>
	 */
	private const LANDING_POST_TYPES = array( 'motored_bike', 'motored_tire_size' );

	/**
	 * All public post types supporting per-post Motored SEO overrides.
	 *
	 * @var list<string>
	 */
	public const MANAGED_POST_TYPES = array( 'product', 'page', 'post', 'motored_bike', 'motored_tire_size' );

	/**
	 * Public taxonomies supporting per-term SEO overrides (category, brand, bike brand).
	 *
	 * @var list<string>
	 */
	public const MANAGED_TAXONOMIES = array( 'product_cat', 'product_brand', 'motored_bike_brand' );

	/**
	 * Version constants of full SEO plugins that own title/description/canonical/OG/WebPage/Breadcrumb output.
	 *
	 * @var list<string>
	 */
	private const EXTERNAL_SEO_CONSTANTS = array( 'WPSEO_VERSION', 'RANK_MATH_VERSION', 'AIOSEO_VERSION', 'SEOPRESS_VERSION', 'THE_SEO_FRAMEWORK_VERSION' );

	/**
	 * Schema types an external SEO plugin already emits (ours would duplicate them).
	 *
	 * @var list<string>
	 */
	private const EXTERNAL_OWNED_SCHEMA = array( 'BreadcrumbList', 'WebPage', 'WebSite', 'Organization', 'AutoPartsStore', 'Article', 'CollectionPage' );

	/**
	 * Per-request memoized resolved context, invalidated whenever SeoContext::revision() advances.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $memo_ctx = null;

	/**
	 * SeoContext revision captured when $memo_ctx was computed.
	 *
	 * @var int
	 */
	private int $memo_rev = -1;

	/**
	 * Whether filter_robots() observed a restrictive `noindex` directive from WordPress or another module.
	 *
	 * @var bool
	 */
	private bool $robots_noindexed = false;

	/**
	 * Whether a full SEO plugin is active. Then this module steps back to what those plugins do not produce for our
	 * pages (robots rules + ItemList/FAQPage JSON-LD) so the head never carries two titles/descriptions/canonicals.
	 * Checked lazily (at hook time), so plugin load order does not matter. Filter: `motored_seo_external_plugin`.
	 */
	public static function external_seo_plugin(): bool {
		$active = false;
		foreach ( self::EXTERNAL_SEO_CONSTANTS as $const ) {
			if ( defined( $const ) ) {
				$active = true;
				break;
			}
		}
		return (bool) apply_filters( 'motored_seo_external_plugin', $active );
	}

	/**
	 * Registers frontend head, robots, canonical and title hooks.
	 */
	public function register(): void {
		add_action( 'wp', array( $this, 'sync_core_search_robots' ), 25 );
		add_filter( 'pre_get_document_title', array( $this, 'filter_document_title' ), 20 );
		add_filter( 'get_canonical_url', array( $this, 'filter_canonical_url' ), 20, 2 );
		add_filter( 'wp_robots', array( $this, 'filter_robots' ), 25 );
		add_action( 'template_redirect', array( $this, 'send_external_robots' ), 20 );
		add_action( 'wp_head', array( $this, 'render_head' ), 2 );
	}

	/**
	 * Allows the "Noindex search results" checkbox to actually disable WP core's built-in search noindex when turned off.
	 */
	public function sync_core_search_robots(): void {
		if ( function_exists( 'is_search' ) && is_search() && Config::enabled() && ! Config::noindex_search() && function_exists( 'remove_filter' ) ) {
			remove_filter( 'wp_robots', 'wp_robots_noindex_search' );
		}
	}

	/**
	 * Overrides <title> when SeoContext or per-post SEO meta supplies one.
	 *
	 * @param mixed $title Existing pre-filtered title.
	 */
	public function filter_document_title( $title ): string {
		$ctx = $this->resolved_context();
		if ( empty( $ctx ) || ! Config::enabled() || self::external_seo_plugin() ) {
			return is_string( $title ) ? $title : '';
		}
		$ctx_title = trim( (string) ( $ctx['title'] ?? '' ) );
		if ( '' !== $ctx_title ) {
			return $ctx_title;
		}
		return is_string( $title ) ? $title : '';
	}

	/**
	 * Overrides canonical URL (or suppresses WordPress's rel_canonical on noindex views so crawlers never receive conflicting signals).
	 *
	 * @param mixed $canonical Existing canonical URL.
	 * @param mixed $post      Post object.
	 * @return string|false
	 */
	public function filter_canonical_url( $canonical, $post = null ) {
		unset( $post );
		$ctx = $this->resolved_context();
		if ( ! Config::enabled() || self::external_seo_plugin() ) {
			return $canonical;
		}
		if ( $this->is_noindexed( $ctx ) ) {
			return false;
		}
		if ( empty( $ctx ) ) {
			return $canonical;
		}
		$raw = trim( (string) ( $ctx['canonical'] ?? '' ) );
		if ( '' === $raw ) {
			return $canonical;
		}
		if ( 'self' === $raw ) {
			return $this->clean_current_url();
		}
		return esc_url_raw( $raw );
	}

	/**
	 * Enforces robots directives: noindex on search, transactional pages, paged > 1 (opt-in) and non-indexable pages,
	 * plus modern rich snippet directives (`max-image-preview:large`, `max-snippet:-1`, `max-video-preview:-1`) on indexable views.
	 *
	 * @param mixed $robots Robots directives.
	 * @return array<string,mixed>
	 */
	public function filter_robots( $robots ): array {
		$robots = is_array( $robots ) ? $robots : array();
		if ( ! Config::enabled() ) {
			return $robots;
		}

		$ctx        = $this->resolved_context();
		$ctx_robots = strtolower( trim( (string) ( $ctx['robots'] ?? '' ) ) );
		$public     = (bool) get_option( 'blog_public', true );
		$is_paged   = $this->is_paginated_request();
		$is_search  = function_exists( 'is_search' ) && is_search();
		$none       = ! $public || ! empty( $robots['none'] );
		$no_index   = $none
			|| ! empty( $robots['noindex'] )
			|| ( $is_search && Config::noindex_search() )
			|| ( $is_paged && Config::noindex_paged() )
			|| str_contains( $ctx_robots, 'noindex' );
		$no_follow  = $none || ! empty( $robots['nofollow'] ) || str_contains( $ctx_robots, 'nofollow' );

		$this->robots_noindexed = $no_index;

		if ( $no_index ) {
			unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
			$robots['noindex'] = true;
			$robots['follow']  = true;
		} elseif ( str_contains( $ctx_robots, 'index' ) ) {
			$robots['index']               = true;
			$robots['follow']              = true;
			$robots['max-image-preview'] ??= 'large';
			$robots['max-snippet']       ??= '-1';
			$robots['max-video-preview'] ??= '-1';
		}

		if ( $no_follow ) {
			unset( $robots['follow'] );
			$robots['nofollow'] = true;
		}

		return $robots;
	}

	/**
	 * Preserves indexing restrictions when an external SEO plugin replaces the native robots meta output.
	 */
	public function send_external_robots(): void {
		if ( ! Config::enabled() || ! self::external_seo_plugin() || headers_sent() ) {
			return;
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Native robots policy when another plugin owns the head.
		$robots = apply_filters( 'wp_robots', array() );
		if ( ! empty( $robots['noindex'] ) ) {
			header( 'X-Robots-Tag: noindex' . ( ! empty( $robots['nofollow'] ) ? ', nofollow' : '' ), false );
		}
	}

	/**
	 * Outputs meta description, webmaster verification tags, canonical, rel=prev/next, OG/Twitter and JSON-LD.
	 */
	public function render_head(): void {
		if ( ! Config::enabled() ) {
			return;
		}
		$ctx = $this->resolved_context();
		if ( self::external_seo_plugin() ) {
			if ( ! empty( $ctx['schema'] ) && is_array( $ctx['schema'] ) && Config::schema_enabled() ) {
				$this->render_schema( $ctx['schema'], self::EXTERNAL_OWNED_SCHEMA, false );
			}
			return;
		}

		// Webmaster ownership verification tags on the front page.
		if ( function_exists( 'is_front_page' ) && is_front_page() ) {
			foreach ( Config::verification_tags() as $name => $content ) {
				echo '<meta name="' . esc_attr( $name ) . '" content="' . esc_attr( $content ) . '" />' . "\n";
			}
		}

		if ( empty( $ctx ) ) {
			return;
		}

		$desc = trim( (string) ( $ctx['description'] ?? '' ) );
		if ( '' !== $desc ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}

		$noindexed = $this->is_noindexed( $ctx );
		$canonical = $this->resolve_output_canonical( $ctx );
		if ( ! $noindexed && '' !== $canonical && ( ! function_exists( 'is_singular' ) || ! is_singular() ) ) {
			echo '<link rel="canonical" href="' . esc_url( $canonical ) . '" />' . "\n";
		}

		if ( ! $noindexed ) {
			$this->render_pagination_links();
		}

		if ( Config::og_enabled() ) {
			// WP's canonical is suppressed on noindex singulars: og:url still needs the clean page URL for shares.
			$og_url = '' === $canonical && function_exists( 'is_singular' ) && is_singular() ? $this->clean_current_url() : $canonical;
			$this->render_open_graph( $ctx, $og_url );
		}

		if ( Config::schema_enabled() && ! empty( $ctx['schema'] ) && is_array( $ctx['schema'] ) ) {
			$this->render_schema( $ctx['schema'], array(), ! $noindexed );
		}
	}

	/**
	 * Removes WooCommerce's BreadcrumbList when this module already printed one (`woocommerce_structured_data_type_for_page`).
	 *
	 * @param mixed $types Structured data types WooCommerce will print.
	 * @return mixed
	 */
	public static function drop_woocommerce_breadcrumb( $types ) {
		return is_array( $types ) ? array_values( array_diff( $types, array( 'breadcrumblist' ) ) ) : $types;
	}

	/**
	 * Removes WooCommerce's WebSite node when this module already printed one (`woocommerce_structured_data_type_for_page`).
	 *
	 * @param mixed $types Structured data types WooCommerce will print.
	 * @return mixed
	 */
	public static function drop_woocommerce_website( $types ) {
		return is_array( $types ) ? array_values( array_diff( $types, array( 'website' ) ) ) : $types;
	}

	/**
	 * Merges SeoContext with any per-post / Shop / Blog / per-term SEO override meta (memoized per SeoContext revision).
	 *
	 * @return array<string,mixed>
	 */
	private function resolved_context(): array {
		$rev = SeoContext::revision();
		if ( null !== $this->memo_ctx && $this->memo_rev === $rev ) {
			return $this->memo_ctx;
		}

		$ctx   = SeoContext::get();
		$paged = $this->current_page_number();

		if ( function_exists( 'is_singular' ) && is_singular( self::MANAGED_POST_TYPES ) && function_exists( 'get_queried_object_id' ) ) {
			$ctx = self::apply_post_meta_overrides( $ctx, (int) get_queried_object_id(), 1 );
		} elseif ( function_exists( 'is_shop' ) && is_shop() && ! ( function_exists( 'is_search' ) && is_search() ) && function_exists( 'wc_get_page_id' ) ) {
			$ctx = self::apply_post_meta_overrides( $ctx, (int) wc_get_page_id( 'shop' ), $paged );
		} elseif ( function_exists( 'is_home' ) && is_home() && ! ( function_exists( 'is_front_page' ) && is_front_page() ) ) {
			$ctx = self::apply_post_meta_overrides( $ctx, (int) get_option( 'page_for_posts', 0 ), $paged );
		} elseif ( function_exists( 'is_tax' ) && is_tax( self::MANAGED_TAXONOMIES ) && function_exists( 'get_queried_object' ) && function_exists( 'get_term_meta' ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$meta_title = trim( (string) get_term_meta( $term->term_id, self::META_TITLE, true ) );
				$meta_desc  = trim( (string) get_term_meta( $term->term_id, self::META_DESC, true ) );
				$meta_canon = trim( (string) get_term_meta( $term->term_id, self::META_CANONICAL, true ) );
				$meta_bot   = trim( (string) get_term_meta( $term->term_id, self::META_ROBOTS, true ) );
				if ( '' !== $meta_title && empty( $ctx['catalog_heading'] ) ) {
					$ctx['title'] = self::append_paged_suffix( $meta_title, $paged );
				}
				if ( '' !== $meta_desc ) {
					$ctx['description'] = $meta_desc;
				}
				if ( '' !== $meta_canon ) {
					$ctx['canonical'] = esc_url_raw( $meta_canon );
				}
				$ctx = self::merge_robots_override( $ctx, $meta_bot );
			}
		}

		$this->memo_ctx = $ctx;
		$this->memo_rev = $rev;
		return $ctx;
	}

	/**
	 * Applies per-post SEO override meta onto a context payload.
	 *
	 * @param array<string,mixed> $ctx   Base context.
	 * @param int                 $pid   Post ID.
	 * @param int                 $paged Current archive page number (1 on singular).
	 * @return array<string,mixed>
	 */
	private static function apply_post_meta_overrides( array $ctx, int $pid, int $paged ): array {
		if ( $pid <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return $ctx;
		}
		$meta_title = trim( (string) get_post_meta( $pid, self::META_TITLE, true ) );
		$meta_desc  = trim( (string) get_post_meta( $pid, self::META_DESC, true ) );
		$meta_bot   = trim( (string) get_post_meta( $pid, self::META_ROBOTS, true ) );
		$meta_canon = trim( (string) get_post_meta( $pid, self::META_CANONICAL, true ) );
		if ( '' !== $meta_title && empty( $ctx['catalog_heading'] ) ) {
			$ctx['title'] = self::append_paged_suffix( $meta_title, $paged );
		}
		if ( '' !== $meta_desc ) {
			$ctx['description'] = $meta_desc;
		}
		if ( '' !== $meta_canon ) {
			$ctx['canonical'] = esc_url_raw( $meta_canon );
		}
		return self::merge_robots_override( $ctx, $meta_bot );
	}

	/**
	 * Appends `— Page N` to an overridden archive title on page 2+ unless already present.
	 *
	 * @param string $title Overridden title.
	 * @param int    $paged Page number.
	 */
	private static function append_paged_suffix( string $title, int $paged ): string {
		if ( $paged < 2 || 1 === preg_match( '/\b(?:page|p[aá]gina)\s+' . $paged . '\b/iu', $title ) ) {
			return $title;
		}
		/* translators: 1: archive title, 2: page number. */
		return sprintf( __( '%1$s — Page %2$d', 'motored-core' ), $title, $paged );
	}

	/**
	 * Merges an explicit per-post/per-term robots meta override while preserving stricter policies.
	 *
	 * @param array<string,mixed> $ctx      Context.
	 * @param string              $meta_bot Stored override string.
	 * @return array<string,mixed>
	 */
	private static function merge_robots_override( array $ctx, string $meta_bot ): array {
		// An explicit noindex always wins. Index cannot bypass availability/indexability policy.
		if ( 'noindex,follow' === $meta_bot || 'noindex,nofollow' === $meta_bot ) {
			$ctx['robots'] = $meta_bot;
		} elseif ( 'index,follow' === $meta_bot && ! str_contains( (string) ( $ctx['robots'] ?? '' ), 'noindex' ) ) {
			$ctx['robots'] = $meta_bot;
		}
		return $ctx;
	}

	/**
	 * Whether the current request is marked `noindex` by site visibility, context, pagination, search or another filter.
	 *
	 * @param array<string,mixed> $ctx Resolved context.
	 */
	private function is_noindexed( array $ctx ): bool {
		if ( $this->robots_noindexed ) {
			return true;
		}
		if ( ! (bool) get_option( 'blog_public', true ) ) {
			return true;
		}
		$ctx_robots = strtolower( trim( (string) ( $ctx['robots'] ?? '' ) ) );
		if ( str_contains( $ctx_robots, 'noindex' ) ) {
			return true;
		}
		if ( function_exists( 'is_search' ) && is_search() && Config::noindex_search() ) {
			return true;
		}
		return $this->is_paginated_request() && Config::noindex_paged();
	}

	/**
	 * Whether the current request is page 2+ of an archive (`paged` or WooCommerce `product-page`).
	 */
	private function is_paginated_request(): bool {
		if ( function_exists( 'is_paged' ) && is_paged() ) {
			return true;
		}
		return $this->current_page_number() > 1;
	}

	/**
	 * Current archive page number (>= 1).
	 */
	private function current_page_number(): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public pagination query arg.
		$paged_get = isset( $_GET['paged'] ) && is_scalar( $_GET['paged'] ) ? absint( wp_unslash( $_GET['paged'] ) ) : 0;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public WooCommerce pagination query arg.
		$prod_page = isset( $_GET['product-page'] ) && is_scalar( $_GET['product-page'] ) ? absint( wp_unslash( $_GET['product-page'] ) ) : 0;
		$paged_qv  = function_exists( 'get_query_var' ) ? absint( get_query_var( 'paged', 0 ) ) : 0;
		return max( 1, $paged_get, $prod_page, $paged_qv );
	}

	/**
	 * Outputs `<link rel="prev">` / `<link rel="next">` on indexable paginated archives.
	 */
	private function render_pagination_links(): void {
		if ( function_exists( 'is_singular' ) && is_singular() ) {
			return;
		}
		global $wp_query;
		if ( ! isset( $wp_query ) || ! is_object( $wp_query ) || ! isset( $wp_query->max_num_pages ) ) {
			return;
		}
		$max_pages = (int) $wp_query->max_num_pages;
		if ( $max_pages < 2 ) {
			return;
		}
		$paged = max( 1, function_exists( 'get_query_var' ) ? absint( get_query_var( 'paged', 1 ) ) : 1 );
		if ( $paged > 1 && function_exists( 'get_previous_posts_page_link' ) ) {
			$prev = get_previous_posts_page_link();
			if ( is_string( $prev ) && '' !== $prev ) {
				echo '<link rel="prev" href="' . esc_url( $prev ) . '" />' . "\n";
			}
		}
		if ( $paged < $max_pages && function_exists( 'get_next_posts_page_link' ) ) {
			$next = get_next_posts_page_link( $max_pages );
			if ( is_string( $next ) && '' !== $next ) {
				echo '<link rel="next" href="' . esc_url( $next ) . '" />' . "\n";
			}
		}
	}

	/**
	 * Resolves final canonical string for OG/archive output.
	 *
	 * @param array<string,mixed> $ctx Resolved context.
	 */
	private function resolve_output_canonical( array $ctx ): string {
		$raw = trim( (string) ( $ctx['canonical'] ?? '' ) );
		if ( 'self' === $raw ) {
			return $this->clean_current_url();
		}
		if ( '' !== $raw ) {
			return esc_url_raw( $raw );
		}
		if ( function_exists( 'wp_get_canonical_url' ) ) {
			$wp_canon = wp_get_canonical_url();
			if ( is_string( $wp_canon ) && '' !== $wp_canon ) {
				return $wp_canon;
			}
		}
		return '';
	}

	/**
	 * Outputs Open Graph (including product/article metadata) and Twitter Card tags.
	 *
	 * @param array<string,mixed> $ctx       Resolved context.
	 * @param string              $canonical Canonical URL.
	 */
	private function render_open_graph( array $ctx, string $canonical ): void {
		$title = trim( (string) ( $ctx['title'] ?? '' ) );
		$desc  = trim( (string) ( $ctx['description'] ?? '' ) );
		if ( '' === $title && '' === $desc ) {
			return;
		}
		$og_type   = trim( (string) ( $ctx['og_type'] ?? 'website' ) );
		$image     = trim( (string) ( $ctx['og_image'] ?? '' ) );
		$locale    = function_exists( 'get_locale' ) ? (string) get_locale() : 'es_AR';
		$site_name = Config::org_name();
		if ( '' === $image ) {
			$image = Config::default_og_image();
		}

		echo '<meta property="og:locale" content="' . esc_attr( $locale ) . '" />' . "\n";
		if ( '' !== $site_name ) {
			echo '<meta property="og:site_name" content="' . esc_attr( $site_name ) . '" />' . "\n";
		}
		echo '<meta property="og:type" content="' . esc_attr( $og_type ) . '" />' . "\n";
		if ( '' !== $title ) {
			echo '<meta property="og:title" content="' . esc_attr( $title ) . '" />' . "\n";
		}
		if ( '' !== $desc ) {
			echo '<meta property="og:description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
		if ( '' !== $canonical ) {
			echo '<meta property="og:url" content="' . esc_url( $canonical ) . '" />' . "\n";
		}
		if ( '' !== $image ) {
			echo '<meta property="og:image" content="' . esc_url( $image ) . '" />' . "\n";
			$img_id = isset( $ctx['og_image_id'] ) ? (int) $ctx['og_image_id'] : 0;
			if ( $img_id > 0 && function_exists( 'wp_get_attachment_image_src' ) ) {
				$src = wp_get_attachment_image_src( $img_id, 'large' );
				if ( is_array( $src ) && ! empty( $src[1] ) && ! empty( $src[2] ) ) {
					echo '<meta property="og:image:width" content="' . (int) $src[1] . '" />' . "\n";
					echo '<meta property="og:image:height" content="' . (int) $src[2] . '" />' . "\n";
				}
				if ( function_exists( 'get_post_mime_type' ) ) {
					$mime = (string) get_post_mime_type( $img_id );
					if ( '' !== $mime && str_starts_with( $mime, 'image/' ) ) {
						echo '<meta property="og:image:type" content="' . esc_attr( $mime ) . '" />' . "\n";
					}
				}
				if ( function_exists( 'get_post_meta' ) ) {
					$alt = trim( (string) get_post_meta( $img_id, '_wp_attachment_image_alt', true ) );
					if ( '' === $alt ) {
						$alt = $title;
					}
					if ( '' !== $alt ) {
						echo '<meta property="og:image:alt" content="' . esc_attr( $alt ) . '" />' . "\n";
					}
				}
			}
		}

		// Product social & Meta Commerce catalog tags (WhatsApp / Facebook / Instagram / Pinterest).
		if ( ! empty( $ctx['product_meta'] ) && is_array( $ctx['product_meta'] ) ) {
			$pm = $ctx['product_meta'];
			if ( '' !== (string) ( $pm['price'] ?? '' ) ) {
				echo '<meta property="product:price:amount" content="' . esc_attr( (string) $pm['price'] ) . '" />' . "\n";
				echo '<meta property="product:price:currency" content="' . esc_attr( (string) ( $pm['currency'] ?? 'ARS' ) ) . '" />' . "\n";
			}
			if ( '' !== (string) ( $pm['availability'] ?? '' ) ) {
				echo '<meta property="product:availability" content="' . esc_attr( (string) $pm['availability'] ) . '" />' . "\n";
			}
			if ( '' !== (string) ( $pm['brand'] ?? '' ) ) {
				echo '<meta property="product:brand" content="' . esc_attr( (string) $pm['brand'] ) . '" />' . "\n";
			}
			if ( '' !== (string) ( $pm['condition'] ?? '' ) ) {
				echo '<meta property="product:condition" content="' . esc_attr( (string) $pm['condition'] ) . '" />' . "\n";
			}
			if ( '' !== (string) ( $pm['retailer_item_id'] ?? '' ) ) {
				echo '<meta property="product:retailer_item_id" content="' . esc_attr( (string) $pm['retailer_item_id'] ) . '" />' . "\n";
			}
		}

		// Article timestamps for blog posts.
		if ( ! empty( $ctx['article_meta'] ) && is_array( $ctx['article_meta'] ) ) {
			$am = $ctx['article_meta'];
			if ( '' !== (string) ( $am['published'] ?? '' ) ) {
				echo '<meta property="article:published_time" content="' . esc_attr( (string) $am['published'] ) . '" />' . "\n";
			}
			if ( '' !== (string) ( $am['modified'] ?? '' ) ) {
				echo '<meta property="article:modified_time" content="' . esc_attr( (string) $am['modified'] ) . '" />' . "\n";
			}
		}

		echo '<meta name="twitter:card" content="' . esc_attr( '' !== $image ? 'summary_large_image' : 'summary' ) . '" />' . "\n";
		if ( '' !== $title ) {
			echo '<meta name="twitter:title" content="' . esc_attr( $title ) . '" />' . "\n";
		}
		if ( '' !== $desc ) {
			echo '<meta name="twitter:description" content="' . esc_attr( $desc ) . '" />' . "\n";
		}
		if ( '' !== $image ) {
			echo '<meta name="twitter:image" content="' . esc_url( $image ) . '" />' . "\n";
		}
	}

	/**
	 * Outputs sanitized JSON-LD graph while enforcing landing-page schema guardrails and @id graph completeness.
	 *
	 * @param array<int|string,mixed> $nodes              Schema nodes.
	 * @param string[]                $skip_types         Node types to leave out (owned by an external SEO plugin).
	 * @param bool                    $include_site_nodes Whether to prepend Organization + WebSite nodes when absent.
	 */
	private function render_schema( array $nodes, array $skip_types = array(), bool $include_site_nodes = false ): void {
		$is_landing = ( function_exists( 'is_singular' ) && is_singular( self::LANDING_POST_TYPES ) )
			|| ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( self::LANDING_POST_TYPES ) )
			|| ( function_exists( 'is_tax' ) && is_tax( 'motored_bike_brand' ) );

		$clean       = array();
		$has_org     = false;
		$has_website = false;
		$has_crumb   = false;

		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
				continue;
			}
			$types = is_array( $node['@type'] ) ? array_map( 'strval', $node['@type'] ) : array( (string) $node['@type'] );
			if ( array() !== array_intersect( $types, $skip_types ) ) {
				continue;
			}
			// Non-negotiable rule: never emit Product/Vehicle/Motorcycle markup on bike/size landing pages (use CollectionPage + ItemList).
			if ( $is_landing && array() !== array_intersect( $types, array( 'Product', 'Vehicle', 'Motorcycle' ) ) ) {
				continue;
			}
			// Never emit FAQPage unless visible FAQ questions are present.
			if ( in_array( 'FAQPage', $types, true ) && ( empty( $node['mainEntity'] ) || ! is_array( $node['mainEntity'] ) ) ) {
				continue;
			}
			if ( in_array( 'Organization', $types, true ) || in_array( 'AutoPartsStore', $types, true ) ) {
				$has_org = true;
			}
			if ( in_array( 'WebSite', $types, true ) ) {
				$has_website = true;
			}
			if ( in_array( 'BreadcrumbList', $types, true ) ) {
				$has_crumb = true;
			}
			$clean[] = $node;
		}

		if ( empty( $clean ) ) {
			return;
		}

		// Ensure `#organization` and `#website` exist in the graph on every indexable page so @id references resolve.
		if ( $include_site_nodes && empty( $skip_types ) ) {
			$prefix = array();
			if ( ! $has_org ) {
				$prefix[] = SiteContextBuilder::organization_node();
			}
			if ( ! $has_website ) {
				$prefix[]    = SiteContextBuilder::website_node();
				$has_website = true;
			}
			if ( array() !== $prefix ) {
				$clean = array_merge( $prefix, $clean );
			}
		}

		if ( $has_crumb ) {
			// WooCommerce prints its own BreadcrumbList in wp_footer: keep one trail per page.
			add_filter( 'woocommerce_structured_data_type_for_page', array( self::class, 'drop_woocommerce_breadcrumb' ) );
		}
		if ( $has_website ) {
			// Prevent a duplicate WebSite node when Shop is set as the front page.
			add_filter( 'woocommerce_structured_data_type_for_page', array( self::class, 'drop_woocommerce_website' ) );
		}

		$graph = array(
			'@context' => 'https://schema.org',
			'@graph'   => $clean,
		);
		$json  = wp_json_encode( $graph, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP ); // HEX_TAG: a "</script>" in a name or FAQ cannot close the tag.
		if ( is_string( $json ) && '' !== $json ) {
			echo '<script type="application/ld+json">' . $json . '</script>' . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe JSON-LD encoded via wp_json_encode().
		}
	}

	/**
	 * Builds the current URL stripped of non-canonical query parameters (?pos, ?v, ?moto, ?filter_*).
	 */
	private function clean_current_url(): string {
		$base  = $this->clean_base_url();
		$paged = function_exists( 'get_query_var' ) ? absint( get_query_var( 'paged', 0 ) ) : 0;
		if ( $paged < 2 || ( function_exists( 'is_singular' ) && is_singular() ) ) {
			return $base;
		}
		if ( '' !== (string) get_option( 'permalink_structure' ) && ! str_contains( $base, '?' ) ) {
			return trailingslashit( $base ) . user_trailingslashit( 'page/' . $paged, 'paged' );
		}
		return add_query_arg( 'paged', $paged, $base );
	}

	/**
	 * Builds the unpaginated canonical base for the current context.
	 */
	private function clean_base_url(): string {
		if ( function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_permalink' ) ) {
			$url = get_permalink();
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		if ( function_exists( 'is_shop' ) && is_shop() && function_exists( 'wc_get_page_permalink' ) ) {
			$shop = (string) wc_get_page_permalink( 'shop' );
			if ( '' !== $shop ) {
				return $shop;
			}
		}
		if ( function_exists( 'is_tax' ) && is_tax() && function_exists( 'get_queried_object' ) && function_exists( 'get_term_link' ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$link = get_term_link( $term );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
		}
		if ( ( ( function_exists( 'is_category' ) && is_category() ) || ( function_exists( 'is_tag' ) && is_tag() ) ) && function_exists( 'get_queried_object' ) && function_exists( 'get_term_link' ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$link = get_term_link( $term );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
		}
		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive() && function_exists( 'get_post_type_archive_link' ) ) {
			$raw_pt = get_query_var( 'post_type', 'motored_bike' );
			$pt     = is_array( $raw_pt ) ? (string) reset( $raw_pt ) : (string) $raw_pt;
			$link   = '' !== $pt ? get_post_type_archive_link( $pt ) : false;
			if ( is_string( $link ) && '' !== $link ) {
				return $link;
			}
		}
		if ( function_exists( 'is_home' ) && is_home() ) {
			$posts_page = (int) get_option( 'page_for_posts', 0 );
			if ( $posts_page > 0 && function_exists( 'get_permalink' ) ) {
				$url = get_permalink( $posts_page );
				if ( is_string( $url ) && '' !== $url ) {
					return $url;
				}
			}
		}
		return home_url( '/' );
	}
}
