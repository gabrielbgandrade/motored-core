<?php
/**
 * Persistent-cache-only wrapper for Compatibility catalog and match queries.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Avoids writing transients into wp_options on public paths when Redis/object cache is absent.
 *
 * Invalidation is debounced: an ERP import or a batch writes hundreds of index rows, and invalidating the whole bucket on
 * each one made the storefront recompute every match list for the length of the import. Now:
 * - inside one request the first write invalidates at once (same-request reads stay fresh) and later writes add one
 *   trailing invalidation at shutdown;
 * - across requests a bucket is invalidated at most once per BUMP_WINDOW seconds; writes inside the window get one
 *   trailing invalidation from Action Scheduler after the window (or at once when it is unavailable).
 * Entries may therefore be stale for a few seconds; the database stays the source of truth.
 */
final class CompatCache {

	public const BUCKET_CATALOG = 'compat_catalog';
	public const BUCKET_MATCHES = 'compat_matches';

	public const TTL_CATALOG = 21600; // 6 hours.
	public const TTL_MATCHES = 3600;  // 1 hour.

	public const BUMP_WINDOW   = 10;
	public const TRAILING_HOOK = 'motored_compat_cache_bump';
	private const GATE_BUCKET  = 'compat_gate';

	/**
	 * Buckets already invalidated in this request.
	 *
	 * @var array<string,bool>
	 */
	private static array $bumped = array();

	/**
	 * Buckets written again after their invalidation in this request (flushed at shutdown).
	 *
	 * @var array<string,bool>
	 */
	private static array $pending = array();

	/**
	 * Reads or computes a cached entry using Support\Cache only when persistent object cache is active.
	 *
	 * @template T
	 * @param string        $key      Cache key.
	 * @param callable(): T $producer Source-of-truth producer callback.
	 * @param string        $bucket   Namespace bucket.
	 * @param int           $ttl      Seconds.
	 * @return T
	 */
	public static function remember( string $key, callable $producer, string $bucket = self::BUCKET_CATALOG, int $ttl = self::TTL_CATALOG ) {
		if ( ! Cache::is_persistent() ) {
			return $producer();
		}
		return Cache::remember_locked( $key, $producer, $ttl, $bucket );
	}

	/**
	 * Invalidates both catalog and match caches (called after motorcycle/fitment/equivalence edits).
	 */
	public static function bump_catalog(): void {
		if ( ! Cache::is_persistent() ) {
			return;
		}
		self::invalidate( self::BUCKET_CATALOG );
		self::invalidate( self::BUCKET_MATCHES );
	}

	/**
	 * Invalidates only product match caches (called when product attributes change).
	 */
	public static function bump_matches(): void {
		if ( ! Cache::is_persistent() ) {
			return;
		}
		self::invalidate( self::BUCKET_MATCHES );
	}

	/**
	 * Action Scheduler callback: the trailing invalidation of a burst.
	 *
	 * @param mixed $bucket Bucket name.
	 */
	public static function run_trailing( $bucket = '' ): void {
		if ( in_array( $bucket, array( self::BUCKET_CATALOG, self::BUCKET_MATCHES ), true ) ) {
			Cache::bump( (string) $bucket );
		}
	}

	/**
	 * Shutdown callback: one more invalidation for buckets written after their first one in this request.
	 */
	public static function flush_pending(): void {
		foreach ( array_keys( self::$pending ) as $bucket ) {
			Cache::bump( $bucket );
		}
		self::$pending = array();
	}

	/**
	 * Clears the per-request state (tests, long-running processes).
	 */
	public static function reset(): void {
		self::$bumped  = array();
		self::$pending = array();
	}

	/**
	 * Debounced invalidation of one bucket.
	 *
	 * @param string $bucket Bucket name.
	 */
	private static function invalidate( string $bucket ): void {
		if ( isset( self::$bumped[ $bucket ] ) ) {
			if ( ! self::$pending && function_exists( 'add_action' ) ) {
				add_action( 'shutdown', array( self::class, 'flush_pending' ), 1 );
			}
			self::$pending[ $bucket ] = true;
			return;
		}
		self::$bumped[ $bucket ] = true;
		if ( Cache::add( 'gate:' . $bucket, 1, self::BUMP_WINDOW, self::GATE_BUCKET ) ) {
			Cache::bump( $bucket );
			return;
		}
		// Another request invalidated this bucket less than a window ago (burst): one trailing run per window.
		if ( ! Cache::add( 'trail:' . $bucket, 1, self::BUMP_WINDOW, self::GATE_BUCKET ) ) {
			return;
		}
		if ( ! ActionScheduler::available() ) {
			Cache::bump( $bucket );
			return;
		}
		ActionScheduler::schedule( time() + self::BUMP_WINDOW + 1, self::TRAILING_HOOK, array( $bucket ), true );
	}
}
