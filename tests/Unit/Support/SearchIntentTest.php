<?php
namespace Motored\Core\Tests\Unit\Support;

use Motored\Core\Support\SearchIntent;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Riding style synonyms, tube phrases and filler words read from shopper text.
 */
final class SearchIntentTest extends TestCase {

	public function test_dual_purpose_synonyms_are_one_riding_style(): void {
		foreach ( array( 'mixtas', 'Cubierta MIXTA', 'doble propósito', 'doble terreno', 'on/off', 'on-off', 'dual sport' ) as $q ) {
			$intent = SearchIntent::parse( $q );
			$this->assertSame( SearchIntent::USAGE_DUAL, $intent['usage'], $q );
			$this->assertSame( array( 'trail' ), $intent['usage_slugs'], $q );
		}
	}

	public function test_knobby_words_ask_for_every_off_road_style_and_win_over_dual(): void {
		$intent = SearchIntent::parse( 'cubierta royal enfield interceptor con tacos' );
		$this->assertSame( SearchIntent::USAGE_KNOBBY, $intent['usage'] );
		$this->assertSame( array( 'trail', 'enduro', 'cross' ), $intent['usage_slugs'] );
		$this->assertSame( 'cubierta royal enfield interceptor con', $intent['text'] );
		$this->assertSame( SearchIntent::USAGE_KNOBBY, SearchIntent::parse( 'mixtas taqueadas' )['usage'] );
	}

	public function test_phrases_match_whole_words_only(): void {
		// "tacos" inside another word, "mixta" inside "mixtour": no intent.
		$this->assertSame( '', SearchIntent::parse( 'tacoma' )['usage'] );
		$this->assertSame( '', SearchIntent::parse( 'trailmax mixtour' )['usage'] );
		$this->assertSame( 'trailmax mixtour', SearchIntent::parse( 'Trailmax Mixtour' )['text'] );
	}

	public function test_tube_phrases_become_a_tube_intent(): void {
		$this->assertSame( 'tl', SearchIntent::parse( 'cubierta sin cámara 17' )['tube'] );
		$this->assertSame( 'tt', SearchIntent::parse( 'con camara' )['tube'] );
		$this->assertSame( 'cubierta 17', SearchIntent::parse( 'cubierta sin cámara 17' )['text'] );
		$this->assertTrue( SearchIntent::tube_matches( 'tl', array( 'tl-tt' ) ) );
		$this->assertFalse( SearchIntent::tube_matches( 'tl', array( 'tt' ) ) );
		$this->assertTrue( SearchIntent::tube_matches( '', array() ) );
	}

	public function test_bike_text_keeps_only_the_words_that_can_name_a_motorcycle(): void {
		$this->assertSame( 'royal enfield interceptor', SearchIntent::bike_text( 'Cubierta Royal Enfield Interceptor con tacos' ) );
		$this->assertSame( 'honda tornado', SearchIntent::bike_text( 'cubiertas para mi moto honda tornado' ) );
		$this->assertSame( 'guzzi v7', SearchIntent::bike_text( 'Moto Guzzi V7' ) );
		$this->assertSame( '', SearchIntent::bike_text( 'cubiertas mixtas' ) );
	}

	public function test_usage_matches_needs_one_accepted_slug(): void {
		$this->assertTrue( SearchIntent::usage_matches( SearchIntent::USAGE_KNOBBY, array( 'enduro' ) ) );
		$this->assertFalse( SearchIntent::usage_matches( SearchIntent::USAGE_DUAL, array( 'enduro', 'calle' ) ) );
		$this->assertTrue( SearchIntent::usage_matches( '', array() ) );
	}

	public function test_shared_fixture_matches_the_php_reading_and_vocabulary(): void {
		// The same file drives tests/js/search-intent-parity.test.js against the finder's intentOf().
		$fixture = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/search-intent-cases.json' ), true );
		$this->assertSame( SearchIntent::client_config(), $fixture['config'] );
		foreach ( $fixture['cases'] as $case ) {
			$this->assertSame( $case['bike'], SearchIntent::bike_text( $case['q'] ), $case['q'] );
			$this->assertSame( $case['usage'], SearchIntent::parse( $case['q'] )['usage'], $case['q'] );
		}
	}

	public function test_client_config_lists_longest_phrases_first(): void {
		$config = SearchIntent::client_config();
		$keys   = array_keys( $config['usage'] );
		$this->assertLessThan( array_search( 'mixta', $keys, true ), array_search( 'doble proposito', $keys, true ) );
		$this->assertContains( 'cubierta', $config['noise'] );
		$this->assertSame( array( 'sin camara', 'con camara' ), $config['tube'] );
	}
}
