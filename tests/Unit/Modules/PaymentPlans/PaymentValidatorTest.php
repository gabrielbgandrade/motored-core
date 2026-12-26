<?php
namespace Motored\Core\Tests\Unit\Modules\PaymentPlans;

use Motored\Core\Modules\PaymentPlans\PaymentValidator;
use Motored\Core\Tests\Unit\TestCase;

final class PaymentValidatorTest extends TestCase {

	public function test_allows_valid_credit_and_debit_card_payments(): void {
		$credit = (object) array(
			'transaction_amount' => 12600.50,
			'payment_method_id'  => 'visa',
			'installments'       => 6,
			'token'              => 'tok_123',
		);
		$this->assertNull( PaymentValidator::validate( $credit, 6, 'card', 1260050 ) );
		$this->assertNull( PaymentValidator::validate( $credit, 12, 'card', 1260051 ), 'one cent tolerance' );

		$debit = (object) array(
			'transaction_amount' => 1000.00,
			'payment_method_id'  => 'debvisa',
			'installments'       => 1,
			'token'              => 'tok_debit',
		);
		$this->assertNull( PaymentValidator::validate( $debit, 3, 'card', 100000 ) );
	}

	public function test_allows_valid_super_token_account_money_payment(): void {
		$body = (object) array(
			'transaction_amount' => 900.00,
			'payment_type_id'    => 'account_money',
			'payment_method_id'  => 'account_money',
		);
		$this->assertNull( PaymentValidator::validate( $body, 1, 'cash', 90000 ) );
		$this->assertNull( PaymentValidator::validate( $body, 3, 'card', 90000 ) );
	}

	public function test_blocks_installments_above_plan_max_or_missing_for_card(): void {
		$too_many = (object) array(
			'transaction_amount' => 1000.00,
			'payment_method_id'  => 'master',
			'installments'       => 9,
			'token'              => 'tok_123',
		);
		$this->assertSame( PaymentValidator::ERR_INSTALLMENTS, PaymentValidator::validate( $too_many, 6, 'card', 100000 ) );

		$missing = (object) array(
			'transaction_amount' => 1000.00,
			'payment_method_id'  => 'visa',
			'token'              => 'tok_123',
		);
		$this->assertSame( PaymentValidator::ERR_INSTALLMENTS, PaymentValidator::validate( $missing, 6, 'card', 100000 ) );

		$credit_missing = (object) array(
			'transaction_amount' => 1000.00,
			'payment_type_id'    => 'digital_currency',
			'payment_method_id'  => 'consumer_credits',
		);
		$this->assertSame( PaymentValidator::ERR_INSTALLMENTS, PaymentValidator::validate( $credit_missing, 12, 'card', 100000, false ) );

		$zero = (object) array(
			'transaction_amount' => 1000.00,
			'installments'       => 0,
			'token'              => 'tok_123',
		);
		$this->assertSame( PaymentValidator::ERR_INSTALLMENTS, PaymentValidator::validate( $zero, 6, 'card', 100000 ) );
	}

	public function test_blocks_amount_mismatch_and_invalid_body(): void {
		$mismatch = (object) array(
			'transaction_amount' => 999.00,
			'installments'       => 3,
			'token'              => 'tok_123',
		);
		$this->assertSame( PaymentValidator::ERR_AMOUNT, PaymentValidator::validate( $mismatch, 6, 'card', 100000 ) );
		$this->assertSame( PaymentValidator::ERR_AMOUNT, PaymentValidator::validate( (object) array( 'installments' => 1 ), 6, 'card', 100000 ) );
		$this->assertSame( PaymentValidator::ERR_BODY, PaymentValidator::validate( 'invalid', 6, 'card', 100000 ) );
		$this->assertSame( PaymentValidator::ERR_BODY, PaymentValidator::validate( $mismatch, 0, 'card', 99900 ) );
	}

	public function test_blocks_card_or_unknown_payment_on_cash_plan(): void {
		$card_token = (object) array(
			'transaction_amount' => 900.00,
			'payment_type_id'    => 'account_money',
			'token'              => 'tok_123',
		);
		$this->assertSame( PaymentValidator::ERR_CARD_ON_CASH, PaymentValidator::validate( $card_token, 1, 'cash', 90000 ) );

		$credit_card = (object) array(
			'transaction_amount' => 900.00,
			'payment_type_id'    => 'credit_card',
			'installments'       => 1,
		);
		$this->assertSame( PaymentValidator::ERR_CARD_ON_CASH, PaymentValidator::validate( $credit_card, 1, 'cash', 90000 ) );

		$debit_card = (object) array(
			'transaction_amount' => 900.00,
			'payment_type_id'    => 'debit_card',
			'installments'       => 1,
		);
		$this->assertSame( PaymentValidator::ERR_CARD_ON_CASH, PaymentValidator::validate( $debit_card, 1, 'cash', 90000 ) );

		$unknown = (object) array(
			'transaction_amount' => 900.00,
			'payment_method_id'  => 'visa',
		);
		$this->assertSame( PaymentValidator::ERR_CARD_ON_CASH, PaymentValidator::validate( $unknown, 1, 'cash', 90000 ) );
	}

	public function test_blocks_mp_credit_when_excluded_and_allows_when_not(): void {
		$digital_currency = (object) array(
			'transaction_amount' => 1000.00,
			'payment_type_id'    => 'digital_currency',
			'payment_method_id'  => 'consumer_credits',
			'installments'       => 3,
		);
		$this->assertSame( PaymentValidator::ERR_CREDIT, PaymentValidator::validate( $digital_currency, 6, 'card', 100000, true ) );
		$this->assertNull( PaymentValidator::validate( $digital_currency, 6, 'card', 100000, false ) );

		$method_only = (object) array(
			'transaction_amount' => 1000.00,
			'payment_type_id'    => 'digital_credit',
			'payment_method_id'  => 'consumer_credits',
			'installments'       => 3,
		);
		$this->assertSame( PaymentValidator::ERR_CREDIT, PaymentValidator::validate( $method_only, 6, 'card', 100000, true ) );
	}
}
