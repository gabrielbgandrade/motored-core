<?php
/**
 * Read-only view of the Mercado Pago Checkout Pro gateway settings (option keys read in the MP plugin 8.10.2 source; runtime unverified, see docs/VERIFY.md).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration\MercadoPago;

defined( 'ABSPATH' ) || exit;

/**
 * Never writes and never calls Mercado Pago code.
 */
final class CheckoutPro {

	public const GATEWAY_ID        = 'woo-mercado-pago-basic';
	public const CUSTOM_GATEWAY_ID = 'woo-mercado-pago-custom';

	/**
	 * Plugin version the preference/metadata adapters were validated against (source read in `reference/`).
	 */
	public const VALIDATED_VERSION = '8.11.1';

	/**
	 * Preference and payment creation endpoints (`PreferencesClient::CREATE_PATH`, `PaymentsClient::CREATE_PATH`) and host.
	 */
	public const PREFERENCE_PATH = '/v1/asgard/preferences';
	public const PAYMENT_PATH    = '/v1/asgard/payments';
	public const API_HOST        = 'api.mercadopago.com';

	/**
	 * Whether the gateway id is supported by PaymentPlans (Checkout Pro or Checkout API).
	 *
	 * @param string $gateway_id Gateway id.
	 */
	public static function supports_gateway( string $gateway_id ): bool {
		return self::GATEWAY_ID === $gateway_id || self::CUSTOM_GATEWAY_ID === $gateway_id;
	}

	/**
	 * Whether the gateway id is Mercado Pago Checkout API (on-page card form).
	 *
	 * @param string $gateway_id Gateway id.
	 */
	public static function is_custom_gateway( string $gateway_id ): bool {
		return self::CUSTOM_GATEWAY_ID === $gateway_id;
	}

	/**
	 * Option holding the store prefix of `external_reference` (`Configs\Store::STORE_ID`); the plugin default is "WC-".
	 */
	public const STORE_ID_OPTION = '_mp_store_identificator';

	/**
	 * Discount, commission (percent) and maximum installments configured in the gateway; null = not readable.
	 *
	 * @return array{discount:?float,commission:?float,installments:?int}
	 */
	public static function settings(): array {
		$raw = get_option( 'woocommerce_' . self::GATEWAY_ID . '_settings', array() );
		$raw = is_array( $raw ) ? $raw : array();

		$number = static fn( string $key ): ?float => isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ? (float) $raw[ $key ] : null;
		// Discount and commission only apply when their "<key>_checkbox" is 'yes' (read in the MP plugin source, VERIFY.md).
		$actionable = static fn( string $key ): float => 'yes' === ( $raw[ $key . '_checkbox' ] ?? '' ) ? (float) ( $number( $key ) ?? 0.0 ) : 0.0;

		$installments = $number( 'installments' );
		if ( null !== $installments && 0.0 === $installments ) {
			$installments = 12.0; // The gateway treats 0 as 12.
		}

		return array(
			'discount'     => $actionable( 'gateway_discount' ),
			'commission'   => $actionable( 'commission' ),
			'installments' => null === $installments ? null : (int) $installments,
		);
	}

	/**
	 * Settings for Mercado Pago Checkout API (`woo-mercado-pago-custom`); read-only.
	 *
	 * @return array{enabled:bool,discount:float,commission:float,wallet_button:bool}
	 */
	public static function custom_settings(): array {
		$raw = get_option( 'woocommerce_' . self::CUSTOM_GATEWAY_ID . '_settings', array() );
		$raw = is_array( $raw ) ? $raw : array();

		$number     = static fn( string $key ): float => isset( $raw[ $key ] ) && is_numeric( $raw[ $key ] ) ? (float) $raw[ $key ] : 0.0;
		$actionable = static fn( string $key ): float => 'yes' === ( $raw[ $key . '_checkbox' ] ?? '' ) ? $number( $key ) : 0.0;

		return array(
			'enabled'       => 'yes' === ( $raw['enabled'] ?? '' ),
			'discount'      => $actionable( 'gateway_discount' ),
			'commission'    => $actionable( 'commission' ),
			'wallet_button' => 'no' !== ( $raw['wallet_button'] ?? 'yes' ),
		);
	}

	/**
	 * Order id inside an `external_reference` ("<store id><order id>", `AbstractTransaction::getExternalReference`), or 0.
	 *
	 * @param string $reference external_reference of the preference.
	 */
	public static function order_id_from_reference( string $reference ): int {
		$prefix = get_option( self::STORE_ID_OPTION, 'WC-' );
		$prefix = is_string( $prefix ) ? $prefix : 'WC-';
		$rest   = '' !== $prefix && 0 === strpos( $reference, $prefix ) ? substr( $reference, strlen( $prefix ) ) : $reference;
		if ( 1 !== preg_match( '/^\D*(\d+)$/', $rest, $match ) ) {
			return 0;
		}
		return (int) $match[1];
	}

	/**
	 * Version of the active Mercado Pago plugin (file header), or null when it is not active. Admin screens only.
	 */
	public static function installed_version(): ?string {
		$active = (array) get_option( 'active_plugins', array() );
		foreach ( $active as $file ) {
			if ( ! is_string( $file ) || ! str_ends_with( $file, '/woocommerce-mercadopago.php' ) ) {
				continue;
			}
			if ( ! function_exists( 'get_plugin_data' ) ) {
				return null;
			}
			$data = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
			return isset( $data['Version'] ) && is_string( $data['Version'] ) && '' !== $data['Version'] ? $data['Version'] : null;
		}
		return null;
	}

	/**
	 * Whether the active plugin is the validated version (false = review the integration; null = plugin not active).
	 */
	public static function version_matches(): ?bool {
		$version = self::installed_version();
		return null === $version ? null : self::VALIDATED_VERSION === $version;
	}

	/**
	 * Payments recorded by the plugin on the order, read from plain order meta (no plugin classes).
	 *
	 * Checkout Pro writes `Mercado Pago - Payment <id>` = "[Date ..]/[Amount ..]/[Payment Type ..]/[Payment Method ..]/[Paid ..]/..."
	 * and, for card payments only, `Mercado Pago - <id> - installments`.
	 * Checkout API and `WebhookNotification` also write order-level keys (`mp_installments`, `mp_transaction_amount`,
	 * `mp_total_paid_amount`, `Payment type`, `Payment method`, `_Mercado_Pago_Payment_IDs`); these fill missing fields
	 * only when a single payment exists on the order (never overwriting per-payment data).
	 *
	 * @param \WC_Order $order Order.
	 * @return list<array{id:string,type:string,method:string,amount:?float,paid:?float,installments:?int}>
	 */
	public static function payments( \WC_Order $order ): array {
		$found           = array();
		$mp_type         = '';
		$mp_method       = '';
		$mp_installments = null;
		$mp_amount       = null;
		$mp_paid         = null;
		$mp_payment_ids  = '';
		$has_custom_meta = false;

		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			$key  = isset( $data['key'] ) && is_string( $data['key'] ) ? $data['key'] : '';
			$val  = $data['value'] ?? null;
			if ( 1 === preg_match( '/^Mercado Pago - Payment (\d+)$/', $key, $m ) ) {
				$found[ $m[1] ]['line'] = is_scalar( $val ) ? (string) $val : '';
			} elseif ( 1 === preg_match( '/^Mercado Pago - (\d+) - installments$/', $key, $m ) && is_numeric( $val ) ) {
				$found[ $m[1] ]['installments'] = (int) $val;
			} elseif ( 'Payment type' === $key && is_scalar( $val ) && '' !== trim( (string) $val ) ) {
				$mp_type         = strtolower( trim( (string) $val ) );
				$has_custom_meta = true;
			} elseif ( 'Payment method' === $key && is_scalar( $val ) && '' !== trim( (string) $val ) ) {
				$mp_method       = strtolower( trim( (string) $val ) );
				$has_custom_meta = true;
			} elseif ( 'mp_installments' === $key && is_numeric( $val ) && (int) $val > 0 ) {
				$mp_installments = (int) $val;
				$has_custom_meta = true;
			} elseif ( 'mp_transaction_amount' === $key && is_numeric( $val ) ) {
				$mp_amount       = (float) $val;
				$has_custom_meta = true;
			} elseif ( 'mp_total_paid_amount' === $key && is_numeric( $val ) ) {
				$mp_paid         = (float) $val;
				$has_custom_meta = true;
			} elseif ( '_Mercado_Pago_Payment_IDs' === $key && is_scalar( $val ) ) {
				$mp_payment_ids = (string) $val;
			}
		}

		$payments = array();
		foreach ( $found as $id => $info ) {
			$line   = (string) ( $info['line'] ?? '' );
			$field  = static function ( string $name ) use ( $line ): ?string {
				return 1 === preg_match( '/\[' . $name . ' ([^\]]*)\]/', $line, $m ) ? trim( $m[1] ) : null;
			};
			$amount = $field( 'Amount' );
			$paid   = $field( 'Paid' );

			$payments[] = array(
				'id'           => (string) $id,
				'type'         => (string) ( $field( 'Payment Type' ) ?? '' ),
				'method'       => (string) ( $field( 'Payment Method' ) ?? '' ),
				'amount'       => null !== $amount && is_numeric( $amount ) ? (float) $amount : null,
				'paid'         => null !== $paid && is_numeric( $paid ) ? (float) $paid : null,
				'installments' => $info['installments'] ?? null,
			);
		}

		if ( $has_custom_meta && 1 === count( $payments ) ) {
			if ( '' === $payments[0]['type'] && '' !== $mp_type ) {
				$payments[0]['type'] = $mp_type;
			}
			if ( '' === $payments[0]['method'] && '' !== $mp_method ) {
				$payments[0]['method'] = $mp_method;
			}
			if ( null === $payments[0]['amount'] && null !== $mp_amount ) {
				$payments[0]['amount'] = $mp_amount;
			}
			if ( null === $payments[0]['paid'] && null !== $mp_paid ) {
				$payments[0]['paid'] = $mp_paid;
			}
			if ( null === $payments[0]['installments'] && null !== $mp_installments ) {
				$payments[0]['installments'] = $mp_installments;
			}
		} elseif ( array() === $payments && ( null !== $mp_amount || null !== $mp_paid ) ) {
			$payment_id = '0';
			if ( preg_match_all( '/\d+/', $mp_payment_ids, $matches ) ) {
				$payment_id = end( $matches[0] );
			}
			$payments[] = array(
				'id'           => $payment_id,
				'type'         => $mp_type,
				'method'       => $mp_method,
				'amount'       => $mp_amount,
				'paid'         => $mp_paid,
				'installments' => $mp_installments,
			);
		}

		return $payments;
	}
}
