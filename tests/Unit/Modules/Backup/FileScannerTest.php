<?php
namespace Motored\Core\Tests\Unit\Modules\Backup;

use Motored\Core\Modules\Backup\FileScanner;
use Motored\Core\Modules\Backup\Scope;
use Motored\Core\Tests\Unit\TestCase;

final class FileScannerTest extends TestCase {

	private string $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->dir = Scope::norm( sys_get_temp_dir() ) . '/motored_scan_' . bin2hex( random_bytes( 4 ) );
		foreach ( array( 'site/a/b', 'site/skip', 'site/.git', 'work' ) as $d ) {
			mkdir( $this->dir . '/' . $d, 0777, true );
		}
		file_put_contents( $this->dir . '/site/root.txt', '12345' );
		file_put_contents( $this->dir . '/site/a/b/deep.txt', 'x' );
		file_put_contents( $this->dir . '/site/skip/no.txt', 'x' );
		file_put_contents( $this->dir . '/site/.git/HEAD', 'x' );
	}

	protected function tearDown(): void {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
		}
		rmdir( $this->dir );
		parent::tearDown();
	}

	public function test_lists_files_skips_excludes_and_drops_uncommitted_lines(): void {
		$work = $this->dir . '/work';
		FileScanner::init( $work, array( array( $this->dir . '/site', 'wp-content/' ) ) );
		// A crashed step left a line the state never committed.
		file_put_contents( $work . '/' . FileScanner::LIST_FILE, "ghost\t/nowhere\n", FILE_APPEND );

		$res = ( new FileScanner( $work, array( $this->dir . '/site/skip' ) ) )->step( microtime( true ) + 10 );

		$this->assertTrue( $res['done'] );
		$this->assertSame( 2, $res['files'] );
		$this->assertSame( 6, $res['bytes'] );
		$this->assertSame(
			"wp-content/root.txt\t" . $this->dir . "/site/root.txt\nwp-content/a/b/deep.txt\t" . $this->dir . "/site/a/b/deep.txt\n",
			file_get_contents( $work . '/' . FileScanner::LIST_FILE )
		);
	}

	public function test_scope_roots_and_excludes(): void {
		$this->assertSame( array( array( '/srv/wp/wp-content', 'wp-content/' ) ), Scope::roots( Scope::MINE, '/srv/wp/', '/srv/wp/wp-content' ) );
		$this->assertSame( array( array( '/srv/wp', 'wordpress/' ) ), Scope::roots( Scope::FULL, '/srv/wp/', '/srv/wp/wp-content' ) );
		$this->assertSame(
			array( array( '/srv/wp', 'wordpress/' ), array( '/srv/content', 'wordpress/wp-content/' ) ),
			Scope::roots( Scope::FULL, '/srv/wp/', '/srv/content' )
		);
		$excluded = Scope::excluded( 'C:\\site\\', 'C:\\site/wp-content', 'C:/site/wp-content/motored-backups-x', array( 'wp-content/uploads/2019' ) );
		$this->assertContains( 'C:/site/wp-content/motored-backups-x', $excluded );
		$this->assertContains( 'C:/site/wp-content/cache', $excluded );
		$this->assertContains( 'C:/site/wp-content/object-cache.php', $excluded );
		$this->assertContains( 'C:/site/wp-content/uploads/2019', $excluded );
	}
}
