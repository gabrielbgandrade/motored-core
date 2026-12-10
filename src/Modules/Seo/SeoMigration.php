<?php
/**
 * Schema of the SEO redirects table.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Creates motored_seo_redirects table (idempotent dbDelta).
 * Runs only on activation / admin_init through Plugin::migrations().
 */
final class SeoMigration {

	/**
	 * Migration callable.
	 */
	public static function up(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		return Db::apply_schema( self::statement( Db::table( 'seo_redirects' ), Db::charset_collate() ) );
	}

	/**
	 * Re-keys stored rules with the 3.0 path normalization (percent-decoded + mb_strtolower). Rules saved before it
	 * kept `%c3%a1`-style or mixed-case sources that the new lookup key never matches. One-off, admin_init only.
	 */
	public static function up_2026121001(): bool {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return false;
		}
		$table = Db::table( 'seo_redirects' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Own table, one-off migration.
		$rows = $wpdb->get_results( "SELECT id, source_path FROM {$table} ORDER BY id DESC", ARRAY_A );
		if ( ! is_array( $rows ) ) {
			return false;
		}
		$taken = array();
		foreach ( $rows as $row ) {
			$taken[ (string) $row['source_path'] ] = (int) $row['id'];
		}
		foreach ( $rows as $row ) {
			$id   = (int) $row['id'];
			$old  = (string) $row['source_path'];
			$norm = Redirects::normalize_path( $old );
			if ( $norm === $old ) {
				continue;
			}
			if ( isset( $taken[ $norm ] ) && $taken[ $norm ] !== $id ) {
				// The newest rule (highest id, iterated first) already owns the normalized key: drop the older duplicate.
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration.
				$wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off migration.
			$wpdb->update( $table, array( 'source_path' => $norm ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
			unset( $taken[ $old ] );
			$taken[ $norm ] = $id;
		}
		Redirects::invalidate_cache();
		return true;
	}

	/**
	 * CREATE TABLE statement (dbDelta format).
	 *
	 * @param string $table   Table name.
	 * @param string $charset Charset/collate clause.
	 */
	public static function statement( string $table, string $charset ): string {
		return "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  source_path varchar(191) NOT NULL,
  target_url varchar(500) NOT NULL,
  status_code smallint(5) unsigned NOT NULL DEFAULT 301,
  created_gmt datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY source_path (source_path)
) {$charset};";
	}
}
