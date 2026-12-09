<?php
namespace Motored\Core\Tests\Unit\Modules\Backup;

use Motored\Core\Modules\Backup\SqlDumper;
use Motored\Core\Tests\Unit\TestCase;

final class SqlDumperTest extends TestCase {

	public function test_values_are_escaped_like_mysql(): void {
		$this->assertSame( 'NULL', SqlDumper::value( null, 'text' ) );
		$this->assertSame( '42', SqlDumper::value( '42', 'int' ) );
		$this->assertSame( "'42; DROP'", SqlDumper::value( '42; DROP', 'int' ) );
		$this->assertSame( '-1.5', SqlDumper::value( '-1.5', 'num' ) );
		$this->assertSame( "'it\\'s \\\"x\\\" a\\\\b\\nc\\r\\0\\Z 100%'", SqlDumper::value( "it's \"x\" a\\b\nc\r\0\x1a 100%", 'text' ) );
		$this->assertSame( '0x00ff', SqlDumper::value( "\x00\xff", 'bin' ) );
		$this->assertSame( "''", SqlDumper::value( '', 'bin' ) );
		$this->assertSame( "'a:1:{s:3:\\\"key\\\";s:2:\\\"ñ\\'\\\";}'", SqlDumper::value( 'a:1:{s:3:"key";s:2:"ñ\'";}', 'text' ) );
	}

	public function test_column_kinds_and_table_names(): void {
		$this->assertSame( 'int', SqlDumper::kind( 'bigint(20) unsigned' ) );
		$this->assertSame( 'int', SqlDumper::kind( 'tinyint(1)' ) );
		$this->assertSame( 'num', SqlDumper::kind( 'decimal(19,4)' ) );
		$this->assertSame( 'bin', SqlDumper::kind( 'longblob' ) );
		$this->assertSame( 'bin', SqlDumper::kind( 'varbinary(16)' ) );
		$this->assertSame( 'text', SqlDumper::kind( 'longtext' ) );
		$this->assertSame( 'text', SqlDumper::kind( 'datetime' ) );
		$this->assertSame( 'text', SqlDumper::kind( "enum('binary','blob')" ), 'enum values are not the base type' );
		$this->assertSame( 'bin', SqlDumper::kind( 'bit(1)' ) );
		$this->assertTrue( SqlDumper::valid_table( 'wp_wc_orders' ) );
		$this->assertFalse( SqlDumper::valid_table( 'wp_x`; DROP' ) );
		$this->assertStringContainsString( "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';", SqlDumper::header( 'https://example.test' ) );
	}

	private function wpdb( array $rows ): \Mockery\MockInterface {
		$db             = \Mockery::mock( 'wpdb_fake' );
		$db->prefix     = 'wp_';
		$db->last_error = '';
		$db->shouldReceive( 'prepare' )->andReturnUsing( static fn( $q, ...$a ) => $q . ' | ' . implode( ',', $a ) );
		$db->shouldReceive( 'get_results' )->andReturnUsing(
			static function ( $q ) use ( $rows ) {
				if ( str_starts_with( $q, 'SHOW COLUMNS' ) ) {
					return array(
						array( 'Field' => 'id', 'Type' => 'bigint(20) unsigned', 'Key' => 'PRI' ),
						array( 'Field' => 'name', 'Type' => 'varchar(20)', 'Key' => '' ),
					);
				}
				return $rows;
			}
		);
		return $db;
	}

	public function test_tables_skip_views(): void {
		$db = \Mockery::mock( 'wpdb_fake' );
		$db->prefix     = 'wp_';
		$db->last_error = '';
		$db->shouldReceive( 'esc_like' )->andReturnArg( 0 );
		$db->shouldReceive( 'prepare' )->andReturnUsing( static fn( $q, ...$a ) => $q . ' | ' . implode( ',', $a ) );
		$db->shouldReceive( 'get_results' )->andReturn( array( array( 'wp_users', 'BASE TABLE' ), array( 'wp_sales_view', 'VIEW' ), array( 'wp_posts', 'BASE TABLE' ) ) );
		$this->assertSame( array( 'wp_posts', 'wp_users' ), ( new SqlDumper( $db ) )->tables() );
	}

	public function test_rows_page_by_integer_primary_key(): void {
		$db   = $this->wpdb( array( array( '7', "O'Neil" ), array( '9', null ) ) );
		$dump = new SqlDumper( $db );
		$cols = $dump->columns( 'wp_t' );
		$this->assertSame( 'id', $cols['key'] );
		$this->assertSame( 0, $cols['index'] );

		$res = $dump->rows( 'wp_t', $cols, '', 2 );
		$this->assertSame( "INSERT INTO `wp_t` VALUES\n(7,'O\\'Neil'),\n(9,NULL);\n", $res['sql'] );
		$this->assertSame( '9', $res['cursor'] );
		$this->assertFalse( $res['done'] );

		$res = $dump->rows( 'wp_t', $cols, '9', 5 );
		$this->assertTrue( $res['done'] );
	}

	public function test_rows_without_key_page_by_offset_and_db_errors_throw(): void {
		$db   = $this->wpdb( array( array( 'a', 'b' ) ) );
		$dump = new SqlDumper( $db );
		$cols = array(
			'kinds' => array( 'text', 'text' ),
			'key'   => '',
			'index' => -1,
		);
		$res  = $dump->rows( 'wp_t', $cols, '10', 500 );
		$this->assertSame( '11', $res['cursor'] );
		$this->assertTrue( $res['done'] );

		$db->last_error = 'Table is gone';
		$this->expectException( \RuntimeException::class );
		$dump->rows( 'wp_t', $cols, '0', 500 );
	}
}
