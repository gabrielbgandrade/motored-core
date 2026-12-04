<?php
/**
 * Cross-worker exclusion and HPOS-compatible delivery checkpoints.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Uniqueness in the options table claims attempts; WooCommerce owns the checkpoints.
 */
final class TransactionJournal {

	/**
	 * Acquire an insert-only lock. Never steal an old attempt lock: it may have sent.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $key      Attempt or grant key (no user data).
	 * @return string|null Lock option name when acquired.
	 */
	public static function claim( int $order_id, string $key ): ?string {
		$name = 'motored_analytics_lock_' . md5( $order_id . ':' . $key );
		return Db::acquire_option_lock( $name ) ? $name : null;
	}

	/**
	 * Reads the authoritative checkpoint, bypassing the WC metadata cache.
	 *
	 * @param \WC_Order $order Order.
	 * @param string    $key   Checkpoint key.
	 * @return array<string,mixed>
	 */
	public static function read( \WC_Order $order, string $key ): array {
		$order = clone $order;
		$order->read_meta_data( true );
		$value = $order->get_meta( '_motored_analytics_' . $key, true, 'edit' );
		return is_array( $value ) ? $value : array();
	}

	/**
	 * Writes and verifies a checkpoint before any external side effect.
	 *
	 * @param \WC_Order           $order Order.
	 * @param string              $key   Checkpoint key.
	 * @param array<string,mixed> $value Checkpoint.
	 */
	public static function write( \WC_Order $order, string $key, array $value ): bool {
		// Do not flush unrelated, pending edits on the object from a checkout hook.
		$order = clone $order;
		$order->read_meta_data( true );
		$order->update_meta_data( '_motored_analytics_' . $key, $value );
		$order->save_meta_data();
		return self::read( $order, $key ) === $value;
	}
}
