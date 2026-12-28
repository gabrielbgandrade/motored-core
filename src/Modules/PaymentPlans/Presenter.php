<?php
/**
 * Customer-facing text for plans (single source of truth for storefront and checkout).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

defined( 'ABSPATH' ) || exit;

/**
 * Builds plain-text strings on the server. Discounts show "$total (X% OFF)"; surcharges NEVER show the percentage.
 */
final class Presenter {

	/**
	 * Plain-text price (no markup), e.g. "$ 1.234,00".
	 *
	 * @param int $cents Amount in cents.
	 */
	public static function money( int $cents ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $cents / 100 ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Discount percentage without trailing zeros ("5", "7,5").
	 *
	 * @param float $pct Percent (sign ignored).
	 */
	public static function percent( float $pct ): string {
		return rtrim( rtrim( number_format( abs( $pct ), 2, ',', '' ), '0' ), ',' );
	}

	/**
	 * "N payments of $X" (empty for a single payment). Marks rounded amounts as approximate.
	 *
	 * @param Quote $quote Quote.
	 */
	public static function installments_text( Quote $quote ): string {
		if ( $quote->installments < 2 ) {
			return '';
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$template = $quote->is_installment_approximate( $decimals )
			/* translators: 1: number of installments, 2: approximate amount of each installment */
			? _n( '%1$d approx. payment of %2$s', '%1$d approx. payments of %2$s', $quote->installments, 'motored-core' )
			/* translators: 1: number of installments, 2: amount of each installment */
			: _n( '%1$d payment of %2$s', '%1$d payments of %2$s', $quote->installments, 'motored-core' );

		return sprintf(
			$template,
			$quote->installments,
			self::money( $quote->installment )
		);
	}

	/**
	 * Row of the payment methods dialog (contract 1.15): name, main amount, detail, kind, short name and tag.
	 * Every plan in installments reads the same way (the installment first, the total under it); a one-payment
	 * plan shows its total and, when it discounts, "X% OFF" as the detail. Kind: `cash` (one payment), `free`
	 * (installments without surcharge) or `fixed` (installments with surcharge). The short name ("3 cuotas") and
	 * the tag ("Sin interés" / "Cuotas fijas") are empty for one-payment plans.
	 *
	 * @param Quote $quote Quote.
	 * @return array{0:string,1:string,2:string,3:string,4:string,5:string,6?:string}
	 */
	public static function row( Quote $quote ): array {
		$total        = self::money( $quote->total );
		$installments = self::installments_text( $quote );
		/* translators: %s: discount percentage. */
		$off = $quote->plan->pct < 0 ? sprintf( __( '%s%% OFF', 'motored-core' ), self::percent( $quote->plan->pct ) ) : '';

		if ( '' === $installments ) {
			return array( $quote->plan->name, $total, $off, 'cash', '', '' );
		}

		/* translators: %s: total price */
		$detail = sprintf( __( 'Total %s', 'motored-core' ), $total );
		$free   = $quote->plan->pct <= 0;

		$row = array(
			$quote->plan->name,
			$installments,
			$detail,
			$free ? 'free' : 'fixed',
			/* translators: %d: number of installments */
			sprintf( _n( '%d installment', '%d installments', $quote->installments, 'motored-core' ), $quote->installments ),
			$free ? __( 'Interest-free', 'motored-core' ) : __( 'Fixed installments', 'motored-core' ),
		);
		if ( '' !== $off ) {
			$row[] = $off;
		}
		return $row;
	}

	/**
	 * Parts of a plan for the checkout cards (contract 1.12 / 2.23): name, main amount, detail and the discount badge
	 * ('' when none). Amounts exclude shipping and are explicitly labelled as Products. Surcharges never show a percentage.
	 *
	 * @param Quote $quote Quote.
	 * @return array{name:string,main:string,detail:string,badge:string}
	 */
	public static function option( Quote $quote ): array {
		$total        = self::money( $quote->total );
		$installments = self::installments_text( $quote );
		if ( $quote->plan->pct < 0 ) {
			$detail = '' === $installments
				? __( 'Products', 'motored-core' )
				/* translators: %s: installment breakdown e.g. "3 approx. payments of $ 41.863". */
				: sprintf( __( 'Products · %s', 'motored-core' ), $installments );
			return array(
				'name'   => $quote->plan->name,
				'main'   => $total,
				'detail' => $detail,
				/* translators: %s: discount percentage. */
				'badge'  => sprintf( __( '%s%% OFF', 'motored-core' ), self::percent( $quote->plan->pct ) ),
			);
		}
		if ( '' === $installments ) {
			return array(
				'name'   => $quote->plan->name,
				'main'   => $total,
				'detail' => __( 'Products', 'motored-core' ),
				'badge'  => '',
			);
		}
		return array(
			'name'   => $quote->plan->name,
			'main'   => $installments,
			/* translators: %s: products total price excluding shipping. */
			'detail' => sprintf( __( 'Products: %s', 'motored-core' ), $total ),
			'badge'  => '',
		);
	}

	/**
	 * The one-line summary shown under the price, e.g. "6 cuotas sin interés de $ 1.000,00".
	 *
	 * @param Quote $quote Quote of the list plan.
	 */
	public static function line( Quote $quote ): string {
		if ( $quote->installments < 2 ) {
			/* translators: 1: plan name, 2: total price */
			return sprintf( __( '%1$s: %2$s', 'motored-core' ), $quote->plan->name, self::money( $quote->total ) );
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$template = $quote->is_installment_approximate( $decimals )
			/* translators: 1: plan name (e.g. "6 interest-free installments"), 2: approximate amount of each installment */
			? __( '%1$s approx. of %2$s', 'motored-core' )
			/* translators: 1: plan name (e.g. "6 interest-free installments"), 2: amount of each installment */
			: __( '%1$s of %2$s', 'motored-core' );
		return sprintf( $template, $quote->plan->name, self::money( $quote->installment ) );
	}

	/**
	 * Name of the cart fee.
	 *
	 * @param Plan $plan Plan.
	 */
	public static function fee_label( Plan $plan ): string {
		if ( Plan::TYPE_CASH === $plan->type ) {
			return __( 'Discount for paying by transfer, account money or cash', 'motored-core' );
		}
		if ( $plan->pct < 0 ) {
			return sprintf(
				/* translators: %d: number of installments */
				_n( 'Discount for paying in %d installment', 'Discount for paying in %d installments', $plan->max_installments, 'motored-core' ),
				$plan->max_installments
			);
		}
		return sprintf(
			/* translators: %d: number of installments */
			_n( 'Financing in %d installment', 'Financing in %d installments', $plan->max_installments, 'motored-core' ),
			$plan->max_installments
		);
	}
}
