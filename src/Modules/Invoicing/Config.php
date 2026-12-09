<?php
/**
 * Invoicing module configuration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Invoicing;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_invoicing` (autoload=false).
 */
final class Config {

	public const OPTION_KEY = 'invoicing';

	/**
	 * Checkout data keys. WooCommerce stores `billing_*` checkout fields without a setter as order meta
	 * `_billing_*` and as customer meta `billing_*`, and the next checkout reads them back.
	 */
	public const FIELD_TAX_ID   = 'billing_motored_tax_id';
	public const FIELD_INVOICE  = 'billing_motored_invoice_a';
	public const FIELD_BUSINESS = 'billing_motored_business_name';

	public const DEFAULTS = array(
		'enabled'        => 'yes',
		'require_tax_id' => 'yes',
		'invoice_a'      => 'yes',
	);

	/**
	 * Whether the checkout asks for the DNI / CUIT.
	 */
	public static function enabled(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'enabled' );
	}

	/**
	 * Whether the DNI / CUIT is required.
	 */
	public static function required(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'require_tax_id' );
	}

	/**
	 * Whether the checkout offers "I need an A invoice".
	 */
	public static function offers_invoice_a(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'invoice_a' );
	}

	/**
	 * Order meta key of a checkout field.
	 *
	 * @param string $field One of the FIELD_* constants.
	 */
	public static function meta( string $field ): string {
		return '_' . $field;
	}

	/**
	 * Settings of WooCommerce > Settings > Motored > Invoicing.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function settings(): array {
		return array(
			array(
				'title' => __( 'Invoicing data', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'The checkout asks for the customer\'s DNI or CUIT and offers "I need an A invoice" (business name + CUIT). The data is saved on the order and shown in the order screen and e-mails. Invoices are not issued here.', 'motored-core' ),
				'id'    => 'motored_invoicing_title',
			),
			array(
				'title'    => __( 'Ask for DNI or CUIT', 'motored-core' ),
				'id'       => 'motored_invoicing[enabled]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Required', 'motored-core' ),
				'desc'     => __( 'The order cannot be placed without a valid DNI or CUIT.', 'motored-core' ),
				'id'       => 'motored_invoicing[require_tax_id]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['require_tax_id'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Offer A invoice', 'motored-core' ),
				'desc'     => __( 'Show "I need an A invoice"; when ticked the customer must give a valid CUIT and the business name.', 'motored-core' ),
				'id'       => 'motored_invoicing[invoice_a]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['invoice_a'],
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_invoicing_title',
			),
		);
	}
}
