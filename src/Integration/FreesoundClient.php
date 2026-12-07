<?php
/**
 * Freesound API v2 adapter (admin-only CC0 sound search and Media Library import).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Integration;

use Motored\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Isolated third-party HTTP adapter (AGENTS.md rule 8). Never called on storefront requests:
 * admins search CC0-licensed short sounds (e.g. motorcycle engines, ambient loops) and import
 * the lightweight preview MP3 into the native WordPress Media Library.
 */
final class FreesoundClient {

	private const SEARCH_ENDPOINT = 'https://freesound.org/apiv2/search/text/';
	private const ALLOWED_HOSTS   = array( 'freesound.org', 'cdn.freesound.org' );

	/**
	 * Searches Freesound for short (1-30s) Creative Commons 0 (public domain, commercial-safe) sounds.
	 *
	 * @param string $query   Search terms (e.g. "motorcycle engine").
	 * @param string $api_key Freesound API v2 token.
	 * @param int    $limit   Max results (1..20).
	 * @return array{ok:bool,items:list<array{id:int,name:string,username:string,duration:float,preview_url:string}>,error:string}
	 */
	public static function search( string $query, string $api_key, int $limit = 12 ): array {
		$query   = trim( sanitize_text_field( $query ) );
		$api_key = trim( $api_key );
		if ( '' === $api_key ) {
			return array(
				'ok'    => false,
				'items' => array(),
				'error' => 'missing_api_key',
			);
		}
		if ( '' === $query ) {
			return array(
				'ok'    => true,
				'items' => array(),
				'error' => '',
			);
		}

		$url = add_query_arg(
			array(
				'query'     => $query,
				'filter'    => 'license:"Creative Commons 0" duration:[1 TO 30]',
				'fields'    => 'id,name,username,duration,previews',
				'page_size' => max( 1, min( 20, $limit ) ),
			),
			self::SEARCH_ENDPOINT
		);

		// Token in the Authorization header, never in the URL (URLs end up in proxy and server logs).
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'        => 'application/json',
					'Authorization' => 'Token ' . $api_key,
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			Logger::warning( 'Freesound search request failed.', array( 'code' => $response->get_error_code() ) );
			return array(
				'ok'    => false,
				'items' => array(),
				'error' => 'http_error',
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $status ) {
			return array(
				'ok'    => false,
				'items' => array(),
				'error' => 401 === $status || 403 === $status ? 'invalid_api_key' : 'api_status_' . $status,
			);
		}

		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['results'] ) || ! is_array( $decoded['results'] ) ) {
			return array(
				'ok'    => false,
				'items' => array(),
				'error' => 'invalid_json',
			);
		}

		$items = array();
		foreach ( $decoded['results'] as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}
			$previews = isset( $row['previews'] ) && is_array( $row['previews'] ) ? $row['previews'] : array();
			$mp3      = '';
			if ( ! empty( $previews['preview-hq-mp3'] ) && is_string( $previews['preview-hq-mp3'] ) ) {
				$mp3 = $previews['preview-hq-mp3'];
			} elseif ( ! empty( $previews['preview-lq-mp3'] ) && is_string( $previews['preview-lq-mp3'] ) ) {
				$mp3 = $previews['preview-lq-mp3'];
			}
			if ( ! self::is_allowed_preview_url( $mp3 ) ) {
				continue;
			}
			$items[] = array(
				'id'          => isset( $row['id'] ) ? absint( $row['id'] ) : 0,
				'name'        => sanitize_text_field( (string) ( $row['name'] ?? '' ) ),
				'username'    => sanitize_text_field( (string) ( $row['username'] ?? '' ) ),
				'duration'    => isset( $row['duration'] ) && is_numeric( $row['duration'] ) ? round( (float) $row['duration'], 1 ) : 0.0,
				'preview_url' => $mp3,
			);
		}

		return array(
			'ok'    => true,
			'items' => $items,
			'error' => '',
		);
	}

	/**
	 * Validates that a preview URL uses HTTPS on an allowed Freesound host (SSRF protection).
	 *
	 * @param string $url Candidate URL.
	 */
	public static function is_allowed_preview_url( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) ) {
			return false;
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		return 'https' === $scheme && in_array( $host, self::ALLOWED_HOSTS, true );
	}

	/**
	 * Downloads a validated Freesound MP3 preview into the native WordPress Media Library.
	 *
	 * @param string $preview_url HTTPS preview MP3 URL on freesound.org / cdn.freesound.org.
	 * @param string $title       Attachment title.
	 * @param string $artist      Attribution / author label.
	 * @return array{ok:bool,attachment_id:int,error:string}
	 */
	public static function import_preview( string $preview_url, string $title, string $artist ): array {
		if ( ! self::is_allowed_preview_url( $preview_url ) ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'invalid_url',
			);
		}

		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}

		$tmp = download_url( $preview_url, 15 );
		if ( is_wp_error( $tmp ) ) {
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'download_failed',
			);
		}

		// Same cap as a direct upload to the audio library; download_url() itself has no size limit.
		$bytes = is_string( $tmp ) && is_file( $tmp ) ? (int) filesize( $tmp ) : 0;
		if ( $bytes < 1 || $bytes > \Motored\Core\Modules\Stories\AudioLibrary::MAX_BYTES ) {
			if ( is_string( $tmp ) && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'audio_too_large',
			);
		}

		$clean_title = '' !== trim( $title ) ? sanitize_text_field( $title ) : 'Story Sound';
		$slug        = sanitize_file_name( strtolower( $clean_title ) );
		$file_array  = array(
			'name'     => ( '' !== $slug ? $slug : 'story-sound' ) . '.mp3',
			'tmp_name' => $tmp,
		);

		$attachment_id = media_handle_sideload(
			$file_array,
			0,
			$clean_title,
			array(
				'post_title' => $clean_title,
			)
		);

		if ( is_wp_error( $attachment_id ) ) {
			if ( is_string( $tmp ) && is_file( $tmp ) ) {
				wp_delete_file( $tmp );
			}
			return array(
				'ok'            => false,
				'attachment_id' => 0,
				'error'         => 'sideload_failed',
			);
		}

		update_post_meta( (int) $attachment_id, '_motored_story_audio', '1' );
		update_post_meta( (int) $attachment_id, '_motored_story_artist', sanitize_text_field( $artist ) );

		return array(
			'ok'            => true,
			'attachment_id' => (int) $attachment_id,
			'error'         => '',
		);
	}
}
