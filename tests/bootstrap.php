<?php
/**
 * PHPUnit bootstrap: no WordPress is loaded; Brain Monkey stubs WordPress functions.
 *
 * @package Motored\Core
 */

require_once dirname( __DIR__ ) . '/vendor/autoload.php';

// Source files guard on ABSPATH.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/motored-core-abspath/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'ARRAY_N' ) ) {
	define( 'ARRAY_N', 'ARRAY_N' );
}

require_once dirname( __DIR__ ) . '/src/Autoloader.php';
\Motored\Core\Autoloader::register( dirname( __DIR__ ) . '/src/' );

// Plugin constants the sources read (the plugin main file defines them at runtime). Defined here so each test
// file also passes when run alone; test files keep their own guarded defines, which become no-ops.
// MOTORED_CORE_PATH is deliberately NOT defined here: several tests cover the fallback branch taken when it is absent.
if ( ! defined( 'MOTORED_CORE_VERSION' ) ) {
	define( 'MOTORED_CORE_VERSION', '0.0.0' );
}
if ( ! defined( 'MOTORED_CORE_URL' ) ) {
	define( 'MOTORED_CORE_URL', 'https://example.test/wp-content/plugins/motored-core/' );
}
if ( ! defined( 'MOTORED_CORE_BASENAME' ) ) {
	define( 'MOTORED_CORE_BASENAME', 'motored-core/motored-core.php' );
}

// Test classes (Motored\Core\Tests\...) are autoloaded by Composer (autoload-dev).

// Minimal PHPMailer for SMTP unit tests (WordPress is not loaded).
if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer' ) ) {
	require_once __DIR__ . '/stubs/phpmailer.php';
}

// Minimal WP_Error for transport-failure tests.
if ( ! class_exists( 'WP_Error' ) ) {
	// phpcs:ignore
	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
		public function get_error_message(): string { return $this->message; }
		public function get_error_code(): string { return $this->code; }
		public function get_error_data(): mixed { return $this->data; }
	}
}

// Minimal WP_Block (render_block_{name} third argument) for block-theme hook tests.
if ( ! class_exists( 'WP_Block' ) ) {
	// phpcs:ignore
	class WP_Block {
		/** @var array<string,mixed> */
		public $context = array();
	}
}
