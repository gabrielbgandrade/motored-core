<?php
/**
 * Google sign-in module configuration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;
use Motored\Core\Support\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_google_login` (autoload=false). The Client ID and Client Secret can also come from the
 * constants MOTORED_GOOGLE_CLIENT_ID / MOTORED_GOOGLE_CLIENT_SECRET, which win over the panel. The secret lives in
 * its own encrypted option (Support\Secrets), exactly like the WAHA API key.
 */
final class Config {

	public const OPTION_KEY = 'google_login';

	public const DEFAULTS = array(
		'enabled'       => 'no',
		'client_id'     => '',
		'checkout_card' => 'yes',
	);

	/** Option holding the encrypted Client Secret (own option, autoload=false, outside the module array). */
	public const SECRET_OPTION = 'motored_google_login_secret';

	public const CONSTANT_ID     = 'MOTORED_GOOGLE_CLIENT_ID';
	public const CONSTANT_SECRET = 'MOTORED_GOOGLE_CLIENT_SECRET';

	public const REST_NAMESPACE = 'motored-core/v1';
	public const USER_META_SUB  = 'motored_google_sub';
	public const RESULT_PARAM   = 'motored_google';

	public const RESULT_LOGIN      = 'login';
	public const RESULT_SIGNUP     = 'signup';
	public const RESULT_CANCELLED  = 'cancelled';
	public const RESULT_EXPIRED    = 'expired';
	public const RESULT_FAILED     = 'failed';
	public const RESULT_UNVERIFIED = 'unverified';
	public const RESULT_BLOCKED    = 'blocked';
	public const RESULT_NOACCOUNT  = 'noaccount';
	public const RESULT_DISABLED   = 'disabled';
	public const RESULT_UNLINKED   = 'unlinked';

	public const RESULTS = array(
		self::RESULT_LOGIN,
		self::RESULT_SIGNUP,
		self::RESULT_CANCELLED,
		self::RESULT_EXPIRED,
		self::RESULT_FAILED,
		self::RESULT_UNVERIFIED,
		self::RESULT_BLOCKED,
		self::RESULT_NOACCOUNT,
		self::RESULT_DISABLED,
		self::RESULT_UNLINKED,
	);

	public const SOURCE_CONSTANT   = 'constant';
	public const SOURCE_PANEL      = 'panel';
	public const SOURCE_UNREADABLE = 'unreadable';
	public const SOURCE_NONE       = 'none';

	/**
	 * Per-request memo of the resolved Client Secret (null = not resolved yet). The buttons ask on every guest page.
	 *
	 * @var string|null
	 */
	private static ?string $secret_memo = null;

	/**
	 * Clears the per-request memo (tests, and after the secret is saved or deleted).
	 */
	public static function reset(): void {
		self::$secret_memo = null;
	}

	/**
	 * Whether the module switch is on.
	 */
	public static function enabled(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'enabled' );
	}

	/**
	 * Whether the Client ID is defined by a wp-config.php constant.
	 */
	public static function client_id_locked(): bool {
		return defined( self::CONSTANT_ID ) && '' !== trim( (string) constant( self::CONSTANT_ID ) );
	}

	/**
	 * Whether the Client Secret is defined by a wp-config.php constant.
	 */
	public static function secret_locked(): bool {
		return defined( self::CONSTANT_SECRET ) && '' !== trim( (string) constant( self::CONSTANT_SECRET ) );
	}

	/**
	 * Google OAuth Client ID (public value). Priority: constant > panel.
	 */
	public static function client_id(): string {
		if ( self::client_id_locked() ) {
			return trim( (string) constant( self::CONSTANT_ID ) );
		}
		$value = Options::get( self::OPTION_KEY, 'client_id', '' );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Google OAuth Client Secret (never log, never render). Priority: constant > encrypted panel value.
	 * An unreadable panel value (changed salts, corrupted data) counts as "not configured".
	 */
	public static function client_secret(): string {
		if ( null !== self::$secret_memo ) {
			return self::$secret_memo;
		}
		if ( self::secret_locked() ) {
			$secret = trim( (string) constant( self::CONSTANT_SECRET ) );
		} else {
			$stored = Secrets::read( self::SECRET_OPTION );
			$secret = null !== $stored ? trim( $stored ) : '';
		}
		Logger::protect( $secret );
		self::$secret_memo = $secret;
		return $secret;
	}

	/**
	 * Where the secret comes from: "constant", "panel", "unreadable" (stored but cannot be decrypted) or "none".
	 */
	public static function secret_source(): string {
		if ( self::secret_locked() ) {
			return self::SOURCE_CONSTANT;
		}
		$state = Secrets::state( self::SECRET_OPTION );
		if ( Secrets::STATE_OK === $state ) {
			return self::SOURCE_PANEL;
		}
		return Secrets::STATE_BAD === $state ? self::SOURCE_UNREADABLE : self::SOURCE_NONE;
	}

	/**
	 * Enabled and both credentials available. Cheap checks first: a disabled module never reads the secret, and the
	 * secret is decrypted at most once per request (memoized).
	 */
	public static function is_ready(): bool {
		return self::enabled() && '' !== self::client_id() && '' !== self::client_secret();
	}

	/**
	 * Whether the checkout shows the "Buy faster with Google" card to guests.
	 */
	public static function checkout_card(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'checkout_card' );
	}

	/**
	 * Redirect URI registered in Google Cloud (must match exactly).
	 */
	public static function callback_url(): string {
		return rest_url( self::REST_NAMESPACE . '/google/callback' );
	}

	/**
	 * Public link that starts the sign-in. The link carries no nonce, so it is safe in cached pages.
	 *
	 * @param string $redirect_to Where to go after signing in ('' = My Account).
	 */
	public static function start_url( string $redirect_to = '' ): string {
		$url = rest_url( self::REST_NAMESPACE . '/google/start' );
		if ( '' === $redirect_to ) {
			return $url;
		}
		// add_query_arg() does not encode values.
		return add_query_arg( 'redirect_to', rawurlencode( $redirect_to ), $url );
	}

	/**
	 * Settings of WooCommerce > Settings > Motored > Google sign-in. The custom field types are rendered by
	 * GoogleAdmin (no id: WooCommerce never saves them; the secret is saved by its own handler).
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function settings(): array {
		$fields = array(
			array(
				'title' => __( 'Google sign-in', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Lets customers sign in or create their account with Google (OpenID Connect with PKCE). Create a "Web application" OAuth client in Google Cloud, register the callback URL shown below and paste the Client ID and Client Secret.', 'motored-core' ),
				'id'    => 'motored_google_login_title',
			),
			array(
				'title'    => __( 'Enable', 'motored-core' ),
				'desc'     => __( 'Show "Continue with Google" on login, registration and checkout.', 'motored-core' ),
				'id'       => 'motored_google_login[enabled]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['enabled'],
				'autoload' => false,
			),
		);

		if ( self::client_id_locked() ) {
			// No id: the constant wins and nothing is saved from the form.
			$fields[] = array( 'type' => 'motored_google_client_id_locked' );
		} else {
			$fields[] = array(
				'title'             => __( 'Client ID', 'motored-core' ),
				'desc'              => __( 'From Google Cloud > APIs & Services > Credentials. Defining it in wp-config.php is also possible.', 'motored-core' ),
				'desc_tip'          => true,
				'id'                => 'motored_google_login[client_id]',
				'type'              => 'text',
				'class'             => 'motored-input-wide',
				'default'           => self::DEFAULTS['client_id'],
				'custom_attributes' => array(
					'autocomplete' => 'off',
					'spellcheck'   => 'false',
				),
				'autoload'          => false,
			);
		}

		$fields[] = array( 'type' => 'motored_google_secret' );
		$fields[] = array( 'type' => 'motored_google_callback' );
		$fields[] = array(
			'title'    => __( 'Checkout card', 'motored-core' ),
			'desc'     => __( 'Show a "Buy faster with Google" card at the top of checkout for guests', 'motored-core' ),
			'id'       => 'motored_google_login[checkout_card]',
			'type'     => 'checkbox',
			'default'  => self::DEFAULTS['checkout_card'],
			'autoload' => false,
		);
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'motored_google_login_title',
		);

		return $fields;
	}
}
