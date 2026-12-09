<?php
/**
 * Chunked MySQL dump through $wpdb.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Produces a mysqldump-compatible script (DROP + CREATE + multi-row INSERT) one slice of rows at a time.
 * Tables with a single integer primary key page by key (fast on big tables); the rest page by OFFSET.
 */
final class SqlDumper {

	/**
	 * Flush an INSERT statement once it reaches this many bytes (well under max_allowed_packet).
	 */
	private const STATEMENT_BYTES = 524288;

	/**
	 * Database.
	 *
	 * @var \wpdb
	 */
	private object $db;

	/**
	 * Constructor.
	 *
	 * @param object $db Database ($wpdb; untyped natively so unit tests can pass a double).
	 * @phpstan-param \wpdb $db
	 */
	public function __construct( object $db ) {
		$this->db = $db;
	}

	/**
	 * Tables of this site (same prefix), sorted.
	 *
	 * @return list<string>
	 * @throws \RuntimeException On a database error.
	 */
	public function tables(): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup reads the live schema.
		// FULL: views come back as "VIEW" and are skipped (dumped as a table they would break the restore).
		$rows = $this->db->get_results( $this->db->prepare( 'SHOW FULL TABLES LIKE %s', $this->db->esc_like( $this->db->prefix ) . '%' ), ARRAY_N );
		$this->assert_ok();
		$out = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$name = is_array( $row ) ? ( $row[0] ?? null ) : null;
			$type = is_array( $row ) ? strtoupper( (string) ( $row[1] ?? 'BASE TABLE' ) ) : '';
			if ( is_string( $name ) && 'BASE TABLE' === $type && self::valid_table( $name ) ) {
				$out[] = $name;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Script header.
	 *
	 * @param string $home Site URL, for the comment.
	 */
	public static function header( string $home ): string {
		return "-- Motored Core backup (database)\n"
			. '-- Site: ' . str_replace( array( "\n", "\r" ), '', $home ) . "\n"
			. '-- Created (UTC): ' . gmdate( 'Y-m-d H:i:s' ) . "\n\n"
			. "/*!40101 SET NAMES utf8mb4 */;\n"
			. "SET FOREIGN_KEY_CHECKS=0;\n"
			. "SET UNIQUE_CHECKS=0;\n"
			. "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n\n";
	}

	/**
	 * Script footer.
	 */
	public static function footer(): string {
		return "SET FOREIGN_KEY_CHECKS=1;\nSET UNIQUE_CHECKS=1;\n-- End of dump\n";
	}

	/**
	 * DROP + CREATE of one table.
	 *
	 * @param string $table Table name.
	 * @throws \RuntimeException On a database error.
	 */
	public function schema( string $table ): string {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup reads the live schema.
		$row = $this->db->get_row( $this->db->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
		$this->assert_ok();
		$create = is_array( $row ) && isset( $row[1] ) && is_string( $row[1] ) ? $row[1] : '';
		if ( '' === $create ) {
			throw new \RuntimeException( 'show_create_table' );
		}
		return "--\n-- Table " . self::ident( $table ) . "\n--\n"
			. 'DROP TABLE IF EXISTS ' . self::ident( $table ) . ";\n"
			. rtrim( $create, "; \n" ) . ";\n\n";
	}

	/**
	 * Column kinds and the paging key of a table.
	 *
	 * @param string $table Table name.
	 * @return array{kinds:list<string>,key:string,index:int}
	 * @throws \RuntimeException On a database error.
	 */
	public function columns( string $table ): array {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Backup reads the live schema.
		$cols = $this->db->get_results( $this->db->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$this->assert_ok();
		$kinds   = array();
		$primary = array();
		foreach ( is_array( $cols ) ? array_values( $cols ) : array() as $pos => $col ) {
			$type    = isset( $col['Type'] ) && is_string( $col['Type'] ) ? $col['Type'] : '';
			$kinds[] = self::kind( $type );
			if ( isset( $col['Key'] ) && 'PRI' === $col['Key'] && isset( $col['Field'] ) && is_string( $col['Field'] ) ) {
				$primary[] = array( $col['Field'], self::kind( $type ), $pos );
			}
		}
		$keyed = 1 === count( $primary ) && 'int' === $primary[0][1];
		return array(
			'kinds' => $kinds,
			'key'   => $keyed ? $primary[0][0] : '',
			'index' => $keyed ? (int) $primary[0][2] : -1,
		);
	}

	/**
	 * Dumps the next slice of rows.
	 *
	 * @param string                                         $table  Table name.
	 * @param array{kinds:list<string>,key:string,index:int} $cols From columns().
	 * @param string                                         $cursor Last key (key paging) or row offset; '' = start.
	 * @param int                                            $limit  Rows per slice.
	 * @return array{sql:string,cursor:string,rows:int,done:bool}
	 * @throws \RuntimeException On a database error.
	 */
	public function rows( string $table, array $cols, string $cursor, int $limit ): array {
		$key   = $cols['key'];
		$index = '' !== $key ? $cols['index'] : -1;
		if ( '' !== $key ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged backup read.
			$rows = $this->db->get_results(
				'' === $cursor
					? $this->db->prepare( 'SELECT * FROM %i ORDER BY %i ASC LIMIT %d', $table, $key, $limit )
					: $this->db->prepare( 'SELECT * FROM %i WHERE %i > %d ORDER BY %i ASC LIMIT %d', $table, $key, (int) $cursor, $key, $limit ),
				ARRAY_N
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Paged backup read.
			$rows = $this->db->get_results( $this->db->prepare( 'SELECT * FROM %i LIMIT %d OFFSET %d', $table, $limit, (int) $cursor ), ARRAY_N );
		}
		$this->assert_ok();
		$rows = is_array( $rows ) ? $rows : array();

		$sql   = '';
		$batch = array();
		$bytes = 0;
		$last  = $cursor;
		foreach ( $rows as $row ) {
			$values = array();
			foreach ( array_values( (array) $row ) as $i => $value ) {
				$values[] = self::value( null === $value ? null : (string) $value, $cols['kinds'][ $i ] ?? 'text' );
			}
			$tuple   = '(' . implode( ',', $values ) . ')';
			$batch[] = $tuple;
			$bytes  += strlen( $tuple );
			if ( $index >= 0 ) {
				$last = (string) ( array_values( (array) $row )[ $index ] ?? $last );
			}
			if ( $bytes >= self::STATEMENT_BYTES ) {
				$sql  .= self::insert( $table, $batch );
				$batch = array();
				$bytes = 0;
			}
		}
		if ( array() !== $batch ) {
			$sql .= self::insert( $table, $batch );
		}
		$count = count( $rows );
		return array(
			'sql'    => $sql,
			'cursor' => $index >= 0 ? $last : (string) ( (int) $cursor + $count ),
			'rows'   => $count,
			'done'   => $count < $limit,
		);
	}

	/**
	 * SQL literal of one value.
	 *
	 * @param string|null $value Raw value from $wpdb.
	 * @param string      $kind  int|num|bin|text.
	 */
	public static function value( ?string $value, string $kind ): string {
		if ( null === $value ) {
			return 'NULL';
		}
		if ( ( 'int' === $kind || 'num' === $kind ) && is_numeric( $value ) && 1 === preg_match( '/^-?[0-9.eE+-]+$/', $value ) ) {
			return $value;
		}
		if ( 'bin' === $kind ) {
			return '' === $value ? "''" : '0x' . bin2hex( $value );
		}
		return "'" . self::escape( $value ) . "'";
	}

	/**
	 * Escapes a string literal the way mysql_real_escape_string does (no placeholder magic of $wpdb).
	 *
	 * @param string $value Raw value.
	 */
	public static function escape( string $value ): string {
		return strtr(
			$value,
			array(
				'\\'   => '\\\\',
				"\0"   => '\\0',
				"\n"   => '\\n',
				"\r"   => '\\r',
				"'"    => "\\'",
				'"'    => '\\"',
				"\x1a" => '\\Z',
			)
		);
	}

	/**
	 * Value kind of a MySQL column type.
	 *
	 * @param string $type Column type as SHOW COLUMNS prints it.
	 */
	public static function kind( string $type ): string {
		$type = strtolower( $type );
		if ( 1 === preg_match( '/^(tiny|small|medium|big)?int\b|^integer\b/', $type ) ) {
			return 'int';
		}
		if ( 1 === preg_match( '/^(decimal|numeric|float|double|real)\b/', $type ) ) {
			return 'num';
		}
		if ( 1 === preg_match( '/^(tiny|medium|long)?blob\b|^(var)?binary\b|^bit\b/', $type ) ) {
			return 'bin';
		}
		return 'text';
	}

	/**
	 * Whether a table name is safe to quote with backticks.
	 *
	 * @param string $table Table name.
	 */
	public static function valid_table( string $table ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_$]{1,64}$/', $table );
	}

	/**
	 * Backtick-quoted identifier (names are validated by valid_table()).
	 *
	 * @param string $name Identifier.
	 */
	private static function ident( string $name ): string {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	/**
	 * One multi-row INSERT.
	 *
	 * @param string            $table  Table name.
	 * @param array<int,string> $tuples Row tuples.
	 */
	private static function insert( string $table, array $tuples ): string {
		return 'INSERT INTO ' . self::ident( $table ) . " VALUES\n" . implode( ",\n", $tuples ) . ";\n";
	}

	/**
	 * Throws when the last query failed.
	 *
	 * @throws \RuntimeException On a database error.
	 */
	private function assert_ok(): void {
		if ( '' !== (string) $this->db->last_error ) {
			throw new \RuntimeException( 'db_error' );
		}
	}
}
