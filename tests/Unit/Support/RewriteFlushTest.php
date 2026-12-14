<?php
namespace Motored\Core\Tests\Unit\Support;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Motored\Core\Support\RewriteFlush;
use Motored\Core\Tests\Unit\TestCase;

final class RewriteFlushTest extends TestCase {

	public function test_outside_admin_init_the_flush_is_immediate_and_soft(): void {
		Functions\when( 'doing_action' )->justReturn( false );
		Functions\expect( 'flush_rewrite_rules' )->once()->with( false );
		RewriteFlush::request();
	}

	public function test_during_admin_init_several_requests_flush_once_at_the_end(): void {
		Functions\when( 'doing_action' )->justReturn( true );
		Functions\expect( 'flush_rewrite_rules' )->never();
		Actions\expectAdded( 'admin_init' )->once()->with( array( RewriteFlush::class, 'run' ), PHP_INT_MAX );
		RewriteFlush::request();
		RewriteFlush::request();
		RewriteFlush::request();
	}

	public function test_the_queued_flush_runs_once(): void {
		Functions\when( 'doing_action' )->justReturn( true );
		Functions\expect( 'flush_rewrite_rules' )->once()->with( false );
		RewriteFlush::request();
		RewriteFlush::run();
		RewriteFlush::run();
	}
}
