<?php
/**
 * Public catalog dimensions for commerce events.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Modules\Compatibility\SizeParser;
use Motored\Core\Modules\Compatibility\TireSpecs;

defined( 'ABSPATH' ) || exit;

/**
 * Builds product properties without order items, personal data or a compatibility index lookup.
 */
final class ProductContext {

	/**
	 * Read public dimensions from the existing product and native taxonomy caches.
	 *
	 * @param \WC_Product $product Simple, variable or variation product.
	 * @return array{product_id:int,product_name:string,in_stock:bool,variation_id?:int,sku?:string,brand?:string,product_model?:string,tire_size?:string,price?:float,currency?:string}
	 */
	public static function from_product( \WC_Product $product ): array {
		$id     = (int) $product->get_id();
		$parent = (int) $product->get_parent_id();
		$data   = array(
			'product_id'   => $parent > 0 ? $parent : $id,
			'product_name' => $product->get_name(),
			'in_stock'     => $product->is_in_stock(),
		);
		$price  = $product->get_price();
		if ( is_numeric( $price ) ) {
			$data['price']    = (float) $price;
			$data['currency'] = get_woocommerce_currency();
		}
		if ( $parent > 0 ) {
			$data['variation_id'] = $id;
		}
		$sku = self::sku( $product );
		if ( '' !== $sku ) {
			$data['sku'] = $sku;
		}

		$terms = get_the_terms( $data['product_id'], 'product_brand' );
		$brand = is_array( $terms ) && isset( $terms[0] ) ? $terms[0]->name : $product->get_attribute( 'pa_marca' );
		$model = $product->get_attribute( 'pa_' . TireSpecs::ATTR_LINE );
		$sizes = array();
		foreach ( array( TireSpecs::ATTR_FRONT_SIZE, TireSpecs::ATTR_REAR_SIZE ) as $attribute ) {
			$size = SizeParser::canonical( $product->get_attribute( 'pa_' . $attribute ) );
			if ( null !== $size && '' !== $size ) {
				$sizes[ $size ] = $size;
			}
		}
		if ( ! $sizes ) {
			$width   = $product->get_attribute( 'pa_' . TireSpecs::ATTR_WIDTH );
			$profile = $product->get_attribute( 'pa_' . TireSpecs::ATTR_PROFILE );
			$rim     = $product->get_attribute( 'pa_' . TireSpecs::ATTR_RIM );
			$size    = SizeParser::canonical( $width . ( '' !== $profile ? '/' . $profile : '' ) . '-' . $rim );
			if ( null !== $size && '' !== $size ) {
				$sizes[] = $size;
			}
		}
		if ( '' !== $brand ) {
			$data['brand'] = $brand;
		}
		if ( '' !== $model ) {
			$data['product_model'] = $model;
		}
		if ( $sizes ) {
			$data['tire_size'] = implode( ' + ', $sizes );
		}
		return $data;
	}

	/**
	 * Accept a public catalog code, not free-form text or a long phone-shaped number.
	 *
	 * @param \WC_Product $product Already loaded product.
	 */
	public static function sku( \WC_Product $product ): string {
		$sku = $product->get_sku();
		return preg_match( '/\A(?![0-9._-]{8,}\z)[a-z0-9][a-z0-9._-]{0,39}\z/i', $sku ) ? $sku : '';
	}
}
