<?php
/**
 * Newsletter PublicForm.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Support\Assets;
defined( 'ABSPATH' ) || exit;

/** Cache-safe forms with an explicit second step for email links. */
final class PublicForm {
	/** Shortcode markup.
	 *
	 * @param array<string,string>|string $atts Placement.
	 */
	public static function render( $atts = array() ): string {
		if ( ! class_exists( 'WooCommerce' ) || ( function_exists( 'is_checkout' ) && is_checkout() ) || ! Config::enabled() ) {
			return '';
		}
		$source = 'footer' === ( $atts['source'] ?? '' ) ? 'footer' : 'shortcode';
		wp_enqueue_style( 'motored-newsletter', MOTORED_CORE_URL . 'assets/css/newsletter.css', array(), Assets::version( 'assets/css/newsletter.css' ) );
		wp_enqueue_script(
			'motored-newsletter',
			MOTORED_CORE_URL . 'assets/js/newsletter.js',
			array(),
			Assets::version( 'assets/js/newsletter.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$policy = get_privacy_policy_url();
		ob_start();
		?>
<form class="motored-newsletter" method="post" action="<?php echo esc_url( Service::endpoint() ); ?>" novalidate data-error="<?php echo esc_attr( self::error() ); ?>" data-invalid="<?php echo esc_attr( self::invalid() ); ?>">
<p><?php esc_html_e( 'Get news, offers and launches from Motored.', 'motored-core' ); ?></p>
<input type="hidden" name="source" value="<?php echo esc_attr( $source ); ?>">
<label hidden><?php esc_html_e( 'Leave empty', 'motored-core' ); ?><input name="website" autocomplete="off" tabindex="-1"></label>
<div class="motored-newsletter__row">
<input name="email" type="email" autocomplete="email" maxlength="254" required aria-label="<?php esc_attr_e( 'Your email address', 'motored-core' ); ?>" placeholder="<?php esc_attr_e( 'Your email address', 'motored-core' ); ?>">
<button type="submit"><?php esc_html_e( 'Subscribe', 'motored-core' ); ?></button>
</div>
<small><?php esc_html_e( 'By subscribing, you agree to receive news by email. You can unsubscribe at any time.', 'motored-core' ); ?>
		<?php
		if ( $policy ) {
			?>
			<a href="<?php echo esc_url( $policy ); ?>"><?php esc_html_e( 'Privacy policy', 'motored-core' ); ?></a><?php } ?></small>
<div class="motored-newsletter__feedback" role="status" aria-live="polite"></div>
</form>
		<?php
		return (string) ob_get_clean();
	}
	/** Temporary error. */
	private static function error(): string {
		return __( 'We could not process your request. Please try again later.', 'motored-core' );
	}
	/** Format error. */
	private static function invalid(): string {
		return __( 'Enter a valid email address.', 'motored-core' );
	}
	/** Public endpoint. No cached visitor nonce or session dependency. */
	public static function handle(): void {
		nocache_headers();
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		if ( 'GET' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			self::landing();
			exit;
		}
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) ) {
			wp_send_json_error( self::error(), 405 );
		}
	// phpcs:disable WordPress.Security.NonceVerification.Missing -- Public opt-in with double confirmation. Changes to consent require the bearer secret.
		if ( isset( $_POST['code'] ) ) {
			$code    = is_string( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
			$ok      = Service::apply( $code );
			$message = $ok ? ( str_starts_with( $code, 'cancel.' ) ? __( 'You have unsubscribed.', 'motored-core' ) : __( 'Your subscription is confirmed.', 'motored-core' ) ) : __( 'This link is invalid or expired.', 'motored-core' );
			wp_die( esc_html( $message ), '', array( 'response' => $ok ? 200 : 400 ) );
		}
		$email  = isset( $_POST['email'] ) && is_string( $_POST['email'] ) ? Service::normalize( wp_unslash( $_POST['email'] ) ) : '';
		$source = isset( $_POST['source'] ) && 'footer' === $_POST['source'] ? 'footer' : 'shortcode';
		$trap   = ! empty( $_POST['website'] );
	// phpcs:enable WordPress.Security.NonceVerification.Missing
		$success = __( 'Thank you! Check your email to confirm your subscription.', 'motored-core' );
		$ip      = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		if ( $trap || ! SubscriberRepository::allow( 'network:' . $ip, 20 ) ) {
			wp_send_json_success( $success );
		}
		if ( '' === $email ) {
			wp_send_json_error( self::invalid(), 400 );
		}
		if ( ! Service::request( $email, $source ) ) {
			wp_send_json_error( self::error(), 503 );
		}
		wp_send_json_success( $success );
	}
	/** A GET never consumes a token. No third-party scripts or theme tracking. */
	private static function landing(): void {
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'" );
		// phpcs:disable WordPress.WP.EnqueuedResources -- Isolated WC endpoint without wp_head or wp_footer, only own static assets.
		?>
<!doctype html><html lang="es-AR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?php esc_html_e( 'Newsletter', 'motored-core' ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( MOTORED_CORE_URL . 'assets/css/newsletter.css' ); ?>">
<script defer src="<?php echo esc_url( MOTORED_CORE_URL . 'assets/js/newsletter.js' ); ?>"></script></head>
<body><main class="motored-newsletter"><h1><?php esc_html_e( 'Newsletter', 'motored-core' ); ?></h1>
<form method="post" action="<?php echo esc_url( Service::endpoint() ); ?>" data-newsletter-action>
<input type="hidden" name="code">
<button hidden type="submit" data-confirm="<?php esc_attr_e( 'Confirm subscription', 'motored-core' ); ?>" data-cancel="<?php esc_attr_e( 'Unsubscribe', 'motored-core' ); ?>"></button>
<p><?php esc_html_e( 'Open the original link with JavaScript enabled.', 'motored-core' ); ?></p>
</form></main></body></html>
<?php // phpcs:enable WordPress.WP.EnqueuedResources ?>
		<?php
	}
}
