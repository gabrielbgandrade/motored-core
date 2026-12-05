<?php
/**
 * Logged-in customer story upload handler via WooCommerce wc-ajax.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

defined( 'ABSPATH' ) || exit;

/**
 * Accepts photo/video story submissions from logged-in customers and stores them as `pending`
 * so an administrator must approve them before they appear on the storefront.
 */
final class CustomerUpload {

	public const AJAX_ACTION  = 'motored_story_upload';
	public const NONCE_ACTION = 'motored_story_upload';

	/**
	 * Store-wide cap on stories waiting for moderation. Anyone can open a customer account, so the
	 * per-user daily limit alone does not bound disk use; past this cap uploads wait for the queue to clear.
	 */
	public const MAX_PENDING = 30;

	/**
	 * Registers the wc-ajax handler (logged-in users only).
	 */
	public function register(): void {
		add_action( 'wc_ajax_' . self::AJAX_ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Processes a logged-in customer story submission.
	 */
	public function handle(): void {
		if ( ! Config::enabled() || ! Config::on( 'allow_customer_upload' ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Customer story uploads are currently disabled.', 'motored-core' ) ),
				403
			);
		}

		if ( ! is_user_logged_in() ) {
			wp_send_json_error(
				array( 'message' => __( 'Sign in to upload a story.', 'motored-core' ) ),
				401
			);
		}

		$nonce = isset( $_POST['nonce'] ) && is_string( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error(
				array( 'message' => __( 'Your session expired. Reload the page and try again.', 'motored-core' ) ),
				403
			);
		}

		$user_id = get_current_user_id();
		if ( StoryRepository::pending_count() >= self::MAX_PENDING ) {
			wp_send_json_error(
				array( 'message' => __( 'We are reviewing many stories right now. Try again in a few hours.', 'motored-core' ) ),
				429
			);
		}
		if ( StoryRepository::count_recent_by_user( $user_id ) >= Config::customer_daily_limit() ) {
			wp_send_json_error(
				array( 'message' => __( 'You reached the daily story upload limit. Try again tomorrow.', 'motored-core' ) ),
				429
			);
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside MediaProcessor::process_upload().
		$file = isset( $_FILES['story_media'] ) && is_array( $_FILES['story_media'] ) ? $_FILES['story_media'] : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside MediaProcessor::process_upload().
		$poster = isset( $_FILES['story_poster'] ) && is_array( $_FILES['story_poster'] ) ? $_FILES['story_poster'] : null;

		$processed = MediaProcessor::process_upload( $file, $poster );
		if ( ! $processed['ok'] ) {
			wp_send_json_error(
				array( 'message' => self::error_message( $processed['error'] ) ),
				400
			);
		}

		$user        = wp_get_current_user();
		$author_name = '';
		if ( $user instanceof \WP_User && $user->ID > 0 ) {
			$first       = trim( (string) $user->first_name );
			$author_name = '' !== $first ? $first : trim( (string) $user->display_name );
		}
		if ( '' === $author_name ) {
			$author_name = __( 'Customer', 'motored-core' );
		}

		$caption = isset( $_POST['caption'] ) && is_string( $_POST['caption'] )
			? sanitize_text_field( wp_unslash( $_POST['caption'] ) )
			: '';

		$story_id = StoryRepository::insert(
			array(
				'user_id'      => $user_id,
				'author_name'  => $author_name,
				'author_type'  => 'customer',
				'media_type'   => $processed['media_type'],
				'file_path'    => $processed['file_path'],
				'poster_path'  => $processed['poster_path'],
				'mime_type'    => $processed['mime_type'],
				'file_size'    => $processed['file_size'],
				'duration_sec' => 'video' === $processed['media_type'] ? Config::max_video_duration() : Config::image_duration(),
				'caption'      => $caption,
				'link_url'     => '',
				'link_label'   => '',
				'status'       => StoryRepository::STATUS_PENDING,
			)
		);

		if ( $story_id < 1 ) {
			Storage::delete_files( $processed['file_path'], $processed['poster_path'] );
			wp_send_json_error(
				array( 'message' => __( 'Could not save your story. Please try again.', 'motored-core' ) ),
				500
			);
		}

		if ( 'video' === $processed['media_type'] ) {
			MediaProcessor::schedule_video_optimization( $story_id );
		}

		wp_send_json_success(
			array(
				'message' => __( 'Story received! It will appear on the store for 24 hours once approved.', 'motored-core' ),
			)
		);
	}

	/**
	 * Maps an internal upload error code to a customer-facing message.
	 *
	 * @param string $code Error code.
	 */
	private static function error_message( string $code ): string {
		$map = array(
			'image_too_large'    => sprintf(
				/* translators: %d: max image size in MB */
				__( 'The photo is too large (max %d MB).', 'motored-core' ),
				Config::get_int( 'max_image_mb', 1, 15 )
			),
			'video_too_large'    => sprintf(
				/* translators: %d: max video size in MB */
				__( 'The video is too large (max %d MB).', 'motored-core' ),
				Config::get_int( 'max_video_mb', 2, 30 )
			),
			'unsupported_format' => __( 'Unsupported file. Upload a photo (JPG, PNG, WebP) or short video (MP4, WebM, MOV).', 'motored-core' ),
			'missing_file'       => __( 'Choose a photo or video to upload.', 'motored-core' ),
		);
		return $map[ $code ] ?? __( 'Could not upload your story. Please try again.', 'motored-core' );
	}
}
