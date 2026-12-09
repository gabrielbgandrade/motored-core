<?php
/**
 * Opt-in store analytics bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Analytics settings, storefront bridge and commerce tracking.
 */
final class AnalyticsModule implements Module {

	/** Settings section and option key. */
	public const ID = 'analytics';

	/**
	 * Module id.
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * Payment webhooks, order edits and the asynchronous runner also need registration.
	 *
	 * @param Context $context Current request.
	 */
	public function should_load( Context $context ): bool {
		return true;
	}

	/**
	 * Register settings and enabled integrations; each integration owns its own request guards.
	 */
	public function register(): void {
		Options::register_defaults( self::ID, Settings::DEFAULTS );
		$context = new Context();

		if ( $context->is_admin_screen() ) {
			SectionRegistry::add(
				self::ID,
				static fn(): string => __( 'Analytics', 'motored-core' ),
				array( Settings::class, 'fields' ),
				null,
				90,
				'manage_options'
			);
			add_action( 'woocommerce_admin_field_motored_analytics_diagnostic', array( Settings::class, 'render_diagnostic' ) );
			add_action( 'woocommerce_admin_field_motored_analytics_privacy_help', array( Settings::class, 'render_privacy_help' ) );
			add_filter( 'pre_update_option_motored_analytics', array( Settings::class, 'validate_save' ), 10, 2 );
		}

		// Before the enabled check, so staff browsers are already marked when analytics is switched on.
		// Two hooks only (login, wp-admin); no work on storefront requests.
		StaffBrowser::register();

		if ( ! Options::is_enabled( self::ID, 'enabled' ) ) {
			return;
		}

		if ( $context->is_frontend() ) {
			Tracker::register();
		}
		if ( class_exists( WooCommerce::class ) ) {
			WooCommerce::register();
		}
		if ( class_exists( Modules::class ) ) {
			Modules::register();
		}
		if ( class_exists( Transactions::class ) ) {
			Transactions::register();
		}
	}
}
