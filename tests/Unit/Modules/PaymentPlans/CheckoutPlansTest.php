<?php
namespace Motored\Core\Tests\Unit\Modules\PaymentPlans;

use Brain\Monkey\Functions;
use Motored\Core\Integration\WooCommerce\CheckoutPaymentChoice;
use Motored\Core\Modules\PaymentPlans\CheckoutPlans;
use Motored\Core\Modules\PaymentPlans\Plans;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class CheckoutPlansTest extends TestCase {

	/** @var array<string,mixed> */
	private array $session = array();

	/** @var list<array<string,mixed>> */
	private array $fees = array();

	protected function setUp(): void {
		parent::setUp();
		$this->session = array();
		$this->fees    = array();
		$this->fake_storage();
		Options::register_defaults( 'payment_plans', \Motored\Core\Modules\PaymentPlans\Config::defaults() );
		$this->options['motored_payment_plans'] = array( 'enabled' => 'yes' );

		$session = \Mockery::mock( 'WC_Session' );
		$session->shouldReceive( 'get' )->andReturnUsing( fn( $key ) => $this->session[ $key ] ?? null );
		$session->shouldReceive( 'set' )->andReturnUsing(
			function ( $key, $value ) {
				$this->session[ $key ] = $value;
			}
		);
		$this->wc = (object) array( 'session' => $session, 'cart' => null );
		Functions\when( 'WC' )->justReturn( $this->wc );
		Functions\when( 'sanitize_key' )->alias( static fn( $k ) => strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $k ) ) );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( 'wc_price' )->alias( static fn( $p ) => '$ ' . number_format( (float) $p, 2, ',', '.' ) );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
		Functions\when( 'wc_format_decimal' )->alias( static fn( $n, $dp = 2 ) => number_format( (float) $n, (int) $dp, '.', '' ) );
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( '_n' )->alias( static fn( $s, $p, $n ) => 1 === $n ? $s : $p );
	}

	/** @var object */
	private $wc;

	private function cart( float $contents, float $tax = 0.0, float $shipping = 0.0 ): \WC_Cart {
		$fees = \Mockery::mock( 'WC_Cart_Fees' );
		$fees->shouldReceive( 'add_fee' )->andReturnUsing(
			function ( $args ) {
				$this->fees[] = $args;
				return (object) $args;
			}
		);
		$cart = \Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'needs_payment' )->andReturn( true );
		$cart->shouldReceive( 'get_cart_contents_total' )->andReturn( $contents );
		$cart->shouldReceive( 'get_cart_contents_tax' )->andReturn( $tax );
		$cart->shouldReceive( 'get_shipping_total' )->andReturn( $shipping );
		$cart->shouldReceive( 'get_cart' )->andReturn( array() );
		$cart->shouldReceive( 'fees_api' )->andReturn( $fees );
		$this->wc->cart = $cart;
		return $cart;
	}

	public function test_update_order_review_stores_a_valid_plan_for_mercado_pago(): void {
		( new CheckoutPlans() )->on_update_order_review( 'payment_method=woo-mercado-pago-basic&motored_plan=c9&billing_email=a%40b.com' );
		$this->assertSame( 'c9', $this->session['motored_plan'] );
	}

	public function test_update_order_review_clears_unknown_or_inactive_plan(): void {
		$checkout = new CheckoutPlans();
		$checkout->on_update_order_review( 'payment_method=woo-mercado-pago-basic&motored_plan=hack' );
		$this->assertNull( $this->session['motored_plan'] );

		$raw              = Plans::defaults();
		$raw[3]['active'] = 'no'; // c9.
		$this->options['motored_payment_plans']['plans'] = $raw;
		Options::reset();
		Options::register_defaults( 'payment_plans', \Motored\Core\Modules\PaymentPlans\Config::defaults() );
		$checkout->on_update_order_review( 'payment_method=woo-mercado-pago-basic&motored_plan=c9' );
		$this->assertNull( $this->session['motored_plan'] );
	}

	public function test_update_order_review_clears_the_plan_for_other_gateways(): void {
		$this->session['motored_plan'] = 'c3';
		( new CheckoutPlans() )->on_update_order_review( 'payment_method=bacs&motored_plan=c3' );
		$this->assertNull( $this->session['motored_plan'] );
	}

	public function test_disabled_module_does_not_touch_the_session(): void {
		$this->options['motored_payment_plans'] = array( 'enabled' => 'no' );
		( new CheckoutPlans() )->on_update_order_review( 'payment_method=woo-mercado-pago-basic&motored_plan=c9' );
		$this->assertArrayNotHasKey( 'motored_plan', $this->session );
	}

	public function test_posted_data_requires_a_submitted_plan_even_when_the_session_has_one(): void {
		$checkout = new CheckoutPlans();
		$data     = array( 'payment_method' => 'woo-mercado-pago-basic' );

		$_POST['motored_plan'] = 'c3';
		$this->assertSame( $data, $checkout->on_posted_data( $data ) );
		$this->assertSame( 'c3', $this->session['motored_plan'] );

		unset( $_POST['motored_plan'] );
		$this->session['motored_plan'] = 'c12';
		$checkout->on_posted_data( $data );
		$this->assertNull( $this->session['motored_plan'] );

		$checkout->on_posted_data( array( 'payment_method' => 'cod' ) );
		$this->assertNull( $this->session['motored_plan'] );
	}

	#[DataProvider( 'fee_cases' )]
	public function test_fee_per_plan( string $plan, float $amount, string $label ): void {
		$cart                              = $this->cart( 1000.0, 210.0 ); // Base 1210.00 (taxes included, no shipping).
		$this->session['motored_plan']     = $plan;
		$this->session['chosen_payment_method'] = 'woo-mercado-pago-basic';
		$this->session['motored_payment_choice'] = 'woo-mercado-pago-basic';

		( new CheckoutPlans() )->add_fee( $cart );

		$this->assertCount( 1, $this->fees );
		$this->assertEqualsWithDelta( $amount, $this->fees[0]['amount'], 0.001 );
		$this->assertFalse( $this->fees[0]['taxable'] );
		$this->assertSame( $label, $this->fees[0]['name'] );
	}

	/**
	 * @return array<string,array{string,float,string}>
	 */
	public static function fee_cases(): array {
		return array(
			'cash discount'   => array( 'cash', -121.0, 'Cash / transfer discount' ),
			'3 installments'  => array( 'c3', -60.5, 'Discount for paying in 3 installments' ),
			'9 surcharge'     => array( 'c9', 121.0, 'Financing in 9 installments' ),
			'12 surcharge'    => array( 'c12', 242.0, 'Financing in 12 installments' ),
		);
	}

	public function test_no_fee_for_list_plan_other_gateway_empty_session_or_disabled(): void {
		$cart = $this->cart( 1000.0 );
		$checkout = new CheckoutPlans();

		$this->session = array( 'motored_plan' => 'c6', 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic' );
		$checkout->add_fee( $cart );
		$this->assertSame( array(), $this->fees, '0% plan adds nothing' );

		$this->session = array( 'motored_plan' => 'c3', 'chosen_payment_method' => 'bacs', 'motored_payment_choice' => 'bacs' );
		$checkout->add_fee( $cart );
		$this->assertSame( array(), $this->fees, 'other gateway' );

		$this->session = array( 'motored_plan' => 'cash', 'chosen_payment_method' => 'woo-mercado-pago-basic' );
		$checkout->add_fee( $cart );
		$this->assertSame( array(), $this->fees, 'an automatic gateway cannot apply a plan' );

		$this->session = array( 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic' );
		$checkout->add_fee( $cart );
		$this->assertSame( array(), $this->fees, 'no plan in session' );

		$this->session = array( 'motored_plan' => 'c3', 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic' );
		$this->options['motored_payment_plans'] = array( 'enabled' => 'no' );
		Options::reset();
		Options::register_defaults( 'payment_plans', \Motored\Core\Modules\PaymentPlans\Config::defaults() );
		$checkout->add_fee( $cart );
		$this->assertSame( array(), $this->fees, 'module disabled' );
	}

	public function test_stale_session_plan_is_revalidated_at_fee_time(): void {
		$cart     = $this->cart( 1000.0 );
		$checkout = new CheckoutPlans();
		// Make the fallback a discounted card plan to catch accidental default fees.
		$raw              = Plans::defaults();
		$raw[2]['active'] = 'no';
		$this->options['motored_payment_plans']['plans'] = $raw;
		Options::reset();
		Options::register_defaults( 'payment_plans', \Motored\Core\Modules\PaymentPlans\Config::defaults() );
		$this->session = array(
			'chosen_payment_method'  => 'woo-mercado-pago-custom',
			'motored_payment_choice' => 'woo-mercado-pago-custom',
		);
		foreach ( array( 'deleted', 'c6', 'cash' ) as $invalid ) {
			$this->session['motored_plan'] = $invalid;
			$this->assertNull( $checkout->current_quote( $cart ) );
			$checkout->add_fee( $cart );
			$this->assertSame( array(), $this->fees );
		}
	}

	public function test_save_order_writes_meta_through_crud(): void {
		$this->cart( 1000.0, 210.0 );
		$this->session = array( 'motored_plan' => 'c9', 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic' );
		$meta          = array();
		$order         = \Mockery::mock( 'WC_Order' );
		$order->shouldReceive( 'update_meta_data' )->andReturnUsing(
			function ( $key, $value ) use ( &$meta ) {
				$meta[ $key ] = $value;
			}
		);
		$order->shouldNotReceive( 'delete_meta_data' );

		( new CheckoutPlans() )->save_order( $order );

		$this->assertSame(
			array(
				'_motored_plan_id'               => 'c9',
				'_motored_plan_type'             => 'card',
				'_motored_plan_excl_credit'      => '1',
				'_motored_plan_max_installments' => '9',
				'_motored_plan_pct'              => '10',
				'_motored_plan_base'             => '1210.00',
				'_motored_plan_fee'              => '121.00',
			),
			$meta
		);
	}

	public function test_save_order_clears_stale_meta_without_a_plan(): void {
		$this->cart( 1000.0 );
		$this->session = array( 'chosen_payment_method' => 'bacs', 'motored_payment_choice' => 'bacs' );
		$deleted       = array();
		$order         = \Mockery::mock( 'WC_Order' );
		$order->shouldNotReceive( 'update_meta_data' );
		$order->shouldReceive( 'delete_meta_data' )->andReturnUsing(
			function ( $key ) use ( &$deleted ) {
				$deleted[] = $key;
			}
		);
		( new CheckoutPlans() )->save_order( $order );
		$this->assertCount( 7, $deleted );
	}

	public function test_selector_lists_active_plans_and_hides_for_other_gateways(): void {
		$this->cart( 1000.0 );
		$checkout = new CheckoutPlans();

		$this->session = array( 'chosen_payment_method' => 'bacs', 'motored_payment_choice' => 'bacs' );
		$this->assertSame( '<div class="motored-plan-selector update_totals_on_change"></div>', $checkout->selector_html() );

		$this->session = array( 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic', 'motored_plan' => 'c9' );
		$html          = $checkout->selector_html();
		$this->assertSame( 5, substr_count( $html, 'type="radio"' ) );
		$this->assertMatchesRegularExpression( '/value="c9" checked/', $html );
		$this->assertStringContainsString( '<span class="motored-plan-option__badge">10% OFF</span>', $html, 'cash plan shows its percentage' );
		$this->assertMatchesRegularExpression( '/motored-plan-option[^"]*is-selected[^"]*"><label[^>]*><input[^>]*value="c9" checked/', $html );
		$this->assertStringNotContainsString( '10%', substr( $html, (int) strpos( $html, 'value="c9"' ) ), 'surcharges never show a percentage' );
		$this->assertStringNotContainsString( '20%', $html );
	}

	public function test_only_an_empty_cart_forgets_the_explicit_choice(): void {
		$cart = $this->cart( 1000.0 );
		$cart->shouldReceive( 'is_empty' )->twice()->andReturn( false, true );
		$this->session = array(
			'chosen_payment_method'  => 'woo-mercado-pago-basic',
			'motored_payment_choice' => 'woo-mercado-pago-basic',
			'motored_plan'           => 'cash',
		);
		$choice = new CheckoutPaymentChoice();
		$choice->clear_if_empty();
		$this->assertSame( 'cash', $this->session['motored_plan'] );
		$choice->clear_if_empty();
		$this->assertNull( $this->session['motored_plan'] );
		$this->assertNull( $this->session['motored_payment_choice'] );
		$this->assertSame( '', $this->session['chosen_payment_method'] );
	}

	public function test_preview_has_no_default_and_missing_plan_blocks_both_gateways(): void {
		$this->cart( 1000.0 );
		$this->options['woocommerce_woo-mercado-pago-basic_settings']  = array( 'enabled' => 'yes' );
		$this->options['woocommerce_woo-mercado-pago-custom_settings'] = array( 'enabled' => 'yes' );
		$checkout = new CheckoutPlans();
		$html = $checkout->selector_html();
		$this->assertStringNotContainsString( ' checked', $html );
		$this->assertStringContainsString( 'data-motored-plan-id=""', $html );
		$this->assertStringContainsString( 'value="c6" data-motored-preview-gateway="woo-mercado-pago-custom"', $html );
		$this->assertStringContainsString( 'value="cash" data-motored-preview-gateway="woo-mercado-pago-basic"', $html );
		$this->assertSame( 2, substr_count( $html, 'motored-plan-option--extra' ) );
		$this->assertStringContainsString( 'aria-expanded="false"', $html );
		foreach ( array( 'woo-mercado-pago-basic', 'woo-mercado-pago-custom' ) as $gateway ) {
			$errors = \Mockery::mock( \WP_Error::class );
			$errors->shouldReceive( 'add' )->once()->with( 'motored_plan_required', 'Choose your payment plan' );
			$checkout->validate_checkout( array( 'payment_method' => $gateway ), $errors );
		}
	}

	public function test_all_plans_keep_their_order_on_every_selection(): void {
		$this->cart( 1000.0 );
		$checkout = new CheckoutPlans();
		$ids = array( 'c6', 'c3', 'cash', 'c9', 'c12' );
		foreach ( $ids as $id ) {
			$this->session = array( 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic', 'motored_plan' => $id );
			$html = $checkout->selector_html();
			preg_match_all( '/value="([^"]+)"/', $html, $matches );
			$this->assertSame( $ids, $matches[1] );
			$this->assertStringContainsString( 'value="' . $id . '" checked', $html );
			$this->assertStringContainsString( 'has-extra', $html );
		}

		// Only 2 active plans (cash + c6): no mobile toggle needed.
		$raw = Plans::defaults();
		$raw[1]['active'] = 'no'; // c3
		$raw[3]['active'] = 'no'; // c9
		$raw[4]['active'] = 'no'; // c12
		$this->options['motored_payment_plans']['plans'] = $raw;
		Options::reset();
		Options::register_defaults( 'payment_plans', \Motored\Core\Modules\PaymentPlans\Config::defaults() );
		$minimal = $checkout->selector_html();
		$this->assertStringNotContainsString( 'has-extra', $minimal );
		$this->assertStringNotContainsString( 'motored-plan-selector__toggle', $minimal );
	}

	public function test_custom_gateway_clears_cash_and_renders_switch(): void {
		$this->cart( 1000.0, 210.0 );
		$this->options['woocommerce_woo-mercado-pago-basic_settings'] = array( 'enabled' => 'yes' );
		$checkout = new CheckoutPlans();

		// Switching away from Checkout Pro clears cash.
		$checkout->on_update_order_review( 'payment_method=woo-mercado-pago-custom&motored_plan=cash' );
		$this->assertNull( $this->session['motored_plan'] );

		// Valid card plan persists and applies fee.
		$checkout->on_update_order_review( 'payment_method=woo-mercado-pago-custom&motored_plan=c12' );
		$this->assertSame( 'c12', $this->session['motored_plan'] );
		$this->session['chosen_payment_method'] = 'woo-mercado-pago-custom';
		$this->session['motored_payment_choice'] = 'woo-mercado-pago-custom';
		$checkout->add_fee( $this->wc->cart );
		$this->assertCount( 1, $this->fees );
		$this->assertEqualsWithDelta( 242.0, $this->fees[0]['amount'], 0.001 );

		// Selector includes cash and card plans when Checkout Pro is available.
		$this->session['motored_plan'] = 'c6';
		$html = $checkout->selector_html();
		$this->assertSame( 5, substr_count( $html, 'type="radio"' ) );
		$this->assertStringContainsString( 'value="cash"', $html );
		$this->assertStringContainsString( 'data-motored-gateway="woo-mercado-pago-custom"', $html );
		$this->assertStringContainsString( 'data-motored-plan-max="6"', $html );
		$this->assertStringContainsString( 'data-motored-plan-type="card"', $html );
		$this->assertStringContainsString( 'data-plan-max="12"', $html );
		$this->assertStringContainsString( 'data-motored-preview-gateway="woo-mercado-pago-basic"', $html );
		preg_match_all( '/value="([^"]+)"/', $html, $matches );
		$this->assertSame( array( 'c6', 'c3', 'cash', 'c9', 'c12' ), $matches[1] );
		$this->assertStringContainsString( 'has-extra', $html );

		// Cash disappears when Checkout Pro is disabled.
		$this->options['woocommerce_woo-mercado-pago-basic_settings'] = array( 'enabled' => 'no' );
		$this->assertStringNotContainsString( 'value="cash"', $checkout->selector_html() );
	}

	public function test_validate_checkout_rejects_tampered_checkout_api_and_super_token_payloads(): void {
		$checkout = new CheckoutPlans();
		$make_err = static function (): array {
			$bucket        = new \stdClass();
			$bucket->codes = array();
			$err           = \Mockery::mock( \WP_Error::class );
			$err->shouldReceive( 'add' )->andReturnUsing(
				static function ( string $code ) use ( $bucket ): void {
					$bucket->codes[] = $code;
				}
			);
			return array( $err, $bucket );
		};

		$this->session['motored_plan'] = 'c3';
		[ $errors, $codes ]            = $make_err();
		$_POST['mercadopago_custom']   = array( 'checkout_type' => 'custom', 'installments' => '6', 'token' => 'tok_1' );
		$checkout->validate_checkout( array( 'payment_method' => 'woo-mercado-pago-custom' ), $errors );
		$this->assertSame( array( 'motored_plan_installments' ), $codes->codes );

		[ $errors_credit, $codes_credit ] = $make_err();
		$_POST['mercadopago_custom']      = array( 'checkout_type' => 'super_token', 'payment_type_id' => 'digital_currency', 'payment_method_id' => 'consumer_credits', 'installments' => '3' );
		$checkout->validate_checkout( array( 'payment_method' => 'woo-mercado-pago-basic' ), $errors_credit );
		$this->assertSame( array( 'motored_plan_credit' ), $codes_credit->codes );

		$this->session['motored_plan'] = 'cash';
		[ $errors_cash, $codes_cash ]  = $make_err();
		$_POST['mercadopago_custom']   = array( 'checkout_type' => 'super_token', 'payment_type_id' => 'credit_card', 'installments' => '1' );
		$checkout->validate_checkout( array( 'payment_method' => 'woo-mercado-pago-basic' ), $errors_cash );
		$this->assertSame( array( 'motored_plan_method' ), $codes_cash->codes );

		[ $errors_ok, $codes_ok ]      = $make_err();
		$this->session['motored_plan'] = 'c3';
		$_POST['mercadopago_custom']   = array( 'checkout_type' => 'custom', 'installments' => '3', 'token' => 'tok_1' );
		$checkout->validate_checkout( array( 'payment_method' => 'woo-mercado-pago-custom' ), $errors_ok );
		$this->assertSame( array(), $codes_ok->codes );

		unset( $_POST['mercadopago_custom'] );
	}

	public function test_installment_approximate_flags_rounded_amounts_and_products_labels(): void {
		Functions\when( 'wc_get_price_decimals' )->justReturn( 0 );
		$plans = new Plans( Plans::defaults() );
		$base  = 13220000; // $ 132.200 in cents.

		$q3  = \Motored\Core\Modules\PaymentPlans\PlanCalculator::quote( $plans->find_active( 'c3' ), $base );
		$q6  = \Motored\Core\Modules\PaymentPlans\PlanCalculator::quote( $plans->find_active( 'c6' ), $base );
		$q9  = \Motored\Core\Modules\PaymentPlans\PlanCalculator::quote( $plans->find_active( 'c9' ), $base );
		$q12 = \Motored\Core\Modules\PaymentPlans\PlanCalculator::quote( $plans->find_active( 'c12' ), $base );
		$qc  = \Motored\Core\Modules\PaymentPlans\PlanCalculator::quote( $plans->find_active( 'cash' ), $base );

		$this->assertTrue( $q3->is_installment_approximate( 0 ) );
		$this->assertTrue( $q6->is_installment_approximate( 0 ) );
		$this->assertTrue( $q9->is_installment_approximate( 0 ) );
		$this->assertFalse( $q12->is_installment_approximate( 0 ), '158640 / 12 = 13220 exact' );
		$this->assertFalse( $qc->is_installment_approximate( 0 ) );

		$opt_cash = \Motored\Core\Modules\PaymentPlans\Presenter::option( $qc );
		$this->assertSame( 'Products', $opt_cash['detail'] );
		$opt_3 = \Motored\Core\Modules\PaymentPlans\Presenter::option( $q3 );
		$this->assertStringContainsString( 'Products ·', $opt_3['detail'] );
		$this->assertStringContainsString( 'approx. payments', $opt_3['detail'] );
		$opt_6 = \Motored\Core\Modules\PaymentPlans\Presenter::option( $q6 );
		$this->assertStringContainsString( 'approx. payments', $opt_6['detail'] );
		$this->assertStringContainsString( '$ 132.200', $opt_6['main'] );
		$opt_12 = \Motored\Core\Modules\PaymentPlans\Presenter::option( $q12 );
		$this->assertStringNotContainsString( 'approx.', $opt_12['detail'] );
		$this->assertStringContainsString( '$ 158.640', $opt_12['main'] );
	}

	public function test_selector_shows_mercado_pago_cash_note_and_shipping_scope_note(): void {
		$this->cart( 132200.0, 0.0, 7900.0 );
		$this->session = array( 'chosen_payment_method' => 'woo-mercado-pago-basic', 'motored_payment_choice' => 'woo-mercado-pago-basic', 'motored_plan' => 'cash' );
		$html          = ( new CheckoutPlans() )->selector_html();
		$this->assertStringContainsString( 'motored-plan-selector__note', $html );
		$this->assertStringContainsString( 'You will continue on Mercado Pago to pay by transfer, account money or cash (10% OFF on products).', $html );
		$this->assertStringContainsString( 'motored-plan-selector__scope', $html );
	}

	public function test_total_html_uses_woocommerce_total_and_distinguishes_shipping_vs_pickup(): void {
		$cart = $this->cart( 132200.0, 0.0, 7900.0 );
		$cart->shouldReceive( 'get_total' )->andReturn( '$ 140.100' );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( true );

		$customer = \Mockery::mock( 'WC_Customer' );
		$customer->shouldReceive( 'get_shipping_postcode' )->andReturn( '1900' );
		$this->wc->customer = $customer;
		$this->session      = array(
			'chosen_payment_method'   => 'woo-mercado-pago-custom', 'motored_payment_choice' => 'woo-mercado-pago-custom',
			'motored_plan'            => 'c6',
			'chosen_shipping_methods' => array( 'flat_rate:7' ),
		);
		Functions\when( 'wp_kses_post' )->returnArg();

		$delivery_html = ( new CheckoutPlans() )->total_html();
		$this->assertStringContainsString( 'Total with shipping', $delivery_html );
		$this->assertStringContainsString( '$ 140.100', $delivery_html );
		$this->assertStringContainsString( '6 cuotas sin interés', $delivery_html );

		$this->session['chosen_shipping_methods'] = array( 'local_pickup:6' );
		$pickup_html                              = ( new CheckoutPlans() )->total_html();
		$this->assertStringContainsString( 'Total (store pickup)', $pickup_html );
	}

	public function test_total_html_prompts_for_payment_choice_when_unselected_and_estimates_when_delivery_pending(): void {
		$cart = $this->cart( 264400.0, 0.0, 0.0 );
		$cart->shouldReceive( 'get_total' )->andReturn( '$ 264.400' );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( true );

		$customer = \Mockery::mock( 'WC_Customer' );
		$customer->shouldReceive( 'get_shipping_postcode' )->andReturn( '' );
		$this->wc->customer = $customer;
		Functions\when( 'wp_kses_post' )->returnArg();

		// No explicit payment choice: discreet prompt, never shows a final total or suggests 6x is selected.
		$this->session = array();
		$pending_html  = ( new CheckoutPlans() )->total_html();
		$this->assertStringContainsString( 'motored-checkout-total--pending', $pending_html );
		$this->assertStringContainsString( 'Choose how you want to pay to confirm the total.', $pending_html );
		$this->assertStringNotContainsString( '$ 264.400', $pending_html );
		$this->assertStringNotContainsString( '6 cuotas', $pending_html );

		// Payment chosen, but delivery still pending (no postcode): shows Estimated total, not final total.
		$this->session = array(
			'chosen_payment_method'  => 'woo-mercado-pago-basic',
			'motored_payment_choice' => 'woo-mercado-pago-basic',
			'motored_plan'           => 'cash',
		);
		$est_html      = ( new CheckoutPlans() )->total_html();
		$this->assertStringContainsString( 'Estimated total', $est_html );
		$this->assertStringNotContainsString( 'Total with shipping', $est_html );
	}

	public function test_cart_summary_html_shows_real_plans_without_choice_and_suppresses_when_already_chosen(): void {
		$cart = $this->cart( 264400.0, 0.0, 5000.0 );
		$cart->shouldReceive( 'is_empty' )->andReturn( false );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( true );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 0 );
		Functions\when( 'wc_price' )->alias( static fn( $p ) => '$ ' . number_format( (float) $p, 0, ',', '.' ) );

		// When no Mercado Pago gateway is available, renders nothing.
		$this->session = array();
		$this->assertSame( '', ( new CheckoutPlans() )->cart_summary_html( $cart ) );

		// Enable Mercado Pago Checkout Pro: shows best interest-free installment plan (approx. when rounded) and transfer discount over products.
		$this->options['woocommerce_woo-mercado-pago-basic_settings'] = array( 'enabled' => 'yes' );
		$html = ( new CheckoutPlans() )->cart_summary_html( $cart );
		$this->assertStringContainsString( 'motored-cart-plans', $html );
		$this->assertStringContainsString( 'Up to 6 interest-free payments of approx. $ 44.067', $html );
		$this->assertStringContainsString( '$ 237.960 by bank transfer · 10% OFF', $html );
		$this->assertStringContainsString( 'On products (shipping is added to the total).', $html );
		$this->assertFalse( CheckoutPlans::is_payment_defined( $cart ) );

		// With explicit cash plan already active: never duplicates the applied discount line.
		$this->session = array(
			'chosen_payment_method'  => 'woo-mercado-pago-basic',
			'motored_payment_choice' => 'woo-mercado-pago-basic',
			'motored_plan'           => 'cash',
		);
		$this->assertSame( '', ( new CheckoutPlans() )->cart_summary_html( $cart ) );
		$this->assertTrue( CheckoutPlans::is_payment_defined( $cart ) );
	}
}
