<?php
/**
 * Argentine DNI / CUIT rules.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Invoicing;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules (no WordPress calls) so they are unit tested. What the customer types ("30.123.456",
 * "20-30123456-7", "20 30123456 7") is reduced to digits; 7 or 8 digits are a DNI, 11 digits a CUIT/CUIL
 * whose last digit is the AFIP/ARCA modulo 11 check digit.
 */
final class TaxId {

	public const DNI  = 'dni';
	public const CUIT = 'cuit';

	/**
	 * CUIT/CUIL prefixes in use (persons 20/23/24/25/26/27, companies 30/33/34).
	 *
	 * @var list<string>
	 */
	private const PREFIXES = array( '20', '23', '24', '25', '26', '27', '30', '33', '34' );

	/**
	 * Weights of the CUIT check digit.
	 *
	 * @var list<int>
	 */
	private const WEIGHTS = array( 5, 4, 3, 2, 7, 6, 5, 4, 3, 2 );

	/**
	 * Digits only.
	 *
	 * @param mixed $raw What the customer typed.
	 */
	public static function digits( $raw ): string {
		return is_scalar( $raw ) ? (string) preg_replace( '/\D+/', '', (string) $raw ) : '';
	}

	/**
	 * DNI, CUIT or '' when the value is neither (invalid check digit included).
	 *
	 * @param mixed $raw Raw or normalized value.
	 */
	public static function kind( $raw ): string {
		$digits = self::digits( $raw );
		if ( self::is_dni( $digits ) ) {
			return self::DNI;
		}
		return self::is_cuit( $digits ) ? self::CUIT : '';
	}

	/**
	 * Whether the value is a valid DNI or CUIT.
	 *
	 * @param mixed $raw Raw value.
	 */
	public static function valid( $raw ): bool {
		return '' !== self::kind( $raw );
	}

	/**
	 * A DNI: 7 or 8 digits, not all zeros.
	 *
	 * @param string $digits Digits.
	 */
	public static function is_dni( string $digits ): bool {
		return 1 === preg_match( '/^\d{7,8}$/', $digits ) && (int) $digits >= 1000000;
	}

	/**
	 * A CUIT/CUIL: 11 digits, known prefix and the modulo 11 check digit.
	 *
	 * @param string $digits Digits.
	 */
	public static function is_cuit( string $digits ): bool {
		if ( 1 !== preg_match( '/^\d{11}$/', $digits ) || ! in_array( substr( $digits, 0, 2 ), self::PREFIXES, true ) ) {
			return false;
		}
		$sum = 0;
		foreach ( self::WEIGHTS as $i => $weight ) {
			$sum += (int) $digits[ $i ] * $weight;
		}
		$check = 11 - ( $sum % 11 );
		$check = 11 === $check ? 0 : $check;
		return 10 !== $check && (int) $digits[10] === $check;
	}

	/**
	 * Readable form: "30.123.456" or "20-30123456-7"; anything else unchanged.
	 *
	 * @param mixed $raw Raw or normalized value.
	 */
	public static function format( $raw ): string {
		$digits = self::digits( $raw );
		if ( self::is_dni( $digits ) ) {
			return number_format( (float) $digits, 0, ',', '.' );
		}
		if ( self::is_cuit( $digits ) ) {
			return substr( $digits, 0, 2 ) . '-' . substr( $digits, 2, 8 ) . '-' . substr( $digits, 10 );
		}
		return is_scalar( $raw ) ? trim( (string) $raw ) : '';
	}
}
