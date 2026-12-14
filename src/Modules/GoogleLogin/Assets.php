<?php
/**
 * Stylesheet of the Google sign-in storefront pieces.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

/**
 * Enqueued only when a button, card or panel is actually printed. The theme's account lightbox prints in
 * wp_footer: a late style enqueued from there still prints (core prints late styles in the footer and hoists
 * them into the head on classic themes), and the small file is inlined by core.
 */
final class Assets {

	public const STYLE = 'motored-google-login';

	/**
	 * Enqueue the stylesheet once.
	 */
	public static function enqueue(): void {
		if ( wp_style_is( self::STYLE, 'enqueued' ) ) {
			return;
		}
		wp_enqueue_style( self::STYLE, MOTORED_CORE_URL . 'assets/css/google-login.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/google-login.css' ) );
		StorefrontAssets::inline_when_small( self::STYLE, 'assets/css/google-login.css' );
	}
}
