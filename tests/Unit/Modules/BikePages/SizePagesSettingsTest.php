<?php
namespace Motored\Core\Tests\Unit\Modules\BikePages;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Motored\Core\Modules\BikePages\Config;
use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Saving "Tire size pages" must generate them; catalog changes keep them in step (the reported bug: only the
 * "Regenerate" button ever built them).
 */
final class SizePagesSettingsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
	}

	/**
	 * @param string $dimension_pages 'yes' or 'no'.
	 */
	private function set_dimension_pages( string $dimension_pages ): void {
		$this->options[ 'motored_' . Config::OPTION_KEY ] = array_merge(
			Config::DEFAULTS,
			array(
				'enabled'         => 'yes',
				'dimension_pages' => $dimension_pages,
			)
		);
		Options::forget( Config::OPTION_KEY );
	}

	public function test_options_forget_drops_the_request_memo(): void {
		$this->set_dimension_pages( 'no' );
		$this->assertFalse( Config::dimension_pages() );
		// WooCommerce's settings save writes the option behind the memo's back.
		$this->options[ 'motored_' . Config::OPTION_KEY ]['dimension_pages'] = 'yes';
		$this->assertFalse( Config::dimension_pages() );
		Options::forget( Config::OPTION_KEY );
		$this->assertTrue( Config::dimension_pages() );
	}

	public function test_enabling_schedules_the_sync_and_refreshes_rewrites(): void {
		$this->options[ SizePages::REWRITE_VER_OPT ] = 'old';
		Functions\expect( 'as_schedule_single_action' )
			->once()
			->with( \Mockery::type( 'int' ), SizePages::SYNC_HOOK, array( 0 ), 'motored-core', true )
			->andReturn( 7 );

		SizePages::on_settings_saved( true );

		$this->assertArrayNotHasKey( SizePages::REWRITE_VER_OPT, $this->options );
	}

	public function test_disabling_drops_rules_once_and_schedules_nothing(): void {
		$this->options[ SizePages::REWRITE_VER_OPT ] = 'v';
		Functions\expect( 'as_schedule_single_action' )->never();
		Functions\when( 'post_type_exists' )->justReturn( true );
		Functions\expect( 'unregister_post_type' )->once()->with( SizePages::POST_TYPE );
		Functions\expect( 'flush_rewrite_rules' )->once()->with( false );

		SizePages::on_settings_saved( false );
		// Saved again while already off: nothing left to flush.
		SizePages::on_settings_saved( false );

		$this->assertArrayNotHasKey( SizePages::REWRITE_VER_OPT, $this->options );
	}

	public function test_catalog_listeners_only_when_size_pages_are_on(): void {
		$this->set_dimension_pages( 'no' );
		SizePages::register_listeners();
		$this->assertFalse( has_action( 'motored_compat_catalog_changed', array( SizePages::class, 'queue_resync' ) ) );

		$this->set_dimension_pages( 'yes' );
		SizePages::register_listeners();
		$this->assertNotFalse( has_action( 'motored_compat_catalog_changed', array( SizePages::class, 'queue_resync' ) ) );
		$this->assertNotFalse( has_action( 'motored_compat_product_index_changed', array( SizePages::class, 'queue_resync' ) ) );
	}

	public function test_catalog_changes_queue_one_debounced_sync(): void {
		Functions\expect( 'as_schedule_single_action' )
			->once()
			->with(
				\Mockery::on( static fn( $ts ) => is_int( $ts ) && $ts >= time() + 100 ),
				SizePages::SYNC_HOOK,
				array( 0 ),
				'motored-core',
				true
			)
			->andReturn( 9 );

		SizePages::queue_resync();
	}
}
