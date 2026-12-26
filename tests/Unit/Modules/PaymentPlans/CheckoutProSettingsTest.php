<?php
namespace Motored\Core\Tests\Unit\Modules\PaymentPlans;

use Brain\Monkey\Functions;
use Motored\Core\Integration\MercadoPago\CheckoutPro;
use Motored\Core\Modules\PaymentPlans\GatewayCheck;
use Motored\Core\Tests\Unit\TestCase;

final class CheckoutProSettingsTest extends TestCase {

	public function test_discount_and_commission_count_only_when_their_checkbox_is_on(): void {
		$this->fake_storage();
		$this->options['woocommerce_woo-mercado-pago-basic_settings'] = array(
			'gateway_discount'          => '5',
			'gateway_discount_checkbox' => 'yes',
			'commission'                => '3',
			'commission_checkbox'       => 'no',
			'installments'              => '6',
		);
		$this->assertSame(
			array( 'discount' => 5.0, 'commission' => 0.0, 'installments' => 6 ),
			CheckoutPro::settings()
		);
	}

	public function test_missing_settings_are_not_readable_and_zero_installments_means_twelve(): void {
		$this->fake_storage();
		$this->assertSame( array( 'discount' => 0.0, 'commission' => 0.0, 'installments' => null ), CheckoutPro::settings() );
		$this->options['woocommerce_woo-mercado-pago-basic_settings'] = array( 'installments' => '0' );
		$this->assertSame( 12, CheckoutPro::settings()['installments'] );
	}

	public function test_custom_settings_and_gateway_helpers(): void {
		$this->fake_storage();
		Functions\when( '__' )->returnArg();
		$this->assertTrue( CheckoutPro::supports_gateway( 'woo-mercado-pago-basic' ) );
		$this->assertTrue( CheckoutPro::supports_gateway( 'woo-mercado-pago-custom' ) );
		$this->assertFalse( CheckoutPro::supports_gateway( 'bacs' ) );
		$this->assertTrue( CheckoutPro::is_custom_gateway( 'woo-mercado-pago-custom' ) );
		$this->assertFalse( CheckoutPro::is_custom_gateway( 'woo-mercado-pago-basic' ) );

		$this->options['woocommerce_woo-mercado-pago-custom_settings'] = array(
			'enabled'                   => 'yes',
			'gateway_discount'          => '4',
			'gateway_discount_checkbox' => 'yes',
			'commission'                => '2',
			'commission_checkbox'       => 'yes',
			'wallet_button'             => 'no',
		);
		$custom = CheckoutPro::custom_settings();
		$this->assertSame(
			array( 'enabled' => true, 'discount' => 4.0, 'commission' => 2.0, 'wallet_button' => false ),
			$custom
		);

		$warnings = GatewayCheck::warnings( array( 'discount' => 0.0, 'commission' => 0.0, 'installments' => 12 ), 12, $custom );
		$this->assertCount( 2, $warnings );
		$this->assertStringContainsString( 'Checkout API', $warnings[0] );
		$this->assertStringContainsString( 'Checkout API', $warnings[1] );
	}
}
