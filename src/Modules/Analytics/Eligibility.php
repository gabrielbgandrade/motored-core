<?php
/**
 * Checks whether analytics may collect in the current customer request.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Support\Context;

defined( 'ABSPATH' ) || exit;

/**
 * Request privacy checks, shared with order snapshots and the browser's same-origin gate.
 */
final class Eligibility {

	/** Host-only session cookie for signals available only through browser properties. */
	public const PRIVACY_COOKIE = 'motored_analytics_privacy';

	/**
	 * Preview and builder URL markers (also used by the cache-safe bridge).
	 *
	 * @var list<string>
	 */
	public const PREVIEW_KEYS = array(
		'preview',
		'preview_id',
		'preview_nonce',
		'customize_changeset_uuid',
		'customize_messenger_channel',
		'customize_theme',
		'customize_autosaved',
		'wp_theme_preview',
		'elementor-preview',
		'fl_builder',
		'et_fb',
		'vc_editable',
		'ux_builder',
		'uxb_iframe',
	);

	/**
	 * A real visitor request, allowed by configuration, privacy signals, roles and consent.
	 */
	public static function allows(): bool {
		$options = Settings::get();
		$context = new Context();
		if ( ! self::request_allowed( $options, $context ) || ! self::signals_allowed( $options ) ||
			! self::roles_allowed( wp_get_current_user()->roles ) ) {
			return false;
		}

		/**
		 * Whether this visitor may be measured; an integration can opt them out, not override other checks.
		 *
		 * @param bool $allowed Initial consent policy. Must return true to allow analytics.
		 */
		return true === apply_filters( 'motored_analytics_consent', true );
	}

	/**
	 * Site- and request-scoped rules.
	 *
	 * @param array<string,string> $options Settings.
	 * @param Context              $context Current context.
	 */
	private static function request_allowed( array $options, Context $context ): bool {
		return 'yes' === $options['enabled'] && ! $context->is_admin() && ! $context->is_cron() && ! $context->is_cli() &&
			'xmlrpc.php' !== ( $GLOBALS['pagenow'] ?? '' ) &&
			( 'production' === wp_get_environment_type() || 'yes' === $options['nonproduction'] ) &&
			in_array( self::host(), self::domains( $options['domains'] ), true ) &&
			self::is_customer_request( $context ) && self::same_origin() && ! self::preview() && ! self::automated();
	}

	/**
	 * Compare a visitor's or order customer's WP role IDs to the configured exclusions.
	 *
	 * @param array<array-key,string> $roles WordPress role IDs, empty for a guest.
	 */
	public static function roles_allowed( array $roles ): bool {
		$excluded = preg_split( '/[\s,]+/', Settings::get()['excluded_roles'], -1, PREG_SPLIT_NO_EMPTY );
		return array() === array_intersect( false === $excluded ? array() : $excluded, $roles );
	}

	/**
	 * Storefront hostname allowlist. Invalid explicit tokens are ignored, never replaced by a wildcard.
	 *
	 * @param string $configured Space or comma separated hostnames, without ports.
	 * @return list<string>
	 */
	public static function domains( string $configured ): array {
		$home = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( '' === trim( $configured ) ) {
			$configured = is_string( $home ) ? $home : '';
		}
		$domains = preg_split( '/[\s,]+/', strtolower( $configured ), -1, PREG_SPLIT_NO_EMPTY );
		$result  = array();
		foreach ( false === $domains ? array() : $domains as $domain ) {
			if ( strlen( $domain ) <= 253 && preg_match( '/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]*[a-z0-9])?)*\z/', $domain ) ) {
				$result[] = $domain;
			}
		}
		return array_values( array_unique( $result ) );
	}

	/**
	 * Fetch Metadata and Origin must agree with the current site origin if the browser sends them.
	 * For normal top-level GET navigation, cross-site navigation itself is not grounds for exclusion.
	 *
	 * @param bool $strict Require same-origin Fetch Metadata, when present, even for a read-only request.
	 */
	public static function same_origin( bool $strict = false ): bool {
		$site   = self::server( 'HTTP_SEC_FETCH_SITE' );
		$origin = self::server( 'HTTP_ORIGIN' );
		$method = self::server( 'REQUEST_METHOD' );
		if ( '' !== $site && ( $strict || in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true ) ) && 'same-origin' !== $site ) {
			return false;
		}
		return '' === $origin || ( is_ssl() ? 'https://' : 'http://' ) . strtolower( self::server( 'HTTP_HOST' ) ) === $origin;
	}

	/**
	 * Read a scalar server value without coercing malformed data.
	 *
	 * @param string $key Server variable.
	 */
	public static function server( string $key ): string {
		$value = $_SERVER[ $key ] ?? '';
		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	/**
	 * Request hostname without port. Never trust forwarded host headers.
	 */
	private static function host(): string {
		$authority = strtolower( self::server( 'HTTP_HOST' ) );
		return preg_match( '/\A([a-z0-9.-]+)(?::[0-9]{1,5})?\z/', $authority, $match ) ? $match[1] : '';
	}

	/**
	 * Accept ordinary HTML requests, WooCommerce AJAX and customer cart/checkout Store API calls only.
	 *
	 * @param Context $context Request context.
	 */
	private static function is_customer_request( Context $context ): bool {
		$method = self::server( 'REQUEST_METHOD' );
		$path   = wp_parse_url( self::server( 'REQUEST_URI' ), PHP_URL_PATH );
		if ( ! is_string( $path ) || preg_match( '~/(?:wp-admin|wp-login\.php|xmlrpc\.php|wc-api)(?:/|$)~i', $path ) ) {
			return false;
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Context detection only.
		if ( isset( $_GET['wc-api'] ) ) {
			return false;
		}
		if ( $context->is_rest() ) {
			$route = isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] )
				? sanitize_text_field( wp_unslash( $_GET['rest_route'] ) ) : $path;
			return (bool) preg_match( '~/wc/store/v[0-9]+/(?:cart(?:/[a-z-]+)?|checkout)/?$~D', $route );
		}
		if ( $context->is_ajax() ) {
			return isset( $_GET['wc-ajax'] ) && ! wp_doing_ajax() && in_array( $method, array( 'GET', 'POST' ), true );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		return in_array( $method, array( 'GET', 'POST' ), true );
	}

	/**
	 * Never collect when rendering previews, embeds or builders.
	 */
	private static function preview(): bool {
		foreach ( self::PREVIEW_KEYS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only.
			if ( isset( $_GET[ $key ] ) ) {
				return true;
			}
		}
		return is_customize_preview() || ( did_action( 'wp' ) && ( is_preview() || is_embed() ) );
	}

	/**
	 * Filter common bots, browser automation and prefetch/prerender requests.
	 */
	private static function automated(): bool {
		$agent = self::server( 'HTTP_USER_AGENT' );
		return '' === $agent ||
			(bool) preg_match( '/bot\b|crawler|spider|headless|lighthouse|pagespeed|pingdom|uptime|monitor|curl\/|wget\/|python-requests|playwright|selenium|phantomjs/i', $agent ) ||
			(bool) preg_match( '/prefetch|prerender|preview/i', self::server( 'HTTP_SEC_PURPOSE' ) . ' ' . self::server( 'HTTP_PURPOSE' ) );
	}

	/**
	 * Honor header signals even when the browser does not expose them to JavaScript.
	 *
	 * @param array<string,string> $options Settings.
	 */
	private static function signals_allowed( array $options ): bool {
		$cookie = isset( $_COOKIE[ self::PRIVACY_COOKIE ] ) && is_string( $_COOKIE[ self::PRIVACY_COOKIE ] )
			? sanitize_text_field( wp_unslash( $_COOKIE[ self::PRIVACY_COOKIE ] ) ) : '';
		return 'off' !== $cookie && ! ( 'yes' === $options['respect_dnt'] &&
				( in_array( strtolower( self::server( 'HTTP_DNT' ) ), array( '1', 'yes' ), true ) || in_array( $cookie, array( 'dnt', 'both' ), true ) ) ) &&
			! ( 'yes' === $options['respect_gpc'] &&
				( '1' === self::server( 'HTTP_SEC_GPC' ) || in_array( $cookie, array( 'gpc', 'both' ), true ) ) );
	}
}
