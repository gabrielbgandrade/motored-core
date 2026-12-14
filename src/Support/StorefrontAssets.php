<?php
/**
 * Shared storefront CSS and browser helpers.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Loads the shared assets when a storefront feature needs them.
 */
final class StorefrontAssets {

	public const HANDLE_COMPAT_CSS = 'motored-compat';
	public const HANDLE_GARAGE_CSS = 'motored-compat-garage';
	public const HANDLE_UI         = 'motored-ui';

	/**
	 * The one close icon of every storefront dialog, drawer and floating box (thin X, currentColor), so all of them
	 * close the same way. Static markup: print it as is.
	 */
	public const CLOSE_ICON = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg>';

	/**
	 * Enqueues the shared compat stylesheet (design tokens + Compatibility/Mi Garage components).
	 */
	public static function enqueue_compat_css(): void {
		if ( wp_style_is( self::HANDLE_COMPAT_CSS, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style(
			self::HANDLE_COMPAT_CSS,
			MOTORED_CORE_URL . 'assets/css/compat.css',
			array(),
			Assets::version( 'assets/css/compat.css' )
		);
		self::inline_when_small( self::HANDLE_COMPAT_CSS, 'assets/css/compat.css' );
		$accent = (string) sanitize_hex_color( (string) apply_filters( 'motored_storefront_accent', '' ) );
		if ( '' !== $accent ) {
			// Zero specificity (:where): a theme that sets the token on :root always wins, whatever the load order.
			wp_add_inline_style( self::HANDLE_COMPAT_CSS, ':where(:root){--motored-accent-color:' . $accent . ';}' );
		}
	}

	/**
	 * Enqueues the Mi Garage page / dialog styles (split from compat.css), so pages without a garage skip them. The
	 * header trigger enqueues them while the page renders: core then inlines them (wp_maybe_inline_styles() on
	 * wp_footer) and, on classic themes, hoists the late styles into <head> (wp_hoist_late_printed_styles()), so the
	 * drawer costs no extra render-blocking request.
	 */
	public static function enqueue_garage_css(): void {
		self::enqueue_compat_css();
		if ( wp_style_is( self::HANDLE_GARAGE_CSS, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style(
			self::HANDLE_GARAGE_CSS,
			MOTORED_CORE_URL . 'assets/css/compat-garage.css',
			array( self::HANDLE_COMPAT_CSS ),
			Assets::version( 'assets/css/compat-garage.css' )
		);
		self::inline_when_small( self::HANDLE_GARAGE_CSS, 'assets/css/compat-garage.css' );
	}

	/**
	 * Lets WordPress print a small stylesheet inline instead of as one more render-blocking request: core's
	 * wp_maybe_inline_styles() inlines styles that declare a `path`, smallest first, up to `styles_inline_size_limit`
	 * (40 KB) per head / footer. Larger files simply stay a normal <link>.
	 *
	 * @param string $handle   Enqueued style handle.
	 * @param string $relative Path from the plugin root (e.g. assets/css/shipping.css).
	 */
	public static function inline_when_small( string $handle, string $relative ): void {
		if ( function_exists( 'wp_style_add_data' ) && defined( 'MOTORED_CORE_PATH' ) ) {
			wp_style_add_data( $handle, 'path', MOTORED_CORE_PATH . $relative );
		}
	}

	/**
	 * Enqueues the shared vanilla helpers (cascade, text normalization, optional analytics events).
	 */
	public static function enqueue_ui_js(): void {
		if ( wp_script_is( self::HANDLE_UI, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE_UI,
			MOTORED_CORE_URL . 'assets/js/motored-ui.js',
			array(),
			Assets::version( 'assets/js/motored-ui.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}
}
