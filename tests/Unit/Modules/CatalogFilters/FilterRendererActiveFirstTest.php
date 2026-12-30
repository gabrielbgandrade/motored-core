<?php
/**
 * Tests for the sidebar order of facet options (contract 2.15).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Motored\Core\Modules\CatalogFilters\FilterRenderer;
use Motored\Core\Tests\Unit\TestCase;

/**
 * FilterRenderer::active_first().
 */
final class FilterRendererActiveFirstTest extends TestCase {

	/**
	 * Selected values move to the top; both parts keep their own order.
	 */
	public function test_active_values_first_in_stable_order(): void {
		$items = array(
			array( 'slug' => 'borilli', 'active' => false ),
			array( 'slug' => 'dunlop', 'active' => true ),
			array( 'slug' => 'capit', 'active' => false ),
			array( 'slug' => 'liqui-moly', 'active' => true ),
		);
		$this->assertSame(
			array( 'dunlop', 'liqui-moly', 'borilli', 'capit' ),
			array_column( FilterRenderer::active_first( $items ), 'slug' )
		);
	}

	/**
	 * Nothing selected (or an empty facet): the order is unchanged.
	 */
	public function test_no_active_values_keeps_order(): void {
		$items = array(
			array( 'slug' => 'a', 'active' => false ),
			array( 'slug' => 'b' ),
		);
		$this->assertSame( $items, FilterRenderer::active_first( $items ) );
		$this->assertSame( array(), FilterRenderer::active_first( array() ) );
	}

	/**
	 * Facet hierarchy follows the integrated panel order: size first, then brand/position/usage/offers, technical last.
	 */
	public function test_facet_hierarchy_order(): void {
		$this->assertSame(
			array(
				'ancho',
				'perfil',
				'rodado',
				'posicion',
				'product_brand',
				'uso',
				'oferta',
				'camara',
				'construccion',
				'indice-carga',
				'indice-velocidad',
			),
			\Motored\Core\Modules\CatalogFilters\Config::ALL_FACETS
		);
		$this->assertSame(
			array( 'camara', 'construccion', 'indice-carga', 'indice-velocidad' ),
			\Motored\Core\Modules\CatalogFilters\Config::ADVANCED_FACETS
		);
	}

	/**
	 * Deep filter views emit <button type="button" class="motored-opt"> for inactive options while keeping
	 * active options as removable <a> links.
	 */
	#[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
	#[\PHPUnit\Framework\Attributes\PreserveGlobalState( false )]
	public function test_render_uses_buttons_for_inactive_deep_and_advanced_options(): void {
		$this->fake_storage();
		FilterRenderer::reset();
		\Motored\Core\Modules\CatalogFilters\FacetEngine::reset();
		\Motored\Core\Modules\CatalogFilters\FilterGuard::reset();
		\Motored\Core\Modules\CatalogFilters\Config::OPTION_KEY;
		\Motored\Core\Support\Options::register_defaults( \Motored\Core\Modules\CatalogFilters\Config::OPTION_KEY, \Motored\Core\Modules\CatalogFilters\Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( \Motored\Core\Modules\CatalogFilters\Config::DEFAULTS, array( 'enabled' => 'yes' ) );

		\Brain\Monkey\Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		\Brain\Monkey\Functions\when( 'wp_unslash' )->returnArg();
		\Brain\Monkey\Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		\Brain\Monkey\Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		\Brain\Monkey\Functions\when( 'sanitize_text_field' )->returnArg();
		\Brain\Monkey\Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		\Brain\Monkey\Functions\when( 'esc_attr' )->returnArg();
		\Brain\Monkey\Functions\when( 'esc_attr_e' )->alias( static function ( $t ): void { echo $t; } );
		\Brain\Monkey\Functions\when( 'esc_html' )->returnArg();
		\Brain\Monkey\Functions\when( 'esc_html_e' )->alias( static function ( $t ): void { echo $t; } );
		\Brain\Monkey\Functions\when( 'esc_url' )->returnArg();
		\Brain\Monkey\Functions\when( '__' )->returnArg();
		\Brain\Monkey\Functions\when( '_n' )->alias( static fn( $s, $p, $n ) => 1 === $n ? $s : $p );
		\Brain\Monkey\Functions\when( 'is_search' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'is_product_taxonomy' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'wc_get_product_ids_on_sale' )->justReturn( array() );
		\Brain\Monkey\Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://example.test/catalogo/' );
		\Brain\Monkey\Functions\when( 'current_theme_supports' )->justReturn( false );
		\Brain\Monkey\Functions\when( 'wp_style_is' )->justReturn( true );
		\Brain\Monkey\Functions\when( 'wp_enqueue_style' )->justReturn( null );
		\Brain\Monkey\Functions\when( 'wp_enqueue_script' )->justReturn( null );
		\Brain\Monkey\Functions\when( 'wp_add_inline_script' )->justReturn( null );
		\Brain\Monkey\Functions\when( 'add_query_arg' )->alias(
			static fn( $args, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args )
		);
		\Brain\Monkey\Functions\when( 'remove_query_arg' )->alias(
			static function ( $keys, $url ) {
				[ $base, $query ] = array_pad( explode( '?', $url, 2 ), 2, '' );
				parse_str( $query, $args );
				$args = array_diff_key( $args, array_fill_keys( (array) $keys, true ) );
				return $base . ( $args ? '?' . http_build_query( $args ) : '' );
			}
		);
		if ( ! defined( 'MOTORED_CORE_URL' ) ) {
			define( 'MOTORED_CORE_URL', 'https://example.test/wp-content/plugins/motored-core/' );
		}
		if ( ! defined( 'MOTORED_CORE_PATH' ) ) {
			define( 'MOTORED_CORE_PATH', dirname( __DIR__, 4 ) . '/' );
		}
		if ( ! defined( 'MOTORED_CORE_VERSION' ) ) {
			define( 'MOTORED_CORE_VERSION', '1.0.0' );
		}
		require_once dirname( __DIR__, 3 ) . '/stubs/object-cache.php';

		$snap = array(
			'products' => array(
				array( 'id' => 1, 'in_stock' => true, 'is_kit' => false, 'cats' => array(), 'brands' => array( 'pirelli' ), 'attrs' => array( 'rodado' => array( '17' ), 'ancho' => array( '120' ), 'indice-carga' => array( '58' ) ) ),
				array( 'id' => 2, 'in_stock' => true, 'is_kit' => false, 'cats' => array(), 'brands' => array( 'metzeler' ), 'attrs' => array( 'rodado' => array( '17' ), 'ancho' => array( '120' ), 'indice-carga' => array( '60' ) ) ),
			),
			'labels'   => array(
				'product_brand' => array( 'pirelli' => 'Pirelli', 'metzeler' => 'Metzeler' ),
				'rodado'        => array( '17' => '17' ),
				'ancho'         => array( '120' => '120' ),
				'indice-carga'  => array( '58' => '58', '60' => '60' ),
			),
		);
		\Motored\Core\Support\Cache::set(
			\Motored\Core\Modules\CatalogFilters\FacetEngine::SNAPSHOT_KEY,
			\Motored\Core\Modules\CatalogFilters\FacetEngine::encode_snapshot( $snap ),
			3600,
			\Motored\Core\Modules\CatalogFilters\SnapshotInvalidator::BUCKET
		);

		$_GET                    = array( 'filter_rodado' => '17', 'filter_ancho' => '120' );
		$_SERVER['REQUEST_URI']  = '/catalogo/?filter_rodado=17&filter_ancho=120';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		try {
			$html = FilterRenderer::render( 'Filters' );
			// Active rodado=17 stays a removable link; inactive pirelli/metzeler/58/60 render as <button type="button">.
			$this->assertStringContainsString( '<button type="button"', $html );
			$this->assertStringContainsString( 'data-slug="pirelli"', $html );
			$this->assertMatchesRegularExpression( '/<a class="motored-opt is-active"[^>]*data-slug="17"/', $html );
			$this->assertMatchesRegularExpression( '/<button type="button"[^>]*data-slug="pirelli"/', $html );
		} finally {
			$_GET = array();
			unset( $_SERVER['REQUEST_URI'], $_SERVER['REQUEST_METHOD'] );
			FilterRenderer::reset();
			\Motored\Core\Modules\CatalogFilters\FacetEngine::reset();
		}
	}
}
