<?php
/**
 * Classic checkout: plan selector, session, cart fee and order meta.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

use Motored\Core\Integration\MercadoPago\CheckoutPro;
use Motored\Core\Integration\WooCommerce\CheckoutState;
use Motored\Core\Integration\WooCommerce\OrderHooks;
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
		$posted = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD ] ) ) : CheckoutState::plan_id();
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

		$plan = Config::plans()->resolve_for_type( CheckoutState::plan_id(), self::plan_type_for_gateway( $method ) );
		if ( null === $plan ) {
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
	 */
	public function enqueue_styles(): void {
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

		if ( ! Config::enabled() ) {
			return;
		}
		wp_enqueue_style( 'motored-checkout-plans', MOTORED_CORE_URL . 'assets/css/checkout-plans.css', array(), Assets::version( 'assets/css/checkout-plans.css' ) );
		\Motored\Core\Support\StorefrontAssets::inline_when_small( 'motored-checkout-plans', 'assets/css/checkout-plans.css' );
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
	 * Hook before_payment: prints the selector.
	 */
	public function render_selector(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in selector_html().
		echo $this->selector_html();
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
		$plans   = Config::plans();
		$type    = self::plan_type_for_gateway( $gateway );
		$active  = $plans->active_for_type( $type );
		if ( null === $cart || ! CheckoutPro::supports_gateway( $gateway ) || array() === $active ) {
			return $empty;
		}

		$base          = CheckoutState::cart_base_cents( $cart );
		$selected      = $plans->resolve_for_type( CheckoutState::plan_id(), $type );
		$primary       = array();
		$extra         = array();
		$discount_card = null;
		foreach ( $active as $plan ) {
			if ( null === $type ) {
				if ( Plan::TYPE_CASH === $plan->type || Plans::LIST_ID === $plan->id ) {
					$primary[ $plan->id ] = $plan;
				} else {
					$extra[ $plan->id ] = $plan;
				}
			} elseif ( Plans::LIST_ID === $plan->id ) {
				$primary[ $plan->id ] = $plan;
			} elseif ( null === $discount_card && $plan->pct < 0 ) {
				$discount_card        = $plan;
				$primary[ $plan->id ] = $plan;
			} else {
				$extra[ $plan->id ] = $plan;
			}
		}
		$has_extra         = count( $primary ) >= 2 && count( $extra ) >= 1;
		$selected_is_extra = $has_extra && null !== $selected && isset( $extra[ $selected->id ] );
		$items             = '';
		foreach ( $active as $plan ) {
			$part     = Presenter::option( PlanCalculator::quote( $plan, $base ) );
			$is_sel   = null !== $selected && $selected->id === $plan->id;
			$is_extra = $has_extra && isset( $extra[ $plan->id ] );
			// Contract 1.12 / 2.20 / 2.22: one card per plan (radio + name/detail + main amount/badge).
			$items .= sprintf(
				'<li class="motored-plan-option%1$s%2$s%3$s"><label class="motored-plan-option__label"><input type="radio" class="motored-plan-option__input" name="%4$s" data-plan-max="%11$d" value="%5$s"%6$s> <span class="motored-plan-option__text"><span class="motored-plan-option__name">%7$s</span>%8$s</span> <span class="motored-plan-option__price"><span class="motored-plan-option__main">%9$s</span>%10$s</span></label></li>',
				'' !== $part['badge'] ? ' is-discount' : '',
				$is_sel ? ' is-selected' : '',
				$is_extra ? ' motored-plan-option--extra' : '',
				esc_attr( self::FIELD ),
				esc_attr( $plan->id ),
				$is_sel ? ' checked' : '',
				esc_html( $part['name'] ),
				'' !== $part['detail'] ? '<span class="motored-plan-option__detail">' . esc_html( $part['detail'] ) . '</span>' : '',
				esc_html( $part['main'] ),
				'' !== $part['badge'] ? '<span class="motored-plan-option__badge">' . esc_html( $part['badge'] ) . '</span>' : '',
				$plan->max_installments
			);
		}

		$classes = 'motored-plan-selector update_totals_on_change'
			. ( $has_extra ? ' has-extra' : '' )
			. ( $selected_is_extra ? ' is-expanded' : '' );
		$toggle  = '';
		if ( $has_extra ) {
			$more_label = self::more_options_label( array_values( $extra ) );
			$less_label = __( 'Fewer options', 'motored-core' );
			$toggle     = sprintf(
				'<button type="button" class="motored-plan-selector__toggle" data-motored-plans-more data-more="%1$s" data-less="%2$s" aria-expanded="%3$s" aria-controls="motored-plan-selector-list">%4$s</button>',
				esc_attr( $more_label ),
				esc_attr( $less_label ),
				$selected_is_extra ? 'true' : 'false',
				esc_html( $selected_is_extra ? $less_label : $more_label )
			);
		}

		$hint = '';
		if ( CheckoutPro::is_custom_gateway( $gateway ) && CheckoutState::is_gateway_available( CheckoutPro::GATEWAY_ID ) ) {
			$cash = $plans->cash_plan();
			if ( null !== $cash && $cash->pct < 0 ) {
				$hint = sprintf(
					'<p class="motored-plan-selector__hint"><span>%1$s</span> <button type="button" class="motored-plan-selector__switch" data-motored-switch-gateway="%2$s" data-motored-switch-plan="%3$s">%4$s</button></p>',
					esc_html(
						sprintf(
							/* translators: %s: discount percentage for transfer/cash, e.g. "10". */
							__( 'Want %s%% OFF with transfer, account money or cash?', 'motored-core' ),
							Presenter::percent( $cash->pct )
						)
					),
					esc_attr( CheckoutPro::GATEWAY_ID ),
					esc_attr( $cash->id ),
					esc_html__( 'Switch to Mercado Pago', 'motored-core' )
				);
			}
		}

		$attrs = sprintf(
			' data-motored-gateway="%1$s" data-motored-plan-id="%2$s" data-motored-plan-max="%3$d" data-motored-plan-type="%4$s" data-motored-plan-excl-credit="%5$s"',
			esc_attr( $gateway ),
			esc_attr( null !== $selected ? $selected->id : '' ),
			null !== $selected ? $selected->max_installments : 0,
			esc_attr( null !== $selected ? $selected->type : '' ),
			null !== $selected && $selected->exclude_credit ? '1' : '0'
		);

		return sprintf(
			'<div class="%1$s"%2$s><p class="motored-plan-selector__title">%3$s</p><ul id="motored-plan-selector-list" class="motored-plan-selector__list">%4$s</ul>%5$s%6$s</div>',
			esc_attr( $classes ),
			$attrs,
			esc_html__( 'Choose your payment plan', 'motored-core' ),
			$items,
			$toggle,
			$hint
		);
	}

	/**
	 * Label for the mobile toggle listing extra installment plans (e.g. "More options (3, 9 and 12 installments)").
	 *
	 * @param Plan[] $extra Non-primary active plans.
	 */
	private static function more_options_label( array $extra ): string {
		$counts = array();
		foreach ( $extra as $plan ) {
			if ( Plan::TYPE_CARD !== $plan->type || $plan->max_installments <= 1 ) {
				return __( 'More payment options', 'motored-core' );
			}
			$counts[] = (string) $plan->max_installments;
		}
		if ( 1 === count( $counts ) ) {
			$joined = $counts[0];
		} else {
			$last   = array_pop( $counts );
			$joined = implode( ', ', $counts ) . ' ' . __( 'and', 'motored-core' ) . ' ' . $last;
		}
		/* translators: %s: list of installment counts, e.g. "3, 9 and 12". */
		return sprintf( __( 'More options (%s installments)', 'motored-core' ), $joined );
	}

	/**
	 * Quote for the current cart: null when the module is off, the gateway is another one or no plan is in the session.
	 * The plan is always re-validated for the chosen gateway (exists, active, matching type, otherwise the default plan).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function current_quote( \WC_Cart $cart ): ?Quote {
		// Cheapest checks first: this runs on every cart calculation, including mini-cart fragments.
		$id      = CheckoutState::plan_id();
		$gateway = CheckoutState::chosen_gateway();
		if ( '' === $id || ! CheckoutPro::supports_gateway( $gateway ) || ! Config::enabled() ) {
			return null;
		}
		$plan = Config::plans()->resolve_for_type( $id, self::plan_type_for_gateway( $gateway ) );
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
	 * Validates and stores a requested plan id for the given gateway (unknown, inactive or mismatched type falls back to default).
	 *
	 * @param string $requested Untrusted id.
	 * @param string $gateway   Supported gateway id.
	 */
	private function store( string $requested, string $gateway ): void {
		$plan = Config::plans()->resolve_for_type( sanitize_key( $requested ), self::plan_type_for_gateway( $gateway ) );
		CheckoutState::set_plan_id( null === $plan ? '' : $plan->id );
	}
}
