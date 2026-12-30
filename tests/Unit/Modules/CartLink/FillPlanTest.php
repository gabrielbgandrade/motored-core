<?php

namespace Motored\Core\Tests\Unit\Modules\CartLink;

use Motored\Core\Modules\CartLink\FillPlan;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Unit tests for FillPlan (pure availability & replacement checks before touching WC_Cart).
 */
final class FillPlanTest extends TestCase {

	public function test_all_out_of_stock_leaves_add_empty(): void {
		$plan = FillPlan::build(
			array(
				10 => 1,
				20 => 2,
			),
			static fn( int $id ): ?int => null
		);
		$this->assertSame( array(), $plan['add'] );
		$this->assertSame( array( 10, 20 ), $plan['unavailable'] );
		$this->assertSame( array(), $plan['reduced'] );
	}

	public function test_over_stock_quantity_is_clamped_to_max_purchase_quantity(): void {
		$plan = FillPlan::build(
			array(
				10 => 5,
				20 => 2,
				30 => 3,
			),
			static fn( int $id ): ?int => match ( $id ) {
				10 => 1,
				20 => -1, // Unlimited stock.
				30 => 0,  // Zero max purchase quantity.
				default => null,
			}
		);
		$this->assertSame(
			array(
				10 => 1,
				20 => 2,
			),
			$plan['add']
		);
		$this->assertSame( array( 30 ), $plan['unavailable'] );
		$this->assertSame( array( 10 => 1 ), $plan['reduced'] );
	}

	public function test_replaces_detects_different_prior_cart(): void {
		$this->assertFalse( FillPlan::replaces( array(), array( 10 => 1 ) ) );
		$this->assertFalse( FillPlan::replaces( array( 10 => 1, 20 => 2 ), array( 20 => 2, 10 => 1 ) ) );
		$this->assertTrue( FillPlan::replaces( array( 99 => 1 ), array( 10 => 1 ) ) );
		$this->assertTrue( FillPlan::replaces( array( 10 => 1 ), array( 10 => 2 ) ) );
	}
}
