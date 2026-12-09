<?php
/**
 * Admin interface for Backup: WooCommerce > Settings > Motored > Backups + Status row + download handler.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Backup;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Admin\Ui;
use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Administrators only (`manage_options`): an archive holds the whole database and wp-config.php, which is more
 * than a shop manager may read. Uses the shared motored-admin.css classes only.
 */
final class BackupAdmin {

	public const SECTION         = 'backup';
	public const CAPABILITY      = 'manage_options';
	public const ACTION_FULL     = 'motored_backup_full';
	public const ACTION_MINE     = 'motored_backup_mine';
	public const ACTION_RESUME   = 'motored_backup_resume';
	public const ACTION_CANCEL   = 'motored_backup_cancel';
	public const ACTION_DELETE   = 'motored_backup_delete';
	public const ACTION_DOWNLOAD = 'motored_backup_download';
	public const NONCE_ACTION    = 'motored_backup_tools';
	public const NONCE_FIELD     = 'motored_backup_nonce';
	private const BUCKET         = 'backup_admin';

	/**
	 * Registers the section, the handlers and the status row.
	 */
	public function register(): void {
		SectionRegistry::add(
			self::SECTION,
			static fn(): string => __( 'Backups', 'motored-core' ),
			array( $this, 'settings' ),
			null,
			90,
			self::CAPABILITY
		);
		add_action( 'woocommerce_admin_field_motored_backup_tools', array( $this, 'render_tools' ) );
		add_action( 'admin_post_' . self::ACTION_FULL, array( $this, 'handle_full' ) );
		add_action( 'admin_post_' . self::ACTION_MINE, array( $this, 'handle_mine' ) );
		add_action( 'admin_post_' . self::ACTION_RESUME, array( $this, 'handle_resume' ) );
		add_action( 'admin_post_' . self::ACTION_CANCEL, array( $this, 'handle_cancel' ) );
		add_action( 'admin_post_' . self::ACTION_DELETE, array( $this, 'handle_delete' ) );
		add_action( 'admin_post_' . self::ACTION_DOWNLOAD, array( $this, 'handle_download' ) );
		add_filter( 'motored_status_rows', array( $this, 'status_rows' ) );
	}

	/**
	 * Settings fields of the "Backups" section.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function settings(): array {
		return array(
			array(
				'title' => __( 'Backups', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Copies of the site (files + database) made on this server in small background steps, without third-party plugins. "Full" restores the whole site anywhere (e.g. XAMPP). "My content" leaves out the WordPress core files: use it on a host that already installs a clean WordPress (e.g. the EasyPanel template).', 'motored-core' ),
				'id'    => 'motored_backup_title',
			),
			array(
				'title'             => __( 'Backups to keep (per type)', 'motored-core' ),
				'desc_tip'          => __( 'When a backup finishes, older ones of the same type beyond this number are deleted (1-20).', 'motored-core' ),
				'id'                => 'motored_backup[keep]',
				'type'              => 'number',
				'default'           => Config::DEFAULTS['keep'],
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '20',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'    => __( 'Also skip', 'motored-core' ),
				'desc'     => __( 'One path per line, relative to the WordPress folder (e.g. wp-content/uploads/2019). Caches, update leftovers, other backup tools, logs, node_modules and .git are always skipped.', 'motored-core' ),
				'id'       => 'motored_backup[excludes]',
				'type'     => 'textarea',
				'class'    => 'motored-textarea motored-mono',
				'default'  => Config::DEFAULTS['excludes'],
				'autoload' => false,
			),
			// No id on purpose: WooCommerce skips id-less fields when saving.
			array( 'type' => 'motored_backup_tools' ),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_backup_title',
			),
		);
	}

	/**
	 * Renders the job status, the action buttons and the list of stored backups.
	 */
	public function render_tools(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		$job    = BackupRunner::status();
		$notice = $this->pull_notice();
		$items  = ( new LocalDestination() )->all();

		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Create and download', 'motored-core' ) . '</th><td class="forminp">';
		Ui::box_open();
		if ( null !== $notice ) {
			printf(
				'<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
				esc_attr( $notice['ok'] ? 'success' : 'error' ),
				esc_html( $notice['text'] )
			);
		}

		$line = self::job_line( $job );
		if ( '' !== $line ) {
			echo '<p class="motored-box__preview">' . esc_html( $line ) . '</p>';
		}

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false );
		$post_url = admin_url( 'admin-post.php' );
		$running  = 'running' === $job['status'];
		echo '<p class="motored-actions">';
		if ( ! BackupRunner::is_active( $job ) ) {
			self::button( self::ACTION_FULL, __( 'Create full backup', 'motored-core' ), $post_url, true );
			self::button( self::ACTION_MINE, __( 'Create backup of my content (no WordPress core)', 'motored-core' ), $post_url );
		}
		// Without Action Scheduler no batch runs in the background: "Resume" is the only way forward.
		if ( $running && ( ! BackupRunner::is_active( $job ) || ! ActionScheduler::available() ) ) {
			self::button( self::ACTION_RESUME, __( 'Resume backup', 'motored-core' ), $post_url );
		}
		if ( $running ) {
			printf(
				'<a class="button" href="%1$s">%2$s</a> ',
				esc_url( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION ) ),
				esc_html__( 'Refresh status', 'motored-core' )
			);
			self::button( self::ACTION_CANCEL, __( 'Cancel backup', 'motored-core' ), $post_url );
		}
		echo '</p>';

		if ( array() === $items ) {
			echo '<p class="description">' . esc_html__( 'There are no backups yet.', 'motored-core' ) . '</p>';
		} else {
			Ui::table_open( true );
			Ui::table_head(
				array(
					__( 'Created', 'motored-core' ) => 'grow',
					__( 'Type', 'motored-core' )    => 'sm',
					__( 'Size', 'motored-core' )    => 'sm',
					__( 'Actions', 'motored-core' ) => 'md',
				)
			);
			echo '<tbody>';
			foreach ( $items as $item ) {
				$download = wp_nonce_url(
					add_query_arg(
						array(
							'action' => self::ACTION_DOWNLOAD,
							'file'   => $item['name'],
						),
						admin_url( 'admin-post.php' )
					),
					self::ACTION_DOWNLOAD . '_' . $item['name']
				);
				echo '<tr><td>' . esc_html( self::date( $item['time'] ) ) . '<br><span class="description motored-mono">' . esc_html( $item['name'] ) . '</span></td>';
				echo '<td>' . esc_html( self::type_label( $item['type'] ) ) . '</td>';
				echo '<td>' . esc_html( (string) size_format( $item['size'], 1 ) ) . '</td>';
				echo '<td><a class="button button-small" href="' . esc_url( $download ) . '">' . esc_html__( 'Download', 'motored-core' ) . '</a> ';
				printf(
					'<button type="submit" class="button button-small" name="action" value="%1$s" formmethod="post" formaction="%2$s">%3$s</button></td></tr>',
					esc_attr( self::ACTION_DELETE ),
					esc_url( add_query_arg( 'file', $item['name'], $post_url ) ),
					esc_html__( 'Delete', 'motored-core' )
				);
			}
			echo '</tbody>';
			Ui::table_close();
		}

		echo '<p class="description">' . esc_html(
			sprintf(
				/* translators: %s: server folder of the backups. */
				__( 'Saved in %s. The folder has a random name and deny files, and archives are only downloaded from this screen. For extra safety, define MOTORED_BACKUP_DIR in wp-config.php with a folder outside the public web folder.', 'motored-core' ),
				LocalDestination::root()
			)
		) . '</p>';
		echo '<p class="description">' . esc_html__( 'Each archive (.tar.gz) holds database.sql, RESTORE.txt with the steps to restore it, and the files ("wordpress/" or "wp-content/"). It opens with Windows Explorer, 7-Zip or "tar -xzf". The database copy is taken table by table: make backups when the store is quiet.', 'motored-core' ) . '</p>';
		Ui::box_close();
		echo '</td></tr>';
	}

	/**
	 * Starts a full backup.
	 */
	public function handle_full(): void {
		$this->guard();
		$res = BackupRunner::start( Scope::FULL );
		$this->finish( $res['ok'], $res['message'] );
	}

	/**
	 * Starts a "my content" backup.
	 */
	public function handle_mine(): void {
		$this->guard();
		$res = BackupRunner::start( Scope::MINE );
		$this->finish( $res['ok'], $res['message'] );
	}

	/**
	 * Resumes a stale backup.
	 */
	public function handle_resume(): void {
		$this->guard();
		$res = BackupRunner::resume();
		$this->finish( $res['ok'], $res['message'] );
	}

	/**
	 * Cancels the running backup.
	 */
	public function handle_cancel(): void {
		$this->guard();
		$res = BackupRunner::cancel();
		$this->finish( $res['ok'], $res['message'] );
	}

	/**
	 * Deletes one stored backup.
	 */
	public function handle_delete(): void {
		$this->guard();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked in guard().
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( (string) $_GET['file'] ) ) : '';
		$ok   = ( new LocalDestination() )->delete( $name );
		$this->finish( $ok, $ok ? __( 'Backup deleted.', 'motored-core' ) : __( 'The backup could not be deleted.', 'motored-core' ) );
	}

	/**
	 * Streams one stored backup to an administrator (never through a public URL).
	 */
	public function handle_download(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		$name = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( (string) $_GET['file'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Checked right below.
		check_admin_referer( self::ACTION_DOWNLOAD . '_' . $name );
		$path = LocalDestination::path( $name );
		if ( null === $path ) {
			wp_die( esc_html__( 'Backup not found.', 'motored-core' ), '', array( 'response' => 404 ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Streaming a large archive.
		$handle = fopen( $path, 'rb' );
		if ( false === $handle ) {
			wp_die( esc_html__( 'Backup not found.', 'motored-core' ), '', array( 'response' => 404 ) );
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: ' . ( str_ends_with( $name, '.gz' ) ? 'application/gzip' : 'application/x-tar' ) );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );
		while ( ! feof( $handle ) ) {
			$chunk = fread( $handle, 1048576 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Streaming download.
			if ( false === $chunk ) {
				break;
			}
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary file download.
			flush();
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Pairs with fopen above.
		fclose( $handle );
		exit;
	}

	/**
	 * Adds the "Backups" row to Motored > Status.
	 *
	 * @param mixed $rows Existing rows.
	 * @return array<string,string>
	 */
	public function status_rows( $rows ): array {
		$rows                                    = is_array( $rows ) ? $rows : array();
		$items                                   = ( new LocalDestination() )->all();
		$rows[ __( 'Backups', 'motored-core' ) ] = array() === $items
			? __( 'None yet', 'motored-core' )
			: sprintf(
				/* translators: 1: date of the last backup, 2: backup type, 3: number of stored backups. */
				__( 'Last: %1$s (%2$s) · %3$d stored', 'motored-core' ),
				self::date( $items[0]['time'] ),
				self::type_label( $items[0]['type'] ),
				count( $items )
			);
		return $rows;
	}

	/**
	 * One line describing the job.
	 *
	 * @param array<string,mixed> $job BackupRunner::status().
	 */
	private static function job_line( array $job ): string {
		$type = self::type_label( (string) $job['type'] );
		switch ( $job['status'] ) {
			case 'running':
				if ( ! BackupRunner::is_active( BackupRunner::sanitize( $job ) ) ) {
					/* translators: %s: backup type. */
					return sprintf( __( '%s backup paused (no progress for 10 minutes). Resume or cancel it.', 'motored-core' ), $type );
				}
				if ( 'scan' === $job['phase'] ) {
					/* translators: 1: backup type, 2: files found, 3: their size. */
					return sprintf( __( '%1$s backup: listing files (%2$d found, %3$s).', 'motored-core' ), $type, (int) $job['files'], size_format( (int) $job['bytes'], 1 ) );
				}
				if ( 'dump' === $job['phase'] ) {
					$tables = is_array( $job['tables'] ) ? count( $job['tables'] ) : 0;
					/* translators: 1: backup type, 2: current table number, 3: tables, 4: rows copied. */
					return sprintf( __( '%1$s backup: copying the database (table %2$d of %3$d, %4$d rows).', 'motored-core' ), $type, min( $tables, (int) $job['table_i'] + 1 ), $tables, (int) $job['rows'] );
				}
				/* translators: 1: backup type, 2: files archived, 3: total files, 4: bytes archived, 5: total bytes. */
				return sprintf( __( '%1$s backup: compressing files (%2$d of %3$d, %4$s of %5$s).', 'motored-core' ), $type, (int) $job['done_files'], BackupRunner::total_entries( BackupRunner::sanitize( $job ) ), size_format( (int) $job['done_bytes'], 1 ), size_format( (int) $job['bytes'], 1 ) );
			case 'completed':
				/* translators: 1: backup type, 2: archive size, 3: files skipped. */
				return sprintf( __( 'Last backup (%1$s) finished: %2$s. Unreadable files skipped: %3$d.', 'motored-core' ), $type, size_format( (int) $job['archive_size'], 1 ), (int) $job['skipped'] );
			case 'failed':
				/* translators: %s: short error code. */
				return sprintf( __( 'The last backup failed (%s). See WooCommerce > Status > Logs (source motored-core).', 'motored-core' ), (string) $job['error'] );
			case 'cancelled':
				return __( 'The last backup was cancelled.', 'motored-core' );
		}
		return '';
	}

	/**
	 * Translated type label.
	 *
	 * @param string $type Backup type.
	 */
	private static function type_label( string $type ): string {
		return Scope::MINE === $type ? __( 'My content', 'motored-core' ) : __( 'Full', 'motored-core' );
	}

	/**
	 * Site-formatted date.
	 *
	 * @param int $ts Unix time.
	 */
	private static function date( int $ts ): string {
		$date   = get_option( 'date_format', 'Y-m-d' );
		$time   = get_option( 'time_format', 'H:i' );
		$format = ( is_string( $date ) ? $date : 'Y-m-d' ) . ' ' . ( is_string( $time ) ? $time : 'H:i' );
		return (string) wp_date( $format, $ts );
	}

	/**
	 * Prints one submit button that posts the settings form to admin-post.php.
	 *
	 * @param string $action   admin-post action.
	 * @param string $label    Translated label.
	 * @param string $post_url admin-post.php URL.
	 * @param bool   $primary  Primary style.
	 */
	private static function button( string $action, string $label, string $post_url, bool $primary = false ): void {
		printf(
			'<button type="submit" class="%1$s" name="action" value="%2$s" formmethod="post" formaction="%3$s">%4$s</button> ',
			esc_attr( $primary ? 'button button-primary' : 'button' ),
			esc_attr( $action ),
			esc_url( $post_url ),
			esc_html( $label )
		);
	}

	/**
	 * Capability + nonce guard of the form handlers (dies on failure).
	 */
	private function guard(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION, self::NONCE_FIELD );
	}

	/**
	 * Stores a one-time notice and goes back to the Backups section.
	 *
	 * @param bool   $ok   Success.
	 * @param string $text Message.
	 */
	private function finish( bool $ok, string $text ): never {
		Cache::set(
			'notice:' . get_current_user_id(),
			array(
				'ok'   => $ok,
				'text' => $text,
			),
			120,
			self::BUCKET
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION ) );
		exit;
	}

	/**
	 * Reads and clears the pending notice of the current user.
	 *
	 * @return array{ok:bool,text:string}|null
	 */
	private function pull_notice(): ?array {
		$key    = 'notice:' . get_current_user_id();
		$found  = false;
		$notice = Cache::get( $key, self::BUCKET, $found );
		if ( ! $found || ! is_array( $notice ) ) {
			return null;
		}
		Cache::delete( $key, self::BUCKET );
		return array(
			'ok'   => ! empty( $notice['ok'] ),
			'text' => isset( $notice['text'] ) && is_string( $notice['text'] ) ? $notice['text'] : '',
		);
	}
}
