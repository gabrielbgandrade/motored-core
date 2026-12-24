<?php
namespace Motored\Core\Tests\Unit\Modules\Shipping;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Motored\Core\Modules\Shipping\Arrival;
use Motored\Core\Modules\Shipping\CartRates;
use Motored\Core\Modules\Shipping\Config;
use Motored\Core\Modules\Shipping\Location;
use Motored\Core\Modules\Shipping\Postcode;
use Motored\Core\Modules\Shipping\ProductWidget;
use Motored\Core\Modules\Shipping\QuoteRenderer;
use Motored\Core\Modules\Shipping\RateRules;
use Motored\Core\Modules\Shipping\ShippingModule;
use Motored\Core\Modules\Shipping\ZoneSummary;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class ShippingRulesTest extends TestCase {

	public function test_postcode_accepts_four_digits_and_full_cpa(): void {
		$this->assertSame( array( 'valid' => true, 'postcode' => '1900', 'state' => 'B' ), Postcode::parse( '1900' ) );
		$this->assertSame( array( 'valid' => true, 'postcode' => '2000', 'state' => 'S' ), Postcode::parse( 's2000abc' ), 'CPA letter' );
		$this->assertSame( array( 'valid' => true, 'postcode' => '7600', 'state' => 'B' ), Postcode::parse( ' B 7600 ' ) );
		$this->assertSame( 'C', Postcode::parse( 'B1425ABC' )['state'], '1000-1499 is always CABA' );
	}

	public function test_province_is_inferred_from_the_four_digits(): void {
		$cases = array(
			1000 => 'C',
			1499 => 'C',
			1500 => 'B',
			1900 => 'B',
			2000 => 'S',
			2700 => 'B',
			3100 => 'E',
			4000 => 'T',
			5000 => 'X',
			5500 => 'M',
			6300 => 'L',
			7600 => 'B',
			8000 => 'B',
			8300 => 'Q',
			8324 => 'R',
			8400 => 'R',
			9000 => 'U',
			9400 => 'Z',
			9410 => 'V',
			3850 => '',
			9999 => '',
		);
		foreach ( $cases as $code => $state ) {
			$this->assertSame( $state, Postcode::province( $code ), (string) $code );
		}
	}

	public function test_postcode_rejects_garbage(): void {
		foreach ( array( '', '12', '0999', '12345', 'abcd', 'I1900ABC', 'B0000ABC', '19@00' ) as $raw ) {
			$this->assertFalse( Postcode::parse( $raw )['valid'], $raw );
		}
	}

	public function test_destination_reduces_a_cpa_and_keeps_a_chosen_state(): void {
		$this->assertSame( array( 'postcode' => '1900', 'state' => 'B' ), Postcode::for_destination( 'B1900ABC', '' ) );
		$this->assertSame( array( 'postcode' => '1425', 'state' => 'C' ), Postcode::for_destination( 'B1425ABC', '' ), '1000-1499 is always CABA' );
		$this->assertSame( array( 'postcode' => '1900', 'state' => 'B' ), Postcode::for_destination( 'b1900abc', 'B' ) );
		$this->assertSame( array( 'postcode' => '1425', 'state' => 'C' ), Postcode::for_destination( '1425', 'C' ), 'plain codes unchanged' );
		$this->assertSame( array( 'postcode' => '', 'state' => '' ), Postcode::for_destination( '', '' ) );
		$this->assertSame( array( 'postcode' => '5000', 'state' => 'X' ), Postcode::for_destination( '5000', '' ), 'province from a plain code' );
		$this->assertSame( array( 'postcode' => '5000', 'state' => 'S' ), Postcode::for_destination( '5000', 'S' ), 'a chosen province wins' );
	}

	public function test_money_reads_plain_and_argentine_formats(): void {
		$this->assertSame( 150000.0, RateRules::money( '150000' ) );
		$this->assertSame( 150000.0, RateRules::money( '150.000' ) );
		$this->assertSame( 1500.5, RateRules::money( '1.500,50' ) );
		$this->assertSame( 99.9, RateRules::money( '99,9' ) );
		$this->assertSame( 0.0, RateRules::money( '' ) );
		$this->assertSame( 0.0, RateRules::money( 'gratis' ) );
		$this->assertSame( 0.0, RateRules::money( '-5' ) );
		$this->assertSame( 12.0, RateRules::money( 12 ) );
	}

	public function test_free_from_makes_the_cost_zero_only_at_or_above_the_threshold(): void {
		$this->assertSame( 5000.0, RateRules::cost( 5000.0, 150000.0, 149999.99 ) );
		$this->assertSame( 0.0, RateRules::cost( 5000.0, 150000.0, 150000.0 ) );
		$this->assertSame( 5000.0, RateRules::cost( 5000.0, 0.0, 999999.0 ), 'no threshold = always charge' );
		$this->assertSame( 0.0, RateRules::cost( -3.0, 0.0, 0.0 ) );
		$this->assertSame( 150000.0, RateRules::free_from( array( Config::FIELD_FREE_FROM => '150000' ) ) );
	}

	public function test_native_free_shipping_requirements(): void {
		$this->assertSame( array( 'offered' => true, 'threshold' => 0.0 ), RateRules::free_shipping( array( 'requires' => '' ), 10.0 ) );
		$this->assertSame( array( 'offered' => false, 'threshold' => 150000.0 ), RateRules::free_shipping( array( 'requires' => 'min_amount', 'min_amount' => '150000' ), 100000.0 ) );
		$this->assertSame( array( 'offered' => true, 'threshold' => 150000.0 ), RateRules::free_shipping( array( 'requires' => 'either', 'min_amount' => '150000' ), 150000.0 ) );
		$this->assertTrue( RateRules::free_shipping( array( 'requires' => 'coupon' ), 0.0, true )['offered'] );
		$this->assertFalse( RateRules::free_shipping( array( 'requires' => 'both', 'min_amount' => '100' ), 99.0, true )['offered'] );
		$this->assertTrue( RateRules::free_shipping( array( 'requires' => 'both', 'min_amount' => '100' ), 100.0, true )['offered'] );
		$this->assertFalse( RateRules::free_shipping( array( 'requires' => 'coupon' ), 1e9 )['offered'] );
		$this->assertFalse( RateRules::free_shipping( array( 'requires' => 'both', 'min_amount' => '1' ), 1e9 )['offered'] );
	}

	public function test_option_shape_and_texts(): void {
		$settings = array(
			Config::FIELD_ETA     => "  Te llega\n mañana ",
			Config::FIELD_BENEFIT => 'Colocación sin costo',
		);
		$paid     = RateRules::option( 'flat_rate:2', 'flat_rate', 'Envío Flex', 5000.0, $settings, 150000.0 );
		$this->assertSame( 'Te llega mañana', $paid['eta'] );
		$this->assertSame( 'Colocación sin costo', $paid['benefit'] );
		$this->assertFalse( $paid['free'] );
		$this->assertFalse( $paid['pickup'] );
		$this->assertSame( 150000.0, $paid['free_from'] );

		$free = RateRules::option( 'flat_rate:2', 'flat_rate', 'Envío Flex', 0.0, $settings, 150000.0 );
		$this->assertTrue( $free['free'] );
		$this->assertSame( 0.0, $free['free_from'], 'no hint once it is free' );
		$this->assertTrue( RateRules::option( 'local_pickup:1', 'local_pickup', 'Retiro', 0.0, array(), 0.0 )['pickup'] );
	}

	public function test_paid_flat_rates_hide_only_when_a_delivery_is_free(): void {
		$rates = array(
			'local_pickup:1'  => array( 'method' => 'local_pickup', 'cost' => 0.0 ),
			'flat_rate:2'     => array( 'method' => 'flat_rate', 'cost' => 5000.0 ),
			'free_shipping:3' => array( 'method' => 'free_shipping', 'cost' => 0.0 ),
		);
		$this->assertSame( array( 'flat_rate:2' ), RateRules::paid_to_hide( $rates ) );

		unset( $rates['free_shipping:3'] );
		$this->assertSame( array(), RateRules::paid_to_hide( $rates ), 'free pickup alone hides nothing' );
	}

	public function test_sort_puts_free_first_and_pickup_after_deliveries_at_the_same_cost(): void {
		$pickup  = RateRules::option( 'local_pickup:1', 'local_pickup', 'Retiro', 0.0, array(), 0.0 );
		$flex    = RateRules::option( 'flat_rate:2', 'flat_rate', 'Flex', 0.0, array(), 0.0 );
		$correo  = RateRules::option( 'flat_rate:3', 'flat_rate', 'Correo', 9000.0, array(), 150000.0 );
		$express = RateRules::option( 'flat_rate:4', 'flat_rate', 'Moto', 7000.0, array(), 120000.0 );
		$sorted  = RateRules::sort( array( $correo, $pickup, $express, $flex ) );
		$this->assertSame( array( 'Flex', 'Retiro', 'Moto', 'Correo' ), array_column( $sorted, 'name' ) );
		$this->assertSame( 120000.0, RateRules::next_free_from( $sorted ) );
		$this->assertSame( 0.0, RateRules::next_free_from( array( $pickup ) ) );
	}

	public function test_arrival_counts_business_days_from_the_cut_off(): void {
		$tz  = new \DateTimeZone( 'America/Argentina/Buenos_Aires' );
		$day = static fn( string $when ) => new \DateTimeImmutable( $when, $tz );
		// Wednesday 2026-12-02.
		$this->assertSame( 0, Arrival::compute( $day( '2026-12-02 10:00' ), 0, 13 * 60 )['offset'], 'same day before the cut-off' );
		$this->assertSame( 1, Arrival::compute( $day( '2026-12-02 13:00' ), 0, 13 * 60 )['offset'], 'at the cut-off it moves to tomorrow' );
		$this->assertSame( 1, Arrival::compute( $day( '2026-12-02 10:00' ), 1, 13 * 60 )['offset'] );
		$this->assertSame( 2, Arrival::compute( $day( '2026-12-02 15:00' ), 1, 13 * 60 )['offset'] );
		$this->assertSame( 0, Arrival::compute( $day( '2026-12-02 22:00' ), 0, -1 )['offset'], 'no cut-off' );
		// Friday after the cut-off, next day delivery: Tuesday.
		$this->assertSame( 4, Arrival::compute( $day( '2026-12-04 14:00' ), 1, 13 * 60 )['offset'] );
		// Saturday: dispatch Monday.
		$this->assertSame( 2, Arrival::compute( $day( '2026-12-05 09:00' ), 0, 13 * 60 )['offset'] );
		$this->assertSame( 3, Arrival::compute( $day( '2026-12-05 09:00' ), 1, 13 * 60 )['offset'] );

		$before = Arrival::compute( $day( '2026-12-02 10:00' ), 1, 13 * 60 );
		$this->assertSame( $day( '2026-12-02 13:00' )->getTimestamp(), $before['expires'], 'changes at the cut-off' );
		$after = Arrival::compute( $day( '2026-12-02 14:00' ), 1, 13 * 60 );
		$this->assertSame( $day( '2026-12-03 00:00' )->getTimestamp(), $after['expires'], 'then at midnight' );
	}

	public function test_arrival_settings_parse(): void {
		$this->assertSame( 13 * 60, Arrival::cutoff( '13:00' ) );
		$this->assertSame( 13 * 60, Arrival::cutoff( '13' ) );
		$this->assertSame( 9 * 60 + 30, Arrival::cutoff( '9.30' ) );
		$this->assertSame( 13 * 60, Arrival::cutoff( '13hs' ) );
		$this->assertSame( -1, Arrival::cutoff( '' ) );
		$this->assertSame( -1, Arrival::cutoff( '25:00' ) );
		$this->assertSame( 1, Arrival::days( '1' ) );
		$this->assertSame( 0, Arrival::days( 0 ) );
		$this->assertSame( -1, Arrival::days( '' ) );
		$this->assertSame( -1, Arrival::days( 'mañana' ) );
	}

	public function test_arrival_note_shows_the_cut_off_only_while_it_applies(): void {
		Functions\stubTranslationFunctions();
		$tz  = new \DateTimeZone( 'America/Argentina/Buenos_Aires' );
		$set = array(
			Config::FIELD_DAYS   => '0',
			Config::FIELD_CUTOFF => '13:30',
		);
		$this->assertTrue( Arrival::compute( new \DateTimeImmutable( '2026-12-02 10:00', $tz ), 0, 13 * 60 )['open'] );
		$this->assertFalse( Arrival::compute( new \DateTimeImmutable( '2026-12-05 10:00', $tz ), 0, 13 * 60 )['open'], 'Saturday' );

		$before = Arrival::for_settings( $set, false, new \DateTimeImmutable( '2026-12-02 10:00', $tz ) );
		$this->assertNotNull( $before );
		$this->assertSame( 'Arrives today', $before['text'] );
		$this->assertSame( 'today', $before['when'] );
		$this->assertSame( 'Ordering before 13:30 h', $before['note'] );

		$set[ Config::FIELD_CUTOFF ] = '13';
		$this->assertSame( 'Ordering before 13 h', Arrival::for_settings( $set, true, new \DateTimeImmutable( '2026-12-02 10:00', $tz ) )['note'] ?? null );
		$after = Arrival::for_settings( $set, true, new \DateTimeImmutable( '2026-12-02 14:00', $tz ) );
		$this->assertNotNull( $after );
		$this->assertSame( 'Pick it up tomorrow', $after['text'] );
		$this->assertSame( '', $after['note'], 'no note once the cut-off passed' );
		$this->assertNull( Arrival::for_settings( array(), false, new \DateTimeImmutable( '2026-12-02 10:00', $tz ) ) );
	}

	public function test_product_form_never_promises_a_rate_before_a_quote(): void {
		Functions\stubTranslationFunctions();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		$html = QuoteRenderer::box( 123 );
		$this->assertStringContainsString( 'name="postcode"', $html );
		$this->assertStringContainsString( 'data-motored-ship-pickup hidden', $html );
		$this->assertStringNotContainsString( 'Free', $html );
		$this->assertStringContainsString( 'role="status"', $html );
	}

	public function test_button_text_names_the_best_option_and_the_pickup(): void {
		Functions\stubTranslationFunctions();
		$option = static fn( bool $pickup, bool $free, string $eta, string $when ) => array(
			'id'        => $pickup ? 'local_pickup:3' : 'flat_rate:2',
			'name'      => $pickup ? 'Retiro' : 'Flex',
			'cost'      => $free ? 0.0 : 5000.0,
			'free'      => $free,
			'pickup'    => $pickup,
			'eta'       => $eta,
			'when'      => $when,
			'note'      => '',
			'benefit'   => '',
			'free_from' => 0.0,
		);
		$quote  = array(
			'postcode'    => '1425',
			'state'       => 'C',
			'state_label' => 'Ciudad Autónoma de Buenos Aires',
			'zone'        => 'CABA',
			'amount'      => 200000.0,
			'options'     => array( $option( false, true, 'Arrives today', 'today' ), $option( true, true, 'Pick it up today', 'today' ) ),
			'free_from'   => 0.0,
		);
		$this->assertSame(
			array(
				'label' => 'Free shipping · Arrives today',
				'sub'   => 'CP 1425 · CABA',
				'when'  => 'today',
				'free'  => true,
			),
			QuoteRenderer::trigger( $quote )
		);

		$quote['options'] = array( $option( true, true, '', '' ) );
		$this->assertSame( 'Free pickup at our shop', QuoteRenderer::trigger( $quote )['label'] );
		$this->assertSame( 'CP 1425 · CABA', QuoteRenderer::trigger( $quote )['sub'] );

		$quote['options'] = array();
		$this->assertSame( 'No shipping to this postcode yet', QuoteRenderer::trigger( $quote )['label'] );
	}

	public function test_zone_free_from_per_method(): void {
		$this->assertSame( 0.0, ZoneSummary::free_from( 'free_shipping', array( 'requires' => '' ) ) );
		$this->assertSame( 150000.0, ZoneSummary::free_from( 'free_shipping', array( 'requires' => 'either', 'min_amount' => '150000' ) ) );
		$this->assertNull( ZoneSummary::free_from( 'free_shipping', array( 'requires' => 'coupon' ) ) );
		$this->assertSame( 0.0, ZoneSummary::free_from( 'free_shipping', array( 'requires' => 'min_amount', 'min_amount' => '0' ) ), 'a zero minimum is always reached' );
		$this->assertSame( 150000.0, ZoneSummary::free_from( 'flat_rate', array( 'cost' => '5000', Config::FIELD_FREE_FROM => '150.000' ) ) );
		$this->assertSame( -1.0, ZoneSummary::free_from( 'flat_rate', array( 'cost' => '5000' ) ), 'always paid' );
		$this->assertSame( 0.0, ZoneSummary::free_from( 'flat_rate', array( 'cost' => '0' ) ), 'free flat rate' );
	}

	public function test_cart_amount_subtracts_discounts_and_never_goes_negative(): void {
		$this->assertSame( 140000.0, RateRules::amount( 150000.0, 10000.0 ) );
		$this->assertSame( 0.0, RateRules::amount( 100.0, 500.0 ) );
	}

	public function test_cart_packages_normalize_argentine_cpa_only(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$packages = array(
			array( 'destination' => array( 'country' => 'AR', 'state' => '', 'postcode' => 'B1900ABC' ) ),
			array( 'destination' => array( 'country' => 'UY', 'state' => '', 'postcode' => 'B1900ABC' ) ),
		);
		$out = ( new CartRates() )->packages( $packages );
		$this->assertSame( array( 'country' => 'AR', 'state' => 'B', 'postcode' => '1900' ), $out[0]['destination'] );
		$this->assertSame( $packages[1]['destination'], $out[1]['destination'] );
		$this->assertSame( CartRates::RULES, $out[0]['motored_rules'], 'rules version in the package hash' );
		$this->assertSame( CartRates::RULES, $out[1]['motored_rules'] );

		Options::update( Config::OPTION_KEY, array( 'enabled' => 'no' ) );
		$this->assertSame( $packages, ( new CartRates() )->packages( $packages ), 'off = untouched' );
	}

	public function test_no_rates_until_the_customer_has_a_postcode(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$rates = array( 'local_pickup:1' => new \stdClass(), 'flat_rate:2' => new \stdClass() );
		// WooCommerce's default customer location: the shop's country and province, no postcode.
		foreach ( array( '', '  ' ) as $postcode ) {
			$package = array( 'destination' => array( 'country' => 'AR', 'state' => 'B', 'postcode' => $postcode ) );
			$this->assertSame( array(), ( new CartRates() )->rates( $rates, $package ), 'no postcode = no rates' );
		}
		$this->assertSame( array(), ( new CartRates() )->rates( $rates, array() ), 'no destination' );

		Options::update( Config::OPTION_KEY, array( 'enabled' => 'no' ) );
		$this->assertSame( $rates, ( new CartRates() )->rates( $rates, array( 'destination' => array( 'postcode' => '' ) ) ), 'off = untouched' );
	}

	public function test_without_postcode_the_rates_cell_asks_for_it(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'WC' )->justReturn( null );
		Functions\when( 'is_cart' )->justReturn( true );
		$html = ( new CartRates() )->notice( 'Enter your address to view shipping options.' );
		$this->assertStringContainsString( 'class="motored-ship-ask"', (string) $html );
		$this->assertStringContainsString( 'Enter your postcode', (string) $html );
		$this->assertStringNotContainsString( '<label', (string) $html, 'cart: the theme adds its trigger' );

		Functions\when( 'is_cart' )->justReturn( false );
		$html = ( new CartRates() )->notice( 'There are no shipping options available.' );
		$this->assertStringContainsString( '<label class="motored-ship-ask__field" for="billing_postcode">', (string) $html, 'checkout: focuses the form field' );

		Options::update( Config::OPTION_KEY, array( 'enabled' => 'no' ) );
		$this->assertSame( 'WooCommerce', ( new CartRates() )->notice( 'WooCommerce' ), 'off = untouched' );
	}

	public function test_module_loads_where_rates_are_calculated_and_registers_hooks_by_context(): void {
		$module = new ShippingModule();
		$this->assertSame( 'shipping', $module->id() );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		$this->assertFalse( $module->should_load( new Context() ), 'cron does not need it' );

		Functions\when( 'wp_doing_cron' )->justReturn( false );
		$this->assertTrue( $module->should_load( new Context() ) );

		Filters\expectAdded( 'woocommerce_cart_shipping_packages' )->once();
		Filters\expectAdded( 'woocommerce_package_rates' )->once();
		Filters\expectAdded( 'woocommerce_cart_shipping_method_full_label' )->once();
		Filters\expectAdded( 'woocommerce_shipping_may_be_available_html' )->once();
		Filters\expectAdded( 'woocommerce_cart_no_shipping_available_html' )->once();
		Actions\expectAdded( 'woocommerce_single_product_summary' )->once();
		Actions\expectAdded( 'woocommerce_after_shop_loop_item_title' )->once();
		Actions\expectAdded( 'motored_location_trigger' )->once();
		Actions\expectAdded( 'wc_ajax_motored_shipping_quote' )->never();
		Actions\expectAdded( 'wc_ajax_motored_shipping_zone' )->never();
		Functions\expect( 'add_shortcode' )->twice();
		$module->register();
	}

	public function test_shipping_tag_and_widget_skip_out_of_stock_products(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options[ 'motored_' . Config::OPTION_KEY ] = array(
			'enabled'        => 'yes',
			'loop_tags'      => 'yes',
			'product_widget' => 'yes',
		);

		$oos = \Mockery::mock( 'WC_Product' );
		$oos->shouldReceive( 'needs_shipping' )->andReturn( true );
		$oos->shouldReceive( 'is_in_stock' )->andReturn( false );
		$oos->shouldReceive( 'get_id' )->andReturn( 101 );

		$GLOBALS['product'] = $oos;
		Functions\when( 'shortcode_atts' )->alias( static fn( array $pairs, array $atts ) => array_merge( $pairs, $atts ) );
		Functions\when( 'absint' )->alias( static fn( $v ) => abs( (int) $v ) );
		Functions\when( 'wc_get_product' )->alias( static fn( $id ) => 101 === (int) $id ? $oos : null );
		Functions\when( 'wc_get_price_to_display' )->justReturn( 100000.0 );

		ob_start();
		( new Location() )->loop_tag();
		$loop_html = (string) ob_get_clean();
		$this->assertSame( '', $loop_html, 'out-of-stock card must not render shipping tag' );

		ob_start();
		( new ProductWidget() )->render();
		$widget_html = (string) ob_get_clean();
		$this->assertSame( '', $widget_html, 'out-of-stock product page must not render shipping widget' );
		$this->assertSame( '', ( new ProductWidget() )->shortcode( array( 'product' => 101 ) ), 'shortcode must skip out-of-stock product' );

		unset( $GLOBALS['product'] );
	}
}
