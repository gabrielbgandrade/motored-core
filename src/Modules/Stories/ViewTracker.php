<?php
/**
 * Anonymous story view counter via WooCommerce wc-ajax (one request per viewer session).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Support\RateLimiter;

defined( 'ABSPATH' ) || exit;

/**
 * The viewer counts each story once per browser (the first time it is seen) and sends the new IDs in one
 * `navigator.sendBeacon()` when it closes, so a session adds at most one request and one UPDATE. There is
 * no nonce on purpose: storefront HTML is served from the page cache, and the count is an indicator for the
 * admin list, not a security boundary (only published story rows can change, by +1 each, max 50 per call).
 */
final class ViewTracker {

	public const AJAX_ACTION = 'motored_story_views';
	public const MAX_IDS     = 50;
	public const LIMIT       = 20; // Beacons per minute per IP (one per closed viewer is the normal pace).

	/**
	 * Registers the wc-ajax handler.
	 */
	public function register(): void {
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Counts one view for each story ID posted as `ids` (comma-separated).
	 */
	public function handle(): void {
		if ( ! Config::enabled() ) {
			wp_send_json_error( null, 403 );
		}
		if ( ! RateLimiter::allow( 'story_views', self::LIMIT ) ) {
			RateLimiter::reject();
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Public, cache-safe counter (see class doc).
		$raw = isset( $_POST['ids'] ) && is_string( $_POST['ids'] ) ? sanitize_text_field( wp_unslash( $_POST['ids'] ) ) : '';
		$ids = self::parse_ids( $raw );
		if ( array() === $ids ) {
			wp_send_json_error( null, 400 );
		}
		StoryRepository::add_views( $ids );
		wp_send_json_success();
	}

	/**
	 * Parses "12,15,15,abc" into unique positive IDs, capped at MAX_IDS (pure, unit tested).
	 *
	 * @param string $raw Comma-separated IDs.
	 * @return list<int>
	 */
	public static function parse_ids( string $raw ): array {
		$ids = array();
		foreach ( explode( ',', $raw ) as $part ) {
			$part = trim( $part );
			if ( '' === $part || ! ctype_digit( $part ) ) {
				continue;
			}
			$id = (int) $part;
			if ( $id > 0 && ! in_array( $id, $ids, true ) ) {
				$ids[] = $id;
			}
			if ( count( $ids ) >= self::MAX_IDS ) {
				break;
			}
		}
		return $ids;
	}
}
