<?php
/**
 * Minimal WooCommerce runtime (session + cart) for the capture flow tests. Loaded only inside tests that run in a
 * separate process, so the global WC() never leaks into other tests.
 *
 * @package Motored\Core
 */

// phpcs:ignoreFile

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

class WC_Session {
	/** @var array<string,mixed> */
	public array $data = array();
	public string $customer_id = 't_guest';

	public function get( $key, $default_value = null ) {
		return $this->data[ $key ] ?? $default_value;
	}

	public function set( $key, $value ): void {
		$this->data[ $key ] = $value;
	}

	public function get_customer_id() {
		return $this->customer_id;
	}
}

class WC_Product {
	public function __construct( private float $price ) {}

	public function get_price( $context = 'view' ) {
		return $this->price;
	}
}

class WC_Cart {
	/** @var array<string,array<string,mixed>> */
	public array $items = array();

	public function get_cart(): array {
		return $this->items;
	}

	public function get_total( $context = 'view' ) {
		return 0.0; // Not calculated yet: CartHooks sums the lines.
	}

	public function add( int $product_id, int $qty, float $price ): void {
		$this->items[ 'k' . $product_id ] = array(
			'product_id'   => $product_id,
			'variation_id' => 0,
			'quantity'     => $qty,
			'variation'    => array(),
			'data'         => new WC_Product( $price ),
		);
	}
}

final class Motored_Test_WC {
	public static ?Motored_Test_WC $instance = null;
	public WC_Session $session;
	public WC_Cart $cart;

	public function __construct() {
		$this->session = new WC_Session();
		$this->cart    = new WC_Cart();
	}
}

function WC() {
	return Motored_Test_WC::$instance;
}
