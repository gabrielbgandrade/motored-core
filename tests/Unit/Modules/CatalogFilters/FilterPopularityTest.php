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
}
