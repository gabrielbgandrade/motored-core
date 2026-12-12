<?php
/**
 * "Continue with Google" buttons: login and register forms, checkout card and shortcode.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Markup only. The link carries no nonce, so the page stays cacheable; the state lives in the OAuth cookie.
 */
final class Buttons {

	/**
	 * Official multicolor Google "G" (brand guidelines). Static markup.
	 */
	public const ICON = '<svg viewBox="0 0 48 48" width="18" height="18" aria-hidden="true" focusable="false"><path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/><path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/><path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/><path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/></svg>';

	private const LOCK = '<svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><path fill="currentColor" d="M18 8h-1V6a5 5 0 0 0-10 0v2H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V10a2 2 0 0 0-2-2zM9 6a3 3 0 0 1 6 0v2H9V6z"/></svg>';

	/**
	 * Query arguments that would replay an action (or show a stale result) when the customer comes back after login.
	 */
	private const REPLAY_ARGS = array( 'add-to-cart', 'quantity', 'remove_item', 'undo_item', 'removed_item', '_wpnonce', 'wc-ajax', Config::RESULT_PARAM );

	/**
	 * Hook: woocommerce_login_form_start.
	 */
	public static function login_form(): void {
		if ( ! self::available() ) {
			return;
		}
		// The checkout card already offers the button above the form.
		if ( is_checkout() && Config::checkout_card() ) {
			return;
		}
		self::box( 'login', __( 'Continue with Google', 'motored-core' ) );
	}

	/**
	 * Hook: woocommerce_register_form_start.
	 */
	public static function register_form(): void {
		if ( self::available() ) {
			self::box( 'register', __( 'Sign up with Google', 'motored-core' ) );
		}
	}

	/**
	 * Hook: woocommerce_before_checkout_form (priority 5). Guests only.
	 */
	public static function checkout_card(): void {
		if ( ! self::available() || ! Config::checkout_card() ) {
			return;
		}
		Assets::enqueue();
		?>
		<div class="motored-google-checkout">
			<p class="motored-google-checkout__title"><?php esc_html_e( 'Buy faster', 'motored-core' ); ?></p>
			<p class="motored-google-checkout__text"><?php esc_html_e( 'Use your Google account: we fill in your name and e-mail and keep your cart.', 'motored-core' ); ?></p>
			<?php echo self::link( 'checkout', __( 'Continue with Google', 'motored-core' ), wc_get_checkout_url() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in link(). ?>
			<p class="motored-google-checkout__trust"><?php echo self::LOCK; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><span><?php esc_html_e( 'We only receive your name and e-mail. We never see your Google password.', 'motored-core' ); ?></span></p>
		</div>
		<?php
	}

	/**
	 * Shortcode [motored_google_login label="" redirect=""].
	 *
	 * @param array<string,string>|string $atts Attributes.
	 */
	public static function shortcode( $atts = array() ): string {
		if ( ! self::available() ) {
			return '';
		}
		$atts  = shortcode_atts(
			array(
				'label'    => '',
				'redirect' => '',
			),
			is_array( $atts ) ? $atts : array(),
			Storefront::SHORTCODE
		);
		$label = sanitize_text_field( (string) $atts['label'] );
		$to    = '' !== (string) $atts['redirect'] ? wp_validate_redirect( esc_url_raw( (string) $atts['redirect'] ), '' ) : '';
		Assets::enqueue();
		return '<div class="motored-google-login motored-google-login--shortcode">'
			. self::link( 'shortcode', '' !== $label ? $label : __( 'Continue with Google', 'motored-core' ), '' !== $to ? $to : self::current_url() )
			. '</div>';
	}

	/**
	 * The button.
	 *
	 * @param string $context  login|register|checkout|shortcode.
	 * @param string $label    Visible text.
	 * @param string $redirect Where to land after signing in.
	 */
	public static function link( string $context, string $label, string $redirect ): string {
		return '<a class="motored-google motored-google--' . esc_attr( $context ) . '" href="' . esc_url( Config::start_url( $redirect ) ) . '" rel="nofollow">'
			. '<span class="motored-google__icon">' . self::ICON . '</span>'
			. '<span class="motored-google__label">' . esc_html( $label ) . '</span></a>';
	}

	/**
	 * The current page, without our own result argument.
	 */
	public static function current_url(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
		$uri  = '/' === substr( $uri, 0, 1 ) ? (string) remove_query_arg( self::REPLAY_ARGS, $uri ) : '/';
		$home = wp_parse_url( home_url( '/' ) );
		if ( ! is_array( $home ) || empty( $home['scheme'] ) || empty( $home['host'] ) ) {
			return home_url( '/' );
		}
		$origin = $home['scheme'] . '://' . $home['host'] . ( isset( $home['port'] ) ? ':' . $home['port'] : '' );
		return esc_url_raw( $origin . $uri );
	}

	/**
	 * Form box: button plus the "or" divider.
	 *
	 * @param string $context Context.
	 * @param string $label   Button text.
	 */
	private static function box( string $context, string $label ): void {
		Assets::enqueue();
		echo '<div class="motored-google-login motored-google-login--' . esc_attr( $context ) . '">'
			. self::link( $context, $label, self::current_url() ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in link().
			. '<p class="motored-google-login__divider"><span>' . esc_html__( 'or with your e-mail', 'motored-core' ) . '</span></p></div>';
	}

	/**
	 * Guests only, module ready, and never while paying or on the thank-you page.
	 */
	private static function available(): bool {
		if ( is_user_logged_in() || ! Config::is_ready() ) {
			return false;
		}
		return ! ( is_wc_endpoint_url( 'order-pay' ) || is_wc_endpoint_url( 'order-received' ) );
	}
}
