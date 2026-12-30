<?php
/**
 * Explicit payment choices in the classic checkout.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\WooCommerce;

defined( 'ABSPATH' ) || exit;

/** Keeps WooCommerce's default gateway separate from the shopper's choice. */
final class CheckoutPaymentChoice {

	private const SESSION_KEY = 'motored_payment_choice';

	/**
	 * Whether this request recalculates the checkout.
	 *
	 * @var bool
	 */
	private bool $review = false;

	/** Register classic checkout hooks. */
	public function register(): void {
		add_filter( 'woocommerce_default_payment_method', array( $this, 'default_method' ), 100, 2 );
		add_action( 'wp', array( $this, 'restore' ), 1 );
		add_action( 'woocommerce_cart_emptied', array( $this, 'clear_if_empty' ), 10, 0 );
		add_action( 'woocommerce_cart_item_removed', array( $this, 'clear_if_empty' ), 10, 0 );
		add_action( 'woocommerce_checkout_update_order_review', array( $this, 'update' ), 1 );
		add_filter( 'woocommerce_checkout_posted_data', array( $this, 'posted' ), 1 );
	}

	/** Whether this request belongs to the classic checkout, including its refresh. */
	private function is_checkout_request(): bool {
		if ( function_exists( 'is_checkout_pay_page' ) && is_checkout_pay_page() ) {
			return false;
		}
		if ( ! $this->review && function_exists( 'has_block' ) && has_block( 'woocommerce/checkout' ) ) {
			return false;
		}
		return $this->review || ( function_exists( 'is_checkout' ) && is_checkout() );
	}

	/**
	 * Suppress the default when there is no available explicit choice.
	 *
	 * @param string              $method Default gateway.
	 * @param array<string,mixed> $gateways Available gateways.
	 */
	public function default_method( $method, $gateways ): string {
		if ( ! $this->is_checkout_request() ) {
			return $method;
		}
		$choice = self::choice();
		if ( '' !== $choice && isset( $gateways[ $choice ] ) ) {
			return $choice;
		}
		self::clear();
		return '';
	}

	/** Restore only a choice that is still available on a checkout visit. */
	public function restore(): void {
		if ( ! $this->is_checkout_request() || ! WC()->session ) {
			return;
		}
		$gateways = WC()->payment_gateways()->get_available_payment_gateways();
		$choice   = self::choice();
		if ( '' === $choice || ! isset( $gateways[ $choice ] ) ) {
			self::clear();
			return;
		}
		WC()->session->set( 'chosen_payment_method', $choice );
	}

	/** Read the explicit choice, without consulting WooCommerce's default. */
	public static function choice(): string {
		$value = WC()->session ? WC()->session->get( self::SESSION_KEY ) : '';
		return is_string( $value ) ? $value : '';
	}

	/** A new cart must not inherit a discount or gateway from a previous purchase. */
	public function clear_if_empty(): void {
		$cart = CheckoutState::cart();
		if ( null !== $cart && $cart->is_empty() && '' !== self::choice() ) {
			self::clear();
		}
	}

	/** Clear both the explicit choice and any plan attached to it. */
	private static function clear(): void {
		if ( WC()->session ) {
			WC()->session->set( self::SESSION_KEY, null );
			WC()->session->set( 'chosen_payment_method', '' );
			CheckoutState::set_plan_id( '' );
		}
	}

	/**
	 * Remember the gateway actually submitted by the checkout form.
	 *
	 * @param mixed $post_data Serialized checkout form.
	 */
	public function update( $post_data ): void {
		$this->review = true;
		if ( ! WC()->session ) {
			return;
		}
		$data = array();
		parse_str( is_string( $post_data ) ? $post_data : '', $data );
		$choice = isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? sanitize_key( $data['payment_method'] ) : '';
		if ( '' === $choice ) {
			self::clear();
			return;
		}
		WC()->session->set( self::SESSION_KEY, $choice );
		WC()->session->set( 'chosen_payment_method', $choice );
	}

	/**
	 * Record the submitted method before WooCommerce recalculates the order.
	 *
	 * @param array<string,mixed> $data Posted checkout data.
	 * @return array<string,mixed>
	 */
	public function posted( $data ) {
		$this->review = true;
		if ( WC()->session ) {
			$choice = isset( $data['payment_method'] ) && is_string( $data['payment_method'] ) ? $data['payment_method'] : '';
			WC()->session->set( self::SESSION_KEY, '' === $choice ? null : $choice );
		}
		return $data;
	}

	/** Check availability after shipping has been recalculated and before plan fees are added. */
	public function check_available(): void {
		if ( ( ! $this->review && ! $this->is_checkout_request() ) || ! WC()->session ) {
			return;
		}
		$choice = self::choice();
		if ( '' === $choice ) {
			self::clear();
			return;
		}
		$available = WC()->payment_gateways()->get_available_payment_gateways();
		if ( ! isset( $available[ $choice ] ) ) {
			self::clear();
		}
	}
}
