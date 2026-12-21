<?php
/**
 * Tests for the riding style tag → Uso attribute mapping.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\CatalogFilters;

use Motored\Core\Modules\CatalogFilters\TagRedirect;
use Motored\Core\Tests\Unit\TestCase;

/**
 * TagRedirect::usage_for_tag().
 */
final class TagRedirectTest extends TestCase {

	/**
	 * Same name (case, spaces) maps; other tags keep their page.
	 */
	public function test_maps_tag_name_to_usage_slug(): void {
		$names = array(
			'Trail / Adventure' => 'trail',
			'Street / Urbano'   => 'calle',
			'Touring'           => 'touring',
		);
		$this->assertSame( 'trail', TagRedirect::usage_for_tag( 'Trail / Adventure', $names ) );
		$this->assertSame( 'calle', TagRedirect::usage_for_tag( '  street /  urbano ', $names ) );
		$this->assertSame( 'touring', TagRedirect::usage_for_tag( 'TOURING', $names ) );
		$this->assertSame( '', TagRedirect::usage_for_tag( 'Novedad', $names ) );
		$this->assertSame( '', TagRedirect::usage_for_tag( '', $names ) );
	}

	/**
	 * A subcategory path and a category list resolve to the category slug itself.
	 */
	public function test_category_slug_of_nested_paths(): void {
		\Brain\Monkey\Functions\when( 'sanitize_title' )->alias( static fn( $s ) => strtolower( trim( (string) preg_replace( '/[^a-z0-9\-]+/i', '-', (string) $s ), '-' ) ) );
		$this->assertSame( 'neumaticos', TagRedirect::category_slug( 'neumaticos' ) );
		$this->assertSame( 'calle', TagRedirect::category_slug( 'neumaticos/calle' ) );
		$this->assertSame( 'calle', TagRedirect::category_slug( '/neumaticos/calle/' ) );
		$this->assertSame( 'calle', TagRedirect::category_slug( 'neumaticos/calle,otra' ) );
		$this->assertSame( '', TagRedirect::category_slug( '' ) );
	}
}
