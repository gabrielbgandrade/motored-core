<?php
namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Tests\Unit\TestCase;

final class FilterStateTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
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
	}

	public function test_parses_native_woo_params_keeps_numeric_slugs_as_strings_and_preserves_unknown_params(): void {
		$state = FilterState::from_query(
			array(
				'filter_ancho'      => '120,4.10',
				'query_type_ancho'  => 'or',
				'filter_rodado'     => '17',
				'product_brand'     => 'pirelli,metzeler',
				'oferta'            => '1',
				'moto'              => 'honda-xr-250-tornado-2001-2024',
				'pos'               => 'rear',
				'paged'             => '3',
				'orderby'           => 'price',
				'utm_source'        => 'ig',
			)
		);

		$this->assertSame( array( '120', '4-10' ), $state->attribute_terms( TireSpecs::ATTR_WIDTH ) );
		$this->assertSame( array( '17' ), $state->attribute_terms( TireSpecs::ATTR_RIM ) );
		foreach ( $state->attribute_terms( TireSpecs::ATTR_WIDTH ) as $slug ) {
			$this->assertIsString( $slug );
		}
		$this->assertSame( array( 'metzeler', 'pirelli' ), $state->brands() );
		$this->assertTrue( $state->on_sale() );
		$this->assertSame( 'honda-xr-250-tornado-2001-2024', $state->moto() );
		$this->assertSame( 'rear', $state->pos() );
		$this->assertSame( array( 'orderby' => 'price', 'utm_source' => 'ig' ), $state->extra() );
		$this->assertArrayNotHasKey( 'paged', $state->extra() );

		// Toggling strips /page/3/ and ?paged=, keeps unknown params, removes toggled value.
		$toggled = $state->toggle_url( 'https://example.test/tienda/page/3/', TireSpecs::ATTR_WIDTH, '120' );
		$this->assertStringStartsWith( 'https://example.test/tienda/?', $toggled );
		$this->assertStringContainsString( 'filter_ancho=4-10', $toggled );
		$this->assertStringContainsString( 'query_type_ancho=or', $toggled );
		$this->assertStringContainsString( 'orderby=price', $toggled );
		$this->assertStringContainsString( 'utm_source=ig', $toggled );
		$this->assertStringNotContainsString( 'paged=', $toggled );

		// Clearing removes all filter params + moto while preserving unknown params.
		$cleared = $state->clear_url( 'https://example.test/tienda/page/2/' );
		$this->assertSame( 'https://example.test/tienda/?orderby=price&utm_source=ig', $cleared );
	}

	public function test_motorcycle_position_switch_replaces_taxonomy_and_preserves_other_filters(): void {
		$state = FilterState::from_query( array( 'moto' => 'benelli', 'filter_posicion' => 'front', 'filter_ancho' => '160' ) );
		$rear  = $state->with_toggled( 'pos', 'rear' );
		$this->assertSame( array( 'moto' => 'benelli', 'pos' => 'rear', 'filter_ancho' => '160', 'query_type_ancho' => 'and' ), $rear->to_query_args() );
		$this->assertTrue( $rear->is_active( 'pos', 'rear' ) );
		$this->assertArrayNotHasKey( 'pos', $rear->with_toggled( 'pos', 'rear' )->to_query_args() );
		$this->assertSame( 'kit', $rear->kits_view( '160/60-17' )->pos() );
	}

	public function test_preserves_plain_archive_routing_and_native_and_operator(): void {
		$state = FilterState::from_query( array( 'filter_ancho' => '120,130', 'query_type_ancho' => 'and' ) );
		$url   = $state->build_url( 'https://example.test/?product_cat=cubiertas&paged=2' );

		$this->assertStringContainsString( 'product_cat=cubiertas', $url );
		$this->assertStringContainsString( 'query_type_ancho=and', $url );
		$this->assertStringNotContainsString( 'paged=', $url );
	}

	public function test_kit_size_view_parses_keeps_and_drops_unit_only_filters(): void {
		$state = FilterState::from_query(
			array(
				'filter_ancho'    => '130',
				'filter_perfil'   => '70',
				'filter_rodado'   => '17',
				'filter_uso'      => 'calle',
				'product_brand'   => 'pirelli',
			)
		);
		$this->assertSame( '', $state->kit_size() );

		$kits = $state->kits_view( '130/70-17' );
		$this->assertSame( '130/70-17', $kits->kit_size() );
		$this->assertSame( array(), $kits->attribute_terms( TireSpecs::ATTR_WIDTH ) );
		$this->assertSame( array(), $kits->attribute_terms( TireSpecs::ATTR_RIM ) );
		$this->assertSame( array( 'calle' ), $kits->attribute_terms( TireSpecs::ATTR_USAGE ) );
		$this->assertSame( array( 'pirelli' ), $kits->brands() );
		$args = $kits->to_query_args();
		$this->assertSame( '130/70-17', $args['kit_medida'] );
		$this->assertArrayNotHasKey( 'filter_ancho', $args );
		$this->assertTrue( $kits->has_catalog_filter() );

		$back = FilterState::from_query( array( 'kit_medida' => '130/70 - 17', 'utm' => 'x' ) );
		$this->assertSame( '130/70-17', $back->kit_size() );
		$this->assertArrayNotHasKey( 'kit_medida', $back->extra() );
		$this->assertSame( '', $back->with_toggled( 'kit_medida', '130/70-17' )->kit_size() );
		$this->assertSame( '', FilterState::from_query( array( 'kit_medida' => 'nonsense' ) )->kit_size() );
		$this->assertTrue( FilterState::from_query( array( 'stock' => 'instock' ) )->in_stock() );
	}

	public function test_kit_view_takes_an_exact_front_and_rear_pair_in_any_order_and_separator(): void {
		// A raw "+" in a URL arrives as a space; "%2B", "," and the reversed order are the same view.
		foreach ( array( '120/80-18+90/90-21', '120/80-18 90/90-21', '90/90-21 + 120/80-18', '120/80-18, 90/90-21' ) as $raw ) {
			$state = FilterState::from_query( array( 'kit_medida' => $raw ) );
			$this->assertSame( '90/90-21+120/80-18', $state->kit_size(), $raw );
		}
		$this->assertSame( '90/90-21 + 120/80-18', FilterState::kit_label( '90/90-21+120/80-18' ) );
		$this->assertSame( '130/70-17', FilterState::canonical_kit( '130/70-17' ) );
		// A pair with one unreadable half is not a pair (and not a single size either).
		$this->assertSame( '', FilterState::canonical_kit( '120/80-18 + nonsense' ) );
		// Toggling the same pair (typed the other way round) clears it.
		$pair = FilterState::from_query( array( 'kit_medida' => '120/80-18+90/90-21' ) );
		$this->assertSame( '', $pair->with_toggled( 'kit_medida', '90/90-21+120/80-18' )->kit_size() );
		$this->assertSame( '90/90-21+120/80-18', $pair->to_query_args()['kit_medida'] );
	}

	public function test_in_stock_parses_toggles_and_round_trips(): void {
		$state = FilterState::from_query(
			array(
				'stock'   => '1',
				'orderby' => 'price',
			)
		);

		$this->assertTrue( $state->in_stock() );
		$this->assertTrue( $state->is_active( 'stock' ) );
		$this->assertTrue( $state->has_catalog_filter() );
		$this->assertSame( array( 'orderby' => 'price' ), $state->extra() );
		$this->assertSame( array( 'orderby' => 'price', 'stock' => '1' ), $state->to_query_args() );
		$this->assertFalse( $state->with_toggled( 'stock' )->in_stock() );
		$this->assertFalse( $state->cleared()->in_stock() );
		$this->assertFalse( FilterState::from_query( array( 'stock' => 'no' ) )->in_stock() );
	}

	public function test_secondary_clear_preserves_primary_context_and_extra_params(): void {
		$moto_state = FilterState::from_query(
			array(
				'moto'          => 'yamaha-xtz-250-abs-2026',
				'pos'           => 'rear',
				'product_brand' => 'pirelli',
				'filter_uso'    => 'trail',
				'oferta'        => '1',
				'stock'         => '1',
				'orderby'       => 'price',
			)
		);
		$this->assertTrue( $moto_state->has_secondary_filters() );
		$cleared_moto = $moto_state->cleared_secondary();
		$this->assertSame( 'yamaha-xtz-250-abs-2026', $cleared_moto->moto() );
		$this->assertSame( '', $cleared_moto->pos() );
		$this->assertSame( array(), $cleared_moto->brands() );
		$this->assertSame( array(), $cleared_moto->attributes() );
		$this->assertFalse( $cleared_moto->on_sale() );
		$this->assertFalse( $cleared_moto->in_stock() );
		$this->assertSame( array( 'orderby' => 'price' ), $cleared_moto->extra() );
		$this->assertFalse( $cleared_moto->has_secondary_filters() );

		$size_state = FilterState::from_query(
			array(
				'filter_ancho'     => '150',
				'query_type_ancho' => 'or',
				'filter_perfil'    => '70',
				'filter_rodado'    => '17',
				'product_brand'    => 'metzeler',
				'oferta'           => '1',
				's'                => 'tourance',
			)
		);
		$this->assertTrue( $size_state->has_secondary_filters( true ) );
		$cleared_size = $size_state->cleared_secondary( true );
		$this->assertSame( array( '150' ), $cleared_size->attribute_terms( TireSpecs::ATTR_WIDTH ) );
		$this->assertSame( array( '70' ), $cleared_size->attribute_terms( TireSpecs::ATTR_PROFILE ) );
		$this->assertSame( array( '17' ), $cleared_size->attribute_terms( TireSpecs::ATTR_RIM ) );
		$this->assertSame( array(), $cleared_size->brands() );
		$this->assertFalse( $cleared_size->on_sale() );
		$this->assertSame( array( 's' => 'tourance' ), $cleared_size->extra() );
		$this->assertFalse( $cleared_size->has_secondary_filters( true ) );

		$kit_state = FilterState::from_query(
			array(
				'kit_medida'    => '90/90-21+120/80-18',
				'product_brand' => 'pirelli',
			)
		);
		$cleared_kit_url = $kit_state->clear_secondary_url( 'https://example.test/tienda/' );
		$this->assertStringContainsString( 'kit_medida=90%2F90-21%2B120%2F80-18', $cleared_kit_url );
		$this->assertStringNotContainsString( 'product_brand=', $cleared_kit_url );
	}

	public function test_kits_view_drops_position_attribute_and_search_query_without_motorcycle(): void {
		$state = FilterState::from_query(
			array(
				'filter_posicion' => 'trasera',
				'filter_ancho'    => '150',
				'filter_perfil'   => '70',
				'filter_rodado'   => '17',
				'product_brand'   => 'pirelli',
				's'               => '150/70-17',
				'post_type'       => 'product',
				'orderby'         => 'price',
			)
		);

		$kits = $state->kits_view( '150/70-17' );
		$args = $kits->to_query_args();

		$this->assertSame( '150/70-17', $args['kit_medida'] );
		$this->assertArrayNotHasKey( 'filter_posicion', $args );
		$this->assertArrayNotHasKey( 'filter_ancho', $args );
		$this->assertArrayNotHasKey( 's', $args );
		$this->assertArrayNotHasKey( 'post_type', $args );
		$this->assertSame( 'pirelli', $args['product_brand'] );
		$this->assertSame( 'price', $args['orderby'] );
	}

	public function test_directional_kit_sizes_parse_depend_on_rear_reset_on_change_and_clear_cleanly(): void {
		// Front without rear is ignored (delantera requires trasera).
		$front_only = FilterState::from_query( array( 'kit_delantera' => '120/70-17' ) );
		$this->assertSame( '', $front_only->kit_rear() );
		$this->assertSame( '', $front_only->kit_front() );
		$this->assertFalse( $front_only->has_catalog_filter() );

		// Rear only.
		$rear_only = FilterState::from_query( array( 'kit_trasera' => '160/60 - 17', 'product_brand' => 'pirelli', 'orderby' => 'price' ) );
		$this->assertSame( '160/60-17', $rear_only->kit_rear() );
		$this->assertSame( '', $rear_only->kit_front() );
		$this->assertTrue( $rear_only->is_active( 'kit_trasera', '160/60-17' ) );
		$this->assertTrue( $rear_only->has_catalog_filter() );
		$this->assertTrue( $rear_only->has_secondary_filters() );
		$this->assertSame(
			array( 'orderby' => 'price', 'product_brand' => 'pirelli', 'kit_trasera' => '160/60-17' ),
			$rear_only->to_query_args()
		);

		// Rear + front pair.
		$pair = $rear_only->with_toggled( 'kit_delantera', '120/70-17' );
		$this->assertSame( '160/60-17', $pair->kit_rear() );
		$this->assertSame( '120/70-17', $pair->kit_front() );
		$this->assertTrue( $pair->is_active( 'kit_delantera', '120/70-17' ) );

		// Clearing ONLY front keeps rear and brand.
		$cleared_front = $pair->with_toggled( 'kit_delantera', '120/70-17' );
		$this->assertSame( '160/60-17', $cleared_front->kit_rear() );
		$this->assertSame( '', $cleared_front->kit_front() );
		$this->assertSame( array( 'pirelli' ), $cleared_front->brands() );

		// Changing rear resets front.
		$changed_rear = $pair->with_toggled( 'kit_trasera', '150/70-17' );
		$this->assertSame( '150/70-17', $changed_rear->kit_rear() );
		$this->assertSame( '', $changed_rear->kit_front() );

		// Clearing rear clears front too.
		$cleared_rear = $pair->with_toggled( 'kit_trasera', '160/60-17' );
		$this->assertSame( '', $cleared_rear->kit_rear() );
		$this->assertSame( '', $cleared_rear->kit_front() );

		// Clear secondary filters clears both kit_trasera and kit_delantera while keeping orderby.
		$cleared_all = $pair->cleared_secondary();
		$this->assertSame( '', $cleared_all->kit_rear() );
		$this->assertSame( '', $cleared_all->kit_front() );
		$this->assertSame( array(), $cleared_all->brands() );
		$this->assertSame( array( 'orderby' => 'price' ), $cleared_all->extra() );
	}

	public function test_equivalent_filter_orders_produce_identical_canonical_keys_and_strip_unknown_filters(): void {
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );

		$a = FilterState::from_query(
			array(
				'filter_ancho'      => '140,120',
				'query_type_ancho'  => 'or',
				'product_brand'     => 'pirelli,metzeler',
				'filter_bogus'      => 'ignore-me',
				'query_type_bogus'  => 'or',
				'utm_source'        => 'ig',
			)
		);
		$b = FilterState::from_query(
			array(
				'product_brand'    => 'metzeler,pirelli',
				'filter_ancho'     => '120,140,120',
				'query_type_ancho' => 'OR',
				'utm_source'       => 'fb',
			)
		);

		$this->assertSame( array( '120', '140' ), $a->attribute_terms( TireSpecs::ATTR_WIDTH ) );
		$this->assertSame( array( 'metzeler', 'pirelli' ), $a->brands() );
		$this->assertSame( 'or', $b->operator( TireSpecs::ATTR_WIDTH ) );
		$this->assertArrayNotHasKey( 'filter_bogus', $a->extra() );
		$this->assertArrayNotHasKey( 'query_type_bogus', $a->extra() );
		$this->assertSame( $a->canonical_key( array( 'cat_slugs' => array( 'neumaticos', 'calle' ) ) ), $b->canonical_key( array( 'cat_slugs' => array( 'calle', 'neumaticos' ) ) ) );
		$this->assertSame( 2, $a->filter_group_count() );
		$this->assertSame( 4, $a->total_value_count() );
		$this->assertSame( 2, $a->max_values_in_any_facet() );
	}
}
