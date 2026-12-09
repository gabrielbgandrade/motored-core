<?php
namespace Motored\Core\Tests\Unit\Modules\Invoicing;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Motored\Core\Modules\Invoicing\CheckoutFields;
use Motored\Core\Modules\Invoicing\Config;
use Motored\Core\Modules\Invoicing\InvoicingModule;
use Motored\Core\Modules\Invoicing\TaxId;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class InvoicingTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
	}

	public function test_dni_is_seven_or_eight_digits_whatever_the_punctuation(): void {
		$this->assertSame( TaxId::DNI, TaxId::kind( '30.123.456' ) );
		$this->assertSame( TaxId::DNI, TaxId::kind( '5 123 456' ) );
		$this->assertSame( '30.123.456', TaxId::format( '30123456' ) );
		foreach ( array( '', '123456', '0000000', '123456789', 'abc', array() ) as $i => $bad ) {
			$this->assertSame( '', TaxId::kind( $bad ), (string) $i );
		}
	}

	public function test_cuit_needs_a_known_prefix_and_the_check_digit(): void {
		$this->assertSame( TaxId::CUIT, TaxId::kind( '20-12345678-6' ) );
		$this->assertSame( TaxId::CUIT, TaxId::kind( '30712345671' ), 'company' );
		$this->assertSame( '20-12345678-6', TaxId::format( '20123456786' ) );
		$this->assertSame( '', TaxId::kind( '20-12345678-0' ), 'wrong check digit' );
		$this->assertSame( '', TaxId::kind( '99-12345678-6' ), 'unknown prefix' );
		$this->assertSame( 'abc', TaxId::format( ' abc ' ), 'unknown values stay as typed' );
	}

	public function test_posted_data_keeps_digits_and_drops_the_business_name_without_an_a_invoice(): void {
		$out = ( new CheckoutFields() )->posted(
			array(
				Config::FIELD_TAX_ID   => '20-12345678-6',
				Config::FIELD_INVOICE  => '',
				Config::FIELD_BUSINESS => 'Motos SRL',
			)
		);
		$this->assertSame( '20123456786', $out[ Config::FIELD_TAX_ID ] );
		$this->assertSame( '', $out[ Config::FIELD_INVOICE ] );
		$this->assertSame( '', $out[ Config::FIELD_BUSINESS ] );

		$out = ( new CheckoutFields() )->posted(
			array(
				Config::FIELD_TAX_ID   => '30712345671',
				Config::FIELD_INVOICE  => 1,
				Config::FIELD_BUSINESS => ' Motos SRL ',
			)
		);
		$this->assertSame( '1', $out[ Config::FIELD_INVOICE ] );
		$this->assertSame( 'Motos SRL', $out[ Config::FIELD_BUSINESS ] );
	}

	public function test_validation_messages(): void {
		$this->assertSame( array(), CheckoutFields::errors( array( Config::FIELD_TAX_ID => '30123456' ) ), 'DNI ok' );
		$this->assertSame( array(), CheckoutFields::errors( array( Config::FIELD_TAX_ID => '' ) ), 'empty: WooCommerce reports required' );
		$this->assertArrayHasKey( Config::FIELD_TAX_ID, CheckoutFields::errors( array( Config::FIELD_TAX_ID => '1234' ) ) );

		$a = CheckoutFields::errors(
			array(
				Config::FIELD_TAX_ID   => '30123456',
				Config::FIELD_INVOICE  => '1',
				Config::FIELD_BUSINESS => '',
			)
		);
		$this->assertSame( array( Config::FIELD_TAX_ID, Config::FIELD_BUSINESS ), array_keys( $a ), 'A invoice needs CUIT + business name' );
		$this->assertSame(
			array(),
			CheckoutFields::errors(
				array(
					Config::FIELD_TAX_ID   => '30712345671',
					Config::FIELD_INVOICE  => '1',
					Config::FIELD_BUSINESS => 'Motos SRL',
				)
			)
		);
	}

	public function test_checkout_fields_follow_the_settings(): void {
		$fields = ( new CheckoutFields() )->fields( array( 'billing' => array() ) );
		$this->assertTrue( $fields['billing'][ Config::FIELD_TAX_ID ]['required'] );
		$this->assertSame( 'checkbox', $fields['billing'][ Config::FIELD_INVOICE ]['type'] );
		$this->assertArrayHasKey( Config::FIELD_BUSINESS, $fields['billing'] );

		Options::update(
			Config::OPTION_KEY,
			array(
				'enabled'        => 'yes',
				'require_tax_id' => 'no',
				'invoice_a'      => 'no',
			)
		);
		$fields = ( new CheckoutFields() )->fields( array( 'billing' => array() ) );
		$this->assertFalse( $fields['billing'][ Config::FIELD_TAX_ID ]['required'] );
		$this->assertArrayNotHasKey( Config::FIELD_INVOICE, $fields['billing'] );

		Options::update( Config::OPTION_KEY, array( 'enabled' => 'no' ) );
		$this->assertSame( array( 'billing' => array() ), ( new CheckoutFields() )->fields( array( 'billing' => array() ) ), 'off = untouched' );
	}

	public function test_privacy_erases_the_tax_id_and_business_name(): void {
		$meta = ( new CheckoutFields() )->privacy_meta( array() );
		$this->assertSame( 'text', $meta['_billing_motored_tax_id'] );
		$this->assertSame( 'text', $meta['_billing_motored_business_name'] );
	}

	public function test_module_registers_hooks_by_context(): void {
		$module = new InvoicingModule();
		$this->assertSame( 'invoicing', $module->id() );
		$this->assertTrue( $module->should_load( new Context() ) );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Filters\expectAdded( 'woocommerce_checkout_fields' )->once();
		Filters\expectAdded( 'woocommerce_checkout_posted_data' )->once();
		Actions\expectAdded( 'woocommerce_after_checkout_validation' )->once();
		Filters\expectAdded( 'woocommerce_email_customer_details_fields' )->once();
		Actions\expectAdded( 'wp_enqueue_scripts' )->once();
		Actions\expectAdded( 'woocommerce_order_details_after_customer_address' )->once();
		Filters\expectAdded( 'woocommerce_admin_billing_fields' )->never();
		$module->register();
	}
}
