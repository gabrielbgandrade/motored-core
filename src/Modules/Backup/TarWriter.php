<?php
/**
 * Append-only, resumable tar(.gz) writer.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Writes POSIX ustar entries (PAX headers for long or non-ASCII names and files of 8 GB or more).
 *
 * Every open/close cycle (one Action Scheduler batch) appends ONE complete gzip member, so the archive grows
 * without rewriting what is already there. A multi-member gzip is standard (RFC 1952) and is read by gzip,
 * tar, 7-Zip, Windows tar/Explorer and PHP zlib. The caller persists the size close() returns; reopening with
 * that size truncates whatever a crashed batch left behind, so the archive is always consistent with the job.
 */
final class TarWriter {

	private const BLOCK = 512;

	/**
	 * File handle.
	 *
	 * @var resource
	 */
	private $handle;

	/**
	 * Deflate context of the gzip member being written (null = plain tar).
	 *
	 * @var \DeflateContext|null
	 */
	private ?\DeflateContext $deflate = null;

	/**
	 * Opens the archive and drops any byte past the committed size.
	 *
	 * @param string $path      Archive path.
	 * @param int    $committed Size recorded by the last successful batch.
	 * @param bool   $gzip      Whether to gzip (one member per open/close cycle).
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	public function __construct( string $path, int $committed, bool $gzip ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming append of a large archive.
		$handle = fopen( $path, 'c+b' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'archive_open' );
		}
		$this->handle = $handle;
		ftruncate( $handle, max( 0, $committed ) );
		fseek( $handle, 0, SEEK_END );
		if ( $gzip ) {
			$ctx = deflate_init( ZLIB_ENCODING_GZIP, array( 'level' => 5 ) );
			if ( false === $ctx ) {
				throw new \RuntimeException( 'deflate_init' );
			}
			$this->deflate = $ctx;
		}
	}

	/**
	 * Whether this PHP can gzip the archive.
	 */
	public static function gzip_available(): bool {
		return function_exists( 'deflate_init' ) && defined( 'ZLIB_ENCODING_GZIP' );
	}

	/**
	 * Writes the header(s) of one regular file.
	 *
	 * @param string $name  Path inside the archive (forward slashes).
	 * @param int    $size  Exact number of data bytes that will follow.
	 * @param int    $mtime Modification time.
	 */
	public function begin_entry( string $name, int $size, int $mtime ): void {
		$this->write( self::headers( $name, $size, $mtime ) );
	}

	/**
	 * Writes data bytes of the current entry.
	 *
	 * @param string $data Bytes.
	 * @throws \RuntimeException When the disk refuses the write.
	 */
	public function write( string $data ): void {
		if ( '' === $data ) {
			return;
		}
		if ( null !== $this->deflate ) {
			$data = deflate_add( $this->deflate, $data, ZLIB_NO_FLUSH );
			if ( false === $data ) {
				throw new \RuntimeException( 'archive_deflate' );
			}
			if ( '' === $data ) {
				return;
			}
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append.
		if ( fwrite( $this->handle, $data ) !== strlen( $data ) ) {
			throw new \RuntimeException( 'archive_write' );
		}
	}

	/**
	 * Pads the current entry to a 512-byte block.
	 *
	 * @param int $size Data size of the entry.
	 */
	public function end_entry( int $size ): void {
		$pad = ( self::BLOCK - ( $size % self::BLOCK ) ) % self::BLOCK;
		if ( $pad > 0 ) {
			$this->write( str_repeat( "\0", $pad ) );
		}
	}

	/**
	 * Writes the end-of-archive marker (two zero blocks).
	 */
	public function finish_archive(): void {
		$this->write( str_repeat( "\0", self::BLOCK * 2 ) );
	}

	/**
	 * Closes the gzip member and the file.
	 *
	 * @return int Archive size to persist as the new committed size.
	 * @throws \RuntimeException When the disk refuses the write.
	 */
	public function close(): int {
		if ( null !== $this->deflate ) {
			$tail          = deflate_add( $this->deflate, '', ZLIB_FINISH );
			$this->deflate = null;
			if ( false === $tail ) {
				throw new \RuntimeException( 'archive_deflate' );
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append.
			if ( '' !== $tail && fwrite( $this->handle, $tail ) !== strlen( $tail ) ) {
				throw new \RuntimeException( 'archive_write' );
			}
		}
		fflush( $this->handle );
		$stat = fstat( $this->handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen above.
		fclose( $this->handle );
		return is_array( $stat ) ? (int) $stat['size'] : 0;
	}

	/**
	 * Builds the ustar header, preceded by a PAX header when the name or size does not fit ustar.
	 *
	 * @param string $name  Path inside the archive.
	 * @param int    $size  Data size.
	 * @param int    $mtime Modification time.
	 */
	public static function headers( string $name, int $size, int $mtime ): string {
		$name   = ltrim( str_replace( '\\', '/', $name ), '/' );
		$split  = self::split_name( $name );
		$pax    = '';
		$big    = $size > 077777777777;
		$ascii  = 1 !== preg_match( '/[^\x20-\x7e]/', $name );
		$record = '';
		if ( null === $split || ! $ascii ) {
			$record .= self::pax_record( 'path', $name );
		}
		if ( $big ) {
			$record .= self::pax_record( 'size', (string) $size );
		}
		if ( '' !== $record ) {
			$short = 'PaxHeaders/' . substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '_', basename( $name ) ), -80 );
			$pax   = self::block( $short, '', strlen( $record ), $mtime, 'x' ) . $record;
			$pad   = ( self::BLOCK - ( strlen( $record ) % self::BLOCK ) ) % self::BLOCK;
			$pax  .= str_repeat( "\0", $pad );
			$split = null === $split || ! $ascii
				? array( '', substr( (string) preg_replace( '/[^\x20-\x7e]/', '_', $name ), -100 ) )
				: $split;
		}
		return $pax . self::block( $split[1], $split[0], $big ? 0 : $size, $mtime, '0' );
	}

	/**
	 * Splits a path into ustar prefix (max 155) + name (max 100), or null when impossible.
	 *
	 * @param string $name Path.
	 * @return array{0:string,1:string}|null
	 */
	private static function split_name( string $name ): ?array {
		if ( strlen( $name ) <= 100 ) {
			return array( '', $name );
		}
		// From the rightmost slash leftwards: the name part grows, the prefix shrinks.
		for ( $pos = strrpos( $name, '/' ); false !== $pos; $pos = $pos > 0 ? strrpos( substr( $name, 0, $pos ), '/' ) : false ) {
			$prefix = substr( $name, 0, $pos );
			$rest   = substr( $name, $pos + 1 );
			if ( strlen( $rest ) > 100 ) {
				return null;
			}
			if ( strlen( $prefix ) <= 155 && '' !== $rest ) {
				return array( $prefix, $rest );
			}
		}
		return null;
	}

	/**
	 * One PAX record: "<len> <key>=<value>\n", where len counts the whole record.
	 *
	 * @param string $key   Keyword.
	 * @param string $value Value.
	 */
	private static function pax_record( string $key, string $value ): string {
		$body = ' ' . $key . '=' . $value . "\n";
		$len  = strlen( $body ) + 1;
		$full = strlen( $len . $body );
		while ( $full !== $len ) {
			$len  = $full;
			$full = strlen( $len . $body );
		}
		return $len . $body;
	}

	/**
	 * One 512-byte ustar header block.
	 *
	 * @param string $name   Name (max 100 bytes).
	 * @param string $prefix Prefix (max 155 bytes).
	 * @param int    $size   Data size.
	 * @param int    $mtime  Modification time.
	 * @param string $type   Type flag ('0' file, 'x' PAX).
	 */
	private static function block( string $name, string $prefix, int $size, int $mtime, string $type ): string {
		$header = pack(
			'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
			$name,
			'0000644',
			'0000000',
			'0000000',
			sprintf( '%011o', $size ),
			sprintf( '%011o', max( 0, min( $mtime, 077777777777 ) ) ),
			'        ',
			$type,
			'',
			'ustar',
			'00',
			'',
			'',
			'',
			'',
			$prefix,
			''
		);
		$sum    = 0;
		for ( $i = 0; $i < self::BLOCK; $i++ ) {
			$sum += ord( $header[ $i ] );
		}
		return substr_replace( $header, sprintf( '%06o', $sum ) . "\0 ", 148, 8 );
	}
}
