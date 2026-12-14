<?php
/**
 * Storefront: the floating WhatsApp button.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\WhatsappButton;

defined( 'ABSPATH' ) || exit;

/**
 * Prints `a.motored-wa` (contract 1.13) at the end of the page. No script: a plain wa.me link.
 */
final class ButtonDisplay {

	public const HANDLE = 'motored-whatsapp';

	/**
	 * Link computed once per request (enqueue and render both ask).
	 *
	 * @var string|null
	 */
	private ?string $link = null;

	/**
	 * Link for the current page, or '' when the button does not show here.
	 */
	public function link(): string {
		if ( null === $this->link ) {
			$this->link = $this->build_link();
		}
		return $this->link;
	}

	/**
	 * Builds the link for the current page.
	 */
	private function build_link(): string {
		if ( ! Config::on( 'enabled' ) || is_admin() ) {
			return '';
		}
		if ( Config::on( 'hide_on_checkout' ) && function_exists( 'is_checkout' ) && ( is_checkout() || is_cart() ) ) {
			return '';
		}
		$product = function_exists( 'is_product' ) && is_product() ? wc_get_product( get_queried_object_id() ) : null;
		if ( $product instanceof \WC_Product ) {
			$message = Config::message( Config::get( 'product_message' ), $product->get_name(), (string) get_permalink( $product->get_id() ) );
		} else {
			$message = Config::message( Config::get( 'message' ), '', '' );
		}
		return Config::link( Config::get( 'phone' ), $message );
	}

	/**
	 * Structural CSS only where the button prints.
	 */
	public function enqueue(): void {
		if ( '' !== $this->link() ) {
			wp_enqueue_style( self::HANDLE, MOTORED_CORE_URL . 'assets/css/whatsapp-button.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/whatsapp-button.css' ) );
			\Motored\Core\Support\StorefrontAssets::inline_when_small( self::HANDLE, 'assets/css/whatsapp-button.css' );
		}
	}

	/**
	 * Renders the link in the page footer.
	 */
	public function render(): void {
		$link = $this->link();
		if ( '' === $link ) {
			return;
		}
		$label    = Config::get( 'label' );
		$position = 'left' === Config::get( 'position' ) ? 'left' : 'right';
		printf(
			'<a class="motored-wa motored-wa--%1$s" href="%2$s" target="_blank" rel="noopener" aria-label="%3$s"><span class="motored-wa__icon" aria-hidden="true">%4$s</span>%5$s</a>',
			esc_attr( $position ),
			esc_url( $link ),
			esc_attr__( 'Write to us on WhatsApp', 'motored-core' ),
			self::icon(), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG.
			'' !== $label ? '<span class="motored-wa__label">' . esc_html( $label ) . '</span>' : ''
		);
	}

	/**
	 * The WhatsApp glyph (single path, currentColor).
	 */
	private static function icon(): string {
		return '<svg viewBox="0 0 32 32" width="28" height="28" focusable="false"><path fill="currentColor" d="M16.04 3C9 3 3.3 8.67 3.3 15.67c0 2.24.6 4.43 1.73 6.36L3.2 29l7.17-1.87a12.8 12.8 0 0 0 5.67 1.33h.01c7.03 0 12.75-5.67 12.75-12.67S23.08 3 16.04 3Zm0 23.2h-.01a10.6 10.6 0 0 1-5.39-1.47l-.39-.23-4.25 1.11 1.13-4.13-.25-.42a10.42 10.42 0 0 1-1.61-5.6c0-5.8 4.75-10.52 10.6-10.52 5.84 0 10.6 4.72 10.6 10.53 0 5.8-4.76 10.53-10.43 10.53Zm5.81-7.88c-.32-.16-1.89-.93-2.18-1.03-.29-.11-.5-.16-.72.16-.21.32-.82 1.03-1.01 1.24-.18.21-.37.24-.69.08-.32-.16-1.35-.5-2.57-1.58-.95-.84-1.59-1.88-1.78-2.2-.19-.32-.02-.49.14-.65.14-.14.32-.37.48-.56.16-.18.21-.32.32-.53.1-.21.05-.4-.03-.56-.08-.16-.72-1.72-.98-2.36-.26-.62-.53-.53-.72-.54h-.61c-.21 0-.56.08-.85.4-.29.32-1.12 1.09-1.12 2.65s1.15 3.07 1.31 3.29c.16.21 2.26 3.44 5.47 4.83.77.33 1.36.52 1.83.67.77.24 1.47.21 2.02.13.62-.09 1.89-.77 2.16-1.51.27-.74.27-1.38.19-1.51-.08-.13-.29-.21-.61-.37Z"/></svg>';
	}
}
