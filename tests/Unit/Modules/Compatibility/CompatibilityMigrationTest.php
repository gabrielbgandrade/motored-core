<?php
namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\FacetEngine;
use Motored\Core\Modules\CatalogFilters\SnapshotInvalidator;
use Motored\Core\Modules\Compatibility\CompatibilityMigration;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\InstallGallery\Config as GalleryConfig;
use Motored\Core\Plugin;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Migrations;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\TestWith;

require_once dirname( __DIR__, 3 ) . '/stubs/object-cache.php';

final class CompatibilityMigrationTest extends TestCase {

	public function test_defines_all_seven_tables_without_variation_id_or_nullable_year_to(): void {
		$statements = CompatibilityMigration::statements( 'wp_motored_', 'DEFAULT CHARSET=utf8mb4' );
		$this->assertCount( 7, $statements );
		$joined = implode( "\n", $statements );

		foreach ( array(
			'wp_motored_compat_brands',
			'wp_motored_compat_models',
			'wp_motored_compat_versions',
			'wp_motored_compat_sizes',
			'wp_motored_compat_fitments',
			'wp_motored_compat_equivalences',
			'wp_motored_compat_product_index',
		) as $table ) {
			$this->assertStringContainsString( "CREATE TABLE {$table}", $joined );
		}

		// Simple products only: no variation_id in product_index.
		$this->assertStringNotContainsString( 'variation_id', $statements[6] );
		$this->assertStringContainsString( 'PRIMARY KEY  (product_id)', $statements[6] );
		// year_to uses 0 sentinel instead of NULL so UNIQUE KEY natural_key deduplicates reliably.
		$this->assertStringContainsString( 'year_to smallint(5) unsigned NOT NULL DEFAULT 0', $statements[2] );
		$this->assertStringContainsString( 'notes text DEFAULT NULL', $statements[2] );
		$this->assertStringContainsString( "style varchar(64) NOT NULL DEFAULT ''", $statements[1] );
	}

	public function test_migration_up_runs_dbdelta_for_every_table(): void {
		$wpdb         = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_charset_collate' )->andReturn( 'DEFAULT CHARSET=utf8mb4' );
		$GLOBALS['wpdb'] = $wpdb;

		$calls = 0;
		Functions\when( 'dbDelta' )->alias(
			function () use ( &$calls ) {
				++$calls;
				return array();
			}
		);
		$this->assertTrue( CompatibilityMigration::up() );
		$this->assertSame( 14, $calls );
	}

	public function test_migration_2026112101_backfills_in_stock_from_postmeta(): void {
		$wpdb           = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix   = 'wp_';
		$wpdb->postmeta = 'wp_postmeta';
		$wpdb->shouldReceive( 'get_charset_collate' )->andReturn( 'DEFAULT CHARSET=utf8mb4' );
		$wpdb->shouldReceive( 'query' )->once()->with( \Mockery::pattern( '/UPDATE wp_motored_compat_product_index.*_stock_status/s' ) )->andReturn( 5 );
		$GLOBALS['wpdb'] = $wpdb;

		Functions\when( 'dbDelta' )->justReturn( array() );
		$this->assertTrue( CompatibilityMigration::up_2026112101() );
	}

	#[TestWith( array( false ) )]
	#[TestWith( array( true ) )]
	public function test_pending_catalog_label_migration_reaches_the_latest_version_once( bool $persistent ): void {
		$this->fake_storage();
		$this->fake_logger();
		$this->options[ Migrations::OPTION ] = '2026112407';
		$this->options['motored_install_gallery'] = array( 'placement' => GalleryConfig::PLACE_BEFORE_TABS );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( $persistent );
		Functions\when( '__' )->returnArg();
		Functions\when( 'wc_attribute_taxonomy_id_by_name' )->justReturn( 1 );
		Functions\when( 'wc_get_attribute' )->justReturn( (object) array( 'name' => 'Old label', 'slug' => 'pa_posicion' ) );
		Functions\expect( 'wc_update_attribute' )->times( count( TireSpecs::attribute_order_map() ) )->andReturn( 1 );
		Functions\when( 'is_wp_error' )->alias( static fn( $value ) => $value instanceof \WP_Error );
		Functions\when( 'taxonomy_exists' )->justReturn( true );
		Functions\when( 'get_term_by' )->justReturn( false );
		Functions\when( 'wp_insert_term' )->justReturn( array( 'term_id' => 3 ) );
		Functions\when( 'update_term_meta' )->justReturn( true );

		$wpdb = \Mockery::mock( 'wpdb_fake' );
		$wpdb->options = 'wp_options';
		$wpdb->shouldReceive( 'prepare' )->andReturnArg( 0 );
		$wpdb->shouldReceive( 'query' )->once()->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;
		$before = SnapshotInvalidator::version();
		if ( $persistent ) {
			Cache::set( FacetEngine::SNAPSHOT_KEY, array( 'stale' ), 30, SnapshotInvalidator::BUCKET );
			Cache::set( FacetEngine::SNAPSHOT_SEARCH_KEY, array( 'stale' ), 30, SnapshotInvalidator::BUCKET );
		}

		// Only the catalog-label window: later migrations (Stories schema, …) need their own database fakes.
		$migrations = new Migrations(
			array_filter( Plugin::migrations(), static fn( $id ): bool => (string) $id <= '2026112602', ARRAY_FILTER_USE_KEY )
		);
		$this->assertSame( 2, $migrations->run() );
		$this->assertSame( '2026112602', $this->options[ Migrations::OPTION ] );
		$this->assertSame( 0, $migrations->run() );
		$this->assertSame( GalleryConfig::PLACE_BELOW_GALLERY, $this->options['motored_install_gallery']['placement'] );
		$this->assertNotSame( $before, SnapshotInvalidator::version() );
		if ( $persistent ) {
			$this->assertNull( Cache::get( FacetEngine::SNAPSHOT_KEY, SnapshotInvalidator::BUCKET ) );
			$this->assertNull( Cache::get( FacetEngine::SNAPSHOT_SEARCH_KEY, SnapshotInvalidator::BUCKET ) );
		} else {
			$this->assertFalse( $this->autoload[ SnapshotInvalidator::VERSION_OPT ] );
		}
	}
}
