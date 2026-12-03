<?php
/**
 * Storefront: the shipping button (+ fixed pickup line) on the product page and the [motored_envio] shortcode.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Prints `.motored-ship` right below Add to cart (priority 35) and loads the shared location assets (Location::enqueue)
 * only where the box is printed. The page stays cache-safe: the result is fetched by the browser.
 */
final class ProductWidget {

	public const SHORTCODE = 'motored_envio';

	/**
	 * Whether the box was already printed in this request.
	 *
	 * @var bool
	 */
	private bool $printed = false;

	/**
	 * Product page hook callback.
	 */
	public function render(): void {
		if ( ! Config::product_widget() ) {
			return;
		}
		$product = $GLOBALS['product'] ?? null;
		if ( ! $product instanceof \WC_Product || ! $product->needs_shipping() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in QuoteRenderer.
		echo $this->html( $product->get_id() );
	}

	/**
	 * `[motored_envio]` (optional `product="123"`): the same box anywhere, e.g. placed by the theme.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode( $atts ): string {
		if ( ! Config::enabled() ) {
			return '';
		}
		$atts = shortcode_atts( array( 'product' => 0 ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$id   = absint( $atts['product'] );
		if ( 0 === $id ) {
			$current = $GLOBALS['product'] ?? null;
			$id      = $current instanceof \WC_Product ? $current->get_id() : 0;
		}
		return $id > 0 ? $this->html( $id ) : '';
	}

	/**
	 * Box markup + assets (once per request).
	 *
	 * @param int $product_id Product id.
	 */
	private function html( int $product_id ): string {
		if ( $this->printed ) {
			return '';
		}
		$this->printed = true;
		Location::enqueue();
		return QuoteRenderer::box( $product_id, ZoneSummary::store_pickup() );
	}
}
