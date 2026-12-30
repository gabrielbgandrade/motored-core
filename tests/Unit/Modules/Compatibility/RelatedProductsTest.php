<?php
/**
 * Tests for the size-based related products ranking.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Compatibility\RelatedProducts;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Related products follow tire size and axle, never random picks.
 */
final class RelatedProductsTest extends TestCase {

	/**
	 * Index row helper.
	 *
	 * @param int    $id    Product ID.
	 * @param string $pos   Position.
	 * @param int    $front Front size ID.
	 * @param int    $rear  Rear size ID.
	 * @return array<string,mixed>
	 */
	private static function row( int $id, string $pos, int $front = 0, int $rear = 0 ): array {
		return array(
			'product_id'    => $id,
			'position'      => $pos,
			'front_size_id' => $front ? $front : null,
			'rear_size_id'  => $rear ? $rear : null,
		);
	}

	public function test_front_tire_lists_same_front_size_singles_then_kits_and_skips_other_axles(): void {
		$self = self::row( 1, 'front', 11 );
		$rows = array(
			self::row( 1, 'front', 11 ),       // Itself.
			self::row( 50, 'kit', 11, 22 ),    // Kit with this front size.
			self::row( 2, 'front', 11 ),       // Same size, other brand.
			self::row( 3, 'rear', 0, 11 ),     // Same size but rear: not for this axle.
			self::row( 4, 'both', 11, 11 ),    // Fits both axles.
			self::row( 5, 'front', 12 ),       // Other size.
		);
		$this->assertSame( array( 2, 4, 50 ), RelatedProducts::rank( 1, $self, $rows ) );
	}

	public function test_out_of_stock_goes_last_inside_its_group(): void {
		$self = self::row( 1, 'rear', 0, 29 );
		$rows = array( self::row( 2, 'rear', 0, 29 ), self::row( 3, 'rear', 0, 29 ), self::row( 60, 'kit', 11, 29 ) );
		$this->assertSame( array( 3, 2, 60 ), RelatedProducts::rank( 1, $self, $rows, array( 2 => false ) ) );
	}

	public function test_kit_lists_same_pair_kits_then_its_single_tires(): void {
		$self = self::row( 10, 'kit', 11, 22 );
		$rows = array(
			self::row( 2, 'front', 11 ),
			self::row( 11, 'kit', 11, 22 ),
			self::row( 12, 'kit', 11, 23 ), // Other rear size.
			self::row( 3, 'rear', 0, 22 ),
		);
		$this->assertSame( array( 11, 2, 3 ), RelatedProducts::rank( 10, $self, $rows ) );
	}

	public function test_output_args_keep_preordered_indexed_kit_ids_ascending(): void {
		Functions\when( 'get_queried_object_id' )->justReturn( 1067 );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );

		/** @var \wpdb&\Mockery\MockInterface $wpdb */
		$wpdb         = \Mockery::mock( \wpdb::class );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				array(
					'product_id'         => 1067,
					'position'           => 'kit',
					'front_size_id'      => 1,
					'front_canonical'    => '2.75-18',
					'rear_size_id'       => 2,
					'rear_canonical'     => '90/90-18',
					'front_load'         => 42,
					'rear_load'          => 57,
					'front_speed_rank'   => 1,
					'rear_speed_rank'    => 1,
					'construction'       => 'bias',
					'front_construction' => 'bias',
					'rear_construction'  => 'bias',
					'in_stock'           => 1,
					'terms_hash'         => 'terms-1067',
				),
			)
		);
		$previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $wpdb;

		try {
			$this->assertSame(
				array(
					'posts_per_page' => 8,
					'columns'        => 4,
					'orderby'        => 'none',
					'order'          => 'asc',
				),
				RelatedProducts::filter_output_args(
					array(
						'posts_per_page' => 8,
						'columns'        => 4,
						'orderby'        => 'rand',
					)
				)
			);
		} finally {
			if ( null === $previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous_wpdb;
			}
		}
	}

	public function test_no_candidates_means_no_row(): void {
		$this->assertSame( array(), RelatedProducts::rank( 1, self::row( 1, 'front', 11 ), array() ) );
	}
}
