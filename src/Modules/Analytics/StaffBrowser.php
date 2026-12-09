<?php
/**
 * Keeps the team's own browsers out of analytics, also while logged out.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Excluded roles are only known while logged in. Staff often browse the store logged out (an expired session, the
 * phone, checking it "as a customer"), so a login or a wp-admin visit by an excluded role marks that browser with the
 * existing manual opt-out cookie (`motored_analytics_privacy=off`) for a year. Eligibility (server) and the bridge
 * (cached pages) already honor it, checkout and transactions included.
 */
final class StaffBrowser {

	/** Cookie lifetime: one year, renewed whenever it is missing. */
	public const LIFETIME = YEAR_IN_SECONDS;

	/**
	 * Hooks: login anywhere (wp-login.php, My Account) and any wp-admin request.
	 */
	public static function register(): void {
		add_action( 'wp_login', array( self::class, 'on_login' ), 10, 2 );
		add_action( 'admin_init', array( self::class, 'on_admin' ) );
	}

	/**
	 * Mark the browser that just logged in.
	 *
	 * @param string $login User login (unused).
	 * @param mixed  $user  The user.
	 */
	public static function on_login( $login, $user ): void {
		if ( $user instanceof \WP_User ) {
			self::mark( $user->roles );
		}
	}

	/**
	 * Mark staff browsers already logged in (sessions that started before this feature).
	 */
	public static function on_admin(): void {
		if ( ! self::marked() && is_user_logged_in() ) {
			self::mark( wp_get_current_user()->roles );
		}
	}

	/**
	 * Set the opt-out cookie for an excluded role. Reads no option once the browser is marked.
	 *
	 * @param array<array-key,string> $roles WordPress role IDs.
	 */
	public static function mark( array $roles ): bool {
		if ( ! self::should_mark( $roles ) || headers_sent() ) {
			return false;
		}
		// Not HttpOnly: the bridge reads it on cached pages. Host-only, like the cookie the bridge writes.
		setcookie(
			Eligibility::PRIVACY_COOKIE,
			'off',
			array(
				'expires'  => time() + self::LIFETIME,
				'path'     => '/',
				'secure'   => is_ssl(),
				'httponly' => false,
				'samesite' => 'Lax',
			)
		);
		$_COOKIE[ Eligibility::PRIVACY_COOKIE ] = 'off';
		return true;
	}

	/**
	 * A logged-in excluded role on a browser that is not opted out yet. Guests and measured roles are never marked.
	 *
	 * @param array<array-key,string> $roles WordPress role IDs.
	 */
	public static function should_mark( array $roles ): bool {
		return ! self::marked() && array() !== $roles && ! Eligibility::roles_allowed( $roles );
	}

	/**
	 * Is this browser already opted out?
	 */
	private static function marked(): bool {
		return isset( $_COOKIE[ Eligibility::PRIVACY_COOKIE ] ) && 'off' === $_COOKIE[ Eligibility::PRIVACY_COOKIE ];
	}
}
