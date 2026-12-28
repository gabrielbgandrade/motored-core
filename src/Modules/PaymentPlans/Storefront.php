<?php
/**
 * Product pages and loops: "6 cuotas sin interés de $X" + link to the shared dialog.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

use Motored\Core\Integration\MercadoPago\CheckoutPro;
use Motored\Core\Integration\WooCommerce\CheckoutState;
use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Modules\Shipping\PickupCheckout;

defined( 'ABSPATH' ) || exit;

/**
 * Core WooCommerce hooks only; block themes use the [motored_payment_plans] shortcode.
 */
final class Storefront {

	public const SHORTCODE = 'motored_payment_plans';

	/**
	 * Prints the line on the single product page.
	 */
	public function render_single(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html_for().
		echo $this->html_for( $this->global_product(), false );
	}

	/**
	 * Prints the line in shop and category loops.
	 */
	public function render_loop(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html_for().
		echo $this->html_for( $this->global_product(), true );
	}

	/**
	 * Shortcode [motored_payment_plans id="123"]: the current product when id is omitted.
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode( $atts ): string {
		$atts    = shortcode_atts( array( 'id' => '' ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$id      = absint( $atts['id'] );
		$product = $id > 0 ? wc_get_product( $id ) : $this->global_product();
		return $this->html_for( $product instanceof \WC_Product ? $product : null, false );
	}

	/**
	 * Adds the formatted plans of the variation to the data WooCommerce sends to the browser.
	 *
	 * @param mixed $data      Variation data.
	 * @param mixed $product   Variable product.
	 * @param mixed $variation Variation.
	 * @return mixed
	 */
	public function filter_variation( $data, $product, $variation ) {
		unset( $product, $variation );
		if ( ! is_array( $data ) || empty( $data['is_in_stock'] ) || ! isset( $data['display_price'] ) || ! Config::enabled() ) {
			return $data;
		}
		$view = ProductView::build( Config::plans(), $data['display_price'] );
		if ( null !== $view ) {
			$data['motored_plans'] = $view;
		}
		return $data;
	}

	/**
	 * Markup for a product; '' when there is nothing to show (no price, out of stock, module off).
	 *
	 * @param \WC_Product|null $product Product.
	 * @param bool             $in_loop Whether this is a loop item (variable products then use the minimum price only).
	 */
	public function html_for( ?\WC_Product $product, bool $in_loop ): string {
		if ( null === $product || ! $product->is_type( array( 'simple', 'variable' ) ) || ! $product->is_in_stock() || ! Config::enabled() ) {
			return '';
		}

		$variable = $product->is_type( 'variable' );
		if ( $variable && $product instanceof \WC_Product_Variable ) {
			$price = $product->get_variation_price( 'min', true );
		} else {
			$price = '' === (string) $product->get_price() ? '' : wc_get_price_to_display( $product );
		}

		$view = '' === $price ? null : ProductView::build( Config::plans(), $price );
		if ( null === $view ) {
			return '';
		}

		return $this->markup( $view, $in_loop ? 'loop' : 'single', $variable );
	}

	/**
	 * Cart page (contract 1.12): the same block as the product page for the cart amount (product lines after
	 * coupons + taxes, no shipping: the base the checkout plans use), above "Proceed to checkout".
	 */
	public function render_cart(): void {
		if ( ! Config::enabled() || ! function_exists( 'WC' ) || ! WC()->cart instanceof \WC_Cart ) {
			return;
		}
		$plans = Config::plans();
		$base  = CheckoutState::cart_base_cents( WC()->cart );
		$view  = $base > 0 ? ProductView::build( $plans, $base / 100 ) : null;
		if ( null !== $view ) {
			$context = $this->cart_cash_context( WC()->cart, $base, $plans );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in markup().
			echo $this->markup( $view, 'cart', false, $context );
		}
	}

	/**
	 * Builds the shipping context line for the cart cash discount using shared PaymentPlans and WooCommerce rules.
	 *
	 * @param \WC_Cart $cart  Cart.
	 * @param int      $base  Products base in cents (after coupons + taxes, excluding shipping and fees).
	 * @param Plans    $plans Configured plans.
	 * @return array{total_text:string}
	 */
	private function cart_cash_context( \WC_Cart $cart, int $base, Plans $plans ): array {
		$cash_quote = null;
		foreach ( $plans->active() as $plan ) {
			if ( Plan::TYPE_CASH === $plan->type && $plan->pct < 0 ) {
				$candidate = PlanCalculator::quote( $plan, $base );
				if ( null === $cash_quote || $candidate->total < $cash_quote->total ) {
					$cash_quote = $candidate;
				}
			}
		}
		if ( null === $cash_quote || ! $cart->needs_shipping() ) {
			return array( 'total_text' => '' );
		}

		$postcode   = ShippingHooks::customer_postcode();
		$wc         = function_exists( 'WC' ) ? WC() : null;
		$raw_chosen = is_object( $wc ) && $wc->session instanceof \WC_Session ? $wc->session->get( 'chosen_shipping_methods' ) : array();
		$chosen     = is_array( $raw_chosen ) ? array_values( array_map( 'strval', array_filter( $raw_chosen, 'is_scalar' ) ) ) : array();
		if ( '' === $postcode || array() === $chosen || '' === $chosen[0] ) {
			return array( 'total_text' => __( 'Shipping not included yet', 'motored-core' ) );
		}

		$shipping_cents = PlanCalculator::to_cents( (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax() );
		if ( PickupCheckout::is_pickup( $chosen ) && 0 === $shipping_cents ) {
			return array( 'total_text' => __( 'No shipping cost (store pickup)', 'motored-core' ) );
		}
		if ( 0 === $shipping_cents ) {
			return array( 'total_text' => __( 'Includes free shipping', 'motored-core' ) );
		}

		if ( ! CheckoutState::is_gateway_available( CheckoutPro::GATEWAY_ID ) ) {
			return array( 'total_text' => __( 'Shipping not included yet', 'motored-core' ) );
		}

		$cart_total_cents       = PlanCalculator::to_cents( (float) $cart->get_total( 'edit' ) );
		$active_quote           = ( new CheckoutPlans() )->current_quote( $cart );
		$applied_plan_fee_cents = 0;
		if ( null !== $active_quote && 0 !== $active_quote->fee() ) {
			$expected_label = Presenter::fee_label( $active_quote->plan );
			$fees           = $cart->get_fees();
			foreach ( $fees as $fee ) {
				if ( ! is_object( $fee ) ) {
					continue;
				}
				$fee_name   = isset( $fee->name ) ? (string) $fee->name : '';
				$fee_amount = isset( $fee->amount ) ? PlanCalculator::to_cents( (float) $fee->amount ) : 0;
				if ( $fee_name === $expected_label || abs( $fee_amount - $active_quote->fee() ) <= 1 ) {
					$applied_plan_fee_cents = $active_quote->fee();
					break;
				}
			}
		}

		$fee_total_cents        = PlanCalculator::to_cents( (float) $cart->get_fee_total() + (float) $cart->get_fee_tax() );
		$other_fees_cents       = $fee_total_cents - $applied_plan_fee_cents;
		$total_without_plan_fee = $cart_total_cents - $applied_plan_fee_cents;
		$cash_with_shipping     = $total_without_plan_fee + $cash_quote->fee();

		if ( $cart_total_cents > 0 && $cash_with_shipping > $cash_quote->total && abs( $total_without_plan_fee - ( $base + $shipping_cents + $other_fees_cents ) ) <= 1 ) {
			return array(
				'total_text' => sprintf(
					/* translators: %s: total with transfer discount and shipping. */
					__( 'Total with shipping: %s', 'motored-core' ),
					Presenter::money( $cash_with_shipping )
				),
			);
		}

		return array( 'total_text' => __( 'Shipping not included yet', 'motored-core' ) );
	}

	/**
	 * Block markup for a view: the stressed list line, the transfer / account money price when a cash plan discounts
	 * (contract 1.5 on cards, 1.8 on the product page, 1.12 in the cart) and the link to the shared dialog.
	 *
	 * @param array<string,mixed>       $view         ProductView::build() result.
	 * @param string                    $variant      'loop', 'single' or 'cart'.
	 * @param bool                      $variable     Variable product on its page (payment-plans.js swaps the data).
	 * @param array{total_text?:string} $cart_context Cart-only shipping context for the cash discount.
	 */
	private function markup( array $view, string $variant, bool $variable, array $cart_context = array() ): string {
		$cash = '';
		if ( isset( $view['c'] ) && is_array( $view['c'] ) ) {
			$cash_label = 'cart' === $variant
				? __( 'on products with transfer or account money', 'motored-core' )
				: __( 'with transfer or account money', 'motored-core' );
			$cash_total = ( 'cart' === $variant && '' !== ( $cart_context['total_text'] ?? '' ) )
				? '<span class="motored-plans-cash__total">' . esc_html( (string) $cart_context['total_text'] ) . '</span>'
				: '';
			$cash       = sprintf(
				'<span class="motored-plans-cash"><strong class="motored-plans-cash__price">%1$s</strong> <span class="motored-plans-cash__off">%2$s</span> <span class="motored-plans-cash__label">%3$s</span>%4$s</span>',
				esc_html( (string) $view['c']['p'] ),
				/* translators: %s: discount percentage. */
				esc_html( sprintf( __( '%s%% OFF', 'motored-core' ), (string) $view['c']['o'] ) ),
				esc_html( $cash_label ),
				$cash_total
			);
		}
		$line = esc_html( (string) $view['l'] );
		if ( isset( $view['n'], $view['a'] ) ) {
			$line_tpl = ! empty( $view['x'] )
				/* translators: 1: plan name (e.g. "6 interest-free installments"), 2: approximate amount of each installment */
				? __( '%1$s approx. of %2$s', 'motored-core' )
				/* translators: 1: plan name (e.g. "6 interest-free installments"), 2: amount of each installment */
				: __( '%1$s of %2$s', 'motored-core' );
			$line = sprintf(
				esc_html( $line_tpl ),
				esc_html( (string) $view['n'] ),
				'<strong class="motored-plans-line__amount">' . esc_html( (string) $view['a'] ) . '</strong>'
			);
		}
		if ( 'cart' === $variant ) {
			$line .= ' <span class="motored-plans-line__scope">' . esc_html__( 'on products', 'motored-core' ) . '</span>';
		}

		if ( 'loop' === $variant ) {
			return sprintf(
				'<div class="motored-plans motored-plans--loop"><span class="motored-plans-line">%1$s</span>%2$s</div>',
				$line,
				$cash
			);
		}

		PlanDialog::request();

		$note = 'cart' === $variant
			? '<p class="motored-plans-note">' . esc_html__( 'You will choose your payment plan and confirm the final total in the next step.', 'motored-core' ) . '</p>'
			: '';

		return sprintf(
			'<div class="motored-plans%7$s"%1$s><span class="motored-plans-line">%2$s</span>%6$s <a href="#%3$s" class="motored-plans-link" data-motored-plans="%4$s">%5$s</a>%8$s</div>',
			$variable ? ' data-mv="1"' : '',
			$line,
			esc_attr( PlanDialog::DOM_ID ),
			esc_attr( (string) wp_json_encode( $view ) ),
			esc_html__( 'See all payment methods', 'motored-core' ),
			$cash,
			'cart' === $variant ? ' motored-plans--cart' : '',
			$note
		);
	}

	/**
	 * The product of the current loop/page.
	 */
	private function global_product(): ?\WC_Product {
		$product = $GLOBALS['product'] ?? null;
		if ( $product instanceof \WC_Product ) {
			return $product;
		}
		$id    = get_the_ID();
		$found = $id ? wc_get_product( $id ) : null;
		return $found instanceof \WC_Product ? $found : null;
	}
}
