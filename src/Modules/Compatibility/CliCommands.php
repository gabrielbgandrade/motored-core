<?php
/**
 * WP-CLI commands for Compatibility maintenance.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wp motored compat reindex` and `wp motored compat seed-attributes`.
 */
final class CliCommands {

	/**
	 * Registers WP-CLI commands when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && is_callable( array( 'WP_CLI', 'add_command' ) ) ) {
			call_user_func( array( 'WP_CLI', 'add_command' ), 'motored compat', self::class );
		}
	}

	/**
	 * Rebuilds the product compatibility index in batches.
	 *
	 * ## EXAMPLES
	 *
	 *     wp motored compat reindex
	 *
	 * @subcommand reindex
	 */
	public function reindex(): void {
		$cursor  = 0;
		$batches = 0;
		try {
			do {
				$cursor = ProductIndexSync::reindex_batch( $cursor, ProductIndexSync::REINDEX_BATCH );
				++$batches;
			} while ( null !== $cursor );
		} catch ( \RuntimeException $exception ) {
			if ( is_callable( array( 'WP_CLI', 'error' ) ) ) {
				call_user_func( array( 'WP_CLI', 'error' ), 'Compatibility reindex interrupted.' );
			}
			return;
		}

		self::log_success( sprintf( 'Reindexed product compatibility batches: %d.', $batches ) );
	}

	/**
	 * Installs the 12 global WooCommerce attributes and fixed initial terms.
	 *
	 * ## EXAMPLES
	 *
	 *     wp motored compat seed-attributes
	 *
	 * @subcommand seed-attributes
	 */
	public function seed_attributes(): void {
		$attrs = AttributeInstaller::install_attributes();
		$terms = AttributeInstaller::seed_fixed_terms();
		self::log_success(
			sprintf(
				'Attributes created: %d, existing: %d. Terms seeded: %d, skipped: %d.',
				$attrs['created'],
				$attrs['existing'],
				$terms['seeded'],
				$terms['skipped']
			)
		);
	}

	/**
	 * Dry-runs or applies 2-pass tire specification auto-fill from product titles.
	 *
	 * ## OPTIONS
	 *
	 * [--apply]
	 * : Write validated high-confidence sheets (default is dry-run only).
	 *
	 * [--include-medium]
	 * : Also include medium-confidence rows that pass validation when --apply is set.
	 *
	 * ## EXAMPLES
	 *
	 *     wp motored compat autofill
	 *     wp motored compat autofill --apply
	 *
	 * @param array<int,string>   $args       Positional args.
	 * @param array<string,mixed> $assoc_args Named flags.
	 * @subcommand autofill
	 */
	public function autofill( array $args, array $assoc_args ): void {
		unset( $args );
		$apply          = ! empty( $assoc_args['apply'] );
		$include_medium = ! empty( $assoc_args['include-medium'] );
		$analysis       = TireAutofillService::analyze_catalog( true );
		$c              = $analysis['counts'];

		self::log_line(
			sprintf(
				'Total: %d | Ready (high): %d | Review: %d | Already filled: %d | Skipped: %d | Kits (enriched/partial/plain): %d/%d/%d',
				$c['total'],
				$c['ready'],
				$c['review'],
				$c['already_filled'],
				$c['skipped'],
				$c['kits_enriched'],
				$c['kits_partial'],
				$c['kits_plain']
			)
		);

		if ( ! $apply ) {
			self::log_success( 'Dry-run complete (pass --apply to write high-confidence sheets).' );
			return;
		}

		$entries = array();
		foreach ( $analysis['items'] as $row ) {
			$eligible = 'ready' === $row['bucket']
				|| ( $include_medium && 'review' === $row['bucket'] && TireTitleParser::CONF_MEDIUM === ( $row['confidence'] ?? '' ) && empty( $row['errors'] ) );
			if ( $eligible ) {
				$entries[] = array(
					'id'    => (int) $row['id'],
					'kind'  => (string) $row['kind'],
					'input' => (array) $row['input'],
				);
			}
		}

		$job = TireAutofillService::schedule_job( $entries, false );
		if ( 'busy' === ( $job['status'] ?? '' ) ) {
			if ( is_callable( array( 'WP_CLI', 'error' ) ) ) {
				call_user_func( array( 'WP_CLI', 'error' ), 'An auto-fill job is already running or locked; no new job was started.' );
			}
			return;
		}
		$final = TireAutofillService::run_all_batches_sync( (string) ( $job['generation'] ?? '' ) );
		if ( null === $final || 'done' !== ( $final['status'] ?? '' ) ) {
			if ( is_callable( array( 'WP_CLI', 'error' ) ) ) {
				call_user_func( array( 'WP_CLI', 'error' ), 'Auto-fill did not finish; inspect the existing job before retrying.' );
			}
			return;
		}
		self::log_success(
			sprintf(
				'Auto-fill complete. Applied: %d, Skipped: %d, Errors: %d.',
				(int) ( $final['applied'] ?? 0 ),
				(int) ( $final['skipped'] ?? 0 ),
				(int) ( $final['errors'] ?? 0 )
			)
		);
	}

	/**
	 * Outputs a WP-CLI info line if available.
	 *
	 * @param string $message Message.
	 */
	private static function log_line( string $message ): void {
		if ( is_callable( array( 'WP_CLI', 'line' ) ) ) {
			call_user_func( array( 'WP_CLI', 'line' ), $message );
		}
	}

	/**
	 * Outputs a WP-CLI success line if available.
	 *
	 * @param string $message Message.
	 */
	private static function log_success( string $message ): void {
		if ( is_callable( array( 'WP_CLI', 'success' ) ) ) {
			call_user_func( array( 'WP_CLI', 'success' ), $message );
		}
	}
}
