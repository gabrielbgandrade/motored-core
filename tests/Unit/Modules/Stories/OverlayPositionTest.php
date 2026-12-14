<?php
namespace Motored\Core\Tests\Unit\Modules\Stories;

use Motored\Core\Modules\Stories\OverlayPosition;
use Motored\Core\Modules\Stories\StoryRepository;
use Motored\Core\Tests\Unit\TestCase;

final class OverlayPositionTest extends TestCase {

	public function test_known_positions_are_kept_and_anything_else_is_bottom(): void {
		$this->assertSame( OverlayPosition::Top, OverlayPosition::from_input( 'top' ) );
		$this->assertSame( OverlayPosition::Center, OverlayPosition::from_input( 'center' ) );
		$this->assertSame( OverlayPosition::Bottom, OverlayPosition::from_input( 'TOP' ) );
		$this->assertSame( OverlayPosition::Bottom, OverlayPosition::from_input( '' ) );
		$this->assertSame( 'center', StoryRepository::sanitize_pos( 'center' ) );
		$this->assertSame( 'bottom', StoryRepository::sanitize_pos( 'left' ) );
	}
}
