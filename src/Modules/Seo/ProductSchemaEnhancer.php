<?php
/**
 * Enriches WooCommerce's native Product JSON-LD with technical title, brand, GTIN, condition, seller @id, gallery images and tire specs.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Modules\Shipping\Arrival;
use Motored\Core\Modules\Shipping\Config as ShippingConfig;
use Motored\Core\Modules\Shipping\Postcode;
use Motored\Core\Modules\Shipping\RateRules;
use Motored\Core\Modules\Shipping\ZoneSummary;

defined( 'ABSPATH' ) || exit;

/**
 * Enhances WooCommerce's own `Product` structured data (never emits a duplicate Product node).
 * Uses primed product taxonomy/attribute data (0 extra SQL queries on product page views).
 */
final class ProductSchemaEnhancer {

	/**
	 * Per-request memo of parsed WooCommerce shipping zone definitions.
	 *
	 * @var list<array{destinations:list<array<string,mixed>>,method_id:string,cost:float,free_from:float,eta:string,days:string,cutoff:string}>|null
	 */
	private static ?array $shipping_zones_memo = null;

	/**
	 * Resets per-request memos (for unit tests).
	 */
	public static function reset(): void {
		self::$shipping_zones_memo = null;
	}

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
			$shipping         = self::shipping_details_for_product( $product );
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
	 * Builds OfferShippingDetails JSON-LD node(s) for a product from manual override or real WooCommerce shipping zones.
	 *
	 * @param \WC_Product $product Product.
	 * @return array<int|string,mixed>|null
	 */
	public static function shipping_details_for_product( \WC_Product $product ): ?array {
		if ( ! $product->needs_shipping() || $product->is_type( 'external' ) ) {
			return null;
		}
		if ( '' !== Config::shipping_cost() ) {
			return self::shipping_details_node();
		}
		$zones = self::load_shipping_zones();
		if ( array() === $zones ) {
			return null;
		}
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : 'ARS';
		$price    = function_exists( 'wc_get_price_to_display' ) ? (float) wc_get_price_to_display( $product ) : (float) $product->get_price();
		$price    = max( 0.0, $price );
		$country  = Config::org_country();
		return self::build_shipping_details_from_zones( $zones, $price, $currency, $country );
	}

	/**
	 * Builds OfferShippingDetails node(s) from parsed shipping zone rules and a product price.
	 *
	 * @param list<array{destinations:list<array<string,mixed>>,method_id:string,cost:float,free_from:float,eta:string,days:string,cutoff:string}> $zones    Parsed zone rules.
	 * @param float                                                                                                                                $price    Product display price.
	 * @param string                                                                                                                               $currency ISO currency code.
	 * @param string                                                                                                                               $country  Default ISO country code.
	 * @return array<int|string,mixed>|null
	 */
	public static function build_shipping_details_from_zones( array $zones, float $price, string $currency, string $country ): ?array {
		$price = max( 0.0, $price );
		$out   = array();

		foreach ( $zones as $zone ) {
			if ( 'free_shipping' === $zone['method_id'] ) {
				if ( 0.0 === $zone['free_from'] || ( $zone['free_from'] > 0.0 && $price >= $zone['free_from'] ) ) {
					$rate = 0.0;
				} else {
					continue;
				}
			} else {
				$rate = RateRules::cost( $zone['cost'], $zone['free_from'], $price );
			}
			$times = self::parse_delivery_times( $zone['eta'], $zone['days'], $zone['cutoff'] );
			$dests = array();
			foreach ( $zone['destinations'] as $dest ) {
				if ( '' === ( $dest['addressCountry'] ?? '' ) ) {
					$dest['addressCountry'] = $country;
				}
				$dests[] = $dest;
			}
			$out[] = array(
				'@type'               => 'OfferShippingDetails',
				'shippingRate'        => array(
					'@type'    => 'MonetaryAmount',
					'value'    => number_format( $rate, 2, '.', '' ),
					'currency' => $currency,
				),
				'shippingDestination' => 1 === count( $dests ) ? $dests[0] : $dests,
				'deliveryTime'        => array(
					'@type'        => 'ShippingDeliveryTime',
					'handlingTime' => array(
						'@type'    => 'QuantitativeValue',
						'minValue' => $times['handling_min'],
						'maxValue' => $times['handling_max'],
						'unitCode' => 'DAY',
					),
					'transitTime'  => array(
						'@type'    => 'QuantitativeValue',
						'minValue' => $times['transit_min'],
						'maxValue' => $times['transit_max'],
						'unitCode' => 'DAY',
					),
				),
			);
		}

		if ( array() === $out ) {
			return null;
		}
		return 1 === count( $out ) ? $out[0] : $out;
	}

	/**
	 * Reads real WooCommerce shipping zones once per request into compact, non-overlapping definitions.
	 *
	 * @return list<array{destinations:list<array<string,mixed>>,method_id:string,cost:float,free_from:float,eta:string,days:string,cutoff:string}>
	 */
	private static function load_shipping_zones(): array {
		if ( null !== self::$shipping_zones_memo ) {
			return self::$shipping_zones_memo;
		}
		self::$shipping_zones_memo = array();
		if ( ! class_exists( '\WC_Shipping_Zones' ) || ! class_exists( '\WC_Shipping_Zone' ) ) {
			return self::$shipping_zones_memo;
		}
		if ( function_exists( 'wc_shipping_enabled' ) && ! wc_shipping_enabled() ) {
			return self::$shipping_zones_memo;
		}

		$country        = Config::org_country();
		$raw            = \WC_Shipping_Zones::get_shipping_zones();
		$zones          = array();
		$claimed_ranges = array();
		foreach ( $raw as $z ) {
			if ( $z instanceof \WC_Shipping_Zone ) {
				$zones[] = $z;
			} elseif ( is_array( $z ) && isset( $z['id'] ) ) {
				$zones[] = new \WC_Shipping_Zone( (int) $z['id'] );
			}
		}
		$zones[] = new \WC_Shipping_Zone( 0 );

		foreach ( $zones as $zone ) {
			$methods = $zone->get_shipping_methods( true );
			if ( ! is_array( $methods ) ) {
				continue;
			}
			$selected = null;
			foreach ( $methods as $method ) {
				if ( ! $method instanceof \WC_Shipping_Method || ! $method->is_enabled() ) {
					continue;
				}
				if ( 'local_pickup' === $method->id || $method->supports( 'local-pickup' ) ) {
					continue;
				}
				$settings = is_array( $method->instance_settings ) ? $method->instance_settings : array();
				$cutoff   = isset( $settings[ ShippingConfig::FIELD_CUTOFF ] ) && is_scalar( $settings[ ShippingConfig::FIELD_CUTOFF ] ) ? trim( (string) $settings[ ShippingConfig::FIELD_CUTOFF ] ) : '';
				if ( 'free_shipping' === $method->id ) {
					$from = ZoneSummary::free_from( 'free_shipping', $settings );
					if ( null === $from ) {
						continue;
					}
					$selected = array(
						'method_id' => 'free_shipping',
						'cost'      => 0.0,
						'free_from' => $from,
						'eta'       => RateRules::eta( $settings ),
						'days'      => isset( $settings[ ShippingConfig::FIELD_DAYS ] ) && is_scalar( $settings[ ShippingConfig::FIELD_DAYS ] ) ? trim( (string) $settings[ ShippingConfig::FIELD_DAYS ] ) : '',
						'cutoff'    => $cutoff,
					);
					break;
				}
				if ( 'flat_rate' === $method->id ) {
					$raw_cost = isset( $settings['cost'] ) && is_scalar( $settings['cost'] ) ? trim( (string) $settings['cost'] ) : '';
					if ( '' === $raw_cost ) {
						$cost = 0.0;
					} else {
						$normalized = str_replace( ',', '.', $raw_cost );
						if ( ! is_numeric( $normalized ) || (float) $normalized < 0 ) {
							// Skip dynamic formulas/postcode-calculated rates so we never invent a value.
							continue;
						}
						$cost = (float) $normalized;
					}
					$selected = array(
						'method_id' => 'flat_rate',
						'cost'      => $cost,
						'free_from' => RateRules::free_from( $settings ),
						'eta'       => RateRules::eta( $settings ),
						'days'      => isset( $settings[ ShippingConfig::FIELD_DAYS ] ) && is_scalar( $settings[ ShippingConfig::FIELD_DAYS ] ) ? trim( (string) $settings[ ShippingConfig::FIELD_DAYS ] ) : '',
						'cutoff'    => $cutoff,
					);
					break;
				}
			}
			if ( null === $selected ) {
				continue;
			}
			$destinations = self::compact_zone_destinations( $zone, $country, $claimed_ranges );
			if ( array() === $destinations ) {
				continue;
			}
			self::$shipping_zones_memo[] = array(
				'destinations' => $destinations,
				'method_id'    => $selected['method_id'],
				'cost'         => $selected['cost'],
				'free_from'    => $selected['free_from'],
				'eta'          => $selected['eta'],
				'days'         => $selected['days'],
				'cutoff'       => $selected['cutoff'],
			);
		}
		return self::$shipping_zones_memo;
	}

	/**
	 * Builds compact, non-overlapping DefinedRegion entries for a WooCommerce shipping zone.
	 *
	 * Postcode-range zones stay as `postalCodeRange` and record their intervals in `$claimed_ranges`.
	 * State-based zones emit explicit `addressRegion` values and split any state that overlaps earlier
	 * postcode ranges into complementary `postalCodeRange` entries so zones never overlap.
	 *
	 * @param \WC_Shipping_Zone                                     $zone           Shipping zone.
	 * @param string                                                $country        Default store country code.
	 * @param array<string,list<array{min:int,max:int,digits:int}>> $claimed_ranges Claimed postcode intervals by country (updated in place).
	 * @return list<array<string,mixed>>
	 */
	private static function compact_zone_destinations( \WC_Shipping_Zone $zone, string $country, array &$claimed_ranges ): array {
		$locations = $zone->get_zone_locations( 'edit' );
		if ( ! is_array( $locations ) || array() === $locations ) {
			return array();
		}
		$zone_country = $country;
		$ranges       = array();
		$range_meta   = array();
		$states       = array();
		$has_country  = false;

		foreach ( $locations as $location ) {
			if ( ! is_object( $location ) || ! isset( $location->type, $location->code ) || ! is_string( $location->code ) ) {
				continue;
			}
			$code = trim( $location->code );
			if ( 'country' === $location->type && 1 === preg_match( '/^[A-Z]{2}$/D', $code ) ) {
				$zone_country = $code;
				$has_country  = true;
			} elseif ( 'state' === $location->type ) {
				$parts = explode( ':', $code, 2 );
				if ( 2 === count( $parts ) && 1 === preg_match( '/^[A-Z]{2}$/D', $parts[0] ) && '' !== trim( $parts[1] ) ) {
					$zone_country = $parts[0];
					$states[]     = trim( $parts[1] );
				}
			} elseif ( 'postcode' === $location->type && 1 === preg_match( '/^(\d+)\.\.\.(\d+)$/D', $code, $m ) ) {
				$min = (int) $m[1];
				$max = (int) $m[2];
				if ( $max >= $min ) {
					$ranges[]     = array(
						'@type'           => 'PostalCodeRangeSpecification',
						'postalCodeBegin' => $m[1],
						'postalCodeEnd'   => $m[2],
					);
					$range_meta[] = array(
						'min'    => $min,
						'max'    => $max,
						'digits' => strlen( $m[1] ),
					);
				}
			}
		}

		if ( array() !== $ranges ) {
			$out = array();
			foreach ( $ranges as $range ) {
				$out[] = array(
					'@type'           => 'DefinedRegion',
					'addressCountry'  => $zone_country,
					'postalCodeRange' => $range,
				);
			}
			if ( ! isset( $claimed_ranges[ $zone_country ] ) ) {
				$claimed_ranges[ $zone_country ] = array();
			}
			$claimed_ranges[ $zone_country ] = array_merge( $claimed_ranges[ $zone_country ], $range_meta );
			return $out;
		}

		$country_claims = $claimed_ranges[ $zone_country ] ?? array();

		if ( array() !== $states ) {
			$states = array_values( array_unique( $states ) );
			sort( $states );

			if ( array() === $country_claims ) {
				return array(
					array(
						'@type'          => 'DefinedRegion',
						'addressCountry' => $zone_country,
						'addressRegion'  => 1 === count( $states ) ? $states[0] : $states,
					),
				);
			}

			$complementary = self::complement_postcode_ranges( $country_claims );
			$overlapping   = 'AR' === $zone_country ? self::ar_states_in_ranges( $country_claims ) : array_fill_keys( $states, true );
			$unclaimed     = array();
			$partial       = array();

			foreach ( $states as $state ) {
				if ( isset( $overlapping[ $state ] ) ) {
					$partial[] = $state;
				} else {
					$unclaimed[] = $state;
				}
			}

			$out = array();
			if ( array() !== $unclaimed ) {
				$out[] = array(
					'@type'          => 'DefinedRegion',
					'addressCountry' => $zone_country,
					'addressRegion'  => 1 === count( $unclaimed ) ? $unclaimed[0] : $unclaimed,
				);
			}
			foreach ( $partial as $state ) {
				foreach ( $complementary as $comp ) {
					$out[] = array(
						'@type'           => 'DefinedRegion',
						'addressCountry'  => $zone_country,
						'addressRegion'   => $state,
						'postalCodeRange' => array(
							'@type'           => 'PostalCodeRangeSpecification',
							'postalCodeBegin' => $comp['begin'],
							'postalCodeEnd'   => $comp['end'],
						),
					);
				}
			}
			return $out;
		}

		if ( $has_country ) {
			if ( array() !== $country_claims ) {
				$out = array();
				foreach ( self::complement_postcode_ranges( $country_claims ) as $comp ) {
					$out[] = array(
						'@type'           => 'DefinedRegion',
						'addressCountry'  => $zone_country,
						'postalCodeRange' => array(
							'@type'           => 'PostalCodeRangeSpecification',
							'postalCodeBegin' => $comp['begin'],
							'postalCodeEnd'   => $comp['end'],
						),
					);
				}
				return $out;
			}
			return array(
				array(
					'@type'          => 'DefinedRegion',
					'addressCountry' => $zone_country,
				),
			);
		}
		return array();
	}

	/**
	 * Computes complementary numeric postcode ranges after subtracting claimed intervals.
	 *
	 * @param list<array{min:int,max:int,digits:int}> $claimed Claimed intervals (same country).
	 * @return list<array{begin:string,end:string}>
	 */
	public static function complement_postcode_ranges( array $claimed ): array {
		if ( array() === $claimed ) {
			return array();
		}
		$digits = 4;
		foreach ( $claimed as $c ) {
			if ( $c['digits'] > $digits ) {
				$digits = $c['digits'];
			}
		}
		$domain_min = (int) pow( 10, $digits - 1 );
		$domain_max = (int) pow( 10, $digits ) - 1;

		usort( $claimed, static fn( array $a, array $b ): int => $a['min'] <=> $b['min'] );
		/**
		 * Merged intervals.
		 *
		 * @var list<array{min:int,max:int}> $merged
		 */
		$merged = array();
		foreach ( $claimed as $interval ) {
			$start = max( $domain_min, $interval['min'] );
			$end   = min( $domain_max, $interval['max'] );
			if ( $end < $start ) {
				continue;
			}
			$last_idx = count( $merged ) - 1;
			if ( $last_idx >= 0 && $start <= $merged[ $last_idx ]['max'] + 1 ) {
				$merged[ $last_idx ] = array(
					'min' => $merged[ $last_idx ]['min'],
					'max' => max( $merged[ $last_idx ]['max'], $end ),
				);
			} else {
				$merged[] = array(
					'min' => $start,
					'max' => $end,
				);
			}
		}

		$out    = array();
		$cursor = $domain_min;
		foreach ( $merged as $m ) {
			if ( $m['min'] > $cursor ) {
				$out[] = array(
					'begin' => str_pad( (string) $cursor, $digits, '0', STR_PAD_LEFT ),
					'end'   => str_pad( (string) ( $m['min'] - 1 ), $digits, '0', STR_PAD_LEFT ),
				);
			}
			$cursor = $m['max'] + 1;
		}
		if ( $cursor <= $domain_max ) {
			$out[] = array(
				'begin' => str_pad( (string) $cursor, $digits, '0', STR_PAD_LEFT ),
				'end'   => str_pad( (string) $domain_max, $digits, '0', STR_PAD_LEFT ),
			);
		}
		return $out;
	}

	/**
	 * Finds Argentine state codes overlapped by any claimed numeric postcode interval.
	 *
	 * @param list<array{min:int,max:int,digits:int}> $claimed Claimed intervals for AR.
	 * @return array<string,true>
	 */
	private static function ar_states_in_ranges( array $claimed ): array {
		$found = array();
		if ( ! class_exists( Postcode::class ) ) {
			return $found;
		}
		foreach ( $claimed as $interval ) {
			$points = array( $interval['min'], $interval['max'] );
			for ( $code = $interval['min']; $code < $interval['max']; $code += 100 ) {
				$points[] = $code;
			}
			foreach ( $points as $code ) {
				$state = Postcode::province( $code );
				if ( '' !== $state ) {
					$found[ $state ] = true;
				}
			}
		}
		return $found;
	}

	/**
	 * Splits delivery time settings into `handlingTime` and `transitTime` whose total matches the configured promise.
	 *
	 * @param string   $eta              Human ETA text (e.g. "Llega en 3 a 6 días hábiles", "Te llega mañana").
	 * @param string   $days             Numeric business days setting ('' = unset, '0' = same/next-day flex).
	 * @param string   $cutoff           Cut-off time string (e.g. "13:00", '' = none).
	 * @param int|null $default_handling Optional fallback max handling days (defaults to Config::shipping_handling_days()).
	 * @param int|null $default_transit  Optional fallback max transit days (defaults to Config::shipping_transit_days()).
	 * @return array{handling_min:int,handling_max:int,transit_min:int,transit_max:int}
	 */
	public static function parse_delivery_times( string $eta, string $days, string $cutoff = '', ?int $default_handling = null, ?int $default_transit = null ): array {
		$parsed_days   = Arrival::days( $days );
		$parsed_cutoff = Arrival::cutoff( $cutoff );
		$cfg_handling  = $default_handling ?? Config::shipping_handling_days();
		$cfg_transit   = $default_transit ?? Config::shipping_transit_days();

		if ( $parsed_days >= 0 ) {
			return array(
				'handling_min' => 0,
				'handling_max' => $parsed_cutoff >= 0 ? 1 : 0,
				'transit_min'  => $parsed_days,
				'transit_max'  => $parsed_days,
			);
		}
		if ( 1 === preg_match( '/(\d+)\s*(?:a|-|–)\s*(\d+)\s*d[ií]as/iu', $eta, $m ) ) {
			$total_min = max( 0, (int) $m[1] );
			$total_max = max( $total_min, (int) $m[2] );
			$h_max     = $total_max <= 1 ? 0 : min( max( 0, $cfg_handling ), max( 0, $total_max - $total_min ) );
			return array(
				'handling_min' => 0,
				'handling_max' => $h_max,
				'transit_min'  => $total_min,
				'transit_max'  => $total_max - $h_max,
			);
		}
		if ( 1 === preg_match( '/(\d+)\s*d[ií]as/iu', $eta, $m ) ) {
			$d = max( 0, (int) $m[1] );
			return array(
				'handling_min' => 0,
				'handling_max' => 0,
				'transit_min'  => $d,
				'transit_max'  => $d,
			);
		}
		if ( 1 === preg_match( '/\bhoy\b/iu', $eta ) && 1 === preg_match( '/\bma[ñn]ana\b/iu', $eta ) ) {
			return array(
				'handling_min' => 0,
				'handling_max' => 0,
				'transit_min'  => 0,
				'transit_max'  => 1,
			);
		}
		if ( 1 === preg_match( '/\b24\s*\/?\s*48\s*h\b/iu', $eta ) ) {
			return array(
				'handling_min' => 0,
				'handling_max' => 0,
				'transit_min'  => 1,
				'transit_max'  => 2,
			);
		}
		if ( 1 === preg_match( '/\bma[ñn]ana\b/iu', $eta ) ) {
			return array(
				'handling_min' => 0,
				'handling_max' => 0,
				'transit_min'  => 0,
				'transit_max'  => 1,
			);
		}
		return array(
			'handling_min' => 0,
			'handling_max' => max( 0, $cfg_handling ),
			'transit_min'  => 1,
			'transit_max'  => max( 1, $cfg_transit ),
		);
	}

	/**
	 * Extracts transit min/max days from Motored's per-method ETA and days settings.
	 *
	 * @param string $eta  Human ETA text (e.g. "Llega en 3 a 6 días hábiles", "Te llega mañana").
	 * @param string $days Numeric business days setting ('' = unset, '0' = next-day flex).
	 * @return array{min:int,max:int}
	 */
	public static function parse_transit_days( string $eta, string $days ): array {
		$times = self::parse_delivery_times( $eta, $days );
		return array(
			'min' => $times['transit_min'],
			'max' => $times['transit_max'],
		);
	}

	/**
	 * Whether an existing `shippingDetails` payload is missing `shippingRate` or `deliveryTime`.
	 *
	 * @param mixed $details Existing `shippingDetails` value.
	 */
	private static function shipping_details_incomplete( $details ): bool {
		if ( ! is_array( $details ) || array() === $details ) {
			return true;
		}
		$nodes = isset( $details['@type'] ) ? array( $details ) : $details;
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) || empty( $node['shippingRate'] ) || empty( $node['deliveryTime'] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Adds `itemCondition`, connected `seller` (`@id => #organization`), `hasMerchantReturnPolicy` and `shippingDetails`.
	 *
	 * WooCommerce always pre-fills `$offer['seller']` without `@id`, so we merge our `@id` and normalized Organization
	 * fields into it instead of skipping whenever `$offer['seller']` is non-empty.
	 *
	 * @param array<int|string,mixed>      $offers   Offers payload.
	 * @param array<string,string>         $seller   Organization seller node.
	 * @param array<string,mixed>|null     $policy   MerchantReturnPolicy node or null.
	 * @param array<int|string,mixed>|null $shipping OfferShippingDetails node(s) or null.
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
			if ( null !== $shipping && ( empty( $offer['shippingDetails'] ) || self::shipping_details_incomplete( $offer['shippingDetails'] ) ) ) {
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
	 * Adds `validFrom` to WooCommerce's UnitPriceSpecification entries AND at the Offer level (WooCommerce prints only
	 * `validThrough` on non-sale products, so Search Console reports "Missing field validFrom (in offers)").
	 *
	 * @param array<int|string,mixed>           $offers Offers payload.
	 * @param array{regular:string,sale:string} $dates  Start dates from price_valid_from().
	 * @return array<int|string,mixed>
	 */
	public static function add_valid_from( array $offers, array $dates ): array {
		if ( '' === $dates['regular'] && '' === $dates['sale'] ) {
			return $offers;
		}
		$apply = static function ( array $offer ) use ( $dates ): array {
			$active_valid_from = '' !== $dates['sale'] ? $dates['sale'] : $dates['regular'];
			if ( ! empty( $offer['priceSpecification'] ) && is_array( $offer['priceSpecification'] ) ) {
				$specs = isset( $offer['priceSpecification']['@type'] ) ? array( $offer['priceSpecification'] ) : $offer['priceSpecification'];
				foreach ( $specs as $i => $spec ) {
					if ( ! is_array( $spec ) || ! empty( $spec['validFrom'] ) ) {
						continue;
					}
					$type    = (string) ( $spec['priceType'] ?? '' );
					$is_sale = str_ends_with( $type, 'SalePrice' ) || ( '' === $type && 0 === $i && count( $specs ) > 1 );
					if ( '' !== $dates['regular'] || ( $is_sale && '' !== $dates['sale'] ) ) {
						$specs[ $i ]['validFrom'] = $is_sale && '' !== $dates['sale'] ? $dates['sale'] : $dates['regular'];
					}
				}
				$offer['priceSpecification'] = $specs;
				if ( isset( $specs[0]['validFrom'] ) && is_string( $specs[0]['validFrom'] ) && '' !== $specs[0]['validFrom'] ) {
					$active_valid_from = $specs[0]['validFrom'];
				}
			}
			if ( empty( $offer['validFrom'] ) && '' !== $active_valid_from ) {
				$offer['validFrom'] = $active_valid_from;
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
