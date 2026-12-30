<?php
/**
 * Scoped phpcs, phpstan and phpunit. Not loaded by WordPress.
 *
 * CLI:
 *   composer check:module -- Shipping
 *   composer check:changed
 *
 * phpcs and phpstan stay on src (tests/ is outside phpstan.neon.dist and excluded by phpcs.xml.dist).
 * phpunit runs the matching tests/Unit tree when that directory exists.
 *
 * @package Motored\Core
 */

declare(strict_types=1);

// phpcs:disable WordPress.Security.EscapeOutput, WordPress.PHP.DiscouragedPHPFunctions, WordPress.WP.AlternativeFunctions

if ( 'cli' !== PHP_SAPI ) {
	fwrite( STDERR, "CLI only.\n" );
	exit( 1 );
}

$motored_check_root = dirname( __DIR__ );
if ( ! chdir( $motored_check_root ) ) {
	fwrite( STDERR, "Cannot open the plugin root.\n" );
	exit( 1 );
}

if ( ! is_file( 'vendor/bin/phpcs' ) || ! is_file( 'vendor/bin/phpstan' ) || ! is_file( 'vendor/bin/phpunit' ) ) {
	fwrite( STDERR, "Missing vendor binaries. Run composer install in the plugin root.\n" );
	exit( 1 );
}

/**
 * Escapes a command for the shell.
 *
 * @param array<int, string> $command Command and arguments.
 */
function motored_check_shell( array $command ): string {
	$escaped = array();
	foreach ( $command as $part ) {
		$escaped[] = escapeshellarg( $part );
	}

	return implode( ' ', $escaped );
}

/**
 * Runs a command and streams its output.
 *
 * @param array<int, string> $command Command and arguments.
 */
function motored_check_run( array $command ): int {
	$code = 1;
	passthru( motored_check_shell( $command ), $code );

	return $code;
}

/**
 * Captures stdout. A non-zero exit prints stderr and stops.
 *
 * @param array<int, string> $command Command and arguments.
 */
function motored_check_capture( array $command ): string {
	$command     = array_values( $command );
	$descriptors = array(
		0 => array( 'pipe', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$pipes       = array();
	$process     = proc_open( $command, $descriptors, $pipes );
	if ( ! is_resource( $process ) ) {
		fwrite( STDERR, 'Could not start ' . $command[0] . ".\n" );
		exit( 1 );
	}

	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $process );

	if ( 0 !== $code ) {
		fwrite( STDERR, is_string( $stderr ) ? $stderr : '' );
		exit( $code > 0 ? $code : 1 );
	}

	return is_string( $stdout ) ? $stdout : '';
}

/**
 * Splits null-delimited git output.
 *
 * @param string $raw Null-delimited names.
 * @return array<int, string>
 */
function motored_check_split_null( string $raw ): array {
	if ( '' === $raw ) {
		return array();
	}

	$names = array();
	foreach ( explode( "\0", $raw ) as $name ) {
		if ( '' !== $name ) {
			$names[] = str_replace( '\\', '/', $name );
		}
	}

	return $names;
}

/**
 * PHP files changed against HEAD, plus untracked PHP. Skips vendor and other generated trees.
 *
 * @return array<int, string>
 */
function motored_check_changed_files(): array {
	$from_head = motored_check_capture( array( 'git', 'diff', '--name-only', '--diff-filter=ACMR', '-z', 'HEAD' ) );
	$untracked = motored_check_capture( array( 'git', 'ls-files', '--others', '--exclude-standard', '-z' ) );
	$skip      = array( 'vendor/', 'node_modules/', 'build/', 'reference/', 'graphify-out/' );
	$seen      = array();
	$files     = array();

	foreach ( array_merge( motored_check_split_null( $from_head ), motored_check_split_null( $untracked ) ) as $name ) {
		if ( isset( $seen[ $name ] ) || ! str_ends_with( $name, '.php' ) || ! is_file( $name ) ) {
			continue;
		}
		foreach ( $skip as $prefix ) {
			if ( str_starts_with( $name, $prefix ) ) {
				continue 2;
			}
		}
		$seen[ $name ] = true;
		$files[]       = $name;
	}

	sort( $files );

	return $files;
}

/**
 * Module folder names touched under src/Modules or tests/Unit/Modules.
 *
 * @param array<int, string> $files Relative PHP paths.
 * @return array<int, string>
 */
function motored_check_modules_from_files( array $files ): array {
	$modules = array();
	foreach ( $files as $file ) {
		if ( 1 === preg_match( '#^(?:src|tests/Unit)/Modules/([A-Z][A-Za-z0-9]*)/#', $file, $match ) ) {
			$modules[ $match[1] ] = true;
		}
	}

	$names = array_keys( $modules );
	sort( $names );

	return $names;
}

/**
 * Shared core paths. There is no src/Core tree today; src/Api.php is the public boundary.
 *
 * @param array<int, string> $files Relative PHP paths.
 * @return array<int, string>
 */
function motored_check_core_files( array $files ): array {
	$core = array();
	foreach ( $files as $file ) {
		if ( 'src/Api.php' === $file || str_starts_with( $file, 'src/Core/' ) ) {
			$core[] = $file;
		}
	}

	return $core;
}

/**
 * Runs phpcs, then phpstan, then phpunit. Stops at the first failure.
 *
 * @param array<int, string> $phpcs  Paths for phpcs.
 * @param array<int, string> $stan   Paths for phpstan (src only).
 * @param array<int, string> $tests  PHPUnit directories.
 */
function motored_check_execute( array $phpcs, array $stan, array $tests ): void {
	$php = PHP_BINARY;

	if ( array() === $phpcs ) {
		fwrite( STDOUT, "phpcs: nothing to check.\n" );
	} else {
		fwrite( STDOUT, 'phpcs ' . implode( ' ', $phpcs ) . "\n" );
		$code = motored_check_run( array_merge( array( $php, 'vendor/bin/phpcs' ), $phpcs ) );
		if ( 0 !== $code ) {
			exit( $code );
		}
	}

	if ( array() === $stan ) {
		fwrite( STDOUT, "phpstan: no src files, skipped.\n" );
	} else {
		fwrite( STDOUT, 'phpstan analyse --memory-limit=512M ' . implode( ' ', $stan ) . "\n" );
		$code = motored_check_run(
			array_merge(
				array( $php, 'vendor/bin/phpstan', 'analyse', '--memory-limit=512M' ),
				$stan
			)
		);
		if ( 0 !== $code ) {
			exit( $code );
		}
	}

	if ( array() === $tests ) {
		fwrite( STDOUT, "phpunit: no module tests, skipped.\n" );
		return;
	}

	fwrite( STDOUT, 'phpunit ' . implode( ' ', $tests ) . "\n" );
	$code = motored_check_run( array_merge( array( $php, 'vendor/bin/phpunit' ), $tests ) );
	if ( 0 !== $code ) {
		exit( $code );
	}
}

/**
 * One or more module names after `composer check:module --`.
 *
 * @param array<int, string> $names Module folder names, such as Shipping.
 */
function motored_check_module( array $names ): void {
	if ( array() === $names ) {
		fwrite( STDERR, "Pass a module name. Example: composer check:module -- Shipping\n" );
		exit( 1 );
	}

	$phpcs = array();
	$stan  = array();
	$tests = array();
	foreach ( $names as $name ) {
		if ( 1 !== preg_match( '/^[A-Z][A-Za-z0-9]*$/', $name ) ) {
			fwrite( STDERR, "Not a module name: {$name}. Example: Shipping or PaymentPlans.\n" );
			exit( 1 );
		}
		$src  = 'src/Modules/' . $name;
		$test = 'tests/Unit/Modules/' . $name;
		if ( ! is_dir( $src ) && ! is_dir( $test ) ) {
			fwrite( STDERR, "No module {$name}. Expected {$src}.\n" );
			exit( 1 );
		}
		if ( is_dir( $src ) ) {
			$phpcs[] = $src;
			$stan[]  = $src;
		}
		if ( is_dir( $test ) ) {
			$phpcs[] = $test;
			$tests[] = $test;
		}
	}

	motored_check_execute( $phpcs, $stan, $tests );
}

/**
 * Checks PHP files in the working tree and tests only the modules those files touch.
 */
function motored_check_changed(): void {
	$files = motored_check_changed_files();
	if ( array() === $files ) {
		fwrite( STDOUT, "No changed PHP files.\n" );
		exit( 0 );
	}

	fwrite( STDOUT, 'Changed PHP: ' . implode( ', ', $files ) . "\n" );

	$tests = array();
	foreach ( motored_check_modules_from_files( $files ) as $name ) {
		$dir = 'tests/Unit/Modules/' . $name;
		if ( is_dir( $dir ) ) {
			$tests[] = $dir;
		}
	}

	$core = motored_check_core_files( $files );
	if ( array() !== $core ) {
		fwrite( STDOUT, 'WARNING: shared core changed (' . implode( ', ', $core ) . ").\n" );
		if ( is_dir( 'tests/Unit/Core' ) ) {
			$tests[] = 'tests/Unit/Core';
			fwrite( STDOUT, "Running tests/Unit/Core. Full `composer check` is still required before commit or deploy.\n" );
		} else {
			fwrite( STDOUT, "tests/Unit/Core is not in this plugin. Run `composer check` before commit or deploy.\n" );
		}
	}

	$stan = array();
	foreach ( $files as $file ) {
		if ( ! str_starts_with( $file, 'tests/' ) ) {
			$stan[] = $file;
		}
	}

	motored_check_execute( $files, $stan, $tests );
}

$motored_check_argv = $GLOBALS['argv'] ?? array();
if ( ! is_array( $motored_check_argv ) ) {
	$motored_check_argv = array();
}

$motored_check_cli = array();
foreach ( $motored_check_argv as $motored_check_arg ) {
	if ( is_string( $motored_check_arg ) ) {
		$motored_check_cli[] = $motored_check_arg;
	}
}

$motored_check_mode = $motored_check_cli[1] ?? '';
$motored_check_rest = array_slice( $motored_check_cli, 2 );

if ( 'module' === $motored_check_mode ) {
	motored_check_module( $motored_check_rest );
} elseif ( 'changed' === $motored_check_mode ) {
	motored_check_changed();
} else {
	fwrite( STDERR, "Usage:\n  composer check:module -- Shipping\n  composer check:changed\n" );
	exit( 1 );
}
