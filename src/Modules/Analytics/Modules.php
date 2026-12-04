<?php
/**
 * Server-side Motored module signals for the analytics browser bridge.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Modules\BikePages\PostType;
use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Support\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Browser modules emit completed actions on the same private JS bridge. PHP signals
 * cover resolved landing queries and CartLink, which redirects before rendering HTML.
 */
final class Modules {

	/**
	 * Candidate shipping choice from an explicit native request, compared after calculation.
	 *
	 * @var array<int|string,string>
	 */
	private static array $shipping_before = array();

	/**
	 * Changed Classic shipping method candidates from the native submission.
	 *
	 * @var array<int|string,string>
	 */
	private static array $shipping_requested = array();

	/**
	 * Source of an active Classic shipping request.
	 *
	 * @var string
	 */
	private static string $shipping_source = '';

	/**
	 * Only attach server-side module hooks in their customer contexts.
	 */
	public static function register(): void {
		$options = Settings::get();
		if ( 'yes' !== $options['custom_events'] || 'yes' !== $options['modules'] ) {
			return;
		}
		$context = new Context();
		if ( $context->is_frontend() ) {
			add_action( 'wp', array( self::class, 'landing' ) );
			add_action( 'motored_bike_page_resolved', array( self::class, 'bike_page' ) );
			add_action( 'motored_compat_catalog_resolved', array( self::class, 'compatibility' ), 10, 2 );
			add_action( 'motored_cart_link_restored', array( self::class, 'cart_link_restored' ) );
		} elseif ( $context->is_ajax() && ! $context->is_admin() ) {
			add_action( 'wc_ajax_update_shipping_method', static fn() => self::shipping_request( 'cart' ), 9 );
			add_action( 'woocommerce_checkout_update_order_review', static fn() => self::shipping_request( 'checkout' ), 10, 0 );
			add_action( 'woocommerce_after_calculate_totals', array( self::class, 'shipping_completed' ), 99, 0 );
		} elseif ( $context->is_rest() ) {
			add_action( 'woocommerce_store_api_cart_select_shipping_rate', array( self::class, 'store_shipping_request' ), 10, 2 );
			add_filter( 'rest_request_after_callbacks', array( self::class, 'store_shipping_completed' ), 10, 3 );
		}
	}

	/**
	 * Record a resolved Compatibility catalog query using only its public result count, axle and motorcycle slug.
	 *
	 * @param string $position Validated axis from the Compatibility bar, empty for all.
	 * @param string $moto     Public motorcycle version slug, when resolved.
	 */
	public static function compatibility( string $position, string $moto = '' ): void {
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ! $wp_query->get( 'motored_prime_fits' ) || ! Events::allows( 'modules' ) ) {
			return;
		}
		$position = '' === $position ? 'all' : $position;
		WooCommerce::mark_compatibility( $position, $moto );
		if ( 'XMLHttpRequest' === Eligibility::server( 'HTTP_X_REQUESTED_WITH' ) ) {
			return;
		}
		$data = array(
			'results_count' => max( 0, (int) $wp_query->found_posts ),
			'position'      => $position,
		);
		if ( '' !== $moto ) {
			$data['moto'] = $moto;
		}
		Events::publish( 'compatibility_search', $data );
	}

	/**
	 * Attribute a BikePages view to a published landing post, not to a visitor's saved bike.
	 */
	public static function landing(): void {
		if ( is_singular( SizePages::POST_TYPE ) ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password ) {
				Events::publish(
					'bike_page_view',
					array(
						'page_id'   => $post->ID,
						'page_type' => $post->post_type,
					)
				);
			}
		} elseif ( is_tax( PostType::BRAND_TAXONOMY ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				Events::publish(
					'bike_page_view',
					array(
						'page_id'   => $term->term_id,
						'page_type' => $term->taxonomy,
					)
				);
			}
		}
	}

	/**
	 * A real motorcycle landing rendered its already-resolved public catalog profile.
	 *
	 * @param string $moto Public motorcycle version slug.
	 */
	public static function bike_page( string $moto ): void {
		$post = get_queried_object();
		if ( $post instanceof \WP_Post && PostType::POST_TYPE === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ) {
			Events::publish(
				'bike_page_view',
				array(
					'page_id'   => $post->ID,
					'page_type' => PostType::POST_TYPE,
					'moto'      => $moto,
				)
			);
		}
	}

	/**
	 * Capture only the changed candidates submitted by the native Classic handler. No mutation here.
	 *
	 * @param string $source Cart or Checkout.
	 */
	public static function shipping_request( string $source ): void {
		if ( ! Events::allows( 'modules' ) || ! WC()->session instanceof \WC_Session ) {
			return;
		}
		self::$shipping_before = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		self::$shipping_source = $source;
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Observes WC's selection; WC itself verifies the nonce.
		$methods = isset( $_POST['shipping_method'] ) && is_array( $_POST['shipping_method'] ) ? wc_clean( wp_unslash( $_POST['shipping_method'] ) ) : array();
		foreach ( array_slice( $methods, 0, 8, true ) as $package => $method ) {
			if ( is_string( $method ) && ( self::$shipping_before[ $package ] ?? null ) !== $method ) {
				self::$shipping_requested[ $package ] = $method;
			}
		}
	}

	/**
	 * Capture an explicit Store API choice; ignore an invalid or unselected rate at response time.
	 *
	 * @param int|null $package Package index, or null for all applicable packages.
	 * @param string   $rate    Native rate ID, only compared to the catalog of calculated rates.
	 */
	public static function store_shipping_request( ?int $package, string $rate ): void {
		if ( ! Events::allows( 'modules' ) ) {
			return;
		}
		self::$shipping_source    = 'store_api';
		self::$shipping_requested = array( $package ?? '*' => $rate );
	}

	/**
	 * Store API response confirmation. Never change the response returned by WooCommerce.
	 *
	 * @param mixed            $response Existing response.
	 * @param mixed            $handler  Core handler, unused.
	 * @param \WP_REST_Request $request  Current REST request.
	 * @return mixed
	 */
	public static function store_shipping_completed( mixed $response, mixed $handler, \WP_REST_Request $request ): mixed {
		if ( 'store_api' === self::$shipping_source && str_ends_with( $request->get_route(), '/cart/select-shipping-rate' ) ) {
			if ( $response instanceof \WP_REST_Response && $response->get_status() < 400 ) {
				self::shipping_completed();
			}
			self::$shipping_requested = array();
		}
		return $response;
	}

	/**
	 * Emit only requested rates that survived recalculation and are selected in WooCommerce's session.
	 */
	public static function shipping_completed(): void {
		$requested                = self::$shipping_requested;
		self::$shipping_requested = array();
		if ( ! $requested || ! WC()->session instanceof \WC_Session ) {
			return;
		}
		$chosen   = (array) WC()->session->get( 'chosen_shipping_methods', array() );
		$packages = WC()->shipping()->get_packages();
		foreach ( array_slice( $packages, 0, 8, true ) as $package => $data ) {
			$id   = $requested[ $package ] ?? $requested['*'] ?? null;
			$rate = is_string( $id ) && ( $chosen[ $package ] ?? null ) === $id ? ( $data['rates'][ $id ] ?? null ) : null;
			if ( $rate instanceof \WC_Shipping_Rate ) {
				$method = $rate->get_method_id();
				$pickup = in_array( $method, array( 'local_pickup', 'pickup_location' ), true );
				WooCommerce::buffer(
					'shipping_method_select',
					array(
						'method_type' => $pickup ? 'pickup' : ( in_array( $method, array( 'flat_rate', 'free_shipping' ), true ) ? $method : 'other' ),
						'pickup'      => $pickup,
						'source'      => self::$shipping_source,
					)
				);
			}
		}
	}

	/**
	 * A validated signed link restored one or more lines, then redirects to the cart.
	 *
	 * @param int $count Number of restored lines.
	 */
	public static function cart_link_restored( int $count ): void {
		WooCommerce::buffer( 'cart_link_restore', array( 'items_count' => $count ) );
	}
}
