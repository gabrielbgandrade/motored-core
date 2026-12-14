<?php
/**
 * One rewrite-rules flush per request, however many modules need one.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Modules that add rewrite rules (Mi Garage endpoint, motorcycle and size pages, merchant feed) each keep their own
 * stored rule version and register their rules before asking for a flush. When several of them change at once (for
 * example the first admin load after activation, which clears every stored version) they used to flush one after
 * another; flush_rewrite_rules() rebuilds every rule and rewrites the option, so it now runs once, last on
 * admin_init, after every module has registered its rules. Outside admin_init the flush stays immediate.
 */
final class RewriteFlush {

	/**
	 * Whether a flush is already queued for the end of admin_init.
	 *
	 * @var bool
	 */
	private static bool $queued = false;

	/**
	 * Asks for a soft flush (rules only, never .htaccess).
	 */
	public static function request(): void {
		if ( self::$queued ) {
			return;
		}
		if ( function_exists( 'doing_action' ) && doing_action( 'admin_init' ) ) {
			self::$queued = true;
			add_action( 'admin_init', array( self::class, 'run' ), PHP_INT_MAX );
			return;
		}
		self::flush();
	}

	/**
	 * Runs the queued flush (hooked last on admin_init).
	 */
	public static function run(): void {
		if ( ! self::$queued ) {
			return;
		}
		self::$queued = false;
		self::flush();
	}

	/**
	 * Clears the queue (tests).
	 */
	public static function reset(): void {
		self::$queued = false;
	}

	/**
	 * Soft flush through core.
	 */
	private static function flush(): void {
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
	}
}
