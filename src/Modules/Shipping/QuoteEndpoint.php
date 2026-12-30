<?php
/**
 * The wc-ajax endpoint of the postcode box.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Support\Logger;
use Motored\Core\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * `?wc-ajax=motored_shipping_quote` (POST product_id, variation_id, qty, postcode) and `?wc-ajax=motored_shipping_zone`
 * (POST postcode: what the zone offers, for the location dialog and the card tags). Read-only, with no
 * nonce on purpose: product pages are page-cached and a stale nonce would break the box; the only write is the
 * visitor's own shipping postcode in their WooCommerce session, so the cart starts with it.
 */
final class QuoteEndpoint {

	/**
	 * Requests per client and minute for each endpoint (a shopper browsing makes a few; bots get a 429).
	 */
	public const LIMIT_PER_MINUTE = 40;

	/**
	 * Handler.
	 */
	public function handle(): void {
		nocache_headers();
		if ( ! Config::enabled() ) {
			wp_send_json_error( array( 'html' => '' ), 404 );
		}
		if ( ! RateLimiter::allow( 'ship_quote', self::LIMIT_PER_MINUTE ) ) {
			RateLimiter::reject();
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Public read-only quote (see class doc).
		$include_zone = isset( $_POST['include_zone'] );
		$product_id   = isset( $_POST['product_id'] ) && is_scalar( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$variation_id = isset( $_POST['variation_id'] ) && is_scalar( $_POST['variation_id'] ) ? absint( $_POST['variation_id'] ) : 0;
		$qty          = isset( $_POST['qty'] ) && is_scalar( $_POST['qty'] ) ? (int) $_POST['qty'] : 1;
		$raw          = isset( $_POST['postcode'] ) && is_scalar( $_POST['postcode'] ) ? substr( sanitize_text_field( wp_unslash( (string) $_POST['postcode'] ) ), 0, 16 ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$parsed = Postcode::parse( $raw );
		if ( ! $parsed['valid'] ) {
			$message = __( 'Enter a valid postcode: 4 numbers, e.g. 1425.', 'motored-core' );
			wp_send_json_error(
				array(
					'message' => $message,
					'html'    => QuoteRenderer::error( $message ),
				)
			);
		}
		$product = $this->product( $product_id, $variation_id );
		if ( null === $product || $qty < 1 || $qty > 99 ) {
			wp_send_json_error( array( 'html' => QuoteRenderer::error( __( 'We could not calculate shipping right now. Try again in a moment.', 'motored-core' ) ) ) );
		}

		try {
			$zone  = $include_zone ? ZoneSummary::build( $parsed['postcode'], $parsed['state'] ) : null;
			$quote = Quote::build( $product, $qty, $parsed['postcode'], $parsed['state'] );
		} catch ( \Throwable $e ) {
			Logger::error( 'Shipping quote failed.', array( 'product' => $product->get_id() ) );
			wp_send_json_error( array( 'html' => QuoteRenderer::error( __( 'We could not calculate shipping right now. Try again in a moment.', 'motored-core' ) ) ) );
		}
		self::remember( $parsed['postcode'], $parsed['state'] );
		wp_send_json_success(
			array(
				'zone'    => $zone,
				'html'    => QuoteRenderer::result( $quote ),
				'trigger' => QuoteRenderer::trigger( $quote ),
				'pickup'  => QuoteRenderer::pickup( $quote ),
				'quote'   => QuoteRenderer::summary( $quote ),
			)
		);
	}

	/**
	 * Zone handler: the location dialog, card tags and floating benefit.
	 */
	public function zone(): void {
		nocache_headers();
		if ( ! Config::enabled() ) {
			wp_send_json_error( array( 'message' => '' ), 404 );
		}
		if ( ! RateLimiter::allow( 'ship_zone', self::LIMIT_PER_MINUTE ) ) {
			RateLimiter::reject();
		}
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Public read-only quote (see class doc).
		if ( isset( $_POST['clear'] ) && is_scalar( $_POST['clear'] ) && '1' === sanitize_text_field( wp_unslash( (string) $_POST['clear'] ) ) ) {
			self::forget();
			wp_send_json_success( array( 'cleared' => true ) );
		}
		$raw = isset( $_POST['postcode'] ) && is_scalar( $_POST['postcode'] ) ? substr( sanitize_text_field( wp_unslash( (string) $_POST['postcode'] ) ), 0, 16 ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		$parsed = Postcode::parse( $raw );
		if ( ! $parsed['valid'] ) {
			wp_send_json_error( array( 'message' => __( 'Enter a valid postcode: 4 numbers, e.g. 1425.', 'motored-core' ) ) );
		}
		try {
			$summary = ZoneSummary::build( $parsed['postcode'], $parsed['state'] );
		} catch ( \Throwable $e ) {
			Logger::error( 'Shipping zone summary failed.' );
			wp_send_json_error( array( 'message' => __( 'We could not calculate shipping right now. Try again in a moment.', 'motored-core' ) ) );
		}
		self::remember( $parsed['postcode'], $parsed['state'] );
		wp_send_json_success( $summary );
	}

	/**
	 * Published product (or its variation) that needs shipping; null otherwise.
	 *
	 * @param int $product_id   Product id.
	 * @param int $variation_id Variation id (0 = none).
	 */
	private function product( int $product_id, int $variation_id ): ?\WC_Product {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return null;
		}
		$parent = wc_get_product( $product_id );
		if ( ! $parent instanceof \WC_Product || 'publish' !== $parent->get_status() ) {
			return null;
		}
		$product = $parent;
		if ( $variation_id > 0 ) {
			$variation = wc_get_product( $variation_id );
			if ( ! $variation instanceof \WC_Product_Variation || $variation->get_parent_id() !== $product_id || 'publish' !== $variation->get_status() ) {
				return null;
			}
			$product = $variation;
		} elseif ( $parent->is_type( 'variable' ) ) {
			return null;
		}
		return $product->needs_shipping() ? $product : null;
	}

	/**
	 * Saves the destination in the visitor's WooCommerce session so cart and checkout start with it.
	 *
	 * @param string $postcode Postcode.
	 * @param string $state    State code.
	 */
	public static function remember( string $postcode, string $state ): void {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! is_object( $wc ) || ! $wc->customer instanceof \WC_Customer ) {
			return;
		}
		$customer = $wc->customer;
		$previous = (string) $customer->get_shipping_postcode();
		// The automatic quote on each product page repeats the postcode the session already holds: saving the customer
		// again and touching the session row on every page view is pure load.
		if ( $previous === $postcode && (string) $customer->get_shipping_state() === $state
			&& $wc->session instanceof \WC_Session_Handler && $wc->session->has_session() ) {
			return;
		}
		$customer->set_shipping_country( 'AR' );
		$customer->set_shipping_postcode( $postcode );
		$customer->set_shipping_state( $state );
		if ( $previous !== $postcode ) {
			$customer->set_shipping_city( '' );
			if ( $wc->session instanceof \WC_Session ) {
				$wc->session->set( 'chosen_shipping_methods', array() );
			}
		}
		// Classic checkout ships to the BILLING address unless "Ship to a different address" is ticked, and its
		// refresh copies billing over shipping. A billing location the customer never typed (empty, or the one we
		// set before) must follow, or checkout recalculates for another zone and drops the rate chosen in the cart.
		// A billing address the customer has (street or city saved, e.g. a logged-in account) is never rewritten:
		// quoting another postcode on a product page must not move it to another province with an empty city.
		$billing = (string) $customer->get_billing_postcode();
		$typed   = '' !== trim( (string) $customer->get_billing_address_1() ) || '' !== trim( (string) $customer->get_billing_city() );
		if ( '' === $billing || ( $billing === $previous && ! $typed ) ) {
			$customer->set_billing_country( 'AR' );
			$customer->set_billing_postcode( $postcode );
			$customer->set_billing_state( $state );
			if ( $billing !== $postcode ) {
				$customer->set_billing_city( '' );
			}
		}
		$customer->set_calculated_shipping( true );
		$customer->save();
		if ( $wc->session instanceof \WC_Session_Handler && ! $wc->session->has_session() ) {
			$wc->session->set_customer_session_cookie( true );
		}
	}

	/**
	 * Clears the saved destination from the visitor's WooCommerce session when they click "Remove postcode".
	 */
	public static function forget(): void {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! is_object( $wc ) || ! $wc->customer instanceof \WC_Customer ) {
			return;
		}
		$customer = $wc->customer;
		$previous = (string) $customer->get_shipping_postcode();
		$customer->set_shipping_postcode( '' );
		$customer->set_shipping_state( '' );
		$customer->set_shipping_city( '' );
		$billing = (string) $customer->get_billing_postcode();
		if ( '' !== $previous && $billing === $previous ) {
			$customer->set_billing_postcode( '' );
			$customer->set_billing_state( '' );
			$customer->set_billing_city( '' );
		}
		$customer->set_calculated_shipping( false );
		if ( $wc->session instanceof \WC_Session ) {
			$wc->session->set( 'chosen_shipping_methods', array() );
		}
		$customer->save();
	}
}
