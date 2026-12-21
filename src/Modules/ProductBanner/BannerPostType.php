<?php
/**
 * Internal post type (`motored_banner`) holding a designed product banner.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\ProductBanner;

defined( 'ABSPATH' ) || exit;

/**
 * A designed banner is one private `motored_banner` post: its content is whatever the store's page builder writes
 * (shortcodes or blocks), so the theme's builder edits it natively, in place on the product page, without the
 * store owner creating or managing any reusable block. One post per product (owner = product id) plus one for the
 * general banner (owner = 0). Never public: no URL, no search, no sitemap, no menu.
 */
final class BannerPostType {

	public const POST_TYPE = 'motored_banner';
	public const META_KEY  = '_motored_banner_owner';

	/**
	 * Registers hooks (no I/O).
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_post_type' ), 5 );
	}

	/**
	 * Registers the private post type (0 queries, no rewrite rules). Product capabilities: whoever edits products
	 * edits their banners.
	 */
	public static function register_post_type(): void {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'          => __( 'Product banners', 'motored-core' ),
					'singular_name' => __( 'Product banner', 'motored-core' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'capability_type'     => 'product',
				'map_meta_cap'        => true,
				'supports'            => array( 'title', 'editor', 'revisions' ),
			)
		);
		// The banner's own settings, edited next to its design in the builder's sidebar (contract 2.11).
		$auth = static fn( $allowed, $meta_key, $post_id ): bool => current_user_can( 'edit_post', (int) $post_id );
		register_post_meta(
			self::POST_TYPE,
			Config::META_UNTIL,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => static fn( $value ): string => is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '',
				'auth_callback'     => $auth,
			)
		);
		register_post_meta(
			self::POST_TYPE,
			Config::META_COUNTDOWN,
			array(
				'type'              => 'string',
				'single'            => true,
				'default'           => 'no',
				'sanitize_callback' => static fn( $value ): string => 'yes' === $value ? 'yes' : 'no',
				'auth_callback'     => $auth,
			)
		);
	}

	/**
	 * Saves a banner's end date and countdown (migration of image banners).
	 *
	 * @param int    $id        Designed banner post.
	 * @param string $until     Local "Y-m-d H:i" ('' = none).
	 * @param bool   $countdown Countdown band.
	 */
	public static function set_settings( int $id, string $until, bool $countdown ): void {
		update_post_meta( $id, Config::META_UNTIL, $until );
		update_post_meta( $id, Config::META_COUNTDOWN, $countdown ? 'yes' : 'no' );
	}

	/**
	 * Whether an id is a published designed banner.
	 *
	 * @param int $id Post id.
	 */
	public static function exists( int $id ): bool {
		return $id > 0 && self::POST_TYPE === get_post_type( $id ) && 'publish' === get_post_status( $id );
	}

	/**
	 * The designed banner of an owner (product id, 0 = general), creating it with the starter content when missing.
	 * Returns 0 on failure.
	 *
	 * @param int    $current Id stored today (0 = none).
	 * @param int    $owner   Product id, or 0 for the general banner.
	 * @param string $title   Admin title.
	 * @param string $seed    Starter content.
	 */
	public static function ensure( int $current, int $owner, string $title, string $seed ): int {
		if ( self::exists( $current ) ) {
			return $current;
		}
		$created = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => $seed,
				'post_parent'  => max( 0, $owner ),
			),
			true
		);
		if ( is_wp_error( $created ) || ! is_numeric( $created ) || (int) $created < 1 ) {
			return 0;
		}
		update_post_meta( (int) $created, self::META_KEY, max( 0, $owner ) );
		return (int) $created;
	}

	/**
	 * Permanently deletes a designed banner (with its revisions).
	 *
	 * @param int $id Post id.
	 */
	public static function delete( int $id ): void {
		if ( $id < 1 || self::POST_TYPE !== get_post_type( $id ) ) {
			return;
		}
		$revisions = wp_get_post_revisions( $id, array( 'fields' => 'ids' ) );
		foreach ( is_array( $revisions ) ? $revisions : array() as $revision ) {
			if ( is_numeric( $revision ) ) {
				wp_delete_post_revision( (int) $revision );
			}
		}
		wp_delete_post( $id, true );
	}

	/**
	 * Starter content of a new design: the theme's (`motored_product_banner_seed`), else the image as plain HTML so
	 * any theme shows something editable.
	 *
	 * @param int    $owner    Product id, 0 = general banner.
	 * @param int    $image_id Image already chosen (0 = none).
	 * @param string $link     Link of that image banner ('' = none).
	 */
	public static function seed( int $owner, int $image_id, string $link ): string {
		/**
		 * Starter content of a new designed banner (the theme's page builder markup; '' = the plugin's fallback).
		 *
		 * @param string $seed     Content.
		 * @param int    $owner    Product id, 0 = general banner.
		 * @param int    $image_id The banner image already chosen (0 = none), handy as a background.
		 * @param string $link     That image banner's link ('' = none).
		 */
		$seed = (string) apply_filters( 'motored_product_banner_seed', '', $owner, $image_id, $link );
		if ( '' !== trim( $seed ) || $image_id < 1 ) {
			return $seed;
		}
		$img = wp_get_attachment_image( $image_id, 'full' );
		return '' !== $link && '' !== $img ? '<a href="' . esc_url( $link ) . '">' . $img . '</a>' : $img;
	}

	/**
	 * Rendered content. Read through get_post_field( 'display' ) so a page builder previewing this post can swap
	 * it for its live editor (UX Builder does) without the plugin knowing which builder it is.
	 *
	 * @param int $id Post id.
	 */
	public static function render( int $id ): string {
		$content = get_post_field( 'post_content', $id );
		$content = is_string( $content ) ? $content : '';
		if ( '' === trim( $content ) ) {
			return '';
		}
		if ( function_exists( 'has_blocks' ) && has_blocks( $content ) ) {
			$content = do_blocks( $content );
		}
		return trim( do_shortcode( $content ) );
	}
}
