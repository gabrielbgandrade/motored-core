<?php
namespace Motored\Core\Tests\Unit;

use Brain\Monkey\Functions;
use Motored\Core\Api;
use Motored\Core\Modules\CatalogFilters\Config;
use Motored\Core\Modules\CatalogFilters\SearchFinder;
use Motored\Core\Support\Options;

final class ApiSearchFinderTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		SearchFinder::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
	}

	public function test_search_finder_is_false_and_mounts_nothing_when_the_module_is_disabled(): void {
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'no' ) );
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();
		$this->assertFalse( Api::search_finder() );
	}

	public function test_search_finder_is_true_when_enabled_and_idempotent(): void {
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'yes' ) );
		if ( ! defined( 'MOTORED_CORE_URL' ) ) {
			define( 'MOTORED_CORE_URL', 'https://example.test/wp-content/plugins/motored-core/' );
		}
		if ( ! defined( 'MOTORED_CORE_VERSION' ) ) {
			define( 'MOTORED_CORE_VERSION', 'test' );
		}
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'home_url' )->alias( static fn( $path = '/' ) => 'https://example.test' . $path );
		Functions\when( 'rest_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-json/' . $path );
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://example.test/tienda/' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_style_add_data' )->justReturn( true );
		Functions\expect( 'wp_enqueue_style' )->once();
		Functions\expect( 'wp_enqueue_script' )->once();
		Functions\expect( 'wp_add_inline_script' )->once();

		$this->assertTrue( Api::search_finder() );
		$this->assertTrue( Api::search_finder(), 'a second call reuses the same dialog' );
	}
}
