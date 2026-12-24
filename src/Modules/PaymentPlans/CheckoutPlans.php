<?php
/**
 * Classic checkout: plan selector, session, cart fee and order meta.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

use Motored\Core\Integration\MercadoPago\CheckoutPro;
use Motored\Core\Integration\WooCommerce\CheckoutState;

defined( 'ABSPATH' ) || exit;

/**
 * Active only while Mercado Pago Checkout Pro is the chosen gateway and the customer has a plan in the session.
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
		if ( CheckoutPro::GATEWAY_ID !== $method ) {
			CheckoutState::set_plan_id( '' );
			return;
		}
		$posted = isset( $data[ self::FIELD ] ) && is_string( $data[ self::FIELD ] ) ? $data[ self::FIELD ] : '';
		$this->store( $posted );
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
		if ( CheckoutPro::GATEWAY_ID !== ( $data['payment_method'] ?? '' ) ) {
			CheckoutState::set_plan_id( '' );
			return $data;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before building the posted data; the value is only matched against our plan ids.
		$posted = isset( $_POST[ self::FIELD ] ) && is_string( $_POST[ self::FIELD ] ) ? sanitize_key( wp_unslash( $_POST[ self::FIELD ] ) ) : CheckoutState::plan_id();
		$this->store( $posted );
		return $data;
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
	 * Structural CSS of the plan cards and the tiny delegated mobile toggle script, on checkout only.
	 */
	public function enqueue_styles(): void {
		if ( function_exists( 'is_checkout' ) && is_checkout() && Config::enabled() ) {
			wp_enqueue_style( 'motored-checkout-plans', MOTORED_CORE_URL . 'assets/css/checkout-plans.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/checkout-plans.css' ) );
			\Motored\Core\Support\StorefrontAssets::inline_when_small( 'motored-checkout-plans', 'assets/css/checkout-plans.css' );
			wp_register_script( 'motored-checkout-plans', '', array(), \Motored\Core\Support\Assets::version( 'assets/css/checkout-plans.css' ), true );
			wp_enqueue_script( 'motored-checkout-plans' );
			wp_add_inline_script(
				'motored-checkout-plans',
				"document.addEventListener('click',function(e){var b=e.target.closest&&e.target.closest('[data-motored-plans-more]');if(!b)return;var w=b.closest('.motored-plan-selector');if(!w)return;var o=w.classList.toggle('is-expanded');b.setAttribute('aria-expanded',o?'true':'false');b.textContent=o?(b.dataset.less||b.textContent):(b.dataset.more||b.textContent);});"
			);
		}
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
		$empty  = '<div class="motored-plan-selector update_totals_on_change"></div>';
		$cart   = CheckoutState::cart();
		$plans  = Config::plans();
		$active = $plans->active();
		if ( null === $cart || CheckoutPro::GATEWAY_ID !== CheckoutState::chosen_gateway() || array() === $active ) {
			return $empty;
		}

		$base     = CheckoutState::cart_base_cents( $cart );
		$selected = $plans->resolve( CheckoutState::plan_id() );
		$primary  = array();
		$extra    = array();
		foreach ( $active as $plan ) {
			if ( Plan::TYPE_CASH === $plan->type || Plans::LIST_ID === $plan->id ) {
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
			// Contract 1.12 / 2.20: one card per plan (radio + name/detail + main amount/badge).
			$items .= sprintf(
				'<li class="motored-plan-option%1$s%2$s%3$s"><label class="motored-plan-option__label"><input type="radio" class="motored-plan-option__input" name="%4$s" value="%5$s"%6$s> <span class="motored-plan-option__text"><span class="motored-plan-option__name">%7$s</span>%8$s</span> <span class="motored-plan-option__price"><span class="motored-plan-option__main">%9$s</span>%10$s</span></label></li>',
				'' !== $part['badge'] ? ' is-discount' : '',
				$is_sel ? ' is-selected' : '',
				$is_extra ? ' motored-plan-option--extra' : '',
				esc_attr( self::FIELD ),
				esc_attr( $plan->id ),
				$is_sel ? ' checked' : '',
				esc_html( $part['name'] ),
				'' !== $part['detail'] ? '<span class="motored-plan-option__detail">' . esc_html( $part['detail'] ) . '</span>' : '',
				esc_html( $part['main'] ),
				'' !== $part['badge'] ? '<span class="motored-plan-option__badge">' . esc_html( $part['badge'] ) . '</span>' : ''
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

		return sprintf(
			'<div class="%1$s"><p class="motored-plan-selector__title">%2$s</p><ul id="motored-plan-selector-list" class="motored-plan-selector__list">%3$s</ul>%4$s</div>',
			esc_attr( $classes ),
			esc_html__( 'Choose your payment plan', 'motored-core' ),
			$items,
			$toggle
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
	 * The plan is always re-validated (exists and is active, otherwise the default plan).
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	public function current_quote( \WC_Cart $cart ): ?Quote {
		// Cheapest checks first: this runs on every cart calculation, including mini-cart fragments.
		$id = CheckoutState::plan_id();
		if ( '' === $id || CheckoutPro::GATEWAY_ID !== CheckoutState::chosen_gateway() || ! Config::enabled() ) {
			return null;
		}
		$plan = Config::plans()->resolve( $id );
		return null === $plan ? null : PlanCalculator::quote( $plan, CheckoutState::cart_base_cents( $cart ) );
	}

	/**
	 * Validates and stores a requested plan id (unknown or inactive falls back to the default plan).
	 *
	 * @param string $requested Untrusted id.
	 */
	private function store( string $requested ): void {
		$plan = Config::plans()->resolve( sanitize_key( $requested ) );
		CheckoutState::set_plan_id( null === $plan ? '' : $plan->id );
	}
}
