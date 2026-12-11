<?php
namespace Motored\Core\Tests\Unit\Support;

use Motored\Core\Support\SearchText;
use Motored\Core\Tests\Unit\TestCase;

final class SearchTextPartsTest extends TestCase {

	public function test_matches_and_matches_parts_agree(): void {
		$names     = array( 'Honda CB 500 F', 'Yamaha Ténéré 700', 'Benelli TRK-502X', 'Kawasaki Z900 RS', 'Año Ñandú 125' );
		$queries   = array( '', '   ', 'cb 500', 'CB-500', 'cb500', 'cb500f', 'tenere', 'TÉNÉRÉ 700', 'trk 502', 'trk-502x', 'z 900', 'honda 500', 'honda yamaha', 'nandu 125', 'ano', 'xyz', 'cb  500  f', '500/f' );
		$any_true  = false;
		$any_false = false;
		foreach ( $names as $name ) {
			$hay = SearchText::haystack( $name );
			foreach ( $queries as $q ) {
				$expected = SearchText::matches( $hay, $q );
				$this->assertSame( $expected, SearchText::matches_parts( $hay, SearchText::query_parts( $q ) ), "$name | $q" );
				$any_true  = $any_true || $expected;
				$any_false = $any_false || ! $expected;
			}
		}
		$this->assertTrue( $any_true );
		$this->assertTrue( $any_false );
	}

	public function test_known_results(): void {
		$hay = SearchText::haystack( 'Honda CB 500 F' );
		$this->assertTrue( SearchText::matches( $hay, 'cb500' ) );
		$this->assertTrue( SearchText::matches( $hay, 'CB-500' ) );
		$this->assertTrue( SearchText::matches( $hay, 'honda 500' ) );
		$this->assertFalse( SearchText::matches( $hay, 'honda 600' ) );
		$this->assertTrue( SearchText::matches( $hay, '' ) );
		$parts = SearchText::query_parts( '  CB-500 ' );
		$this->assertSame( 'cb-500', $parts['norm'] );
		$this->assertSame( 'cb500', $parts['whole'] );
	}
}
