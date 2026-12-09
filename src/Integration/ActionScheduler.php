<?php
/**
 * Action Scheduler adapter (functions are not in the stubs, see docs/VERIFY.md).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration;

defined( 'ABSPATH' ) || exit;

/**
 * Guarded wrapper: every call degrades to "not scheduled" when Action Scheduler is missing.
 */
final class ActionScheduler {

	public const GROUP = 'motored-core';

	/**
	 * Whether Action Scheduler functions exist.
	 */
	public static function available(): bool {
		return function_exists( 'as_schedule_single_action' )
			&& ( ! class_exists( \Action_Scheduler::class ) || \Action_Scheduler::is_initialized() );
	}

	/**
	 * Schedules a single action in the motored-core group.
	 *
	 * @param int              $timestamp Unix time.
	 * @param string           $hook      Action hook.
	 * @param array<int,mixed> $args      Scalar args only (IDs; never phone numbers or text).
	 * @param bool             $unique    Whether to suppress duplicates.
	 * @return bool True when scheduled.
	 */
	public static function schedule( int $timestamp, string $hook, array $args, bool $unique = false ): bool {
		if ( ! self::available() ) {
			return false;
		}
		return (int) ( $unique
			? as_schedule_single_action( $timestamp, $hook, $args, self::GROUP, true )
			: as_schedule_single_action( $timestamp, $hook, $args, self::GROUP ) ) > 0;
	}

	/**
	 * Schedules a recurring action in the motored-core group.
	 *
	 * @param int    $timestamp First run (unix time).
	 * @param int    $interval  Seconds between runs.
	 * @param string $hook      Action hook.
	 * @return bool True when scheduled.
	 */
	public static function schedule_recurring( int $timestamp, int $interval, string $hook ): bool {
		if ( ! self::available() || ! function_exists( 'as_schedule_recurring_action' ) ) {
			return false;
		}
		return (int) as_schedule_recurring_action( $timestamp, $interval, $hook, array(), self::GROUP, true ) > 0;
	}

	/**
	 * Whether a pending action of the hook exists in our group.
	 *
	 * @param string $hook Action hook.
	 */
	public static function has_scheduled( string $hook ): bool {
		return self::available() && function_exists( 'as_has_scheduled_action' ) && (bool) as_has_scheduled_action( $hook, null, self::GROUP );
	}

	/**
	 * Unschedules every pending action of our group ('' = every hook: deactivate / uninstall), or of one hook
	 * whatever its arguments. An empty args array would match only actions scheduled WITHOUT arguments.
	 *
	 * @param string $hook Action hook ('' = the whole group).
	 */
	public static function unschedule_all( string $hook = '' ): void {
		if ( '' !== $hook ) {
			self::unschedule_hook( $hook );
			return;
		}
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( '', array(), self::GROUP ); // Hook '' + group: cancel_actions_by_group().
		}
	}

	/**
	 * Unschedules a specific hook in our group regardless of its action arguments.
	 *
	 * @param string $hook Non-empty action hook.
	 */
	public static function unschedule_hook( string $hook ): void {
		if ( '' !== $hook && function_exists( 'as_unschedule_all_actions' ) ) {
			// Null removes the args filter in Action Scheduler's as_unschedule_action (VERIFY #138).
			// @phpstan-ignore-next-line The Action Scheduler stub documents array but the implementation accepts null.
			as_unschedule_all_actions( $hook, null, self::GROUP );
		}
	}
}
