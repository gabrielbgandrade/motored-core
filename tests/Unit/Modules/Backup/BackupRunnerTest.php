<?php
namespace Motored\Core\Tests\Unit\Modules\Backup;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Backup\BackupRunner;
use Motored\Core\Modules\Backup\Config;
use Motored\Core\Modules\Backup\FileScanner;
use Motored\Core\Modules\Backup\LocalDestination;
use Motored\Core\Modules\Backup\Scope;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

/**
 * End to end over a temporary wp-content and a fake $wpdb: scan -> dump -> archive -> finalize.
 */
final class BackupRunnerTest extends TestCase {

	private string $content = '';

	protected function setUp(): void {
		parent::setUp();
		if ( ! defined( 'WP_CONTENT_DIR' ) ) {
			define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
		}
		$this->content = Scope::norm( WP_CONTENT_DIR );
		self::rrmdir( $this->content );
		$this->tree(
			array(
				'plugins/motored-core/motored-core.php'  => '<?php // plugin',
				'plugins/motored-core/node_modules/x.js' => 'skip me',
				'themes/flatsome/.codegraph/index.db'   => 'skip me',
				'themes/flatsome/style.css'              => '/* theme */',
				'uploads/2026/12/tire.jpg'               => random_bytes( 3000 ),
				'uploads/wc-logs/fatal.log'              => 'skip me',
				'cache/page.html'                        => 'skip me',
				'object-cache.php'                       => 'skip me',
			)
		);

		$this->fake_storage();
		$this->fake_logger();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		BackupRunner::$test_scheduler = static fn(): bool => true;
		Functions\when( '__' )->returnArg();
		Functions\when( 'as_unschedule_all_actions' )->justReturn( null );
		Functions\when( 'wp_mkdir_p' )->alias( static fn( $d ) => is_dir( $d ) || mkdir( $d, 0777, true ) );
		Functions\when( 'wp_is_writable' )->alias( 'is_writable' );
		Functions\when( 'home_url' )->justReturn( 'https://motored.example' );
		Functions\when( 'site_url' )->justReturn( 'https://motored.example' );
		Functions\when( 'get_bloginfo' )->justReturn( '7.1' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_date' )->alias( static fn( $f, $ts = null ) => gmdate( $f, $ts ?? time() ) );
		Functions\when( 'wp_delete_file' )->alias( static fn( $f ) => @unlink( $f ) );
		Functions\when( 'wp_delete_file_from_directory' )->alias( static fn( $f ) => @unlink( $f ) );
		Functions\when( 'maybe_unserialize' )->alias( static fn( $v ) => is_string( $v ) ? unserialize( $v ) : $v );
		$this->fake_wpdb();
	}

	protected function tearDown(): void {
		BackupRunner::$test_scheduler = null;
		BackupRunner::$test_steps     = null;
		unset( $GLOBALS['wpdb'] );
		self::rrmdir( $this->content );
		parent::tearDown();
	}

	/**
	 * @param array<string,string> $files
	 */
	private function tree( array $files ): void {
		foreach ( $files as $rel => $body ) {
			$path = $this->content . '/' . $rel;
			if ( ! is_dir( dirname( $path ) ) ) {
				mkdir( dirname( $path ), 0777, true );
			}
			file_put_contents( $path, $body );
		}
	}

	private static function rrmdir( string $dir ): void {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) ? self::rrmdir( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}

	private function fake_wpdb(): void {
		$db              = \Mockery::mock( 'wpdb_fake' );
		$db->prefix      = 'wp_';
		$db->base_prefix = 'wp_';
		$db->charset     = 'utf8mb4';
		$db->options     = 'wp_options';
		$db->last_error  = '';
		$served          = false;
		$db->shouldReceive( 'esc_like' )->andReturnArg( 0 );
		$db->shouldReceive( 'prepare' )->andReturnUsing( static fn( $q, ...$a ) => $q . ' | ' . implode( ',', $a ) );
		$db->shouldReceive( 'get_col' )->andReturn( array( 'wp_posts' ) );
		$db->shouldReceive( 'get_row' )->andReturn( array( 'wp_posts', "CREATE TABLE `wp_posts` (\n `ID` bigint(20) unsigned NOT NULL,\n `post_title` text,\n PRIMARY KEY (`ID`)\n)" ) );
		$db->shouldReceive( 'get_var' )->andReturnUsing( fn() => isset( $this->options[ BackupRunner::JOB_OPTION ] ) ? serialize( $this->options[ BackupRunner::JOB_OPTION ] ) : null );
		$db->shouldReceive( 'get_results' )->andReturnUsing(
			static function ( $q ) use ( &$served ) {
				if ( str_starts_with( $q, 'SHOW FULL TABLES' ) ) {
					return array( array( 'wp_posts', 'BASE TABLE' ), array( 'wp_report_view', 'VIEW' ) );
				}
				if ( str_starts_with( $q, 'SHOW COLUMNS' ) ) {
					return array(
						array( 'Field' => 'ID', 'Type' => 'bigint(20) unsigned', 'Key' => 'PRI' ),
						array( 'Field' => 'post_title', 'Type' => 'text', 'Key' => '' ),
					);
				}
				if ( $served ) {
					return array();
				}
				$served = true;
				return array( array( '1', "Cubierta 120/70 'Pilot'" ), array( '2', null ) );
			}
		);
		$GLOBALS['wpdb'] = $db;
	}

	/**
	 * Runs batches until the job stops.
	 */
	private function drain(): array {
		$job = BackupRunner::status();
		for ( $i = 0; $i < 50 && 'running' === $job['status']; $i++ ) {
			( new BackupRunner() )->run_batch( $job['run_id'] );
			$job = BackupRunner::status();
		}
		return $job;
	}

	public function test_mine_backup_end_to_end(): void {
		$res = BackupRunner::start( Scope::MINE );
		$this->assertTrue( $res['ok'], $res['message'] );
		$this->assertFalse( $this->autoload[ BackupRunner::JOB_OPTION ] );
		$this->assertFalse( $this->autoload[ LocalDestination::DIR_OPTION ] );

		$job = $this->drain();
		$this->assertSame( 'completed', $job['status'], 'error: ' . $job['error'] );
		$path = LocalDestination::path( $job['archive'] );
		$this->assertNotNull( $path );
		$this->assertMatchesRegularExpression( '/^motored-example-mine-\d{8}-\d{6}-[a-f0-9]{8}\.tar\.gz$/', $job['archive'] );

		$files = TarWriterTest::read_tar( (string) $path );
		ksort( $files );
		$this->assertSame(
			array(
				'RESTORE.txt',
				'database.sql',
				'motored-backup.json',
				'wp-content/plugins/motored-core/motored-core.php',
				'wp-content/themes/flatsome/style.css',
				'wp-content/uploads/2026/12/tire.jpg',
			),
			array_keys( $files )
		);
		$this->assertStringContainsString( "INSERT INTO `wp_posts` VALUES\n(1,'Cubierta 120/70 \\'Pilot\\''),\n(2,NULL);", $files['database.sql'] );
		$this->assertStringContainsString( 'DROP TABLE IF EXISTS `wp_posts`;', $files['database.sql'] );
		$this->assertSame( 'mine', json_decode( $files['motored-backup.json'], true )['type'] );
		$this->assertSame( file_get_contents( $this->content . '/uploads/2026/12/tire.jpg' ), $files['wp-content/uploads/2026/12/tire.jpg'] );

		// Work folder removed; the backup folder is protected.
		$root = LocalDestination::root();
		$this->assertSame( array(), glob( $root . '/work-*' ) );
		$this->assertFileExists( $root . '/.htaccess' );
		$this->assertFileExists( $root . '/index.php' );
	}

	public function test_full_backup_puts_files_under_wordpress_and_retention_keeps_one(): void {
		$this->options['motored_backup'] = array( 'keep' => '1' );
		file_put_contents( ABSPATH . 'wp-load.php', '<?php // core' );

		BackupRunner::start( Scope::FULL );
		$first = $this->drain();
		$this->fake_wpdb();
		sleep( 1 );
		BackupRunner::start( Scope::FULL );
		$second = $this->drain();
		unlink( ABSPATH . 'wp-load.php' );

		$this->assertSame( 'completed', $second['status'] );
		$this->assertNull( LocalDestination::path( $first['archive'] ), 'older backup pruned' );
		$files = TarWriterTest::read_tar( (string) LocalDestination::path( $second['archive'] ) );
		$this->assertArrayHasKey( 'wordpress/wp-load.php', $files );
		$this->assertArrayHasKey( 'wordpress/wp-content/themes/flatsome/style.css', $files );
		$this->assertArrayNotHasKey( 'wordpress/wp-content/cache/page.html', $files );
	}

	public function test_refuses_unknown_type_and_a_second_run_then_cancel_cleans_up(): void {
		$this->assertFalse( BackupRunner::start( 'everything' )['ok'] );
		$this->assertTrue( BackupRunner::start( Scope::MINE )['ok'] );
		$this->assertFalse( BackupRunner::start( Scope::FULL )['ok'] );

		$work = BackupRunner::status()['work'];
		$this->assertFileExists( $work . '/' . FileScanner::STATE_FILE );
		$this->assertTrue( BackupRunner::cancel()['ok'] );
		$this->assertSame( 'cancelled', BackupRunner::status()['status'] );
		$this->assertDirectoryDoesNotExist( $work );

		// A batch queued before the cancel does nothing.
		( new BackupRunner() )->run_batch( BackupRunner::status()['run_id'] );
		$this->assertSame( 'cancelled', BackupRunner::status()['status'] );
	}

	public function test_failed_batch_marks_the_job_and_removes_work_files(): void {
		BackupRunner::start( Scope::MINE );
		$GLOBALS['wpdb']->last_error = 'gone away';
		$job = $this->drain();
		$this->assertSame( 'failed', $job['status'] );
		$this->assertSame( 'db_error', $job['error'] );
		$this->assertDirectoryDoesNotExist( $job['work'] );
	}

	public function test_names_are_validated(): void {
		$this->assertTrue( LocalDestination::valid_name( 'motored-com-ar-full-20261204-153000-a1b2c3d4.tar.gz' ) );
		$this->assertSame( 'mine', LocalDestination::type_of( 'site-mine-20261204-153000-a1b2c3d4.tar' ) );
		$this->assertFalse( LocalDestination::valid_name( '../wp-config.php' ) );
		$this->assertFalse( LocalDestination::valid_name( 'site-full-20261204-153000-a1b2c3d4.tar.gz.php' ) );
		$this->assertNull( LocalDestination::path( '../../wp-config.php' ) );
		$this->assertFalse( LocalDestination::valid_name( "site-full-20261204-153000-a1b2c3d4.tar.gz\n" ) );
	}

	public function test_retention_follows_the_name_timestamp_not_the_mtime(): void {
		$root = LocalDestination::ensure();
		$old  = $root . '/site-mine-20250101-000000-aaaaaaaa.tar.gz';
		$new  = $root . '/site-mine-20261204-120000-bbbbbbbb.tar.gz';
		file_put_contents( $old, 'old' );
		file_put_contents( $new, 'new' );
		touch( $new, time() - 3600 );
		touch( $old, time() );

		$this->assertSame( 1, ( new LocalDestination() )->prune( Scope::MINE, 1 ) );
		$this->assertFileExists( $new );
		$this->assertFileDoesNotExist( $old );
	}

	public function test_a_redone_last_dump_batch_lists_the_extras_once(): void {
		BackupRunner::$test_steps = 1;
		BackupRunner::start( Scope::MINE );
		$id = BackupRunner::status()['run_id'];
		( new BackupRunner() )->run_batch( $id );
		$this->assertSame( 'dump', BackupRunner::status()['phase'] );
		$snapshot = $this->options[ BackupRunner::JOB_OPTION ];
		( new BackupRunner() )->run_batch( $id );
		$this->assertSame( 'archive', BackupRunner::status()['phase'] );

		// The batch that dumped and wrote the extras "crashed" before saving: it runs again from the last saved
		// state, over the files it already wrote.
		$this->options[ BackupRunner::JOB_OPTION ] = $snapshot;
		( new BackupRunner() )->run_batch( $id );
		$job = BackupRunner::status();
		$this->assertSame( 'archive', $job['phase'], $job['status'] . ' ' . $job['error'] );

		$this->assertCount( $job['files'] + 3, (array) file( $job['work'] . '/' . FileScanner::LIST_FILE ) );
		$this->assertSame( 1, substr_count( (string) file_get_contents( $job['work'] . '/database.sql' ), 'FOREIGN_KEY_CHECKS=1' ) );
	}

	public function test_a_batch_never_recreates_a_removed_work_folder(): void {
		BackupRunner::start( Scope::MINE );
		$job = BackupRunner::status();
		LocalDestination::remove_work( $job['work'] );
		( new BackupRunner() )->run_batch( $job['run_id'] );

		$this->assertDirectoryDoesNotExist( $job['work'] );
		$this->assertSame( 'failed', BackupRunner::status()['status'] );
	}
}
