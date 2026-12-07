<?php
/**
 * Stories module configuration and WooCommerce settings fields.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_stories` (autoload=false). Pure defaults and bounds helpers are unit tested.
 */
final class Config {

	public const OPTION_KEY = 'stories';

	public const DISPLAY_BOTH      = 'both';
	public const DISPLAY_FLOATING  = 'floating';
	public const DISPLAY_BAR       = 'bar';
	public const DISPLAY_SHORTCODE = 'shortcode';

	public const DEFAULTS = array(
		'enabled'               => 'no',
		'display_mode'          => self::DISPLAY_BOTH,
		'button_position'       => 'left',
		'button_label'          => 'Stories',
		'store_label'           => 'Motored',
		'ttl_hours'             => 24,
		'image_duration'        => 5,
		'max_video_duration'    => 30,
		'max_video_mb'          => 15,
		'max_image_mb'          => 5,
		'optimize_video'        => 'yes',
		'allow_customer_upload' => 'yes',
		'customer_daily_limit'  => 3,
		'notify_pending'        => 'yes',
		'notify_email'          => '',
		'hide_on_cart_checkout' => 'yes',
		'freesound_api_key'     => '',
	);

	/**
	 * Fields of WooCommerce > Settings > Motored > Stories.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function settings(): array {
		$ffmpeg_note = MediaProcessor::has_ffmpeg()
			? __( 'FFmpeg detected on this server: uploaded videos are transcoded in the background via Action Scheduler (720p H.264 faststart).', 'motored-core' )
			: __( 'FFmpeg was not detected on this server: videos are validated by format/size and delivered lazily on tap without preloading.', 'motored-core' );

		return array(
			array(
				'title' => __( 'Stories / Reels', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( '24-hour Instagram-style stories with automatic file deletion, lazy video playback, and optional moderated customer uploads.', 'motored-core' ),
				'id'    => 'motored_stories_title',
			),
			array(
				'title'    => __( 'Enable Stories', 'motored-core' ),
				'desc'     => __( 'Show active stories on the storefront.', 'motored-core' ),
				'id'       => 'motored_stories[enabled]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Storefront layout', 'motored-core' ),
				'desc_tip' => __( 'Choose how shoppers access stories on the store.', 'motored-core' ),
				'id'       => 'motored_stories[display_mode]',
				'type'     => 'select',
				'default'  => self::DEFAULTS['display_mode'],
				'options'  => array(
					self::DISPLAY_BOTH      => __( 'Floating button + mobile Instagram bar', 'motored-core' ),
					self::DISPLAY_FLOATING  => __( 'Draggable floating button only', 'motored-core' ),
					self::DISPLAY_BAR       => __( 'Mobile Instagram bar only (above header)', 'motored-core' ),
					self::DISPLAY_SHORTCODE => __( 'Shortcode [motored_stories] only', 'motored-core' ),
				),
				'autoload' => false,
			),
			array(
				'title'    => __( 'Floating button default side', 'motored-core' ),
				'desc_tip' => __( 'Initial corner of the floating button. Shoppers can drag it anywhere on screen.', 'motored-core' ),
				'id'       => 'motored_stories[button_position]',
				'type'     => 'select',
				'default'  => self::DEFAULTS['button_position'],
				'options'  => array(
					'left'  => __( 'Bottom left', 'motored-core' ),
					'right' => __( 'Bottom right', 'motored-core' ),
				),
				'autoload' => false,
			),
			array(
				'title'    => __( 'Floating button label', 'motored-core' ),
				'desc_tip' => __( 'Short label shown next to the floating story ring on desktop.', 'motored-core' ),
				'id'       => 'motored_stories[button_label]',
				'type'     => 'text',
				'default'  => self::DEFAULTS['button_label'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Store author name', 'motored-core' ),
				'desc_tip' => __( 'Default name shown on stories published from wp-admin.', 'motored-core' ),
				'id'       => 'motored_stories[store_label]',
				'type'     => 'text',
				'default'  => self::DEFAULTS['store_label'],
				'autoload' => false,
			),
			array(
				'title'             => __( 'Expiration (hours)', 'motored-core' ),
				'desc'              => __( 'After this time from publication/approval, the story and its files are permanently deleted from the server.', 'motored-core' ),
				'desc_tip'          => true,
				'id'                => 'motored_stories[ttl_hours]',
				'type'              => 'number',
				'default'           => self::DEFAULTS['ttl_hours'],
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '168',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'             => __( 'Image duration (seconds)', 'motored-core' ),
				'desc_tip'          => __( 'How long each photo story stays on screen before advancing.', 'motored-core' ),
				'id'                => 'motored_stories[image_duration]',
				'type'              => 'number',
				'default'           => self::DEFAULTS['image_duration'],
				'custom_attributes' => array(
					'min'  => '2',
					'max'  => '15',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'             => __( 'Max video duration (seconds)', 'motored-core' ),
				'desc_tip'          => __( 'Videos are capped to this duration during playback and FFmpeg optimization.', 'motored-core' ),
				'id'                => 'motored_stories[max_video_duration]',
				'type'              => 'number',
				'default'           => self::DEFAULTS['max_video_duration'],
				'custom_attributes' => array(
					'min'  => '5',
					'max'  => '60',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'             => __( 'Max video file size (MB)', 'motored-core' ),
				'desc_tip'          => __( 'Maximum upload size for MP4/WebM/MOV videos (hard cap 30 MB).', 'motored-core' ),
				'id'                => 'motored_stories[max_video_mb]',
				'type'              => 'number',
				'default'           => self::DEFAULTS['max_video_mb'],
				'custom_attributes' => array(
					'min'  => '2',
					'max'  => '30',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'             => __( 'Max image file size (MB)', 'motored-core' ),
				'desc_tip'          => __( 'Maximum upload size for JPG/PNG/WebP photos (automatically resized and converted to WebP).', 'motored-core' ),
				'id'                => 'motored_stories[max_image_mb]',
				'type'              => 'number',
				'default'           => self::DEFAULTS['max_image_mb'],
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '15',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'    => __( 'Optimize videos in background', 'motored-core' ),
				'desc'     => $ffmpeg_note,
				'id'       => 'motored_stories[optimize_video]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['optimize_video'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Customer story uploads', 'motored-core' ),
				'desc'     => __( 'Allow logged-in customers to upload stories. Every customer story stays pending until you approve it.', 'motored-core' ),
				'id'       => 'motored_stories[allow_customer_upload]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['allow_customer_upload'],
				'autoload' => false,
			),
			array(
				'title'             => __( 'Customer daily upload limit', 'motored-core' ),
				'desc_tip'          => __( 'Maximum number of stories a logged-in customer can submit within 24 hours.', 'motored-core' ),
				'id'                => 'motored_stories[customer_daily_limit]',
				'type'              => 'number',
				'default'           => self::DEFAULTS['customer_daily_limit'],
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '10',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'    => __( 'E-mail on new customer stories', 'motored-core' ),
				'desc'     => __( 'Send an e-mail (in the background) when customer stories wait for approval. Pending stories are deleted after 7 days without review.', 'motored-core' ),
				'id'       => 'motored_stories[notify_pending]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['notify_pending'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Notification e-mail address', 'motored-core' ),
				'desc_tip' => __( 'Leave empty to use the site administration e-mail.', 'motored-core' ),
				'id'       => 'motored_stories[notify_email]',
				'type'     => 'email',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'    => __( 'Hide on cart and checkout', 'motored-core' ),
				'desc'     => __( 'Keep cart and checkout free of distractions (checkout is always excluded).', 'motored-core' ),
				'id'       => 'motored_stories[hide_on_cart_checkout]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['hide_on_cart_checkout'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Freesound API key (optional)', 'motored-core' ),
				'desc'     => __( 'Free API key from freesound.org/apiv2/apply to search and import CC0 sounds (e.g. motorcycle engines) into your Story audio library. Can also be defined as MOTORED_FREESOUND_API_KEY in wp-config.php.', 'motored-core' ),
				'id'       => 'motored_stories[freesound_api_key]',
				'type'     => 'password',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_stories_title',
			),
		);
	}

	/**
	 * Whether the module is enabled.
	 */
	public static function enabled(): bool {
		return Options::is_enabled( self::OPTION_KEY, 'enabled' );
	}

	/**
	 * Whether a yes/no option is enabled.
	 *
	 * @param string $key Key.
	 */
	public static function on( string $key ): bool {
		return Options::is_enabled( self::OPTION_KEY, $key );
	}

	/**
	 * Reads a trimmed string option.
	 *
	 * @param string $key Key.
	 */
	public static function get_string( string $key ): string {
		$value = Options::get( self::OPTION_KEY, $key, self::DEFAULTS[ $key ] ?? '' );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Reads a bounded integer option.
	 *
	 * @param string $key Key.
	 * @param int    $min Minimum value.
	 * @param int    $max Maximum value.
	 */
	public static function get_int( string $key, int $min, int $max ): int {
		$raw = Options::get( self::OPTION_KEY, $key, self::DEFAULTS[ $key ] ?? $min );
		$val = is_numeric( $raw ) ? (int) $raw : $min;
		return max( $min, min( $max, $val ) );
	}

	/**
	 * Active display mode (`both`, `floating`, `bar`, `shortcode`).
	 */
	public static function display_mode(): string {
		$mode = self::get_string( 'display_mode' );
		$all  = array( self::DISPLAY_BOTH, self::DISPLAY_FLOATING, self::DISPLAY_BAR, self::DISPLAY_SHORTCODE );
		return in_array( $mode, $all, true ) ? $mode : self::DISPLAY_BOTH;
	}

	/**
	 * Whether the floating button should render.
	 */
	public static function show_floating(): bool {
		$mode = self::display_mode();
		return self::DISPLAY_BOTH === $mode || self::DISPLAY_FLOATING === $mode;
	}

	/**
	 * Whether the mobile Instagram bar should render.
	 */
	public static function show_bar(): bool {
		$mode = self::display_mode();
		return self::DISPLAY_BOTH === $mode || self::DISPLAY_BAR === $mode;
	}

	/**
	 * Expiration window in hours (1..168, default 24).
	 */
	public static function ttl_hours(): int {
		return self::get_int( 'ttl_hours', 1, 168 );
	}

	/**
	 * Photo slide duration in seconds (2..15, default 5).
	 */
	public static function image_duration(): int {
		return self::get_int( 'image_duration', 2, 15 );
	}

	/**
	 * Max video duration in seconds (5..60, default 30).
	 */
	public static function max_video_duration(): int {
		return self::get_int( 'max_video_duration', 5, 60 );
	}

	/**
	 * Max video upload size in bytes.
	 */
	public static function max_video_bytes(): int {
		return self::get_int( 'max_video_mb', 2, 30 ) * 1024 * 1024;
	}

	/**
	 * Max image upload size in bytes.
	 */
	public static function max_image_bytes(): int {
		return self::get_int( 'max_image_mb', 1, 15 ) * 1024 * 1024;
	}

	/**
	 * Customer daily submission limit.
	 */
	public static function customer_daily_limit(): int {
		return self::get_int( 'customer_daily_limit', 1, 10 );
	}

	/**
	 * Default store label.
	 */
	public static function store_label(): string {
		$label = self::get_string( 'store_label' );
		return '' !== $label ? $label : 'Motored';
	}

	/**
	 * Freesound API key (constant MOTORED_FREESOUND_API_KEY takes precedence over saved option).
	 */
	public static function freesound_api_key(): string {
		if ( defined( 'MOTORED_FREESOUND_API_KEY' ) && is_string( MOTORED_FREESOUND_API_KEY ) && '' !== trim( MOTORED_FREESOUND_API_KEY ) ) {
			return trim( MOTORED_FREESOUND_API_KEY );
		}
		return self::get_string( 'freesound_api_key' );
	}
}
