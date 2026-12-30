<?php
namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Motored\Core\Modules\CatalogFilters\ProductSearch;
use Motored\Core\Modules\CatalogFilters\RestController;
use Motored\Core\Modules\CatalogFilters\SearchBikeSuggest;
use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\SearchText;
use Motored\Core\Tests\Unit\TestCase;

/**
 * "cubierta royal enfield interceptor con tacos", "mixtas", "sin cámara": the catalog search, the finder matcher and
 * the search page suggestions read riding style, tube and filler words instead of requiring them as product words.
 */
final class SearchIntentSearchTest extends TestCase {

	/**
	 * @var list<array<string,mixed>>
	 */
	private array $docs = array();

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Functions\when( '__' )->returnArg();
		ProductSearch::reset();
		SearchBikeSuggest::reset();

		$tire = static function ( int $id, string $title, string $usage, string $tube ): array {
			return ProductSearch::compile_document(
				array(
					'id'       => $id,
					'title'    => $title,
					'sku'      => 'SKU-' . $id,
					'in_stock' => true,
					'attr_map' => array(
						TireSpecs::ATTR_USAGE => array( array( 'slug' => $usage, 'name' => ucfirst( $usage ) ) ),
						TireSpecs::ATTR_TUBE  => array( array( 'slug' => $tube, 'name' => strtoupper( $tube ) ) ),
					),
				)
			);
		};
		$this->docs = array(
			$tire( 201, 'Cubierta Pirelli 90/90-21 Scorpion Rally STR', 'trail', 'tl' ),
			$tire( 202, 'Cubierta Michelin 120/70ZR17 Road 5', 'calle', 'tl' ),
			$tire( 203, 'Cubierta Metzeler 140/80-18 MCE 6 Days Extreme', 'enduro', 'tt' ),
			$tire( 204, 'Cubierta Pirelli 100/90-18 City Demon', 'calle', 'tt' ),
		);
	}

	/**
	 * @param list<array<string,mixed>>|null $bikes Bikes index.
	 * @return list<int>
	 */
	private function search( string $q, ?array $bikes = array() ): array {
		return ProductSearch::search( $q, true, 50, $this->docs, $bikes );
	}

	/**
	 * @param list<int> $ids Compatible product IDs.
	 * @return list<array<string,mixed>>
	 */
	private function interceptor( array $ids ): array {
		return array(
			array(
				'slug'     => 'royal-enfield-interceptor-650-2019-actual',
				'haystack' => SearchText::haystack( 'Royal Enfield Interceptor 650 2019+' ),
				'ids'      => $ids,
			),
		);
	}

	public function test_family_alias_never_overrides_brake_variant_or_missing_year(): void {
		$bikes = array(
			array( 'slug' => 'new', 'label' => 'Yamaha XTZ 250 ABS 2026+', 'haystack' => SearchText::haystack( 'Yamaha XTZ 250 XTZ250 ABS 2026+' ), 'ids' => array( 201 ) ),
			array( 'slug' => 'old', 'label' => 'Yamaha XTZ 250 Sin ABS 2014–2018', 'haystack' => SearchText::haystack( 'Yamaha XTZ 250 XTZ250 ABS Sin ABS 2014–2018' ), 'ids' => array( 202 ) ),
		);
		$this->assertSame( array( 201 ), $this->search( 'yamaha xtz250 abs', $bikes ) );
		$this->assertSame( array( 202 ), $this->search( 'xtz 250 sin abs', $bikes ) );
		$this->assertSame( array(), $this->search( 'yamaha xtz250 abs modelo 2025', $bikes ) );
	}

	public function test_dual_purpose_synonyms_list_the_same_tires(): void {
		foreach ( array( 'mixtas', 'cubiertas mixtas', 'doble propósito', 'doble terreno' ) as $q ) {
			$this->assertSame( array( 201 ), $this->search( $q ), $q );
		}
		$this->assertEqualsCanonicalizing( array( 201, 203 ), $this->search( 'cubiertas con tacos' ) );
		$this->assertSame( array( 201 ), $this->search( 'pirelli mixta' ) );
	}

	public function test_tube_phrases_filter_by_tube_type(): void {
		// Before: "sin cámara" kept only "camara", which every TL and TT tire contains.
		$this->assertEqualsCanonicalizing( array( 201, 202 ), $this->search( 'sin cámara' ) );
		$this->assertEqualsCanonicalizing( array( 203, 204 ), $this->search( 'con camara' ) );
		$this->assertSame( array( 204 ), $this->search( 'pirelli con camara' ) );
	}

	public function test_a_named_motorcycle_with_a_riding_style_lists_its_tires_of_that_style(): void {
		$bikes = $this->interceptor( array( 202, 203 ) );
		$this->assertEqualsCanonicalizing( array( 202, 203 ), $this->search( 'cubierta royal enfield interceptor', $bikes ) );
		// Before: "tacos" was a word no motorcycle contains, so nothing was found.
		$this->assertSame( array( 203 ), $this->search( 'cubierta royal enfield interceptor con tacos', $bikes ) );
		$this->assertSame( array( 'royal-enfield-interceptor-650-2019-actual' ), ProductSearch::bike_hits( 'cubierta royal enfield interceptor con tacos' ) );
	}

	public function test_a_riding_style_no_compatible_tire_has_keeps_every_compatible_tire(): void {
		$this->assertSame( array( 202 ), $this->search( 'royal enfield interceptor con tacos', $this->interceptor( array( 202 ) ) ) );
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private function finder_index(): array {
		return CatalogRepository::group_finder_rows(
			array(
				array( 'slug' => 'royal-enfield-interceptor-650-2019-actual', 'year_from' => 2019, 'year_to' => 0, 'variant' => '', 'model_id' => 1, 'model_name' => 'Interceptor 650', 'cc' => 648, 'aliases' => '', 'brand_name' => 'Royal Enfield' ),
				array( 'slug' => 'royal-enfield-interceptor-650-doble-proposito-2019-actual', 'year_from' => 2019, 'year_to' => 0, 'variant' => '', 'model_id' => 2, 'model_name' => 'Interceptor 650 "Doble propósito"', 'cc' => 648, 'aliases' => '', 'brand_name' => 'Royal Enfield' ),
				array( 'slug' => 'moto-guzzi-v7-2021-actual', 'year_from' => 2021, 'year_to' => 0, 'variant' => '', 'model_id' => 3, 'model_name' => 'V7', 'cc' => 853, 'aliases' => '', 'brand_name' => 'Moto Guzzi' ),
			)
		);
	}

	public function test_finder_matcher_ignores_tire_words_and_riding_styles(): void {
		$index = $this->finder_index();
		foreach ( array( 'cubierta royal enfield interceptor', 'cubierta royal enfield interceptor con tacos', 'neumáticos para interceptor mixtas' ) as $q ) {
			$this->assertCount( 2, RestController::find_models( $q, $index )['models'], $q );
		}
		$this->assertSame( 'V7', RestController::find_models( 'moto guzzi', $index )['models'][0]['model'] );
		$this->assertSame( 'V7', RestController::find_models( 'moto', $index )['models'][0]['model'] );
		$this->assertSame( array(), RestController::find_models( 'cubierta pirelli', $index )['models'] );
	}

	public function test_search_page_suggests_motorcycles_only_when_they_answer_the_text(): void {
		$this->assertTrue( SearchBikeSuggest::wanted( 'cubierta royal enfield interceptor', 0, false ) );
		$this->assertTrue( SearchBikeSuggest::wanted( 'interceptor con tacos', 3, true ) );
		$this->assertFalse( SearchBikeSuggest::wanted( 'pirelli', 5, false ) );
		$this->assertFalse( SearchBikeSuggest::wanted( '120/70-17', 0, false ) );
		$this->assertFalse( SearchBikeSuggest::wanted( 'cubiertas mixtas', 0, false ) );

		$models = SearchBikeSuggest::models_for( 'cubierta royal enfield interceptor con tacos', $this->finder_index() );
		$this->assertSame( array( 'Interceptor 650', 'Interceptor 650 "Doble propósito"' ), array_column( $models, 'model' ) );
	}

	public function test_suggestion_markup_links_each_motorcycle_page_and_escapes(): void {
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url', 'esc_html__' ) as $fn ) {
			Functions\when( $fn )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		}
		Filters\expectApplied( 'motored_compat_bike_page_url' )->andReturnUsing( static fn( $url, $slug ) => 'https://shop.test/cubiertas-para/' . $slug . '/' );
		$html = SearchBikeSuggest::html( SearchBikeSuggest::models_for( 'royal enfield interceptor', $this->finder_index() ), false );
		$this->assertStringContainsString( 'class="motored-search-bikes motored-search-bikes--empty"', $html );
		$this->assertStringContainsString( 'href="https://shop.test/cubiertas-para/royal-enfield-interceptor-650-2019-actual/"', $html );
		$this->assertStringContainsString( 'Interceptor 650 &quot;Doble propósito&quot;', $html );
		$this->assertSame( 2, substr_count( $html, 'motored-search-bikes__item' ) );
		$with_sizes = SearchBikeSuggest::html( SearchBikeSuggest::models_for( 'royal enfield interceptor', $this->finder_index() ), false, array( array( 'label' => '130/70-18', 'url' => 'https://shop.test/tienda/', 'count' => 6 ) ) );
		$this->assertStringNotContainsString( 'motored-search-bikes__size-link', $with_sizes );
		$this->assertSame( 2, substr_count( $with_sizes, 'motored-search-bikes__item' ) );
	}

	public function test_empty_search_suggests_oem_or_similar_sizes_and_whatsapp(): void {
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url', 'esc_html__' ) as $fn ) {
			Functions\when( $fn )->alias( static fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) );
		}
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '?' . http_build_query( $args );
			}
		);
		Functions\when( 'home_url' )->justReturn( 'https://shop.test/' );
		Functions\when( 'wc_get_page_permalink' )->justReturn( 'https://shop.test/tienda/' );
		Functions\when( 'get_option' )->justReturn( array() );

		$combos = array(
			array( 'w' => '150', 'wl' => '150', 'p' => '70', 'pl' => '70', 'r' => '17', 'rl' => '17', 'c' => 7, 'd' => array() ),
			array( 'w' => '140', 'wl' => '140', 'p' => '70', 'pl' => '70', 'r' => '17', 'rl' => '17', 'c' => 4, 'd' => array() ),
			array( 'w' => '100', 'wl' => '100', 'p' => '90', 'pl' => '90', 'r' => '18', 'rl' => '18', 'c' => 9, 'd' => array() ),
			array( 'w' => '130', 'wl' => '130', 'p' => '70', 'pl' => '70', 'r' => '18', 'rl' => '18', 'c' => 6, 'd' => array() ),
		);

		$similar = SearchBikeSuggest::suggested_sizes( '155/70-17', array(), $combos );
		$this->assertSame( array( '150/70-17', '140/70-17' ), array_column( $similar, 'label' ) );

		$models   = SearchBikeSuggest::models_for( 'royal enfield interceptor', $this->finder_index() );
		$profiles = array(
			'royal-enfield-interceptor-650-2019-actual' => array(
				'front' => array( '1009018' => array( 'type' => 'oem', 'desig' => '100/90-18' ) ),
				'rear'  => array( '1307018' => array( 'type' => 'oem', 'desig' => '130/70-18' ) ),
			),
		);
		$oem = SearchBikeSuggest::suggested_sizes( 'interceptor', $models, $combos, $profiles );
		$this->assertSame( array( '100/90-18', '130/70-18' ), array_column( $oem, 'label' ) );
		$this->assertSame( 9, $oem[0]['count'] );

		$html = SearchBikeSuggest::html( array(), false, $similar, 'https://wa.me/5491100000000' );
		$this->assertStringContainsString( 'We could not find tires for that search', $html );
		$this->assertStringContainsString( 'Other sizes in stock', $html );
		$this->assertStringContainsString( 'These sizes are not equivalent.', $html );
		$this->assertStringNotContainsString( 'Compatible sizes', $html );
		$this->assertStringContainsString( '150/70-17', $html );
		$this->assertStringContainsString( 'href="https://wa.me/5491100000000"', $html );
		$this->assertStringContainsString( 'Ask us on WhatsApp', $html );
	}
}
