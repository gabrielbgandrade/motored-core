<?php
/**
 * Backup job: Action Scheduler batches scan -> dump -> archive -> finalize.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * One job at a time, state in `motored_backup_job` (autoload=false). Each batch works for Config::time_budget()
 * seconds and queues the next one. Every work file is appended and its committed size stored with the job, so a
 * batch killed halfway is simply redone (files are truncated back to the committed size).
 *
 * @phpstan-type Job array{status:string,run_id:string,type:string,trigger:string,phase:string,gzip:bool,work:string,created_ts:int,updated_ts:int,finished_gmt:string,error:string,files:int,bytes:int,skipped:int,tables:list<string>,list_size:int,table_i:int,cursor:string,table_started:bool,rows:int,sql_size:int,list_pos:int,arch_size:int,cur:array<string,mixed>,done_files:int,done_bytes:int,archive:string,archive_size:int}
 */
final class BackupRunner {

	public const HOOK          = 'motored_backup_batch';
	public const JOB_OPTION    = 'motored_backup_job';
	public const LOCK_BUCKET   = 'backup';
	public const LOCK_TTL      = 300;
	public const STALE_SECONDS = 600;

	private const ROWS_PER_QUERY = 200;
	private const SLICE_BYTES    = 4194304;
	private const CHUNK          = 1048576;
	private const SQL_FILE       = 'database.sql';
	private const MANIFEST_FILE  = 'motored-backup.json';
	private const RESTORE_FILE   = 'RESTORE.txt';
	private const ARCHIVE_PART   = 'archive.part';
	private const EXTRA_FILES    = 3;

	/**
	 * Optional test scheduler override: fn( int $ts, string $hook, list<string> $args ): bool.
	 *
	 * @var \Closure|null
	 */
	public static ?\Closure $test_scheduler = null;

	/**
	 * Optional test cap on phase steps per batch (null = until the time budget).
	 *
	 * @var int|null
	 */
	public static ?int $test_steps = null;

	/**
	 * Registers the batch listener.
	 */
	public function register(): void {
		add_action( self::HOOK, array( $this, 'run_batch' ), 10, 1 );
	}

	/**
	 * Current or last job.
	 *
	 * @return Job
	 */
	public static function status(): array {
		return self::sanitize( get_option( self::JOB_OPTION, array() ) );
	}

	/**
	 * Whether a job is running and not stale.
	 *
	 * @param array<string,mixed> $job Job.
	 * @phpstan-param Job $job
	 */
	public static function is_active( array $job ): bool {
		return 'running' === $job['status'] && ( time() - $job['updated_ts'] ) < self::STALE_SECONDS;
	}

	/**
	 * Starts a backup. Usable later by a schedule (trigger "schedule").
	 *
	 * @param string $type    Scope::FULL or Scope::MINE.
	 * @param string $trigger manual|schedule.
	 * @return array{ok:bool,message:string}
	 */
	public static function start( string $type, string $trigger = 'manual' ): array {
		if ( ! in_array( $type, Scope::types(), true ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'Unknown backup type.', 'motored-core' ),
			);
		}
		if ( self::is_active( self::status() ) ) {
			return array(
				'ok'      => false,
				'message' => __( 'A backup is already running. Wait for it to finish or cancel it first.', 'motored-core' ),
			);
		}

		try {
			$root = LocalDestination::ensure();
			LocalDestination::sweep_work();
			$run_id = bin2hex( random_bytes( 4 ) );
			$work   = $root . '/work-' . $run_id;
			if ( wp_mkdir_p( $work ) ) {
				FileScanner::init( $work, Scope::roots( $type, ABSPATH, WP_CONTENT_DIR ) );
			} else {
				$work = '';
			}
		} catch ( \Throwable $e ) {
			Logger::error( 'Backup could not start.', array( 'code' => $e->getMessage() ) );
			$work = '';
		}
		if ( '' === $work ) {
			return array(
				'ok'      => false,
				'message' => __( 'Could not create the backup folder. Check that wp-content is writable (or the MOTORED_BACKUP_DIR constant).', 'motored-core' ),
			);
		}

		$job = self::sanitize(
			array(
				'status'     => 'running',
				'run_id'     => $run_id,
				'type'       => $type,
				'trigger'    => 'schedule' === $trigger ? 'schedule' : 'manual',
				'phase'      => 'scan',
				'gzip'       => TarWriter::gzip_available(),
				'work'       => $work,
				'created_ts' => time(),
				'updated_ts' => time(),
			)
		);
		update_option( self::JOB_OPTION, $job, false );

		if ( self::can_schedule() ) {
			ActionScheduler::unschedule_hook( self::HOOK );
			if ( self::schedule_batch( time(), array( $run_id ) ) ) {
				return array(
					'ok'      => true,
					'message' => __( 'Backup started in the background. This page shows its progress; refresh it to update.', 'motored-core' ),
				);
			}
		}

		( new self() )->run_batch( $run_id );
		return array(
			'ok'      => true,
			'message' => __( 'Action Scheduler is unavailable: ran the first step of the backup. Click Resume to continue.', 'motored-core' ),
		);
	}

	/**
	 * Re-queues a running (usually stale) job from its saved position.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function resume(): array {
		$job = self::status();
		if ( 'running' !== $job['status'] || '' === $job['run_id'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'There is no backup to resume.', 'motored-core' ),
			);
		}
		$job['updated_ts'] = time();
		update_option( self::JOB_OPTION, $job, false );
		if ( self::can_schedule() ) {
			ActionScheduler::unschedule_hook( self::HOOK );
			if ( self::schedule_batch( time(), array( $job['run_id'] ) ) ) {
				return array(
					'ok'      => true,
					'message' => __( 'Backup resumed in the background.', 'motored-core' ),
				);
			}
		}
		( new self() )->run_batch( $job['run_id'] );
		return array(
			'ok'      => true,
			'message' => __( 'Ran the next step of the backup.', 'motored-core' ),
		);
	}

	/**
	 * Cancels the running job and removes its work files.
	 *
	 * @return array{ok:bool,message:string}
	 */
	public static function cancel(): array {
		ActionScheduler::unschedule_hook( self::HOOK );
		$job = self::status();
		if ( 'running' !== $job['status'] ) {
			return array(
				'ok'      => false,
				'message' => __( 'There is no backup to cancel.', 'motored-core' ),
			);
		}
		$job['status']       = 'cancelled';
		$job['updated_ts']   = time();
		$job['finished_gmt'] = gmdate( 'Y-m-d H:i:s' );
		update_option( self::JOB_OPTION, $job, false );

		$found = false;
		Cache::get( 'run_' . $job['run_id'], self::LOCK_BUCKET, $found );
		if ( ! $found ) {
			// A batch holding the lock removes the folder itself when it sees the cancel.
			LocalDestination::remove_work( $job['work'] );
		}
		return array(
			'ok'      => true,
			'message' => __( 'Backup cancelled.', 'motored-core' ),
		);
	}

	/**
	 * Action Scheduler callback: works until the time budget and queues the next batch.
	 *
	 * @param mixed $run_id Job id.
	 */
	public function run_batch( $run_id = '' ): void {
		$id = is_string( $run_id ) ? $run_id : '';
		if ( 1 !== preg_match( '/^[a-f0-9]{8,16}\z/', $id ) ) {
			return;
		}
		// Lock first, then read the job: a second chain never works from a stale copy.
		$lock = 'run_' . $id;
		if ( ! Cache::add( $lock, '1', self::LOCK_TTL, self::LOCK_BUCKET ) ) {
			return;
		}
		$job = self::sanitize( self::fresh_option( self::JOB_OPTION ) );
		if ( 'running' !== $job['status'] || $id !== $job['run_id'] ) {
			Cache::delete( $lock, self::LOCK_BUCKET );
			return;
		}

		try {
			$deadline = microtime( true ) + Config::time_budget();
			$steps    = self::$test_steps ?? PHP_INT_MAX;
			while ( 'running' === $job['status'] && microtime( true ) < $deadline && $steps-- > 0 ) {
				// A cancel (or a new run) stops the work before the next step, and always before finalize.
				if ( ! self::still_current( $id ) ) {
					break;
				}
				match ( $job['phase'] ) {
					'scan'     => $this->step_scan( $job, $deadline ),
					'dump'     => $this->step_dump( $job, $deadline ),
					'archive'  => $this->step_archive( $job, $deadline ),
					default    => $this->finalize( $job ),
				};
			}

			if ( ! self::still_current( $id ) ) {
				LocalDestination::remove_work( $job['work'] );
				return;
			}
			$job['updated_ts'] = time();
			update_option( self::JOB_OPTION, $job, false );
			if ( 'running' === $job['status'] && self::can_schedule() ) {
				self::schedule_batch( time() + 1, array( $id ) );
			}
		} catch ( \Throwable $e ) {
			if ( self::still_current( $id ) ) {
				Logger::error(
					'Backup failed.',
					array(
						'code'  => $e->getMessage(),
						'phase' => $job['phase'],
						'type'  => $job['type'],
					)
				);
				$job['status']       = 'failed';
				$job['error']        = substr( $e->getMessage(), 0, 60 );
				$job['updated_ts']   = time();
				$job['finished_gmt'] = gmdate( 'Y-m-d H:i:s' );
				update_option( self::JOB_OPTION, $job, false );
			}
			LocalDestination::remove_work( $job['work'] );
		} finally {
			Cache::delete( $lock, self::LOCK_BUCKET );
		}
	}

	/**
	 * Builds the file list; then checks disk space and lists the tables.
	 *
	 * @param array<string,mixed> $job      Job (by reference).
	 * @phpstan-param Job $job
	 * @param float               $deadline Time limit.
	 * @throws \RuntimeException When the disk is too full.
	 */
	private function step_scan( array &$job, float $deadline ): void {
		$excluded = Scope::excluded( ABSPATH, WP_CONTENT_DIR, LocalDestination::root(), Config::excludes() );
		$res      = ( new FileScanner( $job['work'], $excluded ) )->step( $deadline );

		$job['files']   = $res['files'];
		$job['bytes']   = $res['bytes'];
		$job['skipped'] = $res['skipped'];
		if ( ! $res['done'] ) {
			return;
		}

		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( $job['work'] ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Disabled on some hosts.
		if ( is_float( $free ) && $free < $res['bytes'] + 64 * 1048576 ) {
			throw new \RuntimeException( 'disk_full' );
		}

		$list = $job['work'] . '/' . FileScanner::LIST_FILE;
		clearstatcache( true, $list );
		$job['list_size'] = is_file( $list ) ? (int) filesize( $list ) : 0;

		global $wpdb;
		$job['tables']        = ( new SqlDumper( $wpdb ) )->tables();
		$job['table_i']       = 0;
		$job['cursor']        = '';
		$job['table_started'] = false;
		$job['phase']         = 'dump';
	}

	/**
	 * Dumps tables into database.sql; at the end writes the manifest and queues the extra files.
	 *
	 * @param array<string,mixed> $job      Job (by reference).
	 * @phpstan-param Job $job
	 * @param float               $deadline Time limit.
	 * @throws \RuntimeException On a write or database error.
	 */
	private function step_dump( array &$job, float $deadline ): void {
		global $wpdb;
		$dumper = new SqlDumper( $wpdb );
		$sql    = self::open_append( $job['work'] . '/' . self::SQL_FILE, $job['sql_size'] );
		$cols   = array();
		$limit  = self::ROWS_PER_QUERY;

		try {
			if ( 0 === $job['sql_size'] ) {
				self::put( $sql, SqlDumper::header( (string) home_url() ) );
			}
			while ( microtime( true ) < $deadline ) {
				if ( $job['table_i'] >= count( $job['tables'] ) ) {
					self::put( $sql, SqlDumper::footer() );
					$job['phase'] = 'archive';
					break;
				}
				$table = $job['tables'][ $job['table_i'] ];
				if ( ! $job['table_started'] ) {
					self::put( $sql, $dumper->schema( $table ) );
					$job['table_started'] = true;
				}
				$cols[ $table ] = $cols[ $table ] ?? $dumper->columns( $table );
				$res            = $dumper->rows( $table, $cols[ $table ], $job['cursor'], $limit );
				self::put( $sql, $res['sql'] );
				$job['cursor'] = $res['cursor'];
				$job['rows']  += $res['rows'];
				// Keep memory flat on tables with big rows (post_content, blobs): shrink the slice when it was
				// heavy, grow it back when it was light.
				$weight = strlen( $res['sql'] );
				$limit  = $weight > self::SLICE_BYTES ? max( 1, intdiv( $limit, 4 ) ) : ( $weight < intdiv( self::SLICE_BYTES, 4 ) ? min( self::ROWS_PER_QUERY, $limit * 2 ) : $limit );
				unset( $res['sql'] );
				if ( $res['done'] ) {
					self::put( $sql, "\n" );
					++$job['table_i'];
					$job['cursor']        = '';
					$job['table_started'] = false;
					$limit                = self::ROWS_PER_QUERY;
				}
			}
		} finally {
			$job['sql_size'] = self::close_handle( $sql );
		}

		if ( 'archive' === $job['phase'] ) {
			$this->write_extras( $job );
		}
	}

	/**
	 * Writes the manifest and restore notes and appends the three extra files to the file list.
	 *
	 * @param array<string,mixed> $job Job (by reference).
	 * @phpstan-param Job $job
	 * @throws \RuntimeException On a write error.
	 */
	private function write_extras( array &$job ): void {
		global $wpdb;
		$work     = $job['work'];
		$manifest = array(
			'generator'    => 'motored-core',
			'version'      => defined( 'MOTORED_CORE_VERSION' ) ? MOTORED_CORE_VERSION : '',
			'type'         => $job['type'],
			'created_gmt'  => gmdate( 'Y-m-d H:i:s' ),
			'home'         => (string) home_url(),
			'siteurl'      => (string) site_url(),
			'table_prefix' => (string) $wpdb->base_prefix,
			'wp_version'   => (string) get_bloginfo( 'version' ),
			'php_version'  => PHP_VERSION,
			'db_charset'   => (string) $wpdb->charset,
			'tables'       => count( $job['tables'] ),
			'files'        => $job['files'],
			'layout'       => array(
				'files'    => Scope::FULL === $job['type'] ? 'wordpress/' : 'wp-content/',
				'database' => self::SQL_FILE,
			),
		);
		$extras   = array(
			self::MANIFEST_FILE => (string) wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
			self::RESTORE_FILE  => self::restore_notes( $job['type'], (string) home_url(), (string) $wpdb->base_prefix ),
		);
		$lines    = self::SQL_FILE . "\t" . $work . '/' . self::SQL_FILE . "\n";
		foreach ( $extras as $name => $body ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Work file in the protected backup folder.
			if ( false === file_put_contents( $work . '/' . $name, $body ) ) {
				throw new \RuntimeException( 'extras_write' );
			}
			$lines .= $name . "\t" . $work . '/' . $name . "\n";
		}
		// Back to the size the scan committed, so a redone batch never lists the extras twice.
		$list = self::open_append( $work . '/' . FileScanner::LIST_FILE, $job['list_size'] );
		try {
			self::put( $list, $lines );
		} finally {
			self::close_handle( $list );
		}
		$job['list_pos'] = 0;
	}

	/**
	 * Appends files to the archive, streaming big ones across batches.
	 *
	 * @param array<string,mixed> $job      Job (by reference).
	 * @phpstan-param Job $job
	 * @param float               $deadline Time limit.
	 * @throws \RuntimeException On a read or write error.
	 */
	private function step_archive( array &$job, float $deadline ): void {
		if ( ! is_dir( $job['work'] ) ) {
			throw new \RuntimeException( 'work_missing' );
		}
		$tar = new TarWriter( $job['work'] . '/' . self::ARCHIVE_PART, $job['arch_size'], $job['gzip'] );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Sequential read of the file list.
		$list = fopen( $job['work'] . '/' . FileScanner::LIST_FILE, 'rb' );
		if ( false === $list ) {
			$tar->close();
			throw new \RuntimeException( 'list_open' );
		}

		try {
			fseek( $list, $job['list_pos'] );
			while ( microtime( true ) < $deadline ) {
				if ( array() === $job['cur'] ) {
					$line = fgets( $list );
					if ( false === $line ) {
						$tar->finish_archive();
						$job['phase'] = 'finalize';
						break;
					}
					$job['list_pos'] = (int) ftell( $list );
					$parts           = explode( "\t", rtrim( $line, "\r\n" ), 2 );
					$path            = $parts[1] ?? '';
					if ( '' === $parts[0] || '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
						++$job['skipped'];
						continue;
					}
					clearstatcache( true, $path );
					$size = (int) filesize( $path );
					$tar->begin_entry( $parts[0], $size, (int) filemtime( $path ) );
					$job['cur'] = array(
						'path' => $path,
						'size' => $size,
						'done' => 0,
					);
				}
				$this->stream_current( $job, $tar, $deadline );
			}
		} finally {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen above.
			fclose( $list );
			$job['arch_size'] = $tar->close();
		}
	}

	/**
	 * Writes (the rest of) the current file. A file that shrank or vanished is padded with zeros so the
	 * archive stays valid; one that grew is cut at the size written in its header.
	 *
	 * @param array<string,mixed> $job      Job (by reference).
	 * @phpstan-param Job $job
	 * @param TarWriter           $tar      Archive.
	 * @param float               $deadline Time limit.
	 */
	private function stream_current( array &$job, TarWriter $tar, float $deadline ): void {
		$path = (string) ( $job['cur']['path'] ?? '' );
		$size = (int) ( $job['cur']['size'] ?? 0 );
		$done = (int) ( $job['cur']['done'] ?? 0 );
		$src  = $done < $size ? @fopen( $path, 'rb' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming read; a vanished file is handled below.
		if ( false !== $src && $done > 0 ) {
			fseek( $src, $done );
		}
		while ( $done < $size ) {
			$want  = min( self::CHUNK, $size - $done );
			$chunk = false !== $src ? fread( $src, $want ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming read.
			if ( false === $chunk || '' === $chunk ) {
				// The file vanished or shrank: pad to the size already written in the header, one chunk at a time
				// (a multi-GB str_repeat() would exhaust memory).
				while ( $done < $size ) {
					$pad = min( self::CHUNK, $size - $done );
					$tar->write( str_repeat( "\0", $pad ) );
					$done += $pad;
				}
				break;
			}
			$tar->write( $chunk );
			$done += strlen( $chunk );
			if ( microtime( true ) >= $deadline ) {
				break;
			}
		}
		if ( false !== $src ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen above.
			fclose( $src );
		}
		if ( $done < $size ) {
			$job['cur']['done'] = $done;
			return;
		}
		$tar->end_entry( $size );
		$job['cur'] = array();
		++$job['done_files'];
		$job['done_bytes'] += $size;
	}

	/**
	 * Moves the archive to the destination, applies retention and clears the work folder.
	 *
	 * @param array<string,mixed> $job Job (by reference).
	 * @phpstan-param Job $job
	 * @throws \RuntimeException When the archive cannot be stored.
	 */
	private function finalize( array &$job ): void {
		$part  = $job['work'] . '/' . self::ARCHIVE_PART;
		$name  = LocalDestination::name_for( $job['type'], (string) home_url(), (string) wp_date( 'Ymd-His' ), $job['gzip'] );
		$local = new LocalDestination();
		clearstatcache( true, $part );
		$size = is_file( $part ) ? (int) filesize( $part ) : 0;
		if ( ! $local->store( $part, $name ) ) {
			throw new \RuntimeException( 'store' );
		}
		LocalDestination::remove_work( $job['work'] );
		$pruned = $local->prune( $job['type'], Config::keep() );

		$job['status']       = 'completed';
		$job['phase']        = 'done';
		$job['archive']      = $name;
		$job['archive_size'] = $size;
		$job['finished_gmt'] = gmdate( 'Y-m-d H:i:s' );
		Logger::info(
			'Backup finished.',
			array(
				'type'    => $job['type'],
				'files'   => $job['done_files'],
				'tables'  => count( $job['tables'] ),
				'size'    => $size,
				'skipped' => $job['skipped'],
				'pruned'  => $pruned,
			)
		);
		/**
		 * Fires when a backup archive is finished and stored locally (hook for future remote destinations,
		 * which must upload from their own Action Scheduler action).
		 *
		 * @param string $name Archive file name (LocalDestination::path() gives its path).
		 * @param string $type Backup type (full|mine).
		 */
		do_action( 'motored_backup_completed', $name, $job['type'] );
	}

	/**
	 * Short restore guide placed inside the archive.
	 *
	 * @param string $type   Backup type.
	 * @param string $home   Site URL.
	 * @param string $prefix Table prefix.
	 */
	private static function restore_notes( string $type, string $home, string $prefix ): string {
		$lines = array(
			__( 'Motored Core backup', 'motored-core' ),
			/* translators: %s: site URL. */
			sprintf( __( 'Site: %s', 'motored-core' ), $home ),
			/* translators: %s: database table prefix, e.g. wp_. */
			sprintf( __( 'Table prefix: %s (use the same $table_prefix in wp-config.php).', 'motored-core' ), $prefix ),
			'',
			Scope::FULL === $type
				? __( '1. Copy the contents of the "wordpress" folder to the web folder (e.g. C:\xampp\htdocs\motored).', 'motored-core' )
				: __( '1. Install a clean WordPress (e.g. the EasyPanel template) and replace its wp-content folder with the "wp-content" folder of this backup.', 'motored-core' ),
			__( '2. Create an empty database (utf8mb4) and import database.sql (phpMyAdmin, or "mysql -u USER -p DATABASE < database.sql" for big files).', 'motored-core' ),
			Scope::FULL === $type
				? __( '3. Edit wp-config.php: DB_NAME, DB_USER, DB_PASSWORD and DB_HOST of the new server.', 'motored-core' )
				: __( '3. Check that wp-config.php of the new install uses the database you imported and the same table prefix.', 'motored-core' ),
			__( '4. If the address changes, replace the old URL with the new one keeping serialized data valid: wp search-replace "OLD_URL" "NEW_URL" --all-tables --precise', 'motored-core' ),
			__( '5. Log in, save Settings > Permalinks once and enable the object cache again if the server has Redis.', 'motored-core' ),
			'',
		);
		return implode( "\n", $lines );
	}

	/**
	 * Opens a work file for appending, truncated to its committed size.
	 *
	 * @param string $path      File.
	 * @param int    $committed Committed size.
	 * @return resource
	 * @throws \RuntimeException When it cannot be opened.
	 */
	private static function open_append( string $path, int $committed ) {
		if ( ! is_dir( dirname( $path ) ) ) {
			// Removed by a cancel: never recreate work files.
			throw new \RuntimeException( 'work_missing' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming append of the dump.
		$handle = fopen( $path, 'c+b' );
		if ( false === $handle ) {
			throw new \RuntimeException( 'sql_open' );
		}
		ftruncate( $handle, max( 0, $committed ) );
		fseek( $handle, 0, SEEK_END );
		return $handle;
	}

	/**
	 * Writes to a work file.
	 *
	 * @param resource $handle File.
	 * @param string   $data   Bytes.
	 * @throws \RuntimeException When the disk refuses the write.
	 */
	private static function put( $handle, string $data ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Streaming append of the dump.
		if ( '' !== $data && fwrite( $handle, $data ) !== strlen( $data ) ) {
			throw new \RuntimeException( 'sql_write' );
		}
	}

	/**
	 * Flushes and closes a work file.
	 *
	 * @param resource $handle File.
	 * @return int Its size.
	 */
	private static function close_handle( $handle ): int {
		fflush( $handle );
		$stat = fstat( $handle );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen.
		fclose( $handle );
		return is_array( $stat ) ? (int) $stat['size'] : 0;
	}

	/**
	 * Normalizes a stored job.
	 *
	 * @param mixed $raw Stored value.
	 * @return Job
	 */
	public static function sanitize( $raw ): array {
		$raw    = is_array( $raw ) ? $raw : array();
		$str    = static fn( string $k ): string => isset( $raw[ $k ] ) && is_scalar( $raw[ $k ] ) ? (string) $raw[ $k ] : '';
		$int    = static fn( string $k ): int => isset( $raw[ $k ] ) && is_numeric( $raw[ $k ] ) ? max( 0, (int) $raw[ $k ] ) : 0;
		$status = $str( 'status' );
		$tables = array();
		foreach ( isset( $raw['tables'] ) && is_array( $raw['tables'] ) ? $raw['tables'] : array() as $table ) {
			if ( is_string( $table ) && SqlDumper::valid_table( $table ) ) {
				$tables[] = $table;
			}
		}
		return array(
			'status'        => in_array( $status, array( 'running', 'completed', 'failed', 'cancelled' ), true ) ? $status : 'idle',
			'run_id'        => preg_match( '/^[a-f0-9]{8,16}$/', $str( 'run_id' ) ) ? $str( 'run_id' ) : '',
			'type'          => in_array( $str( 'type' ), Scope::types(), true ) ? $str( 'type' ) : Scope::FULL,
			'trigger'       => 'schedule' === $str( 'trigger' ) ? 'schedule' : 'manual',
			'phase'         => in_array( $str( 'phase' ), array( 'scan', 'dump', 'archive', 'finalize', 'done' ), true ) ? $str( 'phase' ) : 'scan',
			'gzip'          => ! empty( $raw['gzip'] ),
			'work'          => $str( 'work' ),
			'created_ts'    => $int( 'created_ts' ),
			'updated_ts'    => $int( 'updated_ts' ),
			'finished_gmt'  => $str( 'finished_gmt' ),
			'error'         => $str( 'error' ),
			'files'         => $int( 'files' ),
			'bytes'         => $int( 'bytes' ),
			'skipped'       => $int( 'skipped' ),
			'tables'        => $tables,
			'list_size'     => $int( 'list_size' ),
			'table_i'       => $int( 'table_i' ),
			'cursor'        => $str( 'cursor' ),
			'table_started' => ! empty( $raw['table_started'] ),
			'rows'          => $int( 'rows' ),
			'sql_size'      => $int( 'sql_size' ),
			'list_pos'      => $int( 'list_pos' ),
			'arch_size'     => $int( 'arch_size' ),
			'cur'           => isset( $raw['cur'] ) && is_array( $raw['cur'] ) ? $raw['cur'] : array(),
			'done_files'    => $int( 'done_files' ),
			'done_bytes'    => $int( 'done_bytes' ),
			'archive'       => LocalDestination::valid_name( $str( 'archive' ) ) ? $str( 'archive' ) : '',
			'archive_size'  => $int( 'archive_size' ),
		);
	}

	/**
	 * Files the archive phase handles (scanned files + database.sql + manifest + restore notes).
	 *
	 * @param array<string,mixed> $job Job.
	 * @phpstan-param Job $job
	 */
	public static function total_entries( array $job ): int {
		return $job['files'] + self::EXTRA_FILES;
	}

	/**
	 * Whether the stored job is still this running run (a cancel or a new run may have happened meanwhile).
	 *
	 * @param string $id Run id.
	 */
	private static function still_current( string $id ): bool {
		$fresh = self::sanitize( self::fresh_option( self::JOB_OPTION ) );
		return 'running' === $fresh['status'] && $fresh['run_id'] === $id;
	}

	/**
	 * Reads an option bypassing every cache layer.
	 *
	 * @param string $name Option name.
	 * @return mixed
	 */
	private static function fresh_option( string $name ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! is_callable( array( $wpdb, 'get_var' ) ) ) {
			return get_option( $name, array() );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Deliberately uncached state check, once per batch.
		$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
		return is_string( $raw ) ? maybe_unserialize( $raw ) : array();
	}

	/**
	 * Whether background scheduling is possible.
	 */
	private static function can_schedule(): bool {
		return null !== self::$test_scheduler || ActionScheduler::available();
	}

	/**
	 * Queues one batch.
	 *
	 * @param int               $timestamp Unix time.
	 * @param array<int,string> $args      Hook args.
	 */
	private static function schedule_batch( int $timestamp, array $args ): bool {
		if ( null !== self::$test_scheduler ) {
			return (bool) ( self::$test_scheduler )( $timestamp, self::HOOK, $args );
		}
		return ActionScheduler::schedule( $timestamp, self::HOOK, $args );
	}
}
