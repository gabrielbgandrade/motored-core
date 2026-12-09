<?php
/**
 * Search-facing name of a product: the tire's technical title instead of the raw ERP name.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Builds "Cubierta Dunlop 150/70-14 66S TL Scooter Scootsmart" from \Motored\Core\Api::tire_card() and the brand,
 * so titles and the Product JSON-LD description read the same way for every tire whatever the ERP name looks like
 * ("150/70 14 Dunlop Scooter Scootsmart (66S)"). Products that are not indexed tires keep their name. The product
 * name itself is never changed.
 */
final class ProductLabel {

	/**
	 * Title label of a product (call after init: it translates).
	 *
	 * @param \WC_Product $product Product.
	 */
	public static function label( \WC_Product $product ): string {
		$card = \Motored\Core\Api::tire_card( $product );
		if ( empty( $card['size'] ) ) {
			return self::plain( (string) $product->get_name() );
		}
		return self::compose( ! empty( $card['kit'] ), ProductSchemaEnhancer::resolve_brand( $product ), (string) $card['size'], (string) ( $card['model'] ?? '' ) );
	}

	/**
	 * "Cubierta {brand} {size} {line}" / "Kit de cubiertas {brand} {size} {line}", skipping empty parts.
	 *
	 * @param bool   $kit   Whether it is a front + rear kit.
	 * @param string $brand Brand name.
	 * @param string $size  Technical size line ("150/70-14 66S TL").
	 * @param string $model Tire line ("Scooter Scootsmart").
	 */
	public static function compose( bool $kit, string $brand, string $size, string $model ): string {
		$model = self::strip_brand( $model, $brand );
		$label = $kit
			/* translators: 1: brand, 2: sizes of the front and rear tire, 3: tire line. */
			? sprintf( __( 'Tire kit %1$s %2$s %3$s', 'motored-core' ), $brand, $size, $model )
			/* translators: 1: brand, 2: tire size with load and speed index, 3: tire line. */
			: sprintf( __( 'Tire %1$s %2$s %3$s', 'motored-core' ), $brand, $size, $model );
		return trim( (string) preg_replace( '/\s+/u', ' ', $label ) );
	}

	/**
	 * Description for a product without one (meta description and Product JSON-LD).
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $store   Store name.
	 */
	public static function fallback_description( \WC_Product $product, string $store ): string {
		/* translators: 1: product name, 2: store name. */
		return sprintf( __( 'Buy %1$s at %2$s. Check motorcycle compatibility, specs and payment options.', 'motored-core' ), self::label( $product ), $store );
	}

	/**
	 * The tire line without a repeated brand ("Dunlop Sportmax" under the brand Dunlop gives "Sportmax").
	 *
	 * @param string $model Tire line.
	 * @param string $brand Brand name.
	 */
	private static function strip_brand( string $model, string $brand ): string {
		$model = trim( $model );
		if ( '' !== $brand && 0 === stripos( $model, $brand . ' ' ) ) {
			$model = trim( substr( $model, strlen( $brand ) ) );
		}
		return $model;
	}

	/**
	 * Plain single-line text.
	 *
	 * @param string $text Raw text.
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
	}
}
