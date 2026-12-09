<?php
namespace Motored\Core\Tests\Unit\Modules\Recovery;

use Motored\Core\Integration\WooCommerce\CartHooks;
use Motored\Core\Modules\Recovery\CaptureService;
use Motored\Core\Modules\Recovery\RecoveryAdmin;
use Motored\Core\Modules\Recovery\Repository;
use PHPUnit\Framework\TestCase;

/**
 * Pure rules of the capture (2026-12-09 review).
 */
final class CaptureRulesTest extends TestCase {

	public function test_the_calculated_total_is_used_only_while_every_line_is_calculated(): void {
		$calculated = array(
			array(
				'line_total' => 121000.0,
				'price'      => 100000.0,
				'quantity'   => 1.0,
			),
		);
		$this->assertSame( 125000.0, CartHooks::lines_total( 125000.0, $calculated ), 'Shipping and fees live in the calculated total.' );

		$fresh = array_merge(
			$calculated,
			array(
				array(
					'line_total' => 0.0,
					'price'      => 30000.0,
					'quantity'   => 2.0,
				),
			)
		);
		$this->assertSame( 181000.0, CartHooks::lines_total( 125000.0, $fresh ), 'A line added in this request is not in the stored total yet.' );
		$this->assertSame( 60000.0, CartHooks::lines_total( 0.0, array_slice( $fresh, 1 ) ) );
	}

	public function test_only_a_valid_remembered_row_is_tracked(): void {
		$this->assertSame(
			array(
				'id'   => 12,
				'hash' => 'abc',
			),
			CaptureService::parse_tracked(
				array(
					'id'   => '12',
					'hash' => 'abc',
				)
			)
		);
		$this->assertSame( '', CaptureService::parse_tracked( array( 'id' => 3 ) )['hash'] );
		foreach ( array( null, '12', array(), array( 'id' => 0 ), array( 'id' => 'x' ) ) as $value ) {
			$this->assertNull( CaptureService::parse_tracked( $value ) );
		}
	}

	public function test_a_cart_change_is_written_only_when_the_cart_differs(): void {
		$this->assertTrue( CaptureService::needs_write( null, 'h1' ) );
		$this->assertTrue(
			CaptureService::needs_write(
				array(
					'id'   => 1,
					'hash' => 'h1',
				),
				'h2'
			)
		);
		$this->assertFalse(
			CaptureService::needs_write(
				array(
					'id'   => 1,
					'hash' => 'h1',
				),
				'h1'
			)
		);
	}

	public function test_an_emptied_cart_is_deleted_only_before_the_first_step(): void {
		$this->assertTrue( Repository::empty_cart_deletes( '' ) );
		$this->assertTrue( Repository::empty_cart_deletes( '0' ) );
		$this->assertFalse( Repository::empty_cart_deletes( '1' ) );
		$this->assertFalse( Repository::empty_cart_deletes( '3' ) );
	}

	public function test_health_explains_why_nothing_is_captured_or_sent(): void {
		$this->assertSame( array( 'capture_off' ), RecoveryAdmin::health_problems( false, false, false, true ), 'Capture off hides the rest.' );
		$this->assertSame( array(), RecoveryAdmin::health_problems( true, true, true, false ) );
		$this->assertSame( array( 'scanner_off', 'sending_off' ), RecoveryAdmin::health_problems( true, false, false, true ) );
		$this->assertSame( array( 'test_mode_on' ), RecoveryAdmin::health_problems( true, true, true, true ) );
	}
}
