<?php
/**
 * Finds, links or creates the store account of a verified Google identity, and signs it in.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Only called from the OAuth callback, with claims already validated by IdToken (verified e-mail).
 *
 * Order: user linked to the `sub` > user with that e-mail (the `sub` is stored on it) > a new customer, when the
 * store allows registration. Users holding any capability of `motored_google_blocked_caps` (administrators, shop
 * managers, editors...) are NEVER signed in by Google, on any path: a compromised Google account must not open the
 * admin.
 *
 * First link by e-mail: WooCommerce never verified that address, so an attacker may have registered it earlier with a
 * password they know. Unless the account is a paying customer, its password is rotated before linking (which also
 * invalidates every existing auth cookie): only the verified Google owner gets in.
 */
final class AccountLinker {

	public const DEFAULT_BLOCKED_CAPS = array( 'manage_options', 'manage_woocommerce', 'edit_posts', 'edit_users', 'list_users', 'promote_users', 'unfiltered_html' );

	/**
	 * Resolves the claims to a store user.
	 *
	 * @param array{sub:string,email:string,given_name:string,family_name:string} $claims Validated claims.
	 * @return array{code:string,user_id:int} `code` is Config::RESULT_LOGIN / SIGNUP (success) or a failure result;
	 *                                        `user_id` is 0 on failure.
	 */
	public function resolve( array $claims ): array {
		$sub   = $claims['sub'];
		$email = sanitize_email( $claims['email'] );
		if ( '' === $sub || '' === $email ) {
			return $this->result( Config::RESULT_FAILED );
		}

		$user_id = $this->user_by_sub( $sub );
		if ( 0 === $user_id ) {
			$user = get_user_by( 'email', $email );
			if ( $user instanceof \WP_User ) {
				$user_id = (int) $user->ID;
				if ( $this->is_staff( $user_id ) ) {
					return $this->result( Config::RESULT_BLOCKED );
				}
				$linked = get_user_meta( $user_id, Config::USER_META_SUB, true );
				if ( is_string( $linked ) && '' !== $linked && ! hash_equals( $linked, $sub ) ) {
					// The account is already tied to ANOTHER Google identity: never re-point it silently.
					return $this->result( Config::RESULT_FAILED );
				}
				if ( ! is_string( $linked ) || '' === $linked ) {
					$this->secure_first_link( $user_id );
				}
				update_user_meta( $user_id, Config::USER_META_SUB, $sub );
				return $this->result( Config::RESULT_LOGIN, $user_id );
			}
			return $this->create( $claims, $email );
		}

		if ( $this->is_staff( $user_id ) ) {
			return $this->result( Config::RESULT_BLOCKED );
		}
		return $this->result( Config::RESULT_LOGIN, $user_id );
	}

	/**
	 * Signs the user in: WooCommerce auth cookie (the guest cart session is migrated by WooCommerce on the next
	 * page view) and the core `wp_login` action, so other plugins see a normal login.
	 *
	 * @param int $user_id User ID.
	 */
	public function sign_in( int $user_id ): bool {
		$user = get_user_by( 'id', $user_id );
		if ( ! $user instanceof \WP_User || $this->is_staff( $user_id ) ) {
			return false;
		}
		wc_set_customer_auth_cookie( $user_id );
		/** This action is documented in wp-includes/user.php. */
		do_action( 'wp_login', $user->user_login, $user ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core action.
		return true;
	}

	/**
	 * Pre-registration hijack guard for the first link by e-mail: rotates the password of an account that never paid.
	 * Paying customers (real money paid from this account) keep it.
	 *
	 * @param int $user_id User ID.
	 */
	private function secure_first_link( int $user_id ): void {
		if ( $this->is_paying_customer( $user_id ) ) {
			$this->log( 'linked by e-mail (password kept)', $user_id );
			return;
		}
		wp_set_password( wp_generate_password( 32, true, true ), $user_id );
		$this->log( 'linked by e-mail (password rotated)', $user_id );
	}

	/**
	 * Whether WooCommerce flags the user as a paying customer. Unreadable counts as "not paying" (the safe side).
	 *
	 * @param int $user_id User ID.
	 */
	private function is_paying_customer( int $user_id ): bool {
		try {
			return (bool) ( new \WC_Customer( $user_id ) )->get_is_paying_customer();
		} catch ( \Exception $e ) {
			return false;
		}
	}

	/**
	 * Creates a customer, unless registration is closed in WooCommerce.
	 *
	 * @param array{sub:string,email:string,given_name:string,family_name:string} $claims Validated claims.
	 * @param string                                                              $email  Sanitized e-mail.
	 * @return array{code:string,user_id:int}
	 */
	private function create( array $claims, string $email ): array {
		if ( 'yes' !== get_option( 'woocommerce_enable_myaccount_registration' ) && 'yes' !== get_option( 'woocommerce_enable_signup_and_login_from_checkout' ) ) {
			return $this->result( Config::RESULT_NOACCOUNT );
		}
		$first = sanitize_text_field( $claims['given_name'] );
		$last  = sanitize_text_field( $claims['family_name'] );

		// Empty username and password: WooCommerce derives the username (wc_create_new_customer_username) and
		// generates the password, and keeps its own "new account" e-mail with the set-password link.
		$created = wc_create_new_customer(
			$email,
			'',
			'',
			array(
				'first_name' => $first,
				'last_name'  => $last,
			)
		);
		if ( is_wp_error( $created ) ) {
			return $this->result( Config::RESULT_FAILED );
		}
		$user_id = (int) $created;
		update_user_meta( $user_id, Config::USER_META_SUB, $claims['sub'] );
		update_user_meta( $user_id, 'billing_first_name', $first );
		update_user_meta( $user_id, 'billing_last_name', $last );
		return $this->result( Config::RESULT_SIGNUP, $user_id );
	}

	/**
	 * User linked to a Google subject, 0 when none.
	 *
	 * @param string $sub Google subject.
	 */
	private function user_by_sub( string $sub ): int {
		$ids = get_users(
			array(
				'meta_key'   => Config::USER_META_SUB, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- One lookup per sign-in, only in the OAuth callback.
				'meta_value' => $sub, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- Same.
				'number'     => 1,
				'fields'     => 'ID',
			)
		);
		return is_array( $ids ) && isset( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * Privileged accounts may not use Google sign-in: any capability of the (filterable) list blocks.
	 *
	 * @param int $user_id User ID.
	 */
	private function is_staff( int $user_id ): bool {
		foreach ( self::blocked_caps() as $cap ) {
			if ( user_can( $user_id, $cap ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Capabilities that block Google sign-in.
	 *
	 * @return list<string>
	 */
	public static function blocked_caps(): array {
		/**
		 * Capabilities that keep an account away from Google sign-in (it must log in with its password).
		 *
		 * @param list<string> $caps Capabilities.
		 */
		$caps = apply_filters( 'motored_google_blocked_caps', self::DEFAULT_BLOCKED_CAPS );
		if ( ! is_array( $caps ) ) {
			return self::DEFAULT_BLOCKED_CAPS;
		}
		$clean = array();
		foreach ( $caps as $cap ) {
			if ( is_string( $cap ) && '' !== trim( $cap ) ) {
				$clean[] = trim( $cap );
			}
		}
		return array_values( array_unique( $clean ) );
	}

	/**
	 * Logs to WooCommerce > Status > Logs honoring the plugin's log level. User ID only, no personal data.
	 *
	 * @param string $message Short fixed text.
	 * @param int    $user_id User ID.
	 */
	private function log( string $message, int $user_id ): void {
		if ( ! Logger::should_log( 'info', (string) Options::get( 'general', 'log_level', 'warning' ) ) || ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		wc_get_logger()->log(
			'info',
			Logger::redact_string( $message ),
			array(
				'source' => OAuthController::LOG_SOURCE,
				'user'   => $user_id,
			)
		);
	}

	/**
	 * Result tuple.
	 *
	 * @param string $code    Config::RESULT_*.
	 * @param int    $user_id User ID.
	 * @return array{code:string,user_id:int}
	 */
	private function result( string $code, int $user_id = 0 ): array {
		return array(
			'code'    => $code,
			'user_id' => $user_id,
		);
	}
}
