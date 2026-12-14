<?php
namespace Motored\Core\Tests\Unit\Support;

use Motored\Core\Support\Assets;
use Motored\Core\Tests\Unit\TestCase;

final class AssetsTest extends TestCase {

	public function test_version_falls_back_to_the_plugin_version_without_a_readable_file(): void {
		$this->assertSame( MOTORED_CORE_VERSION, Assets::version( 'assets/js/does-not-exist.js' ) );
	}

	public function test_versioned_url_appends_the_encoded_version(): void {
		$url = Assets::versioned_url( '/assets/css/does-not-exist.css' );
		$this->assertSame( MOTORED_CORE_URL . 'assets/css/does-not-exist.css?ver=' . rawurlencode( MOTORED_CORE_VERSION ), $url );
	}

	public function test_version_is_the_file_mtime_when_the_plugin_path_is_known(): void {
		if ( ! defined( 'MOTORED_CORE_PATH' ) ) {
			$this->markTestSkipped( 'MOTORED_CORE_PATH is not defined in this run.' );
		}
		$file = MOTORED_CORE_PATH . 'assets/js/motored-ui.js';
		$this->assertFileExists( $file );
		$this->assertSame( (string) filemtime( $file ), Assets::version( 'assets/js/motored-ui.js' ) );
	}

	public function test_every_enqueue_versions_its_asset_through_the_helper(): void {
		$root = dirname( __DIR__, 3 ) . '/src';
		$it   = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) );
		$bad  = array();
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$src = (string) file_get_contents( $file->getPathname() );
			// A hand-written version (MOTORED_CORE_VERSION alone or with a suffix) right after an own asset URL.
			if ( preg_match( "/MOTORED_CORE_URL \\. 'assets\\/[^']+'\\s*,\\s*(?:array\\([^()]*\\)|\\$\\w+)\\s*,\\s*MOTORED_CORE_VERSION/", $src ) ) {
				$bad[] = substr( $file->getPathname(), strlen( $root ) + 1 );
			}
		}
		$this->assertSame( array(), $bad, 'Use Support\\Assets::version() so a changed file always busts caches.' );
	}
}
