<?php
/**
 * Where a story's text overlay sits on the slide.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

defined( 'ABSPATH' ) || exit;

/**
 * Closed set of overlay positions, stored as its string value in the stories table (`overlay_pos`).
 */
enum OverlayPosition: string {

	case Top    = 'top';
	case Center = 'center';
	case Bottom = 'bottom';

	/**
	 * Position from untrusted input; anything unknown is the default (bottom).
	 *
	 * @param string $value Raw value.
	 */
	public static function from_input( string $value ): self {
		return self::tryFrom( $value ) ?? self::Bottom;
	}
}
