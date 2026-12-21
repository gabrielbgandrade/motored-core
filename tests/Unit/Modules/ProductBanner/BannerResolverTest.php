<?php
namespace Motored\Core\Tests\Unit\Modules\ProductBanner;

use Motored\Core\Modules\ProductBanner\BannerResolver;
use Motored\Core\Modules\ProductBanner\Config;
use Motored\Core\Tests\Unit\TestCase;

final class BannerResolverTest extends TestCase {

	private const NOW = 1_800_000_000;

	private function own( string $mode, int $image = 0, int $until = 0 ): array {
		return array( 'mode' => $mode, 'image_id' => $image, 'link' => '', 'until' => $until, 'countdown' => true );
	}

	private function general( bool $enabled, int $image = 10, int $until = 0 ): array {
		return array( 'enabled' => $enabled, 'image_id' => $image, 'link' => '/ofertas/', 'until' => $until, 'countdown' => true );
	}

	public function test_none_hides_even_the_general_banner(): void {
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_NONE ), $this->general( true ), self::NOW ) );
	}

	public function test_own_banner_wins_over_the_general_one(): void {
		$banner = BannerResolver::resolve( $this->own( Config::MODE_OWN, 22 ), $this->general( true ), self::NOW );
		$this->assertSame( 22, $banner['image_id'] );
		$this->assertFalse( $banner['countdown'], 'No countdown without an end date.' );
	}

	public function test_own_mode_without_image_falls_back_to_the_general_banner(): void {
		$banner = BannerResolver::resolve( $this->own( Config::MODE_OWN ), $this->general( true ), self::NOW );
		$this->assertSame( 10, $banner['image_id'] );
		$this->assertSame( '/ofertas/', $banner['link'] );
	}

	public function test_general_banner_needs_to_be_enabled_and_have_an_image(): void {
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ), $this->general( false ), self::NOW ) );
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ), $this->general( true, 0 ), self::NOW ) );
	}

	public function test_expired_banners_are_hidden_and_live_ones_keep_the_countdown(): void {
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ), $this->general( true, 10, self::NOW - 1 ), self::NOW ) );
		$banner = BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ), $this->general( true, 10, self::NOW + 90061 ), self::NOW );
		$this->assertTrue( $banner['countdown'] );
		$this->assertSame( array( 'd' => 1, 'h' => 1, 'm' => 1, 's' => 1 ), BannerResolver::remaining( $banner['until'], self::NOW ) );
	}

	public function test_a_design_alone_is_enough_and_wins_over_the_image(): void {
		$own = $this->own( Config::MODE_OWN ) + array( 'design_id' => 77 );
		$banner = BannerResolver::resolve( $own, $this->general( true ), self::NOW );
		$this->assertSame( 77, $banner['design_id'], 'Own design without image is the product banner.' );

		$both = array( 'design_id' => 77 ) + $this->own( Config::MODE_OWN, 22 );
		$this->assertSame( 77, BannerResolver::resolve( $both, $this->general( true ), self::NOW )['design_id'] );

		$general = $this->general( true, 0 ) + array( 'design_id' => 88 );
		$banner  = BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ), $general, self::NOW );
		$this->assertSame( 88, $banner['design_id'], 'General design without image is the general banner.' );
	}

	public function test_a_design_follows_the_same_rules_as_the_image(): void {
		// "None" and the general switch still apply, and an expired design is hidden.
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_NONE ) + array( 'design_id' => 77 ), $this->general( true ), self::NOW ) );
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ), $this->general( false, 0 ) + array( 'design_id' => 88 ), self::NOW ) );
		$this->assertNull( BannerResolver::resolve( $this->own( Config::MODE_OWN, 0, self::NOW - 1 ) + array( 'design_id' => 77 ), $this->general( false ), self::NOW ) );
		// The product's design is ignored outside "own": the general image banner shows.
		$banner = BannerResolver::resolve( $this->own( Config::MODE_DEFAULT ) + array( 'design_id' => 77 ), $this->general( true ), self::NOW );
		$this->assertSame( 0, $banner['design_id'] );
		$this->assertSame( 10, $banner['image_id'] );
	}

	public function test_end_date_typed_in_the_builder_sidebar(): void {
		\Brain\Monkey\Functions\when( 'wp_timezone' )->alias( fn() => new \DateTimeZone( 'America/Argentina/Buenos_Aires' ) );
		$at = static fn( string $local ): int => ( new \DateTimeImmutable( $local, new \DateTimeZone( 'America/Argentina/Buenos_Aires' ) ) )->getTimestamp();

		// The date input format and what a person types (day first), with or without leading zeros.
		$this->assertSame( $at( '2026-12-31 23:59' ), Config::timestamp( '2026-12-31T23:59' ) );
		$this->assertSame( $at( '2026-12-31 23:59' ), Config::timestamp( '31/12/2026 23:59' ) );
		$this->assertSame( $at( '2026-12-01 09:05' ), Config::timestamp( ' 1/12/2026   09:05 ' ) );
		// A date alone ends at 23:59 of that day.
		$this->assertSame( $at( '2026-12-31 23:59' ), Config::timestamp( '31/12/2026' ) );
		$this->assertSame( $at( '2026-12-31 23:59' ), Config::timestamp( '2026-12-31' ) );
		// Nonsense or impossible dates mean "no end date", never a wrong one.
		$this->assertSame( 0, Config::timestamp( '' ) );
		$this->assertSame( 0, Config::timestamp( 'mañana' ) );
		$this->assertSame( 0, Config::timestamp( '31/02/2026' ) );
		$this->assertSame( 0, Config::timestamp( '2026-12-31 23:59 hs' ) );
	}

	public function test_mode_falls_back_to_default(): void {
		$this->assertSame( Config::MODE_DEFAULT, Config::mode( 'weird' ) );
		$this->assertSame( Config::MODE_OWN, Config::mode( 'own' ) );
	}
}
