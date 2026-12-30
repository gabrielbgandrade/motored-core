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

	/**
	 * record() only increments tracked shallow combinations when sampled, and scores() uses batch MGET.
	 */
	public function test_record_skips_untracked_or_deep_combos_and_scores_batch_reads(): void {
		require_once dirname( __DIR__, 3 ) . '/stubs/object-cache.php';
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', trim( (string) $s ) ), '-' ) ) );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'sanitize_text_field' )->alias( static fn( $s ) => trim( strip_tags( (string) $s ) ) );

		$backup                     = $_SERVER;
		$_SERVER['REQUEST_METHOD']  = 'GET';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 Chrome/131.0 Safari/537.36';
		$labels                     = array(
			'indice-carga'  => array( '62' => '62', '64' => '64', '72' => '72' ),
			'uso'           => array( 'custom' => 'Custom' ),
			'rodado'        => array( '17' => '17', '18' => '18' ),
			'product_brand' => array( 'metzeler' => 'Metzeler' ),
		);

		try {
			// Untracked facet (indice-carga) writes nothing.
			FilterPopularity::reset();
			$deep = FilterState::from_query( array( 'filter_indice-carga' => '62,64,72', 'filter_rodado' => '18', 'filter_uso' => 'custom' ) );
			FilterPopularity::record( $deep, $labels, static fn(): bool => true );
			$this->assertSame( array(), $GLOBALS['motored_fake_cache']['motored'] ?? array() );

			// Shallow tracked state skipped when sampler returns false.
			FilterPopularity::reset();
			$shallow = FilterState::from_query( array( 'filter_rodado' => '17', 'product_brand' => 'metzeler' ) );
			FilterPopularity::record( $shallow, $labels, static fn(): bool => false );
			$this->assertSame( array(), $GLOBALS['motored_fake_cache']['motored'] ?? array() );

			// Shallow tracked state increments when sampler returns true and batch scores() reads it back.
			FilterPopularity::reset();
			FilterPopularity::record( $shallow, $labels, static fn(): bool => true );
			$scores = FilterPopularity::scores( array( 'rodado:17', 'product_brand:metzeler', 'rodado:18' ) );
			$this->assertSame( 1, $scores['rodado:17'] );
			$this->assertSame( 1, $scores['product_brand:metzeler'] );
			$this->assertSame( 0, $scores['rodado:18'] );
		} finally {
			$_SERVER = $backup;
			FilterPopularity::reset();
		}
	}
}
