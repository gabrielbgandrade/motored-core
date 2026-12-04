<?php
/**
 * Protected backup folder on this server.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Folder `wp-content/motored-backups-<random>/` (or the `MOTORED_BACKUP_DIR` constant, ideally outside the
 * web root). It gets deny files for Apache/IIS and a random name for servers that ignore them (nginx); archive
 * names carry a random token too. Archives are only served by BackupAdmin's authenticated download handler.
 */
final class LocalDestination implements Destination {

	public const DIR_OPTION = 'motored_backup_dir';

	/**
	 * Archive name pattern: {host}-{type}-{Ymd}-{His}-{token}.tar[.gz].
	 */
	private const NAME_RE = '/^[a-z0-9-]{1,60}-(full|mine)-\d{8}-\d{6}-[a-f0-9]{8}\.tar(?:\.gz)?\z/';

	/**
	 * Destination id.
	 */
	public function id(): string {
		return 'local';
	}

	/**
	 * Absolute folder (normalized, no trailing slash). Creates the random token once (autoload=false).
	 */
	public static function root(): string {
		if ( defined( 'MOTORED_BACKUP_DIR' ) && is_string( MOTORED_BACKUP_DIR ) && '' !== MOTORED_BACKUP_DIR ) {
			return Scope::norm( MOTORED_BACKUP_DIR );
		}
		$token = get_option( self::DIR_OPTION, '' );
		if ( ! is_string( $token ) || 1 !== preg_match( '/^[a-f0-9]{16}$/', $token ) ) {
			$token = bin2hex( random_bytes( 8 ) );
			update_option( self::DIR_OPTION, $token, false );
		}
		return Scope::norm( WP_CONTENT_DIR ) . '/motored-backups-' . $token;
	}

	/**
	 * Creates the folder and its deny files.
	 *
	 * @return string Folder.
	 * @throws \RuntimeException When the folder is not writable.
	 */
	public static function ensure(): string {
		$root = self::root();
		if ( ! is_dir( $root ) && ! wp_mkdir_p( $root ) ) {
			throw new \RuntimeException( 'backup_dir' );
		}
		$files = array(
			'.htaccess'  => "# Motored backups: never served directly.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
		);
		foreach ( $files as $file => $body ) {
			if ( ! is_file( $root . '/' . $file ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Deny file of the backup folder.
				file_put_contents( $root . '/' . $file, $body );
			}
		}
		if ( ! wp_is_writable( $root ) ) {
			throw new \RuntimeException( 'backup_dir' );
		}
		return $root;
	}

	/**
	 * Archive name.
	 *
	 * @param string $type Backup type.
	 * @param string $home Site URL.
	 * @param string $date Local date "Ymd-His".
	 * @param bool   $gzip Whether the archive is gzipped.
	 */
	public static function name_for( string $type, string $home, string $date, bool $gzip ): string {
		$host = strtolower( (string) wp_parse_url( $home, PHP_URL_HOST ) );
		$host = trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $host ), '-' );
		$host = '' !== $host ? substr( $host, 0, 40 ) : 'site';
		return $host . '-' . $type . '-' . $date . '-' . bin2hex( random_bytes( 4 ) ) . ( $gzip ? '.tar.gz' : '.tar' );
	}

	/**
	 * Whether a name is a valid archive name.
	 *
	 * @param string $name File name.
	 */
	public static function valid_name( string $name ): bool {
		return 1 === preg_match( self::NAME_RE, $name );
	}

	/**
	 * Backup type of an archive name ('' when invalid).
	 *
	 * @param string $name File name.
	 */
	public static function type_of( string $name ): string {
		return 1 === preg_match( self::NAME_RE, $name, $m ) ? $m[1] : '';
	}

	/**
	 * Path of a stored archive, or null.
	 *
	 * @param string $name File name.
	 */
	public static function path( string $name ): ?string {
		if ( ! self::valid_name( $name ) ) {
			return null;
		}
		$path = self::root() . '/' . $name;
		return is_file( $path ) ? $path : null;
	}

	/**
	 * Moves the finished archive into the folder.
	 *
	 * @param string $path Finished archive (inside the work folder).
	 * @param string $name Archive name.
	 */
	public function store( string $path, string $name ): bool {
		if ( ! self::valid_name( $name ) || ! is_file( $path ) ) {
			return false;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-folder move of the finished archive.
		return rename( $path, self::root() . '/' . $name );
	}

	/**
	 * Stored archives, newest first.
	 *
	 * @return list<array{name:string,type:string,size:int,time:int}>
	 */
	public function all(): array {
		$root = self::root();
		$list = is_dir( $root ) ? scandir( $root ) : false;
		$out  = array();
		foreach ( is_array( $list ) ? $list : array() as $name ) {
			$type = self::type_of( $name );
			if ( '' === $type || ! is_file( $root . '/' . $name ) ) {
				continue;
			}
			$out[] = array(
				'name' => $name,
				'type' => $type,
				'size' => (int) filesize( $root . '/' . $name ),
				'time' => (int) filemtime( $root . '/' . $name ),
			);
		}
		// Newest first by the timestamp in the name (not the mtime, which a copy or touch changes).
		usort( $out, static fn( array $a, array $b ): int => array( self::stamp( $b['name'] ), $b['name'] ) <=> array( self::stamp( $a['name'] ), $a['name'] ) );
		return $out;
	}

	/**
	 * "Ymd-His" part of an archive name (sortable).
	 *
	 * @param string $name Archive name.
	 */
	private static function stamp( string $name ): string {
		return 1 === preg_match( '/-(\d{8}-\d{6})-[a-f0-9]{8}\.tar/', $name, $m ) ? $m[1] : '';
	}

	/**
	 * Deletes one stored archive.
	 *
	 * @param string $name Archive name.
	 */
	public function delete( string $name ): bool {
		$path = self::path( $name );
		return null !== $path && wp_delete_file_from_directory( $path, self::root() );
	}

	/**
	 * Deletes the oldest archives of a type beyond $keep.
	 *
	 * @param string $type Backup type.
	 * @param int    $keep Archives to keep.
	 * @return int Archives deleted.
	 */
	public function prune( string $type, int $keep ): int {
		$deleted = 0;
		$seen    = 0;
		foreach ( $this->all() as $item ) {
			if ( $item['type'] !== $type ) {
				continue;
			}
			++$seen;
			if ( $seen > $keep && $this->delete( $item['name'] ) ) {
				++$deleted;
			}
		}
		return $deleted;
	}

	/**
	 * Removes a work folder (and everything in it) inside the backup folder.
	 *
	 * @param string $dir Work folder.
	 */
	public static function remove_work( string $dir ): void {
		$dir = Scope::norm( $dir );
		if ( 1 !== preg_match( '#/work-[a-f0-9]{8,16}\z#', $dir ) || ! is_dir( $dir ) ) {
			return;
		}
		foreach ( (array) scandir( $dir ) as $file ) {
			if ( is_string( $file ) && '.' !== $file && '..' !== $file && is_file( $dir . '/' . $file ) ) {
				wp_delete_file( $dir . '/' . $file );
			}
		}
		// A file still open on Windows keeps the folder; the next start sweeps it.
		@rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Empty work folder of our own.
	}

	/**
	 * Removes every work folder except the given one.
	 *
	 * @param string $keep Work folder name to keep ('' = none).
	 */
	public static function sweep_work( string $keep = '' ): void {
		$root = self::root();
		foreach ( (array) ( is_dir( $root ) ? scandir( $root ) : array() ) as $entry ) {
			if ( is_string( $entry ) && str_starts_with( $entry, 'work-' ) && $entry !== $keep ) {
				self::remove_work( $root . '/' . $entry );
			}
		}
	}
}
