<?php
/** Tests for the auto-fill guard. */
namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Compatibility\TireAutofillService;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class TireAutofillSafetyTest extends TestCase {
	public function test_job_operations_do_not_change_state_while_another_worker_holds_lock(): void {
		$wpdb = \Mockery::mock( 'wpdb_autofill_lock' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'atomic insert' );
		$wpdb->shouldReceive( 'query' )->andReturn( 0 );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'delete_option' )->never();

		try {
			$this->assertSame( array( 'status' => 'busy' ), TireAutofillService::schedule_job( array() ) );
			$this->assertFalse( TireAutofillService::clear_job() );
			$this->assertSame( array( 'status' => 'busy' ), TireAutofillService::process_next_batch() );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}

	// An earlier test loads tests/stubs/object-cache.php; its real wp_cache_delete() cannot be redefined.
	#[RunInSeparateProcess]
	public function test_obsolete_generation_and_cursor_cannot_run_current_queue(): void {
		$wpdb = \Mockery::mock( 'wpdb_autofill_generation' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'atomic insert' );
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\when( 'get_option' )->justReturn( array( 'status' => 'running', 'generation' => 'new-job', 'processed' => 25 ) );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\expect( 'update_option' )->never();
		Functions\expect( 'wc_get_product' )->never();
		try {
			$this->assertSame( array( 'status' => 'stale' ), TireAutofillService::process_next_batch( 'old-job', 25 ) );
			$this->assertSame( array( 'status' => 'stale' ), TireAutofillService::process_next_batch( 'new-job', 0 ) );
			( new TireAutofillService() )->run_batch_action();
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}

	public function test_scheduled_lock_retries_are_deduplicated_and_bounded(): void {
		$wpdb = \Mockery::mock( 'wpdb_autofill_retry' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'atomic insert' );
		$wpdb->shouldReceive( 'query' )->andReturn( 0 );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\expect( 'as_schedule_single_action' )->once()->with( \Mockery::type( 'int' ), TireAutofillService::BATCH_HOOK, array( 'job-id', 25, 3 ), 'motored-core', true )->andReturn( 1 );
		try {
			$service = new TireAutofillService();
			$service->run_batch_action( 'job-id', 25, 2 );
			$service->run_batch_action( 'job-id', 25, 3 );
			$this->assertSame( array( 'status' => 'busy' ), TireAutofillService::process_next_batch() );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}

	// An earlier test loads tests/stubs/object-cache.php; its real wp_cache_delete() cannot be redefined.
	#[RunInSeparateProcess]
	public function test_cancel_removes_every_pending_retry_for_this_hook_and_group(): void {
		$wpdb = \Mockery::mock( 'wpdb_autofill_cancel' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturn( 'atomic insert' );
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\expect( 'as_unschedule_all_actions' )->once()->with( TireAutofillService::BATCH_HOOK, null, 'motored-core' );
		Functions\when( 'wp_cache_delete' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		try {
			$this->assertTrue( TireAutofillService::clear_job() );
		} finally {
			unset( $GLOBALS['wpdb'] );
		}
	}

	#[RunInSeparateProcess]
	public function test_existing_size_without_position_is_not_overwritten(): void {
		if ( ! class_exists( 'WC_Product' ) ) {
			eval( 'class WC_Product { public function is_type($type) { return $type === "simple"; } public function get_meta($key, $single) { return ""; } }' );
		}
		Functions\when( 'wc_get_product' )->justReturn( new \WC_Product() );
		Functions\when( 'wc_attribute_taxonomy_name' )->alias( static fn( $slug ) => 'pa_' . $slug );
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'has_term' )->alias( static fn( $term, $taxonomy ) => 'pa_' . TireSpecs::ATTR_FRONT_SIZE === $taxonomy );

		$this->assertSame( 'skipped', TireAutofillService::apply_single( 10, array( 'position' => 'front', 'size' => '120/70-17' ) ) );
	}
}
