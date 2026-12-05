<?php
/**
 * Native WordPress Media Library audio store for Stories (reusable sound effects & short clips).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

defined( 'ABSPATH' ) || exit;

/**
 * Stores reusable story audio clips as native WordPress audio attachments tagged with
 * `_motored_story_audio = 1`. Unlike 24-hour story media, audio library clips are reusable
 * across stories and are never purged automatically.
 */
final class AudioLibrary {

	public const META_FLAG   = '_motored_story_audio';
	public const META_ARTIST = '_motored_story_artist';
	public const META_START  = '_motored_story_start';
	public const MAX_BYTES   = 5242880; // 5 MB.

	public const ALLOWED_MIMES = array(
		'audio/mpeg',
		'audio/mp3',
		'audio/mp4',
		'audio/x-m4a',
		'audio/ogg',
		'audio/wav',
		'audio/x-wav',
		'audio/wave',
		'audio/webm',
	);

	/**
	 * Lists all reusable story audio tracks from the Media Library.
	 *
	 * @return list<array{id:int,title:string,artist:string,url:string,start:int}>
	 */
	public static function list_tracks(): array {
		$ids = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'audio',
				'posts_per_page' => 100,
				'orderby'        => 'date',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'meta_key'       => self::META_FLAG, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Admin & builder audio selector, small attachment subset.
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);

		$tracks = array();
		foreach ( $ids as $id ) {
			$id  = (int) $id;
			$url = wp_get_attachment_url( $id );
			if ( ! is_string( $url ) || '' === $url ) {
				continue;
			}
			$title    = (string) get_the_title( $id );
			$artist   = (string) get_post_meta( $id, self::META_ARTIST, true );
			$start    = max( 0, (int) get_post_meta( $id, self::META_START, true ) );
			$tracks[] = array(
				'id'     => $id,
				'title'  => '' !== $title ? $title : '#' . $id,
				'artist' => $artist,
				'url'    => $url,
				'start'  => $start,
			);
		}
		return $tracks;
	}

	/**
	 * Options map (`attachment_id => "Title — Artist"`) for UX Builder and admin dropdowns.
	 *
	 * @return array<string,string>
	 */
	public static function options(): array {
		$opts = array( '' => __( '— Select audio —', 'motored-core' ) );
		foreach ( self::list_tracks() as $track ) {
			$label                         = $track['title'] . ( '' !== $track['artist'] ? ' — ' . $track['artist'] : '' );
			$opts[ (string) $track['id'] ] = $label;
		}
		return $opts;
	}

	/**
	 * Resolves one audio track by attachment ID, or null if invalid.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{id:int,title:string,artist:string,url:string,start:int}|null
	 */
	public static function get_track( int $attachment_id ): ?array {
		if ( $attachment_id < 1 ) {
			return null;
		}
		$mime = (string) get_post_mime_type( $attachment_id );
		if ( 0 !== strpos( $mime, 'audio/' ) ) {
			return null;
		}
		$url = wp_get_attachment_url( $attachment_id );
		if ( ! is_string( $url ) || '' === $url ) {
			return null;
		}
		return array(
			'id'     => $attachment_id,
			'title'  => (string) get_the_title( $attachment_id ),
			'artist' => (string) get_post_meta( $attachment_id, self::META_ARTIST, true ),
			'url'    => $url,
			'start'  => max( 0, (int) get_post_meta( $attachment_id, self::META_START, true ) ),
		);
	}

	/**
	 * Saves the default start second for a story audio attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @param int $start_sec     Start second (>= 0).
	 */
	public static function set_start( int $attachment_id, int $start_sec ): bool {
		if ( $attachment_id < 1 || '1' !== (string) get_post_meta( $attachment_id, self::META_FLAG, true ) ) {
			return false;
		}
		update_post_meta( $attachment_id, self::META_START, max( 0, min( 600, $start_sec ) ) );
		return true;
	}

	/**
	 * Uploads an audio file from `$_FILES[$field_name]` into the native WordPress Media Library.
	 *
	 * @param string $field_name File input name.
	 * @param string $title      Track title.
	 * @param string $artist     Artist / style label.
	 * @return array{ok:bool,attachment_id:int,error:string}
	 */
	public static function upload_from_post( string $field_name, string $title, string $artist ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by caller in StoriesAdmin.
		if ( ! isset( $_FILES[ $field_name ] ) || ! is_array( $_FILES[ $field_name ] ) ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'missing_file',
			);
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$file = $_FILES[ $field_name ];
		$size = isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0;
		$tmp  = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		$name = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';

		if ( '' === $tmp || ! is_file( $tmp ) || $size < 1 ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'missing_file',
			);
		}
		if ( $size > self::MAX_BYTES ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'audio_too_large',
			);
		}

		$mime = MediaProcessor::detect_mime( $tmp, $name );
		if ( ! in_array( $mime, self::ALLOWED_MIMES, true ) ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'unsupported_audio',
			);
		}

		if ( ! function_exists( 'media_handle_upload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$clean_title = '' !== trim( $title ) ? sanitize_text_field( $title ) : pathinfo( $name, PATHINFO_FILENAME );
		$id          = media_handle_upload(
			$field_name,
			0,
			array(
				'post_title' => $clean_title,
			)
		);

		if ( is_wp_error( $id ) ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'upload_failed',
			);
		}

		update_post_meta( (int) $id, self::META_FLAG, '1' );
		update_post_meta( (int) $id, self::META_ARTIST, sanitize_text_field( $artist ) );

		return array(
			'ok'            => true,
			'attachment_id' => (int) $id,
			'error'         => '',
		);
	}

	/**
	 * Deletes a story audio attachment from the Media Library (only if tagged as story audio).
	 *
	 * @param int $attachment_id Attachment ID.
	 */
	public static function delete_track( int $attachment_id ): bool {
		if ( $attachment_id < 1 || '1' !== (string) get_post_meta( $attachment_id, self::META_FLAG, true ) ) {
			return false;
		}
		return false !== wp_delete_attachment( $attachment_id, true );
	}
}
