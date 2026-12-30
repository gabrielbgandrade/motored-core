<?php
/**
 * Classic checkout: plan selector, session, cart fee and order meta.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

use Motored\Core\Integration\MercadoPago\CheckoutPro;
use Motored\Core\Integration\WooCommerce\CheckoutState;
use Motored\Core\Integration\WooCommerce\CheckoutPaymentChoice;
use Motored\Core\Integration\WooCommerce\OrderHooks;
use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Modules\Shipping\PickupCheckout;
use Motored\Core\Support\Assets;

defined( 'ABSPATH' ) || exit;

/**
 * Active when Mercado Pago Checkout Pro or Checkout API is the chosen gateway.
 * Checkout API offers card plans only (`type = card`) and hints when a cash plan is available on Checkout Pro.
 * Blocks checkout is NOT covered yet (see README).
 */
final class CheckoutPlans {

	public const FIELD = 'motored_plan';

	public const META_ID     = '_motored_plan_id';
	public const META_MAX    = '_motored_plan_max_installments';
	public const META_PCT    = '_motored_plan_pct';
	public const META_BASE   = '_motored_plan_base';
	public const META_FEE    = '_motored_plan_fee';
	public const META_TYPE   = '_motored_plan_type';
	public const META_CREDIT = '_motored_plan_excl_credit';
	public const WRAPPER_JS  = '.motored-plan-selector';

	/**
	 * Hook update_order_review: remembers the posted plan (or forgets it for other gateways).
	 *
	 * @param mixed $post_data Serialized checkout form.
	 */
	public function on_update_order_review( $post_data ): void {
		if ( ! Config::enabled() ) {
			return;
		}
		$data = array();
		parse_str( is_string( $post_data ) ? $post_data : '', $data );

		$method = isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? $data['payment_method'] : '';
		if ( ! CheckoutPro::supports_gateway( $method ) ) {
			CheckoutState::set_plan_id( '' );
			return;
		}
		$posted = isset( $data[ self::FIELD ] ) && is_string( $data[ self::FIELD ] ) ? $data[ self::FIELD ] : '';
		$this->store( $posted, $method );
	}

	/**
	 * Hook posted_data (place order): same rule, read from the submitted form.
	 *
	 * @param mixed $data Posted checkout data.
	 * @return mixed
	 */
	public function on_posted_data( $data ) {
		if ( ! is_array( $data ) || ! Config::enabled() ) {
			return $data;
		}
		$method = isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? $data['payment_method'] : '';
		if ( ! CheckoutPro::supports_gateway( $method ) ) {
			CheckoutState::set_plan_id( '' );
			return $data;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before building the posted data; the value is only matched against our plan ids.
		$posted = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD ] ) ) : '';
		$this->store( $posted, $method );
		return $data;
	}

	/**
	 * Hook after_checkout_validation: rejects tampered Checkout API / Super Token submissions before order creation.
	 *
	 * @param mixed $data   Posted checkout data.
	 * @param mixed $errors Checkout validation WP_Error.
	 */
	public function validate_checkout( $data, $errors ): void {
		if ( ! is_array( $data ) || ! $errors instanceof \WP_Error || ! Config::enabled() ) {
			return;
		}
		$method = isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? $data['payment_method'] : '';
		if ( ! CheckoutPro::supports_gateway( $method ) ) {
			return;
		}
		$plans = Config::plans()->active_for_type( self::plan_type_for_gateway( $method ) );
		$plan  = $plans[ CheckoutState::plan_id() ] ?? null;
		if ( null === $plan ) {
			if ( array() !== $plans ) {
				$errors->add( 'motored_plan_required', __( 'Choose your payment plan', 'motored-core' ) );
			}
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before running after_checkout_validation.
		$mp = isset( $_POST['mercadopago_custom'] ) && is_array( $_POST['mercadopago_custom'] ) ? wp_unslash( $_POST['mercadopago_custom'] ) : array();
		if ( array() === $mp ) {
			return;
		}

		$checkout_type = isset( $mp['checkout_type'] ) && is_scalar( $mp['checkout_type'] ) ? strtolower( trim( (string) $mp['checkout_type'] ) ) : '';
		$is_direct     = ( CheckoutPro::is_custom_gateway( $method ) && 'wallet_button' !== $checkout_type ) || 'super_token' === $checkout_type;
		if ( ! $is_direct ) {
			return;
		}

		$payment_type   = isset( $mp['payment_type_id'] ) && is_scalar( $mp['payment_type_id'] ) ? strtolower( trim( (string) $mp['payment_type_id'] ) ) : '';
		$payment_method = isset( $mp['payment_method_id'] ) && is_scalar( $mp['payment_method_id'] ) ? strtolower( trim( (string) $mp['payment_method_id'] ) ) : '';
		$has_token      = isset( $mp['token'] ) && is_scalar( $mp['token'] ) && '' !== trim( (string) $mp['token'] );

		if ( Plan::TYPE_CASH === $plan->type && ( $has_token || str_contains( $payment_type, 'card' ) ) ) {
			$errors->add( 'motored_plan_method', __( 'The selected payment plan does not allow card payments. Choose another plan or switch to cash/transfer.', 'motored-core' ) );
			return;
		}

		if ( $plan->exclude_credit && Reconciler::is_mp_credit( $payment_type, $payment_method ) ) {
			$errors->add( 'motored_plan_credit', __( 'The selected payment plan does not allow Cuotas sin Tarjeta. Choose another payment method or plan.', 'motored-core' ) );
			return;
		}

		$raw_inst = $mp['installments'] ?? null;
		if ( is_numeric( $raw_inst ) && (int) $raw_inst > $plan->max_installments ) {
			$errors->add( 'motored_plan_installments', __( 'The selected number of installments exceeds the limit of your payment plan. Choose a valid number of installments or another plan.', 'motored-core' ) );
		}
	}

	/**
	 * Hook calculate_fees: negative fee for discounts, positive for surcharges, never taxed.
	 *
	 * @param mixed $cart Cart.
	 */
	public function add_fee( $cart ): void {
		if ( ! $cart instanceof \WC_Cart || ( is_admin() && ! wp_doing_ajax() ) ) {
			return;
		}
		$quote = $this->current_quote( $cart );
		if ( null === $quote || 0 === $quote->fee() ) {
			return;
		}
		$cart->fees_api()->add_fee(
			array(
				'name'    => Presenter::fee_label( $quote->plan ),
				'amount'  => $quote->fee() / 100,
				'taxable' => false,
			)
		);
	}

	/**
	 * Hook create_order: records the plan on the order (CRUD, HPOS-safe) or clears a stale one.
	 *
	 * @param mixed $order Order being created (or the reused unpaid one).
	 */
	public function save_order( $order ): void {
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$cart  = CheckoutState::cart();
		$quote = null !== $cart ? $this->current_quote( $cart ) : null;

		if ( null === $quote ) {
			foreach ( array( self::META_ID, self::META_MAX, self::META_PCT, self::META_BASE, self::META_FEE, self::META_TYPE, self::META_CREDIT ) as $key ) {
				$order->delete_meta_data( $key );
			}
			return;
		}
		$order->update_meta_data( self::META_ID, $quote->plan->id );
		$order->update_meta_data( self::META_TYPE, $quote->plan->type );
		$order->update_meta_data( self::META_CREDIT, $quote->plan->exclude_credit ? '1' : '0' );
		$order->update_meta_data( self::META_MAX, (string) $quote->plan->max_installments );
		$order->update_meta_data( self::META_PCT, (string) $quote->plan->pct );
		$order->update_meta_data( self::META_BASE, wc_format_decimal( $quote->base / 100, 2 ) );
		$order->update_meta_data( self::META_FEE, wc_format_decimal( $quote->fee() / 100, 2 ) );
	}

	/**
	 * Structural CSS of the plan cards and the vanilla deferred checkout plans script (on checkout and order-pay).
	 * On the classic cart page, only the lightweight structural CSS is enqueued for the payment hints.
	 */
	public function enqueue_styles(): void {
		if ( function_exists( 'is_cart' ) && is_cart() ) {
			if ( Config::enabled() ) {
				wp_enqueue_style( 'motored-checkout-plans', MOTORED_CORE_URL . 'assets/css/checkout-plans.css', array(), Assets::version( 'assets/css/checkout-plans.css' ) );
				\Motored\Core\Support\StorefrontAssets::inline_when_small( 'motored-checkout-plans', 'assets/css/checkout-plans.css' );
			}
			return;
		}
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() ) {
			return;
		}
		if ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) {
			return;
		}

		$is_pay = function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page();
		if ( $is_pay ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = OrderHooks::load_order( $order_id );
			$plan_id  = null !== $order ? (string) $order->get_meta( self::META_ID ) : '';
			if ( '' === $plan_id ) {
				return;
			}
			$max  = (int) $order->get_meta( self::META_MAX );
			$type = (string) $order->get_meta( self::META_TYPE );
			$excl = '0' !== (string) $order->get_meta( self::META_CREDIT );
			if ( $max < 1 ) {
				return;
			}
			wp_enqueue_script(
				'motored-checkout-plans',
				MOTORED_CORE_URL . 'assets/js/checkout-plans.js',
				array(),
				Assets::version( 'assets/js/checkout-plans.js' ),
				array(
					'in_footer' => true,
					'strategy'  => 'defer',
				)
			);
			wp_add_inline_script(
				'motored-checkout-plans',
				'window.motoredOrderPlan=' . wp_json_encode(
					array(
						'id'         => $plan_id,
						'max'        => $max,
						'type'       => $type,
						'exclCredit' => $excl,
					)
				) . ';',
				'before'
			);
			return;
		}

		if ( Config::enabled() ) {
			wp_enqueue_style( 'motored-checkout-plans', MOTORED_CORE_URL . 'assets/css/checkout-plans.css', array(), Assets::version( 'assets/css/checkout-plans.css' ) );
			\Motored\Core\Support\StorefrontAssets::inline_when_small( 'motored-checkout-plans', 'assets/css/checkout-plans.css' );
		}
		wp_enqueue_script(
			'motored-checkout-plans',
			MOTORED_CORE_URL . 'assets/js/checkout-plans.js',
			array(),
			Assets::version( 'assets/js/checkout-plans.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Hook woocommerce_proceed_to_checkout (priority 5): prints discreet cart payment hints when no plan is chosen yet.
	 */
	public function render_cart_summary(): void {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in cart_summary_html().
		echo $this->cart_summary_html();
	}

	/**
	 * Discreet payment hints for the cart summary: real active interest-free card plan and/or discounted cash/transfer
	 * plan over product lines (after coupons, excluding shipping). Suppressed when a payment choice or plan is already
	 * active so the applied fee is never duplicated.
	 *
	 * @param \WC_Cart|null $cart Optional cart (defaults to current WooCommerce cart).
	 */
	public function cart_summary_html( ?\WC_Cart $cart = null ): string {
		if ( ! Config::enabled() ) {
			return '';
		}
		$cart = $cart ?? CheckoutState::cart();
		if ( null === $cart || $cart->is_empty() || ! $cart->needs_payment() ) {
			return '';
		}
		if ( '' !== CheckoutPaymentChoice::choice() || null !== $this->current_quote( $cart ) ) {
			return '';
		}

		$base = CheckoutState::cart_base_cents( $cart );
		if ( $base <= 0 ) {
			return '';
		}

		$has_pro = CheckoutState::is_gateway_available( CheckoutPro::GATEWAY_ID );
		$has_api = CheckoutState::is_gateway_available( CheckoutPro::CUSTOM_GATEWAY_ID );
		if ( ! $has_pro && ! $has_api ) {
			return '';
		}

		$plans     = Config::plans();
		$best_card = null;
		foreach ( $plans->active_for_type( Plan::TYPE_CARD ) as $plan ) {
			if ( $plan->max_installments >= 2 && $plan->pct <= 0.0 ) {
				if ( null === $best_card || $plan->max_installments > $best_card->max_installments ) {
					$best_card = $plan;
				}
			}
		}

		$lines = array();
		if ( null !== $best_card ) {
			$text = Presenter::cart_installments_hint( PlanCalculator::quote( $best_card, $base ) );
			if ( '' !== $text ) {
				$lines[] = '<p class="motored-cart-plans__line">' . esc_html( $text ) . '</p>';
			}
		}

		$cash = $has_pro ? $plans->cash_plan() : null;
		if ( null !== $cash && $cash->pct < 0.0 ) {
			$text = Presenter::cart_cash_hint( PlanCalculator::quote( $cash, $base ) );
			if ( '' !== $text ) {
				$lines[] = '<p class="motored-cart-plans__line motored-cart-plans__line--cash">' . esc_html( $text ) . '</p>';
			}
		}

		if ( array() === $lines ) {
			return '';
		}

		$note = '';
		if ( (float) $cart->get_shipping_total() > 0.0 ) {
			$note = '<p class="motored-cart-plans__note">' . esc_html__( 'On products (shipping is added to the total).', 'motored-core' ) . '</p>';
		} elseif ( $cart->needs_shipping() ) {
			$note = '<p class="motored-cart-plans__note">' . esc_html__( 'On products.', 'motored-core' ) . '</p>';
		}

		return '<div class="motored-cart-plans" data-motored-cart-plans>' . implode( '', $lines ) . $note . '</div>';
	}

	/**
	 * Whether payment conditions are already defined (cannot change the order total anymore).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function is_payment_defined( \WC_Cart $cart ): bool {
		if ( ! $cart->needs_payment() || ! Config::enabled() ) {
			return true;
		}
		$choice = CheckoutPaymentChoice::choice();
		if ( '' !== $choice ) {
			if ( ! CheckoutPro::supports_gateway( $choice ) ) {
				return true;
			}
			$active = Config::plans()->active_for_type( self::plan_type_for_gateway( $choice ) );
			if ( array() === $active ) {
				return true;
			}
			return isset( $active[ CheckoutState::plan_id() ] );
		}

		$has_pro = CheckoutState::is_gateway_available( CheckoutPro::GATEWAY_ID );
		$has_api = CheckoutState::is_gateway_available( CheckoutPro::CUSTOM_GATEWAY_ID );
		if ( ! $has_pro && ! $has_api ) {
			return true;
		}
		$plans = Config::plans();
		foreach ( $plans->active() as $plan ) {
			if ( 0.0 === $plan->pct ) {
				continue;
			}
			if ( Plan::TYPE_CASH === $plan->type && $has_pro ) {
				return false;
			}
			if ( Plan::TYPE_CARD === $plan->type && ( $has_pro || $has_api ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Hook before_payment: prints the selector.
	 */
	public function render_selector(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in selector_html().
		echo $this->selector_html();
	}

	/**
	 * Hook before_submit: prints the active payment/plan summary and authoritative WooCommerce total right
	 * above `#place_order` (refreshed automatically inside `#payment` by `update_order_review`).
	 */
	public function render_total(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in total_html().
		echo $this->total_html();
	}

	/**
	 * Whether delivery is already defined (no shipping needed, or postcode + valid chosen shipping rate for every package).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public static function is_delivery_defined( \WC_Cart $cart ): bool {
		if ( ! $cart->needs_shipping() ) {
			return true;
		}
		if ( '' === ShippingHooks::customer_postcode() ) {
			return false;
		}
		$wc     = function_exists( 'WC' ) ? WC() : null;
		$raw    = is_object( $wc ) && $wc->session instanceof \WC_Session ? $wc->session->get( 'chosen_shipping_methods' ) : array();
		$chosen = is_array( $raw ) ? array_values( array_filter( array_map( 'strval', array_filter( $raw, 'is_scalar' ) ), static fn( string $v ): bool => '' !== trim( $v ) ) ) : array();
		if ( array() === $chosen ) {
			return false;
		}
		if ( is_object( $wc ) && method_exists( $wc, 'shipping' ) ) {
			$shipping = $wc->shipping();
			if ( is_object( $shipping ) && method_exists( $shipping, 'get_packages' ) ) {
				$packages = $shipping->get_packages();
				if ( is_array( $packages ) && array() !== $packages ) {
					foreach ( $packages as $index => $package ) {
						$selected = is_array( $raw ) && isset( $raw[ $index ] ) && is_scalar( $raw[ $index ] ) ? (string) $raw[ $index ] : '';
						if ( '' === $selected || ! isset( $package['rates'][ $selected ] ) ) {
							return false;
						}
					}
					return true;
				}
			}
		}
		return true;
	}

	/**
	 * Markup for the updated final total block near the place-order button. Uses WooCommerce's cart total only.
	 */
	public function total_html(): string {
		$cart = CheckoutState::cart();
		if ( null === $cart ) {
			return '';
		}
		$needs_payment = $cart->needs_payment();
		if ( $needs_payment && ( '' === CheckoutPaymentChoice::choice() || ! self::is_payment_defined( $cart ) ) ) {
			return sprintf(
				'<div class="motored-checkout-total motored-checkout-total--pending" data-motored-checkout-total><p class="motored-checkout-total__pending">%1$s</p><span class="motored-checkout-total__updating" aria-hidden="true">%2$s</span></div>',
				esc_html__( 'Choose how you want to pay to confirm the total.', 'motored-core' ),
				esc_html__( 'Updating total...', 'motored-core' )
			);
		}
		$gateway = CheckoutState::chosen_gateway();
		$summary = $this->active_payment_label( $gateway );
		$label   = self::is_delivery_defined( $cart ) ? $this->final_total_label( $cart ) : __( 'Estimated total', 'motored-core' );
		$total   = (string) $cart->get_total();

		$plan_line = '' !== $summary
			? '<p class="motored-checkout-total__plan">' . esc_html( $summary ) . '</p>'
			: '';

		return sprintf(
			'<div class="motored-checkout-total" data-motored-checkout-total>%1$s<p class="motored-checkout-total__row"><span class="motored-checkout-total__label">%2$s</span> <strong class="motored-checkout-total__value">%3$s</strong><span class="motored-checkout-total__updating" aria-hidden="true">%4$s</span></p></div>',
			$plan_line,
			esc_html( $label ),
			wp_kses_post( $total ),
			esc_html__( 'Updating total...', 'motored-core' )
		);
	}

	/**
	 * Active gateway + plan label for the final total block.
	 *
	 * @param string $gateway Chosen gateway id.
	 */
	private function active_payment_label( string $gateway ): string {
		$gw_title = '';
		$wc       = function_exists( 'WC' ) ? WC() : null;
		if ( '' !== $gateway && is_object( $wc ) && method_exists( $wc, 'payment_gateways' ) ) {
			$manager = $wc->payment_gateways();
			if ( is_object( $manager ) && method_exists( $manager, 'get_available_payment_gateways' ) ) {
				$available = $manager->get_available_payment_gateways();
				if ( is_array( $available ) && isset( $available[ $gateway ] ) && is_object( $available[ $gateway ] ) && method_exists( $available[ $gateway ], 'get_title' ) ) {
					$gw_title = trim( wp_strip_all_tags( (string) $available[ $gateway ]->get_title() ) );
				}
			}
		}
		if ( ! Config::enabled() || ! CheckoutPro::supports_gateway( $gateway ) ) {
			return $gw_title;
		}
		$plan = Config::plans()->active_for_type( self::plan_type_for_gateway( $gateway ) )[ CheckoutState::plan_id() ] ?? null;
		if ( null === $plan ) {
			return $gw_title;
		}
		$plan_text = $plan->pct < 0
			/* translators: 1: plan name, 2: discount percent e.g. "10". */
			? sprintf( __( '%1$s (%2$s%% OFF)', 'motored-core' ), $plan->name, Presenter::percent( $plan->pct ) )
			: $plan->name;
		return '' !== $gw_title ? $gw_title . ' · ' . $plan_text : $plan_text;
	}

	/**
	 * Label describing the authoritative WooCommerce total based on shipping vs store pickup.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private function final_total_label( \WC_Cart $cart ): string {
		if ( ! $cart->needs_shipping() || '' === ShippingHooks::customer_postcode() ) {
			return __( 'Order total', 'motored-core' );
		}
		$wc     = function_exists( 'WC' ) ? WC() : null;
		$raw    = is_object( $wc ) && $wc->session instanceof \WC_Session ? $wc->session->get( 'chosen_shipping_methods' ) : array();
		$chosen = is_array( $raw ) ? array_map( 'strval', array_filter( $raw, 'is_scalar' ) ) : array();
		if ( PickupCheckout::is_pickup( $chosen ) ) {
			return __( 'Total (store pickup)', 'motored-core' );
		}
		return __( 'Total with shipping', 'motored-core' );
	}

	/**
	 * Hook order_review_fragments: keeps the selector in sync with the chosen gateway.
	 *
	 * @param mixed $fragments Fragments (selector => html).
	 * @return mixed
	 */
	public function add_fragment( $fragments ) {
		if ( is_array( $fragments ) && Config::enabled() ) {
			$fragments[ self::WRAPPER_JS ] = $this->selector_html();
		}
		return $fragments;
	}

	/**
	 * Selector markup. The wrapper always exists (empty for other gateways) so the fragment can replace it.
	 */
	public function selector_html(): string {
		if ( ! Config::enabled() ) {
			return '';
		}
		$empty   = '<div class="motored-plan-selector update_totals_on_change"></div>';
		$cart    = CheckoutState::cart();
		$gateway = CheckoutState::chosen_gateway();
		$preview = '' === CheckoutPaymentChoice::choice();
		if ( $preview ) {
			$gateway = CheckoutState::is_gateway_available( CheckoutPro::GATEWAY_ID ) ? CheckoutPro::GATEWAY_ID : '';
			if ( '' === $gateway && CheckoutState::is_gateway_available( CheckoutPro::CUSTOM_GATEWAY_ID ) ) {
				$gateway = CheckoutPro::CUSTOM_GATEWAY_ID;
			}
		}
		$plans  = Config::plans();
		$type   = self::plan_type_for_gateway( $gateway );
		$active = $plans->active_for_type( $type );
		$cash   = CheckoutPro::is_custom_gateway( $gateway ) && CheckoutState::is_gateway_available( CheckoutPro::GATEWAY_ID ) ? $plans->cash_plan() : null;
		if ( null !== $cash ) {
			$active[ $cash->id ] = $cash;
		}
		// Prioritize by actual installment count, independent of configurable plan ids and labels.
		$rank = static fn( Plan $plan ): int => match ( true ) {
			Plan::TYPE_CASH === $plan->type => 2,
			6 === $plan->max_installments   => 0,
			3 === $plan->max_installments   => 1,
			default                         => 3 + $plan->max_installments,
		};
		uasort( $active, static fn( Plan $a, Plan $b ): int => $rank( $a ) <=> $rank( $b ) );
		if ( null === $cart || ! $cart->needs_payment() || ! CheckoutPro::supports_gateway( $gateway ) || array() === $active ) {
			return $empty;
		}

		$base     = CheckoutState::cart_base_cents( $cart );
		$selected = $preview ? null : ( $plans->active_for_type( $type )[ CheckoutState::plan_id() ] ?? null );
		$use_api  = CheckoutPro::GATEWAY_ID === $gateway && ( null === $selected || Plan::TYPE_CASH === $selected->type )
			&& CheckoutState::is_gateway_available( CheckoutPro::CUSTOM_GATEWAY_ID );
		$items    = '';
		$extra    = false;
		foreach ( $active as $plan ) {
			$part = Presenter::option( PlanCalculator::quote( $plan, $base ) );
			if ( Plan::TYPE_CASH === $plan->type ) {
				$part['detail'] = $part['name'];
				$part['name']   = __( 'Pay in full', 'motored-core' );
			}
			$is_sel         = null !== $selected && $selected->id === $plan->id;
			$switch_gateway = null !== $cash && $cash->id === $plan->id ? CheckoutPro::GATEWAY_ID : '';
			if ( $preview ) {
				$switch_gateway = $gateway;
			}
			if ( Plan::TYPE_CARD === $plan->type && $use_api ) {
				$switch_gateway = CheckoutPro::CUSTOM_GATEWAY_ID;
			}
			$is_extra = $rank( $plan ) > 2;
			$extra    = $extra || $is_extra;
			$items   .= sprintf(
				'<li class="motored-plan-option%1$s%2$s%12$s"><label class="motored-plan-option__label"><input type="radio" class="motored-plan-option__input" name="%3$s" data-plan-max="%10$d" value="%4$s"%5$s%11$s> <span class="motored-plan-option__text"><span class="motored-plan-option__name">%6$s</span>%7$s</span> <span class="motored-plan-option__price"><span class="motored-plan-option__main">%8$s</span>%9$s</span></label></li>',
				'' !== $part['badge'] ? ' is-discount' : '',
				$is_sel ? ' is-selected' : '',
				esc_attr( self::FIELD ),
				esc_attr( $plan->id ),
				$is_sel ? ' checked' : '',
				esc_html( $part['name'] ),
				'' !== $part['detail'] ? '<span class="motored-plan-option__detail">' . esc_html( $part['detail'] ) . '</span>' : '',
				esc_html( $part['main'] ),
				'' !== $part['badge'] ? '<span class="motored-plan-option__badge">' . esc_html( $part['badge'] ) . '</span>' : '',
				$plan->max_installments,
				'' !== $switch_gateway ? ' data-motored-preview-gateway="' . esc_attr( $switch_gateway ) . '"' : '',
				$is_extra ? ' motored-plan-option--extra' : ''
			);
		}

		$classes = 'motored-plan-selector update_totals_on_change';
		$toggle  = '';
		if ( $extra ) {
			$classes .= ' has-extra';
			$more     = __( 'See more payment plans', 'motored-core' );
			$toggle   = sprintf(
				'<button type="button" class="motored-plan-selector__toggle" data-motored-plans-more aria-controls="motored-plan-selector-list" aria-expanded="false" data-more="%1$s" data-less="%2$s">%3$s</button>',
				esc_attr( $more ),
				esc_attr( __( 'Show less', 'motored-core' ) ),
				esc_html( $more )
			);
		}
		$note = '';
		if ( null !== $selected && Plan::TYPE_CASH === $selected->type && $selected->pct < 0 ) {
			$note = sprintf(
				'<p class="motored-plan-selector__note">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: discount percentage for transfer/account money/cash, e.g. "10". */
						__( 'You will continue on Mercado Pago to pay by transfer, account money or cash (%s%% OFF on products).', 'motored-core' ),
						Presenter::percent( $selected->pct )
					)
				)
			);
		} elseif ( null !== $selected && CheckoutPro::GATEWAY_ID === $gateway ) {
			$note = '<p class="motored-plan-selector__note">' . esc_html__( 'You will continue on Mercado Pago to complete your payment.', 'motored-core' ) . '</p>';
		}

		$scope = (float) $cart->get_shipping_total() > 0.0
			? '<p class="motored-plan-selector__scope">' . esc_html__( 'Plan discounts and installments apply to products only. Shipping is added to the final total.', 'motored-core' ) . '</p>'
			: '';

		$attrs = sprintf(
			' data-motored-gateway="%1$s" data-motored-plan-id="%2$s" data-motored-plan-max="%3$d" data-motored-plan-type="%4$s" data-motored-plan-excl-credit="%5$s"',
			esc_attr( $gateway ),
			esc_attr( null !== $selected ? $selected->id : '' ),
			null !== $selected ? $selected->max_installments : 0,
			esc_attr( null !== $selected ? $selected->type : '' ),
			null !== $selected && $selected->exclude_credit ? '1' : '0'
		);

		return sprintf(
			'<div class="%1$s"%2$s><p class="motored-plan-selector__title">%3$s</p>%4$s<ul id="motored-plan-selector-list" class="motored-plan-selector__list">%5$s</ul>%6$s</div>',
			esc_attr( $classes ),
			$attrs,
			esc_html__( 'Choose your payment plan', 'motored-core' ),
			$scope,
			$items,
			$toggle . $note
		);
	}

	/**
	 * Quote for the current cart: null when the module is off, the gateway is another one or no plan is in the session.
	 * The plan is always re-validated for the chosen gateway (exists, active, matching type, otherwise no fee).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function current_quote( \WC_Cart $cart ): ?Quote {
		// Cheapest checks first: this runs on every cart calculation, including mini-cart fragments.
		$id      = CheckoutState::plan_id();
		$gateway = CheckoutState::chosen_gateway();
		if ( '' === $id || CheckoutPaymentChoice::choice() !== $gateway || ! CheckoutPro::supports_gateway( $gateway ) || ! Config::enabled() ) {
			return null;
		}
		$plan = Config::plans()->active_for_type( self::plan_type_for_gateway( $gateway ) )[ $id ] ?? null;
		return null === $plan ? null : PlanCalculator::quote( $plan, CheckoutState::cart_base_cents( $cart ) );
	}

	/**
	 * Plan type restriction for a supported gateway (`card` for Checkout API, null for Checkout Pro).
	 *
	 * @param string $gateway Gateway id.
	 */
	private static function plan_type_for_gateway( string $gateway ): ?string {
		return CheckoutPro::is_custom_gateway( $gateway ) ? Plan::TYPE_CARD : null;
	}

	/**
	 * Validates and stores a requested plan id for the given gateway (unknown, inactive or mismatched plans are cleared).
	 *
	 * @param string $requested Untrusted id.
	 * @param string $gateway   Supported gateway id.
	 */
	private function store( string $requested, string $gateway ): void {
		$plan = Config::plans()->active_for_type( self::plan_type_for_gateway( $gateway ) )[ $requested ] ?? null;
		CheckoutState::set_plan_id( null === $plan ? '' : $plan->id );
	}
}
