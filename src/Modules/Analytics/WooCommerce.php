<?php
/**
 * Native WooCommerce storefront and completed-cart instrumentation.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Modules\Compatibility\SizeParser;
use Motored\Core\Support\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Read official cart hooks, not clicks or submitted customer fields.
 */
final class WooCommerce {

	private const BUFFER_KEY       = 'motored_analytics_events';
	private const BUFFER_MAX       = 16;
	private const BUFFER_TTL       = 600;
	private const BROWSER_PURCHASE = 'browser_purchase';

	private const ADD_FRAGMENT = 'template[data-motored-analytics-add]';
	private const ADD_LIMIT    = 8;

	/**
	 * Request-local adds for an opted-in browser fragment delivery, before the response is committed.
	 *
	 * @var list<array<string,int|string>>
	 */
	private static array $ajax_adds = array();

	/**
	 * WooCommerce's native add endpoint has reached its explicit success branch.
	 *
	 * @var bool
	 */
	private static bool $native_add_succeeded = false;

	/**
	 * Quantity changes awaiting a possible matching core add_to_cart hook.
	 *
	 * @var array<string,array{name:string,data:array<string,int|string>}>
	 */
	private static array $pending_quantity = array();

	/** Whether a Store API add request is handling its callback.
	 *
	 * @var bool
	 */
	private static bool $store_add = false;

	/** Count marker for catalog fragments; no URL or terms.
	 *
	 * @var int|null
	 */
	private static ?int $fragment_count = null;

	/**
	 * Sanitized axle for an AJAX Compatibility result, if the real query applied it.
	 *
	 * @var string
	 */
	private static string $fragment_position = '';

	/**
	 * Resolved public motorcycle slug for an AJAX Compatibility result.
	 *
	 * @var string
	 */
	private static string $fragment_moto = '';

	/**
	 * Validated catalog route and dimension context for AJAX fragment swaps.
	 *
	 * @var array<string,string|int|bool>
	 */
	private static array $fragment_context = array();

	/**
	 * Whether the Compatibility module resolved an active motorcycle for the current catalog.
	 *
	 * @var bool
	 */
	private static bool $compatibility_results = false;

	/**
	 * Whether to mark public product links for this document.
	 *
	 * @var bool
	 */
	private static bool $mark_products = false;

	/**
	 * Register only browser and cart contexts. Eligibility is evaluated when each hook runs.
	 */
	public static function register(): void {
		$options = Settings::get();
		if ( 'yes' !== $options['custom_events'] ) {
			return;
		}
		$context = new Context();
		if ( $context->is_frontend() ) {
			add_action( 'wp', array( self::class, 'view' ), 100 );
			add_action( 'template_redirect', array( self::class, 'replay' ), 99 );
			if ( 'yes' === $options['ecommerce'] ) {
				add_action( 'template_redirect', array( self::class, 'commerce_page' ), 100 );
				add_action( 'woocommerce_thankyou', array( self::class, 'thankyou' ), 20 );
			}
			if ( 'yes' === $options['pageviews'] || 'yes' === $options['ecommerce'] || 'yes' === $options['filters'] || 'yes' === $options['modules'] ) {
				add_action( 'template_redirect', array( self::class, 'fragment_headers' ), 98 );
				add_action( 'wp_footer', array( self::class, 'result_marker' ) );
			}
			if ( 'yes' === $options['ecommerce'] || 'yes' === $options['modules'] ) {
				add_action( 'woocommerce_before_shop_loop_item', array( self::class, 'product_marker' ), 11 );
				add_filter( 'render_block_woocommerce/product-image', array( self::class, 'product_image' ), 10, 3 );
			}
		}
		if ( 'yes' === $options['ecommerce'] && ( $context->is_frontend() || $context->is_ajax() || $context->is_rest() ) ) {
			add_action( 'woocommerce_add_to_cart', array( self::class, 'added' ), 30, 4 );
			add_action( 'woocommerce_cart_item_removed', array( self::class, 'removed' ), 30, 2 );
			add_action( 'woocommerce_cart_item_restored', array( self::class, 'restored' ), 30, 2 );
			add_action( 'woocommerce_after_cart_item_quantity_update', array( self::class, 'quantity' ), 30, 4 );
			add_action( 'woocommerce_applied_coupon', static fn() => self::buffer( 'apply_coupon', array() ), 30, 0 );
			add_action( 'woocommerce_removed_coupon', static fn() => self::buffer( 'remove_coupon', array() ), 30, 0 );
			add_action( 'shutdown', array( self::class, 'flush_quantity' ), 5 );
			if ( $context->is_ajax() ) {
				add_action( 'woocommerce_ajax_added_to_cart', array( self::class, 'confirm_native_add' ), 10, 0 );
				add_filter( 'woocommerce_add_to_cart_fragments', array( self::class, 'add_fragment' ), PHP_INT_MAX );
				add_action( 'shutdown', array( self::class, 'flush_ajax_adds' ), 5 );
			}
			if ( $context->is_rest() ) {
				add_filter( 'rest_request_before_callbacks', array( self::class, 'store_route' ), 10, 3 );
				add_filter( 'rest_request_after_callbacks', array( self::class, 'clear_store_route' ) );
			}
		}
	}

	/**
	 * Inspect the final main query without querying products again. Cart events are transferred
	 * later, only when the browser bridge is actually ready to print an eligible HTML page.
	 */
	public static function view(): void {
		if ( ! Eligibility::allows() ) {
			return;
		}
		$fragment            = self::is_fragment();
		$options             = Settings::get();
		$commerce            = 'yes' === $options['ecommerce'];
		self::$mark_products = $commerce || 'yes' === $options['modules'];
		if ( $commerce && ! $fragment && is_product() ) {
			$post    = get_queried_object();
			$product = $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password ? wc_get_product( $post->ID ) : null;
			if ( $product instanceof \WC_Product ) {
				$data = ProductContext::from_product( $product );
				if ( 'yes' !== $options['revenue'] ) {
					unset( $data['price'], $data['currency'] );
				}
				Events::publish( 'view_item', $data );
				if ( false === $data['in_stock'] ) {
					Events::publish( 'view_out_of_stock', $data );
				}
			}
		}

		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query ) {
			return;
		}
		$product_search = is_search() && ( 'product' === $wp_query->get( 'post_type' ) || 'product_query' === $wp_query->get( 'wc_query' ) );
		$list           = is_shop() || is_product_taxonomy();
		if ( ! $list && ! $product_search ) {
			return;
		}
		$results = array( 'results_count' => max( 0, (int) $wp_query->found_posts ) );
		$catalog = CatalogContext::from_query( $wp_query );
		if ( $fragment ) {
			if ( 'yes' === $options['pageviews'] || 'yes' === $options['ecommerce'] || 'yes' === $options['filters'] || 'yes' === $options['modules'] ) {
				$route                  = Tracker::route();
				self::$fragment_count   = $results['results_count'];
				self::$fragment_context = $route + $catalog;
				if ( '' === self::$fragment_position && ! empty( $catalog['position'] ) ) {
					self::$fragment_position = (string) $catalog['position'];
				}
				if ( '' === self::$fragment_moto && ! empty( $catalog['moto'] ) ) {
					self::$fragment_moto = (string) $catalog['moto'];
				}
			}
			return;
		}
		if ( $product_search && Events::allows( 'search' ) ) {
			$raw  = (string) $wp_query->get( 's' );
			$size = self::search_size( $raw );
			$term = self::search_term( $raw );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only source attribution with a fixed allowlist.
			$header = 'header' === ( $_GET['motored_search_source'] ?? '' );
			$data   = array( 'source' => $header ? 'header' : 'search_page' ) + self::search_context( $raw );
			if ( null !== $size ) {
				$data['tire_size'] = $size;
			}
			if ( null !== $term ) {
				$data['search_term'] = $term;
			}
			Events::publish( 'search', $results + $data );
			if ( 0 === $results['results_count'] ) {
				Events::publish( 'search_no_results', $data );
			}
		}
		if ( $list && ! $product_search && Events::allows( 'ecommerce' ) ) {
			$list_data = array_intersect_key(
				$catalog,
				array_flip( array( 'results_count', 'list_type', 'term_id', 'page', 'catalog_type', 'tire_size', 'moto', 'position', 'brand', 'facets' ) )
			);
			Events::publish( 'view_item_list', $list_data );
		}
		if ( Events::allows( 'filters' ) ) {
			$state = FilterState::from_query();
			$sort  = $state->extra()['orderby'] ?? '';
			$page  = (int) $wp_query->get( 'paged' );
			if ( in_array( $sort, array( 'menu_order', 'popularity', 'rating', 'date', 'price', 'price-desc' ), true ) ) {
				Events::publish( 'catalog_sort', array( 'sort' => $sort ) );
			}
			if ( $page > 1 && $page <= (int) $wp_query->max_num_pages ) {
				Events::publish( 'catalog_paginate', array( 'page' => $page ) );
			}
			$count = (int) ( $catalog['facets_count'] ?? 0 );
			if ( $count || '' !== (string) ( $catalog['moto'] ?? '' ) ) {
				$rc_data                    = array_intersect_key(
					$catalog,
					array_flip( array( 'results_count', 'facets_count', 'catalog_type', 'tire_size', 'moto', 'position', 'brand', 'facets', 'page' ) )
				);
				$rc_data['with_motorcycle'] = ! empty( $catalog['moto'] );
				Events::publish( 'result_count', $rc_data );
			}
		}
	}

	/**
	 * The cart and checkout view must follow any prior completed mutations replayed on this document.
	 */
	public static function commerce_page(): void {
		if ( 'GET' !== Eligibility::server( 'REQUEST_METHOD' ) || self::is_fragment() || ! ( is_cart() || ( is_checkout() && ! is_wc_endpoint_url() ) ) ||
			! Events::allows( 'ecommerce' ) ) {
			return;
		}
		$cart = WC()->cart;
		$data = $cart instanceof \WC_Cart ? array( 'total_quantity' => (int) $cart->get_cart_contents_count() ) : array();
		if ( is_cart() || ! empty( $data['total_quantity'] ) ) {
			Events::publish( is_cart() ? 'view_cart' : 'begin_checkout', $data );
		}
	}

	/**
	 * Emit a single non-monetary purchase event in the buyer's session on order-received.
	 *
	 * @param int $order_id Order ID from woocommerce_thankyou.
	 */
	public static function thankyou( int $order_id ): void {
		try {
			if ( $order_id < 1 || 'GET' !== Eligibility::server( 'REQUEST_METHOD' ) || self::is_fragment() ||
				! is_wc_endpoint_url( 'order-received' ) || ! Events::allows( 'ecommerce' ) ||
				null === Settings::destination( Settings::get() ) ) {
				return;
			}
			$order = wc_get_order( $order_id );
			if ( ! $order instanceof \WC_Order || ! TransactionData::commerce_order( $order ) || ! TransactionData::paid( $order ) ) {
				return;
			}
			if ( array() !== TransactionJournal::read( $order, self::BROWSER_PURCHASE ) ) {
				return;
			}
			$payload = TransactionData::browser_purchase( $order );
			if ( null === $payload ) {
				return;
			}
			$lock = TransactionJournal::claim( $order_id, self::BROWSER_PURCHASE );
			if ( null === $lock ) {
				return;
			}
			try {
				$locked_order = clone $order;
				if ( array() !== TransactionJournal::read( $locked_order, self::BROWSER_PURCHASE ) ) {
					return;
				}
				if ( ! TransactionJournal::write( $locked_order, self::BROWSER_PURCHASE, array( 'queued' => true ) ) ) {
					return;
				}
				Events::publish( 'purchase', $payload );
			} finally {
				delete_option( $lock );
			}
		} catch ( \Throwable $error ) {
			return;
		}
	}

	/**
	 * Public catalog documents and AJAX swaps have different analytics markup. Never cache a fragment.
	 */
	public static function fragment_headers(): void {
		if ( headers_sent() || ! ( is_shop() || is_product_taxonomy() || self::is_product_search() ) ) {
			return;
		}
		header( 'Vary: X-Requested-With', false );
		if ( self::is_fragment() ) {
			nocache_headers();
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard WP cache constant.
			}
		}
	}

	/**
	 * A main WooCommerce product search rather than an arbitrary WordPress content search.
	 */
	private static function is_product_search(): bool {
		global $wp_query;
		return $wp_query instanceof \WP_Query && is_search() &&
			( 'product' === $wp_query->get( 'post_type' ) || 'product_query' === $wp_query->get( 'wc_query' ) );
	}

	/**
	 * Detect catalog HTML fetched by the existing filter script.
	 */
	private static function is_fragment(): bool {
		return 'XMLHttpRequest' === Eligibility::server( 'HTTP_X_REQUESTED_WITH' );
	}

	/**
	 * Called by Modules only after Compatibility resolves the bar's catalog profile.
	 *
	 * @param string $position Validated axle.
	 * @param string $moto     Public motorcycle slug, when available.
	 */
	public static function mark_compatibility( string $position, string $moto = '' ): void {
		self::$compatibility_results = true;
		self::$fragment_position     = $position;
		self::$fragment_moto         = $moto;
	}

	/**
	 * Give the catalog swap a numeric result count independent of the theme's translated count label.
	 */
	public static function result_marker(): void {
		if ( null !== self::$fragment_count ) {
			$context_json = ! empty( self::$fragment_context ) ? (string) wp_json_encode( self::$fragment_context ) : '';
			printf(
				'<span hidden data-motored-analytics-results="%d" data-motored-analytics-position="%s" data-motored-analytics-moto="%s" data-motored-analytics-context="%s"></span>',
				(int) self::$fragment_count,
				esc_attr( self::$fragment_position ),
				esc_attr( self::$fragment_moto ),
				esc_attr( $context_json )
			);
		}
	}

	/**
	 * Attach an ID marker to the regular WooCommerce loop link without querying products.
	 */
	public static function product_marker(): void {
		global $product;
		if ( self::$mark_products && $product instanceof \WC_Product ) {
			$url  = $product->get_permalink();
			$path = wp_parse_url( $url, PHP_URL_PATH );
			if ( is_string( $path ) && '/' !== $path && null === wp_parse_url( $url, PHP_URL_QUERY ) ) {
				printf(
					'<span hidden data-motored-analytics-product="%d" data-motored-analytics-path="%s" data-motored-analytics-compat="%s"></span>',
					(int) $product->get_id(),
					esc_attr( $path ),
					self::$compatibility_results ? '1' : '0'
				);
			}
		}
	}

	/**
	 * Mark the linked Product Image block used by Product Collection; do not track unlinked images.
	 *
	 * @param string              $html     Existing block output.
	 * @param array<string,mixed> $parsed   Raw block, unused.
	 * @param \WP_Block           $instance Block instance.
	 */
	public static function product_image( string $html, array $parsed, \WP_Block $instance ): string {
		$id = $instance->context['postId'] ?? null;
		if ( self::$mark_products && is_int( $id ) && $id > 0 && get_queried_object_id() !== $id ) {
			$tags = new \WP_HTML_Tag_Processor( $html );
			if ( $tags->next_tag( array( 'tag_name' => 'a' ) ) ) {
				$tags->set_attribute( 'data-motored-analytics-product', (string) $id );
				if ( self::$compatibility_results ) {
					$tags->set_attribute( 'data-motored-analytics-compat', '1' );
				}
				$html = $tags->get_updated_html();
			}
		}
		return $html;
	}

	/**
	 * What a product search asked for: its intent (size, kit, moto, usage, brand-free text), the riding style it named
	 * and the motorcycles the search page offered for it (CatalogFilters\SearchBikeSuggest, same request).
	 *
	 * @param string $raw Raw search query.
	 * @return array<string,string|int>
	 */
	public static function search_context( string $raw ): array {
		$pq   = \Motored\Core\Modules\CatalogFilters\ProductSearch::analyze_query( $raw );
		$hits = \Motored\Core\Modules\CatalogFilters\ProductSearch::bike_hits( $raw );
		$out  = array();
		if ( count( $pq['sizes'] ) >= 2 || ( $pq['wants_kit'] && ( ! empty( $pq['sizes'] ) || ! empty( $pq['partials'] ) ) ) ) {
			$out['search_intent'] = 'kit';
		} elseif ( ! empty( $pq['sizes'] ) || ! empty( $pq['partials'] ) ) {
			$out['search_intent'] = 'size';
		} elseif ( ! empty( $hits ) ) {
			$out['search_intent'] = 'moto';
			$out['moto']          = $hits[0];
		} elseif ( empty( $pq['tokens'] ) && '' !== $pq['usage'] ) {
			$out['search_intent'] = 'usage';
		} else {
			$out['search_intent'] = 'text';
		}
		if ( '' !== $pq['usage'] ) {
			$out['usage'] = $pq['usage'];
		}
		$suggest = \Motored\Core\Modules\CatalogFilters\SearchBikeSuggest::current();
		if ( trim( $raw ) === $suggest['query'] && ! empty( $suggest['models'] ) ) {
			$out['bike_suggestions'] = count( $suggest['models'] );
			if ( ! isset( $out['moto'] ) ) {
				$out['search_intent'] = 'moto';
				$out['moto']          = (string) ( $suggest['models'][0]['versions'][0]['slug'] ?? '' );
			}
		}
		return array_filter( $out, static fn( $v ): bool => '' !== $v );
	}

	/**
	 * Permit only a complete, physically bounded tire-size token; never emit prefixes, arbitrary
	 * SKU-shaped text, or full search queries. The shared parser alone accepts trailing prose.
	 *
	 * @param string $query Search query from WordPress.
	 */
	public static function search_size( string $query ): ?string {
		$query = trim( $query );
		if ( strlen( $query ) > 20 || ! preg_match( '/\A(?:[0-9]{2,3}\/[0-9]{2,3}(?:ZR|VR|VB|R|B|D|-)[0-9]{1,2}|[1-7][.,][0-9]{1,2}(?:R|B|X|-)[0-9]{1,2}|M[HJMNPRSTUV][0-9]{2}(?:ZR|R|B|D|-)[0-9]{1,2})\z/i', $query ) ) {
			return null;
		}
		return SizeParser::canonical( $query );
	}

	/**
	 * Normalize a storefront search term while scrubbing emails, URLs, formulas and phone/ID-like digit sequences.
	 *
	 * @param string $query Raw search input.
	 */
	public static function search_term( string $query ): ?string {
		$term = preg_replace( '/\s+/u', ' ', trim( $query ) );
		if ( ! is_string( $term ) ) {
			return null;
		}
		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $term, 'UTF-8' ) : strlen( $term );
		if ( $length < 2 || $length > 60 ) {
			return null;
		}
		if ( preg_match( '~[\x00-\x1f\x7f<>@]|://|\bwww\.|\A[=+\-@]|\d{7,}|(?:\d[\s._()+-]*){8,}~iu', $term ) !== 0 ) {
			return null;
		}
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $term, 'UTF-8' ) : strtolower( $term );
	}

	/**
	 * Distinguish the Store API adding to an existing line (only emits the quantity hook).
	 *
	 * @param mixed            $response Pre-existing filter result.
	 * @param mixed            $handler  Route handler, unused.
	 * @param \WP_REST_Request $request  REST request.
	 * @return mixed
	 */
	public static function store_route( mixed $response, mixed $handler, \WP_REST_Request $request ): mixed {
		self::$store_add = 'POST' === $request->get_method() && 1 === preg_match( '~\A/wc/store/v[0-9]+/cart/(?:add-item|items)/?\z~', $request->get_route() );
		return $response;
	}

	/**
	 * Clear the Store API classification, including between batch subrequests.
	 *
	 * @param mixed $response REST response.
	 * @return mixed
	 */
	public static function clear_store_route( mixed $response ): mixed {
		self::$store_add = false;
		return $response;
	}

	/**
	 * Completed add (classic, WC Ajax and new Store API lines).
	 *
	 * @param string    $key        Cart item key (never emitted).
	 * @param int       $product_id Parent/simple ID.
	 * @param int|float $quantity   Quantity added, not final line total.
	 * @param int       $variation_id Variation ID or zero.
	 */
	public static function added( string $key, int $product_id, int|float $quantity, int $variation_id ): void {
		// Core calls set_quantity inside add_to_cart for an existing line.
		unset( self::$pending_quantity[ $key ] );
		$data = array(
			'product_id' => $product_id,
			'quantity'   => (int) $quantity,
		);
		if ( $variation_id > 0 ) {
			$data['variation_id'] = $variation_id;
		}
		$cart = WC()->cart;
		if ( $cart instanceof \WC_Cart ) {
			$data += self::line( $cart->get_cart_item( $key ) );
		}
		if ( self::wants_immediate_add() && Events::allows( 'ecommerce' ) && count( self::$ajax_adds ) < self::ADD_LIMIT ) {
			self::$ajax_adds[] = $data;
			return;
		}
		self::buffer( 'add_to_cart', $data );
	}

	/**
	 * A bridge on the originating page opted in to receiving the native success response.
	 */
	private static function wants_immediate_add(): bool {
		return ( wp_doing_ajax() || self::is_native_add() )
			&& 'POST' === Eligibility::server( 'REQUEST_METHOD' )
			&& '1' === Eligibility::server( 'HTTP_X_MOTORED_ANALYTICS_ADD' )
			&& Eligibility::same_origin( true )
			&& 'yes' !== get_option( 'woocommerce_cart_redirect_after_add', 'no' );
	}

	/**
	 * Identify the WooCommerce endpoint without reading untrusted line data.
	 */
	private static function is_native_add(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Exact routing marker, not a mutation.
		return 'add_to_cart' === ( $_GET['wc-ajax'] ?? null );
	}

	/**
	 * Core fires this only for its successful `wc-ajax=add_to_cart` path.
	 */
	public static function confirm_native_add(): void {
		self::$native_add_succeeded = true;
	}

	/**
	 * Append an inert fragment only after the native or generic successful add, never on fragment refresh.
	 *
	 * @param array<string,string> $fragments Existing WooCommerce fragments.
	 * @return array<string,string>
	 */
	public static function add_fragment( array $fragments ): array {
		if ( ! self::$ajax_adds || ( self::is_native_add() && ! self::$native_add_succeeded ) || wc_notice_count( 'error' ) > 0 ) {
			return $fragments;
		}
		$events = array();
		foreach ( self::$ajax_adds as $data ) {
			$clean = Events::normalize( 'add_to_cart', $data );
			if ( null !== $clean && $data['product_id'] > 0 && $data['quantity'] > 0 ) {
				$events[] = $clean;
			}
		}
		$json = wp_json_encode( $events );
		if ( $events && is_string( $json ) ) {
			$fragments[ self::ADD_FRAGMENT ] = '<template data-motored-analytics-add="' . esc_attr( $json ) . '"></template>';
			// The originating browser consumes these via added_to_cart, so they must not be replayed on navigation.
			self::$ajax_adds = array();
		}
		return $fragments;
	}

	/**
	 * If no success fragment was produced, keep the normal bounded replay; skip native failures.
	 */
	public static function flush_ajax_adds(): void {
		if ( ! self::is_native_add() || self::$native_add_succeeded ) {
			foreach ( self::$ajax_adds as $data ) {
				self::buffer( 'add_to_cart', $data );
			}
		}
		self::$ajax_adds = array();
	}

	/**
	 * Completed removal (including a quantity set to zero).
	 *
	 * @param string   $key Cart item key.
	 * @param \WC_Cart $cart Cart instance.
	 */
	public static function removed( string $key, \WC_Cart $cart ): void {
		self::buffer( 'remove_from_cart', self::line( $cart->get_removed_cart_contents()[ $key ] ?? array() ) );
	}

	/**
	 * Completed undo-remove.
	 *
	 * @param string   $key Cart item key.
	 * @param \WC_Cart $cart Cart instance.
	 */
	public static function restored( string $key, \WC_Cart $cart ): void {
		self::buffer( 'restore_cart_item', self::line( $cart->get_cart_item( $key ) ) );
	}

	/**
	 * Completed quantity update; defer until a classic add can replace it.
	 *
	 * @param string    $key Cart item key.
	 * @param int|float $quantity New quantity.
	 * @param int|float $old Previous quantity.
	 * @param \WC_Cart  $cart Cart instance.
	 */
	public static function quantity( string $key, int|float $quantity, int|float $old, \WC_Cart $cart ): void {
		if ( (float) $old === (float) $quantity || ! Events::allows( 'ecommerce' ) ) {
			return;
		}
		$data = self::line( $cart->get_cart_item( $key ) );
		if ( self::$store_add && $quantity > $old ) {
			$data['quantity'] = (int) ( $quantity - $old );
			self::buffer( 'add_to_cart', $data );
		} elseif ( count( self::$pending_quantity ) < self::BUFFER_MAX ) {
			self::$pending_quantity[ $key ] = array(
				'name' => 'update_cart',
				'data' => array(
					'quantity'          => (int) $quantity,
					'previous_quantity' => (int) $old,
				) + $data,
			);
		}
	}

	/**
	 * Write deferred quantities before WooCommerce saves its existing session.
	 */
	public static function flush_quantity(): void {
		foreach ( self::$pending_quantity as $event ) {
			self::buffer( $event['name'], $event['data'] );
		}
		self::$pending_quantity = array();
	}

	/**
	 * Reduce a completed cart mutation to public IDs and counts only.
	 *
	 * @param array<string,mixed> $item Cart line (may include private customizations).
	 * @return array<string,int|string>
	 */
	private static function line( array $item ): array {
		$data = array(
			'product_id' => (int) ( $item['product_id'] ?? 0 ),
			'quantity'   => (int) ( $item['quantity'] ?? 0 ),
		);
		if ( ! empty( $item['variation_id'] ) ) {
			$data['variation_id'] = (int) $item['variation_id'];
		}
		$product = $item['data'] ?? null;
		if ( $product instanceof \WC_Product ) {
			$sku = ProductContext::sku( $product );
			if ( '' !== $sku ) {
				$data['sku'] = $sku;
			}
		}
		return $data;
	}

	/**
	 * Persist a normalized browser event only inside an already active WooCommerce session.
	 *
	 * @param string              $name Event name.
	 * @param array<string,mixed> $data Event properties.
	 */
	public static function buffer( string $name, array $data ): void {
		$schema = Events::catalog()[ $name ] ?? null;
		if ( null === $schema || 'browser' !== $schema['transport'] || ! Events::allows( $schema['group'] ) ) {
			return;
		}
		$session = WC()->session;
		if ( ! $session instanceof \WC_Session || ! method_exists( $session, 'has_session' ) || ! $session->has_session() ) {
			return;
		}
		$clean = Events::normalize( $name, $data );
		if ( null === $clean || ( isset( $clean['product_id'], $clean['quantity'] ) && ( $clean['product_id'] < 1 || $clean['quantity'] < 1 ) ) ) {
			return;
		}
		$buffer   = self::read_buffer( $session );
		$buffer[] = array(
			'time' => time(),
			'name' => $name,
			'data' => $clean,
		);
		$session->set( self::BUFFER_KEY, array_slice( $buffer, -self::BUFFER_MAX ) );
	}

	/**
	 * Transfer completed operations on the next eligible HTML response, not an AJAX HTML swap.
	 * Runs after ordinary template redirects but before the response is rendered.
	 */
	public static function replay(): void {
		if ( headers_sent() || self::is_fragment() || 'GET' !== Eligibility::server( 'REQUEST_METHOD' ) ||
			is_feed() || is_trackback() || is_robots() || is_favicon() || ! Eligibility::allows() || null === Settings::destination( Settings::get() ) ) {
			return;
		}
		$session = WC()->session;
		if ( ! $session instanceof \WC_Session || ! method_exists( $session, 'has_session' ) || ! $session->has_session() || null === $session->get( self::BUFFER_KEY ) ) {
			return;
		}
		$buffer = self::read_buffer( $session );
		$session->__unset( self::BUFFER_KEY );
		if ( $buffer ) {
			nocache_headers();
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard WP cache constant.
			}
		}
		foreach ( $buffer as $event ) {
			Events::publish( $event['name'], $event['data'] );
		}
	}

	/**
	 * Reject expired or malformed entries from the existing session.
	 *
	 * @param \WC_Session $session Active commerce session.
	 * @return list<array{time:int,name:string,data:array<string,mixed>}>
	 */
	private static function read_buffer( \WC_Session $session ): array {
		$entries = $session->get( self::BUFFER_KEY );
		if ( ! is_array( $entries ) ) {
			return array();
		}
		$since  = time() - self::BUFFER_TTL;
		$buffer = array();
		foreach ( array_slice( $entries, -self::BUFFER_MAX ) as $event ) {
			if ( is_array( $event ) && is_int( $event['time'] ?? null ) && $event['time'] >= $since && is_string( $event['name'] ?? null ) && is_array( $event['data'] ?? null ) ) {
				$buffer[] = array(
					'time' => $event['time'],
					'name' => $event['name'],
					'data' => $event['data'],
				);
			}
		}
		return $buffer;
	}
}
