<?php
/**
 * Asynchronous IndexNow instant-indexing submitter (Action Scheduler + Support\Cache; 0 sync HTTP in requests).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Notifies IndexNow-participating search engines (Bing, Yandex, Seznam, Naver) whenever a published product,
 * motorcycle page, tire-size page, page or post is published, updated or removed, debounced in Action Scheduler.
 */
final class IndexNow {

	public const ACTION_SUBMIT    = 'motored_seo_indexnow_submit';
	public const CACHE_BUCKET     = 'seo_indexnow';
	public const PENDING_KEY      = 'pending_urls';
	public const ENDPOINT         = 'https://api.indexnow.org/indexnow';
	public const DEBOUNCE_SECONDS = 60;
	public const MAX_BATCH_URLS   = 500; // IndexNow accepts up to 10,000 per POST; 500 covers a bulk edit without a huge cache value.

	/**
	 * Published post IDs queued during this request, verified and flushed on `shutdown` after meta saves complete.
	 *
	 * @var array<int,true>
	 */
	private static array $pending_publish_ids = array();

	/**
	 * Whether the `shutdown` flush callback is already registered in this request.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * Registers the 404-only virtual verification key route (`/{key}.txt`).
	 */
	public function register_frontend(): void {
		add_action( 'template_redirect', array( $this, 'serve_key_file' ), 1 );
	}

	/**
	 * Registers the Action Scheduler background worker hook.
	 */
	public function register_worker(): void {
		add_action( self::ACTION_SUBMIT, array( $this, 'process_queue' ) );
	}

	/**
	 * Validates an IndexNow key (8–128 ASCII alphanumeric or hyphen characters per IndexNow specification).
	 *
	 * @param string $key Candidate key.
	 */
	public static function is_valid_key( string $key ): bool {
		return 1 === preg_match( '/^[a-zA-Z0-9\-]{8,128}$/', $key );
	}

	/**
	 * Generates a cryptographically secure 32-character hex key.
	 */
	public static function generate_key(): string {
		try {
			return bin2hex( random_bytes( 16 ) );
		} catch ( \Throwable $e ) {
			unset( $e );
			return md5( uniqid( 'motored_indexnow_', true ) );
		}
	}

	/**
	 * Public URL of the virtual key verification file (`https://example.com/{key}.txt`), or '' when unavailable.
	 */
	public static function key_location(): string {
		$key = Config::indexnow_key();
		if ( ! self::is_valid_key( $key ) ) {
			return '';
		}
		return trailingslashit( home_url( '/' ) ) . $key . '.txt';
	}

	/**
	 * Auto-generates and saves an IndexNow key when enabled in settings with an empty key (and no constant defined).
	 */
	public static function on_settings_saved(): void {
		Options::forget( Config::OPTION_KEY );
		if ( ! Config::indexnow_enabled() ) {
			return;
		}
		if ( defined( 'MOTORED_INDEXNOW_KEY' ) && is_string( MOTORED_INDEXNOW_KEY ) && '' !== trim( MOTORED_INDEXNOW_KEY ) ) {
			return;
		}
		if ( self::is_valid_key( Config::indexnow_key() ) ) {
			return;
		}
		Options::update( Config::OPTION_KEY, array( 'indexnow_key' => self::generate_key() ) );
	}

	/**
	 * Serves `/{key}.txt` on 404 requests so IndexNow verifies domain ownership without creating a physical file.
	 * Zero overhead on normal 200 responses.
	 */
	public function serve_key_file(): void {
		if ( ! function_exists( 'is_404' ) || ! is_404() ) {
			return;
		}
		if ( ! Config::enabled() || ! Config::indexnow_enabled() ) {
			return;
		}
		$key = Config::indexnow_key();
		if ( ! self::is_valid_key( $key ) ) {
			return;
		}
		$raw_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '';
		if ( ! self::matches_key_request( $raw_uri, $key, home_url( '/' ) ) ) {
			return;
		}
		if ( function_exists( 'status_header' ) ) {
			status_header( 200 );
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/plain; charset=UTF-8', true );
			header( 'X-Robots-Tag: noindex, nofollow', true );
			header( 'Cache-Control: public, max-age=86400', true );
		}
		echo esc_html( $key );
		exit;
	}

	/**
	 * Checks whether the incoming request path matches the expected `/{key}.txt` path under the site home path.
	 *
	 * @param string $request_uri Raw REQUEST_URI.
	 * @param string $key         Validated IndexNow key.
	 * @param string $home_url    Site home URL.
	 */
	public static function matches_key_request( string $request_uri, string $key, string $home_url ): bool {
		if ( '' === $request_uri || ! self::is_valid_key( $key ) ) {
			return false;
		}
		$req_path  = (string) wp_parse_url( $request_uri, PHP_URL_PATH );
		$home_path = rtrim( (string) wp_parse_url( $home_url, PHP_URL_PATH ), '/' );
		return $req_path === $home_path . '/' . $key . '.txt';
	}

	/**
	 * Queues a URL notification when a managed post is published, updated while published, or unpublished.
	 *
	 * Published transitions are deferred until `shutdown` so per-post SEO/WooCommerce meta saved on `save_post` is
	 * evaluated accurately. Unpublish/trash transitions reconstruct the former published permalink instead of sending
	 * draft query URLs or `__trashed` slugs.
	 *
	 * @param string $new_status New post status.
	 * @param string $old_status Old post status.
	 * @param mixed  $post       Post object.
	 */
	public static function on_post_status_transition( string $new_status, string $old_status, $post ): void {
		if ( ! is_object( $post ) || empty( $post->ID ) || empty( $post->post_type ) ) {
			return;
		}
		if ( ! in_array( (string) $post->post_type, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
			return;
		}
		if ( 'publish' !== $new_status && 'publish' !== $old_status ) {
			return;
		}
		if ( ! Config::enabled() || ! Config::indexnow_enabled() || ! self::is_valid_key( Config::indexnow_key() ) ) {
			return;
		}

		if ( 'publish' === $new_status ) {
			self::$pending_publish_ids[ (int) $post->ID ] = true;
			if ( ! self::$shutdown_registered && function_exists( 'add_action' ) ) {
				self::$shutdown_registered = true;
				add_action( 'shutdown', array( self::class, 'flush_pending_publishes' ), 20 );
			}
			return;
		}

		// Transition from publish to draft/private/trash: notify IndexNow of the former public canonical URL.
		$former = self::former_published_permalink( $post );
		if ( '' !== $former ) {
			self::enqueue_url( $former );
		}
	}

	/**
	 * Verifies and enqueues published posts collected during the request once all `save_post` meta writes finished.
	 */
	public static function flush_pending_publishes(): void {
		$ids                       = array_keys( self::$pending_publish_ids );
		self::$pending_publish_ids = array();
		if ( array() === $ids || ! Config::enabled() || ! Config::indexnow_enabled() || ! self::is_valid_key( Config::indexnow_key() ) ) {
			return;
		}
		$urls = array();
		foreach ( $ids as $pid ) {
			if ( ! self::is_indexable_post( $pid ) ) {
				continue;
			}
			$url = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : '';
			if ( '' !== $url ) {
				$urls[] = $url;
			}
		}
		// One cache write and one Action Scheduler lookup per request, not per post (bulk edits, REST batches).
		self::enqueue_urls( $urls );
	}

	/**
	 * Checks whether a published post is actually indexable before submitting it to IndexNow.
	 *
	 * @param int $pid Post ID.
	 */
	public static function is_indexable_post( int $pid ): bool {
		if ( $pid <= 0 || ! function_exists( 'get_post' ) ) {
			return false;
		}
		$post = get_post( $pid );
		if ( ! is_object( $post ) || 'publish' !== (string) $post->post_status ) {
			return false;
		}
		$post_type = (string) $post->post_type;
		if ( ! in_array( $post_type, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
			return false;
		}
		if ( '' !== trim( (string) $post->post_password ) ) {
			return false;
		}
		if ( 'page' === $post_type ) {
			$excluded = array();
			$garage   = (int) get_option( 'motored_mi_garage_page_id', 0 );
			if ( $garage > 0 ) {
				$excluded[] = $garage;
			}
			if ( function_exists( 'wc_get_page_id' ) ) {
				foreach ( array( 'cart', 'checkout', 'myaccount' ) as $wc_page ) {
					$wc_id = (int) wc_get_page_id( $wc_page );
					if ( $wc_id > 0 ) {
						$excluded[] = $wc_id;
					}
				}
			}
			if ( in_array( $pid, $excluded, true ) ) {
				return false;
			}
		}
		$robots = (string) get_post_meta( $pid, HeadRenderer::META_ROBOTS, true );
		if ( str_contains( $robots, 'noindex' ) ) {
			return false;
		}
		if ( '' !== trim( (string) get_post_meta( $pid, HeadRenderer::META_CANONICAL, true ) ) ) {
			return false;
		}
		if ( in_array( $post_type, array( 'motored_bike', 'motored_tire_size' ), true ) ) {
			return '1' === (string) get_post_meta( $pid, SitemapFilters::INDEXABLE_META, true );
		}
		if ( 'product' === $post_type && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $pid );
			if ( $product instanceof \WC_Product && 'hidden' === $product->get_catalog_visibility() ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Reconstructs the former published canonical URL for a post that just moved out of `publish` (draft/private/trash).
	 *
	 * @param object $post Post object from `transition_post_status`.
	 */
	public static function former_published_permalink( object $post ): string {
		if ( ! function_exists( 'get_permalink' ) || empty( $post->ID ) ) {
			return '';
		}
		$clone              = clone $post;
		$clone->post_status = 'publish';
		$desired            = (string) get_post_meta( (int) $clone->ID, '_wp_desired_post_slug', true );
		if ( '' !== trim( $desired ) ) {
			$clone->post_name = trim( $desired );
		} elseif ( ! empty( $clone->post_name ) && str_ends_with( (string) $clone->post_name, '__trashed' ) ) {
			$clone->post_name = substr( (string) $clone->post_name, 0, -9 );
		}
		if ( empty( $clone->post_name ) ) {
			return '';
		}
		$url = (string) get_permalink( $clone );
		if ( '' === $url || str_contains( $url, '__trashed' ) || str_contains( $url, '?p=' ) || str_contains( $url, 'post_type=' ) ) {
			return '';
		}
		return $url;
	}

	/**
	 * Resets per-request state (for unit tests).
	 */
	public static function reset(): void {
		self::$pending_publish_ids = array();
		self::$shutdown_registered = false;
	}

	/**
	 * Adds one same-origin URL to the pending batch in Support\Cache and schedules one debounced Action Scheduler job.
	 *
	 * @param string $url Public URL to submit.
	 */
	public static function enqueue_url( string $url ): bool {
		return self::enqueue_urls( array( $url ) );
	}

	/**
	 * Adds same-origin URLs to the pending batch (one cache write) and schedules one debounced Action Scheduler job.
	 *
	 * @param array<int,string> $urls Public URLs to submit.
	 */
	public static function enqueue_urls( array $urls ): bool {
		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$clean     = array();
		foreach ( $urls as $url ) {
			$url = esc_url_raw( trim( (string) $url ) );
			if ( '' !== $url && '' !== $home_host && strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) === $home_host ) {
				$clean[] = $url;
			}
		}
		if ( array() === $clean ) {
			return false;
		}

		$found   = false;
		$pending = Cache::get( self::PENDING_KEY, self::CACHE_BUCKET, $found );
		$list    = $found && is_array( $pending ) ? array_values( array_filter( $pending, 'is_string' ) ) : array();
		$merged  = array_slice( array_values( array_unique( array_merge( $list, $clean ) ) ), 0, self::MAX_BATCH_URLS );
		if ( $merged !== $list ) {
			Cache::set( self::PENDING_KEY, $merged, 3600, self::CACHE_BUCKET );
		}

		return ActionScheduler::schedule( time() + self::DEBOUNCE_SECONDS, self::ACTION_SUBMIT, array(), true );
	}

	/**
	 * Builds the JSON request body for IndexNow batch submission (pure, unit-testable).
	 *
	 * @param array<int,string> $urls     Candidate URLs.
	 * @param string            $key      IndexNow API key.
	 * @param string            $home_url Site home URL.
	 * @return array{host:string,key:string,keyLocation:string,urlList:list<string>}|null
	 */
	public static function build_payload( array $urls, string $key, string $home_url ): ?array {
		if ( ! self::is_valid_key( $key ) ) {
			return null;
		}
		$host = strtolower( (string) wp_parse_url( $home_url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return null;
		}
		$clean = array();
		foreach ( $urls as $u ) {
			$u = esc_url_raw( trim( (string) $u ) );
			if ( '' !== $u && strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) === $host ) {
				$clean[] = $u;
			}
		}
		$clean = array_values( array_unique( $clean ) );
		if ( array() === $clean ) {
			return null;
		}
		return array(
			'host'        => $host,
			'key'         => $key,
			'keyLocation' => rtrim( $home_url, '/' ) . '/' . $key . '.txt',
			'urlList'     => array_slice( $clean, 0, self::MAX_BATCH_URLS ),
		);
	}

	/**
	 * Action Scheduler worker: flushes queued URLs to IndexNow in a single background HTTP POST.
	 */
	public function process_queue(): void {
		$found   = false;
		$pending = Cache::get( self::PENDING_KEY, self::CACHE_BUCKET, $found );
		Cache::delete( self::PENDING_KEY, self::CACHE_BUCKET );

		if ( ! $found || ! is_array( $pending ) || array() === $pending ) {
			return;
		}
		if ( ! Config::enabled() || ! Config::indexnow_enabled() || ! function_exists( 'wp_remote_post' ) ) {
			return;
		}

		$urls    = array_values( array_filter( $pending, 'is_string' ) );
		$payload = self::build_payload( $urls, Config::indexnow_key(), home_url( '/' ) );
		if ( null === $payload ) {
			return;
		}

		$body = wp_json_encode( $payload );
		if ( ! is_string( $body ) ) {
			return;
		}

		$response = wp_remote_post(
			self::ENDPOINT,
			array(
				'timeout' => 10,
				'headers' => array(
					'Content-Type' => 'application/json; charset=utf-8',
				),
				'body'    => $body,
			)
		);

		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			Logger::warning(
				'IndexNow submission failed.',
				array(
					'count' => count( $payload['urlList'] ),
					'error' => $response->get_error_message(),
				)
			);
			return;
		}

		$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
		if ( $code >= 200 && $code < 300 ) {
			Logger::info(
				'IndexNow batch submitted.',
				array(
					'count'  => count( $payload['urlList'] ),
					'status' => $code,
				)
			);
		} else {
			Logger::warning(
				'IndexNow returned unexpected HTTP status.',
				array(
					'count'  => count( $payload['urlList'] ),
					'status' => $code,
				)
			);
		}
	}
}
