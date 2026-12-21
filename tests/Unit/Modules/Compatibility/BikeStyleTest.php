<?php
namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Compatibility\AttributeInstaller;
use Motored\Core\Modules\Compatibility\BikeStyle;
use Motored\Core\Modules\Compatibility\RestController;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class BikeStyleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'apply_filters' )->returnArg( 1 );
	}

	public function test_sanitize_accepts_term_slugs_and_sanitize_icon_enforces_allowlist(): void {
		$this->assertSame( 'cafe-racer', BikeStyle::sanitize( '  Cafe Racer  ' ) );
		$this->assertSame( 'maxi-scooter', BikeStyle::sanitize( 'Maxi-Scooter' ) );
		$this->assertSame( str_repeat( 'a', 64 ), BikeStyle::sanitize( str_repeat( 'a', 80 ) ) );
		$this->assertSame( '', BikeStyle::sanitize( '' ) );
		$this->assertSame( '', BikeStyle::sanitize( '---' ) );

		foreach ( BikeStyle::ICON_STYLES as $icon ) {
			$this->assertSame( $icon, BikeStyle::sanitize_icon( $icon ) );
			$this->assertSame( $icon, BikeStyle::sanitize_icon( '  ' . strtoupper( $icon ) . "\n" ) );
		}
		$this->assertSame( '', BikeStyle::sanitize_icon( '' ) );
		$this->assertSame( '', BikeStyle::sanitize_icon( 'cafe-racer' ) );
		$this->assertSame( '', BikeStyle::sanitize_icon( '<script>alert(1)</script>' ) );
		$this->assertSame( '', BikeStyle::sanitize_icon( 'trail; DROP TABLE wp_users' ) );
	}

	public function test_options_falls_back_to_fixed_pa_uso_terms_when_taxonomy_is_absent(): void {
		$expected = AttributeInstaller::fixed_term_sets()[ TireSpecs::ATTR_USAGE ];
		$this->assertSame( $expected, BikeStyle::options() );
		$this->assertSame( 'Trail / Adventure', BikeStyle::label( 'trail' ) );
		$this->assertSame( 'Motocross', BikeStyle::label( 'motocross' ) );
		$this->assertSame( 'Cafe racer', BikeStyle::label( 'cafe-racer' ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_options_reads_live_pa_uso_terms_including_renamed_and_custom_terms(): void {
		Functions\expect( 'taxonomy_exists' )->once()->with( 'pa_uso' )->andReturn( true );
		Functions\expect( 'get_terms' )->once()->with(
			array(
				'taxonomy'   => 'pa_uso',
				'hide_empty' => false,
				'orderby'    => 'name',
				'order'      => 'ASC',
			)
		)->andReturn(
			array(
				(object) array( 'slug' => 'cafe-racer', 'name' => 'Café Racer' ),
				(object) array( 'slug' => 'maxi-scooter', 'name' => 'Maxi Scooter' ),
				(object) array( 'slug' => 'trail', 'name' => 'Aventura & Trail' ),
			)
		);
		Functions\when( 'is_wp_error' )->justReturn( false );

		$opts = BikeStyle::options();
		$this->assertSame(
			array(
				'cafe-racer'   => 'Café Racer',
				'maxi-scooter' => 'Maxi Scooter',
				'trail'        => 'Aventura & Trail',
			),
			$opts
		);
		$this->assertSame( 'Aventura & Trail', BikeStyle::label( 'trail', $opts ) );
		$this->assertSame( 'Café Racer', BikeStyle::label( 'cafe-racer', $opts ) );
	}

	public function test_icon_for_maps_builtin_and_custom_pa_uso_slugs(): void {
		$this->assertSame( 'sport', BikeStyle::icon_for( 'calle' ) );
		$this->assertSame( 'sport', BikeStyle::icon_for( 'pista' ) );
		$this->assertSame( 'sport', BikeStyle::icon_for( 'sport' ) );
		$this->assertSame( 'sport', BikeStyle::icon_for( 'naked' ) );
		$this->assertSame( 'touring', BikeStyle::icon_for( 'touring' ) );
		$this->assertSame( 'touring', BikeStyle::icon_for( 'sport-touring' ) );
		$this->assertSame( 'trail', BikeStyle::icon_for( 'trail' ) );
		$this->assertSame( 'motocross', BikeStyle::icon_for( 'enduro' ) );
		$this->assertSame( 'motocross', BikeStyle::icon_for( 'cross' ) );
		$this->assertSame( 'motocross', BikeStyle::icon_for( 'off-road' ) );
		$this->assertSame( 'scooter', BikeStyle::icon_for( 'scooter' ) );
		$this->assertSame( 'scooter', BikeStyle::icon_for( 'maxi-scooter' ) );
		$this->assertSame( 'custom', BikeStyle::icon_for( 'custom' ) );
		$this->assertSame( 'custom', BikeStyle::icon_for( 'cafe-racer' ) );
	}

	public function test_explicit_override_wins_over_heuristic(): void {
		$this->assertSame( 'cafe-racer', BikeStyle::resolve_usage( 'cafe-racer', 'Honda', 'CB300F Twister' ) );
		$this->assertSame( 'custom', BikeStyle::resolve( 'cafe-racer', 'Honda', 'CB300F Twister' ) );
		$this->assertSame( 'touring', BikeStyle::resolve( 'touring', 'Honda', 'CB300F Twister' ) );
		$this->assertSame( 'sport', BikeStyle::resolve( '  SPORT ', 'Benelli', 'TRK 502' ) );
		// Unknown explicit custom slug maps via icon_for() instead of heuristic.
		$this->assertSame( 'scooter', BikeStyle::resolve( 'maxi-scooter', 'Benelli', 'TRK 502' ) );
	}

	public function test_resolve_usage_returns_real_pa_uso_slugs_and_resolve_maps_to_icons(): void {
		// Sport.
		$this->assertSame( 'sport', BikeStyle::resolve_usage( '', 'Honda', 'CB300F Twister' ) );
		$this->assertSame( 'sport', BikeStyle::resolve_usage( '', 'Honda', 'CB1300' ) );

		// Scooter.
		$this->assertSame( 'scooter', BikeStyle::resolve_usage( '', 'Honda', 'PCX 160' ) );
		$this->assertSame( 'scooter', BikeStyle::resolve_usage( '', 'Yamaha', 'NMAX 155' ) );
		$this->assertSame( 'scooter', BikeStyle::resolve_usage( '', 'Vespa', 'Primavera 150' ) );
		$this->assertSame( 'scooter', BikeStyle::resolve_usage( '', 'Zontes', '368 G' ) );

		// Custom.
		$this->assertSame( 'custom', BikeStyle::resolve_usage( '', 'Harley-Davidson', 'Sportster 883' ) );
		$this->assertSame( 'custom', BikeStyle::resolve_usage( '', 'Royal Enfield', 'Interceptor 650' ) );
		$this->assertSame( 'custom', BikeStyle::resolve_usage( '', 'CFMoto', '450CL-C' ) );
		$this->assertSame( 'custom', BikeStyle::resolve_usage( '', 'Honda', "CB350 H'ness" ) );

		// Touring.
		$this->assertSame( 'touring', BikeStyle::resolve_usage( '', 'BMW', 'R1200RT' ) );
		$this->assertSame( 'touring', BikeStyle::resolve_usage( '', 'Yamaha', 'FJR1300' ) );
		$this->assertSame( 'touring', BikeStyle::resolve_usage( '', 'Honda', 'VFR1200F' ) );

		// Trail (including accented models without WP remove_accents).
		$this->assertSame( 'trail', BikeStyle::resolve_usage( '', 'Benelli', 'TRK 502' ) );
		$this->assertSame( 'trail', BikeStyle::resolve_usage( '', 'BMW', 'R1200GS' ) );
		$this->assertSame( 'trail', BikeStyle::resolve_usage( '', 'Harley-Davidson', 'Pan America 1250' ) );
		$this->assertSame( 'trail', BikeStyle::resolve_usage( '', 'Voge', 'DS525X' ) );
		$this->assertSame( 'trail', BikeStyle::resolve_usage( '', 'QJMotor', 'SRT 800 SX' ) );
		$this->assertSame( 'trail', BikeStyle::resolve_usage( '', 'Yamaha', 'Ténéré 700' ) );

		// Enduro & Motocross (real pa_uso slugs -> canonical motocross icon).
		$this->assertSame( 'enduro', BikeStyle::resolve_usage( '', 'Honda', 'XR300L Tornado' ) );
		$this->assertSame( 'enduro', BikeStyle::resolve_usage( '', 'Yamaha', 'XTZ 250' ) );
		$this->assertSame( 'enduro', BikeStyle::resolve_usage( '', 'KTM', '450 EXC-F' ) );
		$this->assertSame( 'cross', BikeStyle::resolve_usage( '', 'Yamaha', 'YZ250' ) );
		$this->assertSame( 'motocross', BikeStyle::resolve( '', 'Honda', 'XR300L Tornado' ) );
		$this->assertSame( 'motocross', BikeStyle::resolve( '', 'Yamaha', 'YZ250' ) );
	}

	public function test_oem_rim_fallbacks_apply_when_no_name_rule_matches(): void {
		$this->assertSame(
			'scooter',
			BikeStyle::resolve(
				'',
				'Generic',
				'Urban 125',
				array( '110/70-12' => array( 'type' => TireSpecs::FIT_OEM ) ),
				array( '120/70-12' => array( 'type' => TireSpecs::FIT_OEM ) )
			)
		);

		$this->assertSame(
			'trail',
			BikeStyle::resolve(
				'',
				'Generic',
				'Dual 400',
				array(
					'90/90-21'  => array( 'type' => TireSpecs::FIT_OEM ),
					'110/80-19' => array( 'type' => TireSpecs::FIT_ALT ),
				),
				array( '140/80-18' => array( 'type' => TireSpecs::FIT_OEM ) )
			)
		);

		// Non-OEM 21" alternative does not override OEM 19" front rim.
		$this->assertSame(
			'sport',
			BikeStyle::resolve(
				'',
				'Generic',
				'Road 400',
				array(
					'110/80-19' => array( 'type' => TireSpecs::FIT_OEM ),
					'90/90-21'  => array( 'type' => TireSpecs::FIT_ALT ),
				),
				array( '150/70-17' => array( 'type' => TireSpecs::FIT_OEM ) )
			)
		);
	}

	public function test_client_profile_includes_sanitized_or_resolved_style(): void {
		$explicit = RestController::client_profile(
			array(
				'slug'  => 'honda-cb300f-twister-2023-actual',
				'label' => 'Honda CB300F Twister 2023+',
				'brand' => 'Honda',
				'model' => 'CB300F Twister',
				'style' => 'touring',
				'front' => array(),
				'rear'  => array(),
			)
		);
		$this->assertSame( 'touring', $explicit['style'] );

		$custom_usage = RestController::client_profile(
			array(
				'slug'  => 'royal-enfield-gt-2023',
				'label' => 'Royal Enfield Continental GT 650 2023',
				'brand' => 'Royal Enfield',
				'model' => 'Continental GT 650',
				'style' => 'cafe-racer',
				'front' => array(),
				'rear'  => array(),
			)
		);
		$this->assertSame( 'custom', $custom_usage['style'] );

		$resolved = RestController::client_profile(
			array(
				'slug'  => 'benelli-trk-502-2017-actual',
				'label' => 'Benelli TRK 502 2017+',
				'brand' => 'Benelli',
				'model' => 'TRK 502',
				'front' => array(),
				'rear'  => array(),
			)
		);
		$this->assertSame( 'trail', $resolved['style'] );
	}
}
