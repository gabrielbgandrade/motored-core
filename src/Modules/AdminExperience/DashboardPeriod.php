<?php
/**
 * Calendar windows for WooCommerce Analytics.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/** Inclusive store-local calendar days, never fixed 86400-second offsets. */
final class DashboardPeriod {

	/**
	 * Construct only validated ranges.
	 *
	 * @param string            $key   Selected preset or custom.
	 * @param DateTimeImmutable $start First local midnight.
	 * @param DateTimeImmutable $end   Last local second.
	 */
	private function __construct(
		public readonly string $key,
		public readonly DateTimeImmutable $start,
		public readonly DateTimeImmutable $end
	) {}

	/**
	 * Rolling defaults; custom dates are request-only.
	 *
	 * @return array<string,string>
	 */
	public static function presets(): array {
		return array(
			'today'     => __( 'Today', 'motored-core' ),
			'yesterday' => __( 'Yesterday', 'motored-core' ),
			'last7'     => __( 'Last 7 days', 'motored-core' ),
			'last30'    => __( 'Last 30 days', 'motored-core' ),
			'month'     => __( 'This month', 'motored-core' ),
			'previous'  => __( 'Previous month', 'motored-core' ),
		);
	}

	/**
	 * Resolve the preset or validate a custom window.
	 *
	 * @param DateTimeImmutable $now  Store time.
	 * @param string            $key  Preset.
	 * @param string            $from ISO start.
	 * @param string            $to   ISO end.
	 */
	public static function resolve( DateTimeImmutable $now, string $key, string $from = '', string $to = '' ): ?self {
		$end = $now->setTime( 0, 0 );
		if ( 'custom' === $key ) {
			$start = self::date( $from, $now );
			$last  = self::date( $to, $now );
			if ( ! $start || ! $last || $start > $last || $last > $end || $last > $start->modify( '+89 days' ) ) {
				return null;
			}
			$end = $last;
		} elseif ( 'previous' === $key ) {
			$start = $end->modify( 'first day of last month' );
			$end   = $start->modify( 'last day of this month' );
		} elseif ( 'yesterday' === $key ) {
			$end   = $end->modify( '-1 day' );
			$start = $end;
		} else {
			$start = match ( $key ) {
				'today' => $end,
				'last7' => $end->modify( '-6 days' ),
				'last30' => $end->modify( '-29 days' ),
				'month' => $end->modify( 'first day of this month' ),
				default => null,
			};
			if ( ! $start ) {
				return null;
			}
		}
		return new self( $key, $start->setTime( 0, 0 ), $end->setTime( 23, 59, 59 ) );
	}

	/**
	 * Reject rollovers such as February 30.
	 *
	 * @param string            $value Raw day.
	 * @param DateTimeImmutable $now   Store time.
	 */
	private static function date( string $value, DateTimeImmutable $now ): ?DateTimeImmutable {
		if ( ! preg_match( '/^[1-9]\d{3}-\d{2}-\d{2}$/D', $value ) ) {
			return null;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value, $now->getTimezone() );
		return $date && $date->format( 'Y-m-d' ) === $value ? $date : null;
	}

	/** Same number of preceding calendar days; a complete month compares with another complete month. */
	public function comparison(): self {
		$end   = $this->start->modify( '-1 day' )->setTime( 23, 59, 59 );
		$days  = (int) $this->start->setTime( 12, 0 )->diff( $this->end->setTime( 12, 0 ) )->days;
		$start = 'previous' === $this->key ? $end->modify( 'first day of this month' ) : $end->modify( "-{$days} days" );
		return new self( 'custom', $start->setTime( 0, 0 ), $end );
	}

	/** Localized boundaries shown next to each comparison. */
	public function label(): string {
		$format = (string) get_option( 'date_format' );
		$start  = wp_date( $format, $this->start->getTimestamp() );
		return $this->start->format( 'Y-m-d' ) === $this->end->format( 'Y-m-d' )
			? (string) $start : $start . ' – ' . wp_date( $format, $this->end->getTimestamp() );
	}
}
