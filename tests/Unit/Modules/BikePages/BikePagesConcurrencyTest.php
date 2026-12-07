<?php
namespace Motored\Core\Tests\Unit\Modules\BikePages;

use Brain\Monkey\Functions;
use Motored\Core\Modules\BikePages\BikePageSync;
use Motored\Core\Modules\BikePages\Config;
use Motored\Core\Modules\BikePages\DemandStore;
use Motored\Core\Modules\BikePages\Signature;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\Db;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Concurrency and performance follow-ups: per-model sync lock, deterministic extra slugs, the demand insert race and
 * the indexability sweep that only writes what changed.
 */
final class BikePagesConcurrencyTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * @param list<int|false> $inserts Results of successive lock INSERTs.
	 * @param mixed           $held    Value the lock row holds.
	 * @param int             $deleted Rows removed by the compare-and-delete.
	 */
	private function lock_wpdb( array $inserts, $held = null, int $deleted = 0 ): object {
		$wpdb          = \Mockery::mock( 'wpdb_lock' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing( static fn( $sql ) => (string) $sql );
		$wpdb->shouldReceive( 'query' )->andReturnUsing(
			static function ( $sql ) use ( &$inserts, $deleted ) {
				return str_starts_with( (string) $sql, 'DELETE' ) ? $deleted : array_shift( $inserts );
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturn( $held );
		$GLOBALS['wpdb'] = $wpdb;
		return $wpdb;
	}

	public function test_expiring_lock_is_free_busy_or_taken_over_when_abandoned(): void {
		$this->lock_wpdb( array( 1 ) );
		$this->assertTrue( Db::acquire_expiring_lock( 'motored_x', 300 ) );

		// Held by a live owner.
		$this->lock_wpdb( array( 0 ), (string) ( time() - 10 ) );
		$this->assertFalse( Db::acquire_expiring_lock( 'motored_x', 300 ) );

		// A plain "locked" row (acquire_option_lock) is never taken over.
		$this->lock_wpdb( array( 0 ), 'locked', 1 );
		$this->assertFalse( Db::acquire_expiring_lock( 'motored_x', 300 ) );

		// Abandoned: deleted by value, then re-inserted.
		$this->lock_wpdb( array( 0, 1 ), (string) ( time() - 900 ), 1 );
		$this->assertTrue( Db::acquire_expiring_lock( 'motored_x', 300 ) );

		// Another process stole it first: the compare-and-delete removes nothing.
		$this->lock_wpdb( array( 0, 1 ), (string) ( time() - 900 ), 0 );
		$this->assertFalse( Db::acquire_expiring_lock( 'motored_x', 300 ) );
	}

	public function test_busy_model_is_retried_later_instead_of_synced_twice(): void {
		$this->lock_wpdb( array( 0 ), (string) time() );
		Functions\expect( 'as_schedule_single_action' )
			->once()
			->with( \Mockery::type( 'int' ), BikePageSync::SYNC_MODEL_HOOK, array( 5 ), 'motored-core', true )
			->andReturn( 3 );
		Functions\expect( 'switch_to_locale' )->never();

		$stats = ( new BikePageSync() )->sync_model( 5 );

		$this->assertSame( array( 'created' => 0, 'updated' => 0, 'trashed' => 0 ), $stats );
	}

	/**
	 * @param string $sig  Signature key.
	 * @param string $year Year slug.
	 */
	private static function group( string $sig, string $year ): array {
		return array(
			'sig_key'   => $sig,
			'sig_hash'  => 'abcdef' . $sig,
			'base_slug' => 'honda-cb',
			'year_slug' => $year,
		);
	}

	public function test_colliding_extra_slugs_get_stable_distinct_urls(): void {
		$groups = array(
			self::group( 'a', 'honda-cb-2017' ),
			self::group( 'b', 'honda-cb-2017' ),
			self::group( 'c', 'honda-cb' ), // No year: its year slug collapses to the base slug.
		);
		$slugs  = array_column( Signature::assign_post_slugs( $groups, array() ), 'post_slug' );
		$this->assertSame( 'honda-cb', $slugs[0] );
		$this->assertSame( 'honda-cb-2017', $slugs[1] );
		$this->assertStringStartsWith( 'honda-cb-', $slugs[2] );
		$this->assertCount( 3, array_unique( $slugs ) );
		// Same input, same output on every sync.
		$this->assertSame( $slugs, array_column( Signature::assign_post_slugs( $groups, array() ), 'post_slug' ) );

		// A page already on the contested year slug keeps it; the newcomer gets the suffix.
		$groups[] = self::group( 'd', 'honda-cb-2017' );
		$sticky   = Signature::assign_post_slugs( $groups, array( 'a' => 'honda-cb', 'd' => 'honda-cb-2017' ) );
		$this->assertSame( 'honda-cb-2017', $sticky[3]['post_slug'] );
		$this->assertNotSame( 'honda-cb-2017', $sticky[1]['post_slug'] );
	}

	public function test_insert_race_on_first_subscription_is_a_duplicate_not_an_error(): void {
		Functions\when( 'sanitize_email' )->alias( static fn( $e ) => filter_var( trim( (string) $e ), FILTER_VALIDATE_EMAIL ) ? trim( (string) $e ) : '' );
		Functions\when( 'wp_salt' )->justReturn( 'salt' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		$wpdb         = \Mockery::mock( 'wpdb_demand' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnArg( 0 );
		$wpdb->shouldReceive( 'get_row' )->andReturn(
			array(
				'id'         => 10,
				'model_id'   => 3,
				'slug'       => 'benelli-trk-502-2017',
				'year_from'  => 2017,
				'year_to'    => 0,
				'variant'    => '',
				'status'     => 'published',
				'brand_name' => 'Benelli',
				'model_name' => 'TRK 502',
			)
		);
		$wpdb->shouldReceive( 'get_results' )->andReturn(
			array(
				array(
					'id'               => 1,
					'version_id'       => 10,
					'position'         => TireSpecs::POS_FRONT,
					'size_id'          => 5,
					'canonical'        => '120/70-17',
					'fit_type'         => TireSpecs::FIT_OEM,
					'min_load'         => null,
					'min_speed_rank'   => null,
					'req_construction' => 'radial',
					'designation'      => '120/70ZR17',
					'source'           => 'manual',
					'note'             => '',
				),
			)
		);
		// Lookup finds nothing, the insert loses the race, the re-read finds the winner's row.
		$wpdb->shouldReceive( 'get_var' )->twice()->andReturn( 0, 91 );
		$wpdb->shouldReceive( 'insert' )->once()->andReturn( false );
		$GLOBALS['wpdb'] = $wpdb;
		Functions\expect( 'do_action' )->never();

		$res = DemandStore::record(
			array(
				'moto'     => 'benelli-trk-502-2017',
				'position' => 'front',
				'contact'  => 'rider@example.com',
				'consent'  => true,
			)
		);

		$this->assertSame( array( 'ok' => true, 'id' => 91, 'duplicate' => true, 'error' => '' ), $res );
	}
}
