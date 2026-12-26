<?php
/**
 * Validates a Checkout API / Super Token payment payload against the order's plan (pure).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

defined( 'ABSPATH' ) || exit;

/**
 * Fail-closed checks for POST /v1/asgard/payments payloads before they leave the server.
 */
final class PaymentValidator {

	public const ERR_BODY         = 'body';
	public const ERR_AMOUNT       = 'amount';
	public const ERR_INSTALLMENTS = 'installments';
	public const ERR_CARD_ON_CASH = 'card_on_cash';
	public const ERR_CREDIT       = 'credit';

	/**
	 * Payment types allowed on cash plans (never cards or unknown types).
	 */
	private const CASH_ALLOWED_TYPES = array( 'account_money', 'ticket', 'bank_transfer', 'atm' );

	/**
	 * Returns null when the payment complies with the plan, or a short error code when it must be blocked.
	 *
	 * @param mixed  $body           Decoded JSON body (object).
	 * @param int    $max            Maximum installments allowed by the plan.
	 * @param string $type           Plan type (`cash` | `card`).
	 * @param int    $total_cents    Order total in integer cents.
	 * @param bool   $exclude_credit Whether Mercado Pago credit ("Cuotas sin Tarjeta") is forbidden.
	 */
	public static function validate( $body, int $max, string $type, int $total_cents, bool $exclude_credit = true ): ?string {
		if ( ! is_object( $body ) || $max < 1 || ! in_array( $type, array( Plan::TYPE_CARD, Plan::TYPE_CASH ), true ) ) {
			return self::ERR_BODY;
		}

		$data = get_object_vars( $body );

		$raw_amount = $data['transaction_amount'] ?? null;
		if ( ! is_numeric( $raw_amount ) || (float) $raw_amount <= 0 ) {
			return self::ERR_AMOUNT;
		}
		if ( abs( PlanCalculator::to_cents( (float) $raw_amount ) - $total_cents ) > 1 ) {
			return self::ERR_AMOUNT;
		}

		$payment_type   = isset( $data['payment_type_id'] ) && is_string( $data['payment_type_id'] ) ? strtolower( trim( $data['payment_type_id'] ) ) : '';
		$payment_method = isset( $data['payment_method_id'] ) && is_string( $data['payment_method_id'] ) ? strtolower( trim( $data['payment_method_id'] ) ) : '';
		$has_token      = isset( $data['token'] ) && is_string( $data['token'] ) && '' !== trim( $data['token'] );

		if ( Plan::TYPE_CASH === $type ) {
			$allowed_credit = ! $exclude_credit && Reconciler::is_mp_credit( $payment_type, $payment_method );
			if (
				$has_token
				|| str_contains( $payment_type, 'card' )
				|| '' === $payment_type
				|| ( ! in_array( $payment_type, self::CASH_ALLOWED_TYPES, true ) && ! $allowed_credit )
			) {
				return self::ERR_CARD_ON_CASH;
			}
		}

		if ( $exclude_credit && Reconciler::is_mp_credit( $payment_type, $payment_method ) ) {
			return self::ERR_CREDIT;
		}

		$raw_inst = $data['installments'] ?? null;
		if ( null !== $raw_inst ) {
			if ( ! is_numeric( $raw_inst ) ) {
				return self::ERR_INSTALLMENTS;
			}
			$inst = (int) $raw_inst;
			if ( $inst < 1 || (float) $raw_inst !== (float) $inst || $inst > $max ) {
				return self::ERR_INSTALLMENTS;
			}
		} elseif ( $has_token || 'credit_card' === $payment_type || 'digital_currency' === $payment_type ) {
			return self::ERR_INSTALLMENTS;
		}

		return null;
	}
}
