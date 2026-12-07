<?php
/**
 * Database helpers.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Table-name helpers. Tables are only created by migrations (activation / admin_init).
 */
final class Db {

	/**
	 * Acquires a database-backed lock without overwriting another owner.
	 *
	 * @param string $name Option name reserved for the lock.
	 */
	public static function acquire_option_lock( string $name ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert using the unique option_name index.
		return 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, 'locked', 'off' ) );
	}

	/**
	 * Acquires a lock that expires: the row stores its creation time, and a lock older than $ttl seconds (its owner
	 * crashed or timed out) is taken over with a compare-and-delete, so two takers never both win.
	 *
	 * @param string $name Option name reserved for the lock.
	 * @param int    $ttl  Seconds after which a held lock counts as abandoned.
	 */
	public static function acquire_expiring_lock( string $name, int $ttl ): bool {
		if ( self::insert_lock_row( $name, (string) time() ) ) {
			return true;
		}
		// Taken over only when abandoned; the fresh row carries the new owner's time.
		if ( ! self::delete_abandoned_lock( $name, time() - max( 1, $ttl ) ) ) {
			return false;
		}
		$taken_at = time();
		return self::insert_lock_row( $name, (string) $taken_at );
	}

	/**
	 * Deletes a lock row created before $cutoff (compare-and-delete: only the value that was read is removed).
	 *
	 * @param string $name   Option name.
	 * @param int    $cutoff Unix time; older locks are abandoned.
	 */
	private static function delete_abandoned_lock( string $name, int $cutoff ): bool {
		global $wpdb;
		$held = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- The options cache must not answer for a lock row.
		if ( null === $held || ! ctype_digit( (string) $held ) || (int) $held > $cutoff ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Compare-and-delete of an abandoned lock.
		return 1 === $wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s AND option_value = %s', $wpdb->options, $name, (string) $held ) );
	}

	/**
	 * Inserts a lock row; false when another owner holds the name.
	 *
	 * @param string $name  Option name.
	 * @param string $value Stored value (lock creation time).
	 */
	private static function insert_lock_row( string $name, string $value ): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic insert on the unique option_name index.
		return 1 === $wpdb->query( $wpdb->prepare( 'INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, %s)', $wpdb->options, $name, $value, 'off' ) );
	}

	/**
	 * Applies and verifies a dbDelta table definition.
	 *
	 * @param string $sql CREATE TABLE statement.
	 */
	public static function apply_schema( string $sql ): bool {
		global $wpdb;
		dbDelta( $sql );
		return empty( $wpdb->last_error ) && array() === dbDelta( $sql, false ) && empty( $wpdb->last_error );
	}

	/**
	 * Common prefix for plugin tables ("{wpdb prefix}motored_").
	 */
	public static function prefix(): string {
		global $wpdb;
		return $wpdb->prefix . 'motored_';
	}

	/**
	 * Full table name for a logical name.
	 *
	 * @param string $name Logical name (a-z, 0-9, underscore).
	 * @throws \InvalidArgumentException When the name is invalid.
	 */
	public static function table( string $name ): string {
		if ( 1 !== preg_match( '/^[a-z0-9_]+$/', $name ) ) {
			throw new \InvalidArgumentException( 'Invalid table name.' );
		}
		return self::prefix() . $name;
	}

	/**
	 * Charset/collation clause for CREATE TABLE statements.
	 */
	public static function charset_collate(): string {
		global $wpdb;
		return $wpdb->get_charset_collate();
	}
}
