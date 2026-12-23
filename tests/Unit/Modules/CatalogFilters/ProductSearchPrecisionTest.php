<?php
namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\ProductSearch;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\SearchText;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Word-level matching and precision tiers of the shop search ("trail 3" must not list Trailmax or SKUs with a 3).
 */
final class ProductSearchPrecisionTest extends TestCase {

	/**
	 * Catalog sample shaped like the live "trail 3" report.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $docs = array();

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Functions\when( '__' )->returnArg();

		$tire = static function ( int $id, string $title, string $sku, string $line ): array {
			return ProductSearch::compile_document(
				array(
					'id'       => $id,
					'title'    => $title,
					'sku'      => $sku,
					'in_stock' => true,
					'attr_map' => array(
						TireSpecs::ATTR_LINE  => array( array( 'slug' => strtolower( str_replace( ' ', '-', $line ) ), 'name' => $line ) ),
						TireSpecs::ATTR_USAGE => array( array( 'slug' => 'trail', 'name' => 'Trail' ) ),
					),
				)
			);
		};

		$this->docs = array(
			$tire( 101, 'Cubierta Pirelli 160/60ZR17 69W TL Scorpion Trail 3', 'PIR-2795800', 'Scorpion Trail 3' ),
			$tire( 102, 'Cubierta Dunlop 150/70R18 70H TT Trailmax Mixtour', 'DUN-635103', 'Trailmax Mixtour' ),
			$tire( 103, 'Kit de Cubiertas Metzeler Enduro 3 Sahara 140/80-17 + 90/90-21', 'MET-3', 'Enduro 3 Sahara' ),
			$tire( 104, 'Cubierta Metzeler 110/80-19 59H TL Tourance', 'MET-3054', 'Tourance' ),
			$tire( 105, 'Cubierta Pirelli 90/90-21 54V TL Scorpion Trail 3', 'PIR-2803300', 'Scorpion Trail 3' ),
			$tire( 106, 'Kit de Cubiertas Metzeler Tourance Next 150/70-18 + 90/90-21', 'MET-KTN', 'Tourance Next' ),
			$tire( 107, 'Cubierta Pirelli 140/80-17 69H TL MT60', 'PIR-2313', 'MT60' ),
		);
	}

	/**
	 * @param list<array<string,mixed>>|null $bikes Bikes index.
	 * @return list<int>
	 */
	private function search( string $q, ?array $bikes = array() ): array {
		return ProductSearch::search( $q, true, 50, $this->docs, $bikes );
	}

	public function test_model_phrase_returns_only_that_model(): void {
		$this->assertEqualsCanonicalizing( array( 101, 105 ), $this->search( 'trail 3' ) );
		$this->assertEqualsCanonicalizing( array( 101, 105 ), $this->search( 'Scorpion Trail 3' ) );
		$this->assertSame( array( 106 ), $this->search( 'tourance next' ) );
	}

	public function test_size_plus_model_narrows_to_one_tire(): void {
		$this->assertSame( array( 101 ), $this->search( '160/60ZR17 trail 3' ) );
	}

	public function test_short_numbers_never_match_inside_skus_or_sizes(): void {
		// "3" is a whole word in "Trail 3" and "Enduro 3"; never inside "PIR-2313", "DUN-635103" or "130/80".
		$this->assertSame( array( 103 ), $this->search( 'sahara 3' ) );
		$this->assertSame( array( 107 ), $this->search( 'pirelli mt60' ) );
		$this->assertNotContains( 102, $this->search( 'trail 3' ) );
		$this->assertNotContains( 107, $this->search( 'trail 3' ) );
	}

	public function test_brand_plus_model_keeps_every_tire_of_the_model(): void {
		$this->assertEqualsCanonicalizing( array( 104, 106 ), $this->search( 'metzeler tourance' ) );
		$this->assertEqualsCanonicalizing( array( 104, 106 ), $this->search( 'tourance' ) );
	}

	public function test_word_prefix_is_a_fallback_when_nothing_matches_exactly(): void {
		$this->assertSame( array( 102 ), $this->search( 'trailm' ) );
	}

	public function test_words_naming_a_motorcycle_list_its_compatible_tires(): void {
		$bikes = array(
			array(
				'slug'     => 'kawasaki-klx300-2025-actual',
				'haystack' => SearchText::haystack( 'Kawasaki KLX300 2025+' ),
				'ids'      => array( 102, 107 ),
			),
			array(
				'slug'     => 'kawasaki-klx150',
				'haystack' => SearchText::haystack( 'Kawasaki KLX150 2020-2024' ),
				'ids'      => array( 104 ),
			),
		);
		$this->assertEqualsCanonicalizing( array( 102, 107 ), $this->search( 'klx 300', $bikes ) );
		$this->assertSame( array( 107 ), $this->search( 'klx300 pirelli', $bikes ) );
		// Words the catalog explains never trigger the motorcycle path.
		$this->assertEqualsCanonicalizing( array( 101, 105 ), $this->search( 'trail 3', $bikes ) );
	}

	public function test_kit_pair_queries_handle_imperial_partials_mid_typing_and_strict_mode(): void {
		$docs = array(
			ProductSearch::compile_document(
				array(
					'id'       => 201,
					'title'    => 'Kit de cubiertas Pirelli 2.50-17 + 80/100-14 Super City',
					'in_stock' => true,
				)
			),
			ProductSearch::compile_document(
				array(
					'id'       => 202,
					'title'    => 'Kit de cubiertas Pirelli 2.75-17 + 80/100-14 Supercity',
					'in_stock' => true,
				)
			),
			ProductSearch::compile_document(
				array(
					'id'       => 203,
					'title'    => 'Cubierta Pirelli 80/100-14 49L TT Super City',
					'in_stock' => true,
				)
			),
			ProductSearch::compile_document(
				array(
					'id'       => 204,
					'title'    => 'Kit de cubiertas Pirelli 90/90-18 + 80/100-18 MT60',
					'in_stock' => true,
				)
			),
			ProductSearch::compile_document(
				array(
					'id'       => 205,
					'title'    => 'Cubierta Pirelli 120/70-17 Angel City',
					'in_stock' => true,
				)
			),
		);

		foreach ( array( '80/100-14+2.50', '80/100-14+2.5', '80/100-14+2,50', '80/100-14+2.50-1', '80/100-14+2.50-17', '2.50-17+80/100-14', '2.50+80/100-14' ) as $q ) {
			$this->assertSame( array( 201 ), ProductSearch::search( $q, true, 10, $docs, array() ), $q );
			$this->assertSame( array( 201 ), ProductSearch::search( $q, true, 10, $docs, array(), true ), 'strict ' . $q );
		}

		foreach ( array( '90/90-18+80/100-18', '90/90-18+80/100-1', '90/90-18+80/1' ) as $q ) {
			$this->assertSame( array( 204 ), ProductSearch::search( $q, true, 10, $docs, array() ), $q );
			$this->assertSame( array( 204 ), ProductSearch::search( $q, true, 10, $docs, array(), true ), 'strict ' . $q );
		}

		// Mid-typing single size rim prefix keeps matching.
		$this->assertSame( array( 205 ), ProductSearch::search( '120/70-1', true, 10, $docs, array() ) );

		// Non-existent kit pair: strict mode returns empty; shop mode falls back to single-size matches.
		$this->assertSame( array(), ProductSearch::search( '80/100-14+3.00', true, 10, $docs, array(), true ) );
		$fallback = ProductSearch::search( '80/100-14+3.00', true, 10, $docs, array(), false );
		$this->assertContains( 201, $fallback );
		$this->assertContains( 202, $fallback );
		$this->assertContains( 203, $fallback );
	}

	public function test_compile_document_handles_half_attributed_kit_with_rear_attribute_only(): void {
		$doc = ProductSearch::compile_document(
			array(
				'id'       => 301,
				'title'    => 'Kit de cubiertas Pirelli 2.50-17 + 80/100-14 Super City',
				'in_stock' => true,
				'attr_map' => array(
					TireSpecs::ATTR_REAR_SIZE => array( array( 'slug' => '80-100-14', 'name' => '80/100-14' ) ),
				),
			)
		);

		$this->assertTrue( $doc['is_kit'] );
		$this->assertSame( '2.50-17', $doc['front'] );
		$this->assertSame( '80/100-14', $doc['rear'] );
		$this->assertSame( array( '2.50-17', '80/100-14' ), $doc['sizes'] );
	}
}
