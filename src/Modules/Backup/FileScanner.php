<?php
/**
 * Resumable file list builder.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Walks the backup roots depth-first and appends "name<TAB>absolute path" lines to `files.txt`.
 *
 * Its state (`scan.json`: pending folders, committed list size, totals) is replaced atomically after each
 * step; a crashed step is redone after truncating `files.txt` to the committed size, so no line is doubled.
 */
final class FileScanner {

	public const LIST_FILE  = 'files.txt';
	public const STATE_FILE = 'scan.json';

	/**
	 * Constructor.
	 *
	 * @param string            $work     Work folder of the job.
	 * @param array<int,string> $excluded Absolute normalized paths to skip (Scope::excluded()).
	 */
	public function __construct( private string $work, private array $excluded ) {
	}

	/**
	 * Creates the initial state.
	 *
	 * @param string                         $work  Work folder.
	 * @param list<array{0:string,1:string}> $roots Scope::roots().
	 */
	public static function init( string $work, array $roots ): void {
		self::save(
			$work,
			array(
				'stack'     => array_reverse( $roots ),
				'list_size' => 0,
				'files'     => 0,
				'bytes'     => 0,
				'skipped'   => 0,
			)
		);
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Work file in the protected backup folder.
		file_put_contents( $work . '/' . self::LIST_FILE, '' );
	}

	/**
	 * Scans folders until the deadline.
	 *
	 * @param float $deadline microtime(true) limit.
	 * @return array{done:bool,files:int,bytes:int,skipped:int}
	 * @throws \RuntimeException When the work files cannot be written.
	 */
	public function step( float $deadline ): array {
		$state = self::load( $this->work );
		$skip  = array_flip( $this->excluded );
		$names = array_flip( Scope::SKIP_NAMES );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming append of the file list.
		$list = fopen( $this->work . '/' . self::LIST_FILE, 'c+b' );
		if ( false === $list ) {
			throw new \RuntimeException( 'list_open' );
		}
		ftruncate( $list, $state['list_size'] );
		fseek( $list, 0, SEEK_END );

		while ( array() !== $state['stack'] && microtime( true ) < $deadline ) {
			$item = array_pop( $state['stack'] );
			if ( ! is_array( $item ) || ! isset( $item[0], $item[1] ) ) {
				continue;
			}
			$dir     = (string) $item[0];
			$prefix  = (string) $item[1];
			$entries = is_dir( $dir ) && is_readable( $dir ) ? scandir( $dir ) : false;
			if ( false === $entries ) {
				++$state['skipped'];
				continue;
			}
			$subdirs = array();
			$buffer  = '';
			$from    = isset( $item[2] ) ? max( 0, (int) $item[2] ) : 0;
			$count   = count( $entries );
			for ( $i = $from; $i < $count; $i++ ) {
				// A huge folder on a slow disk: stop here and continue from this entry in the next step.
				if ( $i > $from && 0 === $i % 200 && microtime( true ) >= $deadline ) {
					$subdirs[] = array( $dir, $prefix, $i );
					break;
				}
				$entry = $entries[ $i ];
				if ( '.' === $entry || '..' === $entry || isset( $names[ $entry ] ) ) {
					continue;
				}
				$path = $dir . '/' . $entry;
				if ( isset( $skip[ $path ] ) ) {
					continue;
				}
				if ( is_dir( $path ) ) {
					if ( 1 === preg_match( '/[\t\r\n]/', $entry ) ) {
						++$state['skipped'];
					} elseif ( ! is_link( $path ) ) {
						$subdirs[] = array( $path, $prefix . $entry . '/' );
					}
					continue;
				}
				if ( ! is_file( $path ) || ! is_readable( $path ) || 1 === preg_match( '/[\t\r\n]/', $entry ) ) {
					++$state['skipped'];
					continue;
				}
				$buffer .= $prefix . $entry . "\t" . $path . "\n";
				++$state['files'];
				$state['bytes'] += (int) filesize( $path );
			}
			// Depth-first, alphabetical: push in reverse so the first folder is popped first.
			foreach ( array_reverse( $subdirs ) as $sub ) {
				$state['stack'][] = $sub;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append of the file list.
			if ( '' !== $buffer && fwrite( $list, $buffer ) !== strlen( $buffer ) ) {
				throw new \RuntimeException( 'list_write' );
			}
		}

		fflush( $list );
		$stat = fstat( $list );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen above.
		fclose( $list );
		$state['list_size'] = is_array( $stat ) ? (int) $stat['size'] : 0;
		self::save( $this->work, $state );

		return array(
			'done'    => array() === $state['stack'],
			'files'   => (int) $state['files'],
			'bytes'   => (int) $state['bytes'],
			'skipped' => (int) $state['skipped'],
		);
	}

	/**
	 * Reads the state.
	 *
	 * @param string $work Work folder.
	 * @return array{stack:list<mixed>,list_size:int,files:int,bytes:int,skipped:int}
	 * @throws \RuntimeException When the state is missing.
	 */
	private static function load( string $work ): array {
		$raw  = is_readable( $work . '/' . self::STATE_FILE ) ? (string) file_get_contents( $work . '/' . self::STATE_FILE ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local work file.
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) || ! isset( $data['stack'] ) || ! is_array( $data['stack'] ) ) {
			throw new \RuntimeException( 'scan_state' );
		}
		return array(
			'stack'     => array_values( $data['stack'] ),
			'list_size' => max( 0, (int) ( $data['list_size'] ?? 0 ) ),
			'files'     => max( 0, (int) ( $data['files'] ?? 0 ) ),
			'bytes'     => max( 0, (int) ( $data['bytes'] ?? 0 ) ),
			'skipped'   => max( 0, (int) ( $data['skipped'] ?? 0 ) ),
		);
	}

	/**
	 * Replaces the state atomically (write + rename).
	 *
	 * @param string              $work  Work folder.
	 * @param array<string,mixed> $state State.
	 * @throws \RuntimeException When the state cannot be written.
	 */
	private static function save( string $work, array $state ): void {
		$tmp = $work . '/' . self::STATE_FILE . '.tmp';
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Work file in the protected backup folder.
		if ( false === file_put_contents( $tmp, (string) json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE ) )
			|| ! rename( $tmp, $work . '/' . self::STATE_FILE ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Atomic replace.
			throw new \RuntimeException( 'scan_save' );
		}
	}
}
