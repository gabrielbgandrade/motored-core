<?php
/**
 * Tests for the sidebar order of facet options (contract 2.15).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Motored\Core\Modules\CatalogFilters\FilterRenderer;
use Motored\Core\Tests\Unit\TestCase;

/**
 * FilterRenderer::active_first().
 */
final class FilterRendererActiveFirstTest extends TestCase {

	/**
	 * Selected values move to the top; both parts keep their own order.
	 */
	public function test_active_values_first_in_stable_order(): void {
		$items = array(
			array( 'slug' => 'borilli', 'active' => false ),
			array( 'slug' => 'dunlop', 'active' => true ),
			array( 'slug' => 'capit', 'active' => false ),
			array( 'slug' => 'liqui-moly', 'active' => true ),
		);
		$this->assertSame(
			array( 'dunlop', 'liqui-moly', 'borilli', 'capit' ),
			array_column( FilterRenderer::active_first( $items ), 'slug' )
		);
	}

	/**
	 * Nothing selected (or an empty facet): the order is unchanged.
	 */
	public function test_no_active_values_keeps_order(): void {
		$items = array(
			array( 'slug' => 'a', 'active' => false ),
			array( 'slug' => 'b' ),
		);
		$this->assertSame( $items, FilterRenderer::active_first( $items ) );
		$this->assertSame( array(), FilterRenderer::active_first( array() ) );
	}
}
