<?php
/**
 * Native Google Merchant Center RSS/XML product feed (Redis-cached, batch-primed, zero third-party plugins).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Exposes `/feed/motored-merchant/` (and `/?feed=motored-merchant`) in Google Shopping RSS 2.0 XML format
 * (`xmlns:g="http://base.google.com/ns/1.0"`). Cached in Redis via Support\Cache; works cleanly without Redis.
 */
final class MerchantFeed {

	public const FEED_SLUG       = 'motored-merchant';
	public const CACHE_BUCKET    = 'seo_merchant_feed';
	public const REWRITE_VER_OPT = 'motored_seo_feed_rewrite_ver';
	public const REWRITE_VERSION = '1';
	private const CACHE_TTL      = 1800;
	private const BATCH_SIZE     = 100;

	/**
	 * Registers the WordPress feed endpoint (safe on init; zero DB queries or option reads here).
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'register_feed' ) );
	}

	/**
	 * Registers the `motored-merchant` feed with WordPress core unconditionally so `init` never loads `motored_seo`.
	 * Access is gated inside `render()` (returns 404 when disabled).
	 */
	public function register_feed(): void {
		if ( function_exists( 'add_feed' ) ) {
			add_feed( self::FEED_SLUG, array( $this, 'render' ) );
		}
	}

	/**
	 * Flushes rewrite rules once when the feed's on/off state (or its rule version) changes, never on every
	 * admin request: the stored version lives in REWRITE_VER_OPT (autoload=false). Skipped on admin-ajax
	 * (Heartbeat), where a flush would rewrite `rewrite_rules` on every tick.
	 */
	public static function maybe_flush_rewrites(): void {
		if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
			return;
		}
		$expected = Config::merchant_feed_enabled() ? self::REWRITE_VERSION : 'off';
		if ( (string) get_option( self::REWRITE_VER_OPT, '' ) === $expected ) {
			return;
		}
		if ( 'off' !== $expected && function_exists( 'add_feed' ) ) {
			add_feed( self::FEED_SLUG, array( new self(), 'render' ) );
		}
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
		update_option( self::REWRITE_VER_OPT, $expected, false );
	}

	/**
	 * Invalidates the cached XML feed (called on product save/stock change/settings update).
	 */
	public static function invalidate_cache(): void {
		if ( Cache::is_persistent() ) {
			Cache::bump( self::CACHE_BUCKET );
		}
	}

	/**
	 * Invalidates feed cache only when a product or variation changes publication status.
	 *
	 * @param string $new_status New status.
	 * @param string $old_status Old status.
	 * @param mixed  $post       Post object.
	 */
	public static function on_post_status_transition( string $new_status, string $old_status, $post ): void {
		if ( ! is_object( $post ) || empty( $post->post_type ) ) {
			return;
		}
		if ( ! in_array( (string) $post->post_type, array( 'product', 'product_variation' ), true ) ) {
			return;
		}
		if ( 'publish' === $new_status || 'publish' === $old_status ) {
			self::invalidate_cache();
		}
	}

	/**
	 * Public URL of the Google Merchant Center feed.
	 */
	public static function feed_url(): string {
		if ( function_exists( 'get_feed_link' ) ) {
			$url = get_feed_link( self::FEED_SLUG );
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		return add_query_arg( 'feed', self::FEED_SLUG, home_url( '/' ) );
	}

	/**
	 * Outputs the XML feed with proper headers (cached in Redis when persistent object cache is active).
	 */
	public function render(): void {
		if ( ! Config::merchant_feed_enabled() ) {
			if ( function_exists( 'status_header' ) ) {
				status_header( 404 );
			}
			return;
		}

		$producer = fn(): string => $this->generate_xml();
		if ( function_exists( 'wp_using_ext_object_cache' ) && Cache::is_persistent() ) {
			$xml = Cache::remember_locked( 'xml:v3', $producer, self::CACHE_TTL, self::CACHE_BUCKET );
			$xml = is_string( $xml ) ? $xml : $producer();
		} else {
			$xml = $producer();
		}

		if ( ! headers_sent() ) {
			header( 'Content-Type: application/xml; charset=UTF-8', true );
			header( 'X-Robots-Tag: noindex, follow', true );
			header( 'Cache-Control: public, max-age=' . self::CACHE_TTL, true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped XML document built via build_xml().
		echo $xml;
	}

	/**
	 * Builds the RSS 2.0 + Google Merchant XML string from normalized item arrays (pure, unit-testable).
	 *
	 * @param iterable $items     Normalized product feed entries.
	 * @param string   $site_name Store name.
	 * @param string   $site_url  Store home URL.
	 * @param string   $site_desc Store description.
	 * @phpstan-param iterable<array<string,mixed>> $items
	 */
	public static function build_xml( iterable $items, string $site_name, string $site_url, string $site_desc = '' ): string {
		$xml  = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
		$xml .= "<rss version=\"2.0\" xmlns:g=\"http://base.google.com/ns/1.0\">\n";
		$xml .= "<channel>\n";
		$xml .= '<title>' . self::xml_text( $site_name ) . "</title>\n";
		$xml .= '<link>' . self::xml_text( $site_url ) . "</link>\n";
		$xml .= '<description>' . self::xml_text( '' !== $site_desc ? $site_desc : $site_name ) . "</description>\n";

		foreach ( $items as $item ) {
			$id    = (string) ( $item['id'] ?? '' );
			$title = (string) ( $item['title'] ?? '' );
			$link  = (string) ( $item['link'] ?? '' );
			$img   = (string) ( $item['image_link'] ?? '' );
			$price = (string) ( $item['price'] ?? '' );
			if ( '' === $id || '' === $title || '' === $link || '' === $img || '' === $price ) {
				continue;
			}

			$xml .= "<item>\n";
			$xml .= '<g:id>' . self::xml_text( $id ) . "</g:id>\n";
			if ( ! empty( $item['item_group_id'] ) ) {
				$xml .= '<g:item_group_id>' . self::xml_text( (string) $item['item_group_id'] ) . "</g:item_group_id>\n";
			}
			$xml .= '<g:title>' . self::xml_text( self::cut( $title, 150 ) ) . "</g:title>\n";
			$xml .= '<g:description>' . self::xml_text( self::cut( (string) ( $item['description'] ?? $title ), 5000 ) ) . "</g:description>\n";
			$xml .= '<g:link>' . self::xml_text( $link ) . "</g:link>\n";
			$xml .= '<g:image_link>' . self::xml_text( $img ) . "</g:image_link>\n";

			if ( ! empty( $item['additional_images'] ) && is_array( $item['additional_images'] ) ) {
				foreach ( array_slice( $item['additional_images'], 0, 5 ) as $extra_img ) {
					if ( is_string( $extra_img ) && '' !== $extra_img ) {
						$xml .= '<g:additional_image_link>' . self::xml_text( $extra_img ) . "</g:additional_image_link>\n";
					}
				}
			}

			$xml .= '<g:availability>' . self::xml_text( (string) ( $item['availability'] ?? 'in_stock' ) ) . "</g:availability>\n";
			$xml .= '<g:price>' . self::xml_text( $price ) . "</g:price>\n";
			if ( ! empty( $item['sale_price'] ) ) {
				$xml .= '<g:sale_price>' . self::xml_text( (string) $item['sale_price'] ) . "</g:sale_price>\n";
				if ( ! empty( $item['sale_price_effective_date'] ) ) {
					$xml .= '<g:sale_price_effective_date>' . self::xml_text( (string) $item['sale_price_effective_date'] ) . "</g:sale_price_effective_date>\n";
				}
			}
			$xml .= "<g:condition>new</g:condition>\n";

			$brand = trim( (string) ( $item['brand'] ?? '' ) );
			if ( '' !== $brand ) {
				$xml .= '<g:brand>' . self::xml_text( self::cut( $brand, 70 ) ) . "</g:brand>\n";
			}
			$gtin = trim( (string) ( $item['gtin'] ?? '' ) );
			if ( '' !== $gtin ) {
				$xml .= '<g:gtin>' . self::xml_text( $gtin ) . "</g:gtin>\n";
			}
			$mpn = trim( (string) ( $item['mpn'] ?? '' ) );
			if ( '' !== $mpn ) {
				$xml .= '<g:mpn>' . self::xml_text( self::cut( $mpn, 70 ) ) . "</g:mpn>\n";
			}
			// Per Google Merchant spec: identifier_exists=no only when neither GTIN nor (brand + MPN) is present.
			if ( '' === $gtin && ( '' === $mpn || '' === $brand ) ) {
				$xml .= "<g:identifier_exists>no</g:identifier_exists>\n";
			}

			$gcat = (string) ( $item['google_product_category'] ?? '' );
			if ( '' !== $gcat ) {
				$xml .= '<g:google_product_category>' . self::xml_text( $gcat ) . "</g:google_product_category>\n";
			}
			$ptype = (string) ( $item['product_type'] ?? '' );
			if ( '' !== $ptype ) {
				$xml .= '<g:product_type>' . self::xml_text( self::cut( $ptype, 750 ) ) . "</g:product_type>\n";
			}
			$weight = trim( (string) ( $item['shipping_weight'] ?? '' ) );
			if ( '' !== $weight ) {
				$xml .= '<g:shipping_weight>' . self::xml_text( $weight ) . "</g:shipping_weight>\n";
			}

			if ( isset( $item['shipping_price'] ) && '' !== (string) $item['shipping_price'] ) {
				$xml .= "<g:shipping>\n";
				$xml .= '<g:country>' . self::xml_text( (string) ( $item['shipping_country'] ?? 'AR' ) ) . "</g:country>\n";
				$xml .= '<g:price>' . self::xml_text( (string) $item['shipping_price'] ) . "</g:price>\n";
				if ( isset( $item['shipping_handling_days'] ) && (int) $item['shipping_handling_days'] >= 0 ) {
					$xml .= "<g:min_handling_time>0</g:min_handling_time>\n";
					$xml .= '<g:max_handling_time>' . (int) $item['shipping_handling_days'] . "</g:max_handling_time>\n";
				}
				if ( isset( $item['shipping_transit_days'] ) && (int) $item['shipping_transit_days'] >= 1 ) {
					$xml .= "<g:min_transit_time>1</g:min_transit_time>\n";
					$xml .= '<g:max_transit_time>' . (int) $item['shipping_transit_days'] . "</g:max_transit_time>\n";
				}
				$xml .= "</g:shipping>\n";
			}

			$xml .= "</item>\n";
		}

		$xml .= "</channel>\n</rss>\n";
		return $xml;
	}

	/**
	 * Queries published visible WooCommerce products and compiles the XML payload.
	 */
	private function generate_xml(): string {
		$site_name = Config::org_name();
		$site_url  = home_url( '/' );
		$site_desc = Config::home_description();
		if ( '' === $site_desc && function_exists( 'get_bloginfo' ) ) {
			$site_desc = trim( (string) get_bloginfo( 'description' ) );
		}

		$currency  = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'ARS';
		$country   = Config::org_country();
		$gcat      = Config::merchant_google_category();
		$ship_cost = Config::shipping_cost();
		$ship_str  = '' !== $ship_cost ? number_format( (float) $ship_cost, 2, '.', '' ) . ' ' . $currency : '';

		return self::build_xml(
			$this->generate_items( $currency, $country, $gcat, $ship_str ),
			$site_name,
			$site_url,
			$site_desc
		);
	}

	/**
	 * Reads WooCommerce products in bounded batches, batch-primes attachments/variations, and yields eligible offers.
	 *
	 * @param string $currency ISO currency code.
	 * @param string $country  ISO-2 country code.
	 * @param string $gcat     Google product category ID/name.
	 * @param string $ship_str Formatted shipping price or empty string.
	 * @return \Generator<int,array<string,mixed>>
	 */
	private function generate_items( string $currency, string $country, string $gcat, string $ship_str ): \Generator {
		$handling    = Config::shipping_handling_days();
		$transit     = Config::shipping_transit_days();
		$weight_unit = self::normalized_weight_unit();

		foreach ( self::published_product_batches() as $batch ) {
			$eligible      = array();
			$attach_ids    = array();
			$variation_ids = array();

			foreach ( $batch as $product ) {
				if ( 'hidden' === $product->get_catalog_visibility() ) {
					continue;
				}
				$robots = (string) get_post_meta( (int) $product->get_id(), HeadRenderer::META_ROBOTS, true );
				if ( str_contains( $robots, 'noindex' ) ) {
					continue;
				}
				$eligible[] = $product;
				$main_img   = (int) $product->get_image_id();
				if ( $main_img > 0 ) {
					$attach_ids[ $main_img ] = true;
				}
				foreach ( array_slice( $product->get_gallery_image_ids(), 0, 5 ) as $gid ) {
					$gid = (int) $gid;
					if ( $gid > 0 ) {
						$attach_ids[ $gid ] = true;
					}
				}
				if ( $product->is_type( 'variable' ) ) {
					foreach ( (array) $product->get_children() as $cid ) {
						$cid = (int) $cid;
						if ( $cid > 0 ) {
							$variation_ids[ $cid ] = true;
						}
					}
				}
			}

			// Batch-prime variation posts + meta and attachment posts + meta once per 100-product chunk.
			if ( function_exists( '_prime_post_caches' ) && ! empty( $variation_ids ) ) {
				_prime_post_caches( array_keys( $variation_ids ), false, true );
			}
			$loaded_variations = array();
			if ( ! empty( $variation_ids ) && function_exists( 'wc_get_product' ) ) {
				foreach ( array_keys( $variation_ids ) as $cid ) {
					$var = wc_get_product( $cid );
					if ( $var instanceof \WC_Product && 'publish' === $var->get_status() ) {
						$loaded_variations[ $cid ] = $var;
						$vimg_id                   = (int) $var->get_image_id();
						if ( $vimg_id > 0 ) {
							$attach_ids[ $vimg_id ] = true;
						}
					}
				}
			}
			if ( function_exists( '_prime_post_caches' ) && ! empty( $attach_ids ) ) {
				_prime_post_caches( array_keys( $attach_ids ), false, true );
			}
			// Batch-prime compatibility tire index rows once per 100-product chunk so ProductLabel::label() stays O(1).
			if ( ! empty( $eligible ) && class_exists( '\Motored\Core\Modules\Compatibility\Storefront' ) ) {
				$eligible_ids = array_map( static fn( \WC_Product $p ): int => (int) $p->get_id(), $eligible );
				\Motored\Core\Modules\Compatibility\Storefront::prime_product_ids( $eligible_ids );
			}

			foreach ( $eligible as $product ) {
				$parent_data = $this->shared_product_meta( $product );
				if ( $product->is_type( 'variable' ) ) {
					foreach ( (array) $product->get_children() as $child_id ) {
						$var = $loaded_variations[ (int) $child_id ] ?? null;
						if ( ! $var instanceof \WC_Product ) {
							continue;
						}
						$entry = $this->product_to_item( $var, $currency, $country, $gcat, $ship_str, $handling, $transit, $weight_unit, $parent_data, (int) $product->get_id() );
						if ( null !== $entry ) {
							yield $entry;
						}
					}
					continue;
				}

				$entry = $this->product_to_item( $product, $currency, $country, $gcat, $ship_str, $handling, $transit, $weight_unit, $parent_data, 0 );
				if ( null !== $entry ) {
					yield $entry;
				}
			}
		}
	}

	/**
	 * Yields published parent products in batches of BATCH_SIZE in stable ID order.
	 *
	 * @return \Generator<int,list<\WC_Product>>
	 */
	private static function published_product_batches(): \Generator {
		if ( ! function_exists( 'wc_get_products' ) ) {
			return;
		}
		for ( $page = 1; ; ++$page ) {
			$products = wc_get_products(
				array(
					'status'  => 'publish',
					'limit'   => self::BATCH_SIZE,
					'page'    => $page,
					'orderby' => 'ID',
					'order'   => 'ASC',
				)
			);
			if ( ! is_array( $products ) || empty( $products ) ) {
				return;
			}
			$valid = array_values( array_filter( $products, static fn( $p ): bool => $p instanceof \WC_Product ) );
			if ( ! empty( $valid ) ) {
				yield $valid;
			}
			if ( count( $products ) < self::BATCH_SIZE ) {
				return;
			}
		}
	}

	/**
	 * Extracts shared parent product metadata (real brand without fake fallback, category breadcrumb, gallery images, description).
	 *
	 * @param \WC_Product $product Product.
	 * @return array{brand:string,product_type:string,images:list<string>,description:string}
	 */
	private function shared_product_meta( \WC_Product $product ): array {
		$pid   = (int) $product->get_id();
		$brand = ProductSchemaEnhancer::resolve_brand( $product );

		$ptype = '';
		if ( function_exists( 'get_the_terms' ) ) {
			$terms = get_the_terms( $pid, 'product_cat' );
			if ( is_array( $terms ) ) {
				$names = array();
				foreach ( $terms as $term ) {
					if ( $term instanceof \WP_Term && 'uncategorized' !== $term->slug && 'sin-categorizar' !== $term->slug ) {
						$names[] = trim( wp_strip_all_tags( $term->name ) );
					}
				}
				$ptype = implode( ' > ', array_slice( $names, 0, 3 ) );
			}
		}

		$desc = trim( (string) get_post_meta( $pid, HeadRenderer::META_DESC, true ) );
		if ( '' === $desc ) {
			$desc = self::plain( $product->get_short_description() );
		}
		if ( '' === $desc ) {
			$desc = self::plain( $product->get_description() );
		}
		if ( '' === $desc ) {
			$desc = ProductLabel::fallback_description( $product, Config::brand_name() );
		}

		return array(
			'brand'        => $brand,
			'product_type' => $ptype,
			'images'       => ProductSchemaEnhancer::product_images( $product ),
			'description'  => $desc,
		);
	}

	/**
	 * Converts one product or variation into a Google Merchant feed item array (null when ineligible).
	 *
	 * @param \WC_Product                                                                    $product     Product or variation.
	 * @param string                                                                         $currency    ISO currency code.
	 * @param string                                                                         $country     ISO-2 country code.
	 * @param string                                                                         $gcat        Google product category ID/name.
	 * @param string                                                                         $ship_str    Formatted shipping price or ''.
	 * @param int                                                                            $handling    Max shipping handling days.
	 * @param int                                                                            $transit     Max shipping transit days.
	 * @param string                                                                         $weight_unit Normalized weight unit (`kg`, `g`, `lb`, `oz`).
	 * @param array{brand:string,product_type:string,images:list<string>,description:string} $parent_data Shared parent metadata.
	 * @param int                                                                            $group_id    Parent ID for variations (0 for simple).
	 * @return array<string,mixed>|null
	 */
	private function product_to_item(
		\WC_Product $product,
		string $currency,
		string $country,
		string $gcat,
		string $ship_str,
		int $handling,
		int $transit,
		string $weight_unit,
		array $parent_data,
		int $group_id
	): ?array {
		$raw_price = $product->get_price();
		if ( ! is_numeric( $raw_price ) || (float) $raw_price <= 0 ) {
			return null;
		}
		$regular_raw = $product->get_regular_price();
		$regular_num = is_numeric( $regular_raw ) && (float) $regular_raw > 0 ? (float) $regular_raw : (float) $raw_price;
		$active_num  = (float) $raw_price;

		// Match storefront tax-display mode so Google Merchant never flags price mismatches.
		if ( function_exists( 'wc_get_price_to_display' ) ) {
			$regular = (float) wc_get_price_to_display( $product, array( 'price' => $regular_num ) );
			$active  = (float) wc_get_price_to_display( $product, array( 'price' => $active_num ) );
		} else {
			$regular = $regular_num;
			$active  = $active_num;
		}
		if ( $regular <= 0 ) {
			return null;
		}
		$sale      = $product->is_on_sale() && $active > 0 && $active < $regular ? $active : 0.0;
		$sale_date = $sale > 0 ? self::sale_effective_date( $product ) : '';

		$images = $parent_data['images'];
		if ( $group_id > 0 && (int) $product->get_image_id() > 0 && function_exists( 'wp_get_attachment_image_url' ) ) {
			$vimg = wp_get_attachment_image_url( (int) $product->get_image_id(), 'large' );
			if ( is_string( $vimg ) && '' !== $vimg ) {
				array_unshift( $images, $vimg );
				$images = array_values( array_unique( $images ) );
			}
		}
		if ( array() === $images ) {
			return null; // Google Merchant requires a product image.
		}

		$stock_status = $product->get_stock_status();
		if ( 'onbackorder' === $stock_status ) {
			$avail = 'backorder';
		} elseif ( 'instock' === $stock_status || $product->is_in_stock() ) {
			$avail = 'in_stock';
		} else {
			$avail = 'out_of_stock';
		}

		$link = $product->get_permalink();
		if ( '' === $link ) {
			return null;
		}

		$title = 0 === $group_id ? ProductLabel::label( $product ) : self::plain( $product->get_name() );
		if ( '' === $title ) {
			$title = self::plain( $product->get_name() );
		}

		$weight = '';
		if ( $product->has_weight() ) {
			$w = (float) $product->get_weight();
			if ( $w > 0 ) {
				$weight = rtrim( rtrim( number_format( $w, 3, '.', '' ), '0' ), '.' ) . ' ' . $weight_unit;
			}
		}

		return array(
			'id'                        => (string) $product->get_id(),
			'item_group_id'             => $group_id > 0 ? (string) $group_id : '',
			'title'                     => $title,
			'description'               => $parent_data['description'],
			'link'                      => $link,
			'image_link'                => $images[0],
			'additional_images'         => array_slice( $images, 1, 5 ),
			'availability'              => $avail,
			'price'                     => number_format( $regular, 2, '.', '' ) . ' ' . $currency,
			'sale_price'                => $sale > 0 ? number_format( $sale, 2, '.', '' ) . ' ' . $currency : '',
			'sale_price_effective_date' => $sale_date,
			'brand'                     => $parent_data['brand'],
			'gtin'                      => ProductSchemaEnhancer::resolve_gtin( $product ),
			'mpn'                       => trim( (string) $product->get_sku() ),
			'google_product_category'   => $gcat,
			'product_type'              => $parent_data['product_type'],
			'shipping_weight'           => $weight,
			'shipping_country'          => $country,
			'shipping_price'            => $ship_str,
			'shipping_handling_days'    => '' !== $ship_str ? $handling : null,
			'shipping_transit_days'     => '' !== $ship_str ? $transit : null,
		);
	}

	/**
	 * Formats ISO-8601 `from/to` sale date range when both scheduled sale dates exist.
	 *
	 * @param \WC_Product $product Product.
	 */
	private static function sale_effective_date( \WC_Product $product ): string {
		$from = $product->get_date_on_sale_from();
		$to   = $product->get_date_on_sale_to();
		if ( $from instanceof \DateTimeInterface && $to instanceof \DateTimeInterface ) {
			return $from->format( DATE_ATOM ) . '/' . $to->format( DATE_ATOM );
		}
		return '';
	}

	/**
	 * Maps WooCommerce weight unit setting to a Google Merchant supported unit (`kg`, `g`, `lb`, `oz`).
	 */
	private static function normalized_weight_unit(): string {
		$unit = strtolower( trim( (string) get_option( 'woocommerce_weight_unit', 'kg' ) ) );
		if ( 'lbs' === $unit ) {
			return 'lb';
		}
		return in_array( $unit, array( 'kg', 'g', 'lb', 'oz' ), true ) ? $unit : 'kg';
	}

	/**
	 * Strips tags/control characters for clean XML text nodes.
	 *
	 * @param string $raw Raw HTML/text.
	 */
	private static function plain( string $raw ): string {
		$text = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $raw ) : strip_tags( $raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback.
		$text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/', '', $text );
		$text = is_string( $text ) ? preg_replace( '/\s+/u', ' ', $text ) : '';
		return is_string( $text ) ? trim( $text ) : '';
	}

	/**
	 * Truncates text safely to Google Merchant's field length limit.
	 *
	 * @param string $text Text.
	 * @param int    $max  Max characters.
	 */
	private static function cut( string $text, int $max ): string {
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			return mb_strlen( $text, 'UTF-8' ) > $max ? rtrim( mb_substr( $text, 0, $max, 'UTF-8' ) ) : $text;
		}
		return strlen( $text ) > $max ? rtrim( substr( $text, 0, $max ) ) : $text;
	}

	/**
	 * Escapes XML special characters (`&`, `<`, `>`, `"`, `'`).
	 *
	 * @param string $value Raw string.
	 */
	private static function xml_text( string $value ): string {
		return htmlspecialchars( $value, ENT_XML1 | ENT_QUOTES, 'UTF-8' );
	}
}
