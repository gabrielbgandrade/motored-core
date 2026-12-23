<?php
/**
 * Authenticated SMTP transport for wp_mail().
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Routes every WordPress/WooCommerce e-mail through Hostinger SMTP when
 * MOTORED_SMTP_PASS is defined. Missing or empty constant: registers nothing.
 *
 * PHPMailer tries implicit SSL on port 465 first, then STARTTLS on 587.
 */
final class SmtpMailer {

	public const HOST       = 'smtp.hostinger.com';
	public const FROM_EMAIL = 'ventas@motored.com.ar';
	public const FROM_NAME  = 'Motored';
	public const USERNAME   = 'ventas@motored.com.ar';

	private const PORT_SSL     = 465;
	private const PORT_TLS     = 587;
	private const SECURE_SSL   = 'ssl';
	private const AUTH_TYPE    = 'PLAIN';
	private const FILTER_ORDER = 999;

	/**
	 * Whether hooks were added in this request.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Registers mail hooks when the SMTP password constant is present.
	 *
	 * Cheap on every request: a constant check, then four hooks. No queries.
	 */
	public static function register(): void {
		if ( self::$registered || ! self::enabled() ) {
			return;
		}

		Logger::protect( self::password() );

		add_action( 'phpmailer_init', array( self::class, 'configure' ) );
		add_filter( 'wp_mail_from', array( self::class, 'from_email' ), self::FILTER_ORDER );
		add_filter( 'wp_mail_from_name', array( self::class, 'from_name' ), self::FILTER_ORDER );
		add_action( 'wp_mail_failed', array( self::class, 'log_failure' ) );

		self::$registered = true;
	}

	/**
	 * Whether authenticated SMTP is configured.
	 */
	public static function enabled(): bool {
		return '' !== self::password();
	}

	/**
	 * Forces the envelope From address so WooCommerce cannot override it.
	 *
	 * @param mixed $email Current From address.
	 */
	public static function from_email( $email ): string {
		unset( $email );
		return self::FROM_EMAIL;
	}

	/**
	 * Forces the From name so WooCommerce cannot override it.
	 *
	 * @param mixed $name Current From name.
	 */
	public static function from_name( $name ): string {
		unset( $name );
		return self::FROM_NAME;
	}

	/**
	 * Configures PHPMailer for Hostinger SMTP.
	 *
	 * @param mixed $phpmailer PHPMailer instance from `phpmailer_init`.
	 */
	public static function configure( $phpmailer ): void {
		if ( ! self::enabled() || ! $phpmailer instanceof \PHPMailer\PHPMailer\PHPMailer ) {
			return;
		}

		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer public API.
		$phpmailer->isSMTP();
		$phpmailer->Host       = self::hosts();
		$phpmailer->Port       = self::PORT_SSL;
		$phpmailer->SMTPSecure = self::SECURE_SSL;
		$phpmailer->SMTPAuth   = true;
		$phpmailer->AuthType   = self::AUTH_TYPE;
		$phpmailer->Username   = self::USERNAME;
		$phpmailer->Password   = self::password();
		$phpmailer->From       = self::FROM_EMAIL;
		$phpmailer->FromName   = self::FROM_NAME;
		$phpmailer->Sender     = self::FROM_EMAIL;
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Logs a failed send without the password, body or raw addresses.
	 *
	 * @param mixed $error WP_Error from `wp_mail_failed`.
	 */
	public static function log_failure( $error ): void {
		$message = 'SMTP send failed.';
		$context = array();

		if ( $error instanceof \WP_Error ) {
			$message = self::mask_emails( $error->get_error_message() );
			$data    = $error->get_error_data();
			if ( is_array( $data ) && isset( $data['to'] ) ) {
				$context['to'] = self::mask_recipients( $data['to'] );
			}
		}

		Logger::error( $message, $context );
	}

	/**
	 * Clears request state (tests).
	 */
	public static function reset(): void {
		self::$registered = false;
	}

	/**
	 * PHPMailer host list: implicit SSL on 465, then STARTTLS on 587.
	 */
	public static function hosts(): string {
		return 'ssl://' . self::HOST . ':' . self::PORT_SSL . ';tls://' . self::HOST . ':' . self::PORT_TLS;
	}

	/**
	 * Password from wp-config.php, or empty when SMTP must stay off.
	 */
	private static function password(): string {
		if ( ! defined( 'MOTORED_SMTP_PASS' ) ) {
			return '';
		}
		$value = constant( 'MOTORED_SMTP_PASS' );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Masks one address or a list of addresses.
	 *
	 * @param mixed $recipients Recipient or list.
	 */
	private static function mask_recipients( $recipients ): string {
		if ( is_array( $recipients ) ) {
			$masked = array();
			foreach ( $recipients as $recipient ) {
				$masked[] = Logger::mask_email( (string) $recipient );
			}
			return implode( ',', $masked );
		}
		return Logger::mask_email( (string) $recipients );
	}

	/**
	 * Replaces e-mail addresses in a string with Logger::mask_email() output.
	 *
	 * @param string $text Raw error text.
	 */
	private static function mask_emails( string $text ): string {
		$masked = preg_replace_callback(
			'/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
			static function ( array $found ): string {
				return Logger::mask_email( $found[0] );
			},
			$text
		);
		return is_string( $masked ) ? $masked : $text;
	}
}
