<?php
/**
 * Tests for the motorcycle model labels of the selector.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\Compatibility;

use Motored\Core\Modules\Compatibility\RestController;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Generations stored as models with the same name get their years.
 */
final class ModelLabelsTest extends TestCase {

	public function test_same_name_models_get_their_year_span_and_unique_names_stay(): void {
		$models = array(
			array( 'id' => 97, 'name' => 'CBR600RR', 'slug' => 'cbr600rr' ),
			array( 'id' => 98, 'name' => 'CBR600RR', 'slug' => 'cbr600rr-2007' ),
			array( 'id' => 50, 'name' => 'CB300F Twister', 'slug' => 'cb300f-twister' ),
		);
		$years  = array( 97 => '2003–2006', 98 => '2007+', 50 => '2023+' );
		$out    = RestController::disambiguate_models( $models, static fn( int $id ): string => $years[ $id ] );
		$this->assertSame(
			array( 'CB300F Twister', 'CBR600RR (2003–2006)', 'CBR600RR (2007+)' ),
			array_column( $out, 'name' )
		);
		$this->assertSame( array( 50, 97, 98 ), array_column( $out, 'id' ) );
	}
}
