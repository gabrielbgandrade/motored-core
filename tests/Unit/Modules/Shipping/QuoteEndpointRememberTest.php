<?php
namespace Motored\Core\Tests\Unit\Modules\Shipping;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Shipping\QuoteEndpoint;
use Motored\Core\Tests\Unit\TestCase;

/**
 * QuoteEndpoint::remember(): the quoted postcode seeds cart/checkout without rewriting an address the customer has.
 */
final class QuoteEndpointRememberTest extends TestCase {

	/**
	 * @param array<string,string> $props Customer getters (without "get_").
	 */
	private function customer( array $props ): \Mockery\MockInterface {
		$customer = \Mockery::mock( 'WC_Customer' );
		foreach ( $props as $prop => $value ) {
			$customer->shouldReceive( 'get_' . $prop )->andReturn( $value );
		}
		$customer->shouldIgnoreMissing();
		$session = \Mockery::mock( 'WC_Session_Handler' );
		$session->shouldReceive( 'has_session' )->andReturn( true );
		$wc           = new \stdClass();
		$wc->customer = $customer;
		$wc->session  = $session;
		Functions\when( 'WC' )->justReturn( $wc );
		return $customer;
	}

	public function test_a_saved_billing_address_is_kept_when_another_postcode_is_quoted(): void {
		$customer = $this->customer(
			array(
				'shipping_postcode' => '1425',
				'shipping_state'    => 'C',
				'billing_postcode'  => '1425',
				'billing_address_1' => 'Av. Santa Fe 1234',
				'billing_city'      => 'CABA',
			)
		);
		QuoteEndpoint::remember( '7600', 'B' );
		$customer->shouldHaveReceived( 'set_shipping_postcode' )->with( '7600' );
		$customer->shouldNotHaveReceived( 'set_billing_postcode' );
		$customer->shouldNotHaveReceived( 'set_billing_state' );
		$customer->shouldNotHaveReceived( 'set_billing_city' );
		$this->addToAssertionCount( 1 );
	}

	public function test_a_billing_location_set_by_a_previous_quote_follows(): void {
		$customer = $this->customer(
			array(
				'shipping_postcode' => '1425',
				'shipping_state'    => 'C',
				'billing_postcode'  => '1425',
				'billing_address_1' => '',
				'billing_city'      => '',
			)
		);
		QuoteEndpoint::remember( '7600', 'B' );
		$customer->shouldHaveReceived( 'set_billing_postcode' )->with( '7600' );
		$customer->shouldHaveReceived( 'set_billing_state' )->with( 'B' );
		$this->addToAssertionCount( 1 );
	}

	public function test_an_empty_billing_postcode_is_filled(): void {
		$customer = $this->customer(
			array(
				'shipping_postcode' => '',
				'shipping_state'    => '',
				'billing_postcode'  => '',
				'billing_address_1' => '',
				'billing_city'      => '',
			)
		);
		QuoteEndpoint::remember( '1900', 'B' );
		$customer->shouldHaveReceived( 'set_billing_postcode' )->with( '1900' );
		$this->addToAssertionCount( 1 );
	}

	public function test_the_same_postcode_with_a_session_writes_nothing(): void {
		$customer = $this->customer(
			array(
				'shipping_postcode' => '1425',
				'shipping_state'    => 'C',
				'billing_postcode'  => '1425',
			)
		);
		QuoteEndpoint::remember( '1425', 'C' );
		$customer->shouldNotHaveReceived( 'save' );
		$this->addToAssertionCount( 1 );
	}
}
