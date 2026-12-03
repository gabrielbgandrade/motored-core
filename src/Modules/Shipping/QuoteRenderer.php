<?php
/**
 * Markup of the product shipping button and its options (contract 1.20: `.motored-ship*`).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Plugin-owned semantic markup; the theme styles it through tokens and the public BEM classes.
 *
 * @phpstan-import-type ShipQuote from Quote
 */
final class QuoteRenderer {

	/**
	 * The product-page entry: one button, like the header location trigger. It starts `hidden` and shipping.js shows
	 * it, so a cached page never shows a control that cannot work without JavaScript. Once the visitor's postcode is
	 * known the script quotes it and writes the best option on the button; the click opens the location dialog with
	 * every option for this product (`result()`).
	 *
	 * @param int                                              $product_id Product id.
	 * @param array{name:string,free:bool,benefit:string}|null $pickup     Shop pickup (fixed line under the button).
	 */
	public static function box( int $product_id, ?array $pickup = null ): string {
		$label = __( 'Calculate shipping', 'motored-core' );
		$sub   = __( 'Enter your postcode', 'motored-core' );
		return '<div class="motored-ship" data-motored-ship data-product="' . esc_attr( (string) $product_id ) . '" hidden>'
			. '<button type="button" class="motored-ship__trigger" data-motored-ship-open aria-haspopup="dialog">'
			. '<span class="motored-ship__icon" aria-hidden="true">' . self::icon( 'pin' ) . '</span>'
			. '<span class="motored-ship__text">'
			. '<span class="motored-ship__label" data-empty="' . esc_attr( $label ) . '">' . esc_html( $label ) . '</span>'
			. '<span class="motored-ship__sub" data-empty="' . esc_attr( $sub ) . '">' . esc_html( $sub ) . '</span>'
			. '</span>'
			. '<span class="motored-ship__more">' . esc_html__( 'See options', 'motored-core' ) . '</span>'
			. '<span class="motored-ship__chevron" aria-hidden="true">' . self::icon( 'chevron' ) . '</span>'
			. '</button>'
			. self::pickup_line( $pickup )
			. '</div>';
	}

	/**
	 * Fixed pickup line under the button: "Retiro en local · Gratis" + the shop benefit; with a postcode
	 * shipping.js fills the arrival pill from the quote (or hides the line when that zone has no pickup).
	 *
	 * @param array{name:string,free:bool,benefit:string}|null $pickup Store pickup.
	 */
	private static function pickup_line( ?array $pickup ): string {
		$name    = null !== $pickup ? $pickup['name'] : '';
		$price   = null !== $pickup && $pickup['free'] ? __( 'Free', 'motored-core' ) : '';
		$benefit = null !== $pickup ? $pickup['benefit'] : '';
		return '<p class="motored-ship__pickup" data-motored-ship-pickup' . ( null === $pickup ? ' hidden' : '' ) . '>'
			. '<span class="motored-ship__pickup-icon" aria-hidden="true">' . self::icon( 'store' ) . '</span>'
			. '<span class="motored-ship__pickup-text">'
			. '<span class="motored-ship__pickup-head">'
			. '<span class="motored-ship__pickup-name">' . esc_html( $name ) . '</span> '
			. '<span class="motored-ship__pickup-price"' . ( '' === $price ? ' hidden' : '' ) . '>' . esc_html( $price ) . '</span> '
			. '<span class="motored-ship__eta motored-ship__pickup-eta" hidden></span>'
			. '</span>'
			. '<span class="motored-ship__pickup-detail"' . ( '' === $benefit ? ' hidden' : '' ) . '>' . esc_html( $benefit ) . '</span>'
			. '</span></p>';
	}

	/**
	 * Pickup of the quoted zone for the fixed line, or null when that zone has no pickup.
	 *
	 * @param array $quote Quote.
	 * @phpstan-param ShipQuote $quote
	 * @return array{name:string,price:string,eta:string,when:string,benefit:string}|null
	 */
	public static function pickup( array $quote ): ?array {
		foreach ( $quote['options'] as $option ) {
			if ( $option['pickup'] ) {
				return array(
					'name'    => $option['name'],
					'price'   => $option['free'] ? __( 'Free', 'motored-core' ) : html_entity_decode( wp_strip_all_tags( wc_price( $option['cost'] ) ), ENT_QUOTES, 'UTF-8' ),
					'eta'     => $option['eta'],
					'when'    => $option['when'],
					'benefit' => $option['benefit'],
				);
			}
		}
		return null;
	}

	/**
	 * Every option for the product, shown inside the location dialog.
	 *
	 * @param array $quote Quote.
	 * @phpstan-param ShipQuote $quote
	 */
	public static function result( array $quote ): string {
		$where = 'CP ' . $quote['postcode'] . ( '' !== $quote['state_label'] ? ' · ' . ( 'C' === $quote['state'] ? 'CABA' : $quote['state_label'] ) : '' );
		$head  = '<p class="motored-ship__where"><span>' . esc_html__( 'For this product in', 'motored-core' ) . ' <strong>' . esc_html( $where ) . '</strong></span>'
			. ' <button type="button" class="motored-ship__change" data-motored-location-change>' . esc_html__( 'Change', 'motored-core' ) . '</button></p>';
		if ( array() === $quote['options'] ) {
			return $head . '<p class="motored-ship__empty">' . esc_html__( 'We do not ship to this postcode yet. Check the postcode, or write to us and we will find a way.', 'motored-core' ) . '</p>';
		}
		$items    = '';
		$benefits = array();
		foreach ( $quote['options'] as $option ) {
			$class = 'motored-ship__option' . ( $option['free'] ? ' is-free' : '' ) . ( $option['pickup'] ? ' is-pickup' : '' ) . ( '' !== $option['when'] ? ' is-' . $option['when'] : '' );
			$price = $option['free'] ? esc_html__( 'Free', 'motored-core' ) : wp_kses_post( wc_price( $option['cost'] ) );
			$notes = array();
			if ( '' !== $option['note'] ) {
				$notes[] = esc_html( $option['note'] );
			}
			if ( $option['free_from'] > 0 ) {
				/* translators: %s: order amount, e.g. "$150.000". */
				$notes[] = sprintf( esc_html__( 'Free on orders from %s', 'motored-core' ), wp_kses_post( wc_price( $option['free_from'] ) ) );
			}
			if ( '' !== $option['benefit'] ) {
				$benefits[ $option['benefit'] ] = $option['pickup'];
			}
			$items .= '<li class="' . esc_attr( $class ) . '">'
				. '<span class="motored-ship__icon" aria-hidden="true">' . self::icon( $option['pickup'] ? 'store' : 'truck' ) . '</span>'
				. '<span class="motored-ship__body">'
				. '<span class="motored-ship__head"><span class="motored-ship__name">' . esc_html( $option['name'] ) . '</span> <span class="motored-ship__price">' . $price . '</span></span>'
				. ( '' !== $option['eta'] ? '<span class="motored-ship__eta">' . esc_html( $option['eta'] ) . '</span>' : '' )
				. ( array() !== $notes ? '<span class="motored-ship__hint">' . implode( ' · ', $notes ) . '</span>' : '' )
				. '</span></li>';
		}
		$perks = '';
		if ( array() !== $benefits ) {
			arsort( $benefits ); // Pickup benefits (fitting at the shop) first.
			$link  = Config::perk_url();
			$label = Config::perk_label();
			$perks = '<p class="motored-ship__perk"><span class="motored-ship__icon" aria-hidden="true">' . self::icon( 'tool' ) . '</span>'
				. '<span class="motored-ship__body"><strong class="motored-ship__benefit">' . esc_html( implode( ' · ', array_keys( $benefits ) ) ) . '</strong>'
				. ( '' !== $link ? '<a class="motored-ship__perk-link" href="' . esc_url( $link ) . '">' . esc_html( '' !== $label ? $label : __( 'See how to get there', 'motored-core' ) ) . '</a>' : '' )
				. '</span></p>';
		}
		return $head . '<ul class="motored-ship__list">' . $items . '</ul>' . $perks
			. '<p class="motored-ship__note">' . esc_html__( 'Estimate for this product plus your cart. It is confirmed at checkout.', 'motored-core' ) . '</p>';
	}

	/**
	 * Button text for a quote: the best delivery, then where and the pickup.
	 *
	 * @param array $quote Quote.
	 * @phpstan-param ShipQuote $quote
	 * @return array{label:string,sub:string,when:string,free:bool}
	 */
	public static function trigger( array $quote ): array {
		$where    = 'CP ' . $quote['postcode'] . ( '' !== $quote['state_label'] ? ' · ' . ( 'C' === $quote['state'] ? 'CABA' : $quote['state_label'] ) : '' );
		$delivery = null;
		$pickup   = null;
		foreach ( $quote['options'] as $option ) {
			if ( $option['pickup'] ) {
				$pickup = $pickup ?? $option;
			} else {
				$delivery = $delivery ?? $option;
			}
		}
		$best = $delivery ?? $pickup;
		if ( null === $best ) {
			return array(
				'label' => __( 'No shipping to this postcode yet', 'motored-core' ),
				'sub'   => $where,
				'when'  => '',
				'free'  => false,
			);
		}
		if ( null === $delivery ) {
			$label = $best['free'] ? __( 'Free pickup at our shop', 'motored-core' ) : __( 'Pickup at our shop', 'motored-core' );
		} else {
			/* translators: %s: shipping cost, e.g. "$5.000". */
			$label = $best['free'] ? __( 'Free shipping', 'motored-core' ) : sprintf( __( 'Shipping %s', 'motored-core' ), html_entity_decode( wp_strip_all_tags( wc_price( $best['cost'] ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		return array(
			'label' => '' !== $best['eta'] ? $label . ' · ' . $best['eta'] : $label,
			'sub'   => $where,
			'when'  => $best['when'],
			'free'  => $best['free'],
		);
	}

	/**
	 * Error text inside the result region.
	 *
	 * @param string $message Translated message.
	 */
	public static function error( string $message ): string {
		return '<p class="motored-ship__error">' . esc_html( $message ) . '</p>';
	}

	/**
	 * Public summary sent with the `motored:shipping` event (no amounts of the cart).
	 *
	 * @param array $quote Quote.
	 * @phpstan-param ShipQuote $quote
	 * @return array{postcode:string,state:string,zone:string,free:bool,options:list<array{name:string,free:bool,pickup:bool,eta:string,benefit:string}>}
	 */
	public static function summary( array $quote ): array {
		$options = array();
		$free    = false;
		foreach ( $quote['options'] as $option ) {
			$free      = $free || ( $option['free'] && ! $option['pickup'] );
			$options[] = array(
				'name'    => $option['name'],
				'free'    => $option['free'],
				'pickup'  => $option['pickup'],
				'eta'     => $option['eta'],
				'benefit' => $option['benefit'],
			);
		}
		return array(
			'postcode' => $quote['postcode'],
			'state'    => $quote['state'],
			'zone'     => $quote['zone'],
			'free'     => $free,
			'options'  => $options,
		);
	}

	/**
	 * Outline icons, currentColor.
	 *
	 * @param string $name truck|store|tool|pin|chevron.
	 */
	private static function icon( string $name = 'truck' ): string {
		$paths = array(
			'truck'   => '<path d="M2 6h11v10H2zM13 9h4l3 3v4h-7"/><circle cx="6" cy="17.5" r="1.8"/><circle cx="16.5" cy="17.5" r="1.8"/>',
			'store'   => '<path d="M3 9l1.5-5h15L21 9M3 9h18M3 9v1.5a3 3 0 0 0 6 0 3 3 0 0 0 6 0 3 3 0 0 0 6 0V9M5 13v7h14v-7M10 20v-4h4v4"/>',
			'tool'    => '<path d="M14.7 6.3a4 4 0 0 0-5.3 5.3L3 18l3 3 6.4-6.4a4 4 0 0 0 5.3-5.3l-2.5 2.5-2.6-.6-.6-2.6z"/>',
			'pin'     => '<path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
			'chevron' => '<path d="M9 6l6 6-6 6"/>',
		);
		return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . ( $paths[ $name ] ?? $paths['truck'] ) . '</svg>';
	}
}
