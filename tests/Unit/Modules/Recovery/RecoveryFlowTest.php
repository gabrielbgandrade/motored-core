<?php
namespace Motored\Core\Tests\Unit\Modules\Recovery;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Recovery\CaptureService;
use Motored\Core\Modules\Recovery\RecoveryLinkHandler;
use Motored\Core\Modules\Recovery\RecoveryMigration;
use Motored\Core\Modules\Recovery\Repository;
use Motored\Core\Modules\Recovery\Status;
use Motored\Core\Plugin;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Recovery link session adoption, finished-row handling and the e-mail index (2026-12-07 review).
 */
final class RecoveryFlowTest extends TestCase {

	private const NOW = 1796630400; // 2026-12-07 00:00:00 UTC.

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Functions\stubTranslationFunctions();
	}

	public function test_link_moves_an_active_cart_to_the_visitor_session_and_postpones_the_next_step(): void {
		$fields = RecoveryLinkHandler::adopt_fields(
			array(
				'status'      => Status::ACTIVE,
				'type'        => 'cart',
				'step'        => '',
				'session_key' => 'old-session',
			),
			'new-session',
			self::NOW
		);

		$this->assertIsArray( $fields );
		$this->assertSame( 'new-session', $fields['session_key'] );
		$this->assertSame( 'cart', $fields['type'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW ), $fields['last_activity_gmt'] );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 3600 ), $fields['next_action_gmt'], 'Step 1 waits its full delay after the click.' );
	}

	public function test_a_cancelled_order_row_becomes_the_cart_of_the_session(): void {
		$fields = RecoveryLinkHandler::adopt_fields(
			array(
				'status' => Status::ACTIVE,
				'type'   => 'order',
				'step'   => '1',
			),
			'session',
			self::NOW
		);

		$this->assertIsArray( $fields );
		$this->assertSame( 'cart', $fields['type'], 'The new checkout of the restored cart is attributed to this row.' );
		$this->assertSame( gmdate( 'Y-m-d H:i:s', self::NOW + 1440 * 60 ), $fields['next_action_gmt'] );
	}

	public function test_finished_rows_and_missing_sessions_are_not_adopted(): void {
		foreach ( array( Status::RECOVERED, Status::CONVERTED, Status::EXPIRED, Status::OPTED_OUT ) as $status ) {
			$this->assertNull( RecoveryLinkHandler::adopt_fields( array( 'status' => $status ), 'session', self::NOW ), $status );
		}
		$this->assertNull( RecoveryLinkHandler::adopt_fields( array( 'status' => Status::ACTIVE ), '', self::NOW ) );
	}

	public function test_the_last_step_leaves_no_next_action(): void {
		$fields = RecoveryLinkHandler::adopt_fields(
			array(
				'status' => Status::ACTIVE,
				'type'   => 'cart',
				'step'   => '2',
			),
			'session',
			self::NOW
		);
		$this->assertIsArray( $fields );
		$this->assertArrayNotHasKey( 'next_action_gmt', $fields, 'Step 3 is off by default: nothing to postpone.' );
	}

	public function test_only_an_active_cart_holding_the_session_is_disposable(): void {
		$this->assertTrue( Repository::is_disposable_capture( 'cart', Status::ACTIVE ) );
		$this->assertFalse( Repository::is_disposable_capture( 'order', Status::ACTIVE ) );
		$this->assertFalse( Repository::is_disposable_capture( 'cart', Status::RECOVERED ) );
		$this->assertFalse( Repository::is_disposable_capture( 'cart', Status::OPTED_OUT ) );
	}

	public function test_finished_rows_are_never_reopened_by_a_new_capture(): void {
		$this->assertTrue( CaptureService::is_finished( Status::RECOVERED ) );
		$this->assertTrue( CaptureService::is_finished( Status::CONVERTED ) );
		$this->assertTrue( CaptureService::is_finished( Status::EXPIRED ) );
		$this->assertFalse( CaptureService::is_finished( Status::ACTIVE ) );
		$this->assertFalse( CaptureService::is_finished( Status::OPTED_OUT ), 'Opted-out rows keep blocking the contact.' );
	}

	public function test_email_lookups_are_indexed(): void {
		list( $main ) = RecoveryMigration::statements( 'wp_motored_recoveries', 'wp_motored_recovery_events', '' );
		$this->assertStringContainsString( 'KEY email (email)', $main );
		$this->assertArrayHasKey( '2026120702', Plugin::migrations() );
	}
}
