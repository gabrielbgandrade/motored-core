<?php
namespace Motored\Core\Tests\Unit\Support;

use Motored\Core\Support\Logger;
use Motored\Core\Support\SmtpMailer;
use Motored\Core\Tests\Unit\TestCase;
use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class SmtpMailerTest extends TestCase {

	protected function tearDown(): void {
		Logger::reset_secrets();
		parent::tearDown();
	}

	public function test_missing_constant_registers_no_hooks(): void {
		$this->assertFalse( defined( 'MOTORED_SMTP_PASS' ) );
		$this->assertFalse( SmtpMailer::enabled() );

		SmtpMailer::register();

		$this->assertFalse( has_action( 'phpmailer_init', array( SmtpMailer::class, 'configure' ) ) );
		$this->assertFalse( has_filter( 'wp_mail_from', array( SmtpMailer::class, 'from_email' ) ) );
		$this->assertFalse( has_filter( 'wp_mail_from_name', array( SmtpMailer::class, 'from_name' ) ) );
		$this->assertFalse( has_action( 'wp_mail_failed', array( SmtpMailer::class, 'log_failure' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_empty_constant_registers_no_hooks(): void {
		define( 'MOTORED_SMTP_PASS', '' );

		$this->assertFalse( SmtpMailer::enabled() );
		SmtpMailer::register();

		$this->assertFalse( has_action( 'phpmailer_init', array( SmtpMailer::class, 'configure' ) ) );
		$this->assertFalse( has_filter( 'wp_mail_from', array( SmtpMailer::class, 'from_email' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_present_constant_configures_phpmailer_and_forces_the_sender(): void {
		define( 'MOTORED_SMTP_PASS', 'unit-test-smtp-secret' );

		SmtpMailer::register();

		$this->assertTrue( SmtpMailer::enabled() );
		$this->assertNotFalse( has_action( 'phpmailer_init', array( SmtpMailer::class, 'configure' ) ) );
		$this->assertSame( 999, has_filter( 'wp_mail_from', array( SmtpMailer::class, 'from_email' ) ) );
		$this->assertSame( 999, has_filter( 'wp_mail_from_name', array( SmtpMailer::class, 'from_name' ) ) );
		$this->assertNotFalse( has_action( 'wp_mail_failed', array( SmtpMailer::class, 'log_failure' ) ) );

		$this->assertSame( SmtpMailer::FROM_EMAIL, SmtpMailer::from_email( 'shop@example.test' ) );
		$this->assertSame( SmtpMailer::FROM_NAME, SmtpMailer::from_name( 'WooCommerce' ) );

		$phpmailer = new PHPMailer();
		SmtpMailer::configure( $phpmailer );

		$this->assertSame( 'smtp', $phpmailer->Mailer );
		$this->assertSame( SmtpMailer::hosts(), $phpmailer->Host );
		$this->assertSame( 465, $phpmailer->Port );
		$this->assertSame( 'ssl', $phpmailer->SMTPSecure );
		$this->assertTrue( $phpmailer->SMTPAuth );
		$this->assertSame( 'PLAIN', $phpmailer->AuthType );
		$this->assertSame( SmtpMailer::USERNAME, $phpmailer->Username );
		$this->assertSame( 'unit-test-smtp-secret', $phpmailer->Password );
		$this->assertSame( SmtpMailer::FROM_EMAIL, $phpmailer->From );
		$this->assertSame( SmtpMailer::FROM_NAME, $phpmailer->FromName );
		$this->assertSame( SmtpMailer::FROM_EMAIL, $phpmailer->Sender );
		$this->assertStringContainsString( 'ssl://smtp.hostinger.com:465', $phpmailer->Host );
		$this->assertStringContainsString( 'tls://smtp.hostinger.com:587', $phpmailer->Host );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_failed_send_logs_masked_recipients_and_never_the_password(): void {
		define( 'MOTORED_SMTP_PASS', 'unit-test-smtp-secret' );
		$this->fake_storage();
		$logger = $this->fake_logger();
		$this->options['motored_general'] = array( 'log_level' => 'error' );

		$logged = array();
		$logger->shouldReceive( 'log' )->once()->andReturnUsing(
			static function ( $level, $message, $context ) use ( &$logged ): void {
				$logged = array( $level, $message, $context );
			}
		);

		SmtpMailer::register();
		SmtpMailer::log_failure(
			new \WP_Error(
				'wp_mail_failed',
				'Could not authenticate unit-test-smtp-secret for buyer@example.com',
				array( 'to' => array( 'buyer@example.com' ) )
			)
		);

		$this->assertSame( 'error', $logged[0] );
		$this->assertStringNotContainsString( 'unit-test-smtp-secret', $logged[1] );
		$this->assertStringNotContainsString( 'buyer@example.com', $logged[1] );
		$this->assertSame( 'b***@e***.com', $logged[2]['to'] );
		$this->assertArrayNotHasKey( 'password', $logged[2] );
	}
}
