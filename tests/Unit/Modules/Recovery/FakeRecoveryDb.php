<?php
namespace Motored\Core\Tests\Unit\Modules\Recovery;

/**
 * In-memory stand-in for $wpdb that understands only the Recovery queries used by the capture flow.
 * prepare() keeps the SQL and its arguments apart, so each query is matched by its fixed fragments.
 */
final class FakeRecoveryDb {

	public string $prefix = 'wp_';
	public int $insert_id = 0;
	/** @var array<int,array<string,mixed>> */
	public array $rows = array();
	/** @var list<array<string,mixed>> */
	public array $events = array();

	/**
	 * @param string $sql  SQL with placeholders.
	 * @param mixed  ...$args Arguments (or one array of them).
	 * @return array{sql:string,args:list<mixed>}
	 */
	public function prepare( string $sql, ...$args ): array {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return array(
			'sql'  => $sql,
			'args' => array_values( $args ),
		);
	}

	/**
	 * @param array{sql:string,args:list<mixed>} $q Prepared query.
	 * @return array<string,mixed>|null
	 */
	public function get_row( array $q, $output = null ): ?array {
		$sql  = $q['sql'];
		$args = $q['args'];
		if ( str_contains( $sql, 'WHERE session_key = %s AND status = %s AND type = %s' ) ) {
			return $this->first( fn( array $r ): bool => $r['session_key'] === $args[0] && $r['status'] === $args[1] && $r['type'] === $args[2] );
		}
		if ( str_contains( $sql, 'WHERE session_key = %s AND id <> %d' ) ) {
			return $this->first( fn( array $r ): bool => $r['session_key'] === $args[0] && $r['id'] !== (int) $args[1] );
		}
		if ( str_contains( $sql, 'WHERE session_key = %s LIMIT 1' ) ) {
			return $this->first( fn( array $r ): bool => $r['session_key'] === $args[0] );
		}
		if ( str_contains( $sql, 'WHERE type = %s AND status = %s AND (' ) ) {
			$i       = 2;
			$tracked = 0;
			$t_user  = 0;
			$email   = '';
			$since   = '';
			$e_user  = 0;
			if ( str_contains( $sql, '(id = %d AND user_id IN' ) ) {
				$tracked = (int) $args[ $i++ ];
				$t_user  = (int) $args[ $i++ ];
			}
			if ( str_contains( $sql, '(email = %s' ) ) {
				$email  = (string) $args[ $i++ ];
				$since  = (string) $args[ $i++ ];
				$e_user = (int) $args[ $i++ ];
			}
			$owner = fn( array $r, int $uid ): bool => in_array( (int) ( $r['user_id'] ?? 0 ), array( 0, $uid ), true );
			$hits  = array_values(
				array_filter(
					$this->rows,
					fn( array $r ): bool => $r['type'] === $args[0] && $r['status'] === $args[1]
						&& ( ( $tracked > 0 && $r['id'] === $tracked && $owner( $r, $t_user ) )
							|| ( '' !== $email && $r['email'] === $email && $r['last_activity_gmt'] >= $since && $e_user > 0 && (int) ( $r['user_id'] ?? 0 ) === $e_user ) )
				)
			);
			usort( $hits, fn( array $a, array $b ): int => array( $b['id'] === $tracked, $b['last_activity_gmt'] ) <=> array( $a['id'] === $tracked, $a['last_activity_gmt'] ) );
			return $hits[0] ?? null;
		}
		throw new \RuntimeException( 'Unexpected query: ' . $sql );
	}

	/**
	 * @param array{sql:string,args:list<mixed>} $q Prepared query.
	 */
	public function get_var( array $q ) {
		$dates = array_column( $this->rows, 'created_gmt' );
		return array() === $dates ? null : max( $dates );
	}

	/**
	 * @param array<string,mixed> $data Row.
	 */
	public function insert( string $table, array $data, $formats = null ) {
		if ( str_ends_with( $table, 'recovery_events' ) ) {
			$this->events[] = $data;
			return 1;
		}
		$this->insert_id                = count( $this->rows ) + 100;
		$this->rows[ $this->insert_id ] = array_merge(
			array(
				'step'        => '',
				'email'       => '',
				'phone'       => '',
				'first_name'  => '',
				'session_key' => null,
			),
			$data,
			array( 'id' => $this->insert_id )
		);
		return 1;
	}

	/**
	 * @param array<string,mixed> $data  Values.
	 * @param array<string,mixed> $where Conditions.
	 */
	public function update( string $table, array $data, array $where, $formats = null, $where_formats = null ) {
		$id = (int) $where['id'];
		if ( ! isset( $this->rows[ $id ] ) || ( isset( $where['status'] ) && $this->rows[ $id ]['status'] !== $where['status'] ) ) {
			return 0;
		}
		$this->rows[ $id ] = array_merge( $this->rows[ $id ], $data );
		return 1;
	}

	/**
	 * @param array{sql:string,args:list<mixed>} $q Prepared query.
	 */
	public function query( array $q ) {
		if ( str_contains( $q['sql'], 'DELETE' ) && str_contains( $q['sql'], 'WHERE id IN' ) ) {
			foreach ( $q['args'] as $id ) {
				unset( $this->rows[ (int) $id ] );
			}
		}
		return 1;
	}

	/**
	 * @param callable(array<string,mixed>):bool $match Filter.
	 * @return array<string,mixed>|null
	 */
	private function first( callable $match ): ?array {
		foreach ( $this->rows as $row ) {
			if ( $match( $row ) ) {
				return $row;
			}
		}
		return null;
	}
}
