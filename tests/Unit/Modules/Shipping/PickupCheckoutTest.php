<?php
namespace Motored\Core\Tests\Unit\Modules\Shipping;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Shipping\PickupCheckout;
use Motored\Core\Tests\Unit\TestCase;

final class PickupCheckoutTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\stubTranslationFunctions();
		Functions\when( 'sanitize_text_field' )->alias( 'trim' );
		Functions\when( 'wp_unslash' )->returnArg();
		$_POST = array();
	}

	protected function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	public function test_is_pickup_recognizes_local_pickup_methods(): void {
		$this->assertTrue( PickupCheckout::is_pickup( array( 'local_pickup:3' ) ) );
		$this->assertTrue( PickupCheckout::is_pickup( array( 'pickup_location:0' ) ) );
		$this->assertTrue( PickupCheckout::is_pickup( array( 'legacy_local_pickup:1' ) ) );
		$this->assertTrue( PickupCheckout::is_pickup( array( 'local_pickup:3', 'pickup_location:1' ) ) );

		$this->assertFalse( PickupCheckout::is_pickup( array() ) );
		$this->assertFalse( PickupCheckout::is_pickup( array( 'flat_rate:1' ) ) );
		$this->assertFalse( PickupCheckout::is_pickup( array( 'local_pickup:3', 'flat_rate:1' ) ) );
	}

	public function test_relax_makes_street_apt_and_city_optional_while_keeping_postcode_and_state(): void {
		$fields = array(
			'billing' => array(
				'billing_postcode'  => array( 'required' => true ),
				'billing_state'     => array( 'required' => true ),
				'billing_address_1' => array( 'required' => true ),
				'billing_address_2' => array( 'required' => true ),
				'billing_city'      => array( 'required' => true ),
			),
		);

		$out = PickupCheckout::relax( $fields );

		$this->assertFalse( $out['billing']['billing_address_1']['required'] );
		$this->assertFalse( $out['billing']['billing_address_2']['required'] );
		$this->assertFalse( $out['billing']['billing_city']['required'] );
		$this->assertTrue( $out['billing']['billing_postcode']['required'] );
		$this->assertTrue( $out['billing']['billing_state']['required'] );
	}

	public function test_on_process_pickup_without_invoice_skips_shipping_and_relaxes_billing_address(): void {
		$_POST['shipping_method'] = array( 'local_pickup:3' );

		( new PickupCheckout() )->on_process();

		$this->assertSame( 99, has_filter( 'woocommerce_cart_needs_shipping_address', '__return_false' ) );
		$this->assertSame( 99, has_filter( 'woocommerce_checkout_fields', array( PickupCheckout::class, 'relax' ) ) );
	}

	public function test_on_process_pickup_with_invoice_a_skips_shipping_and_relaxes_billing_address(): void {
		$_POST['shipping_method']           = array( 'local_pickup:3' );
		$_POST['billing_motored_invoice_a'] = '1';

		( new PickupCheckout() )->on_process();

		$this->assertSame( 99, has_filter( 'woocommerce_cart_needs_shipping_address', '__return_false' ) );
		$this->assertSame( 99, has_filter( 'woocommerce_checkout_fields', array( PickupCheckout::class, 'relax' ) ) );
	}

	public function test_on_process_flat_rate_registers_no_pickup_filters(): void {
		$_POST['shipping_method'] = array( 'flat_rate:1' );

		( new PickupCheckout() )->on_process();

		$this->assertFalse( has_filter( 'woocommerce_cart_needs_shipping_address', '__return_false' ) );
		$this->assertFalse( has_filter( 'woocommerce_checkout_fields', array( PickupCheckout::class, 'relax' ) ) );
	}
}
