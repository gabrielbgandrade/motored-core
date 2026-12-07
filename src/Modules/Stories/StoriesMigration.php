<?php
/**
 * Schema of the stories table (motored_stories).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Creates motored_stories table (idempotent dbDelta).
 * Runs only on activation / admin_init through Plugin::migrations().
 */
final class StoriesMigration {

	/**
	 * Migration callable.
	 */
	public static function up(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		return Db::apply_schema( self::statement( Db::table( 'stories' ), Db::charset_collate() ) );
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
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  author_name varchar(120) NOT NULL DEFAULT '',
  author_type varchar(20) NOT NULL DEFAULT 'store',
  media_type varchar(16) NOT NULL DEFAULT 'image',
  attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
  file_path varchar(255) NOT NULL DEFAULT '',
  poster_path varchar(255) NOT NULL DEFAULT '',
  mime_type varchar(64) NOT NULL DEFAULT '',
  file_size bigint(20) unsigned NOT NULL DEFAULT 0,
  duration_sec smallint(5) unsigned NOT NULL DEFAULT 5,
  mute_video tinyint(1) unsigned NOT NULL DEFAULT 0,
  is_pinned tinyint(1) unsigned NOT NULL DEFAULT 0,
  sort_order int(10) unsigned NOT NULL DEFAULT 0,
  never_expires tinyint(1) unsigned NOT NULL DEFAULT 0,
  caption varchar(240) NOT NULL DEFAULT '',
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  overlay_id bigint(20) unsigned NOT NULL DEFAULT 0,
  overlay_pos varchar(16) NOT NULL DEFAULT 'bottom',
  link_url varchar(500) NOT NULL DEFAULT '',
  link_label varchar(60) NOT NULL DEFAULT '',
  status varchar(20) NOT NULL DEFAULT 'published',
  views_count int(10) unsigned NOT NULL DEFAULT 0,
  published_at datetime DEFAULT NULL,
  expires_at datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY idx_status_expires (status,expires_at),
  KEY idx_pin_order (is_pinned,sort_order,id),
  KEY idx_user_created (user_id,created_at)
) {$charset};";
	}
}
