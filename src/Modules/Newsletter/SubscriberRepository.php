<?php
/**
 * Newsletter SubscriberRepository.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Support\Db;
defined( 'ABSPATH' ) || exit;

/** Live state is never cached. */
final class SubscriberRepository {
	/** Physical table. */
	public static function table(): string {
		return Db::table( 'newsletter_subscribers' );
	}
	/** Lookup by unique address or primary key.
	 *
	 * @param int|string $key Lookup value.
	 * @return array<string,string>|null
	 */
	public static function find( int|string $key ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Both lookup branches use prepare with typed placeholders.
		return $wpdb->get_row( is_int( $key ) ? $wpdb->prepare( 'SELECT * FROM %i WHERE id=%d', self::table(), $key ) : $wpdb->prepare( 'SELECT * FROM %i WHERE email=%s', self::table(), $key ), ARRAY_A );
	}
	/** Check service availability before looking up the address. */
	public static function at_capacity(): bool {
		global $wpdb;
		$name = 'motored_nl_' . intdiv( time(), HOUR_IN_SECONDS ) . '_' . hash_hmac( 'sha256', 'global', wp_salt() );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name=%s", $name ) ) >= 100;
	}

	/** Atomic fixed-window network, email and global limits. No object cache dependency.
	 *
	 * @param string $scope Bucket identifier.
	 * @param int    $limit Maximum attempts per hour.
	 */
	public static function allow( string $scope, int $limit ): bool {
		global $wpdb;
		$name   = 'motored_nl_' . intdiv( time(), HOUR_IN_SECONDS ) . '_' . hash_hmac( 'sha256', $scope, wp_salt() );
		$result = $wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,'1','no') ON DUPLICATE KEY UPDATE option_value=IF(option_value < %d,option_value+1,option_value)", $name, $limit ) );
		return false !== $result && $result > 0;
	}
	/** Reserve one generation for a signup or a pending-only administrative resend.
	 *
	 * @param string $email Normalized email.
	 * @param string $source Validated placement.
	 * @param int    $pending_id Existing pending row for admin requests.
	 * @return array{int,int}|bool
	 */
	public static function reserve( string $email, string $source, int $pending_id ): array|bool {
		global $wpdb;
		$table = self::table();
		if ( ! $pending_id && false === $wpdb->query( $wpdb->prepare( "INSERT INTO %i (email,status,source,registered_at,consent_version,updated_at) VALUES (%s,'pending',%s,UTC_TIMESTAMP(),'v1',UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id=id", $table, $email, $source ) ) ) {
			return false;
		}
		$row = self::find( $email );
		if ( ! $row ) {
			return false;
		}
		$id = (int) $row['id'];
		if ( 'subscribed' === $row['status'] || ( $pending_id && ( $pending_id !== $id || 'pending' !== $row['status'] ) ) ) {
			return true;
		}
		$next   = (int) $row['generation'] + 1;
		$result = $wpdb->query( $wpdb->prepare( "UPDATE %i SET registered_at=IF(status='unsubscribed',UTC_TIMESTAMP(),registered_at), source=IF(status='unsubscribed',%s,source), consent_version='v1', status='pending', attempted_at=UTC_TIMESTAMP(), updated_at=UTC_TIMESTAMP(), generation=%d, token_hash=NULL, expires_at=NULL WHERE id=%d AND generation=%d AND status=%s AND (attempted_at IS NULL OR attempted_at <= UTC_TIMESTAMP()-INTERVAL 15 MINUTE)", $table, $source, $next, $id, $next - 1, $row['status'] ) );
		return $result ? array( $id, $next ) : false !== $result;
	}
	/**
	 * Release a failed enqueue without reusing its generation.
	 *
	 * @param int $id Subscriber.
	 * @param int $generation Reserved generation.
	 */
	public static function release( int $id, int $generation ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET attempted_at=NULL WHERE id=%d AND generation=%d AND status='pending' AND token_hash IS NULL", self::table(), $id, $generation ) );
	}

	/** Compare-and-swap token claim before sending.
	 *
	 * @param int    $id Subscriber.
	 * @param int    $generation Attempt.
	 * @param string $digest Token hash.
	 */
	public static function claim( int $id, int $generation, string $digest ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE %i SET token_hash=%s,expires_at=UTC_TIMESTAMP()+INTERVAL 1 DAY,updated_at=UTC_TIMESTAMP() WHERE id=%d AND generation=%d AND status='pending' AND token_hash IS NULL AND attempted_at>UTC_TIMESTAMP()-INTERVAL 1 DAY", self::table(), $digest, $id, $generation ) );
	}
	/** Consume a live token once.
	 *
	 * @param int    $id Subscriber.
	 * @param string $digest Token hash.
	 */
	public static function confirm( int $id, string $digest ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE %i SET status='subscribed',confirmed_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP(),token_hash=NULL,expires_at=NULL WHERE id=%d AND status='pending' AND token_hash=%s AND expires_at>UTC_TIMESTAMP()", self::table(), $id, $digest ) );
	}
	/** Cancel one lifecycle, preserving previous consent dates.
	 *
	 * @param int $id Subscriber.
	 * @param int $generation Attempt.
	 */
	public static function cancel( int $id, int $generation ): bool {
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( "UPDATE %i SET attempted_at=IF(status='subscribed',NULL,attempted_at),status='unsubscribed',cancelled_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP(),token_hash=NULL,expires_at=NULL WHERE id=%d AND generation=%d AND status!='unsubscribed'", self::table(), $id, $generation ) ) || 'unsubscribed' === ( self::find( $id )['status'] ?? '' );
	}
	/** Delete the matching subscriber.
	 *
	 * @param int $id Subscriber.
	 */
	public static function delete( int $id ): bool {
		global $wpdb;
		return 1 === $wpdb->delete( self::table(), array( 'id' => $id ) );
	}
	/** Retain previous opt-outs and remove abandoned first attempts after 30 days. */
	public static function cleanup(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET status='unsubscribed',token_hash=NULL,expires_at=NULL,updated_at=UTC_TIMESTAMP() WHERE status='pending' AND cancelled_at IS NOT NULL AND updated_at<UTC_TIMESTAMP()-INTERVAL 30 DAY", self::table() ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE status='pending' AND cancelled_at IS NULL AND updated_at<UTC_TIMESTAMP()-INTERVAL 30 DAY", self::table() ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name < %s", $wpdb->esc_like( 'motored_nl_' ) . '%', 'motored_nl_' . ( intdiv( time(), HOUR_IN_SECONDS ) - 1 ) . '_' ) );
	}
	/** Paginated admin results.
	 *
	 * @param string $status State filter.
	 * @param string $search Email substring.
	 * @param string $order Sort column.
	 * @param bool   $asc Ascending order.
	 * @param int    $offset Starting position.
	 * @return list<array<string,string>>
	 */
	public static function rows( string $status, string $search, string $order, bool $asc, int $offset ): array {
		global $wpdb;
		$column = in_array( $order, array( 'email', 'registered_at', 'confirmed_at', 'status' ), true ) ? $order : 'registered_at';
		$dir    = $asc ? 'ASC' : 'DESC';
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Direction is a literal from a boolean.
		return $wpdb->get_results( $wpdb->prepare( "SELECT id,email,status,source,registered_at,confirmed_at FROM %i WHERE (%s='' OR status=%s) AND email LIKE %s ORDER BY %i $dir,id DESC LIMIT 25 OFFSET %d", self::table(), $status, $status, '%' . $wpdb->esc_like( $search ) . '%', $column, $offset ), ARRAY_A );
	}
	/** Counts for tabs.
	 *
	 * @param string $search Email substring.
	 * @return array<string,int>
	 */
	public static function counts( string $search ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status,COUNT(*) AS total FROM %i WHERE email LIKE %s GROUP BY status', self::table(), '%' . $wpdb->esc_like( $search ) . '%' ), ARRAY_A );
		return array_map( 'intval', array_column( $rows, 'total', 'status' ) );
	}
}
