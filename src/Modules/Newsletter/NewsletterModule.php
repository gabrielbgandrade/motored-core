<?php
/**
 * Newsletter NewsletterModule.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Contracts\Module;
use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
defined( 'ABSPATH' ) || exit;

/** Connect storefront, settings, privacy and queue callbacks. */
final class NewsletterModule implements Module {
	/** Option namespace. */
	public function id(): string {
		return 'newsletter';
	}
	/** All request types can render content or run scheduled actions.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return true;
	}
	/** Register callbacks only. */
	public function register(): void {
		Options::register_defaults( 'newsletter', array( 'enabled' => 'yes' ) );
		add_shortcode( 'motored_newsletter', array( PublicForm::class, 'render' ) );
		add_action( 'wc_ajax_motored_newsletter', array( PublicForm::class, 'handle' ) );
		add_action( 'motored_newsletter_send', array( Service::class, 'send' ), 10, 2 );
		add_action( 'motored_newsletter_cleanup', array( SubscriberRepository::class, 'cleanup' ) );
		add_filter(
			'woocommerce_email_classes',
			static function ( $emails ) {
				$emails['Motored_Newsletter'] = new ConfirmationEmail();
				return $emails;
			}
		);
		if ( ( new Context() )->is_admin() ) {
			SectionRegistry::add( 'newsletter', static fn() => __( 'Newsletter', 'motored-core' ), array( Config::class, 'settings' ) );
			if ( ( new Context() )->is_admin_screen() ) {
				add_action(
					'admin_init',
					static function () {
						if ( current_user_can( 'manage_woocommerce' ) ) {
							self::schedule();
						}
					}
				);
			}
			Admin::register();
		}
		Privacy::register();
	}
	/** Repair the daily retention task after upgrades and reactivation. */
	public static function schedule(): void {
		if ( ! ActionScheduler::has_scheduled( 'motored_newsletter_cleanup' ) ) {
			$day = defined( 'DAY_IN_SECONDS' ) ? (int) DAY_IN_SECONDS : 86400;
			ActionScheduler::schedule_recurring( time() + $day, $day, 'motored_newsletter_cleanup' );
		}
	}
}
