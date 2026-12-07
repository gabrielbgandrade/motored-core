<?php
/**
 * Background e-mail to the store when customer stories wait for moderation.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Integration\ActionScheduler;

defined( 'ABSPATH' ) || exit;

/**
 * Customer stories stay pending until approved, and pending ones are purged after 7 days, so the store
 * must hear about them. Uploads only schedule one unique Action Scheduler job a minute ahead: a burst of
 * uploads becomes a single e-mail, and no mail is sent inside the customer's request.
 */
final class PendingNotifier {

	public const HOOK  = 'motored_stories_notify_pending';
	public const DELAY = 60;

	/**
	 * Schedules the notification job (no-op when disabled or already queued).
	 *
	 * @param int $story_id New pending story.
	 */
	public static function schedule( int $story_id ): bool {
		if ( $story_id < 1 || ! Config::on( 'notify_pending' ) ) {
			return false;
		}
		return ActionScheduler::schedule( time() + self::DELAY, self::HOOK, array(), true );
	}

	/**
	 * Action Scheduler callback: e-mails the store how many stories wait for approval.
	 */
	public static function run_job(): void {
		if ( ! Config::on( 'notify_pending' ) ) {
			return;
		}
		$pending = StoryRepository::counts()['pending'];
		$to      = self::recipient();
		if ( $pending < 1 || '' === $to ) {
			return;
		}

		$url     = admin_url( 'admin.php?page=' . StoriesAdmin::PAGE . '&filter=pending' );
		$subject = sprintf(
			/* translators: 1: site name, 2: number of pending stories */
			_n( '[%1$s] %2$d customer story waiting for approval', '[%1$s] %2$d customer stories waiting for approval', $pending, 'motored-core' ),
			wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			$pending
		);
		$body = sprintf(
			/* translators: 1: number of pending stories, 2: admin URL */
			__( "Customers sent %1\$d stories that wait for your review. They stay hidden until you approve them and are deleted after 7 days if nobody reviews them.\n\nReview them here: %2\$s", 'motored-core' ),
			$pending,
			$url
		);
		wp_mail( $to, $subject, $body );
	}

	/**
	 * Address that receives the notification (setting, else the site admin e-mail).
	 */
	public static function recipient(): string {
		$custom = sanitize_email( Config::get_string( 'notify_email' ) );
		if ( '' !== $custom && is_email( $custom ) ) {
			return $custom;
		}
		$admin = sanitize_email( (string) get_option( 'admin_email' ) );
		return '' !== $admin && is_email( $admin ) ? $admin : '';
	}
}
