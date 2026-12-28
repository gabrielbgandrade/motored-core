<?php
/**
 * Result of pricing a plan over a base amount.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\PaymentPlans;

defined( 'ABSPATH' ) || exit;

/**
 * All amounts are integer cents.
 */
final class Quote {

	/**
	 * Constructor.
	 *
	 * @param Plan $plan         Plan priced.
	 * @param int  $base         Base amount (list price).
	 * @param int  $total        Base plus adjustment.
	 * @param int  $installments Number of installments.
	 * @param int  $installment  Regular installment.
	 * @param int  $last         Last installment (carries the leftover cents).
	 */
	public function __construct(
		public readonly Plan $plan,
		public readonly int $base,
		public readonly int $total,
		public readonly int $installments,
		public readonly int $installment,
		public readonly int $last
	) {
	}

	/**
	 * Adjustment over the base (negative = discount).
	 */
	public function fee(): int {
		return $this->total - $this->base;
	}

	/**
	 * Whether the displayed per-installment amount is rounded / approximate (differs from the last installment
	 * or does not multiply back exactly to the plan total at the store's currency decimals).
	 *
	 * @param int $decimals Currency decimal places (0..2).
	 */
	public function is_installment_approximate( int $decimals = 2 ): bool {
		if ( $this->installments < 2 ) {
			return false;
		}
		$step      = (int) round( 10 ** max( 0, 2 - max( 0, min( 2, $decimals ) ) ) );
		$displayed = (int) ( round( $this->installment / $step, 0, PHP_ROUND_HALF_UP ) * $step );
		return $this->installment !== $this->last || ( $displayed * $this->installments ) !== $this->total;
	}

	/**
	 * All installments; their sum is exactly the total.
	 *
	 * @return list<int>
	 */
	public function schedule(): array {
		$list   = $this->installments > 1 ? array_fill( 0, $this->installments - 1, $this->installment ) : array();
		$list[] = $this->last;
		return $list;
	}
}
