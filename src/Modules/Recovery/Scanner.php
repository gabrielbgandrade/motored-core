<?php
/**
 * Recurring Action Scheduler scanner for due recovery actions.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Recovery;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Integration\Waha\Result;
use Motored\Core\Modules\Waha\Config as WahaConfig;
use Motored\Core\Modules\Waha\Message;
use Motored\Core\Modules\Waha\Sender;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Runs every 15 minutes: finds up to 50 active rows whose next_action_gmt <= now
 * and enqueues Sender::enqueue('recovery_step', id, step). No HTTP in the scanner.
 */
final class Scanner {

	public const HOOK      = 'motored_recovery_scan';
	public const HOOK_MORE = 'motored_recovery_scan_more'; // One-off follow-up while a backlog remains.
	public const INTERVAL  = 900; // 15 minutes.
	public const CHECK_TTL = 3600;
	public const LIMIT     = 50;

	/**
	 * One step run outside Waha\Sender while WhatsApp sending is off, so e-mail steps still go out.
	 */
	public const HOOK_DIRECT = 'motored_recovery_step_direct';

	/**
	 * Schedules the recurring scanner while the module is on and removes it while it is off, so a disabled module
	 * costs no Action Scheduler run every 15 minutes (activation, admin_init and settings saves).
	 */
	public static function schedule(): void {
		$scheduled = ActionScheduler::has_scheduled( self::HOOK );
		if ( ! Config::enabled() ) {
			if ( $scheduled ) {
				ActionScheduler::unschedule_hook( self::HOOK );
			}
			return;
		}
		if ( ! $scheduled ) {
			ActionScheduler::schedule_recurring( time() + self::INTERVAL, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Settings saved (update_option_motored_recovery): applies the new on/off state at once.
	 */
	public static function on_settings_saved(): void {
		Options::forget( Config::OPTION_KEY );
		self::schedule();
	}

	/**
	 * Self-repair on admin_init, at most once per hour.
	 */
	public static function ensure_scheduled(): void {
		if ( Cache::add( 'scanner_check', 1, self::CHECK_TTL, CaptureLimiter::BUCKET ) ) {
			self::schedule();
		}
	}

	/**
	 * Action Scheduler callback.
	 */
	public static function run(): void {
		if ( ! Config::enabled() ) {
			return;
		}

		$now_gmt = gmdate( 'Y-m-d H:i:s' );
		$due     = Repository::find_due_for_action( $now_gmt, self::LIMIT );

		foreach ( $due as $row ) {
			$id       = (int) $row['id'];
			$is_order = 'order' === (string) $row['type'];
			// Orders: the step number is just the next one; the handler picks the case-specific config at send time.
			$next_step = $is_order
				? ( (int) $row['step'] < OrderCase::STEPS ? (int) $row['step'] + 1 : null )
				: Config::next_step_num( (string) $row['step'] );

			if ( null === $next_step ) {
				$expired = Repository::update_if_status(
					$id,
					Status::ACTIVE,
					array(
						'status'          => Status::EXPIRED,
						'next_action_gmt' => null,
					)
				);
				if ( $expired ) {
					History::log( $id, 'expired', 'none', 'system', 0, 'ok', '' );
				}
				continue;
			}

			// Atomic claim: an overlapping scanner run (or a status change meanwhile) cannot enqueue the same row twice.
			if ( ! Repository::claim_due( $id, (string) $row['next_action_gmt'] ) ) {
				continue;
			}
			$queued = WahaConfig::MODE_OFF === WahaConfig::mode()
				? ActionScheduler::schedule( time(), self::HOOK_DIRECT, array( $id, (string) $next_step ) )
				: Sender::enqueue( RecoveryResultHandler::KIND, $id, (string) $next_step, 0, Sender::LOW );
			if ( ! $queued ) {
				// Give the claimed row back, or it would stay active with no next action and never be scanned again.
				Repository::update_if_status( $id, Status::ACTIVE, array( 'next_action_gmt' => (string) $row['next_action_gmt'] ) );
			}
		}

		// A full batch means more rows are due: drain them in a minute instead of waiting 15 (a busy sale weekend).
		if ( count( $due ) >= self::LIMIT ) {
			ActionScheduler::schedule( time() + 60, self::HOOK_MORE, array(), true );
		}
	}

	/**
	 * Runs one step without Waha\Sender (WhatsApp sending is off). E-mail steps are sent by the handler; a
	 * WhatsApp step ends as "sending disabled", exactly as Sender would report it.
	 *
	 * @param int    $recovery_id Recovery row ID.
	 * @param string $step        Step number.
	 */
	public static function run_direct( int $recovery_id, string $step ): void {
		if ( ! Config::enabled() || $recovery_id <= 0 ) {
			return;
		}
		try {
			$message = ( new RecoverySenderHandler() )->handle( $recovery_id, $step );
		} catch ( \Throwable $e ) {
			Logger::error( 'Recovery step failed.', array( 'exception' => get_class( $e ) ) );
			$message = null;
		}
		$result = $message instanceof Message
			? Result::failure( Sender::CODE_DISABLED, 'WhatsApp sending is turned off.' )
			: Result::failure( 'skipped', 'Handler returned no message.' );
		RecoveryResultHandler::on_result( RecoveryResultHandler::KIND, $recovery_id, $step, $result );
	}
}
