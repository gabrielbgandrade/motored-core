<?php
/**
 * CartLink module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CartLink;

use Motored\Core\Contracts\Module;
use Motored\Core\Integration\WooCommerce\CartLinkHooks;
use Motored\Core\Support\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Shareable cart: a shop manager builds a cart and sends its link (for example by WhatsApp); the customer opens it
 * with the products already in the cart. No settings, options, tables or admin screen: the link is the cart.
 */
final class CartLinkModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'cart_link';
	}

	/**
	 * Storefront (the link and the cart page box) and wc-ajax: WooCommerce redraws the cart totals there (shipping
	 * method or quantity change), and the share box lives inside them.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_frontend() || $context->is_ajax();
	}

	/**
	 * Registers hooks only (no I/O).
	 */
	public function register(): void {
		CartLinkHooks::register_restore( array( new Restore(), 'handle' ) );
		$box = new ShareBox();
		CartLinkHooks::register_assets( array( $box, 'enqueue' ) );
		CartLinkHooks::register_share_box( array( $box, 'render' ) );
	}
}
