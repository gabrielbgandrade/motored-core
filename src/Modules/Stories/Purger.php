<?php
/**
 * Scheduled 24-hour story expiration and complete file + database deletion.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Runs every 15 minutes via Action Scheduler (scheduled on activation / admin_init only, Rule 7).
 * Permanently removes expired stories AND their media/poster files from disk so storage never grows.
 */
final class Purger {

	public const HOOK         = 'motored_stories_purge_expired';
	public const INTERVAL     = 900; // 15 minutes.
	public const CHECK_TTL    = 3600;
	public const CHECK_BUCKET = 'motored_stories_schedule';

	/**
	 * Ensures the recurring purge job is scheduled (activation / admin_init only).
	 */
	public static function schedule(): void {
		if ( ! ActionScheduler::has_scheduled( self::HOOK ) ) {
			ActionScheduler::schedule_recurring( time() + self::INTERVAL, self::INTERVAL, self::HOOK );
		}
	}

	/**
	 * Throttled admin_init check: one Action Scheduler lookup every CHECK_TTL instead of one per admin request.
	 */
	public static function ensure_scheduled(): void {
		if ( Cache::add( 'purge_check', 1, self::CHECK_TTL, self::CHECK_BUCKET ) ) {
			self::schedule();
		}
	}

	/**
	 * Action Scheduler callback (actions must not return a value).
	 */
	public static function run_job(): void {
		self::run();
	}

	/**
	 * Deletes all expired stories (DB rows, native canvas posts/meta, media & poster files)
	 * plus any orphaned story canvas posts, and returns the number of stories removed.
	 */
	public static function run(): int {
		$due     = StoryRepository::find_due_for_purge( 100 );
		$removed = 0;

		foreach ( $due as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			if ( $id < 1 ) {
				continue;
			}
			if ( StoryRepository::delete( $id ) ) {
				++$removed;
			}
		}

		// Sweep any orphaned `motored_story` canvas posts left without a story row.
		StoryPostType::purge_orphans( 50 );

		if ( $removed > 0 ) {
			Logger::info( 'Purged expired stories and deleted their media files.', array( 'count' => $removed ) );
		}
		return $removed;
	}
}
