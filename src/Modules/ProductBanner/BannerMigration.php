<?php
/**
 * One-time move of image banners into designed banners.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\ProductBanner;

use Motored\Core\Support\Db;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Since contract 2.11 a banner is edited only as a design (the theme's builder): the box and the settings no longer
 * have image, link, end date or countdown fields. This turns every banner that still has them into a design (the
 * image as background, its link, end date and countdown moved to the design) so no banner disappears from the store,
 * and strips the old keys. Runs on admin_init (never on the storefront), in batches, until done; then a flag stops it.
 */
final class BannerMigration {

	public const FLAG      = 'designs_migrated';
	public const LOCK      = 'motored_banner_migration_lock';
	private const LIMIT    = 50;
	private const LOCK_TTL = 120;

	/**
	 * Registers the admin hook.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'maybe_run' ), 20 );
	}

	/**
	 * Runs one batch when not finished yet.
	 */
	public function maybe_run(): void {
		if ( 'yes' === Options::get( Config::OPTION_KEY, self::FLAG, 'no' ) || wp_doing_ajax() || ! function_exists( 'wc_get_product' ) ) {
			return;
		}
		// Two admin pages loading at once would both miss the design the other is creating and insert a duplicate.
		if ( ! Db::acquire_expiring_lock( self::LOCK, self::LOCK_TTL ) ) {
			return;
		}
		try {
			$done = $this->general() && $this->products();
			if ( $done ) {
				Options::update( Config::OPTION_KEY, array( self::FLAG => 'yes' ) );
			}
		} finally {
			delete_option( self::LOCK );
		}
	}

	/**
	 * The general banner. True when nothing is left to do.
	 */
	private function general(): bool {
		$stored = Options::all( Config::OPTION_KEY );
		$image  = isset( $stored['image_id'] ) && is_numeric( $stored['image_id'] ) ? (int) $stored['image_id'] : 0;
		$design = isset( $stored['design_id'] ) && is_numeric( $stored['design_id'] ) ? (int) $stored['design_id'] : 0;
		$until  = isset( $stored['until'] ) && is_string( $stored['until'] ) ? $stored['until'] : '';
		$count  = 'yes' === ( $stored['countdown'] ?? 'no' );
		$link   = isset( $stored['link'] ) && is_string( $stored['link'] ) ? $stored['link'] : '';
		if ( $image > 0 && ! BannerPostType::exists( $design ) ) {
			$design = BannerPostType::ensure( 0, 0, __( 'General product banner', 'motored-core' ), BannerPostType::seed( 0, $image, $link ) );
			if ( $design < 1 ) {
				return false;
			}
			BannerPostType::set_settings( $design, $until, $count );
			Options::update( Config::OPTION_KEY, array( 'design_id' => $design ) );
		}
		Options::update(
			Config::OPTION_KEY,
			array(
				'image_id'  => '',
				'link'      => '',
				'until'     => '',
				'countdown' => 'no',
			)
		);
		return true;
	}

	/**
	 * One batch of products that still hold old keys. True when none is left: a product whose design could not be
	 * created keeps its old keys (and its image banner), so the next admin page load tries it again.
	 */
	private function products(): bool {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time admin migration over a handful of rows.
		$ids    = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = %s AND ( meta_value LIKE %s OR meta_value LIKE %s OR meta_value LIKE %s ) LIMIT %d",
				Config::META_KEY,
				'%' . $wpdb->esc_like( '"image_id"' ) . '%',
				'%' . $wpdb->esc_like( '"until"' ) . '%',
				'%' . $wpdb->esc_like( '"link"' ) . '%',
				self::LIMIT
			)
		);
		$ids    = is_array( $ids ) ? $ids : array();
		$failed = false;
		foreach ( $ids as $id ) {
			$product = is_numeric( $id ) ? wc_get_product( (int) $id ) : null;
			if ( ! $product instanceof \WC_Product ) {
				delete_post_meta( (int) $id, Config::META_KEY );
				continue;
			}
			$failed = ! $this->product( $product ) || $failed;
		}
		return ! $failed && count( $ids ) < self::LIMIT;
	}

	/**
	 * Moves one product's image banner into a design (only when it really used its own banner) and strips old keys.
	 *
	 * @param \WC_Product $product Product.
	 * @return bool False when its design could not be created (old keys kept for the next try).
	 */
	private function product( \WC_Product $product ): bool {
		$raw    = $product->get_meta( Config::META_KEY );
		$raw    = is_array( $raw ) ? $raw : array();
		$mode   = Config::mode( $raw['mode'] ?? '' );
		$image  = isset( $raw['image_id'] ) && is_numeric( $raw['image_id'] ) ? (int) $raw['image_id'] : 0;
		$design = isset( $raw['design_id'] ) && is_numeric( $raw['design_id'] ) ? (int) $raw['design_id'] : 0;
		$until  = isset( $raw['until'] ) && is_string( $raw['until'] ) ? $raw['until'] : '';
		$link   = isset( $raw['link'] ) && is_string( $raw['link'] ) ? $raw['link'] : '';
		if ( Config::MODE_OWN === $mode && $image > 0 && ! BannerPostType::exists( $design ) ) {
			/* translators: %s: product name. */
			$design = BannerPostType::ensure( 0, $product->get_id(), sprintf( __( 'Banner: %s', 'motored-core' ), $product->get_name() ), BannerPostType::seed( $product->get_id(), $image, $link ) );
			if ( $design < 1 ) {
				return false; // Keep the image banner as it is; the next admin page load tries again.
			}
			BannerPostType::set_settings( $design, $until, ! empty( $raw['countdown'] ) );
		} elseif ( BannerPostType::exists( $design ) && '' !== $until && '' === (string) get_post_meta( $design, Config::META_UNTIL, true ) ) {
			// Already designed (2.11 first cut): its end date and countdown still lived on the product.
			BannerPostType::set_settings( $design, $until, ! empty( $raw['countdown'] ) );
		}
		$clean = array( 'mode' => $mode );
		if ( BannerPostType::exists( $design ) ) {
			$clean['design_id'] = $design;
		}
		if ( Config::MODE_DEFAULT === $mode && ! isset( $clean['design_id'] ) ) {
			$product->delete_meta_data( Config::META_KEY );
		} else {
			$product->update_meta_data( Config::META_KEY, $clean );
		}
		$product->save();
		return true;
	}
}
