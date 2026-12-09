<?php
/**
 * Invoicing module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Invoicing;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Invoicing data at checkout: DNI / CUIT (validated, check digit included) and "I need an A invoice" with the
 * business name. Native classic checkout fields saved by WooCommerce on the order and customer; shown in the order
 * screen, e-mails and the order page. No tables, no external calls, no invoice issuing.
 */
final class InvoicingModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return Config::OPTION_KEY;
	}

	/**
	 * Every context: checkout is a frontend page plus wc-ajax, e-mails are sent from anywhere (admin, cron,
	 * REST). Registration is hooks only; callbacks read the option on checkout only.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		unset( $context );
		return true;
	}

	/**
	 * Registers hooks only (no I/O).
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$fields = new CheckoutFields();

		add_filter( 'woocommerce_checkout_fields', array( $fields, 'fields' ), 10 );
		add_filter( 'woocommerce_checkout_posted_data', array( $fields, 'posted' ) );
		add_action( 'woocommerce_after_checkout_validation', array( $fields, 'validate' ), 10, 2 );
		add_filter( 'woocommerce_email_customer_details_fields', array( $fields, 'email_fields' ), 20, 3 );
		add_filter( 'woocommerce_privacy_remove_order_personal_data_meta', array( $fields, 'privacy_meta' ) );
		add_filter( 'woocommerce_privacy_export_order_personal_data', array( $fields, 'export_order' ), 10, 2 );
		add_filter( 'woocommerce_privacy_export_customer_personal_data', array( $fields, 'export_customer' ), 10, 2 );
		add_filter( 'woocommerce_privacy_erase_personal_data_customer', array( $fields, 'erase_customer' ), 10, 2 );

		$context = new Context();
		if ( $context->is_frontend() ) {
			add_action( 'wp_enqueue_scripts', array( $fields, 'enqueue' ) );
			add_action( 'woocommerce_order_details_after_customer_address', array( $fields, 'order_page' ), 10, 2 );
		}
		if ( $context->is_admin() ) {
			add_filter( 'woocommerce_admin_billing_fields', array( $fields, 'admin_fields' ), 20, 3 );
			SectionRegistry::add( Config::OPTION_KEY, static fn(): string => __( 'Invoicing', 'motored-core' ), array( Config::class, 'settings' ), null, 34 );
		}
	}
}
