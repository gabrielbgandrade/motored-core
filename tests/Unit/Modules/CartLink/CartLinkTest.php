<?php

namespace Motored\Core\Tests\Unit\Modules\CartLink;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Motored\Core\Integration\WooCommerce\CartLinkHooks;
use Motored\Core\Modules\CartLink\CartLinkModule;
use Motored\Core\Modules\CartLink\Link;
use Motored\Core\Support\Context;
use Motored\Core\Tests\Unit\TestCase;

final class CartLinkTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_hash' )->alias( static fn( string $data ): string => hash_hmac( 'md5', $data, 'salt' ) );
	}

	public function test_link_round_trip_with_coupons(): void {
		$args = Link::args( array( 21 => 1, 298 => 2 ), array( 'VERANO', ' verano ', 'moto10' ) );
		$this->assertSame( '21-1.298-2', $args[ Link::PARAM ] );
		$this->assertSame( 'verano,moto10', $args[ Link::COUPONS ] );
		$this->assertSame( 16, strlen( $args[ Link::SIGNATURE ] ) );

		$this->assertSame(
			array(
				'items'   => array(
					21  => 1,
					298 => 2,
				),
				'coupons' => array( 'verano', 'moto10' ),
			),
			Link::parse( $args[ Link::PARAM ], $args[ Link::COUPONS ], $args[ Link::SIGNATURE ] )
		);
	}

	public function test_link_without_coupons_has_no_coupon_argument(): void {
		$args = Link::args( array( 21 => 3 ), array() );
		$this->assertArrayNotHasKey( Link::COUPONS, $args );
		$this->assertSame( array( 21 => 3 ), Link::parse( $args[ Link::PARAM ], '', $args[ Link::SIGNATURE ] )['items'] ?? null );
	}

	public function test_tampered_or_malformed_links_are_rejected(): void {
		$args = Link::args( array( 21 => 1 ), array( 'verano' ) );
		$this->assertNull( Link::parse( '21-9', 'verano', $args[ Link::SIGNATURE ] ), 'changed quantity' );
		$this->assertNull( Link::parse( '21-1', 'regalo100', $args[ Link::SIGNATURE ] ), 'changed coupon' );
		$this->assertNull( Link::parse( '21-1', 'verano', '' ), 'no signature' );
		$this->assertNull( Link::parse( '', '', Link::sign( '', '' ) ), 'empty cart' );
		$this->assertNull( Link::parse( 'abc', '', Link::sign( 'abc', '' ) ), 'garbage, even when signed' );
		$this->assertNull( Link::parse( '21-0', '', Link::sign( '21-0', '' ) ), 'zero quantity' );
	}

	public function test_quantities_are_capped(): void {
		$args = Link::args( array( 21 => 5000 ), array() );
		$this->assertSame( '21-999', $args[ Link::PARAM ] );
	}

	public function test_failed_link_add_restores_previous_quantity_and_custom_cart_item_data(): void {
		$linked_product = \Mockery::mock( 'WC_Product' );
		$linked_product->shouldReceive( 'is_purchasable' )->once()->andReturn( true );
		$linked_product->shouldReceive( 'is_in_stock' )->once()->andReturn( true );
		$linked_product->shouldReceive( 'get_max_purchase_quantity' )->once()->andReturn( 5 );
		$linked_product->shouldReceive( 'get_id' )->once()->andReturn( 20 );
		$previous_line = array(
			'key'                => 'old-line-key',
			'product_id'         => 99,
			'variation_id'       => 0,
			'variation'          => array(),
			'quantity'           => 2,
			'data'               => \Mockery::mock( 'WC_Product' ),
			'data_hash'          => 'calculated-hash',
			'line_tax_data'      => array(),
			'line_subtotal'      => 200.0,
			'line_subtotal_tax'  => 0.0,
			'line_total'         => 200.0,
			'line_tax'            => 0.0,
			'engraving'           => 'MOTO',
		);
		$cart = \Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'get_cart' )->twice()->andReturn( array( $previous_line ) );
		$cart->shouldReceive( 'get_applied_coupons' )->once()->andReturn( array( 'oldcoupon' ) );
		$cart->shouldReceive( 'empty_cart' )->once();
		$cart->shouldReceive( 'add_to_cart' )->once()->with( 20, 1 )->andReturn( false );
		$cart->shouldReceive( 'add_to_cart' )->once()->with( 99, 2, 0, array(), array( 'engraving' => 'MOTO' ) )->andReturn( 'restored-line-key' );
		$cart->shouldReceive( 'apply_coupon' )->once()->with( 'oldcoupon' )->andReturn( true );
		Functions\expect( 'WC' )->twice()->andReturn( (object) array( 'cart' => $cart ) );
		Functions\expect( 'wc_get_product' )->once()->with( 20 )->andReturn( $linked_product );

		$this->assertSame( 0, CartLinkHooks::fill( array( 20 => 1 ), array() ) );
	}

	public function test_module_loads_on_the_storefront_only_and_registers_its_hooks(): void {
		$module = new CartLinkModule();
		$this->assertSame( 'cart_link', $module->id() );

		Functions\when( 'is_admin' )->justReturn( true );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		$this->assertFalse( $module->should_load( new Context() ), 'admin' );

		Functions\when( 'is_admin' )->justReturn( false );
		$this->assertTrue( $module->should_load( new Context() ) );

		Actions\expectAdded( 'template_redirect' )->once();
		Actions\expectAdded( 'wp_enqueue_scripts' )->once();
		Actions\expectAdded( 'woocommerce_proceed_to_checkout' )->once();
		$module->register();
	}
}
