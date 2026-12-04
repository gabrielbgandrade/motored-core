<?php
/**
 * Backup module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Full and "only mine" site backups (files + database) built in Action Scheduler batches.
 * Loads only in admin, cron and WP-CLI: zero hooks, queries and assets on storefront requests.
 */
final class BackupModule implements Module {

	/**
	 * Module id.
	 */
	public function id(): string {
		return 'backup';
	}

	/**
	 * Admin (incl. admin-ajax, where Action Scheduler's async runner works), WP-Cron and WP-CLI only.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_admin() || $context->is_cron() || $context->is_cli();
	}

	/**
	 * Registers the batch handler and, in admin, the settings section and handlers. Reads no options.
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		( new BackupRunner() )->register();

		if ( ( new Context() )->is_admin() ) {
			( new BackupAdmin() )->register();
		}
	}
}
