<?php
namespace Motored\Core\Tests\Unit\Modules\Backup;

use Motored\Core\Modules\Backup\TarWriter;
use Motored\Core\Tests\Unit\TestCase;

final class TarWriterTest extends TestCase {

	private string $dir = '';

	protected function setUp(): void {
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/motored_tar_' . bin2hex( random_bytes( 4 ) );
		mkdir( $this->dir );
	}

	protected function tearDown(): void {
		foreach ( (array) glob( $this->dir . '/*' ) as $file ) {
			unlink( (string) $file );
		}
		rmdir( $this->dir );
		parent::tearDown();
	}

	/**
	 * Minimal tar reader (ustar + PAX path) over a possibly multi-member gzip.
	 *
	 * @return array<string,string> name => data
	 */
	public static function read_tar( string $path, bool $gzip = true ): array {
		$raw = (string) file_get_contents( ( $gzip ? 'compress.zlib://' : '' ) . $path );
		$out = array();
		$pos = 0;
		$pax = array();
		while ( $pos + 512 <= strlen( $raw ) ) {
			$h = substr( $raw, $pos, 512 );
			if ( str_repeat( "\0", 512 ) === $h ) {
				break;
			}
			$sum = 0;
			for ( $i = 0; $i < 512; $i++ ) {
				$sum += ( $i >= 148 && $i < 156 ) ? 32 : ord( $h[ $i ] );
			}
			self::assertSame( $sum, octdec( trim( substr( $h, 148, 7 ), "\0 " ) ), 'header checksum' );
			$name   = rtrim( substr( $h, 0, 100 ), "\0" );
			$prefix = rtrim( substr( $h, 345, 155 ), "\0" );
			$size   = (int) octdec( trim( substr( $h, 124, 12 ), "\0 " ) );
			$type   = $h[156];
			$data   = substr( $raw, $pos + 512, $size );
			$pos   += 512 + (int) ( ceil( $size / 512 ) * 512 );
			if ( 'x' === $type ) {
				preg_match_all( '/\d+ (\w+)=(.*)\n/U', $data, $m, PREG_SET_ORDER );
				foreach ( $m as $rec ) {
					$pax[ $rec[1] ] = $rec[2];
				}
				continue;
			}
			$full         = $pax['path'] ?? ( '' !== $prefix ? $prefix . '/' . $name : $name );
			$out[ $full ] = $data;
			$pax          = array();
		}
		return $out;
	}

	public function test_writes_readable_entries_with_long_and_unicode_names(): void {
		$path  = $this->dir . '/a.tar.gz';
		$long  = 'wp-content/' . str_repeat( 'dir/', 30 ) . 'file.php';
		$huge  = 'wp-content/' . str_repeat( 'x', 120 ) . '.txt';
		$utf8  = 'wp-content/uploads/cubierta-ñandú.jpg';
		$files = array(
			'database.sql' => "INSERT INTO t VALUES ('a');\n",
			$long          => str_repeat( 'L', 513 ),
			$huge          => '',
			$utf8          => random_bytes( 2000 ),
		);
		$tar = new TarWriter( $path, 0, true );
		foreach ( $files as $name => $data ) {
			$tar->begin_entry( $name, strlen( $data ), 1700000000 );
			$tar->write( $data );
			$tar->end_entry( strlen( $data ) );
		}
		$tar->finish_archive();
		$size = $tar->close();

		$this->assertSame( filesize( $path ), $size );
		$this->assertSame( "\x1f\x8b", substr( (string) file_get_contents( $path ), 0, 2 ) );
		$this->assertSame( $files, self::read_tar( $path ) );
	}

	public function test_resumes_across_gzip_members_and_drops_uncommitted_bytes(): void {
		$path = $this->dir . '/b.tar.gz';
		$big  = random_bytes( 3000 );

		// Batch 1: header + first part of a big file.
		$tar = new TarWriter( $path, 0, true );
		$tar->begin_entry( 'big.bin', strlen( $big ), 1 );
		$tar->write( substr( $big, 0, 1000 ) );
		$committed = $tar->close();

		// A crashed batch appended garbage that the job never committed.
		file_put_contents( $path, 'garbage-garbage', FILE_APPEND );

		// Batch 2: resumes from the committed size.
		$tar = new TarWriter( $path, $committed, true );
		$tar->write( substr( $big, 1000 ) );
		$tar->end_entry( strlen( $big ) );
		$tar->begin_entry( 'small.txt', 2, 1 );
		$tar->write( 'ok' );
		$tar->end_entry( 2 );
		$tar->finish_archive();
		$tar->close();

		$this->assertSame(
			array(
				'big.bin'   => $big,
				'small.txt' => 'ok',
			),
			self::read_tar( $path )
		);
	}

	public function test_plain_tar_without_gzip(): void {
		$path = $this->dir . '/c.tar';
		$tar  = new TarWriter( $path, 0, false );
		$tar->begin_entry( 'a.txt', 3, 1 );
		$tar->write( 'abc' );
		$tar->end_entry( 3 );
		$tar->finish_archive();
		$size = $tar->close();

		$this->assertSame( 0, $size % 512 );
		$this->assertSame( array( 'a.txt' => 'abc' ), self::read_tar( $path, false ) );
	}

	public function test_huge_size_goes_to_a_pax_record(): void {
		$headers = TarWriter::headers( 'video.mp4', 9000000000, 1 );
		$this->assertStringContainsString( ' size=9000000000', $headers );
		$this->assertSame( 0, strlen( $headers ) % 512 );
	}
}
