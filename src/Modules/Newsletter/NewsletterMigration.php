<?php
/**
 * Newsletter NewsletterMigration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Support\Db;
defined( 'ABSPATH' ) || exit;

/** Subscriber lifecycle, with UTC dates and a compare-and-swap delivery generation. */
final class NewsletterMigration {
	/** Reconcile the schema on activation or admin upgrade. */
	public static function up(): bool {
		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}
		$table   = Db::table( 'newsletter_subscribers' );
		$charset = Db::charset_collate();
		return Db::apply_schema(
			"CREATE TABLE {$table} (
id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
email varchar(254) NOT NULL,
status varchar(16) NOT NULL,
source varchar(16) NOT NULL,
registered_at datetime NOT NULL,
confirmed_at datetime DEFAULT NULL,
cancelled_at datetime DEFAULT NULL,
consent_version varchar(16) NOT NULL,
token_hash char(64) DEFAULT NULL,
expires_at datetime DEFAULT NULL,
attempted_at datetime DEFAULT NULL,
generation bigint(20) unsigned NOT NULL DEFAULT 0,
updated_at datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY email (email),
KEY status_updated (status,updated_at)
) {$charset};"
		);
	}
}
