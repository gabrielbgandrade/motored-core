<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

use Brain\Monkey\Functions;
use DateTimeImmutable;
use DateTimeZone;
use Motored\Core\Admin\AdminAssets;
use Motored\Core\Modules\AdminExperience\Config;
use Motored\Core\Modules\AdminExperience\Dashboard;
use Motored\Core\Modules\AdminExperience\DashboardHistory;
use Motored\Core\Modules\AdminExperience\DashboardPeriod;
use Motored\Core\Modules\AdminExperience\DashboardView;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\PreserveGlobalState;

final class DashboardTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
	}

	public function test_legacy_switch_is_only_a_fallback_and_never_activates_sales(): void {
		$this->assertSame( 'original', Config::dashboard_type() );
		Options::update( Config::OPTION_KEY, array( 'enabled' => 'yes', 'simplify_dashboard' => 'yes' ) );
		$this->assertSame( 'simplified', Config::dashboard_type() );
		foreach ( array( 'original', 'simplified', 'invalid', array( 'motored' ) ) as $type ) {
			Options::update( Config::OPTION_KEY, array( 'dashboard_type' => $type ) );
			$this->assertSame( 'simplified' === $type ? 'simplified' : 'original', Config::dashboard_type() );
			$this->assertFalse( Dashboard::active() );
		}
	}

	public function test_only_explicit_authorized_site_dashboard_registers_ui_and_assets(): void {
		$authorized = false;
		$screen     = (object) array( 'id' => 'dashboard' );
		Functions\when( 'current_user_can' )->alias( static function ( $cap ) use ( &$authorized ) {
			return $authorized && 'manage_woocommerce' === $cap;
		} );
		Functions\when( 'get_current_screen' )->justReturn( $screen );
		Functions\when( 'remove_meta_box' )->justReturn( null );
		Functions\expect( 'rest_do_request' )->never();
		Functions\expect( 'wc_get_orders' )->never();
		$css = array( AdminAssets::class, 'enqueue_shared' );
		$ui  = array( DashboardView::class, 'render' );
		Options::update( Config::OPTION_KEY, array( 'dashboard_type' => 'motored' ) );
		Dashboard::apply();
		$this->assertFalse( has_action( 'admin_enqueue_scripts', $css ) );
		Options::update( Config::OPTION_KEY, array( 'enabled' => 'yes' ) );
		Dashboard::apply();
		$this->assertFalse( has_action( 'all_admin_notices', $ui ) );
		$authorized = true;
		$screen->id = 'product';
		Dashboard::apply();
		$this->assertFalse( has_action( 'admin_enqueue_scripts', $css ) );
		$screen->id = 'dashboard';
		Dashboard::apply();
		$this->assertSame( 10, has_action( 'admin_enqueue_scripts', $css ) );
		$this->assertSame( 100, has_action( 'all_admin_notices', $ui ) );
		Options::delete( Config::OPTION_KEY );
		$this->assertFalse( Dashboard::active() );
		$this->assertSame( 'original', Config::dashboard_type() );
	}

	public static function periods(): iterable {
		yield array( 'today', '2024-03-01', '2024-03-01', '2024-02-29' );
		yield array( 'yesterday', '2024-02-29', '2024-02-29', '2024-02-28' );
		yield array( 'last7', '2024-02-24', '2024-03-01', '2024-02-17' );
		yield array( 'last30', '2024-02-01', '2024-03-01', '2024-01-02' );
		yield array( 'month', '2024-03-01', '2024-03-01', '2024-02-29' );
		yield array( 'previous', '2024-02-01', '2024-02-29', '2024-01-01' );
	}

	#[DataProvider( 'periods' )]
	public function test_store_calendar_boundaries_and_comparison( string $key, string $from, string $to, string $previous ): void {
		$period = DashboardPeriod::resolve( new DateTimeImmutable( '2024-03-01 09:00 America/Argentina/Buenos_Aires' ), $key );
		$this->assertSame( $from . ' 00:00:00 -03:00', $period->start->format( 'Y-m-d H:i:s P' ) );
		$this->assertSame( $to . ' 23:59:59 -03:00', $period->end->format( 'Y-m-d H:i:s P' ) );
		$this->assertSame( $previous, $period->comparison()->start->format( 'Y-m-d' ) );
		$this->assertEquals( $period->start->modify( '-1 second' ), $period->comparison()->end );
	}

	public function test_custom_range_rejects_rollover_future_reversal_and_excessive_spans(): void {
		$now = new DateTimeImmutable( '2024-04-01', new DateTimeZone( 'America/New_York' ) );
		foreach ( array(
			array( '2024-02-30', '2024-03-01' ),
			array( '2024-01-01', '2024-03-31' ),
			array( '2024-04-01', '2024-04-02' ),
			array( '2024-03-02', '2024-03-01' ),
			array( '', '' ),
		) as [ $from, $to ] ) {
			$this->assertNull( DashboardPeriod::resolve( $now, 'custom', $from, $to ) );
		}
		$period = DashboardPeriod::resolve( $now, 'custom', '2024-01-01', '2024-03-30' );
		$this->assertSame( '-05:00', $period->start->format( 'P' ) );
		$this->assertSame( '-04:00', $period->end->format( 'P' ) );
		$this->assertSame( '2023-10-03', $period->comparison()->start->format( 'Y-m-d' ) );
	}

	public function test_net_ticket_and_comparison_are_defined_only_when_meaningful(): void {
		$this->assertNull( DashboardHistory::average( -15, 0 ) );
		$this->assertSame( 32.5, DashboardHistory::average( 65, 2 ) );
		$this->assertNull( DashboardHistory::change( null, 100 ) );
		$this->assertNull( DashboardHistory::change( 5, 0 ) );
		$this->assertNull( DashboardHistory::change( 5, -10 ) );
		$this->assertSame( -100.0, DashboardHistory::change( 0, 40 ) );
		$this->assertSame( 25.0, DashboardHistory::change( 50, 40 ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_money_uses_woocommerce_currency_precision_and_separators(): void {
		Functions\expect( 'wc_price' )->once()->with( 1234.567 )->andReturn( '<bdi>1.234,567&nbsp;&euro;</bdi>' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		$this->assertSame( "1.234,567\u{00a0}€", DashboardHistory::money( 1234.567 ) );
	}
}
