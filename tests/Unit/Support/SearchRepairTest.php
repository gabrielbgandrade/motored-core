<?php
/**
 * Tests for SearchRepair (glued sizes, roman numerals, typos), shared cases with the finder script.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Support;

use Motored\Core\Support\SearchRepair;
use Motored\Core\Tests\Unit\TestCase;

/**
 * What shoppers type is repaired before the search reads it.
 */
final class SearchRepairTest extends TestCase {

	/**
	 * Shared fixture.
	 *
	 * @return array<string,mixed>
	 */
	private static function cases(): array {
		return json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/search-repair-cases.json' ), true );
	}

	public function test_glued_digits_become_a_sold_size_only(): void {
		$c     = self::cases();
		$known = array_fill_keys( $c['known'], 1 );
		foreach ( $c['glued'] as $row ) {
			$this->assertSame( '' === $row['size'] ? null : $row['size'], SearchRepair::split_digits( $row['q'], $known ), $row['q'] );
		}
		$this->assertSame( 'pirelli 140/70-17', SearchRepair::glued_sizes( 'pirelli 1407017', $known ) );
		$this->assertSame( 'sku 282200', SearchRepair::glued_sizes( 'sku 282200', $known ) );
	}

	public function test_distance_matches_the_finder(): void {
		foreach ( self::cases()['distance'] as $row ) {
			$this->assertSame( $row['d'], SearchRepair::distance( $row['a'], $row['b'], $row['max'] ), $row['a'] . ' / ' . $row['b'] );
		}
	}

	public function test_roman_numerals_two_to_four_become_digits(): void {
		$this->assertSame( 'diablo rosso 4', SearchRepair::romans( 'diablo rosso iv' ) );
		$this->assertSame( 'rosso 2 y rosso 3', SearchRepair::romans( 'rosso II y rosso iii' ) );
		$this->assertSame( 'lasertec v', SearchRepair::romans( 'lasertec v' ) );
		$this->assertSame( 'river', SearchRepair::romans( 'river' ) );
	}

	public function test_unknown_words_take_the_closest_catalog_word(): void {
		$vocab = array(
			'pirelli'  => 200,
			'metzeler' => 170,
			'diablo'   => 60,
			'rosso'    => 50,
			'dunlop'   => 15,
		);
		$this->assertSame( 'pirelli diablo rosso', SearchRepair::fix_typos( 'pireli diablo rosso', $vocab ) );
		$this->assertSame( 'metzeler', SearchRepair::fix_typos( 'metzler', $vocab ) );
		$this->assertSame( 'michelin', SearchRepair::fix_typos( 'michelin', $vocab ), 'No close word: unchanged.' );
		$this->assertSame( 'wave 110', SearchRepair::fix_typos( 'wave 110', $vocab ), 'Short words and numbers stay.' );
	}
}
