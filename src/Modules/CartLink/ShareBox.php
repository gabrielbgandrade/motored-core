<?php
/**
 * "Compartir este carrito" link below the checkout button, opening the share dialog.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CartLink;

use Motored\Core\Integration\WooCommerce\CartLinkHooks;
use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

/**
 * Anyone can share their cart: a text link under "Finalizar compra" opens a native dialog with the cart link, a copy
 * button and "Enviar por WhatsApp" (a shop manager answering by WhatsApp, or a customer sending it to whoever pays).
 * Printed inside the cart totals, so the AJAX cart update refreshes the link. Assets load on the cart page only.
 */
final class ShareBox {

	private const HANDLE = 'motored-cart-link';

	/**
	 * CSS + one deferred script, cart page only.
	 */
	public function enqueue(): void {
		if ( ! CartLinkHooks::is_cart() ) {
			return;
		}
		wp_enqueue_style( self::HANDLE, MOTORED_CORE_URL . 'assets/css/cart-link.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/cart-link.css' ) );
		\Motored\Core\Support\StorefrontAssets::inline_when_small( self::HANDLE, 'assets/css/cart-link.css' );
		wp_enqueue_script(
			self::HANDLE,
			MOTORED_CORE_URL . 'assets/js/cart-link.js',
			array(),
			\Motored\Core\Support\Assets::version( 'assets/js/cart-link.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * `woocommerce_proceed_to_checkout` callback (40).
	 */
	public function render(): void {
		$cart = CartLinkHooks::current();
		if ( array() === $cart['items'] ) {
			return;
		}
		$url = add_query_arg( array_map( 'rawurlencode', Link::args( $cart['items'], $cart['coupons'] ) ), CartLinkHooks::cart_url() );
		/* translators: %s: cart link. */
		$text  = sprintf( __( 'Hi! Here is a cart ready to buy: %s', 'motored-core' ), $url );
		$wa    = 'https://wa.me/?text=' . rawurlencode( $text );
		$title = __( 'Share this cart', 'motored-core' );

		// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG icons; every value is escaped.
		echo '<p class="motored-cart-link">'
			. '<button type="button" class="motored-cart-link__open" data-motored-cart-link-open aria-haspopup="dialog" aria-controls="motored-cart-link-dialog">'
			. '<span class="motored-cart-link__icon" aria-hidden="true">' . self::icon() . '</span>'
			. '<span class="motored-cart-link__text">' . esc_html( $title ) . '</span>'
			. '</button></p>'
			. '<dialog id="motored-cart-link-dialog" class="motored-cart-link-dialog" data-motored-cart-link aria-labelledby="motored-cart-link-title">'
			. '<form method="dialog" class="motored-cart-link-dialog__dismiss"><button type="submit" class="motored-cart-link-dialog__x" aria-label="' . esc_attr__( 'Close', 'motored-core' ) . '">' . StorefrontAssets::CLOSE_ICON . '</button></form>'
			. '<p id="motored-cart-link-title" class="motored-cart-link-dialog__title">' . esc_html( $title ) . '</p>'
			. '<p class="motored-cart-link-dialog__lead">' . esc_html__( 'Send this link: it opens the store with these products and coupons in the cart, ready to buy.', 'motored-core' ) . '</p>'
			. '<span class="motored-cart-link-dialog__row">'
			. '<input class="motored-cart-link-dialog__url" type="text" readonly value="' . esc_attr( $url ) . '" aria-label="' . esc_attr__( 'Cart link', 'motored-core' ) . '">'
			. '<button type="button" class="motored-cart-link-dialog__copy" data-motored-cart-link-copy data-done="' . esc_attr__( 'Copied', 'motored-core' ) . '">' . esc_html__( 'Copy', 'motored-core' ) . '</button>'
			. '</span>'
			. '<a class="motored-cart-link-dialog__wa" href="' . esc_url( $wa ) . '" target="_blank" rel="noopener">' . esc_html__( 'Send by WhatsApp', 'motored-core' ) . '</a>'
			. '</dialog>';
		// phpcs:enable WordPress.Security.EscapeOutput.OutputNotEscaped
	}

	/**
	 * Share icon (outline, currentColor).
	 */
	private static function icon(): string {
		return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" focusable="false"><circle cx="18" cy="5" r="2.5"/><circle cx="6" cy="12" r="2.5"/><circle cx="18" cy="19" r="2.5"/><path d="M8.2 10.8l7.6-4.4M8.2 13.2l7.6 4.4"/></svg>';
	}
}
