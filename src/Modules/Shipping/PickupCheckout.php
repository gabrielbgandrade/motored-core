<?php
/**
 * Classic checkout with store pickup: no street address asked, and es_AR address labels.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

/**
 * When every chosen shipping method is a local pickup, the street, apartment and city rows are hidden (structural
 * CSS with `:has()` on the shipping method WooCommerce redraws, no script) and not required on the server. Postcode
 * and province stay: they pick the shipping zone the pickup belongs to. An A invoice keeps the full address (the
 * fiscal address goes on it). Browsers without `:has()` show the rows, optional only server side.
 * Also gives the address fields Argentine labels ("Apellido", "Calle y número", "Provincia").
 */
final class PickupCheckout {

	public const STYLE_HANDLE = 'motored-checkout-pickup';

	/**
	 * Billing fields a pickup order does not need.
	 */
	public const PICKUP_OPTIONAL = array( 'billing_address_1', 'billing_address_2', 'billing_city' );

	/**
	 * Registers the hooks (frontend and wc-ajax: the order is placed by `?wc-ajax=checkout`).
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_process', array( $this, 'on_process' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_filter( 'woocommerce_default_address_fields', array( self::class, 'address_labels' ), 20 );
		add_filter( 'woocommerce_get_country_locale', array( self::class, 'country_locale' ), 20 );
	}

	/**
	 * `woocommerce_checkout_process`: runs before WooCommerce reads its fields; a pickup order relaxes the address.
	 */
	public function on_process(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the checkout nonce before this action.
		$methods = isset( $_POST['shipping_method'] ) ? (array) wp_unslash( $_POST['shipping_method'] ) : array();
		$invoice = ! empty( $_POST['billing_motored_invoice_a'] );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( $invoice || ! self::is_pickup( array_map( 'strval', array_map( 'sanitize_text_field', $methods ) ) ) ) {
			return;
		}
		add_filter( 'woocommerce_checkout_fields', array( self::class, 'relax' ), 99 );
	}

	/**
	 * Whether the chosen methods are all local pickups (rate ids "local_pickup:3", "pickup_location:0").
	 *
	 * @param array<int|string,string> $methods Chosen rate ids, one per package.
	 */
	public static function is_pickup( array $methods ): bool {
		if ( empty( $methods ) ) {
			return false;
		}
		$pickup = apply_filters( 'woocommerce_local_pickup_methods', array( 'legacy_local_pickup', 'local_pickup', 'pickup_location' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core filter.
		$pickup = is_array( $pickup ) ? array_map( 'strval', $pickup ) : array( 'local_pickup' );
		foreach ( $methods as $rate ) {
			$method = strtok( (string) $rate, ':' );
			if ( false === $method || ! in_array( $method, $pickup, true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * `woocommerce_checkout_fields` (99, pickup orders only): street, apartment and city not required.
	 *
	 * @param mixed $fields Fields by group.
	 * @return mixed
	 */
	public static function relax( $fields ) {
		if ( ! is_array( $fields ) || ! isset( $fields['billing'] ) || ! is_array( $fields['billing'] ) ) {
			return $fields;
		}
		foreach ( self::PICKUP_OPTIONAL as $key ) {
			if ( isset( $fields['billing'][ $key ] ) && is_array( $fields['billing'][ $key ] ) ) {
				$fields['billing'][ $key ]['required'] = false;
			}
		}
		return $fields;
	}

	/**
	 * `woocommerce_default_address_fields`: Argentine labels instead of WooCommerce's neutral Spanish.
	 *
	 * @param mixed $fields Address fields.
	 * @return mixed
	 */
	public static function address_labels( $fields ) {
		if ( ! is_array( $fields ) ) {
			return $fields;
		}
		foreach ( self::labels() as $key => $props ) {
			if ( isset( $fields[ $key ] ) && is_array( $fields[ $key ] ) ) {
				$fields[ $key ] = array_merge( $fields[ $key ], $props );
			}
		}
		return $fields;
	}

	/**
	 * `woocommerce_get_country_locale`: the Argentine locale renames the state field client side too.
	 *
	 * @param mixed $locale Locales by country.
	 * @return mixed
	 */
	public static function country_locale( $locale ) {
		if ( ! is_array( $locale ) ) {
			return $locale;
		}
		$ar = isset( $locale['AR'] ) && is_array( $locale['AR'] ) ? $locale['AR'] : array();
		foreach ( self::labels() as $key => $props ) {
			$ar[ $key ] = array_merge( isset( $ar[ $key ] ) && is_array( $ar[ $key ] ) ? $ar[ $key ] : array(), $props );
		}
		$locale['AR'] = $ar;
		return $locale;
	}

	/**
	 * Labels and placeholders by address field key.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function labels(): array {
		return array(
			'last_name' => array( 'label' => __( 'Surname', 'motored-core' ) ),
			'address_1' => array(
				'label'       => __( 'Street and number', 'motored-core' ),
				'placeholder' => __( 'Street and number', 'motored-core' ),
			),
			'address_2' => array(
				'label'       => __( 'Floor / Apartment', 'motored-core' ),
				'placeholder' => __( 'Floor / Apartment (optional)', 'motored-core' ),
			),
			'city'      => array( 'label' => __( 'Town / City', 'motored-core' ) ),
			'state'     => array( 'label' => __( 'Province', 'motored-core' ) ),
		);
	}

	/**
	 * `wp_enqueue_scripts`: structural CSS on the checkout only (hides the rows a pickup does not need).
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || ( function_exists( 'is_order_received_page' ) && is_order_received_page() ) ) {
			return;
		}
		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/checkout-pickup.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/checkout-pickup.css' ) );
		StorefrontAssets::inline_when_small( self::STYLE_HANDLE, 'assets/css/checkout-pickup.css' );
	}
}
