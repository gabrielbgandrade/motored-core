<?php
/**
 * Capture checkout eligibility and deliver WooCommerce transaction events asynchronously.
 *
 * At-most-once delivery unless the collector explicitly asks for a retry. A generic
 * HTTP 429 is treated as ambiguous (terminal): a proxy may have forwarded the POST
 * before Umami committed it, so resending could duplicate revenue.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Integration\Umami;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * At-most-once delivery unless the collector explicitly asks for a retry.
 */
final class Transactions {

	private const HOOK       = 'motored_analytics_transaction';
	private const GRANT      = 'grant';
	private const DIAGNOSTIC = 'transaction_status';
	private const EVENTS     = array( 'order_created', 'order_cancelled', 'purchase', 'purchase_item', 'refund' );
	private const DELAYS     = array( 60, 180, 600 );
	private const MAX_WAIT   = 6;

	/**
	 * Store API drafts first submitted in this request.
	 *
	 * @var array<int,true>
	 */
	private static array $submitted = array();

	/**
	 * Register only checkout, order lifecycle and queue hooks.
	 */
	public static function register(): void {
		add_action( 'woocommerce_checkout_create_order', array( self::class, 'classic_grant' ), 90 );
		add_action( 'woocommerce_checkout_order_processed', array( self::class, 'classic_processed' ), 10, 3 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( self::class, 'blocks_processed' ) );
		add_action( 'woocommerce_order_status_changed', array( self::class, 'status_changed' ), 10, 4 );
		add_action( 'woocommerce_payment_complete', array( self::class, 'payment_complete' ) );
		add_action( 'woocommerce_order_refunded', array( self::class, 'refunded' ), 10, 2 );
		add_action( self::HOOK, array( self::class, 'run' ), 10, 4 );
	}

	/**
	 * Sample only a new classic order; WC persists this metadata with the initial save.
	 *
	 * @param \WC_Order $order Unsaved classic checkout order.
	 */
	public static function classic_grant( \WC_Order $order ): void {
		self::safely(
			static function () use ( $order ): void {
				if ( 0 === $order->get_id() && 'checkout' === $order->get_created_via( 'edit' ) ) {
					$grant = self::capture( $order );
					if ( array() !== $grant ) {
						$order->update_meta_data( '_motored_analytics_' . self::GRANT, $grant );
					}
				}
			}
		);
	}

	/**
	 * Classic checkout queue bridge. The posted checkout data is deliberately unused.
	 *
	 * @param int                 $order_id Order ID.
	 * @param array<string,mixed> $posted   Checkout fields.
	 * @param \WC_Order           $order    Saved order.
	 */
	public static function classic_processed( int $order_id, array $posted, \WC_Order $order ): void {
		self::observe( $order, 'order_created' );
	}

	/**
	 * Store API bridge. Never grant on a draft GET/PUT or an existing order-pay request.
	 *
	 * @param \WC_Order $order Saved order.
	 */
	public static function blocks_processed( \WC_Order $order ): void {
		self::safely( static fn() => self::blocks_grant( $order ) );
	}

	/**
	 * Capture the first validated Store API submission.
	 *
	 * @param \WC_Order $order Saved order.
	 */
	private static function blocks_grant( \WC_Order $order ): void {
		$id = $order->get_id();
		if ( ! isset( self::$submitted[ $id ] ) ) {
			return;
		}
		unset( self::$submitted[ $id ] );

		$lock = TransactionJournal::claim( $id, self::GRANT );
		if ( null === $lock ) {
			return;
		}
		try {
			if ( array() === TransactionJournal::read( $order, self::GRANT ) ) {
				// Freeze a denial too, in case concurrent submissions both saw a draft.
				$grant = self::capture( $order );
				if ( ! TransactionJournal::write( $order, self::GRANT, array() === $grant ? array( 'denied' => true ) : $grant ) ) {
					self::record( 'storage' );
					return;
				}
			}
		} finally {
			delete_option( $lock );
		}
		self::observe( $order, 'order_created' );
	}

	/**
	 * Covers admin/manual settlement and gateways which change status directly.
	 *
	 * @param int       $order_id Order ID.
	 * @param string    $from     Previous WC status.
	 * @param string    $to       New WC status.
	 * @param \WC_Order $order    Saved order.
	 */
	public static function status_changed( int $order_id, string $from, string $to, \WC_Order $order ): void {
		self::safely(
			static function () use ( $order_id, $from, $to, $order ): void {
				if ( 'checkout-draft' === $from && 'pending' === $to && 'store-api' === $order->get_created_via( 'edit' ) ) {
					self::$submitted[ $order_id ] = true;
				} elseif ( 'cancelled' === $to ) {
					self::observe( $order, 'order_cancelled' );
				} elseif ( in_array( $to, array( 'processing', 'completed' ), true ) && TransactionData::paid( $order ) ) {
					self::observe( $order, 'purchase' );
				}
			}
		);
	}

	/**
	 * Handles WC's asynchronous payment completion hook.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function payment_complete( int $order_id ): void {
		self::safely(
			static function () use ( $order_id ): void {
				$order = wc_get_order( $order_id );
				if ( ! $order instanceof \WC_Order || ! TransactionData::paid( $order ) ) {
					return;
				}
				$grant = TransactionJournal::read( $order, self::GRANT );
				if ( empty( $grant['target'] ?? '' ) ) {
					return;
				}
				$settings = Settings::get();
				$target   = self::target( $settings );
				if ( '' === $target || $grant['target'] !== $target || ! self::customer_allowed( $order ) ) {
					return;
				}
				$monetary     = 'yes' === $settings['revenue'] && true === ( $grant['revenue'] ?? null );
				$confirmation = TransactionData::confirmation( $order, $monetary );
				if ( null === $confirmation ) {
					return;
				}
				$confirmation['target']   = $target;
				$confirmation['host']     = $grant['host'] ?? '';
				$confirmation['revenue']  = $monetary;
				$confirmation['currency'] = $order->get_currency( 'edit' );
				$confirmation['status']   = $order->get_status( 'edit' );
				TransactionJournal::write( $order, self::GRANT . ':confirmation', $confirmation );
				self::observe( $order, 'purchase' );
			}
		);
	}

	/**
	 * Covers partial and full refunds, once per WooCommerce refund object.
	 *
	 * @param int $order_id  Parent order ID.
	 * @param int $refund_id Refund ID.
	 */
	public static function refunded( int $order_id, int $refund_id ): void {
		self::safely(
			static function () use ( $order_id, $refund_id ): void {
				$order = wc_get_order( $order_id );
				if ( $order instanceof \WC_Order && $refund_id > 0 ) {
					self::observe( $order, 'refund', $refund_id );
				}
			}
		);
	}

	/**
	 * Last delivery error category (no identifiers, response, exception or request data).
	 */
	public static function diagnostic(): string {
		$value = Cache::get( self::DIAGNOSTIC, 'analytics' );
		return is_string( $value ) && in_array( $value, array( 'queue', 'storage', 'ambiguous', 'rejected', 'retry_exhausted' ), true ) ? $value : '';
	}

	/**
	 * Queue worker. No access to the browser, request privacy signals or WC session.
	 *
	 * @param int    $order_id   Order ID.
	 * @param string $event      Event name.
	 * @param int    $subject_id Refund/line ID or zero.
	 * @param int    $wait       Number of dependency polls.
	 */
	public static function run( int $order_id, string $event, int $subject_id, int $wait ): void {
		if ( $order_id < 1 || ! in_array( $event, self::EVENTS, true ) || $wait < 0 || $wait > self::MAX_WAIT ||
			( in_array( $event, array( 'refund', 'purchase_item' ), true ) ? $subject_id < 1 : 0 !== $subject_id ) ) {
			return;
		}
		self::safely( static fn() => self::deliver( $order_id, $event, $subject_id, $wait ) );
	}

	/**
	 * Checkout grant stores only shop context and booleans.
	 *
	 * @param \WC_Order $order Checkout order.
	 * @return array<string,string|bool>
	 */
	private static function capture( \WC_Order $order ): array {
		$settings = Settings::get();
		$target   = self::target( $settings );
		if ( '' === $target || ! TransactionData::commerce_order( $order ) || ! Eligibility::allows() || ! self::customer_allowed( $order ) ) {
			return array();
		}
		$host = wp_parse_url( 'https://' . Eligibility::server( 'HTTP_HOST' ), PHP_URL_HOST );
		return array(
			'target'      => $target,
			'host'        => is_string( $host ) ? strtolower( $host ) : '',
			'environment' => wp_get_environment_type(),
			'registered'  => $order->get_customer_id( 'edit' ) > 0,
			'revenue'     => 'yes' === $settings['revenue'],
		);
	}

	/**
	 * Resolve a runtime destination fingerprint without looking at worker HTTP headers.
	 *
	 * @param array<string,string> $settings Current settings.
	 */
	private static function target( array $settings ): string {
		if ( 'yes' !== $settings['enabled'] || 'yes' !== $settings['custom_events'] || 'yes' !== $settings['ecommerce'] ||
			( 'production' !== wp_get_environment_type() && 'yes' !== $settings['nonproduction'] ) ) {
			return '';
		}
		$destination = Settings::destination( $settings );
		return null === $destination ? '' : hash( 'sha256', $destination['base'] . "\n" . $destination['website'] );
	}

	/**
	 * Recheck current role policy without copying user/account fields from the order.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function customer_allowed( \WC_Order $order ): bool {
		$id = $order->get_customer_id( 'edit' );
		if ( 0 === $id ) {
			return Eligibility::roles_allowed( array() );
		}
		$user = get_user_by( 'id', $id );
		return $user instanceof \WP_User && Eligibility::roles_allowed( $user->roles );
	}

	/**
	 * Reapply the enforceable parts of checkout eligibility at execution time.
	 *
	 * @param \WC_Order            $order    Order.
	 * @param array<string,string> $settings Current settings.
	 * @return array<string,mixed>|null The stored grant, if still eligible.
	 */
	private static function eligible_grant( \WC_Order $order, array $settings ): ?array {
		$target = self::target( $settings );
		if ( '' === $target ) {
			return null;
		}
		$grant = TransactionJournal::read( $order, self::GRANT );
		return ( $grant['target'] ?? null ) === $target
			&& in_array( $grant['host'] ?? null, Eligibility::domains( $settings['domains'] ), true )
			&& wp_get_environment_type() === ( $grant['environment'] ?? null )
			&& ( $order->get_customer_id( 'edit' ) > 0 ) === ( $grant['registered'] ?? null )
			&& TransactionData::commerce_order( $order )
			&& self::customer_allowed( $order ) ? $grant : null;
	}

	/**
	 * Lifecycle hooks only enqueue; worker rechecks everything before sending.
	 *
	 * @param \WC_Order $order      Saved order.
	 * @param string    $event      Event name.
	 * @param int       $subject_id Optional line/refund ID.
	 */
	private static function observe( \WC_Order $order, string $event, int $subject_id = 0 ): void {
		self::safely(
			static function () use ( $order, $event, $subject_id ): void {
				if ( null !== self::eligible_grant( $order, Settings::get() ) ) {
					self::enqueue( time(), $order->get_id(), $event, $subject_id, 0, true );
				}
			}
		);
	}

	/**
	 * Send one event, or arrange safe/bounded dependency and collector retries.
	 *
	 * @param int    $id      Order ID.
	 * @param string $event   Event name.
	 * @param int    $subject Line/refund ID or zero.
	 * @param int    $wait    Number of dependency polls.
	 */
	private static function deliver( int $id, string $event, int $subject, int $wait ): void {
		$settings = Settings::get();
		$order    = wc_get_order( $id );
		$grant    = $order instanceof \WC_Order ? self::eligible_grant( $order, $settings ) : null;
		if ( ! $order instanceof \WC_Order || null === $grant ) {
			return;
		}

		$key   = $event . ( $subject ? '_' . $subject : '' );
		$state = TransactionJournal::read( $order, $key );
		if ( 'purchase' === $event && 'sent' === ( $state['status'] ?? '' ) ) {
			self::fan_out( $order );
			return;
		}
		$attempt = self::next_attempt( $state, time() );
		if ( 0 === $attempt ) {
			if ( 'inflight' === ( $state['status'] ?? '' ) && time() >= ( $state['due'] ?? PHP_INT_MAX ) ) {
				self::record( 'ambiguous' );
			}
			return;
		}

		$monetary = false;
		// Prefer the snapshot frozen at payment time: a later order edit, cancellation or
		// duplicate webhook cannot change it. Live order data is the fallback for orders
		// settled without woocommerce_payment_complete (manual/admin status changes).
		$confirmation = self::confirmation( $order );
		if ( in_array( $event, array( 'refund', 'purchase_item' ), true ) ) {
			$purchase = TransactionJournal::read( $order, 'purchase' );
			if ( 'sent' !== ( $purchase['status'] ?? '' ) ) {
				if ( 'refund' === $event && $wait < self::MAX_WAIT && in_array( $purchase['status'] ?? '', array( '', 'retry', 'inflight' ), true ) ) {
					self::enqueue( time() + 180, $id, $event, $subject, $wait + 1, true );
				}
				return;
			}
			// Never report an amount when the original purchase did not report revenue.
			$monetary = 'yes' === $settings['revenue'] && true === ( $grant['revenue'] ?? null ) && true === ( $purchase['monetary'] ?? null );
		} elseif ( 'purchase' === $event ) {
			if ( null === $confirmation && ! TransactionData::paid( $order ) && 'refunded' !== $order->get_status( 'edit' ) ) {
				return;
			}
			$allowed  = null === $confirmation ? ( $grant['revenue'] ?? null ) : ( $confirmation['revenue'] ?? null );
			$monetary = 'yes' === $settings['revenue'] && true === $allowed;
		}

		if ( 'purchase' === $event && null !== $confirmation ) {
			$payload = TransactionData::restore( 'purchase', $confirmation['purchase'], $monetary );
		} elseif ( 'purchase_item' === $event && null !== $confirmation && is_array( $confirmation['items'][ $subject ] ?? null ) ) {
			$payload = TransactionData::restore( 'purchase_item', $confirmation['items'][ $subject ] + $confirmation['base'], $monetary );
		} else {
			$payload = TransactionData::payload( $order, $event, $subject, $monetary );
		}
		if ( null === $payload ) {
			return;
		}

		$lock = TransactionJournal::claim( $id, $key . ':' . $attempt );
		if ( null === $lock ) {
			return;
		}
		if ( TransactionJournal::read( $order, $key ) !== $state ) {
			delete_option( $lock );
			return;
		}
		$due = time() + self::DELAYS[ $attempt - 1 ];
		// Arm a watchdog before I/O. Only checkpoints with an explicit retry can send again.
		if ( ! self::enqueue( $due, $id, $event, $subject, $wait ) ) {
			delete_option( $lock );
			return;
		}
		if ( ! TransactionJournal::write(
			$order,
			$key,
			array(
				'status'  => 'inflight',
				'attempt' => $attempt,
				'due'     => $due,
			)
		) ) {
			delete_option( $lock );
			self::record( 'storage' );
			return;
		}

		try {
			$result = Umami::send( $settings, $event, $payload, is_string( $grant['host'] ?? null ) ? $grant['host'] : '' );
		} catch ( \Throwable $error ) {
			$result = 'ambiguous';
		}
		$next = self::settle( $result, $attempt );
		if ( ! TransactionJournal::write(
			$order,
			$key,
			array(
				'status'   => $next,
				'attempt'  => $attempt,
				'due'      => $due,
				'monetary' => 'sent' === $next && isset( $payload['revenue'] ),
			)
		) ) {
			delete_option( $lock );
			self::record( 'storage' );
			return;
		}
		delete_option( $lock );
		if ( 'sent' === $next && 'purchase' === $event ) {
			self::fan_out( $order );
		} elseif ( 'retry' === $next && time() >= $due ) {
			// A blocked network call may have outlasted the already scheduled watchdog.
			self::enqueue( time(), $id, $event, $subject, $wait );
		} elseif ( ! in_array( $next, array( 'sent', 'retry' ), true ) ) {
			self::record( $next );
		}
	}

	/**
	 * Only initial deliveries and explicitly retryable attempts may claim an attempt.
	 *
	 * @param array<string,mixed> $state Durable checkpoint.
	 * @param int                 $now   Unix time.
	 */
	private static function next_attempt( array $state, int $now ): int {
		if ( array() === $state ) {
			return 1;
		}
		$attempt = $state['attempt'] ?? null;
		$due     = $state['due'] ?? null;
		return 'retry' === ( $state['status'] ?? null ) && is_int( $attempt ) && $attempt >= 1 && $attempt < count( self::DELAYS )
			&& is_int( $due ) && $due <= $now ? $attempt + 1 : 0;
	}

	/**
	 * Treat unknown outcomes as uncertain, never retryable.
	 *
	 * @param string $result Transport result.
	 * @param int    $attempt Attempt number.
	 */
	private static function settle( string $result, int $attempt ): string {
		return match ( $result ) {
			'sent', 'rejected' => $result,
			'retry'            => $attempt < count( self::DELAYS ) ? 'retry' : 'retry_exhausted',
			default            => 'ambiguous',
		};
	}

	/**
	 * Queue line events only after purchase has been acknowledged.
	 *
	 * @param \WC_Order $order Order.
	 */
	private static function fan_out( \WC_Order $order ): void {
		$confirmation = self::confirmation( $order );
		$lines        = array();
		if ( null !== $confirmation ) {
			$lines = array_filter( array_keys( $confirmation['items'] ), static fn( $id ): bool => is_int( $id ) && $id > 0 );
		} else {
			foreach ( $order->get_items( 'line_item' ) as $item ) {
				$lines[] = $item->get_id();
			}
		}
		foreach ( $lines as $line_id ) {
			self::enqueue( time(), $order->get_id(), 'purchase_item', $line_id, 0, true );
		}
	}

	/**
	 * Read the snapshot frozen by payment_complete, when it is complete.
	 *
	 * @param \WC_Order $order Order.
	 * @return array<string,mixed>|null
	 */
	private static function confirmation( \WC_Order $order ): ?array {
		$snapshot = TransactionJournal::read( $order, self::GRANT . ':confirmation' );
		if ( true !== ( $snapshot['confirmed'] ?? null ) || ! is_array( $snapshot['purchase'] ?? null ) || ! is_array( $snapshot['base'] ?? null ) ) {
			return null;
		}
		$snapshot['items'] = is_array( $snapshot['items'] ?? null ) ? $snapshot['items'] : array();
		return $snapshot;
	}

	/**
	 * Schedule using only internal IDs and enumerated event names.
	 *
	 * @param int    $when     Unix time.
	 * @param int    $order_id Order ID.
	 * @param string $event    Event name.
	 * @param int    $subject  Line/refund ID or zero.
	 * @param int    $wait     Dependency polls.
	 * @param bool   $unique   Suppress duplicate initial work.
	 */
	private static function enqueue( int $when, int $order_id, string $event, int $subject, int $wait, bool $unique = false ): bool {
		try {
			if ( ActionScheduler::schedule( $when, self::HOOK, array( $order_id, $event, $subject, $wait ), $unique ) ) {
				return true;
			}
			// A unique request can return zero because equivalent work already exists.
			if ( $unique && ActionScheduler::available() ) {
				return false;
			}
		} catch ( \Throwable $error ) {
			self::record( 'queue' );
			return false;
		}
		self::record( 'queue' );
		return false;
	}

	/**
	 * Store an ephemeral admin diagnostic; never use it for correctness.
	 *
	 * @param string $category Internal error category.
	 */
	private static function record( string $category ): void {
		try {
			Cache::set( self::DIAGNOSTIC, $category, DAY_IN_SECONDS, 'analytics' );
		} catch ( \Throwable $error ) {
			return;
		}
	}

	/**
	 * Never allow analytics or diagnostics to interrupt a WooCommerce checkout.
	 *
	 * @param callable():void $work Analytics callback.
	 */
	private static function safely( callable $work ): void {
		try {
			$work();
		} catch ( \Throwable $error ) {
			self::record( 'storage' );
		}
	}
}
