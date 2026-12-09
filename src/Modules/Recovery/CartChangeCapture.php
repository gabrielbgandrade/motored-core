<?php
/**
 * Keeps the captured cart in step with the shopper's cart changes.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Recovery;

use Motored\Core\Integration\WooCommerce\CartHooks;
use Motored\Core\Modules\Waha\Config as WahaConfig;

defined( 'ABSPATH' ) || exit;

/**
 * Listens ONLY to add to cart, remove / restore item and quantity change (never to page views):
 * - logged-in customers are captured with their account contact data;
 * - guests are updated only once the checkout captured them (row remembered in the WooCommerce session),
 *   so the stored items, total and timing follow what is really in the cart.
 * The write is deferred to shutdown (once per request, whatever the number of changes) and skipped when the cart
 * equals the stored one. A guest who was never captured costs nothing (no query).
 */
final class CartChangeCapture {

	/**
	 * Whether the shutdown flush is already queued in this request.
	 *
	 * @var bool
	 */
	private bool $queued = false;

	/**
	 * Registers the cart-change hooks.
	 */
	public function register(): void {
		CartHooks::register_cart_changes( array( $this, 'on_change' ) );
	}

	/**
	 * Cart changed.
	 */
	public function on_change(): void {
		if ( $this->queued || ! Config::enabled() ) {
			return;
		}
		if ( get_current_user_id() <= 0 && null === CaptureService::tracked() ) {
			return; // Guest without contact data yet: the checkout capture starts the row.
		}
		$this->queued = true;
		add_action( 'shutdown', array( $this, 'flush' ) ); // Before WooCommerce saves the session (priority 20).
	}

	/**
	 * Deferred write (shutdown).
	 */
	public function flush(): void {
		$session_key = CartHooks::session_key();
		if ( '' === $session_key ) {
			return;
		}
		$hash = Snapshot::from_cart( CartHooks::cart_lines() )['hash'];
		if ( ! CaptureService::needs_write( CaptureService::tracked(), $hash ) ) {
			return;
		}

		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			CaptureService::refresh( $session_key, 0, 'cart' );
			return;
		}
		$contact = self::account_contact( $user_id );
		if ( null === $contact ) {
			CaptureService::refresh( $session_key, $user_id, 'account' );
			return;
		}
		CaptureService::capture( $session_key, $user_id, $contact, 'account' );
	}

	/**
	 * Validated contact data of a customer account (billing fields first), or null.
	 *
	 * @param int $user_id User id.
	 * @return array{email:string,phone:string,first_name:string}|null
	 */
	private static function account_contact( int $user_id ): ?array {
		$user = get_userdata( $user_id );
		if ( ! $user instanceof \WP_User ) {
			return null;
		}
		$first = (string) get_user_meta( $user_id, 'billing_first_name', true );
		if ( '' === $first ) {
			$first = (string) get_user_meta( $user_id, 'first_name', true );
		}
		$email = (string) get_user_meta( $user_id, 'billing_email', true );
		return CaptureValidator::validate(
			array(
				'email' => '' !== $email ? $email : $user->user_email,
				'phone' => (string) get_user_meta( $user_id, 'billing_phone', true ),
				'name'  => $first,
			),
			WahaConfig::country_code()
		);
	}
}
