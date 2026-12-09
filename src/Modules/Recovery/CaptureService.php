<?php
/**
 * Upserts a captured cart and records its history.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Recovery;

use Motored\Core\Integration\WooCommerce\CartHooks;

defined( 'ABSPATH' ) || exit;

/**
 * Shared by the checkout endpoint, the logged-in capture and the cart-change refresh of captured guests.
 * Budget: at most 4 queries (lookup, adoption lookup on a new session, insert/update, one event).
 *
 * The row id and the hash of the stored cart are remembered in the shopper's WooCommerce session
 * (server side, never sent to the browser): later cart changes of a captured guest update the same row,
 * an unchanged cart costs no query, and a guest who logs in keeps the same row.
 */
final class CaptureService {

	/**
	 * WooCommerce session key holding `{ id, hash }` of the captured row.
	 */
	public const SESSION_KEY = 'motored_recovery';

	/**
	 * An active cart of the same e-mail captured within these days is continued instead of opening a second sequence.
	 */
	public const ADOPT_DAYS = 14;

	/**
	 * Captures the current server-side cart for a session (creates the row when needed).
	 *
	 * @param string                                             $session_key Shopper session.
	 * @param int                                                $user_id     User id (0 = guest).
	 * @param array{email:string,phone:string,first_name:string} $contact     Validated contact.
	 * @param string                                             $origin      "checkout" or "account" (history detail).
	 * @return int|null Row id, or null when the cart is empty / nothing was stored.
	 */
	public static function capture( string $session_key, int $user_id, array $contact, string $origin ): ?int {
		return self::store( $session_key, $user_id, $contact, $origin, true );
	}

	/**
	 * Cart change of a shopper captured earlier without contact data at hand (guest): updates the tracked row
	 * (items, total, activity, next step), never creates one.
	 *
	 * @param string $session_key Shopper session.
	 * @param int    $user_id     User id (0 = guest).
	 * @param string $origin      History detail.
	 * @return int|null Row id, or null when nothing was stored.
	 */
	public static function refresh( string $session_key, int $user_id, string $origin ): ?int {
		return self::store(
			$session_key,
			$user_id,
			array(
				'email'      => '',
				'phone'      => '',
				'first_name' => '',
			),
			$origin,
			false
		);
	}

	/**
	 * Row and cart hash remembered in this shopper's WooCommerce session, or null.
	 *
	 * @return array{id:int,hash:string}|null
	 */
	public static function tracked(): ?array {
		return self::parse_tracked( CartHooks::session_get( self::SESSION_KEY ) );
	}

	/**
	 * Validates the remembered session value (pure).
	 *
	 * @param mixed $value Stored value.
	 * @return array{id:int,hash:string}|null
	 */
	public static function parse_tracked( $value ): ?array {
		if ( ! is_array( $value ) || ! isset( $value['id'] ) || ! is_numeric( $value['id'] ) || (int) $value['id'] <= 0 ) {
			return null;
		}
		return array(
			'id'   => (int) $value['id'],
			'hash' => is_string( $value['hash'] ?? null ) ? $value['hash'] : '',
		);
	}

	/**
	 * Whether a cart change must be written (pure): always when nothing is tracked yet, otherwise only when the
	 * cart differs from the stored one.
	 *
	 * @param array{id:int,hash:string}|null $tracked Remembered row.
	 * @param string                         $hash    Hash of the current cart snapshot.
	 */
	public static function needs_write( ?array $tracked, string $hash ): bool {
		return null === $tracked || $tracked['hash'] !== $hash;
	}

	/**
	 * Remembers the stored row in the WooCommerce session (the recovery link calls it after restoring a cart).
	 *
	 * @param int    $id   Row id.
	 * @param string $hash Hash of the stored cart.
	 */
	public static function remember( int $id, string $hash ): void {
		CartHooks::session_set(
			self::SESSION_KEY,
			array(
				'id'   => $id,
				'hash' => $hash,
			)
		);
	}

	/**
	 * Forgets the tracked row (empty cart, finished row).
	 */
	public static function forget(): void {
		if ( null !== CartHooks::session_get( self::SESSION_KEY ) ) {
			CartHooks::session_set( self::SESSION_KEY, null );
		}
	}

	/**
	 * Whether a stored status ends the row's cycle (pure). Opted-out rows are not finished: they keep the contact
	 * blocked and are only updated.
	 *
	 * @param string $status Stored status.
	 */
	public static function is_finished( string $status ): bool {
		return in_array( $status, array( Status::CONVERTED, Status::RECOVERED, Status::EXPIRED ), true );
	}

	/**
	 * Shared upsert.
	 *
	 * @param string                                             $session_key Shopper session.
	 * @param int                                                $user_id     User id (0 = guest).
	 * @param array{email:string,phone:string,first_name:string} $contact     Validated contact (empty values are kept).
	 * @param string                                             $origin      History detail.
	 * @param bool                                               $may_insert  False: only an existing row is updated.
	 */
	private static function store( string $session_key, int $user_id, array $contact, string $origin, bool $may_insert ): ?int {
		if ( '' === $session_key ) {
			return null;
		}
		$snapshot = Snapshot::from_cart( CartHooks::cart_lines() );
		if ( array() === $snapshot['items'] ) {
			$tracked = self::tracked();
			Repository::close_active_by_session( $session_key, null !== $tracked ? $tracked['id'] : 0, $user_id );
			self::forget();
			return null;
		}

		$now      = gmdate( 'Y-m-d H:i:s' );
		$existing = Repository::find_by_session( $session_key );
		if ( null !== $existing && 'order' === $existing['type'] && Status::ACTIVE === $existing['status'] ) {
			return null; // The order payment sequence owns this session: never capture a second cart.
		}
		if ( null !== $existing && ( 'order' === $existing['type'] || self::is_finished( $existing['status'] ) ) ) {
			// A finished row is history (recovered/converted metrics, timeline): free the session, start a new row.
			Repository::update( $existing['id'], array( 'session_key' => null ) );
			$existing = null;
		}

		$fields = array(
			'cart_hash'         => $snapshot['hash'],
			'items'             => (string) wp_json_encode( $snapshot['items'] ),
			'currency'          => substr( CartHooks::currency(), 0, 10 ),
			'total'             => number_format( CartHooks::cart_total(), 4, '.', '' ),
			'last_activity_gmt' => $now,
			'updated_gmt'       => $now,
		);
		if ( $user_id > 0 ) {
			$fields['user_id'] = $user_id;
		}
		foreach ( array( 'email', 'phone', 'first_name' ) as $key ) {
			if ( '' !== $contact[ $key ] ) {
				$fields[ $key ] = $contact[ $key ];
			}
		}

		$adopted = false;
		if ( null === $existing ) {
			// Same shopper, other session (guest who logged in, a customer's other device): continue that row.
			$tracked = self::tracked();
			$adopt   = Repository::find_adoptable_cart(
				null !== $tracked ? $tracked['id'] : 0,
				$contact['email'],
				gmdate( 'Y-m-d H:i:s', time() - self::ADOPT_DAYS * DAY_IN_SECONDS ),
				$user_id
			);
			if ( null !== $adopt ) {
				$fields['session_key'] = $session_key;
				$existing              = array(
					'id'        => $adopt['id'],
					'cart_hash' => $adopt['cart_hash'],
					'status'    => Status::ACTIVE,
					'step'      => $adopt['step'],
					'type'      => 'cart',
				);
				$adopted               = true;
			} elseif ( ! $may_insert ) {
				self::forget();
				return null;
			}
		}

		if ( null === $existing ) {
			$next_step       = Config::next_step_num( 0 );
			$next_action_gmt = null !== $next_step
				? gmdate( 'Y-m-d H:i:s', time() + ( Config::step( $next_step )['delay'] * 60 ) )
				: null;

			$id = Repository::insert(
				array_merge(
					$fields,
					array(
						'user_id'         => $user_id,
						'type'            => 'cart',
						'session_key'     => $session_key,
						'status'          => Status::ACTIVE,
						'next_action_gmt' => $next_action_gmt,
						'created_gmt'     => $now,
						'last_event_gmt'  => $now,
					)
				)
			);
			if ( $id <= 0 ) {
				return null;
			}
			History::log( $id, 'captured', 'none', 'system', 0, 'ok', $origin, false );
			self::remember( $id, $snapshot['hash'] );
			return $id;
		}

		$id      = $existing['id'];
		$changed = $adopted || $existing['cart_hash'] !== $snapshot['hash'];
		if ( Status::ACTIVE === $existing['status'] ) {
			// New activity on an active cart postpones the next action.
			$next_step = Config::next_step_num( (string) ( $existing['step'] ?? '' ) );
			if ( null !== $next_step ) {
				$fields['next_action_gmt'] = gmdate( 'Y-m-d H:i:s', time() + ( Config::step( $next_step )['delay'] * 60 ) );
			}
		}

		if ( $changed ) {
			$fields['last_event_gmt'] = $now;
		}
		Repository::update( $id, $fields );
		if ( $changed ) {
			History::log( $id, 'cart_updated', 'none', 'system', 0, 'ok', $adopted ? $origin . ', other session' : $origin, false );
		}
		self::remember( $id, $snapshot['hash'] );
		return $id;
	}
}
