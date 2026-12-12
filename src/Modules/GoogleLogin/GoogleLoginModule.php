<?php
/**
 * Google sign-in module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * "Continue with Google" (OAuth 2.0 Authorization Code + PKCE, OpenID Connect). Registers hooks only (no I/O):
 * REST routes in REST requests, the settings section in admin, the buttons in storefront requests. No table,
 * no schedule, no asset outside the pages that print a button. The token exchange is the only external HTTP call and
 * runs inside the callback the customer triggered.
 */
final class GoogleLoginModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return Config::OPTION_KEY;
	}

	/**
	 * Public pages (buttons), REST (routes) and admin (settings). Not cron, CLI or admin-ajax / wc-ajax.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_frontend() || $context->is_rest() || $context->is_admin();
	}

	/**
	 * Registers hooks only.
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );

		$context = new Context();
		if ( $context->is_rest() ) {
			add_action( 'rest_api_init', array( new OAuthController(), 'register_routes' ) );
		}
		if ( $context->is_admin() ) {
			( new GoogleAdmin() )->register();
		}
		// The storefront part (buttons, notices, My Account) lives in its own class.
		if ( $context->is_frontend() ) {
			( new Storefront() )->register();
		}
	}
}
