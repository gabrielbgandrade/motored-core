<?php
/**
 * Newsletter Service.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Modules\Newsletter\SubscriberRepository as Store;
defined( 'ABSPATH' ) || exit;

/** Double opt-in lifecycle. */
final class Service {
	/** Normalize without silently repairing invalid addresses.
	 *
	 * @param string $raw Visitor input.
	 */
	public static function normalize( string $raw ): string {
		$email = strtolower( trim( $raw ) );
		return strlen( $email ) <= 254 && is_email( $email ) && sanitize_email( $email ) === $email ? $email : '';
	}
	/** Queue only opaque identifiers.
	 *
	 * @param string $email Valid address.
	 * @param string $source Placement.
	 * @param int    $pending_id Administrative resend.
	 */
	public static function request( string $email, string $source, int $pending_id = 0 ): bool {
		if ( ! Config::enabled() || ! ActionScheduler::available() || Store::at_capacity() ) {
			return false;
		}
		if ( ! Store::allow( 'email:' . $email, 3 ) ) {
			return ! $pending_id;
		}
		$args = Store::reserve( $email, 'footer' === $source ? 'footer' : 'shortcode', $pending_id );
		if ( is_bool( $args ) ) {
			return $args && ! $pending_id;
		}
		try {
			if ( Store::allow( 'global', 100 ) && ActionScheduler::schedule( time(), 'motored_newsletter_send', $args ) ) {
				return true;
			}
		} catch ( \Throwable ) {
			Store::release( ...$args );
			return false;
		}
		Store::release( ...$args );
		return false;
	}
	/** Worker with a conditional delivery claim.
	 *
	 * @param int $id Subscriber.
	 * @param int $generation Attempt.
	 */
	public static function send( int $id, int $generation ): void {
		if ( ! Config::enabled() ) {
			return;
		}
		$token = bin2hex( random_bytes( 32 ) );
		if ( ! Store::claim( $id, $generation, hash( 'sha256', $token ) ) ) {
			return;
		}
		$row = Store::find( $id );
		if ( ! $row || 'pending' !== $row['status'] || $generation !== (int) $row['generation'] ) {
			return;
		}
		$switched = switch_to_locale( 'es_AR' );
		try {
			$mail = WC()->mailer()->get_emails()['Motored_Newsletter'] ?? null;
			if ( $mail instanceof ConfirmationEmail ) {
				$mail->deliver( $row['email'], self::endpoint() . '#confirm.' . $id . '.' . $token, self::unsubscribe_url( $id, $generation ) );
			}
		} catch ( \Throwable ) {
			// A manual resend or a fresh signup may retry after cooldown. Never log mail payloads.
			return;
		} finally {
			if ( $switched ) {
				restore_previous_locale();
			}
		}
	}
	/** Keep bearer secrets out of HTTP URLs, access logs and referrers. */
	public static function endpoint(): string {
		return home_url( '/?wc-ajax=motored_newsletter' );
	}
	/** Individual cancellation link bound to this subscription generation.
	 *
	 * @param int $id Subscriber.
	 * @param int $generation Attempt.
	 */
	public static function unsubscribe_url( int $id, int $generation ): string {
		return self::endpoint() . '#cancel.' . $id . '.' . hash_hmac( 'sha256', "newsletter:$id:$generation", wp_salt() );
	}
	/** POST-only action from the standalone confirmation page.
	 *
	 * @param string $code Fragment from the email.
	 */
	public static function apply( string $code ): bool {
		if ( ! preg_match( '/^(confirm|cancel)\.([1-9][0-9]*)\.([a-f0-9]{64})$/D', $code, $matches ) ) {
			return false;
		}
		$id = (int) $matches[2];
		if ( 'confirm' === $matches[1] ) {
			return Config::enabled() && Store::confirm( $id, hash( 'sha256', $matches[3] ) );
		}
		$row = Store::find( $id );
		return $row && hash_equals( self::unsubscribe_url( $id, (int) $row['generation'] ), self::endpoint() . '#' . $code ) && Store::cancel( $id, (int) $row['generation'] );
	}
}
