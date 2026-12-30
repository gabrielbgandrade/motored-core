<?php
/**
 * Unit tests for FilterGuard normalization, structural limits, impossible-term detection and QueryFilter integration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\Config;
use Motored\Core\Modules\CatalogFilters\FacetEngine;
use Motored\Core\Modules\CatalogFilters\FilterGuard;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Modules\CatalogFilters\QueryFilter;
use Motored\Core\Modules\CatalogFilters\SnapshotInvalidator;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

require_once dirname( __DIR__, 3 ) . '/stubs/object-cache.php';

final class FilterGuardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		FilterGuard::reset();
		FacetEngine::reset();
		SnapshotInvalidator::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options['motored_catalog_filters'] = array_merge( Config::DEFAULTS, array( 'enabled' => 'yes' ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
		Functions\when( 'wp_parse_url' )->alias( static fn( $url, $component = -1 ) => parse_url( (string) $url, (int) $component ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
	}

	protected function tearDown(): void {
		$_GET    = array();
		$_SERVER = array();
		FilterGuard::reset();
		FacetEngine::reset();
		parent::tearDown();
	}

	public function test_inspect_raw_query_accepts_legitimate_shopper_combos_and_rejects_abuse(): void {
		// Unfiltered URL always valid.
		$this->assertTrue( FilterGuard::inspect_raw_query( array() )['valid'] );

		// Real Motored shopper combo (production example with 4 load indices, width, usage).
		$valid = array(
			'filter_ancho'            => '120',
			'filter_indice-carga'     => '77,67,60,74',
			'filter_uso'              => 'custom',
			'query_type_ancho'        => 'or',
			'query_type_indice-carga' => 'or',
			'query_type_uso'          => 'or',
		);
		$this->assertTrue( FilterGuard::inspect_raw_query( $valid, http_build_query( $valid ) )['valid'] );

		// Too long query string.
		$this->assertSame(
			'query_too_long',
			FilterGuard::inspect_raw_query( $valid, str_repeat( 'a', FilterGuard::MAX_QUERY_STRING_BYTES + 1 ) )['reason']
		);

		// Too many query parameters.
		$many_params = array( 'filter_rodado' => '17' );
		for ( $i = 0; $i < FilterGuard::MAX_QUERY_PARAMS; $i++ ) {
			$many_params[ 'p' . $i ] = '1';
		}
		$this->assertSame( 'too_many_params', FilterGuard::inspect_raw_query( $many_params )['reason'] );

		// Malformed array parameter.
		$this->assertSame(
			'malformed_param',
			FilterGuard::inspect_raw_query( array( 'filter_ancho' => array( '120', '130' ) ) )['reason']
		);

		// Overlong slug.
		$this->assertSame(
			'slug_too_long',
			FilterGuard::inspect_raw_query( array( 'filter_ancho' => str_repeat( 'x', FilterGuard::MAX_SLUG_LENGTH + 1 ) ) )['reason']
		);

		// All 13 simultaneous UI filter groups (9 pa_* + brand + oferta + stock + moto/pos) MUST pass.
		$all_ui_groups = array(
			'filter_posicion'             => 'delantero',
			'query_type_posicion'         => 'or',
			'filter_ancho'                => '120',
			'query_type_ancho'            => 'or',
			'filter_perfil'               => '70',
			'query_type_perfil'           => 'or',
			'filter_rodado'               => '17',
			'query_type_rodado'           => 'or',
			'filter_indice-carga'         => '58',
			'query_type_indice-carga'     => 'or',
			'filter_indice-velocidad'     => 'h',
			'query_type_indice-velocidad' => 'or',
			'filter_construccion'         => 'radial',
			'query_type_construccion'     => 'or',
			'filter_camara'               => 'tl',
			'query_type_camara'           => 'or',
			'filter_uso'                  => 'calle',
			'query_type_uso'              => 'or',
			'product_brand'               => 'pirelli',
			'oferta'                      => '1',
			'stock'                       => '1',
			'moto'                        => 'honda-xr-250-tornado',
			'pos'                         => 'front',
		);
		$this->assertTrue( FilterGuard::inspect_raw_query( $all_ui_groups, http_build_query( $all_ui_groups ) )['valid'] );

		// Too many values in one facet (9 > 8).
		$this->assertSame(
			'too_many_values_in_facet',
			FilterGuard::inspect_raw_query( array( 'filter_indice-carga' => '50,51,52,53,54,55,56,57,58' ) )['reason']
		);

		// Too many total values across allowed groups (21 > 20).
		$many_total = array(
			'filter_ancho'        => '100,110,120,130,140,150,160',
			'filter_perfil'       => '50,55,60,65,70,80,90',
			'filter_indice-carga' => '50,51,52,53,54,55,56',
		);
		$this->assertSame( 'too_many_total_values', FilterGuard::inspect_raw_query( $many_total )['reason'] );

		// Too many unknown filter_* params (4 > 3).
		$unknown_filters = array(
			'filter_rodado' => '17',
			'filter_fake1'  => 'a',
			'filter_fake2'  => 'b',
			'filter_fake3'  => 'c',
			'filter_fake4'  => 'd',
		);
		$this->assertSame( 'unknown_filter_param', FilterGuard::inspect_raw_query( $unknown_filters )['reason'] );

		// Excessive pagination via query param OR pretty /page/999/ query var.
		$this->assertSame(
			'excessive_pagination',
			FilterGuard::inspect_raw_query( array( 'filter_rodado' => '17', 'paged' => '999' ) )['reason']
		);
		$this->assertSame(
			'excessive_pagination',
			FilterGuard::inspect_raw_query( array( 'filter_rodado' => '17' ), 'filter_rodado=17', 999 )['reason']
		);
	}

	public function test_canonical_redirect_url_normalizes_and_is_idempotent(): void {
		Functions\when( 'add_query_arg' )->alias(
			static fn( $args, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args )
		);
		Functions\when( 'remove_query_arg' )->alias(
			static function ( $keys, $url ) {
				[ $base, $query ] = array_pad( explode( '?', $url, 2 ), 2, '' );
				parse_str( $query, $args );
				$args = array_diff_key( $args, array_fill_keys( $keys, true ) );
				return $base . ( $args ? '?' . http_build_query( $args ) : '' );
			}
		);

		$query = array(
			'filter_rodado'           => '18',
			'filter_indice-carga'     => '72,64,62,64',
			'query_type_rodado'       => 'OR',
			'query_type_indice-carga' => 'or',
			'filter_bogus'            => 'spam',
			'query_type_bogus'        => 'or',
			'product_brand'           => 'metzeler',
			'paged'                   => '2',
			'utm_source'              => 'ig',
		);
		$uri   = '/marca/metzeler/?' . http_build_query( $query );

		$canonical = FilterGuard::canonical_redirect_url( $uri, $query, 'metzeler' );
		$this->assertNotNull( $canonical );
		$this->assertSame(
			'/marca/metzeler/?utm_source=ig&filter_rodado=18&query_type_rodado=or&filter_indice-carga=62,64,72&query_type_indice-carga=or&paged=2',
			$canonical
		);

		// Strict idempotence: running canonical_redirect_url() on its own output returns null.
		parse_str( (string) parse_url( $canonical, PHP_URL_QUERY ), $canon_query );
		$this->assertNull( FilterGuard::canonical_redirect_url( $canonical, $canon_query, 'metzeler' ) );

		// Percent-encoded commas (%2C) in already-canonical order do NOT redirect (prevents proxy loops).
		$encoded_canonical = '/marca/metzeler/?utm_source=ig&filter_rodado=18&query_type_rodado=or&filter_indice-carga=62%2C64%2C72&query_type_indice-carga=or&paged=2';
		$this->assertNull( FilterGuard::canonical_redirect_url( $encoded_canonical, $canon_query, 'metzeler' ) );

		// Literal "+" in ?s= search query stays encoded as "%2B" across a real 301 redirect and is idempotent.
		$search_query = array(
			'filter_ancho'     => '140,120',
			'query_type_ancho' => 'or',
			's'                => '90/90-21+120/80-18',
		);
		$search_canon = FilterGuard::canonical_redirect_url( '/catalogo/?filter_ancho=140,120&query_type_ancho=or&s=90%2F90-21%2B120%2F80-18', $search_query );
		$this->assertSame( '/catalogo/?s=90/90-21%2B120/80-18&filter_ancho=120,140&query_type_ancho=or', $search_canon );
		parse_str( (string) parse_url( (string) $search_canon, PHP_URL_QUERY ), $search_canon_q );
		$this->assertSame( '90/90-21+120/80-18', $search_canon_q['s'] );
		$this->assertNull( FilterGuard::canonical_redirect_url( (string) $search_canon, $search_canon_q ) );

		// Trailing commercial/tracking/search/sort/pagination params on ALREADY-canonical filters produce ZERO 301 redirect.
		$commercial_cases = array(
			'/categoria-producto/neumaticos/?filter_uso=trail&query_type_uso=or&utm_source=google&utm_medium=cpc&gclid=ABC123',
			'/catalogo/?s=pirelli&post_type=product&filter_rodado=17&query_type_rodado=or',
			'/categoria-producto/neumaticos/?filter_rodado=17&query_type_rodado=or&orderby=price&paged=2',
		);
		foreach ( $commercial_cases as $comm_uri ) {
			parse_str( (string) parse_url( $comm_uri, PHP_URL_QUERY ), $comm_q );
			$this->assertNull(
				FilterGuard::canonical_redirect_url( $comm_uri, $comm_q ),
				'Expected zero redirect for canonical filter with trailing commercial params: ' . $comm_uri
			);
		}

		// Every URL built by FilterState::build_url() produces ZERO redirects (exact order parity).
		$state_cases = array(
			array( 'filter_ancho' => '120,140', 'query_type_ancho' => 'or', 'product_brand' => 'pirelli' ),
			array( 'moto' => 'honda-xr-250-tornado', 'pos' => 'rear', 'filter_uso' => 'trail', 'query_type_uso' => 'or' ),
			array( 'orderby' => 'price', 's' => 'tourance', 'post_type' => 'product', 'utm_source' => 'ig', 'filter_rodado' => '17', 'query_type_rodado' => 'or' ),
			array( 'kit_medida' => '90/90-21+120/80-18', 'oferta' => '1', 'stock' => '1' ),
			array( 'kit_trasera' => '160/60-17', 'kit_delantera' => '120/70-17', 'product_brand' => 'metzeler' ),
		);
		foreach ( $state_cases as $input ) {
			$built = FilterState::from_query( $input )->build_url( '/catalogo/' );
			parse_str( (string) parse_url( $built, PHP_URL_QUERY ), $built_q );
			$this->assertNull(
				FilterGuard::canonical_redirect_url( $built, $built_q ),
				'Expected zero redirect for FilterState URL: ' . $built
			);
		}

		// Legacy ?moto=x&filter_posicion=front stays untouched for Compatibility::normalize_position_url().
		$legacy = array( 'moto' => 'honda-xr-250', 'filter_posicion' => 'front' );
		$this->assertNull( FilterGuard::canonical_redirect_url( '/catalogo/?moto=honda-xr-250&filter_posicion=front', $legacy ) );
	}

	public function test_normalize_get_globals_sorts_dedupes_and_cleans_dangling_params(): void {
		$out = FilterGuard::normalize_get_globals(
			array(
				'filter_ancho'            => '140,120,140',
				'query_type_ancho'        => 'OR',
				'filter_empty'            => '',
				'query_type_perfil'       => 'or',
				'filter_unknown'          => 'foo',
				'query_type_unknown'      => 'or',
				'product_brand'           => 'pirelli,metzeler',
				'orderby'                 => 'price',
			)
		);
		$this->assertSame(
			array(
				'filter_ancho'     => '120,140',
				'product_brand'    => 'metzeler,pirelli',
				'orderby'          => 'price',
				'query_type_ancho' => 'or',
			),
			$out
		);
	}

	public function test_has_impossible_filter_terms_distinguishes_missing_from_out_of_stock(): void {
		$labels = array(
			'ancho'         => array( '120' => '120', '240' => '240' ),
			'product_brand' => array( 'metzeler' => 'Metzeler' ),
		);
		$this->assertFalse( FilterGuard::has_impossible_filter_terms( FilterState::from_query( array( 'filter_ancho' => '120' ) ), $labels ) );
		$this->assertFalse( FilterGuard::has_impossible_filter_terms( FilterState::from_query( array( 'filter_ancho' => '120,nope', 'query_type_ancho' => 'or' ) ), $labels ) );
		$this->assertTrue( FilterGuard::has_impossible_filter_terms( FilterState::from_query( array( 'filter_ancho' => '120,nope', 'query_type_ancho' => 'and' ) ), $labels ) );
		$this->assertTrue( FilterGuard::has_impossible_filter_terms( FilterState::from_query( array( 'filter_ancho' => 'does-not-exist' ) ), $labels ) );
		$this->assertTrue( FilterGuard::has_impossible_filter_terms( FilterState::from_query( array( 'product_brand' => 'fake-brand' ) ), $labels ) );
		// Empty snapshot labels never falsely reject.
		$this->assertFalse( FilterGuard::has_impossible_filter_terms( FilterState::from_query( array( 'filter_ancho' => 'does-not-exist' ) ), array() ) );
	}

	public function test_query_filter_rejects_abusive_query_and_skips_clauses_for_impossible_terms(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'is_preview' )->justReturn( false );
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		if ( ! class_exists( 'WP_Query' ) ) {
			eval( 'class WP_Query { public array $vars = array(); public function get($k, $d = "") { return $this->vars[$k] ?? $d; } public function set($k, $v) { $this->vars[$k] = $v; } public function is_search() { return false; } public function is_main_query() { return true; } public function is_feed() { return false; } public function is_preview() { return false; } public function is_post_type_archive($pt = "") { return false; } public function is_tax($tax = "", $term = "") { return false; } }' );
		}

		$make_query = static function (): \WP_Query {
			$q = new class() extends \WP_Query {
				public array $vars = array();
				public function get( $k, $d = '' ) {
					return $this->vars[ $k ] ?? $d;
				}
				public function set( $k, $v ) {
					$this->vars[ $k ] = $v;
				}
				public function is_main_query() {
					return true;
				}
				public function is_post_type_archive( $pt = '' ) {
					return true;
				}
				public function is_tax( $tax = '', $term = '' ) {
					return false;
				}
				public function is_search() {
					return false;
				}
				public function is_feed() {
					return false;
				}
				public function is_preview() {
					return false;
				}
			};
			return $q;
		};

		// 1. Abusive query gets rejected and stripped before WC_Query.
		$_GET                  = array( 'filter_indice-carga' => '40,41,42,43,44,45,46,47,48' );
		$_SERVER['QUERY_STRING'] = http_build_query( $_GET );
		$_SERVER['REQUEST_URI']  = '/catalogo/?' . $_SERVER['QUERY_STRING'];
		$q1                      = $make_query();
		$qf1                     = new QueryFilter( static function (): void {} );
		$qf1->guard_and_normalize_query( $q1 );
		$this->assertTrue( FilterGuard::is_rejected() );
		$this->assertSame( 'too_many_values_in_facet', FilterGuard::rejection_reason() );
		$this->assertSame( array( 0 ), $q1->get( 'post__in' ) );
		$this->assertTrue( $q1->get( 'no_found_rows' ) );
		$this->assertArrayNotHasKey( 'filter_indice-carga', $_GET );

		// 2. Impossible nonexistent term skips WC post-clause filtering while keeping $_GET for UI chips.
		FilterGuard::reset();
		Cache::set(
			FacetEngine::SNAPSHOT_KEY,
			FacetEngine::encode_snapshot(
				array(
					'products' => array(),
					'labels'   => array( 'ancho' => array( '120' => '120' ) ),
				)
			),
			FacetEngine::SNAPSHOT_TTL,
			SnapshotInvalidator::BUCKET
		);
		$_GET                    = array( 'filter_ancho' => 'does-not-exist', 'query_type_ancho' => 'or' );
		$_SERVER['QUERY_STRING'] = 'filter_ancho=does-not-exist&query_type_ancho=or';
		$_SERVER['REQUEST_URI']  = '/catalogo/?' . $_SERVER['QUERY_STRING'];
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$q2                        = $make_query();
		$qf2                       = new QueryFilter( static function (): void {} );
		$qf2->guard_and_normalize_query( $q2 );
		$this->assertFalse( FilterGuard::is_rejected() );
		$this->assertSame( array( 0 ), $q2->get( 'post__in' ) );
		$this->assertFalse( $qf2->disable_post_clause_filtering( true, $q2 ) );
		$this->assertSame( 'does-not-exist', $_GET['filter_ancho'] );
	}
}
