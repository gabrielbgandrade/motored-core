<?php
/**
 * WP-CLI commands for the SEO module.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

defined( 'ABSPATH' ) || exit;

/**
 * Registers `wp motored seo import-redirects`.
 */
final class CliCommands {

	/**
	 * Registers WP-CLI commands when running under WP-CLI.
	 */
	public static function register(): void {
		if ( defined( 'WP_CLI' ) && WP_CLI && is_callable( array( 'WP_CLI', 'add_command' ) ) ) {
			call_user_func( array( 'WP_CLI', 'add_command' ), 'motored seo', self::class );
		}
	}

	/**
	 * Imports 301/302 redirects from a CSV file (`source,target[,status]`; target can be a URL, a path,
	 * sku:SKU, id:ID, cat:category or page:shop|cart|checkout|myaccount).
	 *
	 * ## OPTIONS
	 *
	 * <file>
	 * : Path to the CSV file.
	 *
	 * [--dry-run]
	 * : Resolve every target and report, without saving.
	 *
	 * ## EXAMPLES
	 *
	 *     wp motored seo import-redirects tiendanube-redirects.csv --dry-run
	 *
	 * @subcommand import-redirects
	 *
	 * @param array<int,string>    $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function import_redirects( array $args, array $assoc_args ): void {
		$file = (string) ( $args[0] ?? '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			self::call( 'error', 'CSV file not found or not readable.' );
			return;
		}
		$dry_run = isset( $assoc_args['dry-run'] );
		$result  = Redirects::import_csv( (string) file_get_contents( $file ), $dry_run ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local file given by the operator.
		foreach ( $result['failed'] as $line ) {
			self::call( 'warning', 'Not saved (target not found or loop): line ' . $line );
		}
		if ( $result['truncated'] ) {
			self::call( 'warning', sprintf( 'Only the first %d rows were read.', Redirects::IMPORT_MAX_ROWS ) );
		}
		self::call(
			'success',
			sprintf(
				'%s: %d, failed: %d.',
				$dry_run ? 'Dry run, would save' : 'Saved',
				$result['added'],
				count( $result['failed'] )
			)
		);
	}

	/**
	 * Calls a WP_CLI output method when available.
	 *
	 * @param string $method  WP_CLI method.
	 * @param string $message Message.
	 */
	private static function call( string $method, string $message ): void {
		if ( is_callable( array( 'WP_CLI', $method ) ) ) {
			call_user_func( array( 'WP_CLI', $method ), $message );
		}
	}
}
