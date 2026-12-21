<?php
/**
 * Tests for the quick filter popularity keys.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Motored\Core\Modules\CatalogFilters\FilterPopularity;
use Motored\Core\Modules\CatalogFilters\FilterState;
use Brain\Monkey\Functions;
use Motored\Core\Tests\Unit\TestCase;

/**
 * FilterPopularity::keys().
 */
final class FilterPopularityTest extends TestCase {

	/**
	 * Brands, attributes and offers count; the motorcycle and its position do not.
	 */
	public function test_keys_of_active_filters(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
		$state = FilterState::from_query(
			array(
				'product_brand' => 'pirelli',
				'filter_rodado' => '17',
				'oferta'        => '1',
				'moto'          => 'honda-cb300f',
				'pos'           => 'front',
			)
		);
		$keys  = FilterPopularity::keys( $state );
		$this->assertContains( 'product_brand:pirelli', $keys );
		$this->assertContains( 'rodado:17', $keys );
		$this->assertContains( 'oferta:1', $keys );
		$this->assertCount( 3, $keys );
	}

	/**
	 * Made-up slugs from the URL never count, and one request counts at most MAX_KEYS values.
	 */
	public function test_known_keys_drop_unknown_values_and_cap(): void {
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );
		$state = FilterState::from_query(
			array(
				'product_brand' => 'pirelli,fake-brand',
				'filter_rodado' => '17,999',
				'oferta'        => '1',
			)
		);
		$labels = array(
			'product_brand' => array( 'pirelli' => 'Pirelli' ),
			'rodado'        => array( '17' => '17' ),
		);
		$this->assertSame( array( 'product_brand:pirelli', 'rodado:17', 'oferta:1' ), FilterPopularity::known_keys( $state, $labels ) );

		$many   = implode( ',', array_map( static fn( int $i ): string => 'b' . $i, range( 1, 50 ) ) );
		$state  = FilterState::from_query( array( 'product_brand' => $many ) );
		$labels = array( 'product_brand' => array_fill_keys( explode( ',', $many ), 'x' ) );
		$this->assertCount( FilterPopularity::MAX_KEYS, FilterPopularity::known_keys( $state, $labels ) );
	}

	/**
	 * Crawlers, HEAD and agent-less requests are not shoppers.
	 */
	public function test_countable_request(): void {
		$backup = $_SERVER;
		$_SERVER['REQUEST_METHOD']  = 'GET';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Safari/604.1';
		$this->assertTrue( FilterPopularity::countable_request() );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; Googlebot/2.1)';
		$this->assertFalse( FilterPopularity::countable_request() );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';
		$_SERVER['REQUEST_METHOD']  = 'HEAD';
		$this->assertFalse( FilterPopularity::countable_request() );
		$_SERVER = $backup;
	}
}
