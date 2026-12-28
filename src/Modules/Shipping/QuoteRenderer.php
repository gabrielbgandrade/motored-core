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
	 * Postcode form and empty shells populated exclusively from a product quote.
	 *
	 * @param int $product_id Product id.
	 */
	public static function box( int $product_id ): string {
		$label = __( 'Calculate shipping', 'motored-core' );
		$sub   = __( 'Enter your postcode', 'motored-core' );
		return '<div class="motored-ship" data-motored-ship data-product="' . esc_attr( (string) $product_id ) . '" hidden>'
			. '<form class="motored-ship__form" novalidate>'
			. '<label class="motored-ship__heading" for="motored-ship-pc">' . esc_html( $label ) . '</label>'
			. '<div class="motored-ship__row">'
			. '<input type="text" id="motored-ship-pc" class="motored-ship__postcode" name="postcode" autocomplete="postal-code" inputmode="numeric" maxlength="10" required aria-label="' . esc_attr( $sub ) . '" placeholder="' . esc_attr( $sub ) . '" />'
			. '<button class="motored-ship__calculate" type="submit">' . esc_html__( 'Calculate', 'motored-core' ) . '</button>'
			. '</div></form>'
			. '<p class="motored-ship__status" role="status"></p>'
			. '<div class="motored-ship__results" data-motored-ship-results hidden></div>'
			. '<button type="button" hidden class="motored-ship__trigger" data-motored-ship-open aria-haspopup="dialog">'
			. '<span class="motored-ship__icon" aria-hidden="true">' . self::icon( 'pin' ) . '</span>'
			. '<span class="motored-ship__text">'
			. '<span class="motored-ship__label" data-empty="' . esc_attr( $label ) . '">' . esc_html( $label ) . '</span>'
			. '<span class="motored-ship__sub" data-empty="' . esc_attr( $sub ) . '">' . esc_html( $sub ) . '</span>'
			. '</span>'
			. '<span class="motored-ship__more">' . esc_html__( 'See options', 'motored-core' ) . '</span>'
			. '<span class="motored-ship__chevron" aria-hidden="true">' . self::icon( 'chevron' ) . '</span>'
			. '</button>'
			. '<p class="motored-ship__pickup" data-motored-ship-pickup hidden>'
			. '<span class="motored-ship__pickup-icon" aria-hidden="true">' . self::icon( 'store' ) . '</span>'
			. '<span class="motored-ship__pickup-text">'
			. '<span class="motored-ship__pickup-head">'
			. '<span class="motored-ship__pickup-name"></span> '
			. '<span class="motored-ship__pickup-price"></span> '
			. '<span class="motored-ship__eta motored-ship__pickup-eta" hidden></span>'
			. '</span>'
			. '<span class="motored-ship__pickup-detail"></span>'
			. '</span></p></div>';
	}

	/**
	 * Pickup of the quoted zone for the summary, or null when that zone has no pickup.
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
	 * Every option for the product, shown inside the location dialog and inline product box.
	 * Differentiates the real cart state ("In your cart") from a projected addition ("If you add N more").
	 *
	 * @param array $quote Quote.
	 * @phpstan-param ShipQuote $quote
	 */
	public static function result( array $quote ): string {
		$where = 'CP ' . $quote['postcode'] . ( '' !== $quote['state_label'] ? ' · ' . ( 'C' === $quote['state'] ? 'CABA' : $quote['state_label'] ) : '' );
		$head  = '<p class="motored-ship__where"><span class="motored-ship__dest"><span class="motored-ship__pin" aria-hidden="true">' . self::icon( 'pin' ) . '</span><strong>' . esc_html( $where ) . '</strong></span>'
			. '<button type="button" class="motored-ship__change" data-motored-location-change>' . esc_html__( 'Change', 'motored-core' ) . '</button></p>';
		$mode  = $quote['mode'] ?? 'projected';

		if ( 'cart' === $mode ) {
			$benefits  = array();
			$cart_data = isset( $quote['cart'] ) && is_array( $quote['cart'] ) ? $quote['cart'] : null;
			$resolved  = null !== $cart_data && ! empty( $cart_data['resolved'] );
			$body      = '<div class="motored-ship__section motored-ship__section--cart">';
			$body     .= '<p class="motored-ship__section-title">' . esc_html__( 'In your cart', 'motored-core' ) . '</p>';
			if ( ! $resolved ) {
				$cart_url = isset( $cart_data['cart_url'] ) && is_string( $cart_data['cart_url'] ) ? $cart_data['cart_url'] : '';
				$link     = '' !== $cart_url ? ' <a class="motored-ship__cart-link" href="' . esc_url( $cart_url ) . '">' . esc_html__( 'View cart', 'motored-core' ) . '</a>' : '';
				$body    .= '<p class="motored-ship__empty">' . esc_html__( 'Check your current shipping rate in the cart.', 'motored-core' ) . $link . '</p>';
			} elseif ( array() === $cart_data['options'] ) {
				$body .= '<p class="motored-ship__empty">' . esc_html__( 'We do not ship to this postcode yet. Check the postcode, or write to us and we will find a way.', 'motored-core' ) . '</p>';
			} else {
				$body .= self::options_list( $cart_data['options'], $benefits );
			}
			$body .= '</div>';

			$projected = isset( $quote['projected'] ) && is_array( $quote['projected'] ) ? $quote['projected'] : null;
			if ( null !== $projected && array() !== $projected['options'] ) {
				$proj_qty = max( 1, (int) $projected['qty'] );
				/* translators: %d: quantity of this product to add to the cart. */
				$proj_title = sprintf( _n( 'If you add %d more', 'If you add %d more', $proj_qty, 'motored-core' ), $proj_qty );
				$body      .= '<div class="motored-ship__section motored-ship__section--projected">'
					. '<p class="motored-ship__section-title">' . esc_html( $proj_title ) . '</p>'
					. self::options_list( $projected['options'], $benefits )
					. '</div>';
			}

			return $head . $body . self::perks_html( $benefits )
				. '<p class="motored-ship__note">' . esc_html__( 'Current cart shipping and projection for this product. Confirmed at checkout.', 'motored-core' ) . '</p>';
		}

		if ( array() === $quote['options'] ) {
			return $head . '<p class="motored-ship__empty">' . esc_html__( 'We do not ship to this postcode yet. Check the postcode, or write to us and we will find a way.', 'motored-core' ) . '</p>';
		}
		$benefits = array();
		$list     = self::options_list( $quote['options'], $benefits );
		return $head . $list . self::perks_html( $benefits )
			. '<p class="motored-ship__note">' . esc_html__( 'Estimate for this product. It is confirmed at checkout.', 'motored-core' ) . '</p>';
	}

	/**
	 * Renders a list of shipping options and collects deduplicated zone benefits.
	 *
	 * @param array              $options  Options list.
	 * @param array<string,bool> $benefits Collected benefits (benefit text => pickup flag).
	 * @phpstan-param list<array{id:string,name:string,cost:float,free:bool,pickup:bool,eta:string,when:string,note:string,benefit:string,free_from:float}> $options
	 */
	private static function options_list( array $options, array &$benefits ): string {
		$items = '';
		foreach ( $options as $option ) {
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
				$benefits[ $option['benefit'] ] = ! empty( $benefits[ $option['benefit'] ] ) || $option['pickup'];
			}
			$items .= '<li class="' . esc_attr( $class ) . '">'
				. '<span class="motored-ship__icon" aria-hidden="true">' . self::icon( $option['pickup'] ? 'store' : 'truck' ) . '</span>'
				. '<span class="motored-ship__body">'
				. '<span class="motored-ship__head"><span class="motored-ship__name">' . esc_html( $option['name'] ) . '</span> <span class="motored-ship__price">' . $price . '</span></span>'
				. ( '' !== $option['eta'] ? '<span class="motored-ship__eta">' . esc_html( $option['eta'] ) . '</span>' : '' )
				. ( array() !== $notes ? '<span class="motored-ship__hint">' . implode( ' · ', $notes ) . '</span>' : '' )
				. '</span></li>';
		}
		return '<ul class="motored-ship__list">' . $items . '</ul>';
	}

	/**
	 * Renders deduplicated zone benefits.
	 *
	 * @param array<string,bool> $benefits Benefits map (text => pickup flag).
	 */
	private static function perks_html( array $benefits ): string {
		if ( array() === $benefits ) {
			return '';
		}
		arsort( $benefits ); // Pickup benefits (fitting at the shop) first.
		$link  = Config::perk_url();
		$label = Config::perk_label();
		return '<p class="motored-ship__perk"><span class="motored-ship__icon" aria-hidden="true">' . self::icon( 'tool' ) . '</span>'
			. '<span class="motored-ship__body"><strong class="motored-ship__benefit">' . esc_html( implode( ' · ', array_keys( $benefits ) ) ) . '</strong>'
			. ( '' !== $link ? '<a class="motored-ship__perk-link" href="' . esc_url( $link ) . '">' . esc_html( '' !== $label ? $label : __( 'See how to get there', 'motored-core' ) ) . '</a>' : '' )
			. '</span></p>';
	}

	/**
	 * Button text for a quote: the best delivery, then where and the pickup.
	 * Never promises free shipping when the real cart rate could not be resolved.
	 *
	 * @param array $quote Quote.
	 * @phpstan-param ShipQuote $quote
	 * @return array{label:string,sub:string,when:string,free:bool}
	 */
	public static function trigger( array $quote ): array {
		$where = 'CP ' . $quote['postcode'] . ( '' !== $quote['state_label'] ? ' · ' . ( 'C' === $quote['state'] ? 'CABA' : $quote['state_label'] ) : '' );
		if ( 'cart' === ( $quote['mode'] ?? 'projected' ) && empty( $quote['cart']['resolved'] ) ) {
			return array(
				'label' => __( 'Check shipping in your cart', 'motored-core' ),
				'sub'   => $where,
				'when'  => '',
				'free'  => false,
			);
		}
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
	 * @return array{postcode:string,state:string,zone:string,free:bool,mode:string,options:list<array{name:string,free:bool,pickup:bool,eta:string,benefit:string}>}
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
			'mode'     => $quote['mode'] ?? 'projected',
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
