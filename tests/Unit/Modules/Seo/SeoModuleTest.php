<?php
namespace Motored\Core\Tests\Unit\Modules\Seo;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Seo\Config;
use Motored\Core\Modules\Seo\HeadRenderer;
use Motored\Core\Modules\Seo\MerchantFeed;
use Motored\Core\Modules\Seo\Redirects;
use Motored\Core\Modules\Seo\SeoContext;
use Motored\Core\Modules\Seo\SeoMigration;
use Motored\Core\Modules\Seo\SeoModule;
use Motored\Core\Modules\Seo\SitemapFilters;
use Motored\Core\Modules\Seo\SiteContextBuilder;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class SeoModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		SeoContext::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_seo'] = Config::DEFAULTS;
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->alias( static fn( $u ) => (string) $u );
		Functions\when( 'esc_url_raw' )->alias( static fn( $u ) => (string) $u );
		Functions\when( 'wp_json_encode' )->alias( static fn( $v, $flags = 0 ) => json_encode( $v, (int) $flags ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $s ) => strtolower( $s ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Motored' );
		Functions\when( 'get_locale' )->justReturn( 'es_AR' );
		foreach ( array( 'is_singular', 'is_tax', 'is_search', 'is_paged', 'is_cart', 'is_checkout', 'is_page', 'is_404' ) as $condition ) {
			Functions\when( $condition )->justReturn( false );
		}
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'home_url' )->alias( static fn( $p = '' ) => 'https://example.test' . $p );
	}

	protected function tearDown(): void {
		SeoContext::reset();
		unset( $_GET['paged'], $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	public function test_module_context_gates_and_migration_schema(): void {
		$mod = new SeoModule();
		$this->assertSame( 'seo', $mod->id() );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		$this->assertTrue( $mod->should_load( new Context() ) );

		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		$this->assertFalse( $mod->should_load( new Context() ) );

		$sql = SeoMigration::statement( 'wp_motored_seo_redirects', 'DEFAULT CHARSET=utf8mb4' );
		$this->assertStringContainsString( 'UNIQUE KEY source_path (source_path)', $sql );
	}

	public function test_head_renderer_enforces_noindex_on_search_paged_and_strips_product_schema_on_landing_pages(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( false );
		Functions\when( 'is_search' )->justReturn( false );
		Functions\when( 'is_paged' )->justReturn( false );
		Functions\when( 'get_query_var' )->justReturn( 0 );

		SeoContext::set(
			array(
				'title'       => 'Cubiertas Benelli TRK 502',
				'description' => 'Medidas de fábrica 120/70ZR17 y 160/60ZR17.',
				'canonical'   => 'https://example.test/cubiertas-para/benelli-trk-502-2017/',
				'robots'      => 'index,follow',
				'schema'      => array(
					array( '@type' => 'Product', 'name' => 'Must be stripped' ),
					array( '@type' => 'FAQPage', 'mainEntity' => array() ),
					array( '@type' => 'BreadcrumbList', 'itemListElement' => array( array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Home' ) ) ),
				),
			)
		);

		$renderer = new HeadRenderer();
		$this->assertSame( 'Cubiertas Benelli TRK 502', $renderer->filter_document_title( 'Old' ) );
		$this->assertSame( 'https://example.test/cubiertas-para/benelli-trk-502-2017/', $renderer->filter_canonical_url( '' ) );

		$robots = $renderer->filter_robots( array() );
		$this->assertTrue( $robots['index'] );
		$this->assertArrayNotHasKey( 'noindex', $robots );

		// Paged > 1 stays indexable by default (useful catalog pages are crawlable).
		$_GET['paged'] = '2';
		$paged_robots  = $renderer->filter_robots( array( 'index' => true ) );
		$this->assertTrue( $paged_robots['index'] );
		$this->assertArrayNotHasKey( 'noindex', $paged_robots );

		// Opt-in setting flips paged > 1 to noindex, follow.
		Options::update( Config::OPTION_KEY, array( 'noindex_paged' => 'yes' ) );
		$paged_robots = $renderer->filter_robots( array( 'index' => true ) );
		$this->assertTrue( $paged_robots['noindex'] );
		$this->assertArrayNotHasKey( 'index', $paged_robots );
		Options::update( Config::OPTION_KEY, array( 'noindex_paged' => 'no' ) );
		unset( $_GET['paged'] );

		ob_start();
		$renderer->render_head();
		$head = (string) ob_get_clean();

		$this->assertStringContainsString( '<meta name="description" content="Medidas de fábrica 120/70ZR17 y 160/60ZR17." />', $head );
		$this->assertStringContainsString( 'BreadcrumbList', $head );
		$this->assertStringNotContainsString( 'Must be stripped', $head );
		$this->assertStringNotContainsString( 'FAQPage', $head );
	}

	public function test_woocommerce_breadcrumb_is_dropped_when_ours_is_printed(): void {
		$this->assertSame( array( 'product', 'order' ), HeadRenderer::drop_woocommerce_breadcrumb( array( 'product', 'breadcrumblist', 'order' ) ) );
		$this->assertSame( 'x', HeadRenderer::drop_woocommerce_breadcrumb( 'x' ) );
	}

	public function test_robots_keep_more_restrictive_directives(): void {
		SeoContext::set( array( 'robots' => 'index,follow' ) );
		$renderer = new HeadRenderer();

		$robots = $renderer->filter_robots( array( 'index' => true, 'noindex' => true, 'nofollow' => true ) );
		$this->assertSame( array( 'noindex' => true, 'nofollow' => true ), $robots );
		$robots = $renderer->filter_robots( array( 'none' => true ) );
		$this->assertTrue( $robots['noindex'] );
		$this->assertTrue( $robots['nofollow'] );
		$this->assertArrayNotHasKey( 'index', $robots );

		$robots = $renderer->filter_robots( array( 'max-snippet' => '0', 'max-image-preview' => 'none', 'nofollow' => true ) );
		$this->assertSame( '0', $robots['max-snippet'] );
		$this->assertSame( 'none', $robots['max-image-preview'] );
		$this->assertTrue( $robots['nofollow'] );
		$this->assertArrayNotHasKey( 'follow', $robots );

		$this->options['blog_public'] = '0';
		$this->assertSame( array( 'noindex' => true, 'nofollow' => true ), $renderer->filter_robots( array() ) );
	}

	public function test_head_renderer_steps_back_when_an_seo_plugin_is_active(): void {
		Functions\when( 'is_singular' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		Functions\when( 'is_post_type_archive' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( false );
		\Brain\Monkey\Filters\expectApplied( 'motored_seo_external_plugin' )->andReturn( true );

		SeoContext::set(
			array(
				'title'       => 'Cubiertas Benelli TRK 502',
				'description' => 'Medidas de fábrica.',
				'canonical'   => 'https://example.test/cubiertas-para/benelli-trk-502/',
				'robots'      => 'index,follow',
				'schema'      => array(
					array( '@type' => 'BreadcrumbList', 'itemListElement' => array() ),
					array( '@type' => 'WebPage', 'name' => 'x' ),
					array( '@type' => 'ItemList', 'itemListElement' => array() ),
					array( '@type' => 'FAQPage', 'mainEntity' => array( array( '@type' => 'Question', 'name' => 'q' ) ) ),
				),
			)
		);
		$renderer = new HeadRenderer();
		// Title and canonical belong to the SEO plugin.
		$this->assertSame( 'Theme title', $renderer->filter_document_title( 'Theme title' ) );
		$this->assertSame( 'https://example.test/plugin-canonical/', $renderer->filter_canonical_url( 'https://example.test/plugin-canonical/' ) );

		ob_start();
		$renderer->render_head();
		$head = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'name="description"', $head );
		$this->assertStringNotContainsString( 'og:title', $head );
		$this->assertStringNotContainsString( 'BreadcrumbList', $head );
		$this->assertStringNotContainsString( '"WebPage"', $head );
		$this->assertStringContainsString( 'ItemList', $head );
		$this->assertStringContainsString( 'FAQPage', $head );
	}

	public function test_sitemap_filters_exclude_non_indexable_bikes_and_empty_brands(): void {
		$sf   = new SitemapFilters();
		$args = $sf->filter_posts_query_args( array(), 'motored_bike' );
		$this->assertArrayHasKey( 'meta_query', $args );

		$wpdb                   = \Mockery::mock( 'wpdb_fake' );
		$wpdb->posts            = 'wp_posts';
		$wpdb->postmeta         = 'wp_postmeta';
		$wpdb->term_relationships = 'wp_term_relationships';
		$wpdb->term_taxonomy    = 'wp_term_taxonomy';
		$wpdb->shouldReceive( 'prepare' )->andReturnArg( 0 );
		$wpdb->shouldReceive( 'get_col' )->once()->andReturn( array( 5, 8 ) );
		$GLOBALS['wpdb'] = $wpdb;

		$tax_args = $sf->filter_taxonomies_query_args( array(), 'motored_bike_brand' );
		$this->assertSame( array( 5, 8 ), $tax_args['include'] );
	}

	public function test_redirects_prevents_self_loops_and_resolves_only_on_404(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );
		$this->assertSame( '/cubiertas-para/benelli-trk-502-2017', Redirects::normalize_path( 'https://example.test/Cubiertas-Para/Benelli-TRK-502-2017/?foo=bar' ) );
		$this->assertFalse( Redirects::add( '/cubiertas-para/a/', 'https://example.test/cubiertas-para/a/' ) );

		// 200 requests never hit DB.
		Functions\when( 'is_404' )->justReturn( false );
		$wpdb = \Mockery::mock( 'wpdb_fake' );
		$wpdb->shouldReceive( 'get_row' )->never();
		$GLOBALS['wpdb'] = $wpdb;
		( new Redirects() )->maybe_redirect();
		$this->assertTrue( true );
	}

	public function test_resolve_target_reads_store_references(): void {
		Functions\when( 'wc_get_product_id_by_sku' )->alias( static fn( $sku ) => '2504000' === $sku ? 349 : 0 );
		Functions\when( 'wc_get_page_id' )->alias( static fn( $page ) => 'shop' === $page ? 7 : -1 );
		Functions\when( 'get_post_status' )->alias( static fn( $id ) => in_array( $id, array( 7, 349 ), true ) ? 'publish' : 'draft' );
		Functions\when( 'get_permalink' )->alias( static fn( $id ) => 'https://example.test/p/' . $id . '/' );
		$term = (object) array( 'term_id' => 3 );
		Functions\when( 'get_term_by' )->alias( static fn( $field, $value ) => ( 'name' === $field && 'Neumáticos' === $value ) ? $term : false );
		Functions\when( 'get_term_link' )->justReturn( 'https://example.test/categoria/neumaticos/' );

		$this->assertSame( 'https://example.test/p/349/', Redirects::resolve_target( 'sku:2504000' ) );
		$this->assertSame( 'https://example.test/p/349/', Redirects::resolve_target( ' SKU:2504000 ' ) );
		$this->assertSame( '', Redirects::resolve_target( 'sku:missing' ) );
		$this->assertSame( '', Redirects::resolve_target( 'id:12' ) );
		$this->assertSame( 'https://example.test/p/7/', Redirects::resolve_target( 'page:shop' ) );
		$this->assertSame( '', Redirects::resolve_target( 'page:wp-admin' ) );
		$this->assertSame( 'https://example.test/categoria/neumaticos/', Redirects::resolve_target( 'cat:Neumáticos' ) );
		$this->assertSame( '/ofertas/', Redirects::resolve_target( '/ofertas/' ) );
		$this->assertSame( 'https://motored.ar/x/', Redirects::resolve_target( 'https://motored.ar/x/' ) );
		$this->assertSame( '', Redirects::resolve_target( 'target' ) );
		$this->assertSame( '', Redirects::resolve_target( 'javascript:alert(1)' ) );
	}

	public function test_import_csv_saves_rows_and_reports_failures(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );
		Functions\when( 'wc_get_product_id_by_sku' )->alias( static fn( $sku ) => '2504000' === $sku ? 349 : 0 );
		Functions\when( 'get_post_status' )->justReturn( 'publish' );
		Functions\when( 'get_permalink' )->justReturn( 'https://example.test/producto/pirelli-mt60rs/' );
		$saved = array();
		$wpdb  = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$saved ) {
				$saved[] = array_slice( $args, 0, 3 );
				return $sql;
			}
		);
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;

		$csv    = "\xEF\xBB\xBFsource,target,status\n# comment\n/productos/pirelli-mt60rs-abc/,sku:2504000\r\n"
			. "https://motored.com.ar/productos/OTRA/;/ofertas/;302\n/productos/sin-match/,sku:000\n/producto/pirelli-mt60rs/,sku:2504000\n";
		$result = Redirects::import_csv( $csv );

		$this->assertSame( 2, $result['added'] );
		$this->assertSame( array( '5: /productos/sin-match/', '6: /producto/pirelli-mt60rs/' ), $result['failed'] );
		$this->assertFalse( $result['truncated'] );
		$this->assertSame(
			array(
				array( '/productos/pirelli-mt60rs-abc', 'https://example.test/producto/pirelli-mt60rs/', 301 ),
				array( '/productos/otra', 'https://example.test/ofertas/', 302 ),
			),
			$saved
		);

		$saved   = array();
		$dry_run = Redirects::import_csv( "/productos/pirelli-mt60rs-abc/,sku:2504000\nsource,target\n", true );
		$this->assertSame( 1, $dry_run['added'] );
		$this->assertSame( array( '2: source' ), $dry_run['failed'] );
		$this->assertSame( array(), $saved );
	}

	public function test_legacy_shop_alias_redirects_only_safe_methods(): void {
		Functions\when( 'is_404' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $component ) => parse_url( $url, $component ) );
		Functions\expect( 'wc_get_page_id' )->once()->with( 'shop' )->andReturn( 42 );
		Functions\expect( 'get_post_status' )->once()->with( 42 )->andReturn( 'publish' );
		Functions\expect( 'get_permalink' )->once()->with( 42 )->andReturn( 'https://example.test/tienda/' );
		Functions\when( 'add_query_arg' )->alias(
			static fn( $args, $target ) => $target . '?' . implode(
				'&',
				array_map( static fn( $key, $value ) => $key . '=' . $value, array_keys( $args ), $args )
			)
		);
		Functions\expect( 'wp_safe_redirect' )->once()->andReturnUsing(
			function ( string $target, int $status ): bool {
				$this->assertSame( 'https://example.test/tienda/', strtok( $target, '?' ) );
				$this->assertSame( 301, $status );
				parse_str( (string) parse_url( $target, PHP_URL_QUERY ), $args );
				ksort( $args );
				$this->assertSame(
					array(
						'filter_ancho'     => '120,160',
						'orderby'          => 'price',
						'paged'            => '2',
						'post_type'        => 'product',
						'query_type_ancho' => 'or',
						's'                => 'Pirelli & Metzeler',
						'stock'            => '1',
						'utm_source'       => 'Search & Maps',
					),
					$args
				);
				return false;
			}
		);
		$server = $_SERVER;
		$query  = $_GET;
		try {
			$_SERVER['REQUEST_URI']    = '/shop/?orderby=price';
			$redirects                = new Redirects();
			$_GET                      = array(
				'stock'             => 'yes',
				'orderby'           => 'price',
				'filter_ancho'      => '120,160',
				'query_type_ancho'  => 'or',
				'filter_rodado'     => array( '17' ),
				'paged'             => '2',
				's'                 => 'Pirelli & Metzeler',
				'post_type'         => 'page',
				'utm_source'        => 'Search & Maps',
				'utm_campaign'      => array( 'winter' ),
				'redirect_to'       => 'https://example.test/elsewhere',
				'add-to-cart'       => '10',
				'key'               => 'password-token',
				'_wpnonce'          => 'not-a-public-param',
			);
			$_SERVER['REQUEST_METHOD'] = 'POST';
			$redirects->maybe_redirect();
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$redirects->maybe_redirect();
		} finally {
			$_SERVER = $server;
			$_GET    = $query;
		}
	}

	public function test_transactional_alias_does_not_forward_query_parameters(): void {
		Functions\when( 'is_404' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $component ) => parse_url( $url, $component ) );
		Functions\expect( 'wc_get_page_id' )->once()->with( 'myaccount' )->andReturn( 42 );
		Functions\expect( 'get_post_status' )->once()->with( 42 )->andReturn( 'publish' );
		Functions\expect( 'get_permalink' )->once()->with( 42 )->andReturn( 'https://example.test/mi-cuenta/' );
		Functions\expect( 'wp_safe_redirect' )->once()->with( 'https://example.test/mi-cuenta/', 301 )->andReturn( false );
		$server = $_SERVER;
		$query  = $_GET;
		try {
			$_SERVER['REQUEST_URI']    = '/my-account/?key=password-token&add-to-cart=10&utm_source=campaign';
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_GET                      = array( 'key' => 'password-token', 'add-to-cart' => '10', 'utm_source' => 'campaign' );
			( new Redirects() )->maybe_redirect();
		} finally {
			$_SERVER = $server;
			$_GET    = $query;
		}
	}

	public function test_configured_redirect_takes_precedence_over_woocommerce_alias(): void {
		Functions\when( 'is_404' )->justReturn( true );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $component ) => parse_url( $url, $component ) );
		Functions\expect( 'wc_get_page_id' )->never();
		Functions\expect( 'wp_safe_redirect' )->once()->with( 'https://example.test/ofertas/', 302 )->andReturn( false );
		$wpdb = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnArg( 0 );
		$wpdb->shouldReceive( 'get_row' )->once()->andReturn(
			array( 'target_url' => 'https://example.test/ofertas/', 'status_code' => 302 )
		);
		$GLOBALS['wpdb'] = $wpdb;

		$server = $_SERVER;
		try {
			$_SERVER['REQUEST_URI']    = '/shop/';
			$_SERVER['REQUEST_METHOD'] = 'HEAD';
			( new Redirects() )->maybe_redirect();
		} finally {
			$_SERVER = $server;
		}
	}

	public function test_sitemap_disables_users_adds_lastmod_and_optimizes_robots_txt(): void {
		$sf = new SitemapFilters();
		$this->assertFalse( $sf->filter_provider( (object) array(), 'users' ) );
		$this->assertIsObject( $sf->filter_provider( (object) array(), 'posts' ) );

		$entry = $sf->filter_posts_entry(
			array( 'loc' => 'https://example.test/producto/x/' ),
			(object) array( 'post_modified_gmt' => '2026-11-26 12:00:00' )
		);
		$this->assertSame( '2026-11-26T12:00:00+00:00', $entry['lastmod'] );

		$base   = "User-agent: *\nDisallow: /wp-admin/\nSitemap: https://example.test/sitemap_index.xml\n";
		$robots = $sf->filter_robots_txt( $base, true );
		$this->assertSame(
			"User-agent: *\nDisallow: /wp-admin/\n" . implode( "\n", SitemapFilters::ROBOTS_RULES ) . "\n\nSitemap: https://example.test/sitemap_index.xml\n",
			$robots,
			'rules inside the group, sitemap last'
		);
		$this->assertStringNotContainsString( 'product_brand', $robots, 'a single brand filter stays crawlable' );
		$woo = "User-agent: *\nDisallow: /*?*add-to-cart=\nDisallow: /wp-admin/\n\nSitemap: https://example.test/wp-sitemap.xml\n";
		$this->assertSame( 1, substr_count( $sf->filter_robots_txt( $woo, true ), 'add-to-cart' ), 'no duplicate lines' );
		$this->assertSame( $robots, $sf->filter_robots_txt( $robots, true ) );
		$this->assertSame( $base, $sf->filter_robots_txt( $base, false ) );
	}

	public function test_site_context_builder_populates_home_organization_and_search_action(): void {
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_account_page' )->justReturn( false );
		Functions\when( 'is_page' )->justReturn( false );
		Functions\when( 'is_404' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( true );
		Functions\when( 'get_queried_object_id' )->justReturn( 0 );
		Functions\when( 'get_bloginfo' )->alias( static fn( $k ) => 'name' === $k ? 'Motored' : 'Cubiertas para moto' );
		Functions\when( 'get_locale' )->justReturn( 'es_AR' );
		Functions\when( 'trailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) . '/' );
		Functions\when( 'add_query_arg' )->alias( static fn( $args, $url ) => $url . '?' . http_build_query( $args ) );

		( new \Motored\Core\Modules\Seo\SiteContextBuilder() )->populate();
		$ctx = SeoContext::get();

		$this->assertSame( 'Motored | Cubiertas para moto', $ctx['title'] );
		$this->assertSame( 'https://example.test/', $ctx['canonical'] );
		$this->assertCount( 2, $ctx['schema'] );
		$this->assertSame( 'WebSite', $ctx['schema'][1]['@type'] );
		$this->assertSame( 'SearchAction', $ctx['schema'][1]['potentialAction']['@type'] );
	}

	public function test_brand_name_drops_the_tagline_from_the_site_name(): void {
		Functions\when( 'get_bloginfo' )->justReturn( 'Motored - Neumáticos para Motos' );
		$this->assertSame( 'Motored', Config::brand_name() );
		$this->assertSame( 'Motored - Neumáticos para Motos', Config::org_name() );

		$this->options['motored_seo']['org_name'] = 'Motored La Plata';
		Options::forget( Config::OPTION_KEY );
		$this->assertSame( 'Motored La Plata', Config::brand_name() );
	}

	public function test_product_label_reads_like_the_tire_card(): void {
		$this->assertSame( 'Tire Dunlop 150/70-14 66S Scooter Scootsmart', \Motored\Core\Modules\Seo\ProductLabel::compose( false, 'Dunlop', '150/70-14 66S', 'Scooter Scootsmart' ) );
		$this->assertSame( 'Tire Dunlop 110/70ZR17 54W Sportmax GPR300', \Motored\Core\Modules\Seo\ProductLabel::compose( false, 'Dunlop', '110/70ZR17 54W', 'Dunlop Sportmax GPR300' ) );
		$this->assertSame( 'Tire kit 120/70ZR17 + 180/55ZR17', \Motored\Core\Modules\Seo\ProductLabel::compose( true, '', '120/70ZR17 + 180/55ZR17', '' ) );
	}

	public function test_site_context_builder_detects_catalog_filter_modifiers(): void {
		$query = $_GET;
		try {
			$_GET = array( 'filter_ancho' => '160' );
			$this->assertTrue( SiteContextBuilder::has_catalog_modifiers() );
			$_GET = array( 'stock' => '1' );
			$this->assertTrue( SiteContextBuilder::has_catalog_modifiers() );
			$_GET = array( 'stock' => '0', 'paged' => '2', 'utm_source' => 'campaign' );
			$this->assertFalse( SiteContextBuilder::has_catalog_modifiers() );
		} finally {
			$_GET = $query;
		}
	}

	public function test_external_seo_keeps_transactional_and_filtered_catalog_restrictions(): void {
		\Brain\Monkey\Filters\expectApplied( 'motored_seo_external_plugin' )->andReturn( true );
		Functions\when( 'is_account_page' )->justReturn( true );
		$builder = new SiteContextBuilder();
		$builder->populate();
		$this->assertSame( array( 'robots' => 'noindex,nofollow' ), SeoContext::get() );

		SeoContext::reset();
		Functions\when( 'is_account_page' )->justReturn( false );
		Functions\when( 'is_shop' )->justReturn( true );
		$query = $_GET;
		try {
			$_GET = array( 'stock' => '1' );
			$builder->populate();
			$this->assertSame( array( 'robots' => 'noindex,follow' ), SeoContext::get() );
		} finally {
			$_GET = $query;
		}
	}

	public function test_merchant_feed_builds_valid_google_shopping_xml(): void {
		$xml = \Motored\Core\Modules\Seo\MerchantFeed::build_xml(
			array(
				array(
					'id'                      => '101',
					'title'                   => 'Cubierta 160/60R17 Pirelli MT60 RS & Kit',
					'description'             => 'Cubierta radial trasera.',
					'link'                    => 'https://example.test/producto/pirelli-mt60/',
					'image_link'              => 'https://example.test/img/mt60.jpg',
					'additional_images'       => array( 'https://example.test/img/mt60-2.jpg' ),
					'availability'            => 'in_stock',
					'price'                   => '600000.00 ARS',
					'sale_price'              => '540000.00 ARS',
					'brand'                   => 'Pirelli',
					'mpn'                     => 'PIR-1606017',
					'google_product_category' => '913',
					'product_type'            => 'Cubiertas > Trail',
					'shipping_country'        => 'AR',
					'shipping_price'          => '0.00 ARS',
				),
			),
			'Motored Neumáticos',
			'https://example.test/',
			'Cubiertas para moto'
		);

		$this->assertStringContainsString( 'xmlns:g="http://base.google.com/ns/1.0"', $xml );
		$this->assertStringContainsString( '<g:id>101</g:id>', $xml );
		$this->assertStringContainsString( '&amp; Kit</g:title>', $xml );
		$this->assertStringContainsString( '<g:price>600000.00 ARS</g:price>', $xml );
		$this->assertStringContainsString( '<g:sale_price>540000.00 ARS</g:sale_price>', $xml );
		$this->assertStringContainsString( '<g:google_product_category>913</g:google_product_category>', $xml );
		$this->assertStringContainsString( '<g:brand>Pirelli</g:brand>', $xml );
		$this->assertStringContainsString( '<g:mpn>PIR-1606017</g:mpn>', $xml );
		$this->assertStringContainsString( '<g:country>AR</g:country>', $xml );
	}

	public function test_merchant_feed_reads_products_beyond_the_old_cap(): void {
		$hidden = \Mockery::mock( 'WC_Product' )->shouldReceive( 'get_catalog_visibility' )->andReturn( 'hidden' )->getMock();
		$product = \Mockery::mock( 'WC_Product' );
		$product->shouldReceive( array(
			'get_id' => 501,
			'get_catalog_visibility' => 'visible',
			'is_type' => false,
			'get_attribute' => 'Brand',
			'get_name' => 'Tire',
			'get_short_description' => 'A tire',
			'get_image_id' => 99,
			'get_gallery_image_ids' => array(),
			'get_price' => '12',
			'get_regular_price' => '12',
			'is_on_sale' => false,
			'get_stock_status' => 'instock',
			'get_permalink' => 'https://example.test/product/tire/',
			'get_sku' => 'T-1',
		) );
		Functions\when( 'get_post_meta' )->justReturn( '' );
		Functions\when( 'wp_get_attachment_image_url' )->justReturn( 'https://example.test/tire.jpg' );
		$pages = array();
		Functions\when( 'wc_get_products' )->alias(
			static function ( array $args ) use ( &$pages, $hidden, $product ): array {
				$pages[] = $args['page'];
				return $args['page'] <= 5 ? array_fill( 0, $args['limit'], $hidden ) : array( $product );
			}
		);

		ob_start();
		try {
			( new MerchantFeed() )->render();
			$xml = (string) ob_get_contents();
		} finally {
			ob_end_clean();
		}
		$this->assertSame( array( 1, 2, 3, 4, 5, 6 ), $pages );
		$this->assertStringContainsString( '<g:id>501</g:id>', $xml );
	}

	public function test_return_policy_and_shipping_details_nodes(): void {
		$policy = \Motored\Core\Modules\Seo\ProductSchemaEnhancer::return_policy_node();
		$this->assertIsArray( $policy );
		$this->assertSame( 10, $policy['merchantReturnDays'] );
		$this->assertSame( 'AR', $policy['applicableCountry'] );

		// Blank shipping_cost omits shippingDetails by default.
		$this->assertNull( \Motored\Core\Modules\Seo\ProductSchemaEnhancer::shipping_details_node() );

		Options::update( Config::OPTION_KEY, array( 'shipping_cost' => '0' ) );
		$ship = \Motored\Core\Modules\Seo\ProductSchemaEnhancer::shipping_details_node();
		$this->assertIsArray( $ship );
		$this->assertSame( '0.00', $ship['shippingRate']['value'] );
		$this->assertSame( 'AR', $ship['shippingDestination']['addressCountry'] );
	}
}
