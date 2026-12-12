<?php
/**
 * Storefront hooks of the Google sign-in module.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the buttons, result notices and the My Account panel. Callbacks read no option until they fire.
 */
final class Storefront {

	public const SHORTCODE = 'motored_google_login';

	/**
	 * Hooks (frontend context only; the module calls this).
	 */
	public function register(): void {
		add_action( 'woocommerce_login_form_start', array( Buttons::class, 'login_form' ) );
		add_action( 'woocommerce_register_form_start', array( Buttons::class, 'register_form' ) );
		add_action( 'woocommerce_before_checkout_form', array( Buttons::class, 'checkout_card' ), 5 );
		add_shortcode( self::SHORTCODE, array( Buttons::class, 'shortcode' ) );
		add_action( 'template_redirect', array( ResultNotice::class, 'handle' ), 5 );
		add_action( 'template_redirect', array( AccountPanel::class, 'handle_unlink' ), 5 );
		add_action( 'woocommerce_after_edit_account_form', array( AccountPanel::class, 'render' ) );
	}
}
