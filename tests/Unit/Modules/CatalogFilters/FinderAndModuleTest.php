<?php
namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\CatalogFiltersModule;
use Motored\Core\Modules\CatalogFilters\Config;
use Motored\Core\Modules\CatalogFilters\FacetEngine;
use Motored\Core\Modules\CatalogFilters\FilterRenderer;
use Motored\Core\Modules\CatalogFilters\FilterWidget;
use Motored\Core\Modules\CatalogFilters\ProductSearch;
use Motored\Core\Modules\CatalogFilters\QueryFilter;
use Motored\Core\Modules\CatalogFilters\RestController;
use Motored\Core\Modules\CatalogFilters\SearchBikeSuggest;
use Motored\Core\Modules\CatalogFilters\SearchFinder;
use Motored\Core\Modules\CatalogFilters\SearchShortcode;
use Motored\Core\Modules\CatalogFilters\StorefrontAssets;
use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\CompatListRenderer;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class FinderAndModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'MOTORED_CORE_URL' ) ) {
			define( 'MOTORED_CORE_URL', 'https://example.test/wp-content/plugins/motored-core/' );
		}
		if ( ! defined( 'MOTORED_CORE_VERSION' ) ) {
			define( 'MOTORED_CORE_VERSION', 'test' );
		}
		$this->fake_storage();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'add_query_arg' )->alias(
			static fn( $args, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args )
		);
	}

	/**
	 * Finder rows as CatalogRepository::finder_model_index() builds them.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function finder_index(): array {
		return CatalogRepository::group_finder_rows(
			array(
				array( 'slug' => 'benelli-trk-502-2017-actual', 'year_from' => 2017, 'year_to' => 0, 'variant' => '', 'model_id' => 1, 'model_name' => 'TRK 502', 'cc' => 500, 'aliases' => '', 'brand_name' => 'Benelli' ),
				array( 'slug' => 'benelli-trk-251-2020-actual', 'year_from' => 2020, 'year_to' => 0, 'variant' => '', 'model_id' => 2, 'model_name' => 'TRK 251', 'cc' => 249, 'aliases' => '', 'brand_name' => 'Benelli' ),
				array( 'slug' => 'benelli-trk-251-2017-2019', 'year_from' => 2017, 'year_to' => 2019, 'variant' => '', 'model_id' => 2, 'model_name' => 'TRK 251', 'cc' => 249, 'aliases' => '', 'brand_name' => 'Benelli' ),
				array( 'slug' => 'harley-davidson-fltrk-2020-actual', 'year_from' => 2020, 'year_to' => 0, 'variant' => '', 'model_id' => 3, 'model_name' => 'FLTRK Road Glide Limited', 'cc' => 1868, 'aliases' => '', 'brand_name' => 'Harley-Davidson' ),
				array( 'slug' => 'honda-xr-250-tornado-2001-2024', 'year_from' => 2001, 'year_to' => 2024, 'variant' => '', 'model_id' => 4, 'model_name' => 'XR 250 Tornado', 'cc' => 249, 'aliases' => 'Tornado 250', 'brand_name' => 'Honda' ),
			)
		);
	}

	public function test_finder_index_groups_versions_by_model_with_years_span_and_displacement(): void {
		$index = $this->finder_index();
		$this->assertCount( 4, $index );
		$trk = $index[1];
		$this->assertSame( array( 'Benelli', 'TRK 251', 249, '2017+' ), array( $trk['b'], $trk['m'], $trk['cc'], $trk['y'] ) );
		$this->assertSame( array( 'benelli-trk-251-2020-actual', 'benelli-trk-251-2017-2019' ), array_column( $trk['v'], 's' ) );
		$this->assertSame( array( '2020+', '2017–2019' ), array_column( $trk['v'], 'y' ) );
		$this->assertSame( '2001–2024', $index[3]['y'] );
	}

	public function test_finder_matches_brand_model_aliases_ignoring_case_spacing_and_ranks_model_prefix_first(): void {
		$index = $this->finder_index();
		$this->assertSame( array(), RestController::find_models( 'b', $index )['models'] );

		$trk = RestController::find_models( 'trk 25', $index );
		$this->assertSame( array( 'TRK 251' ), array_column( $trk['models'], 'model' ) );
		$this->assertSame( 249, $trk['models'][0]['cc'] );
		$this->assertCount( 2, $trk['models'][0]['versions'] );

		// "trk" starts the Benelli model names, so they come before the Harley whose name only contains it.
		$this->assertSame( array( 'TRK 251', 'TRK 502', 'FLTRK Road Glide Limited' ), array_column( RestController::find_models( 'TRK', $index )['models'], 'model' ) );

		// A brand lists all its models; "brand model" and compact spellings both work.
		$this->assertSame( array( 'TRK 251', 'TRK 502' ), array_column( RestController::find_models( 'benelli', $index )['models'], 'model' ) );
		foreach ( array( 'benelli trk251', 'Benelli TRK-251', 'trk251' ) as $q ) {
			$this->assertSame( 'TRK 251', RestController::find_models( $q, $index )['models'][0]['model'] ?? '', $q );
		}
		$this->assertSame( 'XR 250 Tornado', RestController::find_models( 'tornado', $index )['models'][0]['model'] );

		$capped = RestController::find_models( 'benelli', $index, 1 );
		$this->assertCount( 1, $capped['models'] );
		$this->assertSame( 1, $capped['more'] );
		$this->assertSame( array(), RestController::find_models( 'pirelli', $index )['models'] );
	}

	public function test_xtz_year_gap_stays_explicit_and_abs_alias_does_not_match_sin_abs(): void {
		$family = array( 'model_id' => 42, 'model_name' => 'XTZ 250', 'brand_name' => 'Yamaha', 'aliases' => 'XTZ250 ABS, Lander 250' );
		$index = CatalogRepository::group_finder_rows(
			array(
				$family + array( 'slug' => 'new', 'variant' => 'ABS', 'year_from' => 2026, 'year_to' => 0 ),
				$family + array( 'slug' => 'old', 'variant' => 'Sin ABS', 'year_from' => 2014, 'year_to' => 2018 ),
			)
		);
		foreach ( array( 'XTZ250', 'XTZ 250', 'XTZ-250', 'lander 250', 'cubiertas para mi moto YÁMAHA  XTZ-250 modelo 2025' ) as $q ) {
			$model = RestController::find_models( $q, $index )['models'][0];
			$this->assertSame( 'XTZ 250', $model['model'], $q );
			$this->assertSame( '2026+, 2014–2018', $model['years'], $q );
		}
		foreach ( array( 'yamaha xtz250 abs modelo 2025', 'Yamaha XTZ 250 ABS', 'yamahaxtz250abs', 'xtz250abs año 2026' ) as $q ) {
			$model = RestController::find_models( $q, $index )['models'][0];
			$this->assertSame( array( 'new' ), array_column( $model['versions'], 'slug' ), $q );
			$this->assertSame( '2026+', $model['years'] );
		}
		$this->assertTrue( SearchBikeSuggest::models_for( 'xtz 250 abs modelo 2025', $index )[0]['missing_year'] );
		$this->assertSame( array( '2014–2018' ), array_column( SearchBikeSuggest::models_for( 'xtz 250 2017', $index ), 'years' ) );
		$model = RestController::find_models( 'xtz 250 sin abs', $index )['models'][0];
		$this->assertSame( array( 'old' ), array_column( $model['versions'], 'slug' ) );
	}

	public function test_size_queries_still_parse_any_separator(): void {
		foreach ( array( '120 70 17', '120-70-17', '120/70 17' ) as $size_query ) {
			$parsed = ProductSearch::analyze_query( $size_query );
			$this->assertSame( '120/70-17', $parsed['sizes'][0]['canonical'] );
			$this->assertSame( array(), $parsed['tokens'] );
		}
	}

	public function test_finder_never_mounts_when_disabled_and_the_header_field_stays_a_plain_search(): void {
		SearchFinder::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'no' ) );
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();
		$this->assertFalse( SearchFinder::mount() );
	}

	public function test_header_field_opens_the_finder_and_mounts_it_once(): void {
		SearchFinder::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'yes' ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) $k ) );
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, is_array( $a ) ? $a : array() ) );
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'wp_unique_id' )->justReturn( '7' );
		Functions\when( 'home_url' )->alias( static fn( $path = '/' ) => 'https://example.test' . $path );
		Functions\when( 'rest_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-json/' . $path );
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://example.test/tienda/' );
		Functions\when( 'get_search_query' )->justReturn( '' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		foreach ( array( 'esc_url', 'esc_attr', 'esc_html' ) as $fn ) {
			Functions\when( $fn )->returnArg();
		}
		foreach ( array( 'esc_html_e', 'esc_attr_e' ) as $fn ) {
			Functions\when( $fn )->echoArg();
		}
		Functions\expect( 'wp_enqueue_style' )->once();
		Functions\expect( 'wp_enqueue_script' )->once();
		Functions\expect( 'wp_add_inline_script' )->once();
		Functions\when( 'wp_style_add_data' )->justReturn( true );

		$html = ( new SearchShortcode() )->render( array( 'layout' => 'smart' ) );
		$this->assertStringContainsString( 'data-motored-search-open', $html );
		$this->assertStringContainsString( 'aria-controls="motored-finder"', $html );
		$this->assertStringContainsString( 'name="s"', $html, 'without JS the field still runs a product search' );
		$this->assertStringNotContainsString( 'motored-suggest', $html );
		$this->assertTrue( SearchFinder::mount(), 'a second header (mobile) reuses the same dialog' );
	}

	/**
	 * Stubs what SearchFinder::mount() reads and returns the captured enqueue calls.
	 *
	 * @param bool $compat   Whether the Compatibility module is on.
	 * @param bool $checkout Whether this is the checkout page.
	 * @param bool $ajax     Whether this is an AJAX request.
	 * @return \stdClass Captured `styles`, `scripts` and `inline` data keyed by handle.
	 */
	private function mount_env( bool $compat, bool $checkout = false, bool $ajax = false ): \stdClass {
		SearchFinder::reset();
		$garage = new \ReflectionProperty( \Motored\Core\Modules\MiGarage\GarageAssets::class, 'enqueued' );
		$garage->setValue( null, false );
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'yes' ) );
		Options::register_defaults( \Motored\Core\Modules\Compatibility\Config::OPTION_KEY, \Motored\Core\Modules\Compatibility\Config::DEFAULTS );
		$this->options['motored_compatibility'] = array_merge( \Motored\Core\Modules\Compatibility\Config::DEFAULTS, array( 'enabled' => $compat ? 'yes' : 'no' ) );

		Functions\when( 'is_checkout' )->justReturn( $checkout );
		Functions\when( 'wp_doing_ajax' )->justReturn( $ajax );
		Functions\when( 'did_action' )->justReturn( 0 );
		Functions\when( 'home_url' )->alias( static fn( $path = '/' ) => 'https://example.test' . $path );
		Functions\when( 'rest_url' )->alias( static fn( $path = '' ) => 'https://example.test/wp-json/' . $path );
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://example.test/tienda/' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_style_add_data' )->justReturn( true );
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'untrailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) );
		Functions\when( 'wp_create_nonce' )->justReturn( 'nonce' );
		Functions\when( 'wp_login_url' )->justReturn( 'https://example.test/wp-login.php' );

		$calls          = new \stdClass();
		$calls->styles  = array();
		$calls->scripts = array();
		$calls->inline  = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( $handle, $src = '' ) use ( $calls ): void {
				$calls->styles = array_merge( $calls->styles, array( $handle => $src ) );
			}
		);
		Functions\when( 'wp_enqueue_script' )->alias(
			static function ( $handle, $src = '' ) use ( $calls ): void {
				$calls->scripts = array_merge( $calls->scripts, array( $handle => $src ) );
			}
		);
		Functions\when( 'wp_add_inline_script' )->alias(
			static function ( $handle, $data ) use ( $calls ): void {
				$calls->inline = array_merge( $calls->inline, array( $handle => $data ) );
			}
		);
		return $calls;
	}

	public function test_mount_enqueues_the_trigger_stylesheet_and_hands_the_dialog_stylesheet_to_the_script(): void {
		$calls = $this->mount_env( true );
		$this->assertTrue( SearchFinder::mount() );

		$this->assertSame( array( 'motored-finder-trigger' ), array_keys( $calls->styles ) );
		$this->assertStringEndsWith( 'assets/css/search-trigger.css', $calls->styles['motored-finder-trigger'] );
		$this->assertArrayNotHasKey( 'motored-finder', $calls->styles, 'the dialog stylesheet is fetched by the script on first intent' );

		$this->assertStringStartsWith( 'window.motoredFinderCfg=', $calls->inline['motored-finder'] );
		$cfg = json_decode( substr( rtrim( $calls->inline['motored-finder'], ';' ), strlen( 'window.motoredFinderCfg=' ) ), true );
		$this->assertStringContainsString( 'assets/css/search-finder.css?ver=', $cfg['css'] );
		$this->assertSame( 'product_brand', $cfg['brandParam'] );
		foreach ( array( 'pickBrand', 'options', 'tryAgain' ) as $key ) {
			$this->assertNotEmpty( $cfg['i18n'][ $key ], $key );
		}
	}

	public function test_mount_loads_the_mi_garage_script_with_compatibility(): void {
		$calls = $this->mount_env( true );
		$this->assertTrue( SearchFinder::mount() );
		$this->assertArrayHasKey( 'motored-compat-garage', $calls->scripts );
		$this->assertArrayHasKey( 'motored-finder', $calls->scripts );
	}

	public function test_mount_skips_the_mi_garage_script_without_compatibility(): void {
		$calls = $this->mount_env( false );
		$this->assertTrue( SearchFinder::mount() );
		$this->assertArrayNotHasKey( 'motored-compat-garage', $calls->scripts );
		$this->assertSame( array( 'motored-finder' ), array_keys( $calls->scripts ) );
	}

	public function test_mount_never_runs_on_checkout(): void {
		$calls = $this->mount_env( true, true );
		$this->assertFalse( SearchFinder::mount() );
		$this->assertSame( array(), $calls->scripts );
		$this->assertSame( array(), $calls->styles );
	}

	public function test_mount_never_runs_in_ajax(): void {
		$calls = $this->mount_env( true, false, true );
		$this->assertFalse( SearchFinder::mount() );
		$this->assertSame( array(), $calls->scripts );
		$this->assertSame( array(), $calls->styles );
	}

	public function test_mount_queues_once(): void {
		$calls = $this->mount_env( true );
		$this->assertTrue( SearchFinder::mount() );
		$before = array( $calls->scripts, $calls->styles );
		$this->assertTrue( SearchFinder::mount() );
		$this->assertSame( $before, array( $calls->scripts, $calls->styles ), 'the second call queues nothing new' );
	}

	public function test_module_register_performs_zero_option_reads_and_zero_asset_enqueues(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'add_shortcode' )->justReturn( null );
		Functions\expect( 'get_option' )->never();
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();

		$mod = new CatalogFiltersModule();
		$this->assertSame( 'catalog_filters', $mod->id() );
		$this->assertTrue( $mod->should_load( new Context() ) );
		$mod->register();
	}

	#[DataProvider( 'non_frontend_non_admin_contexts' )]
	public function test_module_registers_widget_in_rest_cron_and_wc_ajax_contexts( bool $doing_cron, string $request_uri, string $wc_ajax ): void {
		$prev_uri = $_SERVER['REQUEST_URI'] ?? null;
		$prev_get = $_GET;
		try {
			$_SERVER['REQUEST_URI'] = $request_uri;
			$_GET                   = '' !== $wc_ajax ? array( 'wc-ajax' => $wc_ajax ) : array();

			Functions\when( 'is_admin' )->justReturn( false );
			Functions\when( 'wp_doing_ajax' )->justReturn( false );
			Functions\when( 'wp_doing_cron' )->justReturn( $doing_cron );
			Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
			Functions\when( 'sanitize_text_field' )->returnArg();
			Functions\when( 'add_shortcode' )->justReturn( null );
			Functions\expect( 'get_option' )->never();
			Functions\expect( 'wp_enqueue_script' )->never();
			Functions\expect( 'wp_enqueue_style' )->never();

			$mod = new CatalogFiltersModule();
			Actions\expectAdded( 'widgets_init' )->once()->with( array( $mod, 'register_widget' ) );

			$this->assertTrue( $mod->should_load( new Context() ) );
			$mod->register();
		} finally {
			if ( null === $prev_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $prev_uri;
			}
			$_GET = $prev_get;
		}
	}

	/**
	 * @return array<string,array{bool,string,string}>
	 */
	public static function non_frontend_non_admin_contexts(): array {
		return array(
			'rest'    => array( false, '/wp-json/wp/v2/sidebars', '' ),
			'cron'    => array( true, '/wp-cron.php', '' ),
			'wc-ajax' => array( false, '/?wc-ajax=get_refreshed_fragments', 'get_refreshed_fragments' ),
		);
	}

	public function test_filter_widget_exposes_instance_in_rest(): void {
		if ( ! class_exists( 'WP_Widget' ) ) {
			eval(
				'class WP_Widget {
					public string $id_base = "";
					public string $name = "";
					public array $widget_options = array();
					public array $control_options = array();
					public function __construct( $id_base, $name, $widget_options = array(), $control_options = array() ) {
						$this->id_base         = (string) $id_base;
						$this->name            = (string) $name;
						$this->widget_options  = (array) $widget_options;
						$this->control_options = (array) $control_options;
					}
				}'
			);
		}

		$widget = new FilterWidget();
		$this->assertSame( 'motored_catalog_filters', $widget->id_base );
		$this->assertTrue( $widget->widget_options['show_instance_in_rest'] ?? false );
	}

	public function test_compat_list_renderer_groups_by_brand_and_formats_entries(): void {
		$items   = array(
			array( 'brand' => 'Yamaha', 'model' => 'MT-03', 'variant' => '', 'years' => '2016–2024', 'positions' => array( TireSpecs::POS_FRONT ), 'match' => TireSpecs::FIT_OEM, 'equiv_from' => '' ),
			array( 'brand' => 'Honda', 'model' => 'XR 250 Tornado', 'variant' => '', 'years' => '2001–2024', 'positions' => array( TireSpecs::POS_REAR ), 'match' => TireSpecs::FIT_EQUIV, 'equiv_from' => '4.10-18' ),
		);
		$grouped = CompatListRenderer::group_by_brand( $items );
		$this->assertSame( array( 'Honda', 'Yamaha' ), array_keys( $grouped ) );

		$formatted = CompatListRenderer::format_entry( $grouped['Honda'][0] );
		$this->assertStringContainsString( 'XR 250 Tornado', $formatted );
		$this->assertStringContainsString( 'Rear', $formatted );
		$this->assertStringContainsString( '4.10-18', $formatted );
	}

	public function test_disabled_module_outputs_nothing_enqueues_no_assets_and_skips_query_hooks(): void {
		StorefrontAssets::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'no' ) );

		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) $k ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'shortcode_atts' )->alias( static fn( $d, $a ) => array_merge( $d, is_array( $a ) ? $a : array() ) );
		Functions\expect( 'wp_enqueue_script' )->never();
		Functions\expect( 'wp_enqueue_style' )->never();
		Functions\expect( 'wc_get_product_ids_on_sale' )->never();

		$this->assertSame( '', ( new SearchShortcode() )->render( array() ) );
		$this->assertSame( '', ( new FilterRenderer() )->shortcode( array() ) );

		if ( ! class_exists( 'WP_Query' ) ) {
			eval( 'class WP_Query { public array $vars = array(); public function get($k, $d = "") { return $this->vars[$k] ?? $d; } public function set($k, $v) { $this->vars[$k] = $v; } public function is_search() { return false; } public function is_main_query() { return true; } public function is_feed() { return false; } public function is_preview() { return false; } public function is_post_type_archive($pt = "") { return false; } public function is_tax($tax = "", $term = "") { return false; } }' );
		}
		$_GET['oferta']        = '1';
		$_GET['filter_rodado'] = '17';
		$q                     = new \WP_Query();
		$qf                    = new QueryFilter();
		$qf->filter_product_query( $q );
		$this->assertSame( '', $q->get( 'post__in' ) );
		$this->assertSame( array(), $qf->robots_noindex( array() ) );
		$_GET = array();
	}

	public function test_rest_controller_registers_sizes_and_finder_routes(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'yes' ) );
		Options::register_defaults( \Motored\Core\Modules\Compatibility\Config::OPTION_KEY, \Motored\Core\Modules\Compatibility\Config::DEFAULTS );
		$this->options['motored_compatibility'] = array_merge( \Motored\Core\Modules\Compatibility\Config::DEFAULTS, array( 'enabled' => 'yes' ) );

		$routes = array();
		Functions\when( 'register_rest_route' )->alias(
			static function ( $ns, $route ) use ( &$routes ): void {
				$routes[] = $ns . $route;
			}
		);

		( new RestController() )->register_routes();
		$this->assertContains( 'motored/v1/filters/sizes/(?P<ver>[a-zA-Z0-9_-]+)', $routes );
		$this->assertContains( 'motored/v1/filters/sizes', $routes );
		$this->assertContains( 'motored/v1/finder/bikes', $routes );
		$this->assertContains( 'motored/v1/finder/products', $routes );
		$this->assertNotContains( 'motored/v1/filters/suggest', $routes );
		$this->assertNotContains( 'motored/v1/filters/trending', $routes );
	}

	public function test_product_search_matches_single_and_kit_sizes_from_title_without_technical_attributes(): void {
		Functions\when( 'home_url' )->alias( static fn( $path = '/' ) => 'https://example.test' . $path );

		$docs = array(
			ProductSearch::compile_document(
				array(
					'id'       => 101,
					'title'    => 'Cubierta Pirelli 120/80-18 62S TT MT60',
					'in_stock' => true,
				)
			),
			ProductSearch::compile_document(
				array(
					'id'       => 102,
					'title'    => 'Kit de Cubiertas Pirelli 120/80-18 + 90/90-21 MT60',
					'in_stock' => true,
				)
			),
			ProductSearch::compile_document(
				array(
					'id'       => 103,
					'title'    => 'Combo Cubiertas 120-80-18 y 90-90-21',
					'in_stock' => true,
					'attr_map' => array(
						TireSpecs::ATTR_WIDTH   => array( array( 'slug' => '120', 'name' => '120' ) ),
						TireSpecs::ATTR_PROFILE => array( array( 'slug' => '80', 'name' => '80' ) ),
						TireSpecs::ATTR_RIM     => array( array( 'slug' => '18', 'name' => '18' ) ),
					),
				)
			),
		);

		$this->assertTrue( $docs[0]['size_from_title'] );
		$this->assertSame( array( '120/80-18' ), $docs[0]['sizes'] );
		$this->assertFalse( $docs[0]['is_kit'] );

		$this->assertTrue( $docs[1]['size_from_title'] );
		$this->assertSame( array( '120/80-18', '90/90-21' ), $docs[1]['sizes'] );
		$this->assertTrue( $docs[1]['is_kit'] );

		$this->assertTrue( $docs[2]['size_from_title'] );
		$this->assertSame( array( '120/80-18', '90/90-21' ), $docs[2]['sizes'] );
		$this->assertTrue( $docs[2]['is_kit'] );

		// Single size queries rank the unit tire first and also include matching kits.
		foreach ( array( '120/80-18', '120-80-18', '120/80 18', '120/80x18' ) as $single_q ) {
			$ids = ProductSearch::search( $single_q, true, 10, $docs, array() );
			$this->assertSame( 101, $ids[0], 'Single tire ranks first for ' . $single_q );
			$this->assertContains( 102, $ids );
			$this->assertContains( 103, $ids );
		}

		// Dual-size kit queries return only the matching kits when exact full-pair matches exist.
		foreach ( array( '120/80-18 + 90/90-21', '90/90-21 + 120/80-18', '120/80-18 + 90' ) as $kit_q ) {
			$ids = ProductSearch::search( $kit_q, true, 10, $docs, array() );
			$this->assertCount( 2, $ids, 'Only matching kits returned for ' . $kit_q );
			$this->assertContains( 102, $ids, 'Kit 102 returned for ' . $kit_q );
			$this->assertContains( 103, $ids, 'Kit 103 returned for ' . $kit_q );
			$this->assertNotContains( 101, $ids, 'Single tire excluded for ' . $kit_q );
		}
	}
}
