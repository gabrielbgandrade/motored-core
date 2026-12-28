<?php
/**
 * Free-shipping progress bar derived strictly from WooCommerce shipping zones and rates.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Integration\WooCommerce\ShippingHooks;

defined( 'ABSPATH' ) || exit;

/**
 * Pure threshold/progress evaluation + live cart adapter. Zero hardcoded amounts and zero new settings:
 * WooCommerce owns the zone, method instance, minimum, comparison basis, taxes and coupons.
 *
 * @phpstan-type ProgressCandidate array{id:string,label:string,threshold:float,eligible:float,chosen:bool}
 * @phpstan-type ProgressState array{status:'hidden'|'no_postcode'|'progress'|'achieved',method_label:string,qualifier:string,threshold:float,eligible:float,remaining:float,percent:float,message:string,percent_label:string}
 */
final class FreeShippingProgress {

	/**
	 * Pure calculation of the free-shipping progress state.
	 *
	 * @param bool        $has_postcode               Whether a destination postcode is set.
	 * @param int         $package_count              Number of calculated shipping packages.
	 * @param bool        $all_packages_free_delivery True only when every package has a confirmed free delivery rate.
	 * @param string|null $confirmed_free_label       Label of the confirmed free non-pickup delivery rate, or null.
	 * @param array       $candidates                 Eligible paid delivery or free-shipping thresholds.
	 * @param int         $decimals                   Currency decimal places.
	 * @phpstan-param list<ProgressCandidate> $candidates
	 * @return ProgressState
	 */
	public static function evaluate(
		bool $has_postcode,
		int $package_count,
		bool $all_packages_free_delivery,
		?string $confirmed_free_label,
		array $candidates,
		int $decimals = 2
	): array {
		$decimals = max( 0, min( 4, $decimals ) );
		if ( ! $has_postcode ) {
			return array(
				'status'        => 'no_postcode',
				'method_label'  => '',
				'qualifier'     => '',
				'threshold'     => 0.0,
				'eligible'      => 0.0,
				'remaining'     => 0.0,
				'percent'       => 0.0,
				'message'       => __( 'Calculate shipping to see if you qualify for free shipping.', 'motored-core' ),
				'percent_label' => '0%',
			);
		}

		if ( $package_count > 1 ) {
			if ( $all_packages_free_delivery && null !== $confirmed_free_label ) {
				return self::achieved_state( $confirmed_free_label );
			}
			return self::hidden_state();
		}

		if ( null !== $confirmed_free_label ) {
			return self::achieved_state( $confirmed_free_label );
		}

		$picked = null;
		foreach ( $candidates as $candidate ) {
			if ( $candidate['threshold'] <= 0.0 ) {
				continue;
			}
			if ( $candidate['chosen'] ) {
				$picked = $candidate;
				break;
			}
			if ( null === $picked || $candidate['threshold'] < $picked['threshold'] ) {
				$picked = $candidate;
			}
		}

		if ( null === $picked ) {
			return self::hidden_state();
		}

		$threshold = round( $picked['threshold'], $decimals );
		$eligible  = max( 0.0, round( $picked['eligible'], $decimals ) );
		$remaining = max( 0.0, round( $threshold - $eligible, $decimals ) );

		// Fail-closed: if the eligible amount appears to meet the minimum yet WooCommerce did not confirm
		// a free delivery rate (e.g. an extra condition, class rule or coupon is pending), promise nothing.
		if ( $remaining <= 0.0 ) {
			return self::hidden_state();
		}

		$raw_pct   = $threshold > 0.0 ? ( $eligible / $threshold ) * 100.0 : 0.0;
		$percent   = min( 99.99, max( 0.0, round( $raw_pct, 2 ) ) );
		$qualifier = self::method_qualifier( $picked['label'] );
		$money     = self::money_text( $remaining );

		$message = '' !== $qualifier
			/* translators: 1: missing amount e.g. "$ 17.800", 2: shipping method qualifier e.g. "Flex". */
			? sprintf( __( 'Add %1$s more to get free %2$s shipping', 'motored-core' ), $money, $qualifier )
			/* translators: %s: missing amount e.g. "$ 17.800". */
			: sprintf( __( 'Add %s more to get free shipping', 'motored-core' ), $money );

		return array(
			'status'        => 'progress',
			'method_label'  => $picked['label'],
			'qualifier'     => $qualifier,
			'threshold'     => $threshold,
			'eligible'      => $eligible,
			'remaining'     => $remaining,
			'percent'       => $percent,
			'message'       => $message,
			'percent_label' => self::format_percent( $percent ),
		);
	}

	/**
	 * Resolves the progress state for the current WooCommerce cart (never mutates chosen shipping methods).
	 *
	 * @return ProgressState
	 */
	public static function from_cart(): array {
		if ( ! Config::enabled() || ! function_exists( 'WC' ) || ! is_object( WC() ) ) {
			return self::hidden_state();
		}
		$cart = WC()->cart;
		if ( ! $cart instanceof \WC_Cart || $cart->is_empty() || ! $cart->needs_shipping() ) {
			return self::hidden_state();
		}

		$postcode = ShippingHooks::customer_postcode();
		if ( '' === $postcode ) {
			return self::evaluate( false, 0, false, null, array() );
		}

		$shipping = WC()->shipping();
		if ( ! is_object( $shipping ) ) {
			return self::hidden_state();
		}
		$packages = $shipping->get_packages();
		if ( ! is_array( $packages ) || array() === $packages ) {
			$cart_packages = $cart->get_shipping_packages();
			if ( ! is_array( $cart_packages ) || array() === $cart_packages ) {
				return self::hidden_state();
			}
			$packages = $shipping->calculate_shipping( $cart_packages );
		}
		if ( ! is_array( $packages ) || array() === $packages ) {
			return self::hidden_state();
		}

		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$chosen   = self::chosen_methods();
		$pkg_cnt  = count( $packages );

		if ( $pkg_cnt > 1 ) {
			$all_free    = true;
			$first_label = null;
			foreach ( array_values( $packages ) as $i => $pkg ) {
				$free_label = is_array( $pkg ) ? self::confirmed_free_delivery( $pkg, $chosen[ $i ] ?? '' ) : null;
				if ( null === $free_label ) {
					$all_free = false;
					break;
				}
				if ( null === $first_label ) {
					$first_label = $free_label;
				}
			}
			return self::evaluate( true, $pkg_cnt, $all_free, $first_label, array(), $decimals );
		}

		$pkg = reset( $packages );
		if ( ! is_array( $pkg ) ) {
			return self::hidden_state();
		}
		$chosen_id  = $chosen[0] ?? '';
		$free_label = self::confirmed_free_delivery( $pkg, $chosen_id );
		if ( null !== $free_label ) {
			return self::evaluate( true, 1, true, $free_label, array(), $decimals );
		}

		$amount_after    = Quote::cart_amount();
		$subtotal_before = (float) $cart->get_displayed_subtotal();
		$has_free_coupon = self::has_free_shipping_coupon( $cart );
		$candidates      = self::collect_candidates( $pkg, $chosen_id, $amount_after, $subtotal_before, $has_free_coupon );

		return self::evaluate( true, 1, false, null, $candidates, $decimals );
	}

	/**
	 * Renders the cart progress bar (`woocommerce_before_cart_totals`).
	 */
	public function render_cart(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render().
		echo $this->render( 'cart' );
	}

	/**
	 * Renders the mini-cart progress bar (`woocommerce_widget_shopping_cart_before_buttons`).
	 */
	public function render_mini(): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render().
		echo $this->render( 'mini' );
	}

	/**
	 * Renders the discrete single-line checkout progress row (`woocommerce_review_order_after_shipping`).
	 */
	public function render_checkout_row(): void {
		$html = $this->render( 'checkout' );
		if ( '' === $html ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render().
		echo '<tr class="motored-ship-progress-row"><td colspan="2">' . $html . '</td></tr>';
	}

	/**
	 * Persistent polite live region printed outside WooCommerce's replaced checkout fragments.
	 */
	public function render_checkout_live(): void {
		echo '<div class="motored-ship-progress__live" data-motored-ship-progress-live role="status" aria-live="polite" aria-atomic="true"></div>';
	}

	/**
	 * Unified renderer for cart, mini-cart and checkout contexts.
	 *
	 * @param string $context cart|mini|checkout.
	 */
	public function render( string $context ): string {
		$state = self::from_cart();
		if ( 'hidden' === $state['status'] ) {
			return '';
		}
		// Checkout already asks for the postcode inside the shipping row (.motored-ship-ask).
		if ( 'checkout' === $context && 'no_postcode' === $state['status'] ) {
			return '';
		}

		if ( 'cart' === $context || 'mini' === $context ) {
			Location::enqueue();
		}

		$status  = $state['status'];
		$msg     = $state['message'];
		$classes = 'motored-ship-progress motored-ship-progress--' . $context . ' is-' . $status;
		$icon    = 'achieved' === $status ? self::icon( 'check' ) : ( 'no_postcode' === $status ? self::icon( 'pin' ) : self::icon( 'truck' ) );

		if ( 'checkout' === $context ) {
			return sprintf(
				'<p class="%1$s" data-motored-ship-progress="checkout" data-motored-ship-progress-msg="%2$s"><span class="motored-ship-progress__icon" aria-hidden="true">%3$s</span><span class="motored-ship-progress__msg">%4$s</span></p>',
				esc_attr( $classes ),
				esc_attr( $msg ),
				$icon,
				esc_html( $msg )
			);
		}

		if ( 'no_postcode' === $status ) {
			return sprintf(
				'<div class="%1$s" data-motored-ship-progress="%2$s" data-motored-ship-progress-msg="%3$s">'
				. '<p class="motored-ship-progress__head"><span class="motored-ship-progress__icon" aria-hidden="true">%4$s</span><span class="motored-ship-progress__msg">%5$s</span></p>'
				. '<button type="button" class="motored-ship-progress__action" data-motored-location-open>%6$s</button>'
				. '</div>',
				esc_attr( $classes ),
				esc_attr( $context ),
				esc_attr( $msg ),
				$icon,
				esc_html( $msg ),
				esc_html__( 'Calculate shipping', 'motored-core' )
			);
		}

		$value = number_format( $state['percent'], 2, '.', '' );
		return sprintf(
			'<div class="%1$s" data-motored-ship-progress="%2$s" data-motored-ship-progress-msg="%3$s">'
			. '<p class="motored-ship-progress__head"><span class="motored-ship-progress__icon" aria-hidden="true">%4$s</span><span class="motored-ship-progress__msg">%5$s</span><span class="motored-ship-progress__pct">%6$s</span></p>'
			. '<div class="motored-ship-progress__track" role="progressbar" aria-label="%7$s" aria-valuemin="0" aria-valuemax="100" aria-valuenow="%8$s" aria-valuetext="%9$s">'
			. '<span class="motored-ship-progress__fill" style="--motored-progress:%8$s%%"></span>'
			. '</div></div>',
			esc_attr( $classes ),
			esc_attr( $context ),
			esc_attr( $msg ),
			$icon,
			esc_html( $msg ),
			esc_html( $state['percent_label'] ),
			esc_attr__( 'Free shipping progress', 'motored-core' ),
			esc_attr( $value ),
			esc_attr( $state['percent_label'] . ' · ' . $msg )
		);
	}

	/**
	 * Strips generic "Envío " prefix so Spanish copy reads naturally ("envío Flex gratis").
	 *
	 * @param string $label Shipping method title or rate label.
	 */
	public static function method_qualifier( string $label ): string {
		$clean = trim( (string) preg_replace( '/\s+/', ' ', $label ) );
		if ( '' === $clean ) {
			return '';
		}
		if ( 1 === preg_match( '/^(?:env[ií]o\s+gratis|free\s+shipping)$/iu', $clean ) ) {
			return '';
		}
		$stripped = preg_replace( '/^env[ií]o\s+/iu', '', $clean );
		return is_string( $stripped ) ? trim( $stripped ) : $clean;
	}

	/**
	 * Collects eligible thresholds from the package's paid flat rates and the zone's free-shipping methods.
	 *
	 * @param array<string,mixed> $pkg             Shipping package with `rates`.
	 * @param string              $chosen_id       Currently chosen rate id (never mutated).
	 * @param float               $amount_after    Subtotal after discounts (no shipping, no fees).
	 * @param float               $subtotal_before Subtotal before discounts (no shipping, no fees).
	 * @param bool                $has_free_coupon Whether a valid free-shipping coupon is applied.
	 * @return list<ProgressCandidate>
	 */
	private static function collect_candidates(
		array $pkg,
		string $chosen_id,
		float $amount_after,
		float $subtotal_before,
		bool $has_free_coupon
	): array {
		$candidates = array();
		$rates      = isset( $pkg['rates'] ) && is_array( $pkg['rates'] ) ? $pkg['rates'] : array();
		foreach ( $rates as $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			if ( 'flat_rate' !== $rate->get_method_id() ) {
				continue;
			}
			$settings = ShippingHooks::settings_by_instance( (int) $rate->get_instance_id() );
			$from     = RateRules::free_from( $settings );
			if ( $from <= 0.0 ) {
				continue;
			}
			$id           = (string) $rate->get_id();
			$candidates[] = array(
				'id'        => $id,
				'label'     => (string) $rate->get_label(),
				'threshold' => $from,
				'eligible'  => $amount_after,
				'chosen'    => '' !== $chosen_id && $id === $chosen_id,
			);
		}

		$zone = ShippingHooks::zone_for( $pkg );
		foreach ( null !== $zone ? ShippingHooks::zone_methods( $zone ) : array() as $method ) {
			if ( 'free_shipping' !== $method->id ) {
				continue;
			}
			$settings = ShippingHooks::instance_settings( $method );
			$requires = isset( $settings['requires'] ) && is_string( $settings['requires'] ) ? $settings['requires'] : '';
			$min      = RateRules::money( $settings['min_amount'] ?? '' );
			if ( $min <= 0.0 || 'coupon' === $requires ) {
				continue;
			}
			// Mandatory coupon missing: reaching the minimum alone is never enough.
			if ( 'both' === $requires && ! $has_free_coupon ) {
				continue;
			}
			if ( ! in_array( $requires, array( 'min_amount', 'either', 'both' ), true ) ) {
				continue;
			}
			$eligible     = 'yes' === ( $settings['ignore_discounts'] ?? '' ) ? $subtotal_before : $amount_after;
			$candidates[] = array(
				'id'        => $method->id . ':' . $method->get_instance_id(),
				'label'     => (string) $method->get_title(),
				'threshold' => $min,
				'eligible'  => $eligible,
				'chosen'    => false,
			);
		}

		return $candidates;
	}

	/**
	 * Returns the label of a WooCommerce-confirmed free non-pickup delivery rate in a package, or null.
	 * Local pickup NEVER counts as free shipping.
	 *
	 * @param array<string,mixed> $pkg       Package with `rates`.
	 * @param string              $chosen_id Chosen rate id (preferred when it is a free delivery rate).
	 */
	private static function confirmed_free_delivery( array $pkg, string $chosen_id ): ?string {
		$rates = isset( $pkg['rates'] ) && is_array( $pkg['rates'] ) ? $pkg['rates'] : array();
		$first = null;
		foreach ( $rates as $rate ) {
			if ( ! $rate instanceof \WC_Shipping_Rate ) {
				continue;
			}
			$id = (string) $rate->get_id();
			if ( PickupCheckout::is_pickup( array( $id ) ) ) {
				continue;
			}
			$total_cost = (float) $rate->get_cost() + (float) array_sum( (array) $rate->get_taxes() );
			if ( $total_cost > 0.0 ) {
				continue;
			}
			$label = (string) $rate->get_label();
			if ( '' !== $chosen_id && $id === $chosen_id ) {
				return $label;
			}
			if ( null === $first ) {
				$first = $label;
			}
		}
		return $first;
	}

	/**
	 * Whether the cart has a valid free-shipping coupon applied.
	 *
	 * @param \WC_Cart $cart Cart.
	 */
	private static function has_free_shipping_coupon( \WC_Cart $cart ): bool {
		foreach ( $cart->get_coupons() as $coupon ) {
			if ( $coupon->get_free_shipping() && $coupon->is_valid() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Chosen shipping method ids from the WooCommerce session (read-only).
	 *
	 * @return list<string>
	 */
	private static function chosen_methods(): array {
		$wc = function_exists( 'WC' ) ? WC() : null;
		if ( ! is_object( $wc ) || ! $wc->session instanceof \WC_Session ) {
			return array();
		}
		$raw = $wc->session->get( 'chosen_shipping_methods' );
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			if ( is_scalar( $item ) ) {
				$out[] = (string) $item;
			}
		}
		return $out;
	}

	/**
	 * Achieved state.
	 *
	 * @param string $label Rate label.
	 * @return ProgressState
	 */
	private static function achieved_state( string $label ): array {
		$qualifier = self::method_qualifier( $label );
		$message   = '' !== $qualifier
			/* translators: %s: shipping method qualifier e.g. "Flex". */
			? sprintf( __( 'You already have free %s shipping!', 'motored-core' ), $qualifier )
			: __( 'You already have free shipping!', 'motored-core' );

		return array(
			'status'        => 'achieved',
			'method_label'  => $label,
			'qualifier'     => $qualifier,
			'threshold'     => 0.0,
			'eligible'      => 0.0,
			'remaining'     => 0.0,
			'percent'       => 100.0,
			'message'       => $message,
			'percent_label' => '100%',
		);
	}

	/**
	 * Hidden state.
	 *
	 * @return ProgressState
	 */
	private static function hidden_state(): array {
		return array(
			'status'        => 'hidden',
			'method_label'  => '',
			'qualifier'     => '',
			'threshold'     => 0.0,
			'eligible'      => 0.0,
			'remaining'     => 0.0,
			'percent'       => 0.0,
			'message'       => '',
			'percent_label' => '',
		);
	}

	/**
	 * Plain formatted price text.
	 *
	 * @param float $amount Amount.
	 */
	private static function money_text( float $amount ): string {
		if ( function_exists( 'wc_price' ) ) {
			return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
		}
		return '$ ' . number_format( $amount, 0, ',', '.' );
	}

	/**
	 * Formats percentage using the store decimal separator ("88,13%").
	 *
	 * @param float $percent Percentage 0..100.
	 */
	private static function format_percent( float $percent ): string {
		$dec = function_exists( 'wc_get_price_decimal_separator' ) ? (string) wc_get_price_decimal_separator() : ',';
		if ( 100.0 <= $percent ) {
			return '100%';
		}
		$formatted = number_format( $percent, 2, $dec, '' );
		return rtrim( rtrim( $formatted, '0' ), $dec ) . '%';
	}

	/**
	 * Compact outline icon (currentColor) so state never depends on color alone.
	 *
	 * @param string $name truck|check|pin.
	 */
	private static function icon( string $name ): string {
		$paths = array(
			'truck' => '<path d="M2 6h11v10H2zM13 9h4l3 3v4h-7"/><circle cx="6" cy="17.5" r="1.8"/><circle cx="16.5" cy="17.5" r="1.8"/>',
			'check' => '<circle cx="12" cy="12" r="9"/><path d="M8.5 12.5l2.5 2.5 4.5-5"/>',
			'pin'   => '<path d="M12 21s-7-6.2-7-11.5A7 7 0 0 1 19 9.5C19 14.8 12 21 12 21z"/><circle cx="12" cy="9.5" r="2.5"/>',
		);
		return '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" focusable="false">' . ( $paths[ $name ] ?? $paths['truck'] ) . '</svg>';
	}
}
