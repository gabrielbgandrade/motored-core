<?php
/**
 * Enriches WooCommerce's native Product JSON-LD with technical title, brand, GTIN, condition, seller @id, gallery images and tire specs.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Enhances WooCommerce's own `Product` structured data (never emits a duplicate Product node).
 * Uses primed product taxonomy/attribute data (0 extra SQL queries on product page views).
 */
final class ProductSchemaEnhancer {

	/**
	 * Registers WooCommerce structured data filter.
	 */
	public function register(): void {
		add_filter( 'woocommerce_structured_data_product', array( $this, 'enhance_product' ), 20, 2 );
	}

	/**
	 * Adds technical tire name, Brand (+ URL preserving WC_Brands logo), GTIN, MPN, itemCondition,
	 * seller Organization @id, gallery images and tire technical PropertyValues.
	 *
	 * @param mixed $markup  Existing WC Product schema array.
	 * @param mixed $product WC_Product instance.
	 * @return mixed
	 */
	public function enhance_product( $markup, $product ) {
		if ( ! is_array( $markup ) || ! $product instanceof \WC_Product || ! Config::enhance_wc_product_schema() ) {
			return $markup;
		}

		$pid = (int) $product->get_id();

		// Align Product.name with the clean technical tire title when the product is an indexed tire.
		if ( class_exists( '\Motored\Core\Api' ) ) {
			$card = \Motored\Core\Api::tire_card( $product );
			if ( ! empty( $card['size'] ) ) {
				$label = ProductLabel::label( $product );
				if ( '' !== $label ) {
					$markup['name'] = $label;
				}
			}
		}

		// Brand from product_brand taxonomy (with term URL) or pa_marca attribute, preserving any logo added by WC_Brands.
		$brand_info = self::resolve_brand_info( $product );
		if ( empty( $markup['brand'] ) ) {
			if ( '' !== $brand_info['name'] ) {
				$brand_node = array(
					'@type' => 'Brand',
					'name'  => $brand_info['name'],
				);
				if ( '' !== $brand_info['url'] ) {
					$brand_node['url'] = $brand_info['url'];
				}
				$markup['brand'] = $brand_node;
			}
		} elseif ( is_array( $markup['brand'] ) && empty( $markup['brand']['url'] ) && '' !== $brand_info['url'] ) {
			$markup['brand']['url'] = $brand_info['url'];
		}

		// GTIN from WooCommerce 9.2+ global unique ID (EAN/UPC/ISBN/GTIN-8/12/13/14) when valid.
		if (
			empty( $markup['gtin'] )
			&& empty( $markup['gtin8'] )
			&& empty( $markup['gtin12'] )
			&& empty( $markup['gtin13'] )
			&& empty( $markup['gtin14'] )
		) {
			$gtin = self::resolve_gtin( $product );
			if ( '' !== $gtin ) {
				$markup['gtin'] = $gtin;
			}
		}

		// MPN fallback from SKU for Google Merchant / Rich Snippets completeness.
		$sku = trim( (string) $product->get_sku() );
		if ( '' !== $sku && empty( $markup['mpn'] ) ) {
			$markup['mpn'] = $sku;
		}

		// Product gallery images (helps Google pick crisp product photography).
		$images = self::product_images( $product );
		if ( count( $images ) > 1 ) {
			$markup['image'] = $images;
		}

		// Enrich Offers with NewCondition, connected seller Organization @id, ReturnPolicy and ShippingDetails.
		if ( ! empty( $markup['offers'] ) && is_array( $markup['offers'] ) ) {
			$home             = trailingslashit( home_url( '/' ) );
			$seller           = array(
				'@type' => 'Organization',
				'@id'   => $home . '#organization',
				'name'  => Config::org_name(),
				'url'   => $home,
			);
			$policy           = self::return_policy_node();
			$shipping         = self::shipping_details_node();
			$markup['offers'] = self::enrich_offers( $markup['offers'], $seller, $policy, $shipping );
			$markup['offers'] = self::add_valid_from( $markup['offers'], self::price_valid_from( $product ) );
		}

		// WooCommerce prints `image` only from the featured image: fall back to the first gallery photo (Google requires one).
		if ( empty( $markup['image'] ) && array() !== $images ) {
			$markup['image'] = 1 === count( $images ) ? $images[0] : $images;
		}

		// Technical tire attributes as schema.org PropertyValue entries.
		$props = self::tire_properties( $product );
		if ( array() !== $props ) {
			$existing                     = isset( $markup['additionalProperty'] ) && is_array( $markup['additionalProperty'] )
				? $markup['additionalProperty']
				: array();
			$markup['additionalProperty'] = array_merge( $existing, $props );
		}

		// Clean empty description fallback so Google Rich Results never flags a missing description.
		if ( '' === trim( (string) ( $markup['description'] ?? '' ) ) && $pid > 0 ) {
			$custom_desc           = trim( (string) get_post_meta( $pid, HeadRenderer::META_DESC, true ) );
			$markup['description'] = '' !== $custom_desc ? $custom_desc : ProductLabel::fallback_description( $product, Config::brand_name() );
		}

		return $markup;
	}

	/**
	 * Resolves brand name from `product_brand` taxonomy or `pa_marca` attribute.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function resolve_brand( \WC_Product $product ): string {
		return self::resolve_brand_info( $product )['name'];
	}

	/**
	 * Resolves brand name and optional taxonomy URL from `product_brand` or `pa_marca`.
	 *
	 * @param \WC_Product $product Product.
	 * @return array{name:string,url:string}
	 */
	public static function resolve_brand_info( \WC_Product $product ): array {
		if ( function_exists( 'get_the_terms' ) ) {
			$terms = get_the_terms( (int) $product->get_id(), 'product_brand' );
			if ( is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( $term instanceof \WP_Term && '' !== trim( $term->name ) ) {
						$url = '';
						if ( function_exists( 'get_term_link' ) ) {
							$link = get_term_link( $term );
							if ( is_string( $link ) && '' !== $link ) {
								$url = $link;
							}
						}
						return array(
							'name' => trim( $term->name ),
							'url'  => $url,
						);
					}
				}
			}
		}
		return array(
			'name' => trim( (string) $product->get_attribute( 'pa_marca' ) ),
			'url'  => '',
		);
	}

	/**
	 * Extracts a valid numeric GTIN (8, 12, 13 or 14 digits) from WooCommerce's global unique ID field.
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function resolve_gtin( \WC_Product $product ): string {
		$raw    = (string) $product->get_global_unique_id();
		$digits = (string) preg_replace( '/\D+/', '', $raw );
		return in_array( strlen( $digits ), array( 8, 12, 13, 14 ), true ) ? $digits : '';
	}

	/**
	 * Collects main image + up to 5 gallery image URLs (`large` size).
	 *
	 * @param \WC_Product $product Product.
	 * @return list<string>
	 */
	public static function product_images( \WC_Product $product ): array {
		if ( ! function_exists( 'wp_get_attachment_image_url' ) ) {
			return array();
		}
		$ids  = array();
		$main = (int) $product->get_image_id();
		if ( $main > 0 ) {
			$ids[] = $main;
		}
		foreach ( array_slice( $product->get_gallery_image_ids(), 0, 5 ) as $gid ) {
			$gid = (int) $gid;
			if ( $gid > 0 && ! in_array( $gid, $ids, true ) ) {
				$ids[] = $gid;
			}
		}
		$urls = array();
		foreach ( $ids as $id ) {
			$url = wp_get_attachment_image_url( $id, 'large' );
			if ( is_string( $url ) && '' !== $url ) {
				$urls[] = $url;
			}
		}
		return $urls;
	}

	/**
	 * Builds MerchantReturnPolicy JSON-LD node when `return_days > 0`.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function return_policy_node(): ?array {
		$days = Config::return_days();
		if ( $days < 1 ) {
			return null;
		}
		return array(
			'@type'                => 'MerchantReturnPolicy',
			'applicableCountry'    => Config::org_country(),
			'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
			'merchantReturnDays'   => $days,
			'returnMethod'         => 'https://schema.org/ReturnByMail',
			'returnFees'           => 'https://schema.org/FreeReturn',
		);
	}

	/**
	 * Builds OfferShippingDetails JSON-LD node when a flat/free shipping cost is configured.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function shipping_details_node(): ?array {
		$cost = Config::shipping_cost();
		if ( '' === $cost ) {
			return null;
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'ARS';
		return array(
			'@type'               => 'OfferShippingDetails',
			'shippingRate'        => array(
				'@type'    => 'MonetaryAmount',
				'value'    => number_format( (float) $cost, 2, '.', '' ),
				'currency' => $currency,
			),
			'shippingDestination' => array(
				'@type'          => 'DefinedRegion',
				'addressCountry' => Config::org_country(),
			),
			'deliveryTime'        => array(
				'@type'        => 'ShippingDeliveryTime',
				'handlingTime' => array(
					'@type'    => 'QuantitativeValue',
					'minValue' => 0,
					'maxValue' => Config::shipping_handling_days(),
					'unitCode' => 'DAY',
				),
				'transitTime'  => array(
					'@type'    => 'QuantitativeValue',
					'minValue' => 1,
					'maxValue' => Config::shipping_transit_days(),
					'unitCode' => 'DAY',
				),
			),
		);
	}

	/**
	 * Adds `itemCondition`, connected `seller` (`@id => #organization`), `hasMerchantReturnPolicy` and `shippingDetails`.
	 *
	 * WooCommerce always pre-fills `$offer['seller']` without `@id`, so we merge our `@id` and normalized Organization
	 * fields into it instead of skipping whenever `$offer['seller']` is non-empty.
	 *
	 * @param array<int|string,mixed>  $offers   Offers payload.
	 * @param array<string,string>     $seller   Organization seller node.
	 * @param array<string,mixed>|null $policy   MerchantReturnPolicy node or null.
	 * @param array<string,mixed>|null $shipping OfferShippingDetails node or null.
	 * @return array<int|string,mixed>
	 */
	private static function enrich_offers( array $offers, array $seller, ?array $policy, ?array $shipping ): array {
		$apply = static function ( array $offer ) use ( $seller, $policy, $shipping ): array {
			$offer['itemCondition'] = $offer['itemCondition'] ?? 'https://schema.org/NewCondition';
			if ( '' !== $seller['name'] ) {
				$existing_seller = isset( $offer['seller'] ) && is_array( $offer['seller'] ) ? $offer['seller'] : array();
				$offer['seller'] = array_merge( $existing_seller, $seller );
			}
			if ( null !== $policy && empty( $offer['hasMerchantReturnPolicy'] ) ) {
				$offer['hasMerchantReturnPolicy'] = $policy;
			}
			if ( null !== $shipping && empty( $offer['shippingDetails'] ) ) {
				$offer['shippingDetails'] = $shipping;
			}
			return $offer;
		};

		if ( isset( $offers['@type'] ) ) {
			return $apply( $offers );
		}
		foreach ( $offers as $i => $offer ) {
			if ( is_array( $offer ) && isset( $offer['@type'] ) ) {
				$offers[ $i ] = $apply( $offer );
			}
		}
		return $offers;
	}

	/**
	 * Start dates of the current prices: the sale start (scheduled sale) and the last product save (regular price).
	 *
	 * @param \WC_Product $product Product.
	 * @return array{regular:string,sale:string} `Y-m-d` dates ('' when unknown).
	 */
	private static function price_valid_from( \WC_Product $product ): array {
		$saved = $product->get_date_modified() ?? $product->get_date_created();
		$from  = $product->is_on_sale() ? $product->get_date_on_sale_from() : null;
		return array(
			'regular' => $saved instanceof \DateTimeInterface ? gmdate( 'Y-m-d', $saved->getTimestamp() ) : '',
			'sale'    => $from instanceof \DateTimeInterface ? gmdate( 'Y-m-d', $from->getTimestamp() ) : '',
		);
	}

	/**
	 * Adds `validFrom` to WooCommerce's UnitPriceSpecification entries (it prints only `validThrough`, so Search
	 * Console reports "Missing field validFrom (in offers)"). The first entry is the sale price when one is running.
	 *
	 * @param array<int|string,mixed>           $offers Offers payload.
	 * @param array{regular:string,sale:string} $dates  Start dates from price_valid_from().
	 * @return array<int|string,mixed>
	 */
	public static function add_valid_from( array $offers, array $dates ): array {
		if ( '' === $dates['regular'] ) {
			return $offers;
		}
		$apply = static function ( array $offer ) use ( $dates ): array {
			if ( empty( $offer['priceSpecification'] ) || ! is_array( $offer['priceSpecification'] ) ) {
				return $offer;
			}
			$specs = isset( $offer['priceSpecification']['@type'] ) ? array( $offer['priceSpecification'] ) : $offer['priceSpecification'];
			foreach ( $specs as $i => $spec ) {
				if ( ! is_array( $spec ) || ! empty( $spec['validFrom'] ) ) {
					continue;
				}
				$type    = (string) ( $spec['priceType'] ?? '' );
				$is_sale = str_ends_with( $type, 'SalePrice' ) || ( '' === $type && 0 === $i && count( $specs ) > 1 );

				$specs[ $i ]['validFrom'] = $is_sale && '' !== $dates['sale'] ? $dates['sale'] : $dates['regular'];
			}
			$offer['priceSpecification'] = $specs;
			return $offer;
		};

		if ( isset( $offers['@type'] ) ) {
			return $apply( $offers );
		}
		foreach ( $offers as $i => $offer ) {
			if ( is_array( $offer ) && isset( $offer['@type'] ) ) {
				$offers[ $i ] = $apply( $offer );
			}
		}
		return $offers;
	}

	/**
	 * Builds schema.org PropertyValue items from visible product attributes (tire size, position, etc.).
	 *
	 * @param \WC_Product $product Product.
	 * @return list<array<string,string>>
	 */
	private static function tire_properties( \WC_Product $product ): array {
		$props = array();
		foreach ( (array) $product->get_attributes() as $slug => $attribute ) {
			if ( ! is_object( $attribute ) || ( method_exists( $attribute, 'get_visible' ) && ! $attribute->get_visible() ) ) {
				continue;
			}
			$name  = function_exists( 'wc_attribute_label' ) ? trim( (string) wc_attribute_label( (string) $slug, $product ) ) : (string) $slug;
			$value = trim( (string) $product->get_attribute( (string) $slug ) );
			if ( '' === $name || '' === $value ) {
				continue;
			}
			$props[] = array(
				'@type' => 'PropertyValue',
				'name'  => $name,
				'value' => $value,
			);
			if ( count( $props ) >= 10 ) {
				break;
			}
		}
		return $props;
	}
}
