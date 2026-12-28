<?php
/**
 * Search-facing name of a product: the tire's technical title instead of the raw ERP name.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Modules\PaymentPlans\Config as PaymentPlansConfig;
use Motored\Core\Modules\PaymentPlans\Plan;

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
	 * Document `<title>` for a product page (keeps H1/label() untouched while shortening long kits to fit <= 65 chars).
	 *
	 * @param \WC_Product $product   Product.
	 * @param string      $site_name Store brand name.
	 * @param string      $separator Title separator (`|` by default).
	 * @param int         $max_len   Target maximum character length.
	 */
	public static function seo_title( \WC_Product $product, string $site_name, string $separator = '|', int $max_len = 65 ): string {
		$site_name = trim( $site_name );
		$sep       = '' !== trim( $separator ) ? trim( $separator ) : '|';
		$suffix    = '' !== $site_name ? ' ' . $sep . ' ' . $site_name : '';
		$label     = self::label( $product );
		$full      = $label . $suffix;

		if ( '' !== $site_name && false !== stripos( $label, $site_name ) ) {
			$full   = $label;
			$suffix = '';
		}
		if ( self::text_len( $full ) <= $max_len ) {
			return $full;
		}

		$card = class_exists( '\Motored\Core\Api' ) ? \Motored\Core\Api::tire_card( $product ) : array();
		if ( ! empty( $card['size'] ) ) {
			$is_kit     = ! empty( $card['kit'] );
			$brand      = ProductSchemaEnhancer::resolve_brand( $product );
			$size       = (string) $card['size'];
			$model      = self::strip_brand( (string) ( $card['model'] ?? '' ), $brand );
			$short_size = self::strip_size_indices( $size );
			$candidates = array();

			if ( $is_kit ) {
				/* translators: 1: brand, 2: sizes of the front and rear tire, 3: tire line. */
				$kit_short    = trim( (string) preg_replace( '/\s+/u', ' ', sprintf( __( 'Kit %1$s %2$s %3$s', 'motored-core' ), $brand, $size, $model ) ) );
				$candidates[] = $kit_short . $suffix;
				if ( $short_size !== $size && '' !== $short_size ) {
					/* translators: 1: brand, 2: sizes of the front and rear tire, 3: tire line. */
					$kit_tight    = trim( (string) preg_replace( '/\s+/u', ' ', sprintf( __( 'Kit %1$s %2$s %3$s', 'motored-core' ), $brand, $short_size, $model ) ) );
					$candidates[] = $kit_tight . $suffix;
					$candidates[] = $kit_tight;
				}
				$candidates[] = $kit_short;
			} elseif ( $short_size !== $size && '' !== $short_size ) {
				$single_tight = self::compose( false, $brand, $short_size, $model );
				$candidates[] = $single_tight . $suffix;
				$candidates[] = $single_tight;
			}

			foreach ( $candidates as $candidate ) {
				if ( self::text_len( $candidate ) <= $max_len ) {
					return $candidate;
				}
			}
			if ( array() !== $candidates ) {
				return $candidates[0];
			}
		}

		return $label;
	}

	/**
	 * Meta description for a product without a custom description: uses real price, real stock status
	 * and real active interest-free installments (never invents data).
	 *
	 * @param \WC_Product $product Product.
	 * @param string      $store   Store name.
	 */
	public static function seo_description( \WC_Product $product, string $store ): string {
		$label  = self::label( $product );
		$raw_p  = function_exists( 'wc_get_price_to_display' ) ? wc_get_price_to_display( $product ) : $product->get_price();
		$price  = is_numeric( $raw_p ) ? (float) $raw_p : 0.0;
		$status = (string) $product->get_stock_status();

		if ( 'onbackorder' === $status ) {
			$stock_text = __( 'available for order', 'motored-core' );
		} elseif ( 'instock' === $status || $product->is_in_stock() ) {
			$stock_text = __( 'in stock', 'motored-core' );
		} else {
			$stock_text = __( 'out of stock', 'motored-core' );
		}

		$cuotas = self::max_interest_free_installments();

		if ( $price > 0.0 ) {
			$price_str = self::plain_price( $price );
			if ( $cuotas > 1 ) {
				$desc = sprintf(
					/* translators: 1: product title, 2: formatted price, 3: stock status, 4: max interest-free installments. */
					__( '%1$s. Price %2$s, %3$s. Shipping nationwide and up to %4$d interest-free installments.', 'motored-core' ),
					$label,
					$price_str,
					$stock_text,
					$cuotas
				);
			} else {
				$desc = sprintf(
					/* translators: 1: product title, 2: formatted price, 3: stock status. */
					__( '%1$s. Price %2$s, %3$s. Shipping nationwide.', 'motored-core' ),
					$label,
					$price_str,
					$stock_text
				);
			}
			return self::trim_desc( $desc, 155 );
		}

		if ( $cuotas > 1 ) {
			$desc = sprintf(
				/* translators: 1: product title, 2: stock status, 3: max interest-free installments. */
				__( '%1$s (%2$s). Shipping nationwide and up to %3$d interest-free installments.', 'motored-core' ),
				$label,
				$stock_text,
				$cuotas
			);
			return self::trim_desc( $desc, 155 );
		}

		return self::trim_desc( self::fallback_description( $product, $store ), 155 );
	}

	/**
	 * Strips standalone load/speed/tube/M+S tokens from a tire size string while keeping dimensions and `+`.
	 *
	 * @param string $size Technical size string (e.g. "120/70ZR17 58W TL + 180/55ZR17 (73W) TL").
	 */
	public static function strip_size_indices( string $size ): string {
		$clean = preg_replace( '/\s+(?:\(\d{2,3}[A-Z]{1,2}\)|\d{2,3}[A-Z]{1,2}|TL|TT|TUBE\s+TYPE|TUBELESS|M\+S|RF|REINF)(?=\s|$|\+)/iu', '', ' ' . $size );
		$clean = preg_replace( '/\s+/u', ' ', is_string( $clean ) ? $clean : $size );
		return is_string( $clean ) ? trim( $clean ) : trim( $size );
	}

	/**
	 * Maximum interest-free card installments from active payment plans (0 when disabled or none).
	 */
	private static function max_interest_free_installments(): int {
		if ( ! class_exists( PaymentPlansConfig::class ) || ! PaymentPlansConfig::enabled() ) {
			return 0;
		}
		$max = 0;
		foreach ( PaymentPlansConfig::plans()->active() as $plan ) {
			if ( Plan::TYPE_CASH !== $plan->type && $plan->pct <= 0.0 && $plan->max_installments > $max ) {
				$max = $plan->max_installments;
			}
		}
		return $max;
	}

	/**
	 * Formats a price cleanly using WooCommerce with regular spaces (never NBSP).
	 *
	 * @param float $amount Numeric price.
	 */
	private static function plain_price( float $amount ): string {
		$raw   = function_exists( 'wc_price' ) ? wp_strip_all_tags( (string) wc_price( $amount ) ) : '$' . number_format( $amount, 0, ',', '.' );
		$clean = preg_replace( '/\x{00A0}+|\s+/u', ' ', html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) );
		return is_string( $clean ) ? trim( $clean ) : trim( $raw );
	}

	/**
	 * Multibyte-safe string length.
	 *
	 * @param string $text Text.
	 */
	private static function text_len( string $text ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text, 'UTF-8' ) : strlen( $text );
	}

	/**
	 * Trims text on a word boundary to fit `$max` characters.
	 *
	 * @param string $text Plain text.
	 * @param int    $max  Max characters.
	 */
	private static function trim_desc( string $text, int $max ): string {
		$text = trim( $text );
		if ( '' === $text || self::text_len( $text ) <= $max ) {
			return $text;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max - 1, 'UTF-8' ) : substr( $text, 0, $max - 1 );
		$sp  = strrpos( $cut, ' ' );
		if ( false !== $sp && $sp > (int) ( $max * 0.6 ) ) {
			$cut = substr( $cut, 0, $sp );
		}
		return rtrim( $cut, " \t\n\r\0\x0B.,;:-" ) . '…';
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
