<?php
namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Motored\Core\Modules\Compatibility\TireCard;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Tests\Unit\TestCase;

final class TireCardTest extends TestCase {

	public function test_load_speed_code_keeps_only_valid_parts(): void {
		$this->assertSame( '69H', TireCard::load_speed_code( '69', 'H' ) );
		$this->assertSame( '58W', TireCard::load_speed_code( '58', 'w' ) );
		$this->assertSame( '73(W)', TireCard::load_speed_code( '73', 'w-par' ) );
		$this->assertSame( 'H', TireCard::load_speed_code( '', 'H' ) );
		$this->assertSame( '69', TireCard::load_speed_code( '69', 'nonsense' ) );
		$this->assertSame( '', TireCard::load_speed_code( '999', '' ) );
	}

	public function test_tube_code_reads_the_attribute_label(): void {
		$this->assertSame( 'TL', TireCard::tube_code( 'Sin cámara (TL)' ) );
		$this->assertSame( 'TT', TireCard::tube_code( 'Con cámara (TT)' ) );
		$this->assertSame( 'TL/TT', TireCard::tube_code( 'TL / TT' ) );
		$this->assertSame( '', TireCard::tube_code( 'Sin cámara' ) );
	}

	public function test_single_values_prefer_attributes(): void {
		$this->assertSame(
			array( 'load' => '69', 'speed' => 'H', 'tube' => 'Sin cámara (TL)' ),
			TireCard::single_values( '69', 'H', 'Sin cámara (TL)', 'Cubierta Pirelli 160/60R17 70W TT' )
		);
	}

	public function test_single_values_read_missing_parts_from_the_name(): void {
		$this->assertSame(
			array( 'load' => '66', 'speed' => 'S', 'tube' => '150/70 14 Dunlop Scooter Scootsmart (66S)' ),
			TireCard::single_values( '', '', '', '150/70 14 Dunlop Scooter Scootsmart (66S)' )
		);
		$single = TireCard::single_values( '', '', '', 'Cubierta Dunlop 100/90-14 51P TL Tt900' );
		$this->assertSame( '51P', TireCard::load_speed_code( $single['load'], $single['speed'] ) );
		$this->assertSame( 'TL', TireCard::tube_code( $single['tube'] ) );
	}

	public function test_zr_speed_attribute_is_not_repeated_after_the_size(): void {
		$single = TireCard::single_values( '', 'ZR', '', 'Cubierta Dunlop 110/70 Zr17 Sportmax Gpr300 (54W)' );
		$this->assertSame( '54W', TireCard::load_speed_code( $single['load'], $single['speed'] ) );
		$single = TireCard::single_values( '', 'ZR', '', 'Cubierta Dunlop 110/70 Zr17 Sportmax' );
		$this->assertSame( '', TireCard::load_speed_code( $single['load'], $single['speed'] ) );
	}

	public function test_single_values_ignore_model_codes_in_the_name(): void {
		$single = TireCard::single_values( '', '', '', 'Cubierta Borilli 140/80-18 Borilli MX007 7 Days Rally' );
		$this->assertSame( '', TireCard::load_speed_code( $single['load'], $single['speed'] ) );
		$this->assertSame( '', TireCard::tube_code( $single['tube'] ) );
	}

	public function test_indexes_give_kg_and_kmh_and_skip_unknown_values(): void {
		$this->assertSame( array( 'load' => array( 'code' => '69', 'kg' => TireSpecs::load_kg( 69 ) ), 'speed' => array( 'code' => 'H', 'kmh' => 210 ) ), TireCard::indexes( '69', 'h' ) );
		$this->assertSame( array( 'load' => array(), 'speed' => array() ), TireCard::indexes( '999', 'nonsense' ) );
	}
}
