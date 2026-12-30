<?php
namespace Motored\Core\Tests\Unit\Modules\Shipping;

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Motored\Core\Modules\Shipping\Arrival;
use Motored\Core\Modules\Shipping\CartRates;
use Motored\Core\Modules\Shipping\Config;
use Motored\Core\Modules\Shipping\FreeShippingProgress;
use Motored\Core\Modules\Shipping\Location;
use Motored\Core\Modules\Shipping\Postcode;
use Motored\Core\Modules\Shipping\ProductWidget;
use Motored\Core\Modules\Shipping\Quote;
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
		$this->assertSame( -1.0, ZoneSummary::free_from( 'flat_rate', array( 'cost' => '0', 'class_cost_heavy' => '9500' ) ), 'shipping class cost makes flat rate paid' );
		$this->assertSame( 150000.0, ZoneSummary::free_from( 'flat_rate', array( 'cost' => '', 'no_class_cost' => '5000', Config::FIELD_FREE_FROM => '150000' ) ), 'no_class_cost respects free_from' );
	}

	public function test_quote_result_shows_one_list_for_the_product_plus_cart_and_falls_back_when_unresolved(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\stubTranslationFunctions();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_kses_post' )->returnArg();
		Functions\when( 'wc_price' )->alias( static fn( $p ) => '$ ' . number_format( (float) $p, 0, ',', '.' ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( '_n' )->alias( static fn( $s, $p, $n ) => 1 === $n ? $s : $p );

		$paid_flex = RateRules::option( 'flat_rate:7', 'flat_rate', 'Envío Flex', 7900.0, array( Config::FIELD_BENEFIT => 'Colocación sin cargo' ), 150000.0 );
		$free_flex = RateRules::option( 'flat_rate:7', 'flat_rate', 'Envío Flex', 0.0, array( Config::FIELD_BENEFIT => 'Colocación sin cargo' ), 0.0 );
		$pickup    = RateRules::option( 'local_pickup:6', 'local_pickup', 'Retiro en local', 0.0, array( Config::FIELD_BENEFIT => 'Colocación sin cargo' ), 0.0 );

		$quote = array(
			'postcode'    => '1900',
			'state'       => 'B',
			'state_label' => 'Buenos Aires',
			'zone'        => 'GBA',
			'amount'      => 132200.0,
			'options'     => array( $pickup, $paid_flex ),
			'free_from'   => 150000.0,
			'mode'        => 'cart',
			'qty'         => 1,
			'cart'        => array(
				'resolved'  => true,
				'amount'    => 132200.0,
				'options'   => array( $pickup, $paid_flex ),
				'free_from' => 150000.0,
				'cart_url'  => 'https://example.test/carrito/',
			),
			'projected'   => array(
				'qty'       => 1,
				'amount'    => 264400.0,
				'options'   => array( $free_flex, $pickup ),
				'free_from' => 0.0,
			),
		);

		$html = QuoteRenderer::result( $quote );
		$this->assertSame( 1, substr_count( $html, 'motored-ship__list' ), 'one single list of options' );
		$this->assertSame( 1, substr_count( $html, 'Envío Flex' ) );
		$this->assertSame( 1, substr_count( $html, 'Retiro en local' ) );
		$this->assertStringNotContainsString( 'motored-ship__section', $html );
		$this->assertStringNotContainsString( 'In your cart', $html );
		$this->assertStringNotContainsString( 'If you add', $html );
		$this->assertStringNotContainsString( '$ 7.900', $html, 'the cart-only rate is not repeated' );
		$this->assertStringContainsString( 'Estimate for this product plus your cart.', $html );
		$this->assertStringNotContainsString( 'checked', $html, 'no method is preselected' );
		$this->assertStringNotContainsString( 'motored-ship__perk', $html, 'zone benefit row is omitted from the product quote' );
		$this->assertStringNotContainsString( 'Colocación sin cargo', $html );

		$trigger = QuoteRenderer::trigger( $quote );
		$this->assertTrue( $trigger['free'], 'the button matches the shown list (product plus cart)' );
		$this->assertSame( 'Retiro en local', QuoteRenderer::pickup( $quote )['name'] ?? '' );
		$this->assertSame( 'Colocación sin cargo', QuoteRenderer::pickup( $quote )['benefit'] ?? '' );

		$summary = QuoteRenderer::summary( $quote );
		$this->assertSame( 'cart', $summary['mode'] );
		$this->assertFalse( $summary['free'], 'the event still reports the real cart' );

		$no_projection              = $quote;
		$no_projection['projected'] = null;
		$no_projection_html         = QuoteRenderer::result( $no_projection );
		$this->assertStringContainsString( 'Check your current shipping rate in the cart.', $no_projection_html );
		$this->assertStringNotContainsString( 'motored-ship__list', $no_projection_html );
		$this->assertSame( 'Check shipping in your cart', QuoteRenderer::trigger( $no_projection )['label'] );
		$this->assertNull( QuoteRenderer::pickup( $no_projection ) );

		$unresolved = $quote;
		$unresolved['options']          = array();
		$unresolved['cart']['resolved'] = false;
		$unresolved['cart']['options']  = array();
		$unresolved['projected']        = null;
		$unresolved_html                = QuoteRenderer::result( $unresolved );
		$this->assertStringContainsString( 'Check your current shipping rate in the cart.', $unresolved_html );
		$this->assertStringContainsString( 'https://example.test/carrito/', $unresolved_html );
		$this->assertSame( 'Check shipping in your cart', QuoteRenderer::trigger( $unresolved )['label'] );
		$this->assertFalse( QuoteRenderer::trigger( $unresolved )['free'] );

		$no_cart              = $quote;
		$no_cart['mode']      = 'projected';
		$no_cart['cart']      = null;
		$no_cart['options']   = array( $pickup, $paid_flex );
		$no_cart_html         = QuoteRenderer::result( $no_cart );
		$this->assertSame( 1, substr_count( $no_cart_html, 'motored-ship__list' ) );
		$this->assertStringContainsString( '$ 7.900', $no_cart_html );
		$this->assertStringContainsString( 'Estimate for this product. It is confirmed at checkout.', $no_cart_html );
	}

	public function test_quote_build_never_adds_current_product_to_existing_cart_for_real_rate(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options[ 'motored_' . Config::OPTION_KEY ] = array( 'enabled' => 'yes', 'hide_paid' => 'yes' );

		if ( ! class_exists( 'WC_Shipping_Rate' ) ) {
			eval( 'class WC_Shipping_Rate { public $id; public $label; public $cost; public function __construct($id,$label,$cost){$this->id=$id;$this->label=$label;$this->cost=$cost;} public function get_cost(){return $this->cost;} public function get_taxes(){return array();} public function get_label(){return $this->label;} public function get_id(){return $this->id;} public function get_method_id(){return explode(":",$this->id)[0];} public function get_instance_id(){return (int)(explode(":",$this->id)[1]??0);} }' ); // phpcs:ignore
		}
		if ( ! class_exists( 'WC_Shipping_Method' ) ) {
			eval( 'class WC_Shipping_Method { public $id; public $instance_settings = array(); public function __construct($id,$s,$t){$this->id=$id;$this->instance_settings=$s;$this->title=$t;} private $title; public function get_instance_id(){return 7;} public function get_title(){return $this->title;} public function get_rates_for_package($p){return array("flat_rate:7" => new WC_Shipping_Rate("flat_rate:7","Envío Flex",7900));} }' ); // phpcs:ignore
		}

		$flex = new \WC_Shipping_Method( 'flat_rate', array( Config::FIELD_FREE_FROM => '150000' ), 'Envío Flex' );
		$zone = \Mockery::mock( 'WC_Shipping_Zone' );
		$zone->shouldReceive( 'get_shipping_methods' )->andReturn( array( $flex ) );
		$zone->shouldReceive( 'get_zone_name' )->andReturn( 'GBA' );

		$zones = \Mockery::mock( 'alias:WC_Shipping_Zones' );
		$zones->shouldReceive( 'get_zone_matching_package' )->andReturn( $zone );

		$product = \Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'get_id' )->andReturn( 42 );

		$cart = \Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'is_empty' )->andReturn( false );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( true );
		$cart->shouldReceive( 'get_displayed_subtotal' )->andReturn( 132200.0 );
		$cart->shouldReceive( 'get_discount_total' )->andReturn( 0.0 );
		$cart->shouldReceive( 'get_discount_tax' )->andReturn( 0.0 );
		$cart->shouldReceive( 'display_prices_including_tax' )->andReturn( true );
		$cart->shouldReceive( 'get_shipping_packages' )->andReturn(
			array(
				array(
					'contents'        => array(),
					'contents_cost'   => 132200.0,
					'applied_coupons' => array(),
					'destination'     => array( 'country' => 'AR', 'state' => 'B', 'postcode' => '1900' ),
				),
			)
		);
		$cart->shouldReceive( 'get_coupons' )->andReturn( array() );

		$countries = \Mockery::mock();
		$countries->shouldReceive( 'get_states' )->andReturn( array( 'B' => 'Buenos Aires' ) );
		$wc = (object) array( 'cart' => $cart, 'countries' => $countries );

		Functions\when( 'WC' )->justReturn( $wc );
		Functions\when( 'wc_get_price_to_display' )->justReturn( 132200.0 );
		Functions\when( 'wc_get_price_excluding_tax' )->justReturn( 132200.0 );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 0 );
		Functions\when( 'wc_get_cart_url' )->justReturn( 'https://example.test/carrito/' );
		Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Functions\when( 'current_datetime' )->justReturn( new \DateTimeImmutable( '2026-12-28 10:00:00', new \DateTimeZone( 'America/Argentina/Buenos_Aires' ) ) );

		$quote = Quote::build( $product, 1, '1900', 'B' );
		$this->assertSame( 'cart', $quote['mode'] );
		$this->assertTrue( $quote['cart']['resolved'] );
		$this->assertSame( 7900.0, $quote['options'][0]['cost'], 'real cart with $132.200 must remain paid' );
		$this->assertFalse( $quote['options'][0]['free'] );
		$this->assertSame( 0.0, $quote['projected']['options'][0]['cost'], 'projected +1 ($264.400) qualifies for free shipping' );
		$this->assertTrue( $quote['projected']['options'][0]['free'] );
	}

	public function test_free_shipping_progress_rules_cover_all_threshold_and_safety_cases(): void {
		Functions\stubTranslationFunctions();
		Functions\when( 'wc_price' )->alias( static fn( $p ) => '$ ' . number_format( (float) $p, 0, ',', '.' ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( 'wc_get_price_decimal_separator' )->justReturn( ',' );

		// No postcode yet.
		$ask = FreeShippingProgress::evaluate( false, 0, false, null, array(), 0 );
		$this->assertSame( 'no_postcode', $ask['status'] );
		$this->assertSame( '0%', $ask['percent_label'] );

		// Reference case: $132.200 vs $150.000 Flex -> 88,13%, missing $17.800.
		$below = FreeShippingProgress::evaluate(
			true,
			1,
			false,
			null,
			array(
				array( 'id' => 'flat_rate:7', 'label' => 'Envío Flex', 'threshold' => 150000.0, 'eligible' => 132200.0, 'chosen' => true ),
			),
			0
		);
		$this->assertSame( 'progress', $below['status'] );
		$this->assertSame( 17800.0, $below['remaining'] );
		$this->assertSame( 88.13, $below['percent'] );
		$this->assertSame( '88,13%', $below['percent_label'] );
		$this->assertSame( 'Add $ 17.800 more to get free Flex shipping', $below['message'] );

		// Exactly at or above threshold when WooCommerce confirms free delivery -> achieved.
		$achieved = FreeShippingProgress::evaluate( true, 1, true, 'Envío Flex', array(), 0 );
		$this->assertSame( 'achieved', $achieved['status'] );
		$this->assertSame( 100.0, $achieved['percent'] );
		$this->assertSame( '100%', $achieved['percent_label'] );
		$this->assertSame( 'You already have free Flex shipping!', $achieved['message'] );

		// Fail-closed: eligible >= threshold yet WooCommerce did NOT confirm a free delivery rate -> hidden.
		$unconfirmed = FreeShippingProgress::evaluate(
			true,
			1,
			false,
			null,
			array(
				array( 'id' => 'flat_rate:7', 'label' => 'Envío Flex', 'threshold' => 150000.0, 'eligible' => 150000.0, 'chosen' => true ),
			),
			0
		);
		$this->assertSame( 'hidden', $unconfirmed['status'] );

		// Active chosen method is followed even when another method has a lower minimum.
		$follow_chosen = FreeShippingProgress::evaluate(
			true,
			1,
			false,
			null,
			array(
				array( 'id' => 'flat_rate:7', 'label' => 'Envío Flex', 'threshold' => 150000.0, 'eligible' => 132200.0, 'chosen' => false ),
				array( 'id' => 'flat_rate:9', 'label' => 'Envío Express', 'threshold' => 180000.0, 'eligible' => 132200.0, 'chosen' => true ),
			),
			0
		);
		$this->assertSame( 47800.0, $follow_chosen['remaining'] );
		$this->assertSame( 'Express', $follow_chosen['qualifier'] );

		// Multiple packages: hidden without full coverage, achieved when every package has free delivery.
		$multi_partial = FreeShippingProgress::evaluate(
			true,
			2,
			false,
			'Envío Flex',
			array(
				array( 'id' => 'flat_rate:7', 'label' => 'Envío Flex', 'threshold' => 150000.0, 'eligible' => 132200.0, 'chosen' => true ),
			),
			0
		);
		$this->assertSame( 'hidden', $multi_partial['status'] );

		$multi_all = FreeShippingProgress::evaluate( true, 2, true, 'Envío Flex', array(), 0 );
		$this->assertSame( 'achieved', $multi_all['status'] );

		// Excluded zone / no eligible minimum -> hidden.
		$this->assertSame( 'hidden', FreeShippingProgress::evaluate( true, 1, false, null, array(), 0 )['status'] );

		// Percent capped at 99.99 while remaining > 0.
		$almost = FreeShippingProgress::evaluate(
			true,
			1,
			false,
			null,
			array(
				array( 'id' => 'flat_rate:7', 'label' => 'Envío Flex', 'threshold' => 100000.0, 'eligible' => 99999.99, 'chosen' => true ),
			),
			2
		);
		$this->assertSame( 99.99, $almost['percent'] );
		$this->assertSame( 'progress', $almost['status'] );
	}

	public function test_free_shipping_progress_ignores_pickup_and_respects_coupons_and_ignore_discounts(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options[ 'motored_' . Config::OPTION_KEY ] = array( 'enabled' => 'yes' );
		Functions\stubTranslationFunctions();
		Functions\when( 'wc_price' )->alias( static fn( $p ) => '$ ' . number_format( (float) $p, 0, ',', '.' ) );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( 'wc_get_price_decimal_separator' )->justReturn( ',' );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 0 );

		$pickup_rate = new \WC_Shipping_Rate( 'local_pickup:6', 'Retiro en local', 0 );
		$flex_rate   = new \WC_Shipping_Rate( 'flat_rate:7', 'Envío Flex', 7900 );
		$packages    = array(
			array(
				'rates'       => array( 'local_pickup:6' => $pickup_rate, 'flat_rate:7' => $flex_rate ),
				'destination' => array( 'country' => 'AR', 'state' => 'B', 'postcode' => '1900' ),
			),
		);
		$shipping    = \Mockery::mock();
		$shipping->shouldReceive( 'get_packages' )->andReturnUsing( static function () use ( &$packages ): array {
			return $packages;
		} );

		$session = \Mockery::mock( 'WC_Session' );
		$session->shouldReceive( 'get' )->with( 'chosen_shipping_methods' )->andReturn( array( 'local_pickup:6' ) );

		$customer = \Mockery::mock( 'WC_Customer' );
		$customer->shouldReceive( 'get_shipping_postcode' )->andReturn( '1900' );

		$cart = \Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'is_empty' )->andReturn( false );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( true );
		$subtotal = 132200.0;
		$cart->shouldReceive( 'get_displayed_subtotal' )->andReturnUsing( static function () use ( &$subtotal ): float {
			return $subtotal;
		} );
		$cart->shouldReceive( 'get_discount_total' )->andReturn( 0.0 );
		$cart->shouldReceive( 'get_discount_tax' )->andReturn( 0.0 );
		$cart->shouldReceive( 'display_prices_including_tax' )->andReturn( true );
		$cart->shouldReceive( 'get_coupons' )->andReturn( array() );

		$zone_method = \Mockery::mock( 'WC_Shipping_Method' );
		$zone_method->id                = 'free_shipping';
		$zone_method->instance_settings = array( 'requires' => 'both', 'min_amount' => '100000' );
		$zone_method->shouldReceive( 'get_instance_id' )->andReturn( 9 );
		$zone_method->shouldReceive( 'get_title' )->andReturn( 'Envío gratis' );

		$zone = \Mockery::mock( 'WC_Shipping_Zone' );
		$zone->shouldReceive( 'get_shipping_methods' )->andReturn( array( $zone_method ) );

		$zones = \Mockery::mock( 'alias:WC_Shipping_Zones' );
		$zones->shouldReceive( 'get_zone_matching_package' )->andReturn( $zone );
		$zones->shouldReceive( 'get_shipping_method' )->andReturnUsing(
			static function ( int $id ) {
				if ( 7 === $id ) {
					return new \WC_Shipping_Method( 'flat_rate', array( Config::FIELD_FREE_FROM => '150000' ), 'Envío Flex' );
				}
				return null;
			}
		);

		$wc = \Mockery::mock();
		$wc->cart     = $cart;
		$wc->customer = $customer;
		$wc->session  = $session;
		$wc->shouldReceive( 'shipping' )->andReturn( $shipping );
		Functions\when( 'WC' )->justReturn( $wc );

		// Pickup is chosen and free, AND mandatory-coupon free_shipping (100k) has no coupon -> must NOT count pickup or coupon-gated method!
		$state = FreeShippingProgress::from_cart();
		$this->assertSame( 'progress', $state['status'] );
		$this->assertSame( 'Flex', $state['qualifier'] );
		$this->assertSame( 17800.0, $state['remaining'] );
		$this->assertSame( '88,13%', $state['percent_label'] );

		// A free Flex rate is available above its threshold, but the customer chose pickup. Do not say the selected
		// delivery is already free when the order total is calculated for local pickup.
		$subtotal                                       = 200000.0;
		$packages[0]['rates']['flat_rate:7']             = new \WC_Shipping_Rate( 'flat_rate:7', 'Envío Flex', 0 );
		$this->assertSame( 'hidden', FreeShippingProgress::from_cart()['status'] );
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

	public function test_location_footer_suppresses_floating_perk_on_cart(): void {
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$this->options[ 'motored_' . Config::OPTION_KEY ] = array(
			'enabled'   => 'yes',
			'perk'      => 'yes',
			'geolocate' => 'no',
			'help_url'  => '',
			'perk_url'  => 0,
		);
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();

		$is_cart = true;
		Functions\when( 'is_cart' )->alias( static function () use ( &$is_cart ) { return $is_cart; } );

		ob_start();
		Location::footer();
		$cart_footer = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'motored-ship-perk', $cart_footer, 'cart page must not render floating perk toast' );
		$this->assertStringContainsString( 'motored-ship-progress__live', $cart_footer );

		$is_cart = false;
		ob_start();
		Location::footer();
		$non_cart_footer = (string) ob_get_clean();
		$this->assertStringContainsString( 'motored-ship-perk', $non_cart_footer, 'non-cart pages keep floating perk toast' );
	}
}
