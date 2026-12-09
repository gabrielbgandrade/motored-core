<?php
/**
 * Argentine postcode parsing.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * Pure rules (no WordPress calls) so they are unit tested.
 *
 * Zones are configured with the 4-digit postcode ("1425", ranges "1000...1499"), the one every customer knows.
 * A full CPA ("C1425ABC") is reduced to its 4 digits and its letter gives the province, which is the same code
 * WooCommerce uses for Argentine states (ISO 3166-2:AR). A bare 4-digit code gets its province from the
 * range table below, so the customer types only the postcode.
 */
final class Postcode {

	/**
	 * WooCommerce state codes for Argentina (= CPA letters).
	 *
	 * @var list<string>
	 */
	public const STATES = array( 'C', 'B', 'K', 'H', 'U', 'X', 'W', 'E', 'P', 'Y', 'L', 'F', 'M', 'N', 'Q', 'R', 'A', 'J', 'D', 'Z', 'S', 'G', 'V', 'T' );

	/**
	 * First code of each range => province. Approximate: 4-digit codes were assigned by postal route, so a few
	 * towns near a border share a range with the neighbor province (e.g. Rufino, Carmen de Patagones). The CPA
	 * letter is exact and wins; zones by postcode never depend on this table. Codes in no range give ''.
	 *
	 * @var array<int,string>
	 */
	private const RANGES = array(
		1000 => 'C',
		1500 => 'B',
		2000 => 'S',
		2400 => 'X',
		2600 => 'S',
		2700 => 'B',
		3000 => 'S',
		3100 => 'E',
		3300 => 'N',
		3400 => 'W',
		3500 => 'H',
		3550 => 'S',
		3600 => 'P',
		3700 => 'H',
		3800 => '',
		4000 => 'T',
		4200 => 'G',
		4400 => 'A',
		4600 => 'Y',
		4700 => 'K',
		4800 => '',
		5000 => 'X',
		5300 => 'F',
		5400 => 'J',
		5500 => 'M',
		5700 => 'D',
		5800 => 'X',
		6000 => 'B',
		6300 => 'L',
		6400 => 'B',
		8200 => 'L',
		8300 => 'Q',
		8324 => 'R',
		8340 => 'Q',
		8400 => 'R',
		8600 => '',
		9000 => 'U',
		9300 => 'Z',
		9410 => 'V',
		9500 => '',
	);

	/**
	 * Parses what the customer typed: "1425", "c1425abc", "B 1900".
	 *
	 * @param string $raw Typed postcode.
	 * @return array{valid:bool,postcode:string,state:string}
	 */
	public static function parse( string $raw ): array {
		$clean = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $raw ) );

		if ( 1 === preg_match( '/^([A-Z])(\d{4})([A-Z]{3})?$/', $clean, $m ) && in_array( $m[1], self::STATES, true ) ) {
			return array(
				'valid'    => true,
				'postcode' => $m[2],
				'state'    => self::is_caba( (int) $m[2] ) ? 'C' : $m[1],
			);
		}
		if ( 1 !== preg_match( '/^\d{4}$/', $clean ) || (int) $clean < 1000 ) {
			return array(
				'valid'    => false,
				'postcode' => '',
				'state'    => '',
			);
		}
		return array(
			'valid'    => true,
			'postcode' => $clean,
			'state'    => self::province( (int) $clean ),
		);
	}

	/**
	 * Province of a 4-digit postcode from the range table ('' when unknown).
	 *
	 * @param int $code Postcode.
	 */
	public static function province( int $code ): string {
		$found = '';
		foreach ( self::RANGES as $start => $state ) {
			if ( $code < $start ) {
				break;
			}
			$found = $state;
		}
		return $found;
	}

	/**
	 * Checkout/cart destination: a full CPA becomes its 4 digits (so 4-digit zone ranges match) and fills an empty
	 * state from its letter; a plain 4-digit postcode fills an empty state from the range table. Anything else is
	 * returned unchanged.
	 *
	 * @param string $postcode Destination postcode.
	 * @param string $state    Destination state.
	 * @return array{postcode:string,state:string}
	 */
	public static function for_destination( string $postcode, string $state ): array {
		$clean = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $postcode ) );
		if ( 1 === preg_match( '/^([A-Z])(\d{4})([A-Z]{3})?$/', $clean, $m ) && in_array( $m[1], self::STATES, true ) ) {
			$cpa_state = self::is_caba( (int) $m[2] ) ? 'C' : $m[1];
			return array(
				'postcode' => $m[2],
				'state'    => '' === $state ? $cpa_state : $state,
			);
		}
		// A plain 4-digit postcode typed at checkout before the province (the theme refreshes on 4 digits).
		if ( '' === $state && 1 === preg_match( '/^\d{4}$/', $clean ) && (int) $clean >= 1000 ) {
			return array(
				'postcode' => $clean,
				'state'    => self::province( (int) $clean ),
			);
		}
		return array(
			'postcode' => $postcode,
			'state'    => $state,
		);
	}

	/**
	 * Whether a 4-digit postcode belongs to Ciudad Autónoma de Buenos Aires.
	 *
	 * @param int $code Postcode.
	 */
	public static function is_caba( int $code ): bool {
		return $code >= 1000 && $code <= 1499;
	}
}
