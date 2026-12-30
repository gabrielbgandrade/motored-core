<?php
/**
 * Related products by tire size and axle instead of WooCommerce's random same-category picks.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * "Related products" on a tire page: other tires of the same size for the same axle first (other brands and
 * lines), then the kits that carry that size on that axle. On a kit: other kits of the same front + rear pair,
 * then the single tires of those sizes. A tire with no such product shows no row at all (a random scooter tire
 * under an enduro front tire costs trust). Products outside the compatibility index (accessories) keep
 * WooCommerce's own list. Reads only the product index (one cached lookup per product page).
 */
final class RelatedProducts {

	/**
	 * Whether the last `woocommerce_related_products` call returned our ordered list (then no shuffle).
	 *
	 * @var bool
	 */
	private static bool $ordered = false;

	/**
	 * Registers the WooCommerce filters (storefront only).
	 */
	public function register(): void {
		add_filter( 'woocommerce_related_products', array( $this, 'filter_related' ), 10, 2 );
		add_filter( 'woocommerce_product_related_posts_shuffle', array( self::class, 'filter_shuffle' ) );
		add_filter( 'woocommerce_output_related_products_args', array( self::class, 'filter_output_args' ) );
	}

	/**
	 * `woocommerce_related_products`: our list for indexed tires and kits.
	 *
	 * @param mixed $related    WooCommerce's related product IDs.
	 * @param mixed $product_id Product being viewed.
	 * @return mixed
	 */
	public function filter_related( $related, $product_id = 0 ) {
		self::$ordered = false;
		$product_id    = (int) $product_id;
		if ( $product_id <= 0 ) {
			return $related;
		}
		$ids = self::ids_for( $product_id );
		if ( null === $ids ) {
			return $related;
		}
		self::$ordered = true;
		return $ids;
	}

	/**
	 * `woocommerce_product_related_posts_shuffle`: keep our order (WooCommerce shuffles by default).
	 *
	 * @param mixed $shuffle Default.
	 * @return mixed
	 */
	public static function filter_shuffle( $shuffle ) {
		return self::$ordered ? false : $shuffle;
	}

	/**
	 * `woocommerce_output_related_products_args`: preserve the ordered IDs for indexed products.
	 *
	 * @param mixed $args Template args.
	 * @return mixed
	 */
	public static function filter_output_args( $args ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}
		$pid = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $pid > 0 && null !== ProductIndexRepository::find( $pid ) ) {
			$args['orderby'] = 'none';
			// WooCommerce reverses the preordered list when `order` defaults to `desc`, even with `orderby=none`.
			$args['order'] = 'asc';
		}
		return $args;
	}

	/**
	 * Related IDs for an indexed product, best first; null when the product is not an indexed tire.
	 *
	 * @param int $product_id Product ID.
	 * @return list<int>|null
	 */
	public static function ids_for( int $product_id ): ?array {
		$viewed = ProductIndexRepository::find( $product_id );
		if ( null === $viewed ) {
			return null;
		}
		$ids = CompatCache::remember(
			'related_' . $product_id,
			static fn(): array => self::compute( $product_id, $viewed ),
			CompatCache::BUCKET_MATCHES,
			CompatCache::TTL_MATCHES
		);
		return is_array( $ids ) ? array_values( array_map( 'intval', $ids ) ) : array();
	}

	/**
	 * Reads the candidates of an index row and ranks them.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $viewed       Its index row.
	 * @return list<int>
	 */
	private static function compute( int $product_id, array $viewed ): array {
		$front = isset( $viewed['front_size_id'] ) ? (int) $viewed['front_size_id'] : 0;
		$rear  = isset( $viewed['rear_size_id'] ) ? (int) $viewed['rear_size_id'] : 0;
		$fids  = $front > 0 ? array( $front ) : array();
		$rids  = $rear > 0 ? array( $rear ) : array();
		$rows  = ( $fids || $rids ) ? ProductIndexRepository::query_candidates_for_sizes( $fids, $rids ) : array();
		$stock = array();
		foreach ( ProductIndexRepository::find_many( array_map( static fn( array $r ): int => (int) $r['product_id'], $rows ) ) as $pid => $row ) {
			$stock[ $pid ] = ! isset( $row['in_stock'] ) || ! empty( $row['in_stock'] );
		}
		return self::rank( $product_id, $viewed, $rows, $stock );
	}

	/**
	 * Orders candidates: same axle + size singles, then kits (or, for a kit, same-pair kits, then its singles);
	 * in stock before out of stock inside each group. Pure, unit-tested.
	 *
	 * @param int                       $product_id Viewed product.
	 * @param array<string,mixed>       $viewed       Its index row (position, front_size_id, rear_size_id).
	 * @param list<array<string,mixed>> $rows       Candidate index rows.
	 * @param array<int,bool>           $stock      Product ID => in stock (missing = in stock).
	 * @return list<int>
	 */
	public static function rank( int $product_id, array $viewed, array $rows, array $stock = array() ): array {
		$pos   = (string) ( $viewed['position'] ?? '' );
		$front = (int) ( $viewed['front_size_id'] ?? 0 );
		$rear  = (int) ( $viewed['rear_size_id'] ?? 0 );
		$first = array();
		$then  = array();
		foreach ( $rows as $row ) {
			$pid = (int) ( $row['product_id'] ?? 0 );
			if ( $pid <= 0 || $pid === $product_id ) {
				continue;
			}
			$r_pos   = (string) ( $row['position'] ?? '' );
			$r_front = (int) ( $row['front_size_id'] ?? 0 );
			$r_rear  = (int) ( $row['rear_size_id'] ?? 0 );
			$is_kit  = TireSpecs::POS_KIT === $r_pos;
			if ( TireSpecs::POS_KIT === $pos ) {
				if ( $is_kit && $r_front === $front && $r_rear === $rear ) {
					$first[] = $pid;
				} elseif ( ! $is_kit && ( ( $front > 0 && $r_front === $front ) || ( $rear > 0 && $r_rear === $rear ) ) ) {
					$then[] = $pid;
				}
				continue;
			}
			$same_front = $front > 0 && $r_front === $front && in_array( $pos, array( TireSpecs::POS_FRONT, TireSpecs::POS_BOTH ), true );
			$same_rear  = $rear > 0 && $r_rear === $rear && in_array( $pos, array( TireSpecs::POS_REAR, TireSpecs::POS_BOTH ), true );
			if ( ! $same_front && ! $same_rear ) {
				continue;
			}
			if ( $is_kit ) {
				$then[] = $pid;
			} else {
				$first[] = $pid;
			}
		}
		$by_stock = static function ( array $ids ) use ( $stock ): array {
			$in  = array();
			$out = array();
			foreach ( array_unique( $ids ) as $id ) {
				if ( ! isset( $stock[ $id ] ) || $stock[ $id ] ) {
					$in[] = $id;
				} else {
					$out[] = $id;
				}
			}
			return array_merge( $in, $out );
		};
		return array_values( array_unique( array_merge( $by_stock( $first ), $by_stock( $then ) ) ) );
	}
}
