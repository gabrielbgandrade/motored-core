<?php
namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Tests\Unit\TestCase;

/**
 * The finder's "Tire type" counts: a bike's compatible tires per riding style and position, data-driven from pa_uso.
 */
final class UsageCountsTest extends TestCase {

	public function test_counts_each_style_per_position_from_the_same_lists(): void {
		$lists = array(
			'all'   => array( 1, 2, 3, 4, 5 ),
			'front' => array( 1, 2 ),
			'rear'  => array( 3, 4 ),
			'kit'   => array( 5 ),
		);
		$slugs = array(
			1 => array( 'trail' ),
			2 => array( 'calle' ),
			3 => array( 'enduro' ),
			4 => array( 'trail', 'touring' ),
			5 => array( 'cross' ),
		);

		$out = MatchEngine::count_by_usage( $lists, $slugs );

		// Dual purpose (mixed) = pa_uso trail.
		$this->assertSame(
			array(
				'all'   => 2,
				'front' => 1,
				'rear'  => 1,
				'kit'   => 0,
			),
			$out['dual']
		);
		// Knobby = trail, enduro or cross.
		$this->assertSame(
			array(
				'all'   => 4,
				'front' => 1,
				'rear'  => 2,
				'kit'   => 1,
			),
			$out['knobby']
		);
	}

	public function test_a_street_bike_without_mixed_tires_offers_no_tire_type(): void {
		$lists = array(
			'all'   => array( 7, 8 ),
			'front' => array( 7 ),
			'rear'  => array( 8 ),
			'kit'   => array(),
		);
		$slugs = array(
			7 => array( 'sport' ),
			// 8 has no pa_uso term at all.
		);

		$this->assertSame( array(), MatchEngine::count_by_usage( $lists, $slugs ) );
	}
}
