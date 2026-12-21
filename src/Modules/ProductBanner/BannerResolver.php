<?php
/**
 * Which banner a product shows.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\ProductBanner;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules (no WordPress calls) so they are unit tested.
 */
final class BannerResolver {

	/**
	 * The banner to print, or null.
	 *
	 * - Product mode "none": nothing.
	 * - Product mode "own" with a design or an image: the product's banner.
	 * - Otherwise the general banner when it is enabled and has a design or an image.
	 * - A design wins over the image of the same banner (`design_id` > 0 means "print the design").
	 * - A banner whose end date has passed is never shown.
	 *
	 * `design_id` must already be validated by the caller (0 when the post is gone): no WordPress calls here.
	 *
	 * @param array{mode:string,image_id:int,design_id?:int,link:string,until:int,countdown:bool}  $own     Product settings.
	 * @param array{enabled:bool,image_id:int,design_id?:int,link:string,until:int,countdown:bool} $general General settings.
	 * @param int                                                                                  $now     Current Unix time.
	 * @return array{image_id:int,design_id:int,link:string,until:int,countdown:bool}|null
	 */
	public static function resolve( array $own, array $general, int $now ): ?array {
		if ( Config::MODE_NONE === $own['mode'] ) {
			return null;
		}
		$own_design     = (int) ( $own['design_id'] ?? 0 );
		$general_design = (int) ( $general['design_id'] ?? 0 );
		if ( Config::MODE_OWN === $own['mode'] && ( $own_design > 0 || $own['image_id'] > 0 ) ) {
			$banner = $own;
			$design = $own_design;
		} elseif ( $general['enabled'] && ( $general_design > 0 || $general['image_id'] > 0 ) ) {
			$banner = $general;
			$design = $general_design;
		} else {
			return null;
		}
		if ( $banner['until'] > 0 && $banner['until'] <= $now ) {
			return null;
		}
		return array(
			'image_id'  => $banner['image_id'],
			'design_id' => max( 0, $design ),
			'link'      => $banner['link'],
			'until'     => $banner['until'],
			'countdown' => $banner['countdown'] && $banner['until'] > 0,
		);
	}

	/**
	 * Days, hours, minutes and seconds left (never negative).
	 *
	 * @param int $until End timestamp.
	 * @param int $now   Current timestamp.
	 * @return array{d:int,h:int,m:int,s:int}
	 */
	public static function remaining( int $until, int $now ): array {
		$left = max( 0, $until - $now );
		return array(
			'd' => intdiv( $left, 86400 ),
			'h' => intdiv( $left % 86400, 3600 ),
			'm' => intdiv( $left % 3600, 60 ),
			's' => $left % 60,
		);
	}
}
