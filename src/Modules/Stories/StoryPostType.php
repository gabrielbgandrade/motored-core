<?php
/**
 * Internal WordPress post type (`motored_story`) for visual story canvas editing.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the private `motored_story` post type so visual page builders edit each story
 * directly as a native WP post instead of creating reusable theme blocks. Every `motored_story`
 * post is owned by one story row and permanently deleted (including revisions and meta) when
 * that story expires or is deleted.
 */
final class StoryPostType {

	public const POST_TYPE = 'motored_story';
	public const META_KEY  = '_motored_story_id';

	/**
	 * Registers hooks (no I/O, no translations).
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_post_type' ), 5 );
		add_action( 'template_redirect', array( self::class, 'guard_public_access' ) );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'exclude_from_sitemaps' ) );
	}

	/**
	 * Registers the internal `motored_story` post type (0 DB queries, no rewrite rules).
	 */
	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Stories', 'motored-core' ),
					'singular_name' => __( 'Story', 'motored-core' ),
				),
				'public'              => false,
				'publicly_queryable'  => true,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'capability_type'     => 'page',
				'supports'            => array( 'title', 'editor' ),
			)
		);
	}

	/**
	 * Blocks anonymous visitors from viewing a raw `motored_story` preview URL directly.
	 */
	public static function guard_public_access(): void {
		if ( ! is_singular( self::POST_TYPE ) ) {
			return;
		}
		if ( current_user_can( 'edit_pages' ) || current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		global $wp_query;
		if ( $wp_query instanceof \WP_Query ) {
			$wp_query->set_404();
		}
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Keeps internal story canvas posts out of core XML sitemaps.
	 *
	 * @param array<string,\WP_Post_Type> $post_types Sitemap post types.
	 * @return array<string,\WP_Post_Type>
	 */
	public static function exclude_from_sitemaps( array $post_types ): array {
		unset( $post_types[ self::POST_TYPE ] );
		return $post_types;
	}

	/**
	 * Ensures a story has its own native `motored_story` canvas post and returns its ID (0 on failure).
	 * If the story previously owned a legacy theme block post (`_motored_story_id === $story_id`),
	 * its content is migrated cleanly into the new `motored_story` post and the old block is removed.
	 *
	 * @param int $story_id Story ID.
	 */
	public static function ensure_for_story( int $story_id ): int {
		$story = StoryRepository::find( $story_id );
		if ( null === $story ) {
			return 0;
		}

		$current_id = (int) ( $story['overlay_id'] ?? 0 );
		if ( $current_id > 0 && self::POST_TYPE === get_post_type( $current_id ) ) {
			update_post_meta( $current_id, self::META_KEY, $story_id );
			return $current_id;
		}

		// Migrate content from an owned legacy block if present, then remove the old block.
		$legacy_content = '';
		$legacy_id      = 0;
		if ( $current_id > 0 ) {
			$legacy_post = get_post( $current_id );
			if ( $legacy_post instanceof \WP_Post ) {
				$legacy_content = (string) $legacy_post->post_content;
				if ( (int) get_post_meta( $current_id, self::META_KEY, true ) === $story_id ) {
					$legacy_id = $current_id;
				}
			}
		}

		$author  = (string) ( $story['author_name'] ?? Config::store_label() );
		$title   = sprintf( 'Story #%d — %s', $story_id, '' !== $author ? $author : Config::store_label() );
		$created = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $legacy_content,
			),
			true
		);

		if ( is_wp_error( $created ) || ! is_numeric( $created ) || (int) $created < 1 ) {
			return 0;
		}

		$post_id = (int) $created;
		update_post_meta( $post_id, self::META_KEY, $story_id );
		StoryRepository::set_overlay( $story_id, $post_id );

		if ( $legacy_id > 0 && $legacy_id !== $post_id ) {
			wp_delete_post( $legacy_id, true );
		}

		return $post_id;
	}

	/**
	 * Permanently deletes all `motored_story` posts (and their revisions/meta) owned by a story ID.
	 *
	 * @param int $story_id   Story ID.
	 * @param int $overlay_id Optional linked overlay/canvas post ID.
	 */
	public static function delete_for_story( int $story_id, int $overlay_id = 0 ): void {
		if ( $story_id < 1 ) {
			return;
		}

		$ids = array();
		if ( $overlay_id > 0 && self::POST_TYPE === get_post_type( $overlay_id ) ) {
			$ids[] = $overlay_id;
		}

		if ( function_exists( 'get_posts' ) ) {
			$owned = get_posts(
				array(
					'post_type'              => self::POST_TYPE,
					'post_status'            => 'any',
					'posts_per_page'         => 20,
					'fields'                 => 'ids',
					'no_found_rows'          => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Internal cleanup of tiny private CPT on story delete/expiry.
					'meta_key'               => self::META_KEY,
					// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Exact story ID match on deletion.
					'meta_value'             => (string) $story_id,
				)
			);
			foreach ( $owned as $oid ) {
				if ( is_numeric( $oid ) && (int) $oid > 0 ) {
					$ids[] = (int) $oid;
				}
			}
		}

		foreach ( array_values( array_unique( $ids ) ) as $post_id ) {
			self::force_delete_post( $post_id );
		}
	}

	/**
	 * Sweeps orphaned `motored_story` posts whose story row no longer exists in `motored_stories`.
	 * Called during scheduled/manual expiration cleanup so zero stale rows remain in wp_posts/wp_postmeta.
	 *
	 * @param int $limit Max posts checked per sweep.
	 */
	public static function purge_orphans( int $limit = 50 ): int {
		global $wpdb;
		$stories = StoryRepository::table();
		// One query finds canvas posts with no owner meta or whose story row is gone, however many canvases exist
		// (a get_posts() page of the newest N would never reach older orphans). Revisions are deleted with their parent.
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Table names from $wpdb / Db::table(); values prepared.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				LEFT JOIN {$stories} s ON s.id = CAST( pm.meta_value AS UNSIGNED )
				WHERE p.post_type = %s AND s.id IS NULL
				ORDER BY p.ID ASC
				LIMIT %d",
				self::META_KEY,
				self::POST_TYPE,
				max( 1, min( 200, $limit ) )
			)
		);
		// phpcs:enable

		$removed = 0;
		foreach ( is_array( $ids ) ? $ids : array() as $pid ) {
			$post_id = is_numeric( $pid ) ? (int) $pid : 0;
			if ( $post_id > 0 ) {
				self::force_delete_post( $post_id );
				++$removed;
			}
		}
		return $removed;
	}

	/**
	 * Deletes a canvas post and all its revisions & metadata permanently (bypassing Trash).
	 *
	 * @param int $post_id Post ID.
	 */
	private static function force_delete_post( int $post_id ): void {
		if ( function_exists( 'wp_get_post_revisions' ) ) {
			$revs = wp_get_post_revisions( $post_id, array( 'fields' => 'ids' ) );
			if ( is_array( $revs ) ) {
				foreach ( $revs as $rev_id ) {
					if ( is_numeric( $rev_id ) ) {
						wp_delete_post_revision( (int) $rev_id );
					}
				}
			}
		}
		wp_delete_post( $post_id, true );
	}
}
