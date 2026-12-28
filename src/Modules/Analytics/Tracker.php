<?php
/**
 * Registers the browser bridge and its allowlisted runtime configuration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Modules\BikePages\PostType;
use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Modules\CatalogFilters\FilterState;

defined( 'ABSPATH' ) || exit;

/**
 * Theme-independent browser tracking, with no external HTTP in PHP storefront requests.
 */
final class Tracker {

	private const BRIDGE = 'motored-analytics';
	private const SCRIPT = 'motored-analytics-umami';
	// URL-derived page context only (safe on cached pages): sort, page and ?moto= come from the request URL.
	private const PUBLIC_EVENTS = array( 'view_item_list', 'view_item', 'view_out_of_stock', 'search', 'search_no_results', 'result_count', 'bike_page_view', 'compatibility_search', 'catalog_sort', 'catalog_paginate' );

	/**
	 * Whether this request was made private before headers were sent.
	 *
	 * @var bool
	 */
	private static bool $private_document = false;

	/**
	 * Hook HTML storefront requests only.
	 */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'response_policy' ), 99 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'wp_print_footer_scripts', array( self::class, 'attach_events' ), 5 );
	}

	/**
	 * Keep raw HTTP referrer paths out of the separate collector while retaining native WooCommerce
	 * same-origin cart and undo referrers.
	 * Full-page cache must bypass auth, WooCommerce session and privacy/consent variants upstream.
	 */
	public static function response_policy(): void {
		$options = Settings::get();
		if ( ! self::is_document() || null === Settings::destination( $options ) || ! self::has_browser_tracking( $options ) || headers_sent() ) {
			return;
		}
		$vary = array( 'X-Requested-With' );
		if ( 'yes' === $options['respect_dnt'] ) {
			$vary[] = 'DNT';
		}
		if ( 'yes' === $options['respect_gpc'] ) {
			$vary[] = 'Sec-GPC';
		}
		header( 'Vary: ' . implode( ', ', $vary ), false );
		$allowed = Eligibility::allows();
		if ( self::is_private() || ! $allowed || self::is_fragment() ) {
			self::private_response();
			self::$private_document = true;
		}
		if ( ! $allowed || self::is_fragment() ) {
			return;
		}
		foreach ( headers_list() as $header ) {
			if ( preg_match( '/^Referrer-Policy:\s*(no-referrer|same-origin|strict-origin|origin|origin-when-cross-origin|strict-origin-when-cross-origin)\s*$/i', $header ) ) {
				return;
			}
		}
		header( 'Referrer-Policy: strict-origin-when-cross-origin' );
	}

	/**
	 * Output the local bridge only; the official registered script is never printed by WP.
	 * Shared HTML is for eligible guests only. Purge it when analytics configuration changes.
	 */
	public static function enqueue(): void {
		$options = Settings::get();
		if ( ! self::is_document() || self::is_fragment() || ! Eligibility::allows() ) {
			return;
		}
		$target = Settings::destination( $options );
		if ( null === $target || ! self::has_browser_tracking( $options ) ) {
			return;
		}

		$args = array(
			'strategy'  => 'defer',
			'in_footer' => true,
		);
		// phpcs:ignore WordPress.WP.EnqueuedResourceParameters.MissingVersion -- The operator owns the collector's script and cache policy; it is never enqueued.
		wp_register_script( self::SCRIPT, $target['script'], array(), null, $args );
		wp_register_script( self::BRIDGE, MOTORED_CORE_URL . 'assets/js/analytics.js', array(), \Motored\Core\Support\Assets::version( 'assets/js/analytics.js' ), $args );
		wp_enqueue_script( self::BRIDGE );
		$config = wp_json_encode(
			array(
				'route'       => self::route(),
				'page'        => self::page_context(),
				'preview'     => Eligibility::PREVIEW_KEYS,
				'dnt'         => 'yes' === $options['respect_dnt'],
				'gpc'         => 'yes' === $options['respect_gpc'],
				'cookie'      => Eligibility::PRIVACY_COOKIE,
				'id'          => self::SCRIPT . '-js',
				'target'      => $target,
				'pageviews'   => 'yes' === $options['pageviews'],
				'performance' => 'yes' === $options['performance'],
				'utm'         => 'yes' === $options['preserve_utm'],
				'domains'     => Eligibility::domains( $options['domains'] ),
				'schemas'     => (object) self::browser_schemas( $options ),
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( is_string( $config ) ) {
			wp_add_inline_script( self::BRIDGE, 'window.motoredAnalyticsConfig=' . $config . ';', 'before' );
		}
	}

	/**
	 * Commercial page context is derived from WordPress conditionals.
	 *
	 * @return array{type:string,product?:int}
	 */
	private static function page_context(): array {
		if ( is_product() ) {
			$post = get_queried_object();
			if ( $post instanceof \WP_Post && 'publish' === $post->post_status && '' === $post->post_password ) {
				return array(
					'type'    => 'product',
					'product' => $post->ID,
				);
			}
		}
		$type = match ( true ) {
			is_singular( array( PostType::POST_TYPE, SizePages::POST_TYPE ) ), is_tax( PostType::BRAND_TAXONOMY ) => 'bike',
			is_search() => 'search',
			is_shop(), is_product_taxonomy() => 'catalog',
			is_cart() => 'cart',
			is_checkout() => 'checkout',
			is_account_page() => 'account',
			is_front_page() => 'home',
			default => 'other',
		};
		return array( 'type' => $type );
	}

	/**
	 * Attach request-local buffered events, not transaction schemas or data.
	 * Events on cacheable public pages must describe only public page context (never visitor state).
	 */
	public static function attach_events(): void {
		if ( ! wp_script_is( self::BRIDGE, 'enqueued' ) || ! class_exists( Events::class ) ) {
			return;
		}
		$events = Events::drain();
		if ( ! self::$private_document ) {
			$events = array_values( array_filter( $events, static fn( array $event ): bool => in_array( $event['name'], self::PUBLIC_EVENTS, true ) ) );
		}
		foreach ( $events as &$event ) {
			$event['data'] = (object) $event['data'];
		}
		unset( $event );
		if ( $events ) {
			$json = wp_json_encode( $events, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
			if ( is_string( $json ) ) {
				wp_add_inline_script( self::BRIDGE, 'window.motoredAnalyticsEvents=' . $json . ';', 'before' );
			}
		}
	}

	/**
	 * Pick only active browser event schemas; omit server events even if their group is enabled.
	 *
	 * @param array<string,string> $options Settings.
	 * @return array<string,array{required:object,optional:object}>
	 */
	private static function browser_schemas( array $options ): array {
		if ( 'yes' !== $options['custom_events'] || ! class_exists( Events::class ) ) {
			return array();
		}
		$schemas = array();
		foreach ( array_keys( Events::catalog() ) as $name ) {
			$schema = Events::browser_schema( $name );
			if ( null === $schema || 'yes' !== ( $options[ $schema['group'] ] ?? 'no' ) ) {
				continue;
			}
			$schemas[ $name ] = array(
				'required' => (object) $schema['required'],
				'optional' => (object) $schema['optional'],
			);
		}
		return $schemas;
	}

	/**
	 * Is there anything for the browser to track?
	 *
	 * @param array<string,string> $options Settings.
	 */
	private static function has_browser_tracking( array $options ): bool {
		return 'yes' === $options['pageviews'] || 'yes' === $options['performance'] || array() !== self::browser_schemas( $options );
	}

	/**
	 * Only HTML documents, not print/feeds, endpoints, AJAX or background callbacks.
	 */
	private static function is_document(): bool {
		return 'GET' === Eligibility::server( 'REQUEST_METHOD' ) && ! is_feed() && ! is_trackback() &&
			! is_robots() && ! is_favicon() && ! wp_doing_ajax() && ! ( defined( 'WC_DOING_AJAX' ) && WC_DOING_AJAX );
	}

	/**
	 * Filter HTML carries product/count markers, never a tracker config or request-local event queue.
	 */
	private static function is_fragment(): bool {
		return 'XMLHttpRequest' === Eligibility::server( 'HTTP_X_REQUESTED_WITH' );
	}

	/**
	 * Session and authentication variants must not enter shared full-page caches.
	 */
	private static function is_private(): bool {
		if ( is_user_logged_in() || is_cart() || is_checkout() || is_account_page() || is_wc_endpoint_url() ||
			isset( $_COOKIE['woocommerce_items_in_cart'] ) || isset( $_COOKIE['woocommerce_cart_hash'] ) ) {
			return true;
		}
		foreach ( array_keys( $_COOKIE ) as $name ) {
			if ( str_starts_with( (string) $name, 'wp_woocommerce_session_' ) ) {
				return true;
			}
		}
		return WC()->session instanceof \WC_Session_Handler && WC()->session->has_session();
	}

	/**
	 * Navigation paths must be named masks or match a WP-verified public canonical path.
	 * Public catalog views include only deterministic allowlisted commercial params and a scrubbed server title.
	 *
	 * @return array{path:string,url:string,title:string,verified:bool}
	 */
	public static function route(): array {
		$mask = static fn( string $path, string $title = '' ): array => array(
			'path'     => $path,
			'url'      => $path,
			'title'    => $title,
			'verified' => false,
		);
		if ( is_wc_endpoint_url( 'order-received' ) ) {
			return $mask( '/checkout/order-received' );
		}
		if ( is_checkout() || is_wc_endpoint_url( 'order-pay' ) ) {
			return $mask( '/checkout' );
		}
		if ( is_account_page() || is_wc_endpoint_url() ) {
			return $mask( '/account' );
		}
		if ( is_cart() ) {
			return $mask( '/cart' );
		}
		if ( is_search() ) {
			return $mask( '/search', CatalogContext::safe_title( __( 'Search results', 'motored-core' ) . ' | Motored' ) );
		}
		if ( is_404() ) {
			return $mask( '/not-found' );
		}

		$object        = get_queried_object();
		$url           = false;
		$is_catalog    = false;
		$archive_brand = '';
		if ( is_front_page() ) {
			$url = home_url( '/' );
		} elseif ( is_shop() ) {
			$url        = wc_get_page_permalink( 'shop' );
			$is_catalog = true;
		} elseif ( ( is_singular() || is_home() ) && $object instanceof \WP_Post &&
			'publish' === $object->post_status && '' === $object->post_password && is_post_publicly_viewable( $object ) ) {
			$url = get_permalink( $object );
		} elseif ( is_tax() && $object instanceof \WP_Term && is_taxonomy_viewable( $object->taxonomy ) ) {
			$url = get_term_link( $object );
			if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
				$is_catalog    = true;
				$archive_brand = 'product_brand' === $object->taxonomy ? (string) $object->slug : '';
			}
		}
		if ( is_string( $url ) && null === wp_parse_url( $url, PHP_URL_QUERY ) ) {
			$path = wp_parse_url( $url, PHP_URL_PATH );
			if ( is_string( $path ) && strlen( $path ) <= 180 && preg_match( '~\A/(?:[a-z0-9_-]+/)*[a-z0-9_-]*\z~i', $path ) ) {
				$safe_url = $path;
				if ( $is_catalog ) {
					$state = FilterState::from_query();
					$moto  = CatalogContext::validate_moto( $state->moto() );
					$page  = function_exists( 'get_query_var' ) ? max( 1, (int) get_query_var( 'paged' ) ) : 1;
					$query = CatalogContext::safe_query( $state, $moto, $archive_brand, $page );
					if ( '' !== $query ) {
						$safe_url = $path . '?' . $query;
					}
				}
				return array(
					'path'     => $path,
					'url'      => $safe_url,
					'title'    => CatalogContext::current_title(),
					'verified' => true,
				);
			}
		}
		return $mask( '/other' );
	}

	/**
	 * Exclude private decisions and checkout queues from browser and edge caches.
	 */
	private static function private_response(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-control flag.
		}
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
	}
}
