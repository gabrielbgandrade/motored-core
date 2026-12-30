<?php
/**
 * Site-wide SEO context builder for Home, Products, Shop/Categories/Brands, Pages, Blog and Transactional views.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Modules\CatalogFilters\FilterRenderer;
use Motored\Core\Modules\CatalogFilters\FilterState;

defined( 'ABSPATH' ) || exit;

/**
 * Populates SeoContext lazily when a dedicated module (such as BikePages) has not already set one.
 * Uses already-primed WordPress/WooCommerce objects only (0 extra SQL queries on normal page views).
 */
final class SiteContextBuilder {

	/**
	 * Query parameters that create filtered/sorted duplicate catalog views.
	 *
	 * @var list<string>
	 */
	private const FILTER_QUERY_PREFIXES = array( 'filter_', 'query_type_' );

	/**
	 * Exact query parameters that represent non-indexable catalog modifiers.
	 *
	 * @var list<string>
	 */
	private const MODIFIER_QUERY_KEYS = array(
		'orderby',
		'min_price',
		'max_price',
		'rating_filter',
		'add-to-cart',
	);

	/**
	 * Registers the site-wide context builder after BikePages (priority 20 on `wp`).
	 */
	public function register(): void {
		add_action( 'wp', array( $this, 'populate' ), 20 );
	}

	/**
	 * Builds full-site SEO metadata (title, description, canonical, robots, OG, JSON-LD) when no specialized
	 * module already populated SeoContext.
	 */
	public function populate(): void {
		if ( ! Config::site_wide() ) {
			return;
		}
		if ( ! empty( SeoContext::get() ) ) {
			return; // BikePages / SizePages / HubLinks already populated a specialized context.
		}

		if ( self::is_transactional_page() ) {
			SeoContext::set(
				array(
					'robots' => 'noindex,nofollow',
				)
			);
			return;
		}

		if ( function_exists( 'is_404' ) && is_404() ) {
			SeoContext::set( array( 'robots' => 'noindex,follow' ) );
			return;
		}

		// Search MUST be checked before is_catalog_archive(): ?s=foo&post_type=product also sets is_shop() = true.
		if ( function_exists( 'is_search' ) && is_search() ) {
			$robots = Config::noindex_search() ? 'noindex,follow' : 'index,follow';
			if ( HeadRenderer::external_seo_plugin() ) {
				SeoContext::set( array( 'robots' => $robots ) );
				return;
			}
			$query = function_exists( 'get_search_query' ) ? self::plain( (string) get_search_query() ) : '';
			$label = '' !== $query
				/* translators: %s: search query. */
				? sprintf( __( 'Search results for "%s"', 'motored-core' ), $query )
				: __( 'Search results', 'motored-core' );
			SeoContext::set(
				array(
					'title'  => self::compose_title( $label, self::site_name() ),
					'robots' => $robots,
				)
			);
			return;
		}

		// Thin WordPress archives (author pages leak admin usernames; date and attachment pages duplicate content).
		if ( self::is_thin_wp_archive() ) {
			if ( Config::noindex_author_date() ) {
				SeoContext::set( array( 'robots' => 'noindex,follow' ) );
			}
			return;
		}

		if ( HeadRenderer::external_seo_plugin() ) {
			if ( self::is_catalog_archive() && self::has_catalog_modifiers() ) {
				SeoContext::set( array( 'robots' => 'noindex,follow' ) );
			}
			return;
		}

		if ( function_exists( 'is_front_page' ) && is_front_page() ) {
			SeoContext::set( $this->build_home() );
			return;
		}

		if ( function_exists( 'is_product' ) && is_product() ) {
			SeoContext::set( $this->build_product() );
			return;
		}

		if ( self::is_catalog_archive() ) {
			SeoContext::set( $this->build_catalog_archive() );
			return;
		}

		if ( function_exists( 'is_post_type_archive' ) && is_post_type_archive( SizePages::POST_TYPE ) ) {
			SeoContext::set( $this->build_size_archive() );
			return;
		}

		if ( function_exists( 'is_singular' ) && is_singular( array( 'page', 'post' ) ) ) {
			SeoContext::set( $this->build_singular() );
			return;
		}

		if ( ( function_exists( 'is_home' ) && is_home() ) || ( function_exists( 'is_category' ) && is_category() ) || ( function_exists( 'is_tag' ) && is_tag() ) ) {
			SeoContext::set( $this->build_blog_archive() );
		}
	}

	/**
	 * Builds Organization / AutoPartsStore JSON-LD node (emitted across the whole graph so @id references resolve).
	 * Uses `AutoPartsStore` (LocalBusiness) ONLY when a complete PostalAddress is configured, so Rich Results
	 * never flags a missing required `address` field.
	 *
	 * @return array<string,mixed>
	 */
	public static function organization_node(): array {
		$home     = function_exists( 'home_url' ) ? home_url( '/' ) : '';
		$base_id  = '' !== $home ? trailingslashit( $home ) : '/';
		$name     = Config::org_name();
		$street   = Config::org_street();
		$city     = Config::org_city();
		$region   = Config::org_region();
		$postcode = Config::org_postcode();
		$country  = Config::org_country();

		$has_full_address = '' !== $street && '' !== $postcode && ( '' !== $city || '' !== $region );
		$node             = array(
			'@type' => $has_full_address ? array( 'AutoPartsStore', 'Organization' ) : 'Organization',
			'@id'   => $base_id . '#organization',
			'name'  => $name,
			'url'   => $home,
		);

		$logo = Config::org_logo();
		if ( '' !== $logo ) {
			$logo_id       = $base_id . '#logo';
			$node['logo']  = array(
				'@type'      => 'ImageObject',
				'@id'        => $logo_id,
				'url'        => $logo,
				'contentUrl' => $logo,
				'caption'    => $name,
			);
			$node['image'] = array( '@id' => $logo_id );
		}
		$phone = Config::org_phone();
		if ( '' !== $phone ) {
			$node['telephone'] = $phone;
		}
		$email = Config::org_email();
		if ( '' !== $email ) {
			$node['email'] = $email;
		}
		if ( '' !== $street || '' !== $city || '' !== $region || '' !== $postcode ) {
			$address = array(
				'@type'          => 'PostalAddress',
				'addressCountry' => $country,
			);
			if ( '' !== $street ) {
				$address['streetAddress'] = $street;
			}
			if ( '' !== $city ) {
				$address['addressLocality'] = $city;
			}
			if ( '' !== $region ) {
				$address['addressRegion'] = $region;
			}
			if ( '' !== $postcode ) {
				$address['postalCode'] = $postcode;
			}
			$node['address'] = $address;
		}
		$lat = Config::org_lat();
		$lng = Config::org_lng();
		if ( $has_full_address && '' !== $lat && '' !== $lng ) {
			$node['geo'] = array(
				'@type'     => 'GeoCoordinates',
				'latitude'  => (float) $lat,
				'longitude' => (float) $lng,
			);
		}
		$hours = Config::org_hours();
		if ( $has_full_address && array() !== $hours ) {
			$node['openingHours'] = $hours;
		}
		$socials = Config::social_profiles();
		if ( array() !== $socials ) {
			$node['sameAs'] = $socials;
		}
		return $node;
	}

	/**
	 * Builds WebSite + SearchAction JSON-LD node (shared across the site graph).
	 *
	 * @return array<string,mixed>
	 */
	public static function website_node(): array {
		$home_url  = function_exists( 'home_url' ) ? home_url( '/' ) : '';
		$base_id   = '' !== $home_url ? trailingslashit( $home_url ) : '/';
		$site_name = self::site_name();
		$tagline   = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'description' ) ) : '';
		$target    = function_exists( 'add_query_arg' )
			? add_query_arg(
				array(
					's'         => '{search_term_string}',
					'post_type' => 'product',
				),
				$home_url
			)
			: $home_url . '?s={search_term_string}&post_type=product';

		$node = array(
			'@type'           => 'WebSite',
			'@id'             => $base_id . '#website',
			'url'             => $home_url,
			'name'            => $site_name,
			'inLanguage'      => self::html_lang(),
			'publisher'       => array( '@id' => $base_id . '#organization' ),
			'potentialAction' => array(
				'@type'       => 'SearchAction',
				'target'      => array(
					'@type'       => 'EntryPoint',
					'urlTemplate' => $target,
				),
				'query-input' => 'required name=search_term_string',
			),
		);
		if ( '' !== $tagline ) {
			$node['description'] = $tagline;
		}
		return $node;
	}

	/**
	 * Whether the current request is a private/transactional WooCommerce or Mi Garage page.
	 */
	private static function is_transactional_page(): bool {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			return true;
		}
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}
		if ( function_exists( 'is_account_page' ) && is_account_page() ) {
			return true;
		}
		if ( function_exists( 'is_page' ) && is_page() ) {
			$garage_id = (int) get_option( 'motored_mi_garage_page_id', 0 );
			if ( $garage_id > 0 && is_page( $garage_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the current request is a thin author, date or media attachment archive.
	 */
	private static function is_thin_wp_archive(): bool {
		return ( function_exists( 'is_author' ) && is_author() )
			|| ( function_exists( 'is_date' ) && is_date() )
			|| ( function_exists( 'is_attachment' ) && is_attachment() );
	}

	/**
	 * Whether the current request is the Shop page or a WooCommerce product taxonomy archive.
	 */
	private static function is_catalog_archive(): bool {
		if ( function_exists( 'is_shop' ) && is_shop() ) {
			return true;
		}
		if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
			return true;
		}
		return function_exists( 'is_tax' ) && is_tax( array( 'product_brand', 'product_cat', 'product_tag' ) );
	}

	/**
	 * Whether the current URL carries non-canonical filter or sort query parameters.
	 */
	public static function has_catalog_modifiers(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only public query string inspection.
		$query = $_GET;
		foreach ( array_keys( $query ) as $raw_key ) {
			if ( ! is_string( $raw_key ) ) {
				continue;
			}
			$key = strtolower( $raw_key );
			if ( in_array( $key, self::MODIFIER_QUERY_KEYS, true ) ) {
				return true;
			}
			foreach ( self::FILTER_QUERY_PREFIXES as $prefix ) {
				if ( str_starts_with( $key, $prefix ) ) {
					return true;
				}
			}
		}
		// Combined category/brand/shop + ?product_tag= (e.g. riding-style tiles on a category page).
		if ( isset( $query['product_tag'] ) && is_scalar( $query['product_tag'] ) && '' !== trim( (string) $query['product_tag'] ) ) {
			$on_other_archive = ( function_exists( 'is_shop' ) && is_shop() )
				|| ( function_exists( 'is_product_category' ) && is_product_category() )
				|| ( function_exists( 'is_tax' ) && is_tax( 'product_brand' ) )
				|| ( function_exists( 'get_query_var' ) && '' !== (string) get_query_var( 'product_cat', '' ) );
			if ( $on_other_archive ) {
				return true;
			}
		}
		return array() !== $query && FilterState::from_query( $query )->has_any_filter();
	}

	/**
	 * Home page SEO payload (Organization/AutoPartsStore + WebSite + SearchAction).
	 *
	 * @return array<string,mixed>
	 */
	private function build_home(): array {
		$site_name = self::site_name();
		$tagline   = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'description' ) ) : '';
		$home_url  = home_url( '/' );

		$title = Config::home_title();
		if ( '' === $title ) {
			$sep = Config::title_separator();
			if ( '' !== $tagline ) {
				$title = $site_name . ' ' . $sep . ' ' . $tagline;
			} else {
				$org   = self::plain( Config::org_name() );
				$parts = preg_split( '/\s+(?:-|\x{2013}|\x{2014}|\||·)\s+/u', $org, 2 );
				if ( is_array( $parts ) && 2 === count( $parts ) && '' !== trim( $parts[0] ) && '' !== trim( $parts[1] ) ) {
					$title = trim( $parts[0] ) . ' ' . $sep . ' ' . trim( $parts[1] );
				} else {
					$title = '' !== $org ? $org : $site_name;
				}
			}
		}
		$desc = Config::home_description();
		if ( '' === $desc ) {
			$desc = '' !== $tagline
				? self::trim_text( $tagline, 155 )
				: sprintf(
					/* translators: %s: store name. */
					__( 'Motorcycle tires in Argentina. Find the exact tire size for your motorcycle at %s.', 'motored-core' ),
					$site_name
				);
		}

		$image    = Config::default_og_image();
		$image_id = 0;
		if ( '' === $image && function_exists( 'get_queried_object_id' ) ) {
			$front_id = (int) get_queried_object_id();
			if ( $front_id > 0 ) {
				$image    = self::post_image_url( $front_id );
				$image_id = '' !== $image && function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $front_id ) : 0;
			}
		}
		if ( '' === $image ) {
			$image = Config::org_logo();
		}

		return array(
			'title'       => $title,
			'description' => $desc,
			'canonical'   => $home_url,
			'robots'      => 'index,follow',
			'og_type'     => 'website',
			'og_image'    => $image,
			'og_image_id' => $image_id,
			'schema'      => array( self::organization_node(), self::website_node() ),
		);
	}

	/**
	 * WooCommerce single product SEO payload (complements WooCommerce's native Product JSON-LD with BreadcrumbList + OG product tags).
	 *
	 * @return array<string,mixed>
	 */
	private function build_product(): array {
		$pid     = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		$product = $pid > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
		if ( ! $product instanceof \WC_Product ) {
			return array();
		}

		$site_name = self::site_name();
		$label     = ProductLabel::label( $product );
		$permalink = (string) get_permalink( $pid );
		$title     = ProductLabel::seo_title( $product, $site_name, Config::title_separator(), 65 );

		$raw_desc = self::plain( $product->get_short_description() );
		if ( '' === $raw_desc ) {
			$raw_desc = self::plain( $product->get_description() );
		}
		$desc = '' !== $raw_desc ? self::trim_text( $raw_desc, 155 ) : ProductLabel::seo_description( $product, $site_name );

		$hidden = 'hidden' === $product->get_catalog_visibility();
		$image  = self::post_image_url( $pid );
		$price  = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price();
		$curr   = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'ARS';
		$status = (string) $product->get_stock_status();
		if ( 'onbackorder' === $status ) {
			$avail = 'available for order';
		} elseif ( 'instock' === $status || $product->is_in_stock() ) {
			$avail = 'in stock';
		} else {
			$avail = 'out of stock';
		}

		$brand  = ProductSchemaEnhancer::resolve_brand( $product );
		$sku    = trim( (string) $product->get_sku() );
		$crumbs = $this->product_breadcrumbs( $pid, $label, $permalink );

		return array(
			'title'        => $title,
			'description'  => $desc,
			'canonical'    => $permalink,
			'robots'       => $hidden ? 'noindex,follow' : 'index,follow',
			'og_type'      => 'product',
			'og_image'     => $image,
			'og_image_id'  => (int) $product->get_image_id(),
			'product_meta' => array(
				'price'            => is_numeric( $price ) && (float) $price > 0 ? number_format( (float) $price, 2, '.', '' ) : '',
				'currency'         => $curr,
				'availability'     => $avail,
				'brand'            => $brand,
				'condition'        => 'new',
				'retailer_item_id' => '' !== $sku ? $sku : (string) $pid,
			),
			'schema'       => array( $crumbs ),
		);
	}

	/**
	 * Shop / Product Category / Brand / Attribute archive SEO payload.
	 *
	 * @return array<string,mixed>
	 */
	private function build_catalog_archive(): array {
		$site_name = self::site_name();
		$paged     = function_exists( 'get_query_var' ) ? max( 1, absint( get_query_var( 'paged', 1 ) ) ) : 1;
		$modified  = self::has_catalog_modifiers();
		$is_shop   = function_exists( 'is_shop' ) && is_shop();

		$label       = '';
		$desc        = '';
		$base_url    = '';
		$og_image    = '';
		$og_image_id = 0;
		$robots      = $modified ? 'noindex,follow' : 'index,follow';
		$trail       = array(
			array(
				'name' => __( 'Home', 'motored-core' ),
				'url'  => home_url( '/' ),
			),
		);
		$shop_url    = self::shop_url();
		$shop_name   = self::shop_title();

		if ( $is_shop ) {
			$shop_id  = function_exists( 'wc_get_page_id' ) ? (int) wc_get_page_id( 'shop' ) : 0;
			$label    = __( 'Motorcycle Tire Catalog', 'motored-core' );
			$base_url = $shop_url;
			if ( $shop_id > 0 ) {
				$raw_excerpt = self::plain( (string) get_post_field( 'post_excerpt', $shop_id ) );
				if ( '' !== $raw_excerpt ) {
					$desc = self::trim_text( $raw_excerpt, 155 );
				}
				$og_image    = self::post_image_url( $shop_id );
				$og_image_id = '' !== $og_image && function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $shop_id ) : 0;
			}
			if ( '' === $desc ) {
				$desc = __( 'Explore the motorcycle tire catalog by size, brand or model. Check prices, updated stock and compatibility with shipping nationwide.', 'motored-core' );
			}
			$trail[] = array(
				'name' => $shop_name,
				'url'  => $shop_url,
			);
		} else {
			$term = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
			if ( ! $term instanceof \WP_Term ) {
				return array();
			}
			$label    = self::plain( $term->name );
			$link     = get_term_link( $term );
			$base_url = is_string( $link ) ? $link : home_url( '/' );
			$raw_desc = self::plain( (string) $term->description );
			if ( 'product_cat' === $term->taxonomy && 'combos' === $term->slug ) {
				$label = __( 'Motorcycle Tire Kits (Front + Rear)', 'motored-core' );
				$desc  = '' !== $raw_desc
					? self::trim_text( $raw_desc, 155 )
					: self::combos_description( (int) $term->term_id, $site_name );
			} elseif ( '' !== $raw_desc ) {
				$desc = self::trim_text( $raw_desc, 155 );
			} else {
				/* translators: 1: category or brand name, 2: store name. */
				$desc = sprintf( __( 'Motorcycle tires in %1$s. Check stock, sizes and compatibility at %2$s.', 'motored-core' ), $label, $site_name );
			}
			$thumb_id = function_exists( 'get_term_meta' ) ? (int) get_term_meta( $term->term_id, 'thumbnail_id', true ) : 0;
			if ( $thumb_id > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
				$img = wp_get_attachment_image_url( $thumb_id, 'large' );
				if ( is_string( $img ) && '' !== $img ) {
					$og_image    = $img;
					$og_image_id = $thumb_id;
				}
			}
			if ( 'product_tag' === $term->taxonomy && (int) $term->count < 2 ) {
				$robots = 'noindex,follow';
			}
			if ( '' !== $shop_url ) {
				$trail[] = array(
					'name' => $shop_name,
					'url'  => $shop_url,
				);
			}
			if ( function_exists( 'get_ancestors' ) && $term->parent > 0 ) {
				$ancestors = array_reverse( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) );
				foreach ( $ancestors as $anc_id ) {
					$anc = get_term( (int) $anc_id, $term->taxonomy );
					if ( $anc instanceof \WP_Term ) {
						$anc_link = get_term_link( $anc );
						if ( is_string( $anc_link ) ) {
							$trail[] = array(
								'name' => self::plain( $anc->name ),
								'url'  => $anc_link,
							);
						}
					}
				}
			}
			$trail[] = array(
				'name' => $label,
				'url'  => $base_url,
			);
		}

		// Reuse the same request-cached facet context as the archive header.
		$heading = $modified && FilterState::from_query()->has_any_filter() ? FilterRenderer::catalog_subject()['heading'] : '';
		if ( '' !== $heading ) {
			$label      = $heading;
			$last       = $trail[ count( $trail ) - 1 ]['name'] ?? '';
			$lower_head = function_exists( 'mb_strtolower' ) ? mb_strtolower( $heading, 'UTF-8' ) : strtolower( $heading );
			$lower_last = function_exists( 'mb_strtolower' ) ? mb_strtolower( $last, 'UTF-8' ) : strtolower( $last );
			if ( $lower_head !== $lower_last ) {
				$trail[] = array(
					'name' => $heading,
					'url'  => '',
				);
			}
		}
		$title_base = $paged > 1
			/* translators: 1: archive title, 2: page number. */
			? sprintf( __( '%1$s — Page %2$d', 'motored-core' ), $label, $paged )
			: $label;
		$title     = self::compose_title( $title_base, $site_name );
		$canonical = $modified ? '' : 'self';
		$home_id   = trailingslashit( home_url( '/' ) );
		$crumb_id  = $base_url . '#breadcrumb';

		$schema = array(
			array(
				'@type'       => 'CollectionPage',
				'@id'         => $base_url . '#webpage',
				'name'        => $label,
				'description' => $desc,
				'url'         => $base_url,
				'inLanguage'  => self::html_lang(),
				'isPartOf'    => array( '@id' => $home_id . '#website' ),
				'breadcrumb'  => array( '@id' => $crumb_id ),
			),
			self::breadcrumb_node( $trail, $crumb_id ),
		);

		return array(
			'title'           => $title,
			'description'     => $desc,
			'catalog_heading' => $heading,
			'canonical'       => $canonical,
			'robots'          => $robots,
			'og_type'         => 'website',
			'og_image'        => $og_image,
			'og_image_id'     => $og_image_id,
			'schema'          => $schema,
		);
	}

	/**
	 * Tire-size landing pages archive (`/medidas/`) SEO payload.
	 *
	 * @return array<string,mixed>
	 */
	private function build_size_archive(): array {
		$site_name   = self::site_name();
		$paged       = function_exists( 'get_query_var' ) ? max( 1, absint( get_query_var( 'paged', 1 ) ) ) : 1;
		$archive_url = function_exists( 'get_post_type_archive_link' )
			? (string) get_post_type_archive_link( SizePages::POST_TYPE )
			: home_url( '/' . SizePages::BASE_SLUG . '/' );
		$label       = __( 'Motorcycle tire sizes', 'motored-core' );
		$title_base  = $paged > 1
			/* translators: 1: archive title, 2: page number. */
			? sprintf( __( '%1$s — Page %2$d', 'motored-core' ), $label, $paged )
			: $label;
		$desc = sprintf(
			/* translators: %s: store name. */
			__( 'Browse all motorcycle tire sizes with equivalents and compatible bikes at %s.', 'motored-core' ),
			$site_name
		);
		$home_id  = trailingslashit( home_url( '/' ) );
		$crumb_id = $archive_url . '#breadcrumb';

		return array(
			'title'       => self::compose_title( $title_base, $site_name ),
			'description' => $desc,
			'canonical'   => 'self',
			'robots'      => 'index,follow',
			'og_type'     => 'website',
			'schema'      => array(
				array(
					'@type'       => 'CollectionPage',
					'@id'         => $archive_url . '#webpage',
					'name'        => $label,
					'description' => $desc,
					'url'         => $archive_url,
					'inLanguage'  => self::html_lang(),
					'isPartOf'    => array( '@id' => $home_id . '#website' ),
					'breadcrumb'  => array( '@id' => $crumb_id ),
				),
				self::breadcrumb_node(
					array(
						array(
							'name' => __( 'Home', 'motored-core' ),
							'url'  => home_url( '/' ),
						),
						array(
							'name' => $label,
							'url'  => $archive_url,
						),
					),
					$crumb_id
				),
			),
		);
	}

	/**
	 * Regular WordPress Page or Blog Post SEO payload.
	 *
	 * @return array<string,mixed>
	 */
	private function build_singular(): array {
		$pid  = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		$post = $pid > 0 && function_exists( 'get_post' ) ? get_post( $pid ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return array();
		}

		$site_name = self::site_name();
		$name      = self::plain( (string) get_the_title( $pid ) );
		$permalink = (string) get_permalink( $pid );
		$is_post   = 'post' === $post->post_type;

		$raw_desc = self::plain( (string) $post->post_excerpt );
		if ( '' === $raw_desc ) {
			$content  = function_exists( 'strip_shortcodes' ) ? strip_shortcodes( (string) $post->post_content ) : (string) $post->post_content;
			$raw_desc = self::plain( $content );
		}
		$desc  = '' !== $raw_desc ? self::trim_text( $raw_desc, 155 ) : '';
		$image = self::post_image_url( $pid );

		$trail = array(
			array(
				'name' => __( 'Home', 'motored-core' ),
				'url'  => home_url( '/' ),
			),
		);
		if ( $is_post ) {
			$posts_page_id = (int) get_option( 'page_for_posts', 0 );
			if ( $posts_page_id > 0 ) {
				$trail[] = array(
					'name' => self::plain( (string) get_the_title( $posts_page_id ) ),
					'url'  => (string) get_permalink( $posts_page_id ),
				);
			}
		}
		$trail[] = array(
			'name' => $name,
			'url'  => $permalink,
		);

		$home_id    = trailingslashit( home_url( '/' ) );
		$webpage_id = $permalink . '#webpage';
		$crumb_id   = $permalink . '#breadcrumb';
		$schema     = array(
			self::breadcrumb_node( $trail, $crumb_id ),
			array(
				'@type'       => 'WebPage',
				'@id'         => $webpage_id,
				'name'        => $name,
				'description' => $desc,
				'url'         => $permalink,
				'inLanguage'  => self::html_lang(),
				'isPartOf'    => array( '@id' => $home_id . '#website' ),
				'breadcrumb'  => array( '@id' => $crumb_id ),
			),
		);
		$extra      = array();
		if ( $is_post ) {
			$published = function_exists( 'get_post_time' ) ? (string) get_post_time( 'c', true, $post ) : '';
			$modified  = function_exists( 'get_post_modified_time' ) ? (string) get_post_modified_time( 'c', true, $post ) : '';
			$author    = function_exists( 'get_the_author_meta' ) ? self::plain( (string) get_the_author_meta( 'display_name', (int) $post->post_author ) ) : $site_name;
			$article   = array(
				'@type'            => 'Article',
				'@id'              => $permalink . '#article',
				'isPartOf'         => array( '@id' => $webpage_id ),
				'mainEntityOfPage' => array( '@id' => $webpage_id ),
				'headline'         => $name,
				'description'      => $desc,
				'inLanguage'       => self::html_lang(),
				'publisher'        => array( '@id' => $home_id . '#organization' ),
			);
			if ( '' !== $published ) {
				$article['datePublished'] = $published;
			}
			if ( '' !== $modified ) {
				$article['dateModified'] = $modified;
			}
			if ( '' !== $author ) {
				$article['author'] = array(
					'@type' => 'Person',
					'name'  => $author,
				);
			}
			if ( '' !== $image ) {
				$article['image'] = $image;
			}
			$schema[] = $article;
			$extra    = array(
				'published' => $published,
				'modified'  => $modified,
			);
		}

		return array(
			'title'        => self::compose_title( $name, $site_name ),
			'description'  => $desc,
			'canonical'    => $permalink,
			'robots'       => 'index,follow',
			'og_type'      => $is_post ? 'article' : 'website',
			'og_image'     => $image,
			'og_image_id'  => function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $pid ) : 0,
			'article_meta' => $extra,
			'schema'       => $schema,
		);
	}

	/**
	 * Blog index, category or tag archive SEO payload.
	 *
	 * @return array<string,mixed>
	 */
	private function build_blog_archive(): array {
		$site_name = self::site_name();
		$paged     = function_exists( 'get_query_var' ) ? max( 1, absint( get_query_var( 'paged', 1 ) ) ) : 1;
		$label     = '';
		$desc      = '';
		$base_url  = home_url( '/' );
		$og_image  = '';
		$image_id  = 0;

		if ( function_exists( 'is_home' ) && is_home() ) {
			$pid      = (int) get_option( 'page_for_posts', 0 );
			$label    = $pid > 0 ? self::plain( (string) get_the_title( $pid ) ) : __( 'Blog', 'motored-core' );
			$desc     = $pid > 0 ? self::trim_text( self::plain( (string) get_post_field( 'post_excerpt', $pid ) ), 155 ) : '';
			$base_url = $pid > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : home_url( '/' );
			if ( $pid > 0 ) {
				$og_image = self::post_image_url( $pid );
				$image_id = '' !== $og_image && function_exists( 'get_post_thumbnail_id' ) ? (int) get_post_thumbnail_id( $pid ) : 0;
			}
		} else {
			$term = function_exists( 'get_queried_object' ) ? get_queried_object() : null;
			if ( $term instanceof \WP_Term ) {
				$label    = self::plain( $term->name );
				$desc     = self::trim_text( self::plain( (string) $term->description ), 155 );
				$link     = function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
				$base_url = is_string( $link ) && '' !== $link ? $link : home_url( '/' );
			}
		}
		if ( '' === $label ) {
			return array();
		}
		$title_base = $paged > 1
			/* translators: 1: archive title, 2: page number. */
			? sprintf( __( '%1$s — Page %2$d', 'motored-core' ), $label, $paged )
			: $label;
		$home_id  = trailingslashit( home_url( '/' ) );
		$crumb_id = $base_url . '#breadcrumb';

		return array(
			'title'       => self::compose_title( $title_base, $site_name ),
			'description' => $desc,
			'canonical'   => 'self',
			'robots'      => 'index,follow',
			'og_type'     => 'website',
			'og_image'    => $og_image,
			'og_image_id' => $image_id,
			'schema'      => array(
				array(
					'@type'       => 'CollectionPage',
					'@id'         => $base_url . '#webpage',
					'name'        => $label,
					'description' => $desc,
					'url'         => $base_url,
					'inLanguage'  => self::html_lang(),
					'isPartOf'    => array( '@id' => $home_id . '#website' ),
					'breadcrumb'  => array( '@id' => $crumb_id ),
				),
				self::breadcrumb_node(
					array(
						array(
							'name' => __( 'Home', 'motored-core' ),
							'url'  => home_url( '/' ),
						),
						array(
							'name' => $label,
							'url'  => $base_url,
						),
					),
					$crumb_id
				),
			),
		);
	}

	/**
	 * Builds product BreadcrumbList JSON-LD: Home -> Shop -> Category chain -> Product.
	 *
	 * @param int    $pid       Product ID.
	 * @param string $name      Product display label.
	 * @param string $permalink Product URL.
	 * @return array<string,mixed>
	 */
	private function product_breadcrumbs( int $pid, string $name, string $permalink ): array {
		$trail    = array(
			array(
				'name' => __( 'Home', 'motored-core' ),
				'url'  => home_url( '/' ),
			),
		);
		$shop_url = self::shop_url();
		if ( '' !== $shop_url ) {
			$trail[] = array(
				'name' => self::shop_title(),
				'url'  => $shop_url,
			);
		}
		if ( function_exists( 'get_the_terms' ) ) {
			$terms = get_the_terms( $pid, 'product_cat' );
			if ( is_array( $terms ) && ! empty( $terms ) ) {
				$primary = self::pick_deepest_term( $terms );
				if ( $primary instanceof \WP_Term ) {
					if ( function_exists( 'get_ancestors' ) && $primary->parent > 0 ) {
						foreach ( array_reverse( get_ancestors( $primary->term_id, 'product_cat', 'taxonomy' ) ) as $anc_id ) {
							$anc = get_term( (int) $anc_id, 'product_cat' );
							if ( $anc instanceof \WP_Term ) {
								$link = get_term_link( $anc );
								if ( is_string( $link ) ) {
									$trail[] = array(
										'name' => self::plain( $anc->name ),
										'url'  => $link,
									);
								}
							}
						}
					}
					$link = get_term_link( $primary );
					if ( is_string( $link ) ) {
						$trail[] = array(
							'name' => self::plain( $primary->name ),
							'url'  => $link,
						);
					}
				}
			}
		}
		$trail[] = array(
			'name' => $name,
			'url'  => $permalink,
		);
		return self::breadcrumb_node( $trail, $permalink . '#breadcrumb' );
	}

	/**
	 * Picks the most specific (non-uncategorized, deepest ancestor chain) product category term.
	 *
	 * @param array<int,mixed> $terms WP_Term list.
	 */
	public static function pick_deepest_term( array $terms ): ?\WP_Term {
		$best       = null;
		$best_depth = -1;
		foreach ( $terms as $term ) {
			if ( ! $term instanceof \WP_Term ) {
				continue;
			}
			if ( 'uncategorized' === $term->slug || 'sin-categorizar' === $term->slug ) {
				continue;
			}
			$depth = 0;
			if ( $term->parent > 0 ) {
				$depth = function_exists( 'get_ancestors' )
					? count( get_ancestors( $term->term_id, $term->taxonomy, 'taxonomy' ) )
					: 1;
			}
			if ( $depth > $best_depth ) {
				$best       = $term;
				$best_depth = $depth;
			}
		}
		return $best;
	}

	/**
	 * Builds a schema.org BreadcrumbList node.
	 *
	 * @param list<array{name:string,url:string}> $items Breadcrumb items.
	 * @param string                              $id    Optional schema @id.
	 * @return array<string,mixed>
	 */
	private static function breadcrumb_node( array $items, string $id = '' ): array {
		$list = array();
		$pos  = 1;
		foreach ( $items as $item ) {
			if ( '' === $item['name'] ) {
				continue;
			}
			$entry = array(
				'@type'    => 'ListItem',
				'position' => $pos++,
				'name'     => $item['name'],
			);
			if ( '' !== $item['url'] ) {
				$entry['item'] = $item['url'];
			}
			$list[] = $entry;
		}
		$node = array(
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $list,
		);
		if ( '' !== $id ) {
			$node['@id'] = $id;
		}
		return $node;
	}

	/**
	 * Joins page label + separator + site name cleanly (avoiding duplicate brand suffix).
	 *
	 * @param string $label     Page/product title.
	 * @param string $site_name Store name.
	 */
	private static function compose_title( string $label, string $site_name ): string {
		if ( '' === $site_name || stripos( $label, $site_name ) !== false ) {
			return $label;
		}
		return $label . ' ' . Config::title_separator() . ' ' . $site_name;
	}

	/**
	 * Featured image URL (`large` sub-size) for a post/product.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function post_image_url( int $post_id ): string {
		if ( ! function_exists( 'get_post_thumbnail_id' ) || ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return '';
		}
		$thumb_id = (int) get_post_thumbnail_id( $post_id );
		if ( $thumb_id < 1 ) {
			return '';
		}
		$url = wp_get_attachment_image_url( $thumb_id, 'large' );
		return is_string( $url ) ? $url : '';
	}

	/**
	 * Store brand for titles and copy ("… | Motored"): Config::brand_name().
	 */
	private static function site_name(): string {
		return self::plain( Config::brand_name() );
	}

	/**
	 * WooCommerce Shop page URL.
	 */
	private static function shop_url(): string {
		if ( function_exists( 'wc_get_page_permalink' ) ) {
			return (string) wc_get_page_permalink( 'shop' );
		}
		return '';
	}

	/**
	 * WooCommerce Shop page title.
	 */
	private static function shop_title(): string {
		if ( function_exists( 'wc_get_page_id' ) ) {
			$id = (int) wc_get_page_id( 'shop' );
			if ( $id > 0 && function_exists( 'get_the_title' ) ) {
				$t = self::plain( (string) get_the_title( $id ) );
				if ( '' !== $t ) {
					return $t;
				}
			}
		}
		return __( 'Shop', 'motored-core' );
	}

	/**
	 * BCP-47 language tag for JSON-LD `inLanguage`.
	 */
	private static function html_lang(): string {
		$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'es_AR';
		return str_replace( '_', '-', $locale );
	}

	/**
	 * Builds a data-driven meta description for the `combos` category from real in-stock kits, min price and brands.
	 *
	 * @param int    $term_id   Category term ID.
	 * @param string $site_name Store brand name.
	 */
	private static function combos_description( int $term_id, string $site_name ): string {
		$stats = self::combos_category_stats( $term_id );
		$count = $stats['count'];
		if ( $count <= 0 ) {
			return sprintf(
				/* translators: %s: store name. */
				__( 'Front and rear motorcycle tire kits at %s. Check available combos, sizes and compatibility with shipping nationwide.', 'motored-core' ),
				$site_name
			);
		}
		$count_str  = function_exists( 'number_format_i18n' ) ? number_format_i18n( $count ) : (string) $count;
		$price_part = '';
		if ( null !== $stats['min_price'] && $stats['min_price'] > 0.0 ) {
			$raw       = function_exists( 'wc_price' ) ? wp_strip_all_tags( (string) wc_price( $stats['min_price'] ) ) : '$' . number_format( $stats['min_price'], 0, ',', '.' );
			$clean     = preg_replace( '/\x{00A0}+|\s+/u', ' ', html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) );
			$price_txt = is_string( $clean ) ? trim( $clean ) : trim( $raw );
			/* translators: %s: lowest formatted price. */
			$price_part = ' ' . sprintf( __( 'from %s', 'motored-core' ), $price_txt );
		}
		$brands = $stats['brands'];
		if ( array() !== $brands ) {
			$desc = sprintf(
				/* translators: 1: combo count, 2: optional " from $X", 3: comma-separated brands. */
				_n( 'Buy front + rear motorcycle tire kits: %1$s combo in stock%2$s. Brands like %3$s with shipping nationwide.', 'Buy front + rear motorcycle tire kits: %1$s combos in stock%2$s. Brands like %3$s with shipping nationwide.', $count, 'motored-core' ),
				$count_str,
				$price_part,
				implode( ', ', $brands )
			);
		} else {
			$desc = sprintf(
				/* translators: 1: combo count, 2: optional " from $X". */
				_n( 'Buy front + rear motorcycle tire kits: %1$s combo in stock%2$s. Shipping nationwide.', 'Buy front + rear motorcycle tire kits: %1$s combos in stock%2$s. Shipping nationwide.', $count, 'motored-core' ),
				$count_str,
				$price_part
			);
		}
		return self::trim_text( $desc, 155 );
	}

	/**
	 * Queries real in-stock count, minimum price and up to 3 brands for a product category term (combos archive only).
	 *
	 * @param int $term_id Category term ID.
	 * @return array{count:int,min_price:float|null,brands:list<string>}
	 */
	private static function combos_category_stats( int $term_id ): array {
		global $wpdb;
		$empty = array(
			'count'     => 0,
			'min_price' => null,
			'brands'    => array(),
		);
		if ( $term_id <= 0 || ! isset( $wpdb ) || ! $wpdb instanceof \wpdb ) {
			return $empty;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Single combos archive query.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				// @phpstan-ignore argument.type (Table names come strictly from $wpdb properties.)
				"SELECT COUNT(DISTINCT p.ID) AS cnt, MIN(CASE WHEN pm_p.meta_value + 0 > 0 THEN pm_p.meta_value + 0 ELSE NULL END) AS min_p
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' AND tt.term_id = %d
				INNER JOIN {$wpdb->postmeta} pm_s ON pm_s.post_id = p.ID AND pm_s.meta_key = '_stock_status' AND pm_s.meta_value = 'instock'
				LEFT JOIN {$wpdb->postmeta} pm_p ON pm_p.post_id = p.ID AND pm_p.meta_key = '_price'
				WHERE p.post_type = 'product' AND p.post_status = 'publish'",
				$term_id
			),
			ARRAY_A
		);
		$count = is_array( $row ) ? (int) ( $row['cnt'] ?? 0 ) : 0;
		$min_p = is_array( $row ) && isset( $row['min_p'] ) && is_numeric( $row['min_p'] ) ? (float) $row['min_p'] : null;
		if ( $count <= 0 ) {
			return $empty;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Single combos archive query.
		$brand_rows = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore argument.type (Table names come strictly from $wpdb properties.)
				"SELECT bt.name
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat' AND tt.term_id = %d
				INNER JOIN {$wpdb->postmeta} pm_s ON pm_s.post_id = p.ID AND pm_s.meta_key = '_stock_status' AND pm_s.meta_value = 'instock'
				INNER JOIN {$wpdb->term_relationships} btr ON btr.object_id = p.ID
				INNER JOIN {$wpdb->term_taxonomy} btt ON btt.term_taxonomy_id = btr.term_taxonomy_id AND btt.taxonomy = 'product_brand'
				INNER JOIN {$wpdb->terms} bt ON bt.term_id = btt.term_id
				WHERE p.post_type = 'product' AND p.post_status = 'publish'
				GROUP BY bt.term_id, bt.name
				ORDER BY COUNT(DISTINCT p.ID) DESC, bt.name ASC
				LIMIT 3",
				$term_id
			)
		);
		$brands = array();
		foreach ( is_array( $brand_rows ) ? $brand_rows : array() as $bname ) {
			if ( is_string( $bname ) && '' !== trim( $bname ) ) {
				$brands[] = trim( $bname );
			}
		}
		return array(
			'count'     => $count,
			'min_price' => $min_p,
			'brands'    => $brands,
		);
	}

	/**
	 * Strips tags and collapses whitespace.
	 *
	 * @param string $raw Raw HTML/text.
	 */
	private static function plain( string $raw ): string {
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $raw ) : strip_tags( $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback.
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/\s+/u', ' ', $text );
		return is_string( $text ) ? trim( $text ) : '';
	}

	/**
	 * Trims text on a word boundary to fit SERP snippet length.
	 *
	 * @param string $text Plain text.
	 * @param int    $max  Maximum characters.
	 */
	private static function trim_text( string $text, int $max ): string {
		if ( '' === $text ) {
			return '';
		}
		$len = function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
		if ( $len <= $max ) {
			return $text;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max - 1, 'UTF-8' ) : substr( $text, 0, $max - 1 );
		$sp  = strrpos( $cut, ' ' );
		if ( false !== $sp && $sp > (int) ( $max * 0.6 ) ) {
			$cut = substr( $cut, 0, $sp );
		}
		return rtrim( $cut, " \t\n\r\0\x0B.,;:-" ) . '…';
	}
}
