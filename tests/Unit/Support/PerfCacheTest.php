<?php
namespace Motored\Core\Tests\Unit\Support;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Compatibility\CompatCache;
use Motored\Core\Support\Cache;
use Motored\Core\Support\RateLimiter;
use Motored\Core\Tests\Unit\TestCase;

require_once dirname( __DIR__, 2 ) . '/stubs/object-cache.php';

/**
 * Server-load guards of the 2026-12 performance audit: rate limiter, stampede lock, debounced invalidation.
 */
final class PerfCacheTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
		CompatCache::reset();
	}

	protected function tearDown(): void {
		unset( $_SERVER['REMOTE_ADDR'] );
		CompatCache::reset();
		parent::tearDown();
	}

	public function test_rate_limiter_allows_up_to_the_limit_per_window_and_ip(): void {
		$now = 1_800_000_000;
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertTrue( RateLimiter::allow( 'demo', 3, 60, $now ) );
		}
		$this->assertFalse( RateLimiter::allow( 'demo', 3, 60, $now ) );
		// Another endpoint, another IP and the next window each have their own counter.
		$this->assertTrue( RateLimiter::allow( 'other', 3, 60, $now ) );
		$this->assertTrue( RateLimiter::allow( 'demo', 3, 60, $now + 60 ) );
		$_SERVER['REMOTE_ADDR'] = '203.0.113.8';
		$this->assertTrue( RateLimiter::allow( 'demo', 3, 60, $now ) );
	}

	public function test_rate_limiter_fails_open_without_a_persistent_cache(): void {
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertTrue( RateLimiter::allow( 'demo', 1, 60, 1_800_000_000 ) );
		}
	}

	public function test_remember_locked_serves_the_last_good_value_while_another_worker_rebuilds(): void {
		$calls    = 0;
		$producer = static function () use ( &$calls ): string {
			++$calls;
			return 'v' . $calls;
		};
		$this->assertSame( 'v1', Cache::remember_locked( 'feed', $producer, 300, 'demo' ) );
		$this->assertSame( 'v1', Cache::remember_locked( 'feed', $producer, 300, 'demo' ) );
		$this->assertSame( 1, $calls );

		// Invalidation while another worker holds the rebuild lock: the previous value is served, nothing recomputes.
		Cache::bump( 'demo' );
		$this->assertTrue( Cache::add( 'lock:demo:feed', 1, 30, 'stale' ) );
		$this->assertSame( 'v1', Cache::remember_locked( 'feed', $producer, 300, 'demo' ) );
		$this->assertSame( 1, $calls );

		// Lock released: the next request rebuilds once.
		Cache::delete( 'lock:demo:feed', 'stale' );
		$this->assertSame( 'v2', Cache::remember_locked( 'feed', $producer, 300, 'demo' ) );
		$this->assertSame( 'v2', Cache::remember_locked( 'feed', $producer, 300, 'demo' ) );
		$this->assertSame( 2, $calls );
	}

	public function test_remember_locked_releases_the_lock_when_the_producer_throws(): void {
		try {
			Cache::remember_locked(
				'boom',
				static function (): string {
					throw new \RuntimeException( 'db down' );
				},
				60,
				'demo'
			);
			$this->fail( 'The producer error must reach the caller.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'db down', $e->getMessage() );
		}
		$this->assertSame( 'ok', Cache::remember_locked( 'boom', static fn(): string => 'ok', 60, 'demo' ) );
	}

	public function test_get_many_returns_only_hits_keyed_by_the_short_key(): void {
		Cache::set( 'row:1', array( 'a' => 1 ), 60, 'demo' );
		Cache::set( 'row:2', false, 60, 'demo' );
		$this->assertSame(
			array(
				'row:1' => array( 'a' => 1 ),
				'row:2' => false,
			),
			Cache::get_many( array( 'row:1', 'row:2', 'row:3' ), 'demo' )
		);
	}

	public function test_compat_bumps_are_debounced_inside_a_request_and_across_requests(): void {
		$v1 = Cache::key( 'x', CompatCache::BUCKET_MATCHES );

		// First write of a request invalidates at once.
		CompatCache::bump_matches();
		$v2 = Cache::key( 'x', CompatCache::BUCKET_MATCHES );
		$this->assertNotSame( $v1, $v2 );

		// More writes in the same request: one trailing invalidation at shutdown.
		CompatCache::bump_matches();
		CompatCache::bump_matches();
		$this->assertSame( $v2, Cache::key( 'x', CompatCache::BUCKET_MATCHES ) );
		$this->assertNotFalse( has_action( 'shutdown', array( CompatCache::class, 'flush_pending' ) ) );
		CompatCache::flush_pending();
		$v3 = Cache::key( 'x', CompatCache::BUCKET_MATCHES );
		$this->assertNotSame( $v2, $v3 );

		// Next requests inside the window: no immediate invalidation, one trailing Action Scheduler run.
		Functions\expect( 'as_schedule_single_action' )
			->once()
			->with( \Mockery::type( 'int' ), CompatCache::TRAILING_HOOK, array( CompatCache::BUCKET_MATCHES ), 'motored-core', true )
			->andReturn( 5 );
		CompatCache::reset();
		CompatCache::bump_matches();
		CompatCache::reset();
		CompatCache::bump_matches();
		$this->assertSame( $v3, Cache::key( 'x', CompatCache::BUCKET_MATCHES ) );

		// The trailing run invalidates; unknown buckets are ignored.
		CompatCache::run_trailing( 'not_a_bucket' );
		$this->assertSame( $v3, Cache::key( 'x', CompatCache::BUCKET_MATCHES ) );
		CompatCache::run_trailing( CompatCache::BUCKET_MATCHES );
		$this->assertNotSame( $v3, Cache::key( 'x', CompatCache::BUCKET_MATCHES ) );
	}
}
