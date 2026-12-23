<?php
/**
 * Media validation, image/thumbnail processing, and async FFmpeg video optimization for Stories.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Support\Cache;
use Motored\Core\Support\ImageProcessor;
use Motored\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps uploads fast and lightweight: images are resized/re-encoded to WebP with a 180px ring thumbnail;
 * videos are size/type validated on upload and optionally transcoded asynchronously by FFmpeg in Action Scheduler.
 */
final class MediaProcessor {

	public const OPTIMIZE_HOOK   = 'motored_stories_optimize_video';
	public const IMAGE_MAX_SIDE  = 1080;
	public const POSTER_WIDTH    = 450;
	public const POSTER_HEIGHT   = 800;
	public const POSTER_MAX_SIDE = 800;
	public const IMAGE_QUALITY   = 80;
	public const POSTER_QUALITY  = 88;

	/**
	 * Largest decoded image accepted (width x height). Guards GD/Imagick against
	 * decompression bombs: a small PNG can declare tens of thousands of pixels per side.
	 */
	public const MAX_PIXELS = 50000000;

	/**
	 * Largest client-captured video poster accepted, in bytes.
	 */
	public const MAX_POSTER_BYTES = 2097152;

	/**
	 * How long the FFmpeg detection result is remembered (seconds).
	 */
	public const FFMPEG_CHECK_TTL = 43200;

	/**
	 * Longest a background FFmpeg transcode may run before it is killed (seconds).
	 */
	public const TRANSCODE_TIMEOUT = 300;

	/**
	 * Allowed image MIME -> canonical extension.
	 *
	 * @var array<string,string>
	 */
	public const IMAGE_MIMES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);

	/**
	 * Allowed video MIME -> canonical extension.
	 *
	 * @var array<string,string>
	 */
	public const VIDEO_MIMES = array(
		'video/mp4'       => 'mp4',
		'video/webm'      => 'webm',
		'video/quicktime' => 'mov',
	);

	/**
	 * Memoized FFmpeg binary path (null = unchecked, '' = unavailable).
	 *
	 * @var string|null
	 */
	private static ?string $ffmpeg_bin = null;

	/**
	 * Processes an uploaded image or video from a `$_FILES` entry into Storage.
	 *
	 * @param array<string,mixed>      $file        Primary media file entry from $_FILES.
	 * @param array<string,mixed>|null $poster_file Optional client-captured video poster image from $_FILES.
	 * @return array{ok:bool,media_type:string,file_path:string,poster_path:string,mime_type:string,file_size:int,error:string}
	 */
	public static function process_upload( array $file, ?array $poster_file = null ): array {
		$err_code = isset( $file['error'] ) && is_numeric( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
		if ( UPLOAD_ERR_OK !== $err_code ) {
			return self::fail( 'upload_error_' . $err_code );
		}

		$tmp_path = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		$orig     = isset( $file['name'] ) && is_string( $file['name'] ) ? $file['name'] : '';
		$size     = isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0;

		if ( '' === $tmp_path || ! is_file( $tmp_path ) || ! is_readable( $tmp_path ) || $size < 1 ) {
			return self::fail( 'missing_file' );
		}

		$mime = self::detect_mime( $tmp_path, $orig );
		if ( isset( self::IMAGE_MIMES[ $mime ] ) ) {
			if ( $size > Config::max_image_bytes() || ! self::pixels_within_limit( $tmp_path ) ) {
				return self::fail( 'image_too_large' );
			}
			return self::handle_image( $tmp_path, self::IMAGE_MIMES[ $mime ] );
		}

		if ( isset( self::VIDEO_MIMES[ $mime ] ) ) {
			if ( $size > Config::max_video_bytes() ) {
				return self::fail( 'video_too_large' );
			}
			return self::handle_video( $tmp_path, $mime, self::VIDEO_MIMES[ $mime ], $poster_file );
		}

		return self::fail( 'unsupported_format' );
	}

	/**
	 * Replaces a story's card cover poster with a crisp 450×800 (9:16) WebP image.
	 * Accepts an uploaded image file, re-crops from the local original image, or extracts a video frame via FFmpeg.
	 *
	 * @param array<string,mixed>      $story       Story DB row.
	 * @param array<string,mixed>|null $poster_file Optional uploaded poster image from $_FILES.
	 * @return array{ok:bool,poster_path:string,error:string}
	 */
	public static function replace_poster( array $story, ?array $poster_file = null ): array {
		$story_id = isset( $story['id'] ) && is_numeric( $story['id'] ) ? (int) $story['id'] : 0;
		if ( $story_id < 1 ) {
			return array(
				'ok'          => false,
				'poster_path' => '',
				'error'       => 'invalid_story',
			);
		}
		if ( (int) ( $story['attachment_id'] ?? 0 ) > 0 ) {
			return array(
				'ok'          => false,
				'poster_path' => '',
				'error'       => 'external_attachment',
			);
		}

		$file_rel   = (string) ( $story['file_path'] ?? '' );
		$old_poster = (string) ( $story['poster_path'] ?? '' );
		$media_type = (string) ( $story['media_type'] ?? 'image' );
		$source_abs = Storage::resolve_path( $file_rel );

		if ( '' !== $source_abs && is_dir( dirname( $source_abs ) ) ) {
			$target_dir = dirname( $source_abs );
			$rel_dir    = dirname( Storage::sanitize_relative( $file_rel ) );
			$rel_prefix = '.' === $rel_dir ? '' : trailingslashit( $rel_dir );
		} else {
			$dir = Storage::ensure_month_dir();
			if ( ! $dir['ok'] ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => $dir['error'],
				);
			}
			$target_dir = $dir['dir'];
			$rel_prefix = trailingslashit( $dir['rel_prefix'] );
		}

		$new_poster_rel = '';
		$stem           = Storage::random_stem( 'st_poster' );

		if ( is_array( $poster_file ) && isset( $poster_file['error'] ) && UPLOAD_ERR_OK === (int) $poster_file['error'] ) {
			$poster_tmp  = isset( $poster_file['tmp_name'] ) && is_string( $poster_file['tmp_name'] ) ? $poster_file['tmp_name'] : '';
			$poster_name = isset( $poster_file['name'] ) && is_string( $poster_file['name'] ) ? $poster_file['name'] : 'poster.jpg';
			$poster_size = isset( $poster_file['size'] ) && is_numeric( $poster_file['size'] ) ? (int) $poster_file['size'] : 0;
			$poster_ok   = '' !== $poster_tmp && is_file( $poster_tmp ) && $poster_size > 0 && $poster_size <= self::MAX_POSTER_BYTES
				&& self::pixels_within_limit( $poster_tmp );
			if ( ! $poster_ok ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => 'image_too_large',
				);
			}
			$poster_mime = self::detect_mime( $poster_tmp, $poster_name );
			if ( ! isset( self::IMAGE_MIMES[ $poster_mime ] ) ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => 'unsupported_format',
				);
			}
			$saved = ImageProcessor::process_upload(
				$poster_tmp,
				$target_dir,
				$stem,
				self::IMAGE_MIMES[ $poster_mime ],
				array(
					'max_side'    => self::POSTER_MAX_SIDE,
					'quality'     => self::POSTER_QUALITY,
					'prefer_webp' => true,
					'crop'        => true,
					'crop_width'  => self::POSTER_WIDTH,
					'crop_height' => self::POSTER_HEIGHT,
				)
			);
			if ( ! $saved['ok'] ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => $saved['error'],
				);
			}
			$new_poster_rel = $rel_prefix . basename( $saved['path'] );
		} elseif ( 'image' === $media_type && '' !== $source_abs && is_file( $source_abs ) ) {
			$src_mime = self::detect_mime( $source_abs, basename( $source_abs ) );
			$src_ext  = self::IMAGE_MIMES[ $src_mime ] ?? 'webp';
			$saved    = ImageProcessor::process_upload(
				$source_abs,
				$target_dir,
				$stem,
				$src_ext,
				array(
					'max_side'    => self::POSTER_MAX_SIDE,
					'quality'     => self::POSTER_QUALITY,
					'prefer_webp' => true,
					'crop'        => true,
					'crop_width'  => self::POSTER_WIDTH,
					'crop_height' => self::POSTER_HEIGHT,
				)
			);
			if ( ! $saved['ok'] ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => $saved['error'],
				);
			}
			$new_poster_rel = $rel_prefix . basename( $saved['path'] );
		} elseif ( 'video' === $media_type && '' !== $source_abs && is_file( $source_abs ) ) {
			$ffmpeg = self::ffmpeg_binary();
			if ( '' === $ffmpeg ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => 'ffmpeg_unavailable',
				);
			}
			$raw_poster = trailingslashit( $target_dir ) . Storage::random_stem( 'st_frame' ) . '.jpg';
			$pw         = (string) self::POSTER_WIDTH;
			$ph         = (string) self::POSTER_HEIGHT;
			$frame_cmd  = array_merge(
				self::ffmpeg_input_args( $ffmpeg, $source_abs ),
				array(
					'-ss',
					'00:00:00.5',
					'-frames:v',
					'1',
					'-vf',
					'scale=w=' . $pw . ':h=' . $ph . ':force_original_aspect_ratio=increase,crop=' . $pw . ':' . $ph,
					$raw_poster,
				)
			);
			if ( self::run_process( $frame_cmd, 30 ) && is_file( $raw_poster ) ) {
				$saved = ImageProcessor::process_upload(
					$raw_poster,
					$target_dir,
					$stem,
					'jpg',
					array(
						'max_side'    => self::POSTER_MAX_SIDE,
						'quality'     => self::POSTER_QUALITY,
						'prefer_webp' => true,
						'crop'        => true,
						'crop_width'  => self::POSTER_WIDTH,
						'crop_height' => self::POSTER_HEIGHT,
					)
				);
				if ( $saved['ok'] ) {
					$new_poster_rel = $rel_prefix . basename( $saved['path'] );
				}
			}
			if ( is_file( $raw_poster ) ) {
				wp_delete_file( $raw_poster );
			}
			if ( '' === $new_poster_rel ) {
				return array(
					'ok'          => false,
					'poster_path' => '',
					'error'       => 'poster_extract_failed',
				);
			}
		} else {
			return array(
				'ok'          => false,
				'poster_path' => '',
				'error'       => 'missing_file',
			);
		}

		$updated = StoryRepository::update_media(
			$story_id,
			$file_rel,
			$new_poster_rel,
			(string) ( $story['mime_type'] ?? '' ),
			(int) ( $story['file_size'] ?? 0 )
		);
		if ( ! $updated ) {
			Storage::delete_files( $new_poster_rel );
			return array(
				'ok'          => false,
				'poster_path' => '',
				'error'       => 'db_update_failed',
			);
		}

		if ( '' !== $old_poster && $old_poster !== $new_poster_rel && $old_poster !== $file_rel ) {
			Storage::delete_files( $old_poster );
		}

		return array(
			'ok'          => true,
			'poster_path' => $new_poster_rel,
			'error'       => '',
		);
	}

	/**
	 * Schedules background FFmpeg video optimization for a story ID.
	 *
	 * @param int $story_id Story ID.
	 */
	public static function schedule_video_optimization( int $story_id ): bool {
		// No FFmpeg probe here: this runs inside the customer's upload request. The job checks for the binary.
		if ( $story_id < 1 || ! Config::on( 'optimize_video' ) ) {
			return false;
		}
		return ActionScheduler::schedule( time() + 5, self::OPTIMIZE_HOOK, array( $story_id ), true );
	}

	/**
	 * Action Scheduler callback: transcodes a video to mobile-friendly 720p H.264 +faststart
	 * and extracts a poster frame if none exists yet.
	 *
	 * @param int $story_id Story ID.
	 */
	public static function optimize_video_job( int $story_id ): void {
		$story = StoryRepository::find( $story_id );
		if ( null === $story || 'video' !== $story['media_type'] ) {
			return;
		}
		$ffmpeg = self::ffmpeg_binary();
		if ( '' === $ffmpeg ) {
			return;
		}
		$old_rel    = (string) $story['file_path'];
		$old_poster = (string) $story['poster_path'];
		$source     = Storage::resolve_path( $old_rel );
		if ( '' === $source || ! is_file( $source ) ) {
			return;
		}

		$dir        = dirname( $source );
		$rel_prefix = dirname( $old_rel );
		$rel_prefix = '.' === $rel_prefix ? '' : $rel_prefix . '/';
		$stem       = Storage::random_stem( 'st_opt' );
		$out_mp4    = trailingslashit( $dir ) . $stem . '.mp4';

		$mute_video = ! empty( $story['mute_video'] );
		$cmd        = self::ffmpeg_transcode_args( $ffmpeg, $source, $out_mp4, Config::max_video_duration(), $mute_video );

		// A 30 MB clip on 2 threads can outlast PHP's default 30 s limit (WP-Cron over HTTP): give the job room.
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( self::TRANSCODE_TIMEOUT + 60 );
		}

		$ran         = self::run_process( $cmd, self::TRANSCODE_TIMEOUT );
		$orig_size   = (int) filesize( $source );
		$out_size    = is_file( $out_mp4 ) ? (int) filesize( $out_mp4 ) : 0;
		$keep_output = $ran && $out_size > 0 && ( $mute_video || $out_size < $orig_size || 'video/mp4' !== $story['mime_type'] );
		$new_files   = array();

		$new_rel  = $old_rel;
		$new_mime = (string) $story['mime_type'];
		$new_size = (int) $story['file_size'];
		$playable = $source;
		if ( $keep_output ) {
			$new_rel     = $rel_prefix . basename( $out_mp4 );
			$new_mime    = 'video/mp4';
			$new_size    = $out_size;
			$playable    = $out_mp4;
			$new_files[] = $new_rel;
		} elseif ( is_file( $out_mp4 ) ) {
			wp_delete_file( $out_mp4 );
		}

		// Extract a lightweight 9:16 portrait poster frame if the story has none.
		$new_poster = $old_poster;
		if ( '' === $new_poster ) {
			$raw_poster = trailingslashit( $dir ) . Storage::random_stem( 'st_frame' ) . '.jpg';
			$pw         = (string) self::POSTER_WIDTH;
			$ph         = (string) self::POSTER_HEIGHT;
			$frame_cmd  = array_merge(
				self::ffmpeg_input_args( $ffmpeg, $playable ),
				array(
					'-ss',
					'00:00:00.5',
					'-frames:v',
					'1',
					'-vf',
					'scale=w=' . $pw . ':h=' . $ph . ':force_original_aspect_ratio=increase,crop=' . $pw . ':' . $ph,
					$raw_poster,
				)
			);
			if ( self::run_process( $frame_cmd, 30 ) && is_file( $raw_poster ) ) {
				$thumb = ImageProcessor::process_upload(
					$raw_poster,
					$dir,
					Storage::random_stem( 'st_poster' ),
					'jpg',
					array(
						'max_side'    => self::POSTER_MAX_SIDE,
						'quality'     => self::POSTER_QUALITY,
						'prefer_webp' => true,
						'crop'        => true,
						'crop_width'  => self::POSTER_WIDTH,
						'crop_height' => self::POSTER_HEIGHT,
					)
				);
				if ( $thumb['ok'] ) {
					$new_poster  = $rel_prefix . basename( $thumb['path'] );
					$new_files[] = $new_poster;
				}
			}
			if ( is_file( $raw_poster ) ) {
				wp_delete_file( $raw_poster );
			}
		}

		if ( array() === $new_files ) {
			return;
		}

		// The story may have been deleted (expired, moderated) while FFmpeg was running: drop our outputs.
		if ( null === StoryRepository::find( $story_id )
			|| ! StoryRepository::update_media( $story_id, $new_rel, $new_poster, $new_mime, $new_size ) ) {
			foreach ( $new_files as $rel ) {
				Storage::delete_files( $rel );
			}
			return;
		}

		// Replace the original only after the row points to the optimized file.
		if ( $new_rel !== $old_rel ) {
			Storage::delete_files( $old_rel );
		}
	}

	/**
	 * Builds the full FFmpeg argv for mobile-friendly 720p H.264 +faststart transcoding with
	 * bounded bitrate (VBV cap for smooth 4G playback) and capped CPU threads for VPS safety.
	 *
	 * @param string $ffmpeg       FFmpeg binary.
	 * @param string $source       Absolute source path.
	 * @param string $out_mp4      Absolute output MP4 path.
	 * @param int    $max_duration Max video duration in seconds.
	 * @param bool   $mute_video   Strip audio stream (`-an`) when muted.
	 * @return list<string>
	 */
	public static function ffmpeg_transcode_args( string $ffmpeg, string $source, string $out_mp4, int $max_duration, bool $mute_video ): array {
		$audio_args = $mute_video
			? array( '-an' )
			: array( '-c:a', 'aac', '-b:a', '96k', '-ac', '1' );

		return array_merge(
			self::ffmpeg_input_args( $ffmpeg, $source ),
			array(
				'-threads',
				'2',
				'-t',
				(string) max( 5, $max_duration ),
				'-map_metadata',
				'-1',
				'-vf',
				'scale=w=720:h=1280:force_original_aspect_ratio=decrease:force_divisible_by=2',
				'-r',
				'30',
				'-g',
				'60',
				'-c:v',
				'libx264',
				'-profile:v',
				'main',
				'-level',
				'4.0',
				'-preset',
				'faster',
				'-crf',
				'28',
				'-maxrate',
				'1800k',
				'-bufsize',
				'3600k',
				'-pix_fmt',
				'yuv420p',
			),
			$audio_args,
			array(
				'-movflags',
				'+faststart',
				$out_mp4,
			)
		);
	}

	/**
	 * FFmpeg argv prefix that reads one local file and nothing else: no stdin, and only the
	 * `file` protocol, so a crafted container cannot make FFmpeg fetch URLs or other local paths.
	 *
	 * @param string $ffmpeg Binary.
	 * @param string $input  Absolute input path.
	 * @return list<string>
	 */
	private static function ffmpeg_input_args( string $ffmpeg, string $input ): array {
		return array(
			$ffmpeg,
			'-nostdin',
			'-hide_banner',
			'-loglevel',
			'error',
			'-y',
			'-protocol_whitelist',
			'file',
			'-i',
			'file:' . $input,
		);
	}

	/**
	 * Whether an image's declared dimensions stay under MAX_PIXELS (reads only the header).
	 *
	 * @param string $path Image path.
	 */
	public static function pixels_within_limit( string $path ): bool {
		$info = @getimagesize( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable header is handled below.
		if ( ! is_array( $info ) ) {
			return false;
		}
		$width  = (int) $info[0];
		$height = (int) $info[1];
		return $width > 0 && $height > 0 && ( $width * $height ) <= self::MAX_PIXELS;
	}

	/**
	 * Whether FFmpeg is available and executable on this server.
	 */
	public static function has_ffmpeg(): bool {
		return '' !== self::ffmpeg_binary();
	}

	/**
	 * Resolves the FFmpeg binary path ('' when unavailable or proc_open is disabled).
	 */
	public static function ffmpeg_binary(): string {
		if ( null !== self::$ffmpeg_bin ) {
			return self::$ffmpeg_bin;
		}
		self::$ffmpeg_bin = '';

		if ( ! self::can_spawn() ) {
			return self::$ffmpeg_bin;
		}

		$forced           = defined( 'MOTORED_FFMPEG_BIN' ) && is_string( MOTORED_FFMPEG_BIN ) ? trim( MOTORED_FFMPEG_BIN ) : '';
		$found            = Cache::remember(
			'ffmpeg_' . md5( $forced ),
			static fn(): string => self::probe_ffmpeg( $forced ),
			self::FFMPEG_CHECK_TTL,
			Purger::CHECK_BUCKET
		);
		self::$ffmpeg_bin = is_string( $found ) ? $found : '';
		return self::$ffmpeg_bin;
	}

	/**
	 * Runs `ffmpeg -version` on the candidate binaries and returns the first that works ('' when none).
	 * Spawns processes: call only through ffmpeg_binary(), which caches the answer.
	 *
	 * @param string $forced Binary set in MOTORED_FFMPEG_BIN, or ''.
	 */
	private static function probe_ffmpeg( string $forced ): string {
		$candidates = array();
		if ( '' !== $forced ) {
			$candidates[] = $forced;
		}
		$candidates[] = '/usr/bin/ffmpeg';
		$candidates[] = '/usr/local/bin/ffmpeg';
		$candidates[] = 'ffmpeg';

		foreach ( $candidates as $bin ) {
			if ( self::run_process( array( $bin, '-version' ), 5 ) ) {
				return $bin;
			}
		}
		return '';
	}

	/**
	 * Resets memoized binary detection (for unit tests).
	 *
	 * @param string|null $forced Optional forced path for tests.
	 */
	public static function reset_ffmpeg_cache( ?string $forced = null ): void {
		self::$ffmpeg_bin = $forced;
	}

	/**
	 * Detects the true MIME type of an uploaded file.
	 *
	 * @param string $tmp_path Temp file path.
	 * @param string $filename Original filename.
	 */
	public static function detect_mime( string $tmp_path, string $filename ): string {
		if ( function_exists( 'finfo_open' ) && function_exists( 'finfo_file' ) ) {
			$finfo = @finfo_open( FILEINFO_MIME_TYPE ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			if ( false !== $finfo ) {
				// Since PHP 8.1 finfo is an object freed with its scope; finfo_close() is deprecated in 8.5.
				$detected = @finfo_file( $finfo, $tmp_path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				if ( is_string( $detected ) && '' !== $detected ) {
					return strtolower( trim( $detected ) );
				}
			}
		}

		$check = wp_check_filetype_and_ext( $tmp_path, $filename );
		if ( is_array( $check ) && ! empty( $check['type'] ) && is_string( $check['type'] ) ) {
			return strtolower( trim( $check['type'] ) );
		}

		return '';
	}

	/**
	 * Optimizes an uploaded image and creates a small ring thumbnail.
	 *
	 * @param string $tmp_path Temp file path.
	 * @param string $ext      Canonical extension.
	 * @return array{ok:bool,media_type:string,file_path:string,poster_path:string,mime_type:string,file_size:int,error:string}
	 */
	private static function handle_image( string $tmp_path, string $ext ): array {
		$dir = Storage::ensure_month_dir();
		if ( ! $dir['ok'] ) {
			return self::fail( $dir['error'] );
		}

		$stem = Storage::random_stem( 'st' );
		$main = ImageProcessor::process_upload(
			$tmp_path,
			$dir['dir'],
			$stem,
			$ext,
			array(
				'max_side'    => self::IMAGE_MAX_SIDE,
				'quality'     => self::IMAGE_QUALITY,
				'prefer_webp' => true,
			)
		);
		if ( ! $main['ok'] ) {
			return self::fail( $main['error'] );
		}

		$thumb = ImageProcessor::process_upload(
			$main['path'],
			$dir['dir'],
			$stem . '_thumb',
			$main['ext'],
			array(
				'max_side'    => self::POSTER_MAX_SIDE,
				'quality'     => self::POSTER_QUALITY,
				'prefer_webp' => true,
				'crop'        => true,
				'crop_width'  => self::POSTER_WIDTH,
				'crop_height' => self::POSTER_HEIGHT,
			)
		);

		$rel_prefix  = trailingslashit( $dir['rel_prefix'] );
		$file_rel    = $rel_prefix . basename( $main['path'] );
		$poster_rel  = $thumb['ok'] ? $rel_prefix . basename( $thumb['path'] ) : $file_rel;
		$final_bytes = file_exists( $main['path'] ) ? (int) filesize( $main['path'] ) : 0;

		return array(
			'ok'          => true,
			'media_type'  => 'image',
			'file_path'   => $file_rel,
			'poster_path' => $poster_rel,
			'mime_type'   => $main['mime'],
			'file_size'   => $final_bytes,
			'error'       => '',
		);
	}

	/**
	 * Stores a validated video and optional client-captured poster thumbnail.
	 *
	 * @param string                   $tmp_path    Temp video path.
	 * @param string                   $mime        Validated video MIME.
	 * @param string                   $ext         Canonical extension.
	 * @param array<string,mixed>|null $poster_file Optional poster image from $_FILES.
	 * @return array{ok:bool,media_type:string,file_path:string,poster_path:string,mime_type:string,file_size:int,error:string}
	 */
	private static function handle_video( string $tmp_path, string $mime, string $ext, ?array $poster_file ): array {
		$dir = Storage::ensure_month_dir();
		if ( ! $dir['ok'] ) {
			return self::fail( $dir['error'] );
		}

		$stem     = Storage::random_stem( 'st' );
		$filename = wp_unique_filename( $dir['dir'], $stem . '.' . $ext );
		$dest     = trailingslashit( $dir['dir'] ) . $filename;

		$moved = is_uploaded_file( $tmp_path )
			? @move_uploaded_file( $tmp_path, $dest ) // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.ForbiddenFunctions.Found
			: @copy( $tmp_path, $dest ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( ! $moved || ! is_file( $dest ) ) {
			return self::fail( 'move_failed' );
		}

		$rel_prefix = trailingslashit( $dir['rel_prefix'] );
		$poster_rel = '';

		if ( is_array( $poster_file ) && isset( $poster_file['error'] ) && UPLOAD_ERR_OK === (int) $poster_file['error'] ) {
			$poster_tmp  = isset( $poster_file['tmp_name'] ) && is_string( $poster_file['tmp_name'] ) ? $poster_file['tmp_name'] : '';
			$poster_name = isset( $poster_file['name'] ) && is_string( $poster_file['name'] ) ? $poster_file['name'] : 'poster.jpg';
			$poster_size = isset( $poster_file['size'] ) && is_numeric( $poster_file['size'] ) ? (int) $poster_file['size'] : 0;
			$poster_ok   = '' !== $poster_tmp && is_file( $poster_tmp ) && $poster_size > 0 && $poster_size <= self::MAX_POSTER_BYTES
				&& self::pixels_within_limit( $poster_tmp );
			$poster_mime = $poster_ok ? self::detect_mime( $poster_tmp, $poster_name ) : '';
			if ( isset( self::IMAGE_MIMES[ $poster_mime ] ) ) {
				$saved_poster = ImageProcessor::process_upload(
					$poster_tmp,
					$dir['dir'],
					$stem . '_poster',
					self::IMAGE_MIMES[ $poster_mime ],
					array(
						'max_side'    => self::POSTER_MAX_SIDE,
						'quality'     => self::POSTER_QUALITY,
						'prefer_webp' => true,
						'crop'        => true,
						'crop_width'  => self::POSTER_WIDTH,
						'crop_height' => self::POSTER_HEIGHT,
					)
				);
				if ( $saved_poster['ok'] ) {
					$poster_rel = $rel_prefix . basename( $saved_poster['path'] );
				}
			}
		}

		return array(
			'ok'          => true,
			'media_type'  => 'video',
			'file_path'   => $rel_prefix . basename( $dest ),
			'poster_path' => $poster_rel,
			'mime_type'   => $mime,
			'file_size'   => (int) filesize( $dest ),
			'error'       => '',
		);
	}

	/**
	 * Whether proc_open is available (not listed in disable_functions).
	 */
	private static function can_spawn(): bool {
		if ( ! function_exists( 'proc_open' ) ) {
			return false;
		}
		$disabled = (string) ini_get( 'disable_functions' );
		if ( '' === $disabled ) {
			return true;
		}
		$list = array_map( 'trim', explode( ',', strtolower( $disabled ) ) );
		return ! in_array( 'proc_open', $list, true );
	}

	/**
	 * Runs an external command safely without a shell (array argv), bounded by timeout seconds.
	 *
	 * @param array<int,string> $cmd     Command + arguments.
	 * @param int               $timeout Timeout in seconds.
	 */
	private static function run_process( array $cmd, int $timeout ): bool {
		if ( ! self::can_spawn() ) {
			return false;
		}
		$spec = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'pipe', 'w' ),
			2 => array( 'pipe', 'w' ),
		);
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open,WordPress.PHP.NoSilencedErrors.Discouraged -- Background Action Scheduler FFmpeg transcoding with argv array (no shell).
		$proc = @proc_open( $cmd, $spec, $pipes );
		if ( ! is_resource( $proc ) ) {
			return false;
		}
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$deadline = microtime( true ) + max( 1, $timeout );
		$status   = proc_get_status( $proc );
		while ( ! empty( $status['running'] ) && microtime( true ) < $deadline ) {
			stream_get_contents( $pipes[1] );
			stream_get_contents( $pipes[2] );
			usleep( 50000 );
			$status = proc_get_status( $proc );
		}

		$timed_out = ! empty( $status['running'] );
		// Before PHP 8.3 the exit code is reported only by the first proc_get_status() call that sees the
		// process stopped; proc_close() then returns -1. Keep that code instead of trusting proc_close().
		$exit_code = $timed_out ? -1 : (int) $status['exitcode'];

		if ( $timed_out ) {
			proc_terminate( $proc );
			Logger::warning( 'Stories FFmpeg process timed out.', array( 'timeout' => $timeout ) );
		}

		fclose( $pipes[1] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $pipes[2] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$closed = proc_close( $proc );
		if ( ! $timed_out && -1 === $exit_code ) {
			$exit_code = $closed;
		}
		return self::exit_ok( $timed_out, $exit_code );
	}

	/**
	 * Whether a finished process counts as a success (pure, unit tested).
	 *
	 * @param bool $timed_out Whether the process was killed for exceeding its timeout.
	 * @param int  $exit_code Exit code (-1 when unknown).
	 */
	public static function exit_ok( bool $timed_out, int $exit_code ): bool {
		return ! $timed_out && 0 === $exit_code;
	}

	/**
	 * Failed upload result helper.
	 *
	 * @param string $code Error code.
	 * @return array{ok:false,media_type:string,file_path:string,poster_path:string,mime_type:string,file_size:int,error:string}
	 */
	private static function fail( string $code ): array {
		return array(
			'ok'          => false,
			'media_type'  => '',
			'file_path'   => '',
			'poster_path' => '',
			'mime_type'   => '',
			'file_size'   => 0,
			'error'       => $code,
		);
	}
}
