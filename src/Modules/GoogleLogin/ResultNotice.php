<?php
/**
 * Friendly notices (and analytics events) for the result of a Google sign-in.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Modules\Analytics\Events;

defined( 'ABSPATH' ) || exit;

/**
 * The REST callback cannot use the WooCommerce session, so it redirects with a result code (a private
 * query argument) and this class shows the message on the page that receives it.
 */
final class ResultNotice {

	/**
	 * Hook: template_redirect (priority 5).
	 */
	public static function handle(): void {
		if ( ! isset( $_GET[ Config::RESULT_PARAM ] ) || 'GET' !== ( $_SERVER['REQUEST_METHOD'] ?? 'GET' ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
			return;
		}
		$raw  = wp_unslash( $_GET[ Config::RESULT_PARAM ] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized below.
		$code = is_string( $raw ) ? sanitize_key( $raw ) : '';
		if ( ! in_array( $code, Config::RESULTS, true ) ) {
			return;
		}
		if ( ( Config::RESULT_LOGIN === $code || Config::RESULT_SIGNUP === $code ) && ! is_user_logged_in() ) {
			return; // A crafted URL must not fake a welcome or inflate analytics.
		}
		nocache_headers();
		$notice = self::notice( $code );
		if ( null !== $notice && ! wc_has_notice( $notice[1], $notice[0] ) ) {
			wc_add_notice( $notice[1], $notice[0] );
		}
		if ( Config::RESULT_LOGIN === $code ) {
			Events::publish( 'login', array( 'method' => 'google' ) );
		} elseif ( Config::RESULT_SIGNUP === $code ) {
			Events::publish( 'sign_up', array( 'method' => 'google' ) );
		}
	}

	/**
	 * Message for a result code.
	 *
	 * @param string $code Result code.
	 * @return array{0:string,1:string}|null Notice type and text; null for none.
	 */
	public static function notice( string $code ): ?array {
		switch ( $code ) {
			case Config::RESULT_CANCELLED:
				return array( 'notice', __( 'You cancelled signing in with Google. You can try again or log in with your e-mail.', 'motored-core' ) );
			case Config::RESULT_EXPIRED:
				return array( 'error', __( 'Signing in with Google took too long. Please try again.', 'motored-core' ) );
			case Config::RESULT_FAILED:
				return array( 'error', __( 'We could not sign you in with Google. Please try again or log in with your e-mail.', 'motored-core' ) );
			case Config::RESULT_UNVERIFIED:
				return array( 'error', __( 'Your Google e-mail is not verified. Verify it with Google or log in with your e-mail.', 'motored-core' ) );
			case Config::RESULT_BLOCKED:
				return array( 'error', __( 'This account must log in with its password. Google sign-in is not available for store staff.', 'motored-core' ) );
			case Config::RESULT_NOACCOUNT:
				return array( 'error', __( 'There is no account with that e-mail yet. Create one with your e-mail to continue.', 'motored-core' ) );
			case Config::RESULT_DISABLED:
				return array( 'notice', __( 'Google sign-in is not available right now. Please log in with your e-mail.', 'motored-core' ) );
			case Config::RESULT_SIGNUP:
				return array( 'success', __( 'Welcome! Your account was created with Google.', 'motored-core' ) );
			case Config::RESULT_UNLINKED:
				return array( 'success', __( 'Your account is no longer linked to Google.', 'motored-core' ) );
		}
		return null;
	}
}
