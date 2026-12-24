<?php
/**
 * Uninstall routine. Scheduled jobs are always removed; data only when "Delete data on uninstall" is enabled.
 *
 * @package Motored\Core
 */

defined( 'ABSPATH' ) || exit;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// Deleting plugins already needs `delete_plugins` (administrators); stay defensive when a user is logged in (WP-CLI has none).
if ( function_exists( 'is_user_logged_in' ) && is_user_logged_in() && ! current_user_can( 'delete_plugins' ) ) {
	return;
}

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'motored-core' );
}

$motored_general = get_option( 'motored_general', array() );

if ( ! is_array( $motored_general ) || ! isset( $motored_general['delete_data_on_uninstall'] ) || 'yes' !== $motored_general['delete_data_on_uninstall'] ) {
	return;
}

global $wpdb;

// Backup archives (whole database + files) in the default random-named folder. A MOTORED_BACKUP_DIR folder is the
// owner's and is left alone.
$motored_backup_token = get_option( 'motored_backup_dir', '' );
if ( defined( 'WP_CONTENT_DIR' ) && is_string( $motored_backup_token ) && 1 === preg_match( '/^[a-f0-9]{16}$/', $motored_backup_token ) ) {
	$motored_backup_root = WP_CONTENT_DIR . '/motored-backups-' . $motored_backup_token;
	foreach ( is_dir( $motored_backup_root ) ? new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $motored_backup_root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) : array() as $motored_backup_entry ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- One-off uninstall cleanup of our own folder.
		$motored_backup_entry->isDir() ? rmdir( $motored_backup_entry->getPathname() ) : wp_delete_file( $motored_backup_entry->getPathname() );
	}
	if ( is_dir( $motored_backup_root ) ) {
		rmdir( $motored_backup_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- One-off uninstall cleanup of our own folder.
	}
}

// Remove the stored credential even if the general option discovery query fails.
delete_option( 'motored_waha_secret' );
delete_option( 'motored_google_login_secret' );

// Options (motored_*) and transients used by the Cache fallback (motored_<md5>).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Discover plugin-owned options for one-off removal.
$motored_options = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'motored_' ) . '%', $wpdb->esc_like( '_transient_motored_' ) . '%', $wpdb->esc_like( '_transient_timeout_motored_' ) . '%' ) );
foreach ( $motored_options as $motored_option ) {
	delete_option( $motored_option );
}

// Settings of our WooCommerce e-mails (stored by WC_Settings_API).
delete_option( 'woocommerce_motored_abandoned_cart_settings' );
delete_option( 'woocommerce_motored_pending_payment_settings' );
delete_option( 'woocommerce_motored_tracking_settings' );
delete_option( 'woocommerce_motored_newsletter_settings' );

// Recovery & Compatibility tables (WooCommerce pa_* attributes and terms are preserved on purpose).
foreach ( array(
	'motored_recoveries',
	'motored_recovery_events',
	'motored_suppressions',
	'motored_compat_brands',
	'motored_compat_models',
	'motored_compat_versions',
	'motored_compat_sizes',
	'motored_compat_fitments',
	'motored_compat_equivalences',
	'motored_compat_product_index',
	'motored_seo_redirects',
	'motored_bike_demand',
	'motored_newsletter_subscribers',
	'motored_stories',
) as $motored_table ) {
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- One-off uninstall cleanup; fixed table names.
	$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$motored_table}" );
}

if ( function_exists( 'get_posts' ) && function_exists( 'wp_delete_post' ) ) {
	$motored_story_posts = get_posts(
		array(
			'post_type'      => 'motored_story',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $motored_story_posts as $motored_story_post_id ) {
		if ( is_numeric( $motored_story_post_id ) ) {
			wp_delete_post( (int) $motored_story_post_id, true );
		}
	}
}

if ( function_exists( 'delete_metadata' ) ) {
	delete_metadata( 'user', 0, '_motored_garage', '', true );
	delete_metadata( 'user', 0, 'motored_google_sub', '', true );
	delete_metadata( 'post', 0, '_motored_install_photos', '', true );
	delete_metadata( 'post', 0, '_motored_review_gallery', '', true );
	delete_metadata( 'post', 0, '_motored_img_opt', '', true );
	delete_metadata( 'post', 0, '_motored_story_id', '', true );
	foreach ( array( '_motored_seo_title', '_motored_seo_desc', '_motored_seo_canonical', '_motored_seo_robots', '_motored_indexable' ) as $motored_seo_key ) {
		delete_metadata( 'post', 0, $motored_seo_key, '', true );
		delete_metadata( 'term', 0, $motored_seo_key, '', true );
	}
}

if ( function_exists( 'wp_upload_dir' ) ) {
	$motored_upload_info = wp_upload_dir();
	$motored_stories_dir = isset( $motored_upload_info['basedir'] ) && is_string( $motored_upload_info['basedir'] ) ? $motored_upload_info['basedir'] . '/motored-stories' : '';
	if ( '' !== $motored_stories_dir && is_dir( $motored_stories_dir ) ) {
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $motored_stories_dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST ) as $motored_story_entry ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- One-off uninstall cleanup of our own folder.
			$motored_story_entry->isDir() ? rmdir( $motored_story_entry->getPathname() ) : wp_delete_file( $motored_story_entry->getPathname() );
		}
		rmdir( $motored_stories_dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- One-off uninstall cleanup of our own folder.
	}
}

// Persistent object cache entries expire by TTL. Order meta (_motored_*) is kept on purpose: it is part of the order history.
