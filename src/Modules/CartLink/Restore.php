<?php
/**
 * Opens a shared cart link: fills the visitor's cart and sends them to the cart page.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CartLink;

use Motored\Core\Integration\WooCommerce\CartLinkHooks;

defined( 'ABSPATH' ) || exit;

/**
 * Zero cost on regular pages: returns at once without `?carrito=`. A valid link replaces the cart (the link is the
 * cart the shop prepared), applies its coupons and redirects to the cart without the parameters, so a reload or a
 * shared screenshot never fills it twice. Never cached.
 */
final class Restore {

	/**
	 * `template_redirect` callback.
	 */
	public function handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Public link, verified by its signature.
		if ( ! isset( $_GET[ Link::PARAM ] ) ) {
			return;
		}
		$lines     = sanitize_text_field( wp_unslash( $_GET[ Link::PARAM ] ) );
		$coupons   = isset( $_GET[ Link::COUPONS ] ) ? sanitize_text_field( wp_unslash( $_GET[ Link::COUPONS ] ) ) : '';
		$signature = isset( $_GET[ Link::SIGNATURE ] ) ? sanitize_text_field( wp_unslash( $_GET[ Link::SIGNATURE ] ) ) : '';
		// phpcs:enable

		nocache_headers();
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard WordPress cache constant.
		}
		$cart = Link::parse( $lines, $coupons, $signature );
		if ( null === $cart ) {
			wc_add_notice( __( 'This cart link is not valid. Ask us for a new one.', 'motored-core' ), 'error' );
		} else {
			$added = CartLinkHooks::fill( $cart['items'], $cart['coupons'] );
			if ( $added > 0 ) {
				do_action( 'motored_cart_link_restored', $added );
				wc_add_notice( __( 'Your cart is ready: check it and go to checkout.', 'motored-core' ), 'success' );
			}
		}
		wp_safe_redirect( CartLinkHooks::cart_url() );
		exit;
	}
}
