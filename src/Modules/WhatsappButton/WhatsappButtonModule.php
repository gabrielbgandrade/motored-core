<?php
/**
 * WhatsappButton module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\WhatsappButton;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Floating "Escribinos por WhatsApp" button (wa.me link, no script, no external request). On product pages the
 * message names the product. Off by default; WooCommerce > Settings > Motored > WhatsApp button.
 */
final class WhatsappButtonModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return Config::OPTION_KEY;
	}

	/**
	 * Frontend (button) and admin (settings).
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_frontend() || $context->is_admin();
	}

	/**
	 * Registers hooks only (no I/O).
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$context = new Context();
		if ( $context->is_frontend() ) {
			$button = new ButtonDisplay();
			add_filter( 'motored_whatsapp_url', array( $button, 'link' ), 10, 0 );
			add_action( 'wp_enqueue_scripts', array( $button, 'enqueue' ) );
			add_action( 'wp_footer', array( $button, 'render' ), 20 );
		}
		if ( $context->is_admin() ) {
			SectionRegistry::add( Config::OPTION_KEY, static fn(): string => __( 'WhatsApp button', 'motored-core' ), array( Config::class, 'settings' ), null, 48 );
		}
	}
}
