<?php
/**
 * Storefront: the banner at the top of the product summary.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\ProductBanner;

defined( 'ABSPATH' ) || exit;

/**
 * Prints `.motored-promo-banner` (contract 1.10). The image is printed at full size so animated GIFs keep
 * their animation (resized GIFs lose it). A designed banner (2.11, `motored_banner` post) prints its builder output
 * instead of the image. Assets load only when a banner is printed.
 */
final class BannerDisplay {

	public const STYLE_HANDLE  = 'motored-product-banner';
	public const SCRIPT_HANDLE = 'motored-product-banner';

	/**
	 * Hook callback.
	 */
	public function render(): void {
		$product = $GLOBALS['product'] ?? null;
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
		echo $this->html( $product );
	}

	/**
	 * Banner markup for a product ('' when none applies).
	 *
	 * @param \WC_Product $product Product.
	 */
	public function html( \WC_Product $product ): string {
		// A page builder editing a designed banner on this product page (UX Builder through the theme) shows it
		// whatever the product's mode, dates or the general switch say, so it can be edited in place.
		$preview = (int) apply_filters( 'motored_product_banner_preview', 0, $product );
		if ( $preview > 0 && BannerPostType::exists( $preview ) && current_user_can( 'edit_post', $preview ) ) {
			$settings = Config::design_settings( $preview );
			$live     = $settings['countdown'] && $settings['until'] > time();
			return $this->design_html( $preview, $live ? $this->countdown_with_script( $settings['until'] ) : '' );
		}

		$own     = Config::own( $product );
		$general = Config::general();
		// Only the designs that can win are checked (one cached post lookup each).
		$own['design_id']     = Config::MODE_OWN === $own['mode'] && BannerPostType::exists( $own['design_id'] ) ? $own['design_id'] : 0;
		$general['design_id'] = Config::MODE_NONE !== $own['mode'] && $general['enabled'] && BannerPostType::exists( $general['design_id'] ) ? $general['design_id'] : 0;
		$banner               = BannerResolver::resolve( $own, $general, time() );
		if ( null === $banner ) {
			return '';
		}
		if ( $banner['design_id'] > 0 ) {
			return $this->design_html( $banner['design_id'], $banner['countdown'] ? $this->countdown_with_script( $banner['until'] ) : '' );
		}
		$src = wp_get_attachment_image_url( $banner['image_id'], 'full' );
		if ( ! is_string( $src ) || '' === $src ) {
			return '';
		}
		$meta = wp_get_attachment_metadata( $banner['image_id'] );
		$alt  = get_post_meta( $banner['image_id'], '_wp_attachment_image_alt', true );
		$img  = sprintf(
			'<img class="motored-promo-banner__img" src="%1$s" alt="%2$s"%3$s decoding="async" />',
			esc_url( $src ),
			esc_attr( is_string( $alt ) ? $alt : '' ),
			is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] )
				? ' width="' . (int) $meta['width'] . '" height="' . (int) $meta['height'] . '"'
				: ''
		);
		if ( '' !== $banner['link'] ) {
			$img = '<a class="motored-promo-banner__link" href="' . esc_url( $banner['link'] ) . '">' . $img . '</a>';
		}

		self::enqueue_style();
		$countdown = $banner['countdown'] ? $this->countdown_with_script( $banner['until'] ) : '';
		return '<div class="motored-promo-banner">' . $img . $countdown . '</div>';
	}

	/**
	 * A designed banner (`motored_banner` post, contract 2.11): its builder output inside `__design`. Its links live in
	 * the design itself (the box link only wraps image banners: links cannot nest).
	 *
	 * @param int    $design_id Designed banner post.
	 * @param string $countdown Countdown markup ('' for none).
	 */
	private function design_html( int $design_id, string $countdown ): string {
		$inner = BannerPostType::render( $design_id );
		if ( '' === $inner ) {
			return '';
		}
		self::enqueue_style();
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Builder output of a post only product editors can write, rendered like post content.
		return '<div class="motored-promo-banner motored-promo-banner--design"><div class="motored-promo-banner__design">' . $inner . '</div>' . $countdown . '</div>';
	}

	/**
	 * Structural stylesheet (inlined when small).
	 */
	private static function enqueue_style(): void {
		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/product-banner.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/product-banner.css' ) );
		\Motored\Core\Support\StorefrontAssets::inline_when_small( self::STYLE_HANDLE, 'assets/css/product-banner.css' );
	}

	/**
	 * Countdown markup plus its ticking script.
	 *
	 * @param int $until End timestamp.
	 */
	private function countdown_with_script( int $until ): string {
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MOTORED_CORE_URL . 'assets/js/product-banner.js',
			array(),
			\Motored\Core\Support\Assets::version( 'assets/js/product-banner.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		return $this->countdown( $until );
	}

	/**
	 * "Termina en 01d : 10h : 41m : 15s"; product-banner.js keeps it ticking and hides the banner at zero.
	 *
	 * @param int $until End timestamp.
	 */
	private function countdown( int $until ): string {
		$left  = BannerResolver::remaining( $until, time() );
		$units = array(
			'd' => _x( 'd', 'countdown days', 'motored-core' ),
			'h' => _x( 'h', 'countdown hours', 'motored-core' ),
			'm' => _x( 'm', 'countdown minutes', 'motored-core' ),
			's' => _x( 's', 'countdown seconds', 'motored-core' ),
		);
		$out   = '';
		foreach ( $units as $key => $label ) {
			$out .= '<span class="motored-promo-banner__unit"><span class="motored-promo-banner__num" data-u="' . esc_attr( $key ) . '">'
				. esc_html( str_pad( (string) $left[ $key ], 2, '0', STR_PAD_LEFT ) ) . '</span><span class="motored-promo-banner__lbl">' . esc_html( $label ) . '</span></span>';
		}
		return '<p class="motored-promo-banner__countdown" data-motored-countdown="' . esc_attr( (string) ( $until * 1000 ) ) . '">'
			. '<span class="motored-promo-banner__ends">' . esc_html__( 'Ends in', 'motored-core' ) . '</span> ' . $out . '</p>';
	}
}
