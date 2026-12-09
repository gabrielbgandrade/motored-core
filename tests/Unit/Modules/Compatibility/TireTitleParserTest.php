<?php
namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Compatibility\TireAttributePlan;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\Compatibility\TireTitleParser;
use Motored\Core\Tests\Unit\TestCase;

final class TireTitleParserTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_title' )->alias(
			static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) )
		);
	}

	public function test_every_usage_keyword_maps_to_an_installed_pa_uso_term(): void {
		$map   = ( new \ReflectionClassConstant( TireTitleParser::class, 'USAGE_MAP' ) )->getValue();
		$terms = \Motored\Core\Modules\Compatibility\AttributeInstaller::fixed_term_sets()[ TireSpecs::ATTR_USAGE ];
		$this->assertIsArray( $map );
		foreach ( $map as $needle => $slug ) {
			$this->assertArrayHasKey( $slug, $terms, 'keyword ' . $needle );
		}
	}

	public function test_ignores_inner_tubes_and_non_tire_products(): void {
		$tube = TireTitleParser::parse_product( array( 'title' => 'Camara de aire MB 18' ) );
		$this->assertSame( 'skip', $tube['status'] );
		$this->assertSame( 'non_tire', $tube['reason'] );

		$tube_size = TireTitleParser::parse_product( array( 'title' => 'Cámara Pirelli 90/90-21 reforzada' ) );
		$this->assertSame( 'skip', $tube_size['status'] );
		$this->assertSame( 'non_tire', $tube_size['reason'] );

		$oil = TireTitleParser::parse_product( array( 'title' => 'Aceite Motul 5100 10W40 1L' ) );
		$this->assertSame( 'skip', $oil['status'] );
		$this->assertSame( 'non_tire', $oil['reason'] );
	}

	public function test_season_markings_and_unrecognized_rating_do_not_pollute_models(): void {
		$stats = array( 'by_size' => array( '130/80-17' => array( 'front' => 0, 'rear' => 10 ) ) );
		$draft = TireTitleParser::parse_product(
			array( 'title' => 'Cubierta Metzeler 130/80R17 65VM TL M+S Karoo Street +S', 'brand' => 'Metzeler' ),
			$stats
		);
		$this->assertSame( 'Karoo Street', $draft['input']['line'] );
		$this->assertSame( '', $draft['input']['load'] );
		$this->assertSame( '', $draft['input']['speed'] );
		$this->assertSame( 'tl', $draft['input']['tube'] );
		$this->assertSame( TireTitleParser::CONF_LOW, $draft['confidence'] );

		$valid = TireTitleParser::parse_product(
			array( 'title' => 'Cubierta Pirelli 170/60R17 72V TL M+S Scorpion Rally Str', 'brand' => 'Pirelli' ),
			array( 'by_size' => array( '170/60-17' => array( 'front' => 0, 'rear' => 10 ) ) )
		);
		$this->assertSame( 'Scorpion Rally Str', $valid['input']['line'] );
		$this->assertSame( '72', $valid['input']['load'] );
		$this->assertSame( 'V', $valid['input']['speed'] );
		$this->assertSame( TireTitleParser::CONF_MEDIUM, $valid['confidence'], 'M+S is not a kit separator.' );

		$pirelli = TireTitleParser::parse_product( array( 'title' => 'Cubierta Pirelli 100/90-19 57VM TL M+S Scorpion Rally Str +S' ) );
		$this->assertSame( 'Scorpion Rally Str', $pirelli['input']['line'] );
		$this->assertSame( TireTitleParser::CONF_LOW, $pirelli['confidence'] );

		foreach ( array(
			'Cubierta Pirelli 90/90-21 54SMT TT MT60' => 'MT60',
			'Cubierta Metzeler 140/80-17 Enduro 3 Sahara 69Hsmt' => 'Enduro 3 Sahara',
		) as $title => $model ) {
			$ambiguous = TireTitleParser::parse_product( array( 'title' => $title ) );
			$this->assertSame( $model, $ambiguous['input']['line'], $title );
			$this->assertSame( '', $ambiguous['input']['load'], $title );
			$this->assertSame( '', $ambiguous['input']['speed'], $title );
			$this->assertSame( TireTitleParser::CONF_LOW, $ambiguous['confidence'], $title );
		}
	}

	public function test_inferred_positions_require_review_but_explicit_position_is_high(): void {
		$stats = array(
			'by_size' => array( '130/80-17' => array( 'front' => 0, 'rear' => 10 ) ),
			'pairs'   => array( '90/90-21|130/80-17' => 10 ),
		);
		$unit = TireTitleParser::parse_product( array( 'title' => 'Cubierta 130/80-17 65H TL Modelo' ), $stats );
		$this->assertSame( TireTitleParser::CONF_MEDIUM, $unit['confidence'] );
		$kit = TireTitleParser::parse_product( array( 'title' => 'Kit cubiertas 90/90-21 + 130/80-17 Modelo' ), $stats );
		$this->assertSame( TireTitleParser::CONF_MEDIUM, $kit['confidence'] );
		$explicit = TireTitleParser::parse_product( array( 'title' => 'Cubierta trasera 130/80-17 65H TL Modelo' ), $stats );
		$this->assertSame( TireTitleParser::CONF_HIGH, $explicit['confidence'] );
	}

	public function test_parses_single_tire_with_full_specs_and_fitment_position(): void {
		$stats = array(
			'by_size' => array(
				'160/60-17' => array( 'front' => 0, 'rear' => 14 ),
				'90/90-21'  => array( 'front' => 28, 'rear' => 0 ),
				'90/90-18'  => array( 'front' => 5, 'rear' => 4 ),
			),
			'pairs'   => array(),
		);

		$rear = TireTitleParser::parse_product(
			array(
				'title' => 'Cubierta Pirelli 160/60R17 69H TL MT60 RS',
				'brand' => 'Pirelli',
				'tags'  => array( 'Trail / Adventure' ),
			),
			$stats
		);
		$this->assertSame( 'parsed', $rear['status'] );
		$this->assertSame( 'unit', $rear['kind'] );
		$this->assertSame( TireTitleParser::CONF_MEDIUM, $rear['confidence'] );
		$this->assertSame( TireSpecs::POS_REAR, $rear['input']['position'] );
		$this->assertSame( '160/60R17', $rear['input']['size'] );
		$this->assertSame( '69', $rear['input']['load'] );
		$this->assertSame( 'H', $rear['input']['speed'] );
		$this->assertSame( TireSpecs::CONST_RADIAL, $rear['input']['construction'] );
		$this->assertSame( 'tl', $rear['input']['tube'] );
		$this->assertSame( 'MT60 RS', $rear['input']['line'] );
		$this->assertSame( 'trail', $rear['input']['usage'] );
		$plan = TireAttributePlan::build( $rear['input'] );
		$this->assertSame( array(), $plan['errors'] );
		$this->assertSame( '160/60-17', $plan['terms'][ TireSpecs::ATTR_REAR_SIZE ]['name'] );

		// Ambiguous size (appears on both front and rear in bikes) stays medium confidence for review.
		$ambig = TireTitleParser::parse_product(
			array(
				'title' => 'Cubierta Pirelli 90/90-18 51P TT Super City',
				'brand' => 'Pirelli',
			),
			$stats
		);
		$this->assertSame( TireTitleParser::CONF_MEDIUM, $ambig['confidence'] );
		$this->assertSame( TireSpecs::POS_BOTH, $ambig['input']['position'] );
	}

	public function test_parses_real_production_kit_titles_including_metric_plus_imperial(): void {
		$cases = array(
			array(
				'title' => 'Kit de Cubiertas Pirelli Scorpion Rally Str 150/70-17 + 90/90-21',
				'front' => '90/90-21',
				'rear'  => '150/70-17',
				'model' => 'Scorpion Rally Str',
				'const' => '',
			),
			array(
				'title' => 'Kit de Cubiertas Pirelli Scorpion Rally 140/80R17 + 110/70R17',
				'front' => '110/70R17',
				'rear'  => '140/80R17',
				'model' => 'Scorpion Rally',
				'const' => TireSpecs::CONST_RADIAL,
			),
			array(
				'title' => 'Kit de Cubiertas Pirelli Scorpion Trail 3 170/60-17 + 120/70-19',
				'front' => '120/70-19',
				'rear'  => '170/60-17',
				'model' => 'Scorpion Trail 3',
				'const' => '',
			),
			array(
				'title' => 'Kit de Cubiertas Pirelli Diablo 160/60ZR17 + 120/70ZR17',
				'front' => '120/70ZR17',
				'rear'  => '160/60ZR17',
				'model' => 'Diablo',
				'const' => TireSpecs::CONST_RADIAL,
			),
			array(
				'title' => 'Kit de Cubiertas Metzeler ME77 130/90-15 + 3.00-18',
				'front' => '3.00-18',
				'rear'  => '130/90-15',
				'model' => 'ME77',
				'const' => '',
			),
			array(
				'title' => 'Kit de Cubiertas Pirelli Scorpion Rally 150/60R17 + 110/70R17',
				'front' => '110/70R17',
				'rear'  => '150/60R17',
				'model' => 'Scorpion Rally',
				'const' => TireSpecs::CONST_RADIAL,
			),
		);

		foreach ( $cases as $c ) {
			$res = TireTitleParser::parse_product( array( 'title' => $c['title'] ) );
			$this->assertSame( 'parsed', $res['status'], $c['title'] );
			$this->assertSame( 'kit', $res['kind'], $c['title'] );
			$this->assertSame( TireTitleParser::CONF_MEDIUM, $res['confidence'], $c['title'] );
			$this->assertSame( TireSpecs::POS_KIT, $res['input']['position'], $c['title'] );
			$this->assertSame( $c['front'], $res['input']['size'], $c['title'] );
			$this->assertSame( $c['rear'], $res['input']['rear_size'], $c['title'] );
			$this->assertSame( $c['model'], $res['input']['line'], $c['title'] );
			$this->assertSame( $c['const'], $res['input']['construction'], $c['title'] );

			$plan = TireAttributePlan::build( $res['input'] );
			$this->assertSame( array(), $plan['errors'], $c['title'] );
			$this->assertNull( $plan['terms'][ TireSpecs::ATTR_WIDTH ], 'Kits never write width terms' );
			$this->assertNotNull( $plan['spec'], 'Kits produce KitSpec sheet' );
		}
	}

	public function test_kit_enrichment_inherits_load_speed_tube_and_radial_designation_from_unit_tires(): void {
		$kit = TireTitleParser::parse_product(
			array(
				'title' => 'Kit de Cubiertas Pirelli Scorpion Trail 3 170/60-17 + 120/70-19',
				'brand' => 'Pirelli',
			)
		);

		$units = array(
			array(
				'id'           => 201,
				'brand_norm'   => 'pirelli',
				'model_norm'   => 'scorpiontrail3',
				'canonical'    => '120/70-19',
				'position'     => TireSpecs::POS_FRONT,
				'designation'  => '120/70R19',
				'load'         => '60',
				'speed'        => 'V',
				'construction' => TireSpecs::CONST_RADIAL,
				'tube'         => 'tl',
				'line'         => 'Scorpion Trail 3',
			),
			array(
				'id'           => 202,
				'brand_norm'   => 'pirelli',
				'model_norm'   => 'scorpiontrail3',
				'canonical'    => '170/60-17',
				'position'     => TireSpecs::POS_REAR,
				'designation'  => '170/60R17',
				'load'         => '72',
				'speed'        => 'V',
				'construction' => TireSpecs::CONST_RADIAL,
				'tube'         => 'tl',
				'line'         => 'Scorpion Trail 3',
			),
		);

		$enriched = TireTitleParser::enrich_kit_from_units( $kit, $units );
		$this->assertSame( 'matched', $enriched['kit_enrichment'] );
		$this->assertSame( 201, $enriched['source_front_id'] );
		$this->assertSame( 202, $enriched['source_rear_id'] );
		$this->assertSame( '120/70R19', $enriched['input']['size'] );
		$this->assertSame( '60', $enriched['input']['load'] );
		$this->assertSame( 'V', $enriched['input']['speed'] );
		$this->assertSame( 'tl', $enriched['input']['tube'] );
		$this->assertSame( '170/60R17', $enriched['input']['rear_size'] );
		$this->assertSame( '72', $enriched['input']['rear_load'] );
		$this->assertSame( 'V', $enriched['input']['rear_speed'] );
		$this->assertSame( 'tl', $enriched['input']['rear_tube'] );

		$plan = TireAttributePlan::build( $enriched['input'] );
		$this->assertSame( array(), $plan['errors'] );
		$this->assertSame( 60, $plan['spec'][ TireSpecs::POS_FRONT ]['load'] );
		$this->assertSame( 72, $plan['spec'][ TireSpecs::POS_REAR ]['load'] );
		$this->assertSame( 'radial', $plan['terms'][ TireSpecs::ATTR_CONSTRUCTION ]['slug'] );
		$this->assertSame( 'tl', $plan['terms'][ TireSpecs::ATTR_TUBE ]['slug'] );
	}

	public function test_kit_enrichment_refuses_to_guess_when_two_unit_skus_disagree(): void {
		$kit = TireTitleParser::parse_product(
			array(
				'title' => 'Kit de Cubiertas Pirelli Diablo 160/60ZR17 + 120/70ZR17',
				'brand' => 'Pirelli',
			)
		);

		$units = array(
			array(
				'id'           => 301,
				'brand_norm'   => 'pirelli',
				'model_norm'   => 'diablo',
				'canonical'    => '120/70-17',
				'position'     => TireSpecs::POS_FRONT,
				'designation'  => '120/70ZR17',
				'load'         => '58',
				'speed'        => 'W',
				'construction' => TireSpecs::CONST_RADIAL,
				'tube'         => 'tl',
				'line'         => 'Diablo',
			),
			array(
				'id'           => 302,
				'brand_norm'   => 'pirelli',
				'model_norm'   => 'diablo',
				'canonical'    => '120/70-17',
				'position'     => TireSpecs::POS_FRONT,
				'designation'  => '120/70ZR17',
				'load'         => '58',
				'speed'        => 'H',
				'construction' => TireSpecs::CONST_RADIAL,
				'tube'         => 'tl',
				'line'         => 'Diablo',
			),
		);

		$enriched = TireTitleParser::enrich_kit_from_units( $kit, $units );
		$this->assertSame( 'conflict', $enriched['kit_enrichment'] );
		$this->assertSame( '', $enriched['input']['load'] );
		$this->assertSame( 'ZR', $enriched['input']['speed'] );
	}

	public function test_kit_enrichment_requires_exact_model_and_known_brand_on_both_products(): void {
		$kit = TireTitleParser::parse_product( array( 'title' => 'Kit Cubiertas Pirelli Diablo 160/60-17 + 120/70-17', 'brand' => 'Pirelli' ) );
		$unit = array(
			'id' => 1, 'brand_norm' => 'pirelli', 'model_norm' => 'diablorosso',
			'canonical' => '120/70-17', 'position' => TireSpecs::POS_FRONT,
			'designation' => '120/70R17', 'load' => '58', 'speed' => 'W',
			'construction' => TireSpecs::CONST_RADIAL, 'tube' => 'tl', 'line' => 'Diablo Rosso',
		);
		$this->assertSame( 'none', TireTitleParser::enrich_kit_from_units( $kit, array( $unit ) )['kit_enrichment'] );
		$unit['model_norm'] = 'diablo';
		$unit['brand_norm'] = '';
		$this->assertSame( 'none', TireTitleParser::enrich_kit_from_units( $kit, array( $unit ) )['kit_enrichment'] );
		$unit['brand_norm'] = 'pirelli';
		$kit['brand_norm'] = '';
		$this->assertSame( 'none', TireTitleParser::enrich_kit_from_units( $kit, array( $unit ) )['kit_enrichment'] );
	}
}
