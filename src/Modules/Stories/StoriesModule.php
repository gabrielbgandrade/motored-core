<?php
/**
 * Stories module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * 24-hour Instagram-style Stories / Reels with automatic file deletion, background FFmpeg
 * optimization, dual storefront placement (draggable floating button + mobile bar), and
 * moderated uploads for logged-in customers.
 */
final class StoriesModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return Config::OPTION_KEY;
	}

	/**
	 * Loads in frontend, admin, ajax (wc-ajax upload / Action Scheduler), cron and CLI; never REST.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return ! $context->is_rest();
	}

	/**
	 * Registers hooks only (no I/O, no translations).
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		StoryPostType::register();

		// Action Scheduler workers (24h expiration file purge + background video optimization).
		add_action( Purger::HOOK, array( Purger::class, 'run_job' ) );
		add_action( MediaProcessor::OPTIMIZE_HOOK, array( MediaProcessor::class, 'optimize_video_job' ), 10, 1 );
		add_action( PendingNotifier::HOOK, array( PendingNotifier::class, 'run_job' ) );

		$context = new Context();
		if ( $context->is_admin() ) {
			( new StoriesAdmin() )->register();
			add_action( 'admin_init', array( Purger::class, 'ensure_scheduled' ) );
		}
		if ( $context->is_frontend() ) {
			( new Storefront() )->register();
		}
		if ( $context->is_ajax() ) {
			( new CustomerUpload() )->register();
			( new ViewTracker() )->register();
		}
	}
}
