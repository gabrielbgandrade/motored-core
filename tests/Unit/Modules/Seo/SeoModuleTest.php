<?php
namespace Motored\Core\Tests\Unit\Modules\Seo;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Seo\Config;
use Motored\Core\Modules\Seo\CrawlCleanup;
use Motored\Core\Modules\Seo\HeadRenderer;
use Motored\Core\Modules\Seo\IndexNow;
use Motored\Core\Modules\Seo\LlmsTxt;
use Motored\Core\Modules\Seo\MerchantFeed;
use Motored\Core\Modules\Seo\ProductSchemaEnhancer;
use Motored\Core\Modules\Seo\Redirects;
use Motored\Core\Modules\Seo\SeoContext;
use Motored\Core\Modules\Seo\SeoMigration;
use Motored\Core\Modules\Seo\SeoModule;
use Motored\Core\Modules\Seo\SitemapFilters;
use Motored\Core\Modules\Seo\SiteContextBuilder;
use Motored\Core\Support\Cache;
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
		foreach ( array( 'is_singular', 'is_tax', 'is_search', 'is_paged', 'is_cart', 'is_checkout', 'is_account_page', 'is_page', 'is_404', 'is_shop', 'is_home', 'is_front_page', 'is_author', 'is_date', 'is_attachment', 'is_post_type_archive', 'is_product_category', 'is_product_taxonomy', 'is_product' ) as $condition ) {
			Functions\when( $condition )->justReturn( false );
		}
		Functions\when( '_prime_post_caches' )->justReturn( null );
		Functions\when( 'wc_get_price_to_display' )->alias( static fn( $product, $args = array() ) => is_array( $args ) && isset( $args['price'] ) ? (float) $args['price'] : (float) $product->get_price() );
		Functions\when( 'is_email' )->alias( static fn( $email ) => false !== filter_var( (string) $email, FILTER_VALIDATE_EMAIL ) ? (string) $email : false );
		Functions\when( 'get_query_var' )->justReturn( 0 );
		Functions\when( 'home_url' )->alias( static fn( $p = '' ) => 'https://example.test' . $p );
		Functions\when( 'trailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) . '/' );
		Functions\when( 'untrailingslashit' )->alias( static fn( $s ) => rtrim( (string) $s, '/' ) );
	}

	protected function tearDown(): void {
		SeoContext::reset();
		IndexNow::reset();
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

		// The same path is a loop only on the same host.
		$csv = "/offers/,https://other.test/offers/\n/local/,https://example.test/local/\n";
		$preview = Redirects::import_csv( $csv, true );
		$this->assertSame( array(), $saved );
		$this->assertSame( array( '2: /local/' ), $preview['failed'] );
		$this->assertSame( $preview, Redirects::import_csv( $csv ) );
	}

	public function test_redirect_rekey_migration_decodes_old_sources_and_drops_older_duplicates(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );
		$wpdb         = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				array( 'id' => 9, 'source_path' => '/neumáticos' ),        // Newest rule, already normalized.
				array( 'id' => 7, 'source_path' => '/Producto/Viejo' ),    // Mixed case.
				array( 'id' => 3, 'source_path' => '/neum%c3%a1ticos' ),   // Older duplicate of id 9 once decoded.
				array( 'id' => 2, 'source_path' => '/ok' ),
			)
		);
		$wpdb->shouldReceive( 'update' )->once()->with( 'wp_motored_seo_redirects', array( 'source_path' => '/producto/viejo' ), array( 'id' => 7 ), array( '%s' ), array( '%d' ) );
		$wpdb->shouldReceive( 'delete' )->once()->with( 'wp_motored_seo_redirects', array( 'id' => 3 ), array( '%d' ) );
		$GLOBALS['wpdb'] = $wpdb;

		$this->assertTrue( \Motored\Core\Modules\Seo\SeoMigration::up_2026121001() );
		$this->assertSame( '/neumáticos', Redirects::normalize_path( '/neum%C3%A1ticos/?utm_source=x' ) );
	}

	public function test_offer_price_specifications_get_valid_from(): void {
		$offers = array(
			array(
				'@type'              => 'Offer',
				'priceSpecification' => array(
					array( '@type' => 'UnitPriceSpecification', 'price' => '90', 'validThrough' => '2027-01-31' ),
					array( '@type' => 'UnitPriceSpecification', 'price' => '100', 'priceType' => 'https://schema.org/ListPrice' ),
				),
			),
		);
		$out   = \Motored\Core\Modules\Seo\ProductSchemaEnhancer::add_valid_from( $offers, array( 'regular' => '2026-12-01', 'sale' => '2026-12-05' ) );
		$specs = $out[0]['priceSpecification'];
		$this->assertSame( '2026-12-05', $specs[0]['validFrom'], 'running sale price starts with the sale' );
		$this->assertSame( '2026-12-01', $specs[1]['validFrom'], 'list price starts at the last product save' );
		$this->assertSame( '2026-12-05', $out[0]['validFrom'], 'offer-level validFrom mirrors the active price' );

		$single = \Motored\Core\Modules\Seo\ProductSchemaEnhancer::add_valid_from(
			array( '@type' => 'Offer', 'priceSpecification' => array( array( '@type' => 'UnitPriceSpecification', 'price' => '5', 'validFrom' => '2026-01-01' ) ) ),
			array( 'regular' => '2026-12-01', 'sale' => '' )
		);
		$this->assertSame( '2026-01-01', $single['priceSpecification'][0]['validFrom'], 'an existing validFrom is kept' );
		$this->assertSame( '2026-01-01', $single['validFrom'], 'offer-level validFrom reuses existing spec validFrom' );

		$existing_offer = \Motored\Core\Modules\Seo\ProductSchemaEnhancer::add_valid_from(
			array( '@type' => 'Offer', 'validFrom' => '2025-11-11', 'priceSpecification' => array( array( '@type' => 'UnitPriceSpecification', 'price' => '5' ) ) ),
			array( 'regular' => '2026-12-01', 'sale' => '' )
		);
		$this->assertSame( '2025-11-11', $existing_offer['validFrom'], 'an existing offer-level validFrom is kept' );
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
		$this->assertStringNotContainsString( '?product_brand', $robots, 'a single brand filter stays crawlable' );
		$this->assertStringNotContainsString( '?*product_brand', $robots, 'a single brand filter stays crawlable' );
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
			'get_global_unique_id' => '',
			'has_weight' => false,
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

	public function test_parse_transit_days_and_size_indices_stripper(): void {
		// CABA / AMBA: days="0", cutoff="13:00" -> total 0..1 day.
		$flex = ProductSchemaEnhancer::parse_delivery_times( 'Te llega mañana', '0', '13:00', 1, 5 );
		$this->assertSame( array( 'handling_min' => 0, 'handling_max' => 1, 'transit_min' => 0, 'transit_max' => 0 ), $flex );
		$this->assertSame( 0, $flex['handling_min'] + $flex['transit_min'] );
		$this->assertSame( 1, $flex['handling_max'] + $flex['transit_max'] );

		// Provincias: "Llega en 3 a 6 días hábiles", days="" -> total 3..6 days.
		$prov = ProductSchemaEnhancer::parse_delivery_times( 'Llega en 3 a 6 días hábiles', '', '16:00', 1, 5 );
		$this->assertSame( array( 'handling_min' => 0, 'handling_max' => 1, 'transit_min' => 3, 'transit_max' => 5 ), $prov );
		$this->assertSame( 3, $prov['handling_min'] + $prov['transit_min'] );
		$this->assertSame( 6, $prov['handling_max'] + $prov['transit_max'] );

		// Dynamic ETA/days changes are reflected without hardcoding.
		$alt = ProductSchemaEnhancer::parse_delivery_times( 'Llega en 2 a 4 días hábiles', '', '16:00', 1, 5 );
		$this->assertSame( 2, $alt['handling_min'] + $alt['transit_min'] );
		$this->assertSame( 4, $alt['handling_max'] + $alt['transit_max'] );
		$one_day = ProductSchemaEnhancer::parse_delivery_times( '', '1', '13:00', 1, 5 );
		$this->assertSame( 1, $one_day['handling_min'] + $one_day['transit_min'] );
		$this->assertSame( 2, $one_day['handling_max'] + $one_day['transit_max'] );

		// Backwards-compatible wrapper.
		$this->assertSame( array( 'min' => 3, 'max' => 5 ), ProductSchemaEnhancer::parse_transit_days( 'Llega en 3 a 6 días hábiles', '' ) );
		$this->assertSame( array( 'min' => 0, 'max' => 0 ), ProductSchemaEnhancer::parse_transit_days( 'Te llega mañana', '0' ) );
		$this->assertSame( array( 'min' => 0, 'max' => 1 ), ProductSchemaEnhancer::parse_transit_days( 'Te llega mañana', '' ) );

		// Complementary postcode ranges leave zero overlap with claimed intervals.
		$this->assertSame(
			array(
				array( 'begin' => '1500', 'end' => '1599' ),
				array( 'begin' => '2000', 'end' => '9999' ),
			),
			ProductSchemaEnhancer::complement_postcode_ranges(
				array(
					array( 'min' => 1000, 'max' => 1499, 'digits' => 4 ),
					array( 'min' => 1600, 'max' => 1999, 'digits' => 4 ),
				)
			)
		);

		// Dynamic motored_free_from threshold changes shippingRate in schema.
		$zones_150k = array(
			array(
				'destinations' => array( array( '@type' => 'DefinedRegion', 'addressCountry' => 'AR', 'postalCodeRange' => array( '@type' => 'PostalCodeRangeSpecification', 'postalCodeBegin' => '1000', 'postalCodeEnd' => '1499' ) ) ),
				'method_id'    => 'flat_rate',
				'cost'         => 7900.0,
				'free_from'    => 150000.0,
				'eta'          => 'Te llega mañana',
				'days'         => '0',
				'cutoff'       => '13:00',
			),
			array(
				'destinations' => array( array( '@type' => 'DefinedRegion', 'addressCountry' => 'AR', 'addressRegion' => array( 'X', 'S' ) ) ),
				'method_id'    => 'flat_rate',
				'cost'         => 18900.0,
				'free_from'    => 150000.0,
				'eta'          => 'Llega en 3 a 6 días hábiles',
				'days'         => '',
				'cutoff'       => '16:00',
			),
		);
		$at_150k = ProductSchemaEnhancer::build_shipping_details_from_zones( $zones_150k, 178100.0, 'ARS', 'AR' );
		$this->assertIsArray( $at_150k );
		$this->assertSame( '0.00', $at_150k[0]['shippingRate']['value'] );
		$this->assertSame( '0.00', $at_150k[1]['shippingRate']['value'] );

		$zones_200k                 = $zones_150k;
		$zones_200k[0]['free_from'] = 200000.0;
		$zones_200k[1]['free_from'] = 200000.0;
		$at_200k                    = ProductSchemaEnhancer::build_shipping_details_from_zones( $zones_200k, 178100.0, 'ARS', 'AR' );
		$this->assertIsArray( $at_200k );
		$this->assertSame( '7900.00', $at_200k[0]['shippingRate']['value'] );
		$this->assertSame( '18900.00', $at_200k[1]['shippingRate']['value'] );

		$this->assertSame( '120/70ZR17 + 180/55ZR17', \Motored\Core\Modules\Seo\ProductLabel::strip_size_indices( '120/70ZR17 58W TL + 180/55ZR17 (73W) TL' ) );
		$this->assertSame( '120/70R19', \Motored\Core\Modules\Seo\ProductLabel::strip_size_indices( '120/70R19 60QM TL M+S' ) );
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

	public function test_search_with_product_post_type_stays_search_and_noindexed(): void {
		Functions\when( 'is_search' )->justReturn( true );
		Functions\when( 'is_shop' )->justReturn( true );
		Functions\when( 'get_search_query' )->justReturn( 'pirelli 120' );

		( new SiteContextBuilder() )->populate();
		$ctx = SeoContext::get();

		$this->assertSame( 'noindex,follow', $ctx['robots'] );
		$this->assertArrayNotHasKey( 'canonical', $ctx );
		$this->assertStringContainsString( 'pirelli 120', (string) $ctx['title'] );
	}

	public function test_noindex_views_suppress_canonical_and_strip_snippet_directives(): void {
		SeoContext::set(
			array(
				'title'       => 'Filtered catalog',
				'description' => 'Filtered view.',
				'canonical'   => 'https://example.test/tienda/',
				'robots'      => 'noindex,follow',
			)
		);

		$renderer = new HeadRenderer();
		$robots   = $renderer->filter_robots(
			array(
				'max-image-preview' => 'large',
				'max-snippet'       => '-1',
				'max-video-preview' => '-1',
			)
		);
		$this->assertTrue( $robots['noindex'] );
		$this->assertArrayNotHasKey( 'max-image-preview', $robots );
		$this->assertArrayNotHasKey( 'max-snippet', $robots );
		$this->assertArrayNotHasKey( 'max-video-preview', $robots );
		$this->assertFalse( $renderer->filter_canonical_url( 'https://example.test/tienda/' ) );

		ob_start();
		$renderer->render_head();
		$head = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'rel="canonical"', $head );
	}

	public function test_shop_page_meta_overrides_and_front_page_verification_tags(): void {
		Functions\when( 'is_shop' )->justReturn( true );
		Functions\when( 'wc_get_page_id' )->justReturn( 7 );
		Functions\when( 'get_query_var' )->alias( static fn( $k ) => 'paged' === $k ? 2 : 0 );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => 7 === (int) $id && HeadRenderer::META_TITLE === $key ? 'Tienda Oficial de Cubiertas' : ''
		);
		SeoContext::set(
			array(
				'title'     => 'Default Shop',
				'canonical' => 'self',
				'robots'    => 'index,follow',
			)
		);

		$renderer = new HeadRenderer();
		$this->assertSame( 'Tienda Oficial de Cubiertas — Page 2', $renderer->filter_document_title( 'Old' ) );

		SeoContext::set( array( 'catalog_heading' => 'Cubiertas 150/70-17', 'title' => 'Cubiertas 150/70-17 - Motored', 'canonical' => '', 'robots' => 'noindex,follow' ) );
		$this->assertSame( 'Cubiertas 150/70-17 - Motored', $renderer->filter_document_title( 'Old' ) );
		$this->assertFalse( $renderer->filter_canonical_url( 'https://example.test/shop/' ) );

		// Verification meta tags rendered on front page (supports raw token or pasted full <meta> tag, discards malformed HTML).
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'is_front_page' )->justReturn( true );
		Options::update(
			Config::OPTION_KEY,
			array(
				'verify_google'    => '<meta name="google-site-verification" content="abc123XYZ" />',
				'verify_bing'      => 'BING999',
				'verify_pinterest' => '<meta name="broken">',
			)
		);
		$tags = Config::verification_tags();
		$this->assertSame(
			array(
				'google-site-verification' => 'abc123XYZ',
				'msvalidate.01'            => 'BING999',
			),
			$tags
		);
		SeoContext::reset();
		ob_start();
		$renderer->render_head();
		$head = (string) ob_get_clean();
		$this->assertStringContainsString( '<meta name="google-site-verification" content="abc123XYZ" />', $head );
		$this->assertStringContainsString( '<meta name="msvalidate.01" content="BING999" />', $head );
		$this->assertSame( 1, substr_count( $head, 'google-site-verification' ) );
	}

	public function test_review_fixes_paged_digits_term_canonical_redirect_chains_and_indexnow_guards(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );

		// 1. Paged suffix is not suppressed when title merely contains the digit (e.g. "Rodado 17" on page 7).
		Functions\when( 'is_shop' )->justReturn( true );
		Functions\when( 'wc_get_page_id' )->justReturn( 7 );
		Functions\when( 'get_query_var' )->alias( static fn( $k ) => 'paged' === $k ? 7 : 0 );
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => 7 === (int) $id && HeadRenderer::META_TITLE === $key ? 'Cubiertas Rodado 17 | Motored' : ''
		);
		SeoContext::set( array( 'title' => 'Shop', 'robots' => 'index,follow' ) );
		$renderer = new HeadRenderer();
		$this->assertSame( 'Cubiertas Rodado 17 | Motored — Page 7', $renderer->filter_document_title( 'Old' ) );

		// 2. Per-term canonical override is read and emitted by HeadRenderer.
		if ( ! class_exists( 'WP_Term' ) ) {
			eval( 'class WP_Term { public int $term_id = 0; public string $name = ""; public string $slug = ""; }' );
		}
		$term          = new \WP_Term();
		$term->term_id = 15;
		$term->name    = 'Pirelli';
		Functions\when( 'is_shop' )->justReturn( false );
		Functions\when( 'is_tax' )->justReturn( true );
		Functions\when( 'get_queried_object' )->justReturn( $term );
		Functions\when( 'get_term_meta' )->alias(
			static fn( $tid, $key ) => 15 === (int) $tid && HeadRenderer::META_CANONICAL === $key ? 'https://example.test/marca/pirelli-oficial/' : ''
		);
		SeoContext::set( array( 'title' => 'Pirelli', 'canonical' => 'self', 'robots' => 'index,follow' ) );
		$this->assertSame( 'https://example.test/marca/pirelli-oficial/', $renderer->filter_canonical_url( 'https://example.test/marca/pirelli/' ) );

		// 3. Redirect chain flattening keeps intermediate rule `/old-b -> /final-c/` intact while rewriting `/old-a` to `/final-c/`.
		$queries      = array();
		$wpdb         = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnUsing(
			static function ( $sql, ...$args ) use ( &$queries ) {
				$queries[] = array( $sql, $args );
				return $sql;
			}
		);
		$wpdb->shouldReceive( 'get_var' )->andReturnValues( array( 'https://example.test/final-c/', null ) );
		$wpdb->shouldReceive( 'query' )->andReturn( 1 );
		$GLOBALS['wpdb'] = $wpdb;

		$this->assertTrue( Redirects::add( '/old-a/', '/old-b/', 301 ) );
		$all_sql = implode( "\n", array_column( $queries, 0 ) );
		$this->assertStringNotContainsString( 'DELETE FROM', $all_sql, 'valid intermediate rule /old-b must NOT be deleted' );
		$insert_args = array();
		foreach ( $queries as $q ) {
			if ( str_contains( $q[0], 'INSERT INTO' ) ) {
				$insert_args = $q[1];
			}
		}
		$this->assertSame( '/old-a', $insert_args[0] );
		$this->assertSame( 'https://example.test/final-c/', $insert_args[1] );

		// 4. IndexNow reconstructs pre-trash canonical permalink and filters non-indexable posts.
		$trashed = (object) array(
			'ID'          => 88,
			'post_type'   => 'product',
			'post_status' => 'trash',
			'post_name'   => 'pirelli-mt60__trashed',
		);
		Functions\when( 'get_post_meta' )->alias(
			static fn( $id, $key ) => 88 === (int) $id && '_wp_desired_post_slug' === $key ? 'pirelli-mt60' : ''
		);
		Functions\when( 'get_permalink' )->alias(
			static fn( $p ) => is_object( $p ) ? 'https://example.test/producto/' . $p->post_name . '/' : 'https://example.test/?p=' . (int) $p
		);
		$this->assertSame( 'https://example.test/producto/pirelli-mt60/', IndexNow::former_published_permalink( $trashed ) );

		Functions\when( 'get_post' )->alias(
			static fn( $id ) => 99 === (int) $id
				? (object) array( 'ID' => 99, 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret' )
				: null
		);
		$this->assertFalse( IndexNow::is_indexable_post( 99 ), 'password-protected posts must not be submitted to IndexNow' );
	}

	public function test_organization_schema_and_theme_logo_contract_filter(): void {
		Functions\when( 'get_theme_mod' )->justReturn( 0 );
		Functions\when( 'get_site_icon_url' )->justReturn( '' );
		\Brain\Monkey\Filters\expectApplied( 'motored_seo_org_logo' )->andReturn( 'https://example.test/logo.png' );

		$this->assertSame( 'https://example.test/logo.png', Config::org_logo() );

		// Without street + postcode, emits Organization (not incomplete AutoPartsStore).
		$org_only = SiteContextBuilder::organization_node();
		$this->assertSame( 'Organization', $org_only['@type'] );
		$this->assertSame( 'https://example.test/#organization', $org_only['@id'] );
		$this->assertSame( 'https://example.test/logo.png', $org_only['logo']['url'] );

		// Complete physical address upgrades to AutoPartsStore + Organization with geo, email and hours.
		Options::update(
			Config::OPTION_KEY,
			array(
				'org_street'   => 'Av. 7 1234',
				'org_postcode' => 'B1900',
				'org_city'     => 'La Plata',
				'org_region'   => 'Buenos Aires',
				'org_email'    => 'hola@example.test',
				'org_lat'      => '-34.9214',
				'org_lng'      => '-57.9544',
				'org_hours'    => "Mo-Fr 09:00-18:00\nSa 09:00-13:00",
			)
		);
		$local = SiteContextBuilder::organization_node();
		$this->assertSame( array( 'AutoPartsStore', 'Organization' ), $local['@type'] );
		$this->assertSame( 'Av. 7 1234', $local['address']['streetAddress'] );
		$this->assertSame( 'B1900', $local['address']['postalCode'] );
		$this->assertSame( 'hola@example.test', $local['email'] );
		$this->assertSame( -34.9214, $local['geo']['latitude'] );
		$this->assertSame( array( 'Mo-Fr 09:00-18:00', 'Sa 09:00-13:00' ), $local['openingHours'] );
	}

	public function test_redirects_utf8_normalization_export_and_404_filtering(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );
		$this->assertSame( '/cubiertas-para/neumáticos-moto', Redirects::normalize_path( '/Cubiertas-Para/Neum%C3%A1ticos-Moto/' ) );

		$wpdb         = \Mockery::mock( 'wpdb_fake' );
		$wpdb->prefix = 'wp_';
		$wpdb->shouldReceive( 'prepare' )->andReturnArg( 0 );
		$wpdb->shouldReceive( 'get_results' )->once()->andReturn(
			array(
				array(
					'source_path' => '/viejo',
					'target_url'  => 'https://example.test/nuevo/',
					'status_code' => 301,
				),
			)
		);
		$GLOBALS['wpdb'] = $wpdb;
		$csv             = Redirects::export_csv();
		$this->assertStringContainsString( "source,target,status\n", $csv );
		$this->assertStringContainsString( '"/viejo","https://example.test/nuevo/",301', $csv );

		// Static asset probes are never recorded in 404 monitor.
		require_once dirname( __DIR__, 3 ) . '/stubs/object-cache.php';
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Redirects::clear_404s();
		$record = new \ReflectionMethod( Redirects::class, 'record_404' );
		$record->invoke( null, '/wp-content/uploads/missing.jpg' );
		$record->invoke( null, '/xmlrpc.php' );
		$record->invoke( null, '/producto/vieja-cubierta' );
		$top = Redirects::top_404s();
		$this->assertCount( 1, $top );
		$this->assertSame( '/producto/vieja-cubierta', $top[0]['path'] );
		$this->assertSame( 1, $top[0]['hits'] );

		// Legitimate phones (including CUBOT / Safari Technology Preview) ARE recorded; bots and filter_* probes are NOT.
		$prev_ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
		try {
			$allowed_uas = array(
				'Mozilla/5.0 (Linux; Android 13; CUBOT P80) AppleWebKit/537.36 Chrome/120.0.0.0 Mobile Safari/537.36' => '/legit/cubot',
				'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Version/18.0 Safari Technology Preview/605.1.15' => '/legit/safari-preview',
				'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148 Safari/604.1' => '/legit/iphone',
				'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/122.0.0.0 Safari/537.36' => '/legit/chrome',
			);
			foreach ( $allowed_uas as $ua => $path ) {
				$_SERVER['HTTP_USER_AGENT'] = $ua;
				$record->invoke( null, $path );
			}
			$blocked_uas = array(
				'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)' => '/bot/google',
				'Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)' => '/bot/ahrefs',
				'curl/8.5.0' => '/bot/curl',
				'python-requests/2.31.0' => '/bot/python',
				'Mozilla/5.0 HeadlessChrome/120.0.0.0 Safari/537.36' => '/bot/headless',
			);
			foreach ( $blocked_uas as $ua => $path ) {
				$_SERVER['HTTP_USER_AGENT'] = $ua;
				$record->invoke( null, $path );
			}
			$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/122.0.0.0 Safari/537.36';
			$record->invoke( null, '/categoria-producto/neumaticos/?filter_ancho=120' );
			$record->invoke( null, '/categoria-producto/neumaticos/?query_type_ancho=or' );
		} finally {
			if ( null === $prev_ua ) {
				unset( $_SERVER['HTTP_USER_AGENT'] );
			} else {
				$_SERVER['HTTP_USER_AGENT'] = $prev_ua;
			}
		}
		$recorded_paths = array_column( Redirects::top_404s(), 'path' );
		sort( $recorded_paths );
		$this->assertSame(
			array( '/legit/chrome', '/legit/cubot', '/legit/iphone', '/legit/safari-preview', '/producto/vieja-cubierta' ),
			$recorded_paths
		);
		Redirects::clear_404s();
	}

	public function test_product_schema_enhancer_merges_seller_id_brand_url_and_gtin(): void {
		$term = new class() extends \stdClass {
			public string $name = 'Pirelli';
		};
		// Use a real WP_Term stub only if available; otherwise test pa_marca + seller + gtin directly.
		$product = \Mockery::mock( 'WC_Product' );
		$product->shouldReceive(
			array(
				'get_id'                => 42,
				'get_name'              => '160/60 17 Pirelli MT60 RS',
				'get_sku'               => 'PIR-160',
				'get_global_unique_id'  => '8019227263602',
				'get_image_id'          => 0,
				'get_gallery_image_ids' => array(),
				'get_attributes'        => array(),
				'get_attribute'         => 'Pirelli',
				'get_date_modified'     => new \DateTimeImmutable( '2026-12-01 10:00:00', new \DateTimeZone( 'UTC' ) ),
				'get_date_created'      => null,
				'is_on_sale'            => false,
				'needs_shipping'        => true,
				'is_type'               => false,
			)
		);
		Functions\when( 'get_the_terms' )->justReturn( false );
		Functions\when( 'get_post_meta' )->justReturn( '' );

		$markup = array(
			'@type'       => 'Product',
			'name'        => '160/60 17 Pirelli MT60 RS',
			'description' => 'Cubierta radial.',
			'offers'      => array(
				array(
					'@type'  => 'Offer',
					'price'  => '500000',
					'seller' => array(
						'@type' => 'Organization',
						'name'  => 'Motored',
						'url'   => 'https://example.test',
					),
				),
			),
		);

		$enhanced = ( new ProductSchemaEnhancer() )->enhance_product( $markup, $product );
		$this->assertSame( '8019227263602', $enhanced['gtin'] );
		$this->assertSame( 'PIR-160', $enhanced['mpn'] );
		$this->assertSame( 'https://example.test/#organization', $enhanced['offers'][0]['seller']['@id'] );
		$this->assertSame( 'https://schema.org/NewCondition', $enhanced['offers'][0]['itemCondition'] );
		$this->assertSame( 'Pirelli', $enhanced['brand']['name'] );
	}

	public function test_merchant_feed_gtin_identifier_exists_sale_dates_and_shipping_times(): void {
		$xml = MerchantFeed::build_xml(
			array(
				array(
					'id'                        => '1',
					'title'                     => 'Tire with GTIN',
					'description'               => 'Desc',
					'link'                      => 'https://example.test/p/1/',
					'image_link'                => 'https://example.test/1.jpg',
					'price'                     => '100.00 ARS',
					'sale_price'                => '90.00 ARS',
					'sale_price_effective_date' => '2026-12-01T00:00:00+00:00/2026-12-31T23:59:59+00:00',
					'gtin'                      => '8019227263602',
					'shipping_weight'           => '4.5 kg',
					'shipping_country'          => 'AR',
					'shipping_price'            => '0.00 ARS',
					'shipping_handling_days'    => 1,
					'shipping_transit_days'     => 4,
				),
				array(
					'id'          => '2',
					'title'       => 'Custom kit without identifiers',
					'description' => 'Desc',
					'link'        => 'https://example.test/p/2/',
					'image_link'  => 'https://example.test/2.jpg',
					'price'       => '200.00 ARS',
				),
			),
			'Motored',
			'https://example.test/'
		);

		$this->assertStringContainsString( '<g:gtin>8019227263602</g:gtin>', $xml );
		$this->assertStringContainsString( '<g:sale_price_effective_date>2026-12-01T00:00:00+00:00/2026-12-31T23:59:59+00:00</g:sale_price_effective_date>', $xml );
		$this->assertStringContainsString( '<g:shipping_weight>4.5 kg</g:shipping_weight>', $xml );
		$this->assertStringContainsString( '<g:max_handling_time>1</g:max_handling_time>', $xml );
		$this->assertStringContainsString( '<g:max_transit_time>4</g:max_transit_time>', $xml );
		// Only item 2 (no GTIN and no brand+MPN) gets identifier_exists=no.
		$this->assertSame( 1, substr_count( $xml, '<g:identifier_exists>no</g:identifier_exists>' ) );
	}

	public function test_sitemap_robots_group_isolation_product_image_xml_and_tag_toggle(): void {
		$sf = new SitemapFilters();

		// Rules stay strictly inside User-agent: * even when another User-agent group follows.
		$multi = "User-agent: *\nDisallow: /wp-admin/\n\nUser-agent: GPTBot\nDisallow: /\n\nSitemap: https://example.test/wp-sitemap.xml\n";
		$out   = $sf->filter_robots_txt( $multi, true );
		$this->assertStringNotContainsString( 'Disallow: /*?*&', $out );
		$this->assertLessThan( strpos( $out, 'User-agent: GPTBot' ), strpos( $out, 'Disallow: /*?*filter_' ) );
		// Brand/motorcycle filters are blocked only when combined; short keys are anchored so `purpose=`/`instock=` stay crawlable.
		foreach ( array( 'Disallow: /*&product_brand=', 'Disallow: /*&moto=', 'Disallow: /*?pos=', 'Disallow: /*&stock=', 'Disallow: /*?*kit_trasera=', 'Disallow: /*?*kit_delantera=' ) as $rule ) {
			$this->assertContains( $rule, SitemapFilters::ROBOTS_RULES );
		}
		$this->assertNotContains( 'Disallow: /*?moto=', SitemapFilters::ROBOTS_RULES );
		$this->assertNotContains( 'Disallow: /*?*pos=', SitemapFilters::ROBOTS_RULES );
		$this->assertNotContains( 'Disallow: /*?*stock=', SitemapFilters::ROBOTS_RULES );

		// product_tag excluded by default, included when opted in.
		$taxes = array(
			'product_cat' => (object) array( 'name' => 'product_cat' ),
			'product_tag' => (object) array( 'name' => 'product_tag' ),
			'post_format' => (object) array( 'name' => 'post_format' ),
		);
		$filtered = $sf->filter_taxonomies( $taxes );
		$this->assertArrayNotHasKey( 'post_format', $filtered );
		$this->assertArrayNotHasKey( 'product_tag', $filtered );

		Options::update( Config::OPTION_KEY, array( 'product_tag_sitemap' => 'yes' ) );
		$this->assertArrayHasKey( 'product_tag', $sf->filter_taxonomies( $taxes ) );

		// Product image sitemap XML output.
		$img_xml = SitemapFilters::build_product_image_xml(
			array(
				array(
					'loc'     => 'https://example.test/producto/pirelli-mt60/',
					'lastmod' => '2026-12-10T10:00:00+00:00',
					'images'  => array(
						array(
							'loc'   => 'https://example.test/wp-content/uploads/mt60.jpg',
							'title' => 'Pirelli MT60 & Trail',
						),
					),
				),
			)
		);
		$this->assertStringContainsString( 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"', $img_xml );
		$this->assertStringContainsString( '<image:loc>https://example.test/wp-content/uploads/mt60.jpg</image:loc>', $img_xml );
		$this->assertStringContainsString( '<image:title>Pirelli MT60 &amp; Trail</image:title>', $img_xml );
	}

	public function test_crawl_cleanup_preserves_merchant_feed_and_redirects_comment_feeds(): void {
		Functions\when( 'get_query_var' )->justReturn( MerchantFeed::FEED_SLUG );
		Functions\when( 'is_comment_feed' )->justReturn( true );
		$this->assertSame( '', CrawlCleanup::redundant_feed_redirect_target() );

		Functions\when( 'get_query_var' )->justReturn( 'rss2' );
		$this->assertSame( 'https://example.test/', CrawlCleanup::redundant_feed_redirect_target() );
	}

	public function test_indexnow_key_matching_and_batch_payload(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );
		$key = 'a1b2c3d4e5f6a1b2c3d4e5f6a1b2c3d4';
		$this->assertTrue( IndexNow::is_valid_key( $key ) );
		$this->assertFalse( IndexNow::is_valid_key( 'bad!' ) );
		$this->assertTrue( IndexNow::matches_key_request( '/' . $key . '.txt', $key, 'https://example.test/' ) );
		$this->assertFalse( IndexNow::matches_key_request( '/other.txt', $key, 'https://example.test/' ) );

		$payload = IndexNow::build_payload(
			array(
				'https://example.test/producto/a/',
				'https://example.test/producto/a/',
				'https://other-host.test/evil/',
			),
			$key,
			'https://example.test/'
		);
		$this->assertIsArray( $payload );
		$this->assertSame( 'example.test', $payload['host'] );
		$this->assertSame( 'https://example.test/' . $key . '.txt', $payload['keyLocation'] );
		$this->assertSame( array( 'https://example.test/producto/a/' ), $payload['urlList'] );
	}

	public function test_llms_txt_route_matching_and_markdown_rendering(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $c ) => parse_url( (string) $url, (int) $c ) );
		$this->assertTrue( LlmsTxt::matches_request( '/llms.txt', 'https://example.test/' ) );
		$this->assertTrue( LlmsTxt::matches_request( '/shop/llms.txt', 'https://example.test/shop/' ) );
		$this->assertFalse( LlmsTxt::matches_request( '/other.txt', 'https://example.test/' ) );

		$md = LlmsTxt::build_markdown(
			array(
				'name'       => 'Motored Neumáticos',
				'summary'    => 'Cubiertas para moto en Argentina.',
				'location'   => 'La Plata, Buenos Aires, AR',
				'links'      => array(
					array(
						'label' => 'Shop',
						'url'   => 'https://example.test/tienda/',
						'note'  => 'In-stock tires',
					),
				),
				'categories' => array(
					array(
						'label' => 'Trail',
						'url'   => 'https://example.test/categoria/trail/',
					),
				),
			)
		);
		$this->assertStringContainsString( '# Motored Neumáticos', $md );
		$this->assertStringContainsString( '> Cubiertas para moto en Argentina.', $md );
		$this->assertStringContainsString( '- [Shop](https://example.test/tienda/): In-stock tires', $md );
		$this->assertStringContainsString( '- [Trail](https://example.test/categoria/trail/)', $md );
	}

	public function test_filtered_shop_breadcrumb_list_matches_heading_without_artificial_url(): void {
		$orig_get = $_GET;
		$orig_uri = $_SERVER['REQUEST_URI'] ?? null;

		$ref = new \ReflectionProperty( \Motored\Core\Modules\CatalogFilters\FacetEngine::class, 'memo_snapshot' );
		$ref->setAccessible( true );
		$orig_snap = $ref->getValue();

		try {
			Functions\when( 'is_shop' )->justReturn( true );
			Functions\when( 'wc_get_page_id' )->justReturn( 7 );
			Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://example.test/tienda/' );
			Functions\when( 'get_the_title' )->alias( static fn( $id ) => 7 === (int) $id ? 'Tienda' : '' );
			Functions\when( 'get_post_field' )->justReturn( '' );
			Functions\when( 'get_post_thumbnail_id' )->justReturn( 0 );
			Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
			Functions\when( 'is_wp_error' )->justReturn( false );
			Functions\when( 'remove_query_arg' )->alias( static fn( $keys, $url = '' ) => (string) $url );
			Functions\when( 'add_query_arg' )->alias( static fn( $args, $url = '' ) => (string) $url );

			$this->options['motored_catalog_filters'] = array_merge(
				\Motored\Core\Modules\CatalogFilters\Config::DEFAULTS,
				array( 'enabled' => 'yes' )
			);
			Options::forget( \Motored\Core\Modules\CatalogFilters\Config::OPTION_KEY );

			$GLOBALS['wpdb'] = new class() {
				public string $prefix = 'wp_';
				public function get_row( string $sql, string $output = 'OBJECT' ): ?array {
					unset( $sql, $output );
					return null;
				}
				public function prepare( string $query, ...$args ): string {
					unset( $args );
					return $query;
				}
				public function get_results( string $sql, string $output = 'OBJECT' ): array {
					unset( $sql, $output );
					return array();
				}
				public function get_col( string $sql ): array {
					unset( $sql );
					return array();
				}
			};

			$ref->setValue(
				null,
				array(
					'products' => array(
						array(
							'id'       => 1,
							'in_stock' => true,
							'cats'     => array(),
							'brands'   => array(),
							'attrs'    => array(
								'ancho'  => array( '150' ),
								'perfil' => array( '70' ),
								'rodado' => array( '17' ),
							),
						),
					),
					'labels'   => array(
						'ancho'  => array( '150' => '150' ),
						'perfil' => array( '70' => '70' ),
						'rodado' => array( '17' => '17' ),
					),
				)
			);

			Functions\when( 'wc_get_product_ids_on_sale' )->justReturn( array() );
			$builder = new SiteContextBuilder();

			// Unfiltered shop: BreadcrumbList stays Home -> Tienda.
			$_GET                    = array();
			$_SERVER['REQUEST_URI']  = '/tienda/';
			SeoContext::reset();
			$builder->populate();
			$unfiltered = SeoContext::get();
			$this->assertSame( 'self', $unfiltered['canonical'] );
			$this->assertSame( 'index,follow', $unfiltered['robots'] );
			$crumb_unfiltered = $unfiltered['schema'][1];
			$this->assertSame( 'BreadcrumbList', $crumb_unfiltered['@type'] );
			$this->assertCount( 2, $crumb_unfiltered['itemListElement'] );
			$this->assertSame( 'Tienda', $crumb_unfiltered['itemListElement'][1]['name'] );
			$this->assertSame( 'https://example.test/tienda/', $crumb_unfiltered['itemListElement'][1]['item'] );

			// Filtered shop with complete size: 3rd BreadcrumbList item mirrors heading with no URL.
			$_GET                   = array(
				'filter_ancho'  => '150',
				'filter_perfil' => '70',
				'filter_rodado' => '17',
			);
			$_SERVER['REQUEST_URI'] = '/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17';
			SeoContext::reset();
			$builder->populate();
			$filtered = SeoContext::get();
			$this->assertSame( '', $filtered['canonical'] );
			$this->assertSame( 'noindex,follow', $filtered['robots'] );
			$this->assertSame( 'Tires 150/70-17', $filtered['catalog_heading'] );
			$crumb_filtered = $filtered['schema'][1];
			$this->assertSame( 'BreadcrumbList', $crumb_filtered['@type'] );
			$this->assertCount( 3, $crumb_filtered['itemListElement'] );
			$this->assertSame( 'Tienda', $crumb_filtered['itemListElement'][1]['name'] );
			$this->assertSame( 'https://example.test/tienda/', $crumb_filtered['itemListElement'][1]['item'] );
			$this->assertSame( 'Tires 150/70-17', $crumb_filtered['itemListElement'][2]['name'] );
			$this->assertArrayNotHasKey( 'item', $crumb_filtered['itemListElement'][2] );
		} finally {
			$ref->setValue( null, $orig_snap );
			$_GET = $orig_get;
			if ( null === $orig_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $orig_uri;
			}
		}
	}
}
