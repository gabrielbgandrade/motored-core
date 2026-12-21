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
}
