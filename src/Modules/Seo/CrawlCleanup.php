<?php
/**
 * Head tag and redundant RSS feed cleanup to eliminate crawl waste without touching MerchantFeed.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Strips unnecessary WordPress/WooCommerce `<head>` metadata (shortlinks, generator, RSD, comment/extra feed discovery)
 * and redirects redundant comment/search/author RSS feeds to clean URLs while preserving `/feed/motored-merchant/`.
 */
final class CrawlCleanup {

	/**
	 * Registers lightweight frontend hooks (zero option reads until `wp` / `template_redirect`).
	 */
	public function register(): void {
		add_action( 'wp', array( $this, 'cleanup_head' ), 15 );
		add_action( 'template_redirect', array( $this, 'redirect_redundant_feeds' ), 2 );
	}

	/**
	 * Removes noisy head tags and redundant feed discovery links when head cleanup is enabled.
	 */
	public function cleanup_head(): void {
		if ( ! Config::enabled() || ! Config::head_cleanup() ) {
			return;
		}
		if ( function_exists( 'remove_action' ) ) {
			remove_action( 'wp_head', 'wp_shortlink_wp_head', 10 );
			remove_action( 'template_redirect', 'wp_shortlink_header', 11 );
			remove_action( 'wp_head', 'wp_generator', 10 );
			remove_action( 'wp_head', 'rsd_link', 10 );
			remove_action( 'wp_head', 'wlwmanifest_link', 10 );
		}
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'feed_links_show_comments_feed', '__return_false' );
		}

		// Suppress per-object/search/author/tag extra RSS links on commercial views where feeds waste crawl budget.
		$drop_extra = ( function_exists( 'is_singular' ) && is_singular( array( 'product', 'motored_bike', 'motored_tire_size' ) ) )
			|| ( function_exists( 'is_search' ) && is_search() )
			|| ( function_exists( 'is_author' ) && is_author() )
			|| ( function_exists( 'is_tax' ) && is_tax( array( 'product_cat', 'product_brand', 'product_tag', 'motored_bike_brand' ) ) )
			|| ( function_exists( 'is_shop' ) && is_shop() );
		if ( $drop_extra && function_exists( 'remove_action' ) ) {
			remove_action( 'wp_head', 'feed_links_extra', 3 );
		}
	}

	/**
	 * Redirects direct hits to redundant RSS feeds (comment feeds, product/bike feeds, search/author feeds) with 301.
	 * Never touches the Google Merchant Center feed (`/feed/motored-merchant/`).
	 */
	public function redirect_redundant_feeds(): void {
		if ( ! function_exists( 'is_feed' ) || ! is_feed() ) {
			return;
		}
		if ( ! Config::enabled() || ! Config::head_cleanup() ) {
			return;
		}
		$target = self::redundant_feed_redirect_target();
		if ( '' === $target ) {
			return;
		}
		if ( function_exists( 'wp_safe_redirect' ) && wp_safe_redirect( $target, 301 ) ) {
			exit;
		}
	}

	/**
	 * Computes the 301 target for redundant RSS feeds, or empty string when the feed should be served normally.
	 */
	public static function redundant_feed_redirect_target(): string {
		$feed = function_exists( 'get_query_var' ) ? sanitize_key( (string) get_query_var( 'feed' ) ) : '';
		if ( MerchantFeed::FEED_SLUG === $feed ) {
			return '';
		}

		$is_comment = function_exists( 'is_comment_feed' ) && is_comment_feed();
		$is_search  = function_exists( 'is_search' ) && is_search();
		$is_author  = function_exists( 'is_author' ) && is_author();
		$is_sing    = function_exists( 'is_singular' ) && is_singular( array( 'product', 'motored_bike', 'motored_tire_size' ) );

		if ( $is_sing ) {
			$pid  = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			$link = $pid > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : '';
			return '' !== $link ? $link : home_url( '/' );
		}
		if ( $is_comment || $is_search || $is_author ) {
			if ( $is_comment && function_exists( 'is_singular' ) && is_singular() && function_exists( 'get_queried_object_id' ) && function_exists( 'get_permalink' ) ) {
				$pid  = (int) get_queried_object_id();
				$link = $pid > 0 ? (string) get_permalink( $pid ) : '';
				if ( '' !== $link ) {
					return $link;
				}
			}
			return home_url( '/' );
		}

		return '';
	}
}
