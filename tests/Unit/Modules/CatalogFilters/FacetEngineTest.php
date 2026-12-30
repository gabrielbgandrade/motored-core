<?php
namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\FacetEngine;
use Motored\Core\Modules\CatalogFilters\FilterRenderer;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Tests\Unit\TestCase;

require_once dirname( __DIR__, 3 ) . '/stubs/object-cache.php';

final class FacetEngineTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		FacetEngine::reset();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->returnArg();
	}

	public function test_catalog_heading_uses_only_resolved_motorcycle_and_canonical_sizes(): void {
		$state = FilterState::from_query( array( 'moto' => 'yamaha-xtz-250-abs-2026-actual', 'pos' => 'kit' ) );
		$this->assertSame( 'Tire kits for Yamaha XTZ 250 ABS 2026+', FilterRenderer::catalog_heading( $state, 'Yamaha XTZ 250 ABS 2026+', '' ) );
		$this->assertSame( '', FilterRenderer::catalog_heading( $state, '', '' ) );
		$this->assertSame( 'Tires 150/70-17', FilterRenderer::catalog_heading( FilterState::from_query( array() ), '', '150/70-17' ) );
		$rear = FilterState::from_query( array( 'kit_trasera' => '160/60-17' ) );
		$this->assertTrue( $rear->is_kit_context() );
		$this->assertSame( 'Tire kits with rear 160/60-17', FilterRenderer::catalog_heading( $rear, '', '' ) );
		$pair = FilterState::from_query( array( 'kit_trasera' => '160/60-17', 'kit_delantera' => '120/70-17' ) );
		$this->assertSame( 'Tire kits 120/70-17 + 160/60-17', FilterRenderer::catalog_heading( $pair, '', '' ) );
		$this->assertSame( 'Tire kits for Yamaha XTZ 250 ABS 2026+', FilterRenderer::catalog_heading( $rear, 'Yamaha XTZ 250 ABS 2026+', '' ) );
		$this->assertFalse( FilterState::from_query( array() )->is_kit_context() );
		$this->assertFalse( FilterState::from_query( array( 'pos' => 'kit' ) )->is_kit_context() );
		$this->assertSame( 'Tire kits with 110/70-17', FilterRenderer::catalog_heading( FilterState::from_query( array( 'kit_medida' => '110/70-17' ) ), '', '' ) );
		$this->assertSame( 'Tire kits 110/70-17 + 150/60-17', FilterRenderer::catalog_heading( FilterState::from_query( array( 'kit_medida' => '110/70-17+150/60-17' ) ), '', '' ) );
	}

	public function test_disjunctive_counts_kits_exclusion_imperial_no_profile_and_etrto_order(): void {
		$rows = array(
			// Product 1: single front metric 120/70-17, Pirelli, speed W, in stock.
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'delantero', 'name' => 'Delantero' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'pirelli', 'name' => 'Pirelli' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_ancho', 'slug' => '120', 'name' => '120' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_perfil', 'slug' => '70', 'name' => '70' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_rodado', 'slug' => '17', 'name' => '17' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_indice-velocidad', 'slug' => 'w', 'name' => 'W' ),

			// Product 2: single front metric 110/70-17, Metzeler, speed H, in stock.
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'delantero', 'name' => 'Delantero' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'metzeler', 'name' => 'Metzeler' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_ancho', 'slug' => '110', 'name' => '110' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_perfil', 'slug' => '70', 'name' => '70' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_rodado', 'slug' => '17', 'name' => '17' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_indice-velocidad', 'slug' => 'h', 'name' => 'H' ),

			// Product 3: imperial rear 4.10-18 (NO pa_perfil!), Pirelli, speed S, in stock.
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'trasero', 'name' => 'Trasero' ),
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'pirelli', 'name' => 'Pirelli' ),
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'pa_ancho', 'slug' => '4-10', 'name' => '4.10' ),
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'pa_rodado', 'slug' => '18', 'name' => '18' ),
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'pa_indice-velocidad', 'slug' => 's', 'name' => 'S' ),

			// Product 4: KIT with stray pa_ancho=120 — MUST be excluded from width/rim/speed facets!
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'metzeler', 'name' => 'Metzeler' ),
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'pa_ancho', 'slug' => '120', 'name' => '120' ),
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'pa_rodado', 'slug' => '17', 'name' => '17' ),

			// Product 5: out of stock 120/70-17 — excluded when only_in_stock=true.
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'pa_posicion', 'slug' => 'delantero', 'name' => 'Delantero' ),
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'pa_ancho', 'slug' => '120', 'name' => '120' ),
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'pa_perfil', 'slug' => '70', 'name' => '70' ),
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'pa_rodado', 'slug' => '17', 'name' => '17' ),
		);

		$snapshot = FacetEngine::assemble_snapshot_rows( $rows );

		// 1. Size combinations exclude kits and out-of-stock, and emit p=null for imperial 4.10-18.
		$combos = FacetEngine::size_combinations( $snapshot, true );
		$this->assertCount( 3, $combos );
		$this->assertSame( '4-10', $combos[0]['w'] );
		$this->assertNull( $combos[0]['p'] );
		$this->assertSame( '18', $combos[0]['r'] );
		$this->assertSame( 1, $combos[0]['c'] );

		// 2. Unfiltered ETRTO speed order: S < H < W (not H < S < W!).
		$all_res    = FacetEngine::compute_facets( $snapshot, new FilterState(), array( 'only_in_stock' => true, 'sale_ids' => array( 1 => true, 4 => true ) ) );
		$this->assertSame( 4, $all_res['total'] );
		$speed_list = array_column( $all_res['facets'][ TireSpecs::ATTR_SPEED_RATING ], 'label' );
		$this->assertSame( array( 'S', 'H', 'W' ), $speed_list );
		$this->assertSame( 2, $all_res['facets']['oferta'][0]['count'] );

		// 3. Disjunctive counts: filter ancho=120 + rodado=17 -> total=1 (Product 1; Kit 4 excluded!),
		// yet ancho facet STILL shows 110 (count 1) alongside 120 (count 1) because both satisfy rodado=17!
		$state = FilterState::from_query(
			array(
				'filter_ancho'  => '120',
				'query_type_ancho' => 'or',
				'filter_rodado' => '17',
			)
		);
		$res   = FacetEngine::compute_facets( $snapshot, $state, array( 'only_in_stock' => true, 'sale_ids' => array( 1 => true ) ) );
		$this->assertSame( 1, $res['total'] );
		$widths = array_column( $res['facets'][ TireSpecs::ATTR_WIDTH ], 'count', 'slug' );
		$this->assertSame( array( '110' => 1, '120' => 1 ), $widths );
		// Numeric slugs strictly remain strings.
		foreach ( $res['facets'][ TireSpecs::ATTR_WIDTH ] as $w_item ) {
			$this->assertIsString( $w_item['slug'] );
		}
	}

	public function test_motorcycle_positions_keep_alternate_buckets_without_expanding_other_facets(): void {
		Functions\when( '_x' )->returnArg();
		$snapshot = FacetEngine::assemble_snapshot_rows(
			array(
				array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'both', 'name' => 'Both' ),
				array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_ancho', 'slug' => '160', 'name' => '160' ),
				array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			)
		);
		$state = FilterState::from_query( array( 'moto' => 'benelli', 'pos' => 'kit' ) );
		$result = FacetEngine::compute_facets(
			$snapshot,
			$state,
			array(
				'moto_ids' => array( 1 => true, 2 => true ),
				'moto_positions' => array( 'rear' => array( 1 => true ), 'kit' => array( 2 => true ) ),
				'sale_ids' => array(),
			)
		);
		$this->assertSame( 1, $result['total'] );
		$this->assertSame( array( 'rear' => 1, 'kit' => 1 ), array_column( $result['facets'][ TireSpecs::ATTR_POSITION ], 'count', 'slug' ) );
		$this->assertSame( array( 'rear' => false, 'kit' => true ), array_column( $result['facets'][ TireSpecs::ATTR_POSITION ], 'active', 'slug' ) );
		$this->assertSame( array(), $result['facets'][ TireSpecs::ATTR_WIDTH ] );
	}

	public function test_benchmark_3000_products_disjunctive_facets_runs_in_milliseconds(): void {
		$products = array();
		$widths   = array( '90', '100', '110', '120', '130', '140', '150', '160', '180', '190', '4-10', '2-75' );
		$profiles = array( '55', '60', '70', '80', '90' );
		$rims     = array( '14', '16', '17', '18', '19', '21' );
		$brands   = array( 'pirelli', 'metzeler', 'michelin', 'dunlop', 'bridgestone' );
		$speeds   = array( 's', 't', 'h', 'v', 'w' );

		for ( $i = 1; $i <= 3000; $i++ ) {
			$w          = $widths[ $i % count( $widths ) ];
			$is_imp     = str_contains( $w, '-' );
			$products[] = array(
				'id'       => $i,
				'in_stock' => 0 !== ( $i % 10 ),
				'is_kit'   => 0 === ( $i % 15 ),
				'cats'     => array( 'cubiertas' ),
				'brands'   => array( $brands[ $i % count( $brands ) ] ),
				'attrs'    => array(
					TireSpecs::ATTR_POSITION     => array( 0 === ( $i % 15 ) ? 'kit' : ( 0 === ( $i % 2 ) ? 'delantero' : 'trasero' ) ),
					TireSpecs::ATTR_WIDTH        => 0 === ( $i % 15 ) ? array() : array( $w ),
					TireSpecs::ATTR_PROFILE      => ( 0 === ( $i % 15 ) || $is_imp ) ? array() : array( $profiles[ $i % count( $profiles ) ] ),
					TireSpecs::ATTR_RIM          => 0 === ( $i % 15 ) ? array() : array( $rims[ $i % count( $rims ) ] ),
					TireSpecs::ATTR_SPEED_RATING => 0 === ( $i % 15 ) ? array() : array( $speeds[ $i % count( $speeds ) ] ),
				),
			);
		}

		$snapshot = array(
			'products' => $products,
			'labels'   => array(),
		);
		$state    = FilterState::from_query(
			array(
				'filter_rodado' => '17',
				'product_brand' => 'pirelli,metzeler',
			)
		);

		$start = microtime( true );
		$res   = FacetEngine::compute_facets(
			$snapshot,
			$state,
			array(
				'only_in_stock' => true,
				'sale_ids'      => array( 1 => true, 2 => true, 3 => true ),
			)
		);
		$ms    = ( microtime( true ) - $start ) * 1000.0;

		$this->assertGreaterThan( 0, $res['total'] );
		$this->assertLessThan( 150.0, $ms, sprintf( '3000-product facet count took %.2f ms', $ms ) );
	}

	public function test_kit_view_restricts_counts_and_selected_size_reads_labels(): void {
		$rows     = array(
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'trasero', 'name' => 'Trasero' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'pirelli', 'name' => 'Pirelli' ),
			array( 'id' => 7, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 7, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'metzeler', 'name' => 'Metzeler' ),
		);
		$snapshot = FacetEngine::assemble_snapshot_rows( $rows );
		$res      = FacetEngine::compute_facets( $snapshot, new FilterState(), array( 'only_in_stock' => true, 'kit_ids' => array( 7 => true ) ) );
		$this->assertSame( 1, $res['total'] );
		$this->assertSame( array( 'metzeler' ), array_values( array_column( array_filter( $res['facets']['product_brand'], static fn( $i ) => $i['count'] > 0 ), 'slug' ) ) );

		$labels = array(
			TireSpecs::ATTR_WIDTH   => array( '4-10' => '4.10', '130' => '130' ),
			TireSpecs::ATTR_PROFILE => array( '70' => '70' ),
			TireSpecs::ATTR_RIM     => array( '18' => '18', '17' => '17' ),
		);
		$metric   = FilterState::from_query( array( 'filter_ancho' => '130', 'filter_perfil' => '70', 'filter_rodado' => '17' ) );
		$imperial = FilterState::from_query( array( 'filter_ancho' => '4-10', 'filter_rodado' => '18' ) );
		$two      = FilterState::from_query( array( 'filter_ancho' => '130,4-10', 'filter_rodado' => '17' ) );
		$this->assertSame( '130/70-17', FilterRenderer::selected_size( $metric, $labels ) );
		$this->assertSame( '4.10-18', FilterRenderer::selected_size( $imperial, $labels ) );
		$this->assertSame( '', FilterRenderer::selected_size( $two, $labels ) );
	}

	public function test_kit_pairs_count_listed_kits_per_exact_pair_most_stocked_first(): void {
		$kit  = static fn( int $id, string $stock ): array => array( 'id' => $id, 'stock_status' => $stock, 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' );
		$rows = array(
			$kit( 1, 'instock' ),
			$kit( 2, 'instock' ),
			$kit( 3, 'instock' ),
			$kit( 4, 'outofstock' ),
			array( 'id' => 5, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'trasero', 'name' => 'Trasero' ),
		);
		$snapshot = FacetEngine::assemble_snapshot_rows( $rows );
		$pairs    = array(
			1 => array( '90/90-21', '120/80-18' ),
			2 => array( '120/80-18', '90/90-21' ), // Same pair, axles the other way round.
			3 => array( '90/90-21', '140/80-17' ),
			4 => array( '90/90-21', '120/80-18' ), // Out of stock.
			5 => array( '120/80-18', '120/80-18' ), // Not a kit in the catalog.
			9 => array( '100/90-19', '130/80-17' ), // Not listed (draft or hidden).
		);

		$list = FacetEngine::kit_pairs( $snapshot, true, $pairs );
		$this->assertSame(
			array(
				array( 'k' => '90/90-21+120/80-18', 'f' => '90/90-21', 'r' => '120/80-18', 'c' => 2 ),
				array( 'k' => '90/90-21+140/80-17', 'f' => '90/90-21', 'r' => '140/80-17', 'c' => 1 ),
			),
			$list
		);
		// The finder's key is the catalog's ?kit_medida= value.
		$this->assertSame( FilterState::canonical_kit( '90/90-21 + 120/80-18' ), $list[0]['k'] );

		$all = FacetEngine::kit_pairs( $snapshot, false, $pairs );
		$this->assertSame( 3, $all[0]['c'] );
	}

	public function test_directional_kit_size_options_respect_real_position_pairs_and_combined_filters(): void {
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

		$rows = array(
			// Kit 1: Pirelli, front 120/70-17, rear 160/60-17, combos, in stock.
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'product_cat', 'slug' => 'combos', 'name' => 'Combos' ),
			array( 'id' => 1, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'pirelli', 'name' => 'Pirelli' ),
			// Kit 2: Metzeler, front 110/70-17, rear 160/60-17, combos, in stock.
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'product_cat', 'slug' => 'combos', 'name' => 'Combos' ),
			array( 'id' => 2, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'metzeler', 'name' => 'Metzeler' ),
			// Kit 3: Pirelli, INVERTED position: front 160/60-17, rear 120/70-17, combos, in stock.
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'product_cat', 'slug' => 'combos', 'name' => 'Combos' ),
			array( 'id' => 3, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'pirelli', 'name' => 'Pirelli' ),
			// Kit 4: Michelin, front 90/90-21, rear 120/80-18, combos, in stock.
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'product_cat', 'slug' => 'combos', 'name' => 'Combos' ),
			array( 'id' => 4, 'stock_status' => 'instock', 'taxonomy' => 'product_brand', 'slug' => 'michelin', 'name' => 'Michelin' ),
			// Kit 5: Pirelli, front 120/70-17, rear 160/60-17, combos, OUT of stock.
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'pa_posicion', 'slug' => 'kit', 'name' => 'Kit' ),
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'product_cat', 'slug' => 'combos', 'name' => 'Combos' ),
			array( 'id' => 5, 'stock_status' => 'outofstock', 'taxonomy' => 'product_brand', 'slug' => 'pirelli', 'name' => 'Pirelli' ),
		);
		$snapshot = FacetEngine::assemble_snapshot_rows( $rows );
		$pairs    = array(
			1 => array( '120/70-17', '160/60-17' ),
			2 => array( '110/70-17', '160/60-17' ),
			3 => array( '160/60-17', '120/70-17' ),
			4 => array( '90/90-21', '120/80-18' ),
			5 => array( '120/70-17', '160/60-17' ),
		);

		// 1. No rear selected: front options stay empty; inverted kit 3 counts ONLY under rear 120/70-17, never 160/60-17.
		$initial = FacetEngine::kit_size_options( $snapshot, new FilterState(), $pairs, array( 'only_in_stock' => true, 'cat_slugs' => array( 'combos' ) ) );
		$this->assertTrue( $initial['has_kits'] );
		$this->assertSame( array(), $initial['front'] );
		$this->assertSame(
			array( '120/70-17' => 1, '120/80-18' => 1, '160/60-17' => 2 ),
			array_column( $initial['rear'], 'count', 'size' )
		);

		// 2. Selecting rear 160/60-17 offers ONLY real front sizes paired with rear 160/60-17 (110/70-17 and 120/70-17).
		$rear_state = FilterState::from_query( array( 'kit_trasera' => '160/60-17' ) );
		$with_rear  = FacetEngine::kit_size_options( $snapshot, $rear_state, $pairs, array( 'only_in_stock' => true, 'cat_slugs' => array( 'combos' ) ) );
		$this->assertSame(
			array( '110/70-17' => 1, '120/70-17' => 1 ),
			array_column( $with_rear['front'], 'count', 'size' )
		);

		// 3. Combined with brand=pirelli: only Pirelli's real front (120/70-17) remains for rear 160/60-17.
		$brand_state = FilterState::from_query( array( 'kit_trasera' => '160/60-17', 'product_brand' => 'pirelli' ) );
		$with_brand  = FacetEngine::kit_size_options( $snapshot, $brand_state, $pairs, array( 'only_in_stock' => true, 'cat_slugs' => array( 'combos' ) ) );
		$this->assertSame(
			array( '120/70-17' => 1 ),
			array_column( $with_brand['front'], 'count', 'size' )
		);
		$this->assertSame(
			array( '120/70-17' => 1, '160/60-17' => 1 ),
			array_column( $with_brand['rear'], 'count', 'size' )
		);

		// 4. Active chips: removing rear clears front too; removing front keeps rear.
		$pair_state = FilterState::from_query( array( 'kit_trasera' => '160/60-17', 'kit_delantera' => '120/70-17', 'product_brand' => 'pirelli' ) );
		$chips      = FilterRenderer::build_active_chips( $pair_state, 'https://example.test/categoria-producto/combos/', $snapshot['labels'] );
		$by_facet   = array_column( $chips, null, 'facet' );
		$this->assertArrayHasKey( 'kit_trasera', $by_facet );
		$this->assertArrayHasKey( 'kit_delantera', $by_facet );
		$this->assertStringNotContainsString( 'kit_trasera=', $by_facet['kit_trasera']['url'] );
		$this->assertStringNotContainsString( 'kit_delantera=', $by_facet['kit_trasera']['url'] );
		$this->assertStringContainsString( 'kit_trasera=160%2F60-17', $by_facet['kit_delantera']['url'] );
		$this->assertStringNotContainsString( 'kit_delantera=', $by_facet['kit_delantera']['url'] );
	}

	public function test_search_snapshot_is_cached_and_multi_valued_sizes_sort_deterministically(): void {
		$snap = array(
			'products' => array(
				array(
					'id'       => 10,
					'in_stock' => true,
					'is_kit'   => false,
					'cats'     => array(),
					'brands'   => array(),
					'attrs'    => array(
						TireSpecs::ATTR_WIDTH   => array( '130', '110' ),
						TireSpecs::ATTR_PROFILE => array( '80', '70' ),
						TireSpecs::ATTR_RIM     => array( '18', '17' ),
					),
				),
			),
			'labels'   => array(),
		);
		$combos = FacetEngine::size_combinations( $snap, true );
		$this->assertCount( 1, $combos );
		$this->assertSame( '110', $combos[0]['w'] );
		$this->assertSame( '70', $combos[0]['p'] );
		$this->assertSame( '17', $combos[0]['r'] );

		$this->fake_storage();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		\Motored\Core\Support\Cache::set( FacetEngine::SNAPSHOT_SEARCH_KEY, $snap, FacetEngine::SNAPSHOT_TTL, \Motored\Core\Modules\CatalogFilters\SnapshotInvalidator::BUCKET );
		$wpdb = \Mockery::mock( 'wpdb_fake' );
		$wpdb->shouldReceive( 'get_results' )->never();
		$GLOBALS['wpdb'] = $wpdb;
		FacetEngine::reset();
		$this->assertSame( $snap, FacetEngine::snapshot( true ) );
		unset( $GLOBALS['wpdb'] );
	}

	public function test_brand_counts_mirror_size_combinations_rules(): void {
		$tire  = static fn( int $id, bool $stock, array $brands, bool $kit = false, bool $sized = true ): array => array(
			'id'       => $id,
			'in_stock' => $stock,
			'is_kit'   => $kit,
			'cats'     => array(),
			'brands'   => $brands,
			'attrs'    => $sized ? array( 'ancho' => array( '120' ), 'rodado' => array( '17' ) ) : array(),
		);
		$snap  = array(
			'products' => array(
				$tire( 1, true, array( 'pirelli' ) ),
				$tire( 2, true, array( 'pirelli', 'metzeler' ) ),
				$tire( 3, false, array( 'metzeler' ) ),
				$tire( 4, true, array( 'kenda' ), true ),
				$tire( 5, true, array( 'kenda' ), false, false ),
				$tire( 6, true, array( 'avon' ) ),
			),
			'labels'   => array( 'product_brand' => array( 'pirelli' => 'Pirelli', 'metzeler' => 'Metzeler', 'avon' => 'Avon' ) ),
		);
		$this->assertSame(
			array(
				array( 's' => 'pirelli', 'l' => 'Pirelli', 'c' => 2 ),
				array( 's' => 'avon', 'l' => 'Avon', 'c' => 1 ),
				array( 's' => 'metzeler', 'l' => 'Metzeler', 'c' => 1 ),
			),
			FacetEngine::brand_counts( $snap, true )
		);
		$all = FacetEngine::brand_counts( $snap, false );
		$this->assertSame( array( 'metzeler' => 2, 'pirelli' => 2, 'avon' => 1 ), array_column( $all, 'c', 's' ) );
		$this->assertCount( 1, FacetEngine::brand_counts( $snap, true, 1 ) );
	}

	public function test_compute_facets_returns_in_stock_and_out_of_stock_totals(): void {
		$snap = array(
			'products' => array(
				array( 'id' => 1, 'in_stock' => true, 'cats' => array(), 'brands' => array(), 'attrs' => array( 'rodado' => array( '17' ) ) ),
				array( 'id' => 2, 'in_stock' => true, 'cats' => array(), 'brands' => array(), 'attrs' => array( 'rodado' => array( '17' ) ) ),
				array( 'id' => 3, 'in_stock' => false, 'cats' => array(), 'brands' => array(), 'attrs' => array( 'rodado' => array( '17' ) ) ),
			),
			'labels'   => array( 'rodado' => array( '17' => '17' ) ),
		);
		$res  = FacetEngine::compute_facets( $snap, \Motored\Core\Modules\CatalogFilters\FilterState::from_query( array() ), array( 'only_in_stock' => false ) );
		$this->assertSame( 3, $res['total'] );
		$this->assertSame( 2, $res['in_stock'] );
		$this->assertSame( 1, $res['out_of_stock'] );
	}

	public function test_compressed_snapshot_roundtrip_and_brand_slugs_context(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		$snap = array(
			'products' => array(
				array( 'id' => 1, 'in_stock' => true, 'is_kit' => false, 'cats' => array( 'neumaticos' ), 'brands' => array( 'metzeler' ), 'attrs' => array( 'rodado' => array( '17' ) ) ),
				array( 'id' => 2, 'in_stock' => true, 'is_kit' => false, 'cats' => array( 'neumaticos' ), 'brands' => array( 'pirelli' ), 'attrs' => array( 'rodado' => array( '18' ) ) ),
			),
			'labels'   => array(
				'product_brand' => array( 'metzeler' => 'Metzeler', 'pirelli' => 'Pirelli' ),
				'rodado'        => array( '17' => '17', '18' => '18' ),
			),
		);

		$encoded = FacetEngine::encode_snapshot( $snap );
		$this->assertSame( 'facet_snapshot_v2', FacetEngine::SNAPSHOT_KEY );
		$this->assertSame( 'facet_snapshot_search_v2', FacetEngine::SNAPSHOT_SEARCH_KEY );
		if ( function_exists( 'gzcompress' ) ) {
			$this->assertArrayHasKey( 'z', $encoded );
			$this->assertIsString( $encoded['z'] );
		}
		$this->assertSame( $snap, FacetEngine::decode_snapshot( $encoded ) );
		// Legacy uncompressed snapshot stays readable during rolling deploys.
		$this->assertSame( $snap, FacetEngine::decode_snapshot( $snap ) );
		$this->assertNull( FacetEngine::decode_snapshot( array( 'z' => 'corrupt' ) ) );

		// brand_slugs filters in memory with zero SQL.
		$res = FacetEngine::compute_facets( $snap, new FilterState(), array( 'only_in_stock' => true, 'brand_slugs' => array( 'metzeler' ) ) );
		$this->assertSame( 1, $res['total'] );
		$this->assertSame( array( '17' ), array_column( $res['facets'][ TireSpecs::ATTR_RIM ], 'slug' ) );
	}
}
