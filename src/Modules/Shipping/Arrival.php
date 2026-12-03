<?php
/**
 * Delivery day of a method: "Te llega hoy / mañana / el jueves".
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

defined( 'ABSPATH' ) || exit;

/**
 * A method with "Delivery days" set gets its arrival computed in the store's timezone: orders before the
 * cut-off hour of a business day (Monday to Friday) count from that day, later ones from the next business day,
 * then the delivery days are added as business days. Without "Delivery days" the fixed "Delivery time" text is used.
 * Holidays are not known (documented limitation). `compute()` is pure and unit tested.
 */
final class Arrival {

	/**
	 * Arrival of a method for the current store time, or null when the method has no "Delivery days".
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 * @param bool                $pickup   Local pickup (wording "Retiralo …").
	 * @param \DateTimeImmutable  $now      Store time.
	 * @return array{text:string,when:string,note:string,offset:int,expires:int}|null
	 */
	public static function for_settings( array $settings, bool $pickup, \DateTimeImmutable $now ): ?array {
		$days = self::days( $settings[ Config::FIELD_DAYS ] ?? '' );
		if ( $days < 0 ) {
			return null;
		}
		$cutoff = self::cutoff( $settings[ Config::FIELD_CUTOFF ] ?? '' );
		$at     = self::compute( $now, $days, $cutoff );
		$note   = '';
		if ( $at['open'] && $cutoff >= 0 ) {
			$time = 0 === $cutoff % 60 ? (string) intdiv( $cutoff, 60 ) : sprintf( '%d:%02d', intdiv( $cutoff, 60 ), $cutoff % 60 );
			/* translators: %s: cut-off time, e.g. "13" or "13:30". */
			$note = sprintf( __( 'Ordering before %s h', 'motored-core' ), $time );
		}
		return array(
			'text'    => self::label( $at['offset'], $pickup, $now->modify( '+' . $at['offset'] . ' days' ) ),
			'when'    => 0 === $at['offset'] ? 'today' : ( 1 === $at['offset'] ? 'tomorrow' : 'later' ),
			'note'    => $note,
			'offset'  => $at['offset'],
			'expires' => $at['expires'],
		);
	}

	/**
	 * Calendar days from today to the arrival, when that answer changes (unix time) and whether an order now is
	 * dispatched today (before the cut-off of a business day).
	 *
	 * @param \DateTimeImmutable $now    Store time.
	 * @param int                $days   Business days after dispatch (0 = same day).
	 * @param int                $cutoff Minutes after midnight (-1 = no cut-off).
	 * @return array{offset:int,expires:int,open:bool}
	 */
	public static function compute( \DateTimeImmutable $now, int $days, int $cutoff ): array {
		$today = $now->setTime( 0, 0 );
		$mins  = (int) $now->format( 'G' ) * 60 + (int) $now->format( 'i' );
		$open  = self::business( $today ) && ( $cutoff < 0 || $mins < $cutoff );
		$day   = $open ? $today : self::next_business( $today );
		$count = min( 30, $days );
		for ( $i = 0; $i < $count; $i++ ) {
			$day = self::next_business( $day );
		}
		$expires = $open && $cutoff >= 0
			? $today->setTime( intdiv( $cutoff, 60 ), $cutoff % 60 )
			: $today->modify( '+1 day' );
		return array(
			'offset'  => (int) $today->diff( $day )->days,
			'expires' => $expires->getTimestamp(),
			'open'    => $open,
		);
	}

	/**
	 * "Delivery days" setting (-1 = not set).
	 *
	 * @param mixed $raw Saved value.
	 */
	public static function days( $raw ): int {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		return 1 === preg_match( '/^\d{1,2}$/', $raw ) ? (int) $raw : -1;
	}

	/**
	 * Cut-off "13:00" / "13" / "9.30" as minutes after midnight (-1 = none or invalid).
	 *
	 * @param mixed $raw Saved value.
	 */
	public static function cutoff( $raw ): int {
		$raw = is_scalar( $raw ) ? trim( (string) $raw ) : '';
		if ( 1 !== preg_match( '/^(\d{1,2})(?:[:.h](\d{2}))?\s*(?:h|hs)?$/i', $raw, $m ) ) {
			return -1;
		}
		$h   = (int) $m[1];
		$min = isset( $m[2] ) ? (int) $m[2] : 0;
		return $h < 24 && $min < 60 ? $h * 60 + $min : -1;
	}

	/**
	 * Customer text.
	 *
	 * @param int                $offset Calendar days from today.
	 * @param bool               $pickup Local pickup.
	 * @param \DateTimeImmutable $date   Arrival day.
	 */
	private static function label( int $offset, bool $pickup, \DateTimeImmutable $date ): string {
		if ( 0 === $offset ) {
			return $pickup ? __( 'Pick it up today', 'motored-core' ) : __( 'Arrives today', 'motored-core' );
		}
		if ( 1 === $offset ) {
			return $pickup ? __( 'Pick it up tomorrow', 'motored-core' ) : __( 'Arrives tomorrow', 'motored-core' );
		}
		$day = $offset < 7
			? (string) wp_date( 'l', $date->getTimestamp(), $date->getTimezone() )
			: (string) wp_date( 'j/n', $date->getTimestamp(), $date->getTimezone() );
		/* translators: %s: weekday ("Thursday") or day/month ("15/12"). */
		return sprintf( $pickup ? __( 'Pick it up on %s', 'motored-core' ) : __( 'Arrives on %s', 'motored-core' ), function_exists( 'mb_strtolower' ) ? mb_strtolower( $day ) : strtolower( $day ) );
	}

	/**
	 * Monday to Friday.
	 *
	 * @param \DateTimeImmutable $day Day.
	 */
	private static function business( \DateTimeImmutable $day ): bool {
		return (int) $day->format( 'N' ) <= 5;
	}

	/**
	 * First business day after a day.
	 *
	 * @param \DateTimeImmutable $day Day.
	 */
	private static function next_business( \DateTimeImmutable $day ): \DateTimeImmutable {
		do {
			$day = $day->modify( '+1 day' );
		} while ( ! self::business( $day ) );
		return $day;
	}
}
