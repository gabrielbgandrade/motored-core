<?php
/**
 * Limits the installments/payment types of a Checkout Pro preference to the order's plan (fail closed).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\MercadoPago;

use Motored\Core\Integration\WooCommerce\OrderHooks;
use Motored\Core\Modules\PaymentPlans\CheckoutPlans;
use Motored\Core\Modules\PaymentPlans\Config;
use Motored\Core\Modules\PaymentPlans\PaymentValidator;
use Motored\Core\Modules\PaymentPlans\Plan;
use Motored\Core\Modules\PaymentPlans\PlanCalculator;
use Motored\Core\Modules\PaymentPlans\PreferenceRewriter;
use Motored\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * The Mercado Pago plugin has no preference/payment filter, so outgoing HTTP requests are the only hook (VERIFY.md #80).
 * `http_request_args` rewrites `/v1/asgard/preferences` (Checkout Pro and Wallet Button) and validates
 * `/v1/asgard/payments` (Checkout API cards and Super Token). When a limit cannot be applied or a payment violates
 * the plan, it flags the request and `pre_http_request` answers with a WP_Error (fail closed).
 */
final class PreferenceFilter {

	public const FLAG = 'motored_plan_block';

	/**
	 * Registers the two HTTP filters (late for the args, first for the block).
	 */
	public static function register(): void {
		add_filter( 'http_request_args', array( self::class, 'filter_args' ), 9999, 2 );
		add_filter( 'pre_http_request', array( self::class, 'block' ), 1, 3 );
	}

	/**
	 * Rewrites POST /v1/asgard/preferences and validates POST /v1/asgard/payments; everything else is untouched.
	 *
	 * @param mixed $args Request args.
	 * @param mixed $url  Request URL.
	 * @return mixed
	 */
	public static function filter_args( $args, $url ) {
		if ( ! is_array( $args ) || ! is_string( $url ) || 'POST' !== strtoupper( (string) ( $args['method'] ?? '' ) ) ) {
			return $args;
		}
		$is_preference = false !== strpos( $url, CheckoutPro::PREFERENCE_PATH );
		$is_payment    = false !== strpos( $url, CheckoutPro::PAYMENT_PATH );
		if ( ! $is_preference && ! $is_payment ) {
			return $args;
		}
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || CheckoutPro::API_HOST !== strtolower( (string) ( $parts['host'] ?? '' ) ) ) {
			return $args;
		}
		$path = rtrim( (string) ( $parts['path'] ?? '' ), '/' );
		if ( CheckoutPro::PREFERENCE_PATH === $path ) {
			return self::guard_preference( $args );
		}
		if ( CheckoutPro::PAYMENT_PATH === $path ) {
			return self::guard_payment( $args );
		}
		return $args;
	}

	/**
	 * Hook pre_http_request: turns the flag into a transport error (message for the customer, es_AR through i18n).
	 *
	 * @param mixed $pre  Previous short-circuit value.
	 * @param mixed $args Request args.
	 * @param mixed $url  Request URL (unused).
	 * @return mixed
	 */
	public static function block( $pre, $args, $url = null ) {
		unset( $url );
		if ( false !== $pre || ! is_array( $args ) || empty( $args[ self::FLAG ] ) ) {
			return $pre;
		}
		$code    = is_string( $args[ self::FLAG ] ) ? $args[ self::FLAG ] : '';
		$message = match ( $code ) {
			PaymentValidator::ERR_INSTALLMENTS => __( 'The selected number of installments exceeds the limit of your payment plan. Choose a valid number of installments or another plan.', 'motored-core' ),
			PaymentValidator::ERR_CARD_ON_CASH => __( 'The selected payment plan does not allow card payments. Choose another plan or switch to cash/transfer.', 'motored-core' ),
			PaymentValidator::ERR_CREDIT       => __( 'The selected payment plan does not allow Cuotas sin Tarjeta. Choose another payment method or plan.', 'motored-core' ),
			default                            => __( 'We could not start the payment with the selected plan. Please try again in a few minutes or contact the store.', 'motored-core' ),
		};
		return new \WP_Error( 'motored_plan_blocked', $message );
	}

	/**
	 * Resolves the decoded body, order and saved plan for a preference or payment request.
	 * Returns null when the request has already been handled (either untouched or denied via `$args`).
	 *
	 * @param array<string,mixed> $args Request args (modified in place on denial).
	 * @return array{body:object,order_id:int,total_cents:int,max:int,type:string,exclude_credit:bool}|null
	 */
	private static function resolve_order_plan( array &$args ): ?array {
		$body     = is_string( $args['body'] ?? null ) ? json_decode( $args['body'] ) : null;
		$order_id = is_object( $body ) && isset( $body->external_reference ) && is_string( $body->external_reference )
			? CheckoutPro::order_id_from_reference( $body->external_reference )
			: 0;
		$order    = OrderHooks::load_order( $order_id );

		if ( null === $order ) {
			// We cannot prove the order has no plan: with plans in use never send an unlimited request.
			if ( Config::enabled() ) {
				$args = self::deny( $args, 'order', 0 );
			}
			return null;
		}

		$plan_id = (string) $order->get_meta( CheckoutPlans::META_ID );
		if ( '' === $plan_id ) {
			return null;
		}

		$max  = (int) $order->get_meta( CheckoutPlans::META_MAX );
		$type = (string) $order->get_meta( CheckoutPlans::META_TYPE );
		if ( '' === $type ) {
			$known = Config::plans()->all()[ $plan_id ] ?? null;
			$type  = null !== $known ? $known->type : '';
		}
		if ( $max < 1 || ! in_array( $type, array( Plan::TYPE_CASH, Plan::TYPE_CARD ), true ) || ! is_object( $body ) ) {
			$args = self::deny( $args, 'plan', $order_id );
			return null;
		}

		return array(
			'body'           => $body,
			'order_id'       => $order_id,
			'total_cents'    => PlanCalculator::to_cents( (float) $order->get_total() ),
			'max'            => $max,
			'type'           => $type,
			'exclude_credit' => '0' !== (string) $order->get_meta( CheckoutPlans::META_CREDIT ),
		);
	}

	/**
	 * Decides for one preference request (Checkout Pro and Wallet Button).
	 *
	 * @param array<string,mixed> $args Request args.
	 * @return array<string,mixed>
	 */
	private static function guard_preference( array $args ): array {
		$ctx = self::resolve_order_plan( $args );
		if ( null === $ctx ) {
			return $args;
		}

		$rewriter = new PreferenceRewriter();
		$new      = $rewriter->apply( $ctx['body'], $ctx['max'], $ctx['type'], $ctx['total_cents'], $ctx['exclude_credit'] );
		$encoded  = null === $new ? false : wp_json_encode( $new );
		if ( null === $new || ! is_string( $encoded ) ) {
			return self::deny( $args, $rewriter->error() ?? 'encode', $ctx['order_id'] );
		}

		$args['body'] = $encoded;
		return $args;
	}

	/**
	 * Decides for one direct payment request (Checkout API card form and Super Token).
	 *
	 * @param array<string,mixed> $args Request args.
	 * @return array<string,mixed>
	 */
	private static function guard_payment( array $args ): array {
		$ctx = self::resolve_order_plan( $args );
		if ( null === $ctx ) {
			return $args;
		}

		$error = PaymentValidator::validate( $ctx['body'], $ctx['max'], $ctx['type'], $ctx['total_cents'], $ctx['exclude_credit'] );
		if ( null !== $error ) {
			return self::deny( $args, $error, $ctx['order_id'] );
		}

		return $args;
	}

	/**
	 * Flags the request as blocked, logs without personal data and leaves a private order note.
	 *
	 * @param array<string,mixed> $args     Request args.
	 * @param string              $code     Reason code.
	 * @param int                 $order_id Order id (0 = unknown).
	 * @return array<string,mixed>
	 */
	private static function deny( array $args, string $code, int $order_id ): array {
		$args[ self::FLAG ] = $code;
		Logger::error(
			'Mercado Pago request blocked: the plan limit could not be enforced.',
			array(
				'reason'   => $code,
				'order_id' => $order_id,
			)
		);
		if ( $order_id > 0 ) {
			OrderHooks::add_private_note(
				$order_id,
				/* translators: %s: short reason code */
				sprintf( __( 'Payment blocked: the installments limit of the plan could not be applied to the Mercado Pago preference (%s).', 'motored-core' ), $code )
			);
		}
		return $args;
	}
}
