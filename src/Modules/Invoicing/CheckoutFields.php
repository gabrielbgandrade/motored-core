<?php
/**
 * DNI / CUIT and "I need an A invoice" on the classic checkout, the order screen, e-mails and the order page.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Invoicing;

use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

/**
 * Native WooCommerce checkout fields in the billing group, so WooCommerce itself saves them on the order
 * (`_billing_motored_*` meta, HPOS-safe) and on the customer (prefilled next time). Validation runs on the server;
 * the business name row is shown only while the A invoice box is ticked, with CSS (`:has()`), no script.
 */
final class CheckoutFields {

	public const STYLE_HANDLE = 'motored-checkout-invoice';
	private const ASSET_VER   = '-inv1';

	/**
	 * `woocommerce_checkout_fields` (10, before the theme lays them out): the fields after the name.
	 *
	 * @param mixed $fields Fields by group.
	 * @return mixed
	 */
	public function fields( $fields ) {
		if ( ! is_array( $fields ) || ! isset( $fields['billing'] ) || ! is_array( $fields['billing'] ) || ! Config::enabled() ) {
			return $fields;
		}
		$fields['billing'][ Config::FIELD_TAX_ID ] = array(
			'type'              => 'text',
			'label'             => __( 'DNI or CUIT', 'motored-core' ),
			'required'          => Config::required(),
			'class'             => array( 'form-row-wide', 'motored-invoice-field', 'motored-invoice-field--tax-id' ),
			'priority'          => 22,
			'autocomplete'      => 'off',
			'maxlength'         => 20, // A pasted CUIT may carry spaces and dashes ("20 - 30123456 - 7").
			'custom_attributes' => array( 'inputmode' => 'numeric' ),
		);
		if ( Config::offers_invoice_a() ) {
			$fields['billing'][ Config::FIELD_INVOICE ]  = array(
				'type'     => 'checkbox',
				'label'    => __( 'I need an A invoice (VAT registered)', 'motored-core' ),
				'required' => false,
				'class'    => array( 'form-row-wide', 'motored-invoice-field', 'motored-invoice-field--invoice-a' ),
				'priority' => 24,
			);
			$fields['billing'][ Config::FIELD_BUSINESS ] = array(
				'type'         => 'text',
				'label'        => __( 'Business name', 'motored-core' ),
				'required'     => false,
				'class'        => array( 'form-row-wide', 'motored-invoice-field', 'motored-invoice-field--business' ),
				'priority'     => 26,
				'autocomplete' => 'organization',
				'maxlength'    => 120,
			);
		}
		return $fields;
	}

	/**
	 * `woocommerce_checkout_posted_data`: the DNI / CUIT is kept as digits; no business name without an A invoice.
	 *
	 * @param mixed $data Posted data.
	 * @return mixed
	 */
	public function posted( $data ) {
		if ( ! is_array( $data ) || ! Config::enabled() ) {
			return $data;
		}
		if ( array_key_exists( Config::FIELD_TAX_ID, $data ) ) {
			$digits                       = TaxId::digits( $data[ Config::FIELD_TAX_ID ] );
			$data[ Config::FIELD_TAX_ID ] = '' !== $digits ? $digits : self::text( $data[ Config::FIELD_TAX_ID ] );
		}
		if ( array_key_exists( Config::FIELD_INVOICE, $data ) ) {
			$wants                          = ! empty( $data[ Config::FIELD_INVOICE ] ) && Config::offers_invoice_a();
			$data[ Config::FIELD_INVOICE ]  = $wants ? '1' : '';
			$data[ Config::FIELD_BUSINESS ] = $wants ? self::text( $data[ Config::FIELD_BUSINESS ] ?? '' ) : '';
		}
		return $data;
	}

	/**
	 * `woocommerce_after_checkout_validation`: a valid DNI / CUIT; an A invoice needs a CUIT and the business name.
	 *
	 * @param mixed $data   Posted data.
	 * @param mixed $errors Errors.
	 */
	public function validate( $data, $errors ): void {
		if ( ! is_array( $data ) || ! $errors instanceof \WP_Error || ! Config::enabled() ) {
			return;
		}
		foreach ( self::errors( $data ) as $field => $message ) {
			$errors->add( 'validation', $message, array( 'id' => $field ) );
		}
	}

	/**
	 * The validation messages of posted data, by field (pure apart from translations).
	 *
	 * @param array<string,mixed> $data Posted data (after posted()).
	 * @return array<string,string>
	 */
	public static function errors( array $data ): array {
		$errors  = array();
		$tax_id  = self::text( $data[ Config::FIELD_TAX_ID ] ?? '' );
		$invoice = ! empty( $data[ Config::FIELD_INVOICE ] );
		if ( $invoice ) {
			if ( ! TaxId::is_cuit( TaxId::digits( $tax_id ) ) ) {
				$errors[ Config::FIELD_TAX_ID ] = __( 'For an A invoice enter the company\'s CUIT: 11 numbers, e.g. 30-71234567-1.', 'motored-core' );
			}
			if ( '' === self::text( $data[ Config::FIELD_BUSINESS ] ?? '' ) ) {
				$errors[ Config::FIELD_BUSINESS ] = __( 'For an A invoice enter the business name.', 'motored-core' );
			}
		} elseif ( '' !== $tax_id && ! TaxId::valid( $tax_id ) ) {
			// WooCommerce already reports an empty required field.
			$errors[ Config::FIELD_TAX_ID ] = __( 'Enter a valid DNI (7 or 8 numbers) or CUIT (11 numbers).', 'motored-core' );
		}
		return $errors;
	}

	/**
	 * `wp_enqueue_scripts`: structural CSS on the checkout only (hides the business name until it applies).
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) || ! Config::enabled() || ! Config::offers_invoice_a() ) {
			return;
		}
		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/checkout-invoice.css', array(), MOTORED_CORE_VERSION . self::ASSET_VER );
		StorefrontAssets::inline_when_small( self::STYLE_HANDLE, 'assets/css/checkout-invoice.css' );
	}

	/**
	 * `woocommerce_admin_billing_fields`: shown and editable in the order screen's billing column.
	 *
	 * @param mixed $fields  Fields keyed without the `billing_` prefix.
	 * @param mixed $order   Order or false.
	 * @param mixed $context view|edit.
	 * @return mixed
	 */
	public function admin_fields( $fields, $order = false, $context = 'edit' ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		$view = 'view' === $context && $order instanceof \WC_Order;
		$data = $view ? self::summary( $order ) : null;

		$fields[ self::admin_key( Config::FIELD_TAX_ID ) ]   = array( 'label' => __( 'DNI or CUIT', 'motored-core' ) ) + ( null !== $data ? array( 'value' => $data['tax_id'] ) : array() );
		$fields[ self::admin_key( Config::FIELD_INVOICE ) ]  = array(
			'label'   => __( 'A invoice', 'motored-core' ),
			'type'    => 'select',
			'options' => array(
				''  => __( 'No', 'motored-core' ),
				'1' => __( 'Yes', 'motored-core' ),
			),
		) + ( null !== $data ? array( 'value' => $data['invoice_a'] ? __( 'Yes', 'motored-core' ) : '' ) : array() );
		$fields[ self::admin_key( Config::FIELD_BUSINESS ) ] = array( 'label' => __( 'Business name', 'motored-core' ) );
		return $fields;
	}

	/**
	 * `woocommerce_email_customer_details_fields`: customer and store e-mails.
	 *
	 * @param mixed $fields        Fields.
	 * @param mixed $sent_to_admin Sent to the store.
	 * @param mixed $order         Order.
	 * @return mixed
	 */
	public function email_fields( $fields, $sent_to_admin = false, $order = null ) {
		unset( $sent_to_admin );
		if ( ! is_array( $fields ) || ! $order instanceof \WC_Order ) {
			return $fields;
		}
		$data = self::summary( $order );
		if ( '' !== $data['tax_id'] ) {
			$fields['motored_tax_id'] = array(
				'label' => self::label( $data['kind'] ),
				'value' => $data['tax_id'],
			);
		}
		if ( $data['invoice_a'] ) {
			$fields['motored_invoice_a'] = array(
				'label' => __( 'A invoice', 'motored-core' ),
				'value' => $data['business'],
			);
		}
		return $fields;
	}

	/**
	 * `woocommerce_order_details_after_customer_address` (billing): order received page and My Account.
	 *
	 * @param mixed $type  billing|shipping.
	 * @param mixed $order Order.
	 */
	public function order_page( $type, $order = null ): void {
		if ( 'billing' !== $type || ! $order instanceof \WC_Order ) {
			return;
		}
		$data = self::summary( $order );
		if ( '' !== $data['tax_id'] ) {
			echo '<p class="motored-invoice motored-invoice--tax-id">' . esc_html( self::label( $data['kind'] ) . ': ' . $data['tax_id'] ) . '</p>';
		}
		if ( $data['invoice_a'] ) {
			echo '<p class="motored-invoice motored-invoice--invoice-a">' . esc_html( __( 'A invoice', 'motored-core' ) . ( '' !== $data['business'] ? ': ' . $data['business'] : '' ) ) . '</p>';
		}
	}

	/**
	 * `woocommerce_privacy_remove_order_personal_data_meta`: erased with the order's personal data.
	 *
	 * @param mixed $meta Meta key => data type.
	 * @return mixed
	 */
	public function privacy_meta( $meta ) {
		if ( ! is_array( $meta ) ) {
			return $meta;
		}
		$meta[ Config::meta( Config::FIELD_TAX_ID ) ]   = 'text';
		$meta[ Config::meta( Config::FIELD_INVOICE ) ]  = 'text';
		$meta[ Config::meta( Config::FIELD_BUSINESS ) ] = 'text';
		return $meta;
	}

	/**
	 * `woocommerce_privacy_export_order_personal_data`: the invoicing data of an order in the personal data export.
	 *
	 * @param mixed $data  Name/value pairs.
	 * @param mixed $order Order.
	 * @return mixed
	 */
	public function export_order( $data, $order ) {
		if ( ! is_array( $data ) || ! $order instanceof \WC_Order ) {
			return $data;
		}
		return array_merge( $data, self::export_pairs( static fn( string $field ) => $order->get_meta( Config::meta( $field ) ) ) );
	}

	/**
	 * `woocommerce_privacy_export_customer_personal_data`: the invoicing data saved on the customer's account.
	 *
	 * @param mixed $data     Name/value pairs.
	 * @param mixed $customer Customer.
	 * @return mixed
	 */
	public function export_customer( $data, $customer ) {
		if ( ! is_array( $data ) || ! $customer instanceof \WC_Customer ) {
			return $data;
		}
		return array_merge( $data, self::export_pairs( static fn( string $field ) => $customer->get_meta( $field ) ) );
	}

	/**
	 * `woocommerce_privacy_erase_personal_data_customer`: WooCommerce erases only its own customer props; the
	 * checkout copies our fields to the account (user meta `billing_motored_*`), so they are removed here.
	 *
	 * @param mixed $response Eraser response.
	 * @param mixed $customer Customer.
	 * @return mixed
	 */
	public function erase_customer( $response, $customer ) {
		if ( ! is_array( $response ) || ! $customer instanceof \WC_Customer ) {
			return $response;
		}
		$erased = false;
		foreach ( self::fields_with_labels() as $field => $label ) {
			if ( '' === self::text( $customer->get_meta( $field ) ) ) {
				continue;
			}
			$customer->delete_meta_data( $field );
			$erased = true;
			/* translators: %s: field name. */
			$response['messages'][] = sprintf( __( 'Removed customer "%s"', 'motored-core' ), $label );
		}
		if ( $erased ) {
			$customer->save();
			$response['items_removed'] = true;
		}
		return $response;
	}

	/**
	 * Export rows of the fields that hold a value.
	 *
	 * @param callable(string):mixed $read Reads one field.
	 * @return list<array{name:string,value:string}>
	 */
	private static function export_pairs( callable $read ): array {
		$pairs = array();
		foreach ( self::fields_with_labels() as $field => $label ) {
			$value = self::text( $read( $field ) );
			if ( '' === $value ) {
				continue;
			}
			if ( Config::FIELD_INVOICE === $field ) {
				$value = __( 'Yes', 'motored-core' );
			} elseif ( Config::FIELD_TAX_ID === $field ) {
				$value = TaxId::format( $value );
			}
			$pairs[] = array(
				'name'  => $label,
				'value' => $value,
			);
		}
		return $pairs;
	}

	/**
	 * Field => label.
	 *
	 * @return array<string,string>
	 */
	private static function fields_with_labels(): array {
		return array(
			Config::FIELD_TAX_ID   => __( 'DNI or CUIT', 'motored-core' ),
			Config::FIELD_INVOICE  => __( 'A invoice', 'motored-core' ),
			Config::FIELD_BUSINESS => __( 'Business name', 'motored-core' ),
		);
	}

	/**
	 * What the order holds, ready to show.
	 *
	 * @param \WC_Order $order Order.
	 * @return array{tax_id:string,kind:string,invoice_a:bool,business:string}
	 */
	public static function summary( \WC_Order $order ): array {
		$raw = $order->get_meta( Config::meta( Config::FIELD_TAX_ID ) );
		return array(
			'tax_id'    => TaxId::format( $raw ),
			'kind'      => TaxId::kind( $raw ),
			'invoice_a' => '' !== self::text( $order->get_meta( Config::meta( Config::FIELD_INVOICE ) ) ),
			'business'  => self::text( $order->get_meta( Config::meta( Config::FIELD_BUSINESS ) ) ),
		);
	}

	/**
	 * "DNI", "CUIT" or "DNI / CUIT".
	 *
	 * @param string $kind TaxId kind.
	 */
	private static function label( string $kind ): string {
		if ( TaxId::DNI === $kind ) {
			return 'DNI';
		}
		return TaxId::CUIT === $kind ? 'CUIT' : __( 'DNI or CUIT', 'motored-core' );
	}

	/**
	 * Key of a checkout field in the admin billing fields (WooCommerce adds `billing_` back).
	 *
	 * @param string $field Checkout field.
	 */
	private static function admin_key( string $field ): string {
		return substr( $field, strlen( 'billing_' ) );
	}

	/**
	 * Scalar to trimmed single-line text.
	 *
	 * @param mixed $value Value.
	 */
	private static function text( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = (string) $value;
		return trim( function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $value ) : $value );
	}
}
