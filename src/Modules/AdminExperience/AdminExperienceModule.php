<?php
/**
 * AdminExperience module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Simplifies the WordPress admin for running the store: native menu order/titles/visibility, dashboard boxes and
 * toolbar. Presentation only (never authorization, never data); off until explicitly enabled; everything is applied
 * at runtime, so Original mode, switching off, restoring, or deactivating the plugin brings the original admin back.
 * Settings: WooCommerce > Settings > Motored > Admin experience (administrators only).
 */
final class AdminExperienceModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return Config::OPTION_KEY;
	}

	/**
	 * Interactive admin requests only (admin-post included for the restore action): never on the storefront,
	 * REST, AJAX, cron or WP-CLI.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_admin() && ! $context->is_ajax();
	}

	/** Whether the site supplies a fixed layout through its must-use plugin. */
	public static function locked(): bool {
		return array() !== self::policy();
	}

	/**
	 * Site-supplied layout, or no override in standalone installations.
	 *
	 * @return array<string,string>
	 */
	public static function policy(): array {
		return defined( 'MOTORED_ADMIN_EXPERIENCE_POLICY' ) && is_array( MOTORED_ADMIN_EXPERIENCE_POLICY )
			? MOTORED_ADMIN_EXPERIENCE_POLICY
			: array();
	}

	/**
	 * Registers hooks only (no I/O): each callback reads the option itself and returns early when it is off.
	 */
	public function register(): void {
		if ( self::locked() ) {
			// Only this module's interactive requests: reads and proposed updates resolve to the same value.
			$name   = Options::option_name( Config::OPTION_KEY );
			$policy = array( self::class, 'policy' );
			add_filter( 'pre_option_' . $name, $policy, PHP_INT_MAX );
			add_filter( 'pre_update_option_' . $name, $policy, PHP_INT_MAX );
			Options::forget( Config::OPTION_KEY );
		}
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		add_action( 'admin_menu', array( Navigation::class, 'apply' ), Navigation::PRIORITY );
		add_filter( 'custom_menu_order', array( Navigation::class, 'custom_order_enabled' ), Navigation::PRIORITY );
		add_filter( 'menu_order', array( Navigation::class, 'order' ), Navigation::PRIORITY );
		add_action( 'wp_dashboard_setup', array( Dashboard::class, 'apply' ), Dashboard::PRIORITY );
		add_action( 'admin_bar_menu', array( AdminBar::class, 'apply' ), AdminBar::PRIORITY );
		( new AdminExperienceAdmin() )->register();
	}
}
