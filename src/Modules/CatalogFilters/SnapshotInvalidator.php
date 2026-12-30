<?php
/**
 * Anti-storm cache invalidation for the CatalogFilters facet snapshot.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Marks the filter snapshot dirty ONLY on tracked taxonomy changes, stock-status transitions
 * and publish/trash/delete transitions — NEVER on ERP price or stock-quantity updates.
 * Enforces a 60-second rebuild cooldown and a concurrency lock to survive bulk ERP saves.
 */
final class SnapshotInvalidator {

	public const BUCKET           = 'catalog_filters';
	public const DIRTY_KEY        = 'snapshot_dirty';
	public const LAST_BUILD_KEY   = 'snapshot_last_build';
	public const LOCK_KEY         = 'snapshot_rebuild_lock';
	public const VERSION_OPT      = 'motored_catalog_filters_ver';
	public const REBUILD_COOLDOWN = 60;
	public const LOCK_TTL         = 30;

	/**
	 * Per-request guard so multiple hooks in one request only mark dirty once.
	 *
	 * @var bool
	 */
	private static bool $marked_this_request = false;

	/**
	 * Per-request memo of should_rebuild_now() results keyed by variant.
	 *
	 * @var array<string,bool>
	 */
	private static array $should_rebuild_memo = array();

	/**
	 * Registers only lightweight change-detection hooks (never price or stock-quantity hooks).
	 */
	public function register(): void {
		add_action( 'set_object_terms', array( $this, 'on_set_object_terms' ), 20, 6 );
		add_action( 'woocommerce_product_set_stock_status', array( $this, 'on_stock_status_change' ), 20, 3 );
		add_action( 'transition_post_status', array( $this, 'on_status_transition' ), 20, 3 );
		add_action( 'wp_trash_post', array( $this, 'on_delete_post' ) );
		add_action( 'before_delete_post', array( $this, 'on_delete_post' ) );
		add_action( 'motored_compat_product_index_changed', array( $this, 'on_compat_index_changed' ) );
		// A renamed brand / attribute value: the snapshot carries the labels the filters, chips and headings print.
		add_action( 'edited_term', array( $this, 'on_term_edited' ), 20, 3 );
		if ( is_admin() ) {
			add_action( 'save_post_product', array( $this, 'on_admin_product_save' ), 20, 2 );
		}
	}

	/**
	 * Taxonomies whose term changes affect filter facets or catalog visibility.
	 *
	 * @return list<string>
	 */
	public static function tracked_taxonomies(): array {
		$taxes = array(
			'product_cat',
			'product_brand',
			'product_tag',
			'product_visibility',
		);
		foreach ( Config::ATTRIBUTE_SLUGS as $slug ) {
			$taxes[] = 'pa_' . $slug;
		}
		$taxes[] = 'pa_' . TireSpecs::ATTR_FRONT_SIZE;
		$taxes[] = 'pa_' . TireSpecs::ATTR_REAR_SIZE;
		$taxes[] = 'pa_' . TireSpecs::ATTR_LINE;
		return array_values( array_unique( $taxes ) );
	}

	/**
	 * Hook: set_object_terms — reacts ONLY to tracked taxonomies on products.
	 *
	 * @param mixed $object_id Object ID.
	 * @param mixed $terms     Terms.
	 * @param mixed $tt_ids    Term taxonomy IDs.
	 * @param mixed $taxonomy  Taxonomy name.
	 * @param mixed $append    Append flag.
	 * @param mixed $old_tt    Old term taxonomy IDs.
	 */
	public function on_set_object_terms( $object_id, $terms, $tt_ids, $taxonomy, $append, $old_tt ): void {
		unset( $terms, $append );
		if ( ! in_array( (string) $taxonomy, self::tracked_taxonomies(), true ) ) {
			return;
		}
		if ( is_array( $tt_ids ) && is_array( $old_tt ) ) {
			$new_sorted = array_map( 'intval', $tt_ids );
			$old_sorted = array_map( 'intval', $old_tt );
			sort( $new_sorted );
			sort( $old_sorted );
			if ( $new_sorted === $old_sorted ) {
				return;
			}
		}
		$id = (int) $object_id;
		if ( $id > 0 && 'product' === get_post_type( $id ) ) {
			self::mark_dirty();
		}
	}

	/**
	 * Hook: edited_term — a tracked term was renamed or re-slugged (its label lives in the snapshot).
	 *
	 * @param mixed $term_id  Term ID.
	 * @param mixed $tt_id    Term taxonomy ID.
	 * @param mixed $taxonomy Taxonomy name.
	 */
	public function on_term_edited( $term_id, $tt_id = 0, $taxonomy = '' ): void {
		unset( $term_id, $tt_id );
		if ( in_array( (string) $taxonomy, self::tracked_taxonomies(), true ) ) {
			self::mark_dirty();
		}
	}

	/**
	 * Hook: woocommerce_product_set_stock_status (only when stock status actually flips).
	 *
	 * @param mixed $product_id   Product ID.
	 * @param mixed $stock_status Stock status.
	 * @param mixed $product      Product instance.
	 */
	public function on_stock_status_change( $product_id, $stock_status = '', $product = null ): void {
		unset( $stock_status, $product );
		if ( (int) $product_id > 0 ) {
			self::mark_dirty();
		}
	}

	/**
	 * Hook: transition_post_status — marks dirty only when a product enters or leaves publish.
	 *
	 * @param mixed $new_status New post status.
	 * @param mixed $old_status Old post status.
	 * @param mixed $post       WP_Post.
	 */
	public function on_status_transition( $new_status, $old_status, $post ): void {
		if ( ! is_object( $post ) || ! isset( $post->post_type ) || 'product' !== $post->post_type ) {
			return;
		}
		$new_s = (string) $new_status;
		$old_s = (string) $old_status;
		if ( $new_s !== $old_s && ( 'publish' === $new_s || 'publish' === $old_s ) ) {
			self::mark_dirty();
		}
	}

	/**
	 * Hook: wp_trash_post / before_delete_post.
	 *
	 * @param mixed $post_id Post ID.
	 */
	public function on_delete_post( $post_id ): void {
		$id = (int) $post_id;
		if ( $id > 0 && 'product' === get_post_type( $id ) ) {
			self::mark_dirty();
		}
	}

	/**
	 * Hook: motored_compat_product_index_changed — keeps ProductSearch in sync with tire/kit compatibility updates.
	 */
	public function on_compat_index_changed(): void {
		ProductSearch::reset();
		self::mark_dirty();
	}

	/**
	 * Hook: save_post_product (admin only) — refreshes search index when title, description or SKU is edited in wp-admin.
	 *
	 * @param mixed $post_id Post ID.
	 * @param mixed $post    WP_Post instance.
	 */
	public function on_admin_product_save( $post_id, $post = null ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ( function_exists( 'wp_is_post_revision' ) && wp_is_post_revision( (int) $post_id ) ) ) {
			return;
		}
		if ( is_object( $post ) && isset( $post->post_status ) && 'publish' === (string) $post->post_status ) {
			ProductSearch::reset();
			self::mark_dirty();
		}
	}

	/**
	 * Marks the cached snapshot as dirty (at most once per request; never flushes immediately on ERP storms).
	 */
	public static function mark_dirty(): void {
		if ( self::$marked_this_request ) {
			return;
		}
		self::$marked_this_request = true;
		self::$should_rebuild_memo = array();
		if ( Cache::is_persistent() ) {
			Cache::set( self::DIRTY_KEY, bin2hex( random_bytes( 8 ) ), 86400, self::BUCKET );
		}
	}

	/**
	 * Discards snapshots and changes the REST cache token after a catalog migration.
	 */
	public static function invalidate_now(): void {
		FacetEngine::reset();
		ProductSearch::reset();
		self::$should_rebuild_memo = array();
		$version                   = bin2hex( random_bytes( 8 ) );
		if ( Cache::is_persistent() ) {
			Cache::bump( self::BUCKET );
			Cache::set( 'sizes_ver', $version, 86400, self::BUCKET );
		} else {
			update_option( self::VERSION_OPT, $version, false );
		}
	}

	/**
	 * Whether the cached snapshot is dirty and eligible for rebuild (cooldown elapsed).
	 * Uses a single MGET round trip and memoizes per variant within the request.
	 *
	 * @param string $variant Snapshot variant ('catalog'|'search').
	 */
	public static function should_rebuild_now( string $variant = 'catalog' ): bool {
		if ( ! Cache::is_persistent() ) {
			return true;
		}
		if ( array_key_exists( $variant, self::$should_rebuild_memo ) ) {
			return self::$should_rebuild_memo[ $variant ];
		}
		$suffix      = 'search' === $variant ? '_search' : '';
		$rebuilt_key = 'rebuilt_generation' . $suffix;
		$last_key    = self::LAST_BUILD_KEY . $suffix;
		$values      = Cache::get_many( array( self::DIRTY_KEY, $rebuilt_key, $last_key ), self::BUCKET );
		$dirty       = (string) ( $values[ self::DIRTY_KEY ] ?? '' );
		$rebuilt     = (string) ( $values[ $rebuilt_key ] ?? '' );
		if ( '' === $dirty || $dirty === $rebuilt ) {
			self::$should_rebuild_memo[ $variant ] = false;
			return false;
		}
		$last_build                            = (int) ( $values[ $last_key ] ?? 0 );
		$eligible                              = ( time() - $last_build ) >= self::REBUILD_COOLDOWN;
		self::$should_rebuild_memo[ $variant ] = $eligible;
		return $eligible;
	}

	/**
	 * Acquires a short-lived rebuild lock to prevent stampedes when persistent cache is active.
	 *
	 * @param string $variant Snapshot variant ('catalog'|'search').
	 */
	public static function acquire_lock( string $variant = 'catalog' ): bool {
		if ( ! Cache::is_persistent() ) {
			return true;
		}
		$suffix = 'search' === $variant ? '_search' : '';
		return Cache::add( self::LOCK_KEY . $suffix, 1, self::LOCK_TTL, self::BUCKET );
	}

	/**
	 * Releases the rebuild lock and records the generation included in the rebuild.
	 *
	 * @param bool        $rebuilt    Whether a fresh snapshot was written.
	 * @param string|null $generation Generation read before the snapshot query.
	 * @param string      $variant    Snapshot variant ('catalog'|'search').
	 */
	public static function finish_rebuild( bool $rebuilt = true, ?string $generation = null, string $variant = 'catalog' ): void {
		self::$should_rebuild_memo = array();
		if ( ! Cache::is_persistent() ) {
			return;
		}
		$suffix = 'search' === $variant ? '_search' : '';
		if ( $rebuilt ) {
			$now = time();
			Cache::set( self::LAST_BUILD_KEY . $suffix, $now, 86400, self::BUCKET );
			Cache::set( 'rebuilt_generation' . $suffix, $generation ?? self::generation(), 86400, self::BUCKET );
			self::bump_version();
		}
		Cache::delete( self::LOCK_KEY . $suffix, self::BUCKET );
	}

	/**
	 * Current catalog change generation.
	 */
	public static function generation(): string {
		return (string) Cache::get( self::DIRTY_KEY, self::BUCKET );
	}

	/**
	 * Returns the current lightweight cache-busting version token for the sizes JSON endpoint.
	 */
	public static function version(): string {
		if ( Cache::is_persistent() ) {
			$v = Cache::get( 'sizes_ver', self::BUCKET );
			if ( is_string( $v ) && '' !== $v ) {
				return $v;
			}
			$v = (string) time();
			Cache::set( 'sizes_ver', $v, 86400, self::BUCKET );
			return $v;
		}
		$opt = (string) get_option( self::VERSION_OPT, '' );
		return '' !== $opt ? $opt : '1';
	}

	/**
	 * Bumps the public sizes JSON version token.
	 */
	public static function bump_version(): void {
		$next = (string) time();
		if ( Cache::is_persistent() ) {
			Cache::set( 'sizes_ver', $next, 86400, self::BUCKET );
		}
	}

	/**
	 * Resets per-request state (for unit tests).
	 */
	public static function reset(): void {
		self::$marked_this_request = false;
		self::$should_rebuild_memo = array();
	}
}
