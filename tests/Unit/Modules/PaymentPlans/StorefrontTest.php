<?php
namespace Motored\Core\Tests\Unit\Modules\PaymentPlans;

use Brain\Monkey\Functions;
use Motored\Core\Modules\PaymentPlans\Config;
use Motored\Core\Modules\PaymentPlans\GatewayCheck;
use Motored\Core\Modules\PaymentPlans\PaymentPlansModule;
use Motored\Core\Modules\PaymentPlans\PlanDialog;
use Motored\Core\Modules\PaymentPlans\Plans;
use Motored\Core\Modules\PaymentPlans\Presenter;
use Motored\Core\Modules\PaymentPlans\ProductView;
use Motored\Core\Modules\PaymentPlans\Storefront;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

final class StorefrontTest extends TestCase {

	private int $enqueued = 0;

	protected function setUp(): void {
		parent::setUp();
		PlanDialog::reset();
		if ( ! defined( 'MOTORED_CORE_URL' ) ) {
			define( 'MOTORED_CORE_URL', 'https://example.test/wp-content/plugins/motored-core/' );
			define( 'MOTORED_CORE_VERSION', '0.0.0' );
		}
		$this->fake_storage();
		Options::register_defaults( 'payment_plans', Config::defaults() );
		$this->options['motored_payment_plans'] = array( 'enabled' => 'yes' );
		Functions\when( 'wp_strip_all_tags' )->alias( static fn( $s ) => strip_tags( (string) $s ) );
		Functions\when( 'wc_price' )->alias( static fn( $p ) => '<span>$&nbsp;' . number_format( (float) $p, 2, ',', '.' ) . '</span>' );
		Functions\when( 'wc_get_price_decimals' )->justReturn( 2 );
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( '_n' )->alias( static fn( $s, $p, $n ) => 1 === $n ? $s : $p );
		$this->enqueued = 0;
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'wp_enqueue_style' )->justReturn( true );
		Functions\when( 'sanitize_hex_color' )->justReturn( '' );
		Functions\when( 'wp_enqueue_script' )->alias(
			function () {
				++$this->enqueued;
				return true;
			}
		);
	}

	private function money( string $text ): string {
		return str_replace( "\xc2\xa0", ' ', $text );
	}

	public function test_view_uses_the_list_plan_for_the_line_and_all_active_plans_for_the_rows(): void {
		$view = ProductView::build( new Plans( Plans::defaults() ), 60000.0 );
		$this->assertNotNull( $view );
		$this->assertSame( 'in 6 cuotas sin interés of $ 10.000,00', $this->money( $view['l'] ), 'list price / 6' );
		$this->assertCount( 5, $view['r'] );
	}

	public function test_discounts_show_total_and_percent_but_surcharges_never_show_the_percent(): void {
		$rows = array_column( ProductView::build( new Plans( Plans::defaults() ), 60000.0 )['r'], null, 0 );

		$cash = $rows['Transferencia, dinero en cuenta o efectivo'];
		$this->assertStringContainsString( '54.000,00', $cash[1] );
		$this->assertSame( '10% OFF', $cash[2] );
		$this->assertSame( array( 'cash', '', '' ), array_slice( $cash, 3 ) );

		// Discounts are passed separately so the dialog can show them before the installment in red (contract 2.2).
		$c3 = $rows['3 cuotas sin interés'];
		$this->assertStringContainsString( '19.000,00', $this->money( $c3[1] ) );
		$this->assertStringContainsString( '57.000,00', $c3[2] );
		$this->assertSame( '5% OFF', $c3[6] );
		$this->assertSame( array( 'free', '3 installments', 'Interest-free', '5% OFF' ), array_slice( $c3, 3 ) );

		$this->assertSame( 'free', $rows['6 cuotas sin interés'][3] );

		foreach ( array( '9 cuotas fijas', '12 cuotas fijas' ) as $name ) {
			$flat = implode( ' ', array_slice( $rows[ $name ], 0, 3 ) );
			$this->assertStringNotContainsString( '%', $flat );
			$this->assertStringNotContainsString( 'OFF', $flat );
			$this->assertSame( 'fixed', $rows[ $name ][3] );
			$this->assertSame( 'Fixed installments', $rows[ $name ][5] );
		}
		$this->assertStringContainsString( '7.333,33', $this->money( $rows['9 cuotas fijas'][1] ) );
		$this->assertStringContainsString( '66.000,00', $rows['9 cuotas fijas'][2] );
	}

	public function test_no_view_without_price_or_plans(): void {
		$this->assertNull( ProductView::build( new Plans( Plans::defaults() ), 0 ) );
		$this->assertNull( ProductView::build( new Plans( Plans::defaults() ), '' ) );
		$this->assertNull( ProductView::build( new Plans( array() ), 100 ) );
	}

	private function product( bool $in_stock, $price, string $type = 'simple' ): \WC_Product {
		$product = \Mockery::mock( 'WC_Product' );
		$product->shouldReceive( 'is_type' )->andReturnUsing(
			static fn( $t ) => is_array( $t ) ? in_array( $type, $t, true ) : $type === $t
		);
		$product->shouldReceive( 'is_in_stock' )->andReturn( $in_stock );
		$product->shouldReceive( 'get_price' )->andReturn( $price );
		Functions\when( 'wc_get_price_to_display' )->justReturn( (float) $price );
		return $product;
	}

	public function test_simple_product_renders_line_link_and_data_attribute(): void {
		$html = ( new Storefront() )->html_for( $this->product( true, '60000' ), false );
		$this->assertStringContainsString( 'class="motored-plans"', $html );
		$this->assertStringContainsString( 'motored-plans-link', $html );
		$this->assertStringContainsString( 'data-motored-plans=', $html );
		$this->assertStringNotContainsString( 'data-mv', $html );
		$this->assertStringContainsString( 'See all payment methods', $html );
		$loop_html = ( new Storefront() )->html_for( $this->product( true, '60000' ), true );
		$this->assertStringContainsString( 'class="motored-plans motored-plans--loop"', $loop_html );
		$this->assertStringContainsString( 'motored-plans-line', $loop_html );
		$this->assertStringNotContainsString( 'motored-plans-link', $loop_html, 'compact loop cards omit the payment methods button' );
		$this->assertNotFalse( has_action( 'wp_footer' ), 'dialog is scheduled for the footer' );
	}

	public function test_nothing_for_out_of_stock_no_price_or_disabled_module(): void {
		$store = new Storefront();
		$this->assertSame( '', $store->html_for( $this->product( false, '60000' ), false ) );
		$this->assertSame( '', $store->html_for( $this->product( true, '' ), false ) );
		$this->assertSame( '', $store->html_for( $this->product( true, '0' ), false ) );
		$this->assertSame( '', $store->html_for( null, false ) );
		$this->assertFalse( has_action( 'wp_footer' ), 'no link, no dialog' );

		$this->options['motored_payment_plans'] = array( 'enabled' => 'no' );
		Options::reset();
		Options::register_defaults( 'payment_plans', Config::defaults() );
		$this->assertSame( '', $store->html_for( $this->product( true, '60000' ), false ) );
	}

	public function test_variation_data_carries_the_formatted_plans(): void {
		$store = new Storefront();
		$data  = $store->filter_variation( array( 'is_in_stock' => true, 'display_price' => 12000.0 ), null, null );
		$this->assertArrayHasKey( 'motored_plans', $data );
		$this->assertArrayHasKey( 'l', $data['motored_plans'] );
		$this->assertCount( 5, $data['motored_plans']['r'] );

		$out = $store->filter_variation( array( 'is_in_stock' => false, 'display_price' => 12000.0 ), null, null );
		$this->assertArrayNotHasKey( 'motored_plans', $out );
	}

	public function test_dialog_is_requested_once(): void {
		PlanDialog::request();
		PlanDialog::request();
		$this->assertSame( 1, $this->enqueued );
	}

	public function test_dialog_markup_uses_contract_classes_without_inline_styles(): void {
		ob_start();
		PlanDialog::print_dialog();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'class="motored-plans-dialog"', $html );
		$this->assertStringContainsString( 'class="motored-plans-dialog__x"', $html, 'corner close (contract 1.15)' );
		$this->assertStringNotContainsString( 'style=', $html );
	}

	public function test_gateway_warnings(): void {
		Functions\when( '__' )->returnArg();
		$none = GatewayCheck::warnings( array( 'discount' => 0.0, 'commission' => 0.0, 'installments' => 12 ), 12 );
		$this->assertSame( array(), $none );
		$this->assertSame( array(), GatewayCheck::warnings( array( 'discount' => null, 'commission' => null, 'installments' => null ), 12 ) );
		$this->assertCount( 3, GatewayCheck::warnings( array( 'discount' => 5.0, 'commission' => 2.5, 'installments' => 6 ), 12 ) );
		$this->assertCount( 1, GatewayCheck::warnings( array( 'discount' => 0.0, 'commission' => 0.0, 'installments' => 6 ), 12 ) );
	}

	public function test_module_contexts_and_registration_without_option_reads(): void {
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'add_shortcode' )->justReturn( null );
		$_SERVER['REQUEST_URI'] = '/producto/x/';
		Options::reset();
		Functions\expect( 'get_option' )->never();

		$module = new PaymentPlansModule();
		$this->assertSame( 'payment_plans', $module->id() );
		$this->assertTrue( $module->should_load( new Context() ) );
		$module->register();

		$this->assertNotFalse( has_action( 'woocommerce_single_product_summary' ) );
		$this->assertNotFalse( has_action( 'woocommerce_after_shop_loop_item_title' ) );
		$this->assertNotFalse( has_filter( 'woocommerce_available_variation' ) );
		$this->assertNotFalse( has_action( 'woocommerce_review_order_before_payment' ) );
		$this->assertNotFalse( has_action( 'woocommerce_cart_calculate_fees' ) );
		$this->assertNotFalse( has_action( 'woocommerce_checkout_create_order' ) );
		$this->assertNull( \Motored\Core\Admin\SectionRegistry::get( 'payment_plans' ) );
		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_line_and_pdp_mark_rounded_installments_approximate_and_keep_exact_clean(): void {
		$plans = new Plans( Plans::defaults() );
		$exact = ProductView::build( $plans, 60000.0 );
		$this->assertNotNull( $exact );
		$this->assertArrayNotHasKey( 'x', $exact );
		$this->assertSame( 'in 6 cuotas sin interés of $ 10.000,00', $this->money( $exact['l'] ) );
		$this->assertStringNotContainsString( 'approx.', $exact['l'] );

		$approx = ProductView::build( $plans, 132200.0 );
		$this->assertNotNull( $approx );
		$this->assertTrue( $approx['x'] ?? false );
		$this->assertSame( 'in 6 cuotas sin interés of $ 22.033,33', $this->money( $approx['l'] ) );
		$this->assertStringNotContainsString( 'approx.', $approx['l'] );

		$pdp = $this->money( ( new Storefront() )->html_for( $this->product( true, '132200' ), false ) );
		$this->assertStringContainsString( 'in 6 cuotas sin interés of <strong class="motored-plans-line__amount">$ 22.033,33</strong>', $pdp );
		$this->assertDoesNotMatchRegularExpression( '/<span class="motored-plans-line">[^<]*approx\./', $pdp );

		$pdp_exact = $this->money( ( new Storefront() )->html_for( $this->product( true, '60000' ), false ) );
		$this->assertStringContainsString( 'in 6 cuotas sin interés of <strong class="motored-plans-line__amount">$ 10.000,00</strong>', $pdp_exact );

		$loop = $this->money( ( new Storefront() )->html_for( $this->product( true, '132200' ), true ) );
		$this->assertStringContainsString( 'in 6 cuotas sin interés of <strong class="motored-plans-line__amount">$ 22.033,33</strong>', $loop );
		$this->assertStringNotContainsString( 'approx.', $loop );
	}

	/**
	 * Builds a mocked WC environment for Storefront::render_cart() tests.
	 *
	 * @param array<string,mixed> $args Cart and session state.
	 */
	private function render_cart_with( array $args ): string {
		$cart = \Mockery::mock( 'WC_Cart' );
		$cart->shouldReceive( 'get_cart_contents_total' )->andReturn( (float) ( $args['base'] ?? 132200.0 ) );
		$cart->shouldReceive( 'get_cart_contents_tax' )->andReturn( 0.0 );
		$cart->shouldReceive( 'get_shipping_total' )->andReturn( (float) ( $args['shipping'] ?? 0.0 ) );
		$cart->shouldReceive( 'get_shipping_tax' )->andReturn( 0.0 );
		$cart->shouldReceive( 'get_fee_total' )->andReturn( (float) ( $args['fee_total'] ?? 0.0 ) );
		$cart->shouldReceive( 'get_fee_tax' )->andReturn( 0.0 );
		$cart->shouldReceive( 'get_total' )->with( 'edit' )->andReturn( (float) ( $args['total'] ?? 132200.0 ) );
		$cart->shouldReceive( 'needs_shipping' )->andReturn( (bool) ( $args['needs_shipping'] ?? true ) );
		$cart->shouldReceive( 'get_fees' )->andReturn( $args['fees'] ?? array() );

		$session_data = array(
			'chosen_shipping_methods' => $args['methods'] ?? array(),
			'chosen_payment_method'   => $args['gateway'] ?? '',
			'motored_payment_choice'  => $args['gateway'] ?? '',
			'motored_plan'            => $args['plan'] ?? '',
		);
		$session = \Mockery::mock( 'WC_Session' );
		$session->shouldReceive( 'get' )->andReturnUsing( static fn( $k ) => $session_data[ $k ] ?? null );

		$customer = \Mockery::mock( 'WC_Customer' );
		$customer->shouldReceive( 'get_shipping_postcode' )->andReturn( (string) ( $args['postcode'] ?? '' ) );

		$gw_available = $args['mp_available'] ?? true;
		$gw_list      = $gw_available ? array( 'woo-mercado-pago-basic' => (object) array( 'chosen' => true ) ) : array();
		$gateways     = new class( $gw_list ) {
			/** @var array<string,object> */
			private array $list;
			/** @param array<string,object> $list */
			public function __construct( array $list ) {
				$this->list = $list;
			}
			/** @return array<string,object> */
			public function get_available_payment_gateways(): array {
				return $this->list;
			}
		};

		$wc = new class( $cart, $session, $customer, $gateways ) {
			/** @var object */
			public $cart;
			/** @var object */
			public $session;
			/** @var object */
			public $customer;
			/** @var object */
			private $gateways;
			public function __construct( object $cart, object $session, object $customer, object $gateways ) {
				$this->cart     = $cart;
				$this->session  = $session;
				$this->customer = $customer;
				$this->gateways = $gateways;
			}
			public function payment_gateways(): object {
				return $this->gateways;
			}
		};

		Functions\when( 'WC' )->justReturn( $wc );
		Functions\when( 'apply_filters' )->returnArg( 2 );

		ob_start();
		( new Storefront() )->render_cart();
		return $this->money( (string) ob_get_clean() );
	}

	public function test_cart_payment_plans_clarity_across_shipping_states(): void {
		// 1. Flex $7.900, CP 1900, SKU 4218700 ($132.200) -> total $140.100, transfer with shipping $126.880.
		$flex = $this->render_cart_with(
			array(
				'base'     => 132200.0,
				'shipping' => 7900.0,
				'total'    => 140100.0,
				'postcode' => '1900',
				'methods'  => array( 'flat_rate:7' ),
			)
		);
		$this->assertDoesNotMatchRegularExpression( '/<span class="motored-plans-line">[^<]*approx\./', $flex );
		$this->assertStringContainsString( 'on products', $flex );
		$this->assertStringContainsString( 'on products with transfer or account money', $flex );
		$this->assertStringContainsString( 'Total with shipping: $ 126.880,00', $flex );

		// 2. Existing cash fee already applied in session: must NOT double-subtract discount.
		$cash_plan  = ( new Plans( Plans::defaults() ) )->cash_plan();
		$with_fee   = $this->render_cart_with(
			array(
				'base'      => 132200.0,
				'shipping'  => 7900.0,
				'fee_total' => -13220.0,
				'total'     => 126880.0,
				'postcode'  => '1900',
				'methods'   => array( 'flat_rate:7' ),
				'gateway'   => 'woo-mercado-pago-basic',
				'plan'      => 'cash',
				'fees'      => array(
					(object) array(
						'name'   => null !== $cash_plan ? Presenter::fee_label( $cash_plan ) : '',
						'amount' => -13220.0,
					),
				),
			)
		);
		$this->assertStringContainsString( 'Total with shipping: $ 126.880,00', $with_fee );

		// 3. Store pickup ($0): neutral pickup message.
		$pickup = $this->render_cart_with(
			array(
				'base'     => 132200.0,
				'shipping' => 0.0,
				'total'    => 132200.0,
				'postcode' => '1900',
				'methods'  => array( 'local_pickup:6' ),
			)
		);
		$this->assertStringContainsString( 'No shipping cost (store pickup)', $pickup );

		// 4. Free delivery (2 units = $264.400, shipping $0).
		$free = $this->render_cart_with(
			array(
				'base'     => 264400.0,
				'shipping' => 0.0,
				'total'    => 264400.0,
				'postcode' => '1900',
				'methods'  => array( 'flat_rate:7' ),
			)
		);
		$this->assertStringContainsString( 'Includes free shipping', $free );

		// 5. No postcode yet: clearly states shipping is not included yet.
		$no_cp = $this->render_cart_with(
			array(
				'base'     => 132200.0,
				'shipping' => 0.0,
				'total'    => 132200.0,
				'postcode' => '',
				'methods'  => array(),
			)
		);
		$this->assertStringContainsString( 'Shipping not included yet', $no_cp );

		// 6. Checkout Pro unavailable (fail-closed): falls back instead of promising $126.880.
		$no_mp = $this->render_cart_with(
			array(
				'base'         => 132200.0,
				'shipping'     => 7900.0,
				'total'        => 140100.0,
				'postcode'     => '1900',
				'methods'      => array( 'flat_rate:7' ),
				'mp_available' => false,
			)
		);
		$this->assertStringContainsString( 'Shipping not included yet', $no_mp );
		$this->assertStringNotContainsString( '126.880', $no_mp );
	}
}
