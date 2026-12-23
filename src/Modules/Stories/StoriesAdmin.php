<?php
/**
 * Admin UI for Stories: top-level WP menu "Stories / Reels", moderation, upload, and WC settings section.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Admin\Ui;
use Motored\Core\Integration\FreesoundClient;

defined( 'ABSPATH' ) || exit;

/**
 * Only instantiated in admin requests. Uses Admin\Ui and motored-admin.css exclusively (SharedAdminUiTest).
 */
final class StoriesAdmin {

	public const SECTION            = 'stories';
	public const PAGE               = 'motored-stories';
	public const UPLOAD_ACTION      = 'motored_stories_admin_upload';
	public const EDIT_ACTION        = 'motored_stories_admin_edit';
	public const MANAGE_ACTION      = 'motored_stories_admin_manage';
	public const REORDER_ACTION     = 'motored_stories_admin_reorder';
	public const POSTER_ACTION      = 'motored_stories_admin_poster';
	public const PURGE_ACTION       = 'motored_stories_admin_purge';
	public const AUDIO_UP_ACTION    = 'motored_stories_audio_upload';
	public const AUDIO_START_ACTION = 'motored_stories_audio_start';
	public const AUDIO_DEL_ACTION   = 'motored_stories_audio_delete';
	public const AUDIO_FS_ACTION    = 'motored_stories_audio_freesound';
	public const UPLOAD_NONCE       = 'motored_stories_upload';
	public const EDIT_NONCE         = 'motored_stories_edit';
	public const MANAGE_NONCE       = 'motored_stories_manage';
	public const REORDER_NONCE      = 'motored_stories_reorder';
	public const POSTER_NONCE       = 'motored_stories_poster';
	public const PURGE_NONCE        = 'motored_stories_purge';
	public const AUDIO_NONCE        = 'motored_stories_audio';
	public const PRODUCT_CHOICES    = 300;

	/**
	 * Memoized product choices for the link selectors.
	 *
	 * @var array<int,string>|null
	 */
	private ?array $products = null;

	/**
	 * Registers admin hooks.
	 */
	public function register(): void {
		SectionRegistry::add(
			self::SECTION,
			static fn(): string => __( 'Stories / Reels', 'motored-core' ),
			array( Config::class, 'settings' ),
			null,
			49
		);
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_script' ) );
		add_action( 'admin_post_' . self::UPLOAD_ACTION, array( $this, 'handle_upload' ) );
		add_action( 'admin_post_' . self::EDIT_ACTION, array( $this, 'handle_edit' ) );
		add_action( 'admin_post_' . self::MANAGE_ACTION, array( $this, 'handle_manage' ) );
		add_action( 'admin_post_' . self::REORDER_ACTION, array( $this, 'handle_reorder' ) );
		add_action( 'admin_post_' . self::POSTER_ACTION, array( $this, 'handle_poster' ) );
		add_action( 'admin_post_' . self::PURGE_ACTION, array( $this, 'handle_purge' ) );
		add_action( 'admin_post_' . self::AUDIO_UP_ACTION, array( $this, 'handle_audio_upload' ) );
		add_action( 'admin_post_' . self::AUDIO_START_ACTION, array( $this, 'handle_audio_start' ) );
		add_action( 'admin_post_' . self::AUDIO_DEL_ACTION, array( $this, 'handle_audio_delete' ) );
		add_action( 'admin_post_' . self::AUDIO_FS_ACTION, array( $this, 'handle_freesound_import' ) );
	}

	/**
	 * Registers the top-level "Stories / Reels" menu in the WordPress sidebar.
	 */
	public function add_menu(): void {
		// admin_menu runs on every admin screen: one cached count, not the full stats.
		$pending = StoryRepository::pending_count();
		$label   = __( 'Stories / Reels', 'motored-core' );
		if ( $pending > 0 ) {
			$label .= sprintf(
				' <span class="awaiting-mod count-%1$d"><span class="pending-count">%1$d</span></span>',
				$pending
			);
		}
		add_menu_page(
			__( 'Stories / Reels', 'motored-core' ),
			$label,
			'manage_woocommerce',
			self::PAGE,
			array( $this, 'render_page' ),
			'dashicons-format-video',
			56
		);
	}

	/**
	 * Enqueues the tiny video-poster capture script only on the Stories admin screen.
	 */
	public function enqueue_admin_script(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( self::PAGE !== $page ) {
			return;
		}
		if ( function_exists( 'wp_enqueue_media' ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_script(
			'motored-stories-admin',
			MOTORED_CORE_URL . 'assets/admin/motored-stories-admin.js',
			array(),
			\Motored\Core\Support\Assets::version( 'assets/admin/motored-stories-admin.js' ),
			true
		);
	}

	/**
	 * Handles admin story upload (published immediately with 24h TTL).
	 */
	public function handle_upload(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::UPLOAD_NONCE );

		$attachment_id = isset( $_POST['attachment_id'] ) && is_numeric( $_POST['attachment_id'] ) ? absint( $_POST['attachment_id'] ) : 0;

		if ( $attachment_id > 0 ) {
			$mime       = (string) get_post_mime_type( $attachment_id );
			$media_type = 'image';
			if ( isset( MediaProcessor::IMAGE_MIMES[ $mime ] ) ) {
				$media_type = 'image';
			} elseif ( isset( MediaProcessor::VIDEO_MIMES[ $mime ] ) ) {
				$media_type = 'video';
			} else {
				$this->redirect_with_notice( 'error', 'unsupported_format' );
			}
			$attached_file = get_attached_file( $attachment_id );
			$file_size     = is_string( $attached_file ) && is_file( $attached_file ) ? (int) filesize( $attached_file ) : 0;
			$processed     = array(
				'ok'          => true,
				'media_type'  => $media_type,
				'file_path'   => '',
				'poster_path' => '',
				'mime_type'   => $mime,
				'file_size'   => $file_size,
				'error'       => '',
			);
		} else {
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside MediaProcessor::process_upload().
			$file = isset( $_FILES['story_media'] ) && is_array( $_FILES['story_media'] ) ? $_FILES['story_media'] : array();
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside MediaProcessor::process_upload().
			$poster = isset( $_FILES['story_poster'] ) && is_array( $_FILES['story_poster'] ) ? $_FILES['story_poster'] : null;

			$processed = MediaProcessor::process_upload( $file, $poster );
			if ( ! $processed['ok'] ) {
				$this->redirect_with_notice( 'error', $processed['error'] );
			}
		}

		$author_name = isset( $_POST['author_name'] ) && is_string( $_POST['author_name'] )
			? sanitize_text_field( wp_unslash( $_POST['author_name'] ) )
			: '';
		if ( '' === $author_name ) {
			$author_name = Config::store_label();
		}

		$caption       = isset( $_POST['caption'] ) && is_string( $_POST['caption'] ) ? sanitize_text_field( wp_unslash( $_POST['caption'] ) ) : '';
		$product_id    = isset( $_POST['product_id'] ) && is_numeric( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0;
		$overlay_id    = isset( $_POST['overlay_id'] ) && is_numeric( $_POST['overlay_id'] ) ? absint( $_POST['overlay_id'] ) : 0;
		$overlay_pos   = isset( $_POST['overlay_pos'] ) && is_string( $_POST['overlay_pos'] ) ? StoryRepository::sanitize_pos( sanitize_key( wp_unslash( $_POST['overlay_pos'] ) ) ) : 'bottom';
		$link_url      = isset( $_POST['link_url'] ) && is_string( $_POST['link_url'] ) ? esc_url_raw( wp_unslash( $_POST['link_url'] ) ) : '';
		$link_label    = isset( $_POST['link_label'] ) && is_string( $_POST['link_label'] ) ? sanitize_text_field( wp_unslash( $_POST['link_label'] ) ) : '';
		$save_mode     = isset( $_POST['save_mode'] ) && is_string( $_POST['save_mode'] ) ? sanitize_key( wp_unslash( $_POST['save_mode'] ) ) : 'publish';
		$is_pinned     = ! empty( $_POST['is_pinned'] ) ? 1 : 0;
		$never_expires = ! empty( $_POST['never_expires'] ) ? 1 : 0;
		$status        = in_array( $save_mode, array( 'draft', 'builder' ), true )
			? StoryRepository::STATUS_DRAFT
			: StoryRepository::STATUS_PUBLISHED;
		// The duration field is for photos; a video plays to its own end (capped by the max video duration).
		$duration = 'video' === $processed['media_type']
			? Config::max_video_duration()
			: ( isset( $_POST['duration_sec'] ) && is_numeric( $_POST['duration_sec'] ) ? (int) $_POST['duration_sec'] : Config::image_duration() );

		$story_id = StoryRepository::insert(
			array(
				'user_id'       => get_current_user_id(),
				'author_name'   => $author_name,
				'author_type'   => 'store',
				'media_type'    => $processed['media_type'],
				'attachment_id' => $attachment_id,
				'file_path'     => $processed['file_path'],
				'poster_path'   => $processed['poster_path'],
				'mime_type'     => $processed['mime_type'],
				'file_size'     => $processed['file_size'],
				'duration_sec'  => $duration,
				'mute_video'    => ! empty( $_POST['mute_video'] ) ? 1 : 0,
				'is_pinned'     => $is_pinned,
				'never_expires' => $never_expires,
				'caption'       => $caption,
				'product_id'    => $product_id,
				'overlay_id'    => $overlay_id,
				'overlay_pos'   => $overlay_pos,
				'link_url'      => $link_url,
				'link_label'    => $link_label,
				'status'        => $status,
			)
		);

		if ( $story_id < 1 ) {
			if ( 0 === $attachment_id ) {
				Storage::delete_files( $processed['file_path'], $processed['poster_path'] );
			}
			$this->redirect_with_notice( 'error', 'db_insert_failed' );
		}

		if ( 0 === $attachment_id && 'video' === $processed['media_type'] ) {
			MediaProcessor::schedule_video_optimization( $story_id );
		}

		if ( 'builder' === $save_mode ) {
			$builder_url = (string) apply_filters( 'motored_stories_builder_url', '', $story_id, $overlay_id );
			if ( '' !== $builder_url ) {
				wp_safe_redirect( $builder_url );
				exit;
			}
		}

		if ( StoryRepository::STATUS_DRAFT === $status ) {
			wp_safe_redirect(
				add_query_arg(
					array(
						'page'           => self::PAGE,
						'edit'           => $story_id,
						'motored_notice' => 'draft_saved',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		$this->redirect_with_notice( 'published', 'ok' );
	}

	/**
	 * Handles editing an existing story (before or after publishing).
	 */
	public function handle_edit(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::EDIT_NONCE );

		$story_id = isset( $_POST['story_id'] ) && is_numeric( $_POST['story_id'] ) ? absint( $_POST['story_id'] ) : 0;
		$story    = StoryRepository::find( $story_id );
		if ( null === $story ) {
			$this->redirect_with_notice( 'error', 'invalid_story' );
		}

		$author_name = isset( $_POST['author_name'] ) && is_string( $_POST['author_name'] )
			? sanitize_text_field( wp_unslash( $_POST['author_name'] ) )
			: '';
		if ( '' === $author_name ) {
			$author_name = Config::store_label();
		}

		$save_mode   = isset( $_POST['save_mode'] ) && is_string( $_POST['save_mode'] ) ? sanitize_key( wp_unslash( $_POST['save_mode'] ) ) : 'save';
		$publish_now = 'publish' === $save_mode;
		$is_video    = 'video' === ( $story['media_type'] ?? '' );
		$duration    = (int) ( $story['duration_sec'] ?? Config::image_duration() );
		if ( ! $is_video && isset( $_POST['duration_sec'] ) && is_numeric( $_POST['duration_sec'] ) ) {
			$duration = (int) $_POST['duration_sec'];
		}
		// The overlay select only prints when the theme offers blocks: a missing field keeps the linked block.
		$overlay_id = isset( $_POST['overlay_id'] ) && is_numeric( $_POST['overlay_id'] )
			? absint( $_POST['overlay_id'] )
			: (int) ( $story['overlay_id'] ?? 0 );

		$new_mute      = ! empty( $_POST['mute_video'] ) ? 1 : 0;
		$was_mute      = ! empty( $story['mute_video'] ) ? 1 : 0;
		$is_pinned     = ! empty( $_POST['is_pinned'] ) ? 1 : 0;
		$never_expires = ! empty( $_POST['never_expires'] ) ? 1 : 0;

		StoryRepository::update_details(
			$story_id,
			array(
				'author_name'   => $author_name,
				'duration_sec'  => $duration,
				'mute_video'    => $new_mute,
				'is_pinned'     => $is_pinned,
				'never_expires' => $never_expires,
				'caption'       => isset( $_POST['caption'] ) && is_string( $_POST['caption'] ) ? sanitize_text_field( wp_unslash( $_POST['caption'] ) ) : '',
				'product_id'    => isset( $_POST['product_id'] ) && is_numeric( $_POST['product_id'] ) ? absint( $_POST['product_id'] ) : 0,
				'overlay_id'    => $overlay_id,
				'overlay_pos'   => isset( $_POST['overlay_pos'] ) && is_string( $_POST['overlay_pos'] ) ? StoryRepository::sanitize_pos( sanitize_key( wp_unslash( $_POST['overlay_pos'] ) ) ) : StoryRepository::sanitize_pos( (string) ( $story['overlay_pos'] ?? 'bottom' ) ),
				'link_url'      => isset( $_POST['link_url'] ) && is_string( $_POST['link_url'] ) ? esc_url_raw( wp_unslash( $_POST['link_url'] ) ) : '',
				'link_label'    => isset( $_POST['link_label'] ) && is_string( $_POST['link_label'] ) ? sanitize_text_field( wp_unslash( $_POST['link_label'] ) ) : '',
			),
			$publish_now
		);

		// Re-run FFmpeg optimization when muting a direct-uploaded video so the audio stream is stripped on disk.
		if ( $is_video && 1 === $new_mute && 0 === $was_mute && 0 === (int) ( $story['attachment_id'] ?? 0 ) ) {
			MediaProcessor::schedule_video_optimization( $story_id );
		}

		// Optional custom 9:16 portrait card cover uploaded from the Edit form.
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside MediaProcessor::replace_poster().
		$poster = isset( $_FILES['story_poster'] ) && is_array( $_FILES['story_poster'] ) ? $_FILES['story_poster'] : null;
		if ( is_array( $poster ) && isset( $poster['error'] ) && UPLOAD_ERR_OK === (int) $poster['error'] ) {
			$replaced = MediaProcessor::replace_poster( $story, $poster );
			if ( ! $replaced['ok'] ) {
				$this->redirect_with_notice( 'error', $replaced['error'] );
			}
		}

		if ( $publish_now ) {
			$this->redirect_with_notice( 'published', 'ok' );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => self::PAGE,
					'edit'           => $story_id,
					'motored_notice' => 'updated',
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Handles approve / reject / delete actions on a story row.
	 */
	public function handle_manage(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::MANAGE_NONCE );

		$story_id = isset( $_REQUEST['story_id'] ) && is_numeric( $_REQUEST['story_id'] ) ? absint( $_REQUEST['story_id'] ) : 0;
		$op       = isset( $_REQUEST['op'] ) && is_string( $_REQUEST['op'] ) ? sanitize_key( wp_unslash( $_REQUEST['op'] ) ) : '';

		if ( $story_id < 1 ) {
			$this->redirect_with_notice( 'error', 'invalid_story' );
		}

		$ops = array(
			'approve' => array( 'approved', static fn(): bool => StoryRepository::approve( $story_id ) ),
			'reject'  => array( 'rejected', static fn(): bool => StoryRepository::reject( $story_id ) ),
			'pin'     => array( 'pinned', static fn(): bool => StoryRepository::set_pinned( $story_id, true ) ),
			'unpin'   => array( 'unpinned', static fn(): bool => StoryRepository::set_pinned( $story_id, false ) ),
			'delete'  => array( 'deleted', static fn(): bool => StoryRepository::delete( $story_id ) ),
		);
		if ( ! isset( $ops[ $op ] ) ) {
			$this->redirect_with_notice( 'error', 'unknown_op' );
		}
		// A story can disappear between the list render and the click (expired and purged meanwhile).
		if ( null === StoryRepository::find( $story_id ) ) {
			$this->redirect_with_notice( 'error', 'invalid_story' );
		}
		$done = ( $ops[ $op ][1] )();
		$this->redirect_with_notice( $done ? $ops[ $op ][0] : 'error', $done ? 'ok' : 'action_failed' );
	}

	/**
	 * Handles story reordering (drag-and-drop or up/down buttons).
	 */
	public function handle_reorder(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::REORDER_NONCE );

		$raw = isset( $_POST['order'] ) && is_string( $_POST['order'] ) ? sanitize_text_field( wp_unslash( $_POST['order'] ) ) : '';
		$ids = array_values( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) );
		$ok  = array() !== $ids && StoryRepository::reorder( $ids );

		$is_xhr = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& is_string( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& 'xmlhttprequest' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) );

		if ( $is_xhr ) {
			if ( $ok ) {
				wp_send_json_success( array( 'message' => __( 'Order saved.', 'motored-core' ) ) );
			}
			wp_send_json_error( array( 'message' => __( 'Could not save order.', 'motored-core' ) ), 400 );
		}

		$this->redirect_with_notice( $ok ? 'reordered' : 'error', $ok ? 'ok' : 'invalid_story' );
	}

	/**
	 * Handles replacing or regenerating a story's 450×800 (9:16) card cover poster.
	 */
	public function handle_poster(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::POSTER_NONCE );

		$is_xhr = isset( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& is_string( $_SERVER['HTTP_X_REQUESTED_WITH'] )
			&& 'xmlhttprequest' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUESTED_WITH'] ) ) );

		$story_id = isset( $_POST['story_id'] ) && is_numeric( $_POST['story_id'] ) ? absint( $_POST['story_id'] ) : 0;
		$story    = StoryRepository::find( $story_id );
		if ( null === $story ) {
			if ( $is_xhr ) {
				wp_send_json_error( array( 'message' => $this->error_message( 'invalid_story' ) ), 404 );
			}
			$this->redirect_with_notice( 'error', 'invalid_story' );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validated inside MediaProcessor::replace_poster().
		$poster = isset( $_FILES['story_poster'] ) && is_array( $_FILES['story_poster'] ) ? $_FILES['story_poster'] : null;
		$result = MediaProcessor::replace_poster( $story, $poster );

		if ( $is_xhr ) {
			if ( $result['ok'] ) {
				$updated    = StoryRepository::find( $story_id );
				$poster_url = null !== $updated ? Storage::media_urls( $updated )['poster_url'] : '';
				wp_send_json_success( array( 'poster_url' => $poster_url ) );
			}
			wp_send_json_error( array( 'message' => $this->error_message( $result['error'] ) ), 400 );
		}

		$this->redirect_with_notice( $result['ok'] ? 'updated' : 'error', $result['ok'] ? 'ok' : $result['error'] );
	}

	/**
	 * Handles manual purge of expired stories and their files.
	 */
	public function handle_purge(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::PURGE_NONCE );

		$removed = Purger::run();
		$this->redirect_with_notice( 'purged', (string) $removed );
	}

	/**
	 * Renders the Stories / Reels admin screen.
	 */
	public function render_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only view tab.
		$view = isset( $_GET['view'] ) && is_string( $_GET['view'] ) ? sanitize_key( wp_unslash( $_GET['view'] ) ) : 'stories';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only filter tab.
		$filter = isset( $_GET['filter'] ) && is_string( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'all';
		if ( ! in_array( $filter, array( 'all', 'active', 'draft', 'pending', 'rejected' ), true ) ) {
			$filter = 'all';
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only story edit view.
		$edit_id    = isset( $_GET['edit'] ) && is_numeric( $_GET['edit'] ) ? absint( $_GET['edit'] ) : 0;
		$edit_story = $edit_id > 0 ? StoryRepository::find( $edit_id ) : null;

		$counts       = StoryRepository::counts();
		$stories      = StoryRepository::list_for_admin( $filter );
		$bytes        = Storage::total_bytes();
		$settings_url = admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION );
		$page_url     = admin_url( 'admin.php?page=' . self::PAGE );

		echo '<div class="wrap motored-admin">';
		echo '<h1>' . esc_html__( 'Stories / Reels', 'motored-core' ) . '</h1>';

		echo '<div class="motored-actions">';
		echo '<a class="' . esc_attr( 'audio' !== $view ? 'button button-primary' : 'button' ) . '" href="' . esc_url( $page_url ) . '">' . esc_html__( 'Stories', 'motored-core' ) . '</a>';
		echo '<a class="' . esc_attr( 'audio' === $view ? 'button button-primary' : 'button' ) . '" href="' . esc_url( add_query_arg( 'view', 'audio', $page_url ) ) . '">' . esc_html__( 'Audio & Sound Library', 'motored-core' ) . '</a>';
		echo '<a class="button" href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Technical settings', 'motored-core' ) . '</a>';
		echo '</div>';

		$this->render_notice();

		if ( 'audio' === $view ) {
			$this->render_audio_library_view( $page_url, $settings_url );
			echo '</div>';
			return;
		}

		if ( null !== $edit_story ) {
			$this->render_edit_box( $edit_story, $page_url );
		}

		if ( ! Config::enabled() ) {
			echo '<div class="notice notice-warning"><p>';
			echo esc_html__( 'Stories are currently disabled on the storefront.', 'motored-core' ) . ' ';
			echo '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Enable in WooCommerce > Settings > Motored > Stories', 'motored-core' ) . '</a>';
			echo '</p></div>';
		}

		// Stats & top actions box.
		$local_regen_items = array();
		foreach ( $stories as $row ) {
			if ( 0 !== (int) ( $row['attachment_id'] ?? 0 ) ) {
				continue;
			}
			$row_urls = Storage::media_urls( $row );
			if ( '' === $row_urls['file_url'] ) {
				continue;
			}
			$local_regen_items[] = array(
				'id'        => (int) ( $row['id'] ?? 0 ),
				'mediaType' => (string) ( $row['media_type'] ?? 'image' ),
				'fileUrl'   => $row_urls['file_url'],
			);
		}

		Ui::box_open();
		echo '<div class="motored-box__head">';
		echo '<h2 class="motored-box__title">' . esc_html__( 'Status & storage', 'motored-core' ) . '</h2>';
		echo '<div class="motored-actions">';
		echo '<a class="button" href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Technical settings', 'motored-core' ) . '</a>';
		if ( array() !== $local_regen_items ) {
			echo '<button type="button" class="button" data-motored-story-regen'
				. ' data-poster-url="' . esc_url( admin_url( 'admin-post.php' ) ) . '"'
				. ' data-poster-action="' . esc_attr( self::POSTER_ACTION ) . '"'
				. ' data-poster-nonce="' . esc_attr( wp_create_nonce( self::POSTER_NONCE ) ) . '"'
				. ' data-stories="' . esc_attr( (string) wp_json_encode( $local_regen_items ) ) . '"'
				. ' data-msg-running="' . esc_attr__( 'Regenerating covers...', 'motored-core' ) . '"'
				. ' data-msg-done="' . esc_attr__( 'HD covers updated.', 'motored-core' ) . '"'
				. ' data-msg-error="' . esc_attr__( 'Could not regenerate some covers.', 'motored-core' ) . '"'
				. '>' . esc_html__( 'Regenerate HD covers', 'motored-core' ) . '</button>';
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::PURGE_ACTION ) . '" />';
		wp_nonce_field( self::PURGE_NONCE );
		echo '<button type="submit" class="button">' . esc_html__( 'Clean expired now', 'motored-core' ) . '</button>';
		echo '</form>';
		echo '</div></div>';
		if ( array() !== $local_regen_items ) {
			echo '<p class="description" data-motored-regen-status></p>';
		}

		echo '<div class="motored-box__stats">';
		echo '<a class="motored-box__stat" href="' . esc_url( add_query_arg( 'filter', 'active', $page_url ) ) . '"><strong>' . esc_html( (string) $counts['active'] ) . '</strong> ' . esc_html__( 'Active', 'motored-core' ) . '</a>';
		echo '<a class="motored-box__stat" href="' . esc_url( add_query_arg( 'filter', 'draft', $page_url ) ) . '"><strong>' . esc_html( (string) $counts['draft'] ) . '</strong> ' . esc_html__( 'Drafts', 'motored-core' ) . '</a>';
		echo '<a class="motored-box__stat" href="' . esc_url( add_query_arg( 'filter', 'pending', $page_url ) ) . '"><strong>' . esc_html( (string) $counts['pending'] ) . '</strong> ' . esc_html__( 'Pending approval', 'motored-core' ) . '</a>';
		echo '<a class="motored-box__stat" href="' . esc_url( add_query_arg( 'filter', 'rejected', $page_url ) ) . '"><strong>' . esc_html( (string) $counts['rejected'] ) . '</strong> ' . esc_html__( 'Rejected', 'motored-core' ) . '</a>';
		echo '<span class="motored-box__stat" title="' . esc_attr__( 'Each browser counts once per story.', 'motored-core' ) . '"><strong>' . esc_html( number_format_i18n( $counts['views'] ) ) . '</strong> ' . esc_html__( 'Views of active stories', 'motored-core' ) . '</span>';
		echo '<span class="motored-box__stat"><strong>' . esc_html( size_format( $bytes, 1 ) ) . '</strong> ' . esc_html__( 'Disk used', 'motored-core' ) . '</span>';
		echo '<span class="motored-box__stat"><strong>' . esc_html( MediaProcessor::has_ffmpeg() ? __( 'FFmpeg ready', 'motored-core' ) : __( 'No FFmpeg (lazy MP4)', 'motored-core' ) ) . '</strong></span>';
		echo '</div>';
		Ui::box_close();

		// Upload new story form (prioritizing visual builder editing).
		$has_builder = '' !== (string) apply_filters( 'motored_stories_builder_url', '', 1, 0 );
		Ui::box_open();
		echo '<h2 class="motored-box__title">' . esc_html__( 'Publish new Story / Reel', 'motored-core' ) . '</h2>';
		echo '<p class="motored-box__intro">' . esc_html(
			sprintf(
				/* translators: 1: expiration hours, 2: max video MB, 3: max image MB */
				__( 'Timed stories stay live for %1$d hours and are then permanently deleted along with their files, canvas and metadata (unless marked as no expiration). Max video: %2$d MB (MP4/WebM/MOV). Max photo: %3$d MB (JPG/PNG/WebP, auto-optimized to WebP).', 'motored-core' ),
				Config::ttl_hours(),
				Config::get_int( 'max_video_mb', 2, 30 ),
				Config::get_int( 'max_image_mb', 1, 15 )
			)
		) . '</p>';

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-motored-story-admin-form>';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::UPLOAD_ACTION ) . '" />';
		wp_nonce_field( self::UPLOAD_NONCE );

		echo '<div class="motored-box__grid">';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Photo or video (upload or Media Library)', 'motored-core' ),
			'motored-story-media',
			'<input id="motored-story-media" type="file" name="story_media" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime" data-motored-story-file />'
			. '<input type="hidden" name="attachment_id" value="0" data-motored-story-attachment-id />'
			. '<div class="motored-actions">'
			. '<button type="button" class="button" data-motored-story-media-pick>' . esc_html__( 'Choose from Media Library', 'motored-core' ) . '</button>'
			. '<button type="button" class="button" data-motored-story-media-clear hidden>' . esc_html__( 'Clear selection', 'motored-core' ) . '</button>'
			. '</div>'
			. '<span class="description" data-motored-story-media-name></span>',
			__( 'Direct video uploads are compressed in the background by FFmpeg and deleted on expiry; Media Library items are reused as-is.', 'motored-core' )
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Author label', 'motored-core' ),
			'motored-story-author',
			'<input id="motored-story-author" type="text" name="author_name" maxlength="120" value="' . esc_attr( Config::store_label() ) . '" />'
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Highlight & expiration', 'motored-core' ),
			'motored-story-pin',
			'<label class="motored-field__check"><input id="motored-story-pin" type="checkbox" name="is_pinned" value="1" /> ' . esc_html__( 'Pin story first (highlighted with pin badge)', 'motored-core' ) . '</label><br />'
			. '<label class="motored-field__check"><input id="motored-story-never-expires" type="checkbox" name="never_expires" value="1" /> ' . esc_html__( 'No expiration (stay live until deleted manually)', 'motored-core' ) . '</label>'
		);
		echo '</div>';
		echo '</div>';

		if ( ! $has_builder ) {
			echo '<details class="motored-box__details">';
			echo '<summary>' . esc_html__( 'More options (product link, caption, duration, audio)', 'motored-core' ) . '</summary>';

			echo '<div class="motored-box__grid">';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Linked product (optional)', 'motored-core' ),
				'motored-story-product',
				$this->product_select_html( 'motored-story-product', 0 ),
				__( 'Links the story directly to a WooCommerce product when Link URL is empty.', 'motored-core' )
			);
			echo '</div>';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Link URL (optional)', 'motored-core' ),
				'motored-story-link-url',
				'<input id="motored-story-link-url" type="url" name="link_url" maxlength="500" placeholder="https://..." />'
			);
			echo '</div>';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Button text (optional)', 'motored-core' ),
				'motored-story-link-label',
				'<input id="motored-story-link-label" type="text" name="link_label" maxlength="60" placeholder="' . esc_attr__( 'View product', 'motored-core' ) . '" />'
			);
			echo '</div>';
			echo '</div>';

			echo '<div class="motored-box__grid">';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Caption / comment (optional)', 'motored-core' ),
				'motored-story-caption',
				'<input id="motored-story-caption" type="text" name="caption" maxlength="240" placeholder="' . esc_attr__( 'Short text overlay at the bottom of the story', 'motored-core' ) . '" />'
			);
			echo '</div>';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Duration (seconds, for photos)', 'motored-core' ),
				'motored-story-duration',
				'<input id="motored-story-duration" type="number" name="duration_sec" min="2" max="60" value="' . esc_attr( (string) Config::image_duration() ) . '" />'
			);
			echo '</div>';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Visual overlay position', 'motored-core' ),
				'motored-story-overlay-pos',
				$this->overlay_pos_select_html( 'motored-story-overlay-pos', 'bottom' )
			);
			echo '</div>';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Video audio', 'motored-core' ),
				'motored-story-mute-video',
				'<label class="motored-field__check"><input id="motored-story-mute-video" type="checkbox" name="mute_video" value="1" /> ' . esc_html__( 'Mute original video sound (ideal when adding Story Music)', 'motored-core' ) . '</label>'
			);
			echo '</div>';
			echo '</div>';

			echo '</details>';
		}

		echo '<div class="motored-actions">';
		if ( $has_builder ) {
			echo '<button type="submit" name="save_mode" value="builder" class="button button-primary">' . esc_html__( 'Create & edit in visual editor', 'motored-core' ) . '</button>';
			echo '<button type="submit" name="save_mode" value="publish" class="button">' . esc_html__( 'Publish now', 'motored-core' ) . '</button>';
		} else {
			echo '<button type="submit" name="save_mode" value="publish" class="button button-primary">' . esc_html__( 'Publish Story', 'motored-core' ) . '</button>';
		}
		echo '<button type="submit" name="save_mode" value="draft" class="button">' . esc_html__( 'Save as draft', 'motored-core' ) . '</button>';
		echo '</div>';
		echo '</form>';
		Ui::box_close();

		// Filter links + list table.
		Ui::box_open();
		echo '<div class="motored-box__head">';
		echo '<h2 class="motored-box__title">' . esc_html__( 'Stories', 'motored-core' ) . '</h2>';
		echo '<div class="motored-actions">';
		$tabs = array(
			'all'      => __( 'All', 'motored-core' ),
			'active'   => __( 'Active', 'motored-core' ),
			'draft'    => __( 'Drafts', 'motored-core' ),
			'pending'  => __( 'Pending approval', 'motored-core' ),
			'rejected' => __( 'Rejected', 'motored-core' ),
		);
		foreach ( $tabs as $key => $tab_label ) {
			$cls = $filter === $key ? 'button button-primary' : 'button';
			echo '<a class="' . esc_attr( $cls ) . '" href="' . esc_url( add_query_arg( 'filter', $key, $page_url ) ) . '">' . esc_html( $tab_label ) . '</a>';
		}
		echo '</div></div>';

		if ( array() === $stories ) {
			echo '<p>' . esc_html__( 'No stories in this view yet.', 'motored-core' ) . '</p>';
		} else {
			echo '<p class="description" data-motored-reorder-status>' . esc_html__( 'Drag rows or use the arrows to reorder stories. Pinned stories always appear first on the storefront.', 'motored-core' ) . '</p>';
			Ui::table_open( false, true );
			Ui::table_head(
				array(
					__( 'Order', 'motored-core' )   => 'xs',
					__( 'Preview', 'motored-core' ) => 'xs',
					__( 'Author', 'motored-core' )  => 'md',
					__( 'Media', 'motored-core' )   => 'md',
					__( 'Views', 'motored-core' )   => 'xs',
					__( 'Details', 'motored-core' ) => 'grow',
					__( 'Status', 'motored-core' )  => 'md',
					__( 'Actions', 'motored-core' ) => 'lg',
				)
			);
			echo '<tbody data-motored-story-sortable data-reorder-url="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-reorder-action="' . esc_attr( self::REORDER_ACTION ) . '" data-reorder-nonce="' . esc_attr( wp_create_nonce( self::REORDER_NONCE ) ) . '" data-msg-saving="' . esc_attr__( 'Saving order...', 'motored-core' ) . '" data-msg-saved="' . esc_attr__( 'Order saved.', 'motored-core' ) . '" data-msg-error="' . esc_attr__( 'Could not save order.', 'motored-core' ) . '">';
			foreach ( $stories as $story ) {
				$this->render_row( $story );
			}
			echo '</tbody>';
			Ui::table_close();
		}
		Ui::box_close();

		echo '</div>';
	}

	/**
	 * Renders one row of the admin stories table.
	 *
	 * @param array<string,mixed> $story Story DB row.
	 */
	private function render_row( array $story ): void {
		$id            = (int) ( $story['id'] ?? 0 );
		$author_name   = (string) ( $story['author_name'] ?? '' );
		$author_type   = (string) ( $story['author_type'] ?? 'store' );
		$media_type    = (string) ( $story['media_type'] ?? 'image' );
		$urls          = Storage::media_urls( $story );
		$file_url      = $urls['file_url'];
		$poster_url    = $urls['poster_url'];
		$file_size     = (int) ( $story['file_size'] ?? 0 );
		$duration      = (int) ( $story['duration_sec'] ?? 5 );
		$is_pinned     = ! empty( $story['is_pinned'] );
		$never_expires = ! empty( $story['never_expires'] );
		$caption       = (string) ( $story['caption'] ?? '' );
		$product_id    = (int) ( $story['product_id'] ?? 0 );
		$overlay_id    = (int) ( $story['overlay_id'] ?? 0 );
		$link_url      = (string) ( $story['link_url'] ?? '' );
		$status        = (string) ( $story['status'] ?? '' );
		$expires_at    = isset( $story['expires_at'] ) && is_string( $story['expires_at'] ) ? $story['expires_at'] : '';
		$edit_url      = add_query_arg(
			array(
				'page' => self::PAGE,
				'edit' => $id,
			),
			admin_url( 'admin.php' )
		);

		echo '<tr draggable="true" data-motored-story-row="' . esc_attr( (string) $id ) . '">';

		// Order column (drag handle + up/down buttons).
		echo '<td class="motored-cell-center"><div class="motored-table__order">';
		echo '<span class="motored-table__handle" title="' . esc_attr__( 'Drag to reorder', 'motored-core' ) . '" aria-hidden="true">&#8942;&#8942;</span>';
		echo '<button type="button" class="button button-small" data-motored-move="up" aria-label="' . esc_attr__( 'Move up', 'motored-core' ) . '">&#8593;</button>';
		echo '<button type="button" class="button button-small" data-motored-move="down" aria-label="' . esc_attr__( 'Move down', 'motored-core' ) . '">&#8595;</button>';
		echo '</div></td>';

		// Preview column.
		echo '<td class="motored-cell-center">';
		if ( '' !== $poster_url ) {
			echo '<a href="' . esc_url( $file_url ) . '" target="_blank" rel="noopener noreferrer">';
			echo '<img class="motored-table__thumb" src="' . esc_url( $poster_url ) . '" alt="" width="48" height="48" loading="lazy" />';
			echo '</a>';
		} elseif ( '' !== $file_url ) {
			echo '<a href="' . esc_url( $file_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( strtoupper( $media_type ) ) . '</a>';
		}
		echo '</td>';

		// Author column.
		echo '<td>';
		echo '<strong>' . esc_html( '' !== $author_name ? $author_name : Config::store_label() ) . '</strong><br />';
		echo '<span class="description">' . esc_html( 'customer' === $author_type ? __( 'Customer', 'motored-core' ) : __( 'Store', 'motored-core' ) ) . '</span>';
		if ( $is_pinned ) {
			echo '<br /><span class="motored-table__badge">' . esc_html__( 'Pinned', 'motored-core' ) . '</span>';
		}
		echo '</td>';

		// Media column.
		echo '<td>';
		echo esc_html( 'video' === $media_type ? __( 'Video', 'motored-core' ) : __( 'Photo', 'motored-core' ) );
		echo ' · ' . esc_html( size_format( $file_size, 1 ) ) . '<br />';
		echo '<span class="description">' . esc_html( sprintf( '%ds', $duration ) ) . '</span>';
		echo '</td>';

		// Views column: unique viewers (one count per browser), only meaningful once published.
		echo '<td class="motored-cell-center">';
		if ( StoryRepository::STATUS_PUBLISHED === (string) ( $story['status'] ?? '' ) ) {
			echo '<strong>' . esc_html( number_format_i18n( (int) ( $story['views_count'] ?? 0 ) ) ) . '</strong>';
		} else {
			echo '<span class="description">&mdash;</span>';
		}
		echo '</td>';

		// Details column.
		echo '<td>';
		if ( '' !== $caption ) {
			echo esc_html( $caption );
		} else {
			echo '<span class="description">' . esc_html__( 'No caption', 'motored-core' ) . '</span>';
		}
		if ( '' !== $link_url ) {
			echo '<br /><a class="motored-mono" href="' . esc_url( $link_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $link_url ) . '</a>';
		} elseif ( $product_id > 0 ) {
			$prod_title = get_the_title( $product_id );
			echo '<br /><span class="description">' . esc_html( __( 'Product:', 'motored-core' ) . ' ' . ( '' !== $prod_title ? $prod_title : '#' . $product_id ) ) . '</span>';
		}
		if ( $overlay_id > 0 ) {
			$ov_post = get_post( $overlay_id );
			if ( $ov_post instanceof \WP_Post && '' !== trim( (string) $ov_post->post_content ) ) {
				echo '<br /><span class="motored-table__badge">' . esc_html__( 'Visual design active', 'motored-core' ) . '</span>';
			}
		}
		echo '</td>';

		// Status & remaining time.
		echo '<td>';
		echo esc_html( $this->status_label( $status, $expires_at, $never_expires ) );
		echo '</td>';

		// Actions (visual builder prioritized; fallback quick edit only when no visual builder exists).
		echo '<td><div class="motored-actions">';
		$builder_url = (string) apply_filters( 'motored_stories_builder_url', '', $id, $overlay_id );
		if ( '' !== $builder_url ) {
			echo '<a class="button button-primary button-small" href="' . esc_url( $builder_url ) . '">' . esc_html__( 'Visual editor', 'motored-core' ) . '</a>';
		} else {
			echo '<a class="button button-small" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Quick edit', 'motored-core' ) . '</a>';
		}
		$this->render_row_action(
			$id,
			$is_pinned ? 'unpin' : 'pin',
			$is_pinned ? __( 'Unpin', 'motored-core' ) : __( 'Pin', 'motored-core' ),
			'button button-small'
		);
		if ( StoryRepository::STATUS_PUBLISHED !== $status ) {
			$approve_label = $never_expires ? __( 'Publish (permanent)', 'motored-core' ) : __( 'Approve (24h)', 'motored-core' );
			$this->render_row_action( $id, 'approve', $approve_label, 'button button-small' );
		}
		if ( StoryRepository::STATUS_PENDING === $status ) {
			$this->render_row_action( $id, 'reject', __( 'Reject', 'motored-core' ), 'button button-small' );
		}
		$this->render_row_action(
			$id,
			'delete',
			__( 'Delete', 'motored-core' ),
			'button button-link-delete button-small',
			__( 'Delete this story permanently, with its files? This cannot be undone.', 'motored-core' )
		);
		echo '</div></td>';

		echo '</tr>';
	}

	/**
	 * Renders a POST action button for a story row.
	 *
	 * @param int    $story_id Story ID.
	 * @param string $op       Operation (approve|reject|delete).
	 * @param string $label    Button label.
	 * @param string $classes  CSS classes.
	 * @param string $confirm  Optional confirmation question (asked by motored-stories-admin.js before submit).
	 */
	private function render_row_action( int $story_id, string $op, string $label, string $classes, string $confirm = '' ): void {
		$confirm_attr = '' !== $confirm ? ' data-motored-confirm="' . esc_attr( $confirm ) . '"' : '';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"' . $confirm_attr . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $confirm_attr escaped above.
		echo '<input type="hidden" name="action" value="' . esc_attr( self::MANAGE_ACTION ) . '" />';
		echo '<input type="hidden" name="story_id" value="' . esc_attr( (string) $story_id ) . '" />';
		echo '<input type="hidden" name="op" value="' . esc_attr( $op ) . '" />';
		wp_nonce_field( self::MANAGE_NONCE );
		echo '<button type="submit" class="' . esc_attr( $classes ) . '">' . esc_html( $label ) . '</button>';
		echo '</form>';
	}

	/**
	 * Human-readable status and remaining lifetime label.
	 *
	 * @param string $status        Story status.
	 * @param string $expires_at    UTC expiration datetime.
	 * @param bool   $never_expires Whether the story has no time limit.
	 */
	private function status_label( string $status, string $expires_at, bool $never_expires = false ): string {
		if ( StoryRepository::STATUS_DRAFT === $status ) {
			return __( 'Draft', 'motored-core' );
		}
		if ( StoryRepository::STATUS_PENDING === $status ) {
			return __( 'Pending approval', 'motored-core' );
		}
		if ( StoryRepository::STATUS_REJECTED === $status ) {
			return __( 'Rejected', 'motored-core' );
		}
		if ( $never_expires ) {
			return __( 'Active (no expiration)', 'motored-core' );
		}
		$exp_ts = '' !== $expires_at ? strtotime( $expires_at . ' UTC' ) : false;
		if ( false === $exp_ts || $exp_ts <= time() ) {
			return __( 'Expired (queued for deletion)', 'motored-core' );
		}
		$left = $exp_ts - time();
		$hrs  = (int) floor( $left / 3600 );
		$mins = (int) floor( ( $left % 3600 ) / 60 );
		/* translators: 1: hours remaining, 2: minutes remaining */
		return sprintf( __( 'Active (%1$dh %2$dm left)', 'motored-core' ), $hrs, $mins );
	}

	/**
	 * Prints admin notices after redirect.
	 */
	private function render_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flash query arg.
		$notice = isset( $_GET['motored_notice'] ) && is_string( $_GET['motored_notice'] ) ? sanitize_key( wp_unslash( $_GET['motored_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only flash detail.
		$detail = isset( $_GET['motored_detail'] ) && is_string( $_GET['motored_detail'] ) ? sanitize_key( wp_unslash( $_GET['motored_detail'] ) ) : '';

		if ( '' === $notice ) {
			return;
		}

		$is_error = 'error' === $notice;
		$messages = array(
			'published'      => __( 'Story published. It will expire and be deleted automatically after the configured window.', 'motored-core' ),
			'draft_saved'    => __( 'Draft saved. Edit its product link, caption or visual overlay below before publishing.', 'motored-core' ),
			'updated'        => __( 'Story changes saved.', 'motored-core' ),
			'audio_added'    => __( 'Audio clip added to your Story Audio Library. You can now pick it in UX Builder > Story Music.', 'motored-core' ),
			'audio_imported' => __( 'Freesound CC0 audio imported to your Story Audio Library.', 'motored-core' ),
			'audio_start'    => __( 'Default start second saved for this audio clip.', 'motored-core' ),
			'audio_deleted'  => __( 'Audio clip removed from library.', 'motored-core' ),
			'approved'       => __( 'Story approved and published.', 'motored-core' ),
			'rejected'       => __( 'Story rejected.', 'motored-core' ),
			'pinned'         => __( 'Story pinned to the front of the list.', 'motored-core' ),
			'unpinned'       => __( 'Story unpinned.', 'motored-core' ),
			'reordered'      => __( 'Story order saved.', 'motored-core' ),
			'deleted'        => __( 'Story, canvas and files were permanently deleted.', 'motored-core' ),
			'purged'         => sprintf(
				/* translators: %s: count of deleted stories */
				__( 'Cleanup finished: %s expired stories and their files were removed.', 'motored-core' ),
				'' !== $detail ? $detail : '0'
			),
			'error'          => $this->error_message( $detail ),
		);

		$text = $messages[ $notice ] ?? '';
		if ( '' === $text ) {
			return;
		}

		echo '<div class="notice ' . ( $is_error ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Renders the Edit Story box (supports editing drafts, pending stories, or live stories).
	 *
	 * @param array<string,mixed> $story    Story DB row.
	 * @param string              $page_url Base admin page URL.
	 */
	private function render_edit_box( array $story, string $page_url ): void {
		$id          = (int) ( $story['id'] ?? 0 );
		$author      = (string) ( $story['author_name'] ?? Config::store_label() );
		$duration    = (int) ( $story['duration_sec'] ?? Config::image_duration() );
		$caption     = (string) ( $story['caption'] ?? '' );
		$product_id  = (int) ( $story['product_id'] ?? 0 );
		$overlay_id  = (int) ( $story['overlay_id'] ?? 0 );
		$overlay_pos = StoryRepository::sanitize_pos( (string) ( $story['overlay_pos'] ?? 'bottom' ) );
		$link_url    = (string) ( $story['link_url'] ?? '' );
		$link_label  = (string) ( $story['link_label'] ?? '' );
		$status      = (string) ( $story['status'] ?? '' );
		$urls        = Storage::media_urls( $story );
		$file_url    = $urls['file_url'];
		$poster_url  = $urls['poster_url'];

		$builder_url = (string) apply_filters( 'motored_stories_builder_url', '', $id, $overlay_id );

		Ui::box_open();
		echo '<div class="motored-box__head">';
		echo '<h2 class="motored-box__title">' . esc_html( sprintf( /* translators: %d: story ID */ __( 'Edit Story #%d', 'motored-core' ), $id ) ) . '</h2>';
		echo '<div class="motored-actions">';
		if ( '' !== $builder_url ) {
			echo '<a class="button button-primary" href="' . esc_url( $builder_url ) . '">' . esc_html__( 'Edit in visual editor', 'motored-core' ) . '</a>';
		}
		if ( '' !== $file_url ) {
			echo '<a class="button" href="' . esc_url( $file_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open media', 'motored-core' ) . '</a>';
		}
		echo '<a class="button" href="' . esc_url( $page_url ) . '">' . esc_html__( 'Back to list', 'motored-core' ) . '</a>';
		echo '</div></div>';

		if ( '' !== $poster_url ) {
			echo '<p><img class="motored-table__thumb" src="' . esc_url( $poster_url ) . '" alt="" width="48" height="48" /></p>';
		}

		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::EDIT_ACTION ) . '" />';
		echo '<input type="hidden" name="story_id" value="' . esc_attr( (string) $id ) . '" />';
		wp_nonce_field( self::EDIT_NONCE );

		echo '<div class="motored-box__grid">';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Author label', 'motored-core' ),
			'motored-edit-author',
			'<input id="motored-edit-author" type="text" name="author_name" maxlength="120" value="' . esc_attr( $author ) . '" />'
		);
		echo '</div>';
		if ( 'video' !== ( $story['media_type'] ?? '' ) ) {
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Duration (seconds, for photos)', 'motored-core' ),
				'motored-edit-duration',
				'<input id="motored-edit-duration" type="number" name="duration_sec" min="2" max="60" value="' . esc_attr( (string) $duration ) . '" />'
			);
			echo '</div>';
		}
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Caption / comment (optional)', 'motored-core' ),
			'motored-edit-caption',
			'<input id="motored-edit-caption" type="text" name="caption" maxlength="240" value="' . esc_attr( $caption ) . '" />'
		);
		echo '</div>';
		echo '</div>';

		echo '<div class="motored-box__grid">';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Linked product (optional)', 'motored-core' ),
			'motored-edit-product',
			$this->product_select_html( 'motored-edit-product', $product_id )
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Link URL (optional)', 'motored-core' ),
			'motored-edit-link-url',
			'<input id="motored-edit-link-url" type="url" name="link_url" maxlength="500" value="' . esc_attr( $link_url ) . '" placeholder="https://..." />'
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Button text (optional)', 'motored-core' ),
			'motored-edit-link-label',
			'<input id="motored-edit-link-label" type="text" name="link_label" maxlength="60" value="' . esc_attr( $link_label ) . '" placeholder="' . esc_attr__( 'View product', 'motored-core' ) . '" />'
		);
		echo '</div>';
		echo '</div>';

		echo '<div class="motored-box__grid">';
		$pin_checked   = ! empty( $story['is_pinned'] ) ? ' checked="checked"' : '';
		$never_checked = ! empty( $story['never_expires'] ) ? ' checked="checked"' : '';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Highlight & expiration', 'motored-core' ),
			'motored-edit-pin',
			'<label class="motored-field__check"><input id="motored-edit-pin" type="checkbox" name="is_pinned" value="1"' . $pin_checked . ' /> ' . esc_html__( 'Pin story first (highlighted with pin badge)', 'motored-core' ) . '</label><br />'
			. '<label class="motored-field__check"><input id="motored-edit-never-expires" type="checkbox" name="never_expires" value="1"' . $never_checked . ' /> ' . esc_html__( 'No expiration (stay live until deleted manually)', 'motored-core' ) . '</label>'
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Visual overlay position', 'motored-core' ),
			'motored-edit-overlay-pos',
			$this->overlay_pos_select_html( 'motored-edit-overlay-pos', $overlay_pos ),
			__( 'Aligns builder elements at the bottom (default), center or top of the story.', 'motored-core' )
		);
		echo '</div>';
		if ( 'video' === ( $story['media_type'] ?? '' ) ) {
			$mute_checked = ! empty( $story['mute_video'] ) ? ' checked="checked"' : '';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Video audio', 'motored-core' ),
				'motored-edit-mute-video',
				'<label class="motored-field__check"><input id="motored-edit-mute-video" type="checkbox" name="mute_video" value="1"' . $mute_checked . ' /> ' . esc_html__( 'Mute original video sound (ideal when adding Story Music)', 'motored-core' ) . '</label>'
			);
			echo '</div>';
		}
		if ( 0 === (int) ( $story['attachment_id'] ?? 0 ) ) {
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Card cover image (optional)', 'motored-core' ),
				'motored-edit-poster',
				'<input id="motored-edit-poster" type="file" name="story_poster" accept="image/jpeg,image/png,image/webp" />',
				__( 'Upload a custom 9:16 portrait image to replace the card thumbnail.', 'motored-core' )
			);
			echo '</div>';
		}
		echo '</div>';

		echo '<div class="motored-actions">';
		echo '<button type="submit" name="save_mode" value="save" class="button button-primary">' . esc_html__( 'Save changes', 'motored-core' ) . '</button>';
		if ( StoryRepository::STATUS_PUBLISHED !== $status ) {
			echo '<button type="submit" name="save_mode" value="publish" class="button button-primary">' . esc_html__( 'Save & Publish', 'motored-core' ) . '</button>';
		}
		echo '</div>';
		echo '</form>';
		Ui::box_close();
	}

	/**
	 * Builds the WooCommerce product selector HTML.
	 *
	 * @param string $field_id    HTML id.
	 * @param int    $selected_id Currently selected product ID.
	 */
	private function product_select_html( string $field_id, int $selected_id ): string {
		$html  = '<select id="' . esc_attr( $field_id ) . '" name="product_id">';
		$html .= '<option value="0">' . esc_html__( '— None —', 'motored-core' ) . '</option>';
		$found = false;
		foreach ( $this->product_choices() as $pid => $title ) {
			$found = $found || $pid === $selected_id;
			$html .= '<option value="' . esc_attr( (string) $pid ) . '"' . selected( $selected_id, $pid, false ) . '>' . esc_html( $title ) . '</option>';
		}
		// Keep the linked product selectable even when it is outside the first PRODUCT_CHOICES titles.
		if ( ! $found && $selected_id > 0 ) {
			$title = get_the_title( $selected_id );
			$html .= '<option value="' . esc_attr( (string) $selected_id ) . '" selected="selected">' . esc_html( '' !== $title ? $title : '#' . $selected_id ) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Published products for the link selector (ID => title), one query per request.
	 *
	 * @return array<int,string>
	 */
	private function product_choices(): array {
		if ( null !== $this->products ) {
			return $this->products;
		}
		$posts          = get_posts(
			array(
				'post_type'              => 'product',
				'post_status'            => 'publish',
				'posts_per_page'         => self::PRODUCT_CHOICES,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$this->products = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof \WP_Post ) {
				$this->products[ (int) $post->ID ] = $post->post_title;
			}
		}
		return $this->products;
	}

	/**
	 * Builds the vertical alignment selector (`bottom` | `center` | `top`) for builder overlays.
	 *
	 * @param string $field_id HTML id.
	 * @param string $selected Selected position.
	 */
	private function overlay_pos_select_html( string $field_id, string $selected ): string {
		$selected = StoryRepository::sanitize_pos( $selected );
		$choices  = array(
			'bottom' => __( 'Bottom (default)', 'motored-core' ),
			'center' => __( 'Center', 'motored-core' ),
			'top'    => __( 'Top', 'motored-core' ),
		);
		$html     = '<select id="' . esc_attr( $field_id ) . '" name="overlay_pos">';
		foreach ( $choices as $val => $label ) {
			$html .= '<option value="' . esc_attr( $val ) . '"' . selected( $selected, $val, false ) . '>' . esc_html( $label ) . '</option>';
		}
		$html .= '</select>';
		return $html;
	}

	/**
	 * Handles uploading a local audio clip into the native Media Library.
	 */
	public function handle_audio_upload(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::AUDIO_NONCE );

		$title  = isset( $_POST['audio_title'] ) && is_string( $_POST['audio_title'] ) ? sanitize_text_field( wp_unslash( $_POST['audio_title'] ) ) : '';
		$artist = isset( $_POST['audio_artist'] ) && is_string( $_POST['audio_artist'] ) ? sanitize_text_field( wp_unslash( $_POST['audio_artist'] ) ) : '';
		$res    = AudioLibrary::upload_from_post( 'audio_file', $title, $artist );

		$this->redirect_audio_notice( $res['ok'] ? 'audio_added' : 'error', $res['ok'] ? 'ok' : $res['error'] );
	}

	/**
	 * Handles importing a Freesound CC0 preview MP3 into the native Media Library.
	 */
	public function handle_freesound_import(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::AUDIO_NONCE );

		$url    = isset( $_POST['preview_url'] ) && is_string( $_POST['preview_url'] ) ? esc_url_raw( wp_unslash( $_POST['preview_url'] ) ) : '';
		$title  = isset( $_POST['audio_title'] ) && is_string( $_POST['audio_title'] ) ? sanitize_text_field( wp_unslash( $_POST['audio_title'] ) ) : '';
		$artist = isset( $_POST['audio_artist'] ) && is_string( $_POST['audio_artist'] ) ? sanitize_text_field( wp_unslash( $_POST['audio_artist'] ) ) : '';

		$res = FreesoundClient::import_preview( $url, $title, $artist );
		$this->redirect_audio_notice( $res['ok'] ? 'audio_imported' : 'error', $res['ok'] ? 'ok' : $res['error'] );
	}

	/**
	 * Handles saving the default start second for an audio clip.
	 */
	public function handle_audio_start(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::AUDIO_NONCE );

		$id    = isset( $_POST['audio_id'] ) && is_numeric( $_POST['audio_id'] ) ? absint( $_POST['audio_id'] ) : 0;
		$start = isset( $_POST['audio_start'] ) && is_numeric( $_POST['audio_start'] ) ? max( 0, (int) $_POST['audio_start'] ) : 0;
		$ok    = AudioLibrary::set_start( $id, $start );
		$this->redirect_audio_notice( $ok ? 'audio_start' : 'error', $ok ? 'ok' : 'action_failed' );
	}

	/**
	 * Handles deleting a reusable audio clip from the Media Library.
	 */
	public function handle_audio_delete(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You do not have permission to manage stories.', 'motored-core' ), 403 );
		}
		check_admin_referer( self::AUDIO_NONCE );

		$id = isset( $_POST['audio_id'] ) && is_numeric( $_POST['audio_id'] ) ? absint( $_POST['audio_id'] ) : 0;
		$ok = AudioLibrary::delete_track( $id );
		$this->redirect_audio_notice( $ok ? 'audio_deleted' : 'error', $ok ? 'ok' : 'action_failed' );
	}

	/**
	 * Renders the Story Audio Library + Freesound CC0 search tab.
	 *
	 * @param string $page_url     Base admin page URL.
	 * @param string $settings_url Settings URL.
	 */
	private function render_audio_library_view( string $page_url, string $settings_url ): void {
		$tracks  = AudioLibrary::list_tracks();
		$api_key = Config::freesound_api_key();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only Freesound search query.
		$fs_q = isset( $_GET['fs_q'] ) && is_string( $_GET['fs_q'] ) ? sanitize_text_field( wp_unslash( $_GET['fs_q'] ) ) : '';

		// Upload local audio box.
		Ui::box_open();
		echo '<h2 class="motored-box__title">' . esc_html__( 'Upload sound or short music clip', 'motored-core' ) . '</h2>';
		echo '<p class="motored-box__intro">' . esc_html__( 'Clips are stored in the native WordPress Media Library and reused across stories (they are not deleted after 24h). Playback stops automatically when the story ends.', 'motored-core' ) . '</p>';
		echo '<form method="post" enctype="multipart/form-data" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::AUDIO_UP_ACTION ) . '" />';
		wp_nonce_field( self::AUDIO_NONCE );
		echo '<div class="motored-box__grid">';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Audio file (MP3, M4A, OGG, WAV — max 5 MB)', 'motored-core' ),
			'motored-audio-file',
			'<input id="motored-audio-file" type="file" name="audio_file" accept="audio/mpeg,audio/mp4,audio/ogg,audio/wav,audio/webm" required />'
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Title', 'motored-core' ),
			'motored-audio-title',
			'<input id="motored-audio-title" type="text" name="audio_title" maxlength="80" placeholder="' . esc_attr__( 'e.g. Enduro 4T Engine', 'motored-core' ) . '" />'
		);
		echo '</div>';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Artist / Style (optional)', 'motored-core' ),
			'motored-audio-artist',
			'<input id="motored-audio-artist" type="text" name="audio_artist" maxlength="80" placeholder="' . esc_attr__( 'e.g. Motored Sound', 'motored-core' ) . '" />'
		);
		echo '</div>';
		echo '</div>';
		echo '<div class="motored-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Add to library', 'motored-core' ) . '</button></div>';
		echo '</form>';
		Ui::box_close();

		// Freesound CC0 search box.
		Ui::box_open();
		echo '<h2 class="motored-box__title">' . esc_html__( 'Search Freesound (CC0 public domain)', 'motored-core' ) . '</h2>';
		if ( '' === $api_key ) {
			echo '<p>' . esc_html__( 'Configure your free Freesound API key in WooCommerce > Settings > Motored > Stories to search and import CC0 motorcycle & adventure sounds directly here.', 'motored-core' ) . ' ';
			echo '<a href="' . esc_url( $settings_url ) . '">' . esc_html__( 'Open settings', 'motored-core' ) . '</a></p>';
		} else {
			echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
			echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
			echo '<input type="hidden" name="view" value="audio" />';
			echo '<div class="motored-box__grid">';
			echo '<div class="motored-box__cell">';
			Ui::field(
				__( 'Search CC0 sounds (1-30s)', 'motored-core' ),
				'motored-fs-query',
				'<input id="motored-fs-query" type="text" name="fs_q" value="' . esc_attr( $fs_q ) . '" placeholder="' . esc_attr__( 'e.g. motorcycle engine, dirt bike, revving, rock loop', 'motored-core' ) . '" />'
			);
			echo '</div>';
			echo '</div>';
			echo '<div class="motored-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Search Freesound', 'motored-core' ) . '</button></div>';
			echo '</form>';

			if ( '' !== $fs_q ) {
				$search = FreesoundClient::search( $fs_q, $api_key, 12 );
				if ( ! $search['ok'] ) {
					echo '<p class="description">' . esc_html__( 'Freesound search failed. Check your API key in Settings.', 'motored-core' ) . '</p>';
				} elseif ( array() === $search['items'] ) {
					echo '<p>' . esc_html__( 'No CC0 sounds found for that query.', 'motored-core' ) . '</p>';
				} else {
					Ui::table_open();
					Ui::table_head(
						array(
							__( 'Sound', 'motored-core' ) => 'grow',
							__( 'Duration', 'motored-core' ) => 'xs',
							__( 'Preview', 'motored-core' ) => 'lg',
							__( 'Actions', 'motored-core' ) => 'md',
						)
					);
					echo '<tbody>';
					foreach ( $search['items'] as $item ) {
						echo '<tr>';
						echo '<td><strong>' . esc_html( $item['name'] ) . '</strong><br /><span class="description">' . esc_html( $item['username'] ) . ' · CC0</span></td>';
						echo '<td>' . esc_html( sprintf( '%ss', (string) $item['duration'] ) ) . '</td>';
						echo '<td><audio controls preload="none" src="' . esc_url( $item['preview_url'] ) . '"></audio></td>';
						echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
						echo '<input type="hidden" name="action" value="' . esc_attr( self::AUDIO_FS_ACTION ) . '" />';
						echo '<input type="hidden" name="preview_url" value="' . esc_attr( $item['preview_url'] ) . '" />';
						echo '<input type="hidden" name="audio_title" value="' . esc_attr( $item['name'] ) . '" />';
						echo '<input type="hidden" name="audio_artist" value="' . esc_attr( $item['username'] . ' (CC0)' ) . '" />';
						wp_nonce_field( self::AUDIO_NONCE );
						echo '<button type="submit" class="button button-primary button-small">' . esc_html__( 'Import to library', 'motored-core' ) . '</button>';
						echo '</form></td>';
						echo '</tr>';
					}
					echo '</tbody>';
					Ui::table_close();
				}
			}
		}
		Ui::box_close();

		// Saved library list.
		Ui::box_open();
		echo '<h2 class="motored-box__title">' . esc_html__( 'Your Story Audio Library', 'motored-core' ) . '</h2>';
		if ( array() === $tracks ) {
			echo '<p>' . esc_html__( 'No audio clips in your library yet. Upload an MP3 above or import one from Freesound.', 'motored-core' ) . '</p>';
		} else {
			Ui::table_open( false, true );
			Ui::table_head(
				array(
					__( 'Title', 'motored-core' )       => 'md',
					__( 'Start point', 'motored-core' ) => 'grow',
					__( 'Actions', 'motored-core' )     => 'sm',
				)
			);
			echo '<tbody>';
			foreach ( $tracks as $track ) {
				$start_sec = (int) $track['start'];
				echo '<tr>';
				echo '<td><strong>' . esc_html( $track['title'] ) . '</strong>';
				if ( '' !== $track['artist'] ) {
					echo '<br /><span class="description">' . esc_html( $track['artist'] ) . '</span>';
				}
				echo '</td>';
				echo '<td><div class="motored-field" data-motored-audio-trimmer>';
				echo '<audio controls preload="metadata" src="' . esc_url( $track['url'] ) . '" data-motored-trim-audio></audio>';
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="motored-actions">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::AUDIO_START_ACTION ) . '" />';
				echo '<input type="hidden" name="audio_id" value="' . esc_attr( (string) $track['id'] ) . '" />';
				wp_nonce_field( self::AUDIO_NONCE );
				echo '<input type="range" name="audio_start" min="0" max="180" step="1" value="' . esc_attr( (string) $start_sec ) . '" data-motored-trim-range />';
				echo '<strong data-motored-trim-readout>' . esc_html( gmdate( 'i:s', $start_sec ) ) . '</strong>';
				echo '<button type="button" class="button button-small" data-motored-trim-test>' . esc_html__( 'Test 5s', 'motored-core' ) . '</button>';
				echo '<button type="submit" class="button button-primary button-small">' . esc_html__( 'Save start', 'motored-core' ) . '</button>';
				echo '</form>';
				echo '</div></td>';
				echo '<td><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" data-motored-confirm="' . esc_attr__( 'Delete this audio clip from the Media Library? Stories that use it will play without music.', 'motored-core' ) . '">';
				echo '<input type="hidden" name="action" value="' . esc_attr( self::AUDIO_DEL_ACTION ) . '" />';
				echo '<input type="hidden" name="audio_id" value="' . esc_attr( (string) $track['id'] ) . '" />';
				wp_nonce_field( self::AUDIO_NONCE );
				echo '<button type="submit" class="button button-link-delete button-small">' . esc_html__( 'Delete', 'motored-core' ) . '</button>';
				echo '</form></td>';
				echo '</tr>';
			}
			echo '</tbody>';
			Ui::table_close();
		}
		Ui::box_close();
	}

	/**
	 * Redirects back to the Audio Library tab with a notice.
	 *
	 * @param string $notice Notice key.
	 * @param string $detail Detail code.
	 */
	private function redirect_audio_notice( string $notice, string $detail ): never {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'           => self::PAGE,
					'view'           => 'audio',
					'motored_notice' => $notice,
					'motored_detail' => $detail,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Maps an internal error code to a user-friendly admin message.
	 *
	 * @param string $code Error code.
	 */
	private function error_message( string $code ): string {
		$too_big = __( 'The file exceeds the upload limit of this server.', 'motored-core' );
		$map     = array(
			'image_too_large'                      => __( 'The image exceeds the maximum allowed size.', 'motored-core' ),
			'video_too_large'                      => __( 'The video exceeds the maximum allowed size.', 'motored-core' ),
			'unsupported_format'                   => __( 'Unsupported file format. Use JPG, PNG, WebP, MP4, WebM or MOV.', 'motored-core' ),
			'missing_file'                         => __( 'Please select an image or video file.', 'motored-core' ),
			'upload_error_' . UPLOAD_ERR_INI_SIZE  => $too_big,
			'upload_error_' . UPLOAD_ERR_FORM_SIZE => $too_big,
			'upload_dir_unavailable'               => __( 'The uploads folder is not available. Check its permissions.', 'motored-core' ),
			'mkdir_failed'                         => __( 'The uploads folder is not available. Check its permissions.', 'motored-core' ),
			'move_failed'                          => __( 'The file could not be saved on the server. Check the uploads folder permissions.', 'motored-core' ),
			'db_insert_failed'                     => __( 'The story could not be saved in the database. Try again.', 'motored-core' ),
			'invalid_story'                        => __( 'That story no longer exists (it may have expired).', 'motored-core' ),
			'action_failed'                        => __( 'The action could not be completed. Try again.', 'motored-core' ),
			'audio_too_large'                      => __( 'The audio clip exceeds 5 MB.', 'motored-core' ),
			'unsupported_audio'                    => __( 'Unsupported audio format. Use MP3, M4A, OGG or WAV.', 'motored-core' ),
			'invalid_url'                          => __( 'Only Freesound preview links can be imported.', 'motored-core' ),
			'download_failed'                      => __( 'The sound could not be downloaded from Freesound. Try again.', 'motored-core' ),
			'upload_failed'                        => __( 'The audio clip could not be added to the Media Library.', 'motored-core' ),
			'sideload_failed'                      => __( 'The audio clip could not be added to the Media Library.', 'motored-core' ),
		);
		return $map[ $code ] ?? __( 'Could not process the story. Check file type and size limits.', 'motored-core' );
	}

	/**
	 * Redirects back to the Stories admin page with a notice.
	 *
	 * @param string $notice Notice key.
	 * @param string $detail Optional detail code.
	 */
	private function redirect_with_notice( string $notice, string $detail ): never {
		$url = add_query_arg(
			array(
				'page'           => self::PAGE,
				'motored_notice' => $notice,
				'motored_detail' => $detail,
			),
			admin_url( 'admin.php' )
		);
		wp_safe_redirect( $url );
		exit;
	}
}
