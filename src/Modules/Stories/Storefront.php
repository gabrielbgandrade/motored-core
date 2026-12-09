<?php
/**
 * Storefront rendering and lazy asset loading for Stories.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Stories;

use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the Instagram-style horizontal strip, the draggable floating button,
 * the fullscreen native <dialog> viewer, and the moderated customer upload dialog.
 * Zero queries and zero assets when disabled, on checkout, or when nothing is active.
 */
final class Storefront {

	public const STYLE_HANDLE  = 'motored-stories';
	public const SCRIPT_HANDLE = 'motored-stories';

	/**
	 * Whether any stories UI was printed on this request (so dialogs print once).
	 *
	 * @var bool
	 */
	private bool $rendered = false;

	/**
	 * Whether the floating button was printed (shortcode `layout="fab"` and the footer must not both print it).
	 *
	 * @var bool
	 */
	private bool $fab_printed = false;

	/**
	 * Memoized active stories for this request.
	 *
	 * @var list<array<string,mixed>>|null
	 */
	private ?array $stories = null;

	/**
	 * Registers frontend hooks.
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'motored_stories_bar', array( $this, 'render_bar_hook' ) );
		add_action( 'wp_footer', array( $this, 'render_fab' ), 18 );
		add_action( 'wp_footer', array( $this, 'render_dialogs' ), 25 );
		add_shortcode( 'motored_stories', array( $this, 'shortcode' ) );
		add_shortcode( 'motored_story_music', array( $this, 'music_shortcode' ) );
	}

	/**
	 * Enqueues storefront CSS and deferred vanilla JS only when stories will actually render.
	 */
	public function enqueue(): void {
		if ( ! $this->should_render_auto() ) {
			return;
		}
		$this->enqueue_assets();
	}

	/**
	 * Action callback for `do_action( 'motored_stories_bar' )` (placed by the theme above header / below top bar).
	 */
	public function render_bar_hook(): void {
		if ( ! Config::show_bar() || ! $this->can_render_on_page() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside render_strip().
		echo $this->render_strip( 'bar', '', false );
	}

	/**
	 * Shortcode `[motored_stories layout="strip|fab" title="" labels="no|yes"]`.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		if ( ! Config::enabled() || $this->is_excluded_page() ) {
			return '';
		}
		$atts        = is_array( $atts ) ? $atts : array();
		$layout      = isset( $atts['layout'] ) && is_string( $atts['layout'] ) ? sanitize_key( $atts['layout'] ) : 'strip';
		$title       = isset( $atts['title'] ) && is_string( $atts['title'] ) ? sanitize_text_field( $atts['title'] ) : '';
		$labels_attr = isset( $atts['labels'] ) && is_string( $atts['labels'] ) ? sanitize_key( $atts['labels'] ) : 'no';
		$show_labels = 'yes' === $labels_attr;
		if ( 'fab' === $layout ) {
			ob_start();
			$this->render_fab_markup();
			return (string) ob_get_clean();
		}
		return $this->render_strip( 'shortcode', $title, $show_labels );
	}

	/**
	 * Shortcode `[motored_story_music audio_id="" title="" artist="" start="0" style="dark|light"]` (contract 1.26).
	 * Renders an Instagram-style music/sound sticker inside a story overlay and attaches synced audio playback.
	 *
	 * @param array<string,mixed>|string $atts Shortcode attributes.
	 */
	public function music_shortcode( $atts = array() ): string {
		$atts     = is_array( $atts ) ? $atts : array();
		$audio_id = isset( $atts['audio_id'] ) && is_numeric( $atts['audio_id'] ) ? absint( $atts['audio_id'] ) : 0;
		$track    = $audio_id > 0 ? AudioLibrary::get_track( $audio_id ) : null;
		if ( null === $track ) {
			return '';
		}

		$this->enqueue_assets();

		$title  = isset( $atts['title'] ) && is_string( $atts['title'] ) && '' !== trim( $atts['title'] ) ? sanitize_text_field( $atts['title'] ) : $track['title'];
		$artist = isset( $atts['artist'] ) && is_string( $atts['artist'] ) && '' !== trim( $atts['artist'] ) ? sanitize_text_field( $atts['artist'] ) : $track['artist'];
		$start  = isset( $atts['start'] ) && '' !== (string) $atts['start'] && is_numeric( $atts['start'] ) && (int) $atts['start'] > 0
			? max( 0, (int) $atts['start'] )
			: (int) ( $track['start'] ?? 0 );
		$style  = isset( $atts['style'] ) && 'light' === $atts['style'] ? 'light' : 'dark';

		$out  = '<div class="motored-story-music motored-story-music--' . esc_attr( $style ) . '" data-motored-story-audio-src="' . esc_url( $track['url'] ) . '" data-motored-story-audio-start="' . esc_attr( (string) $start ) . '">';
		$out .= '<span class="motored-story-music__bars" aria-hidden="true"><i></i><i></i><i></i></span>';
		$out .= '<span class="motored-story-music__meta">';
		$out .= '<span class="motored-story-music__title">' . esc_html( $title ) . '</span>';
		if ( '' !== $artist ) {
			$out .= '<span class="motored-story-music__artist">' . esc_html( $artist ) . '</span>';
		}
		$out .= '</span></div>';
		return $out;
	}

	/**
	 * Renders the draggable floating button in wp_footer when configured.
	 */
	public function render_fab(): void {
		if ( ! Config::show_floating() || ! $this->can_render_on_page() ) {
			return;
		}
		$this->render_fab_markup();
	}

	/**
	 * Renders the fullscreen viewer dialog, optional upload dialog, and JSON payload once per page.
	 */
	public function render_dialogs(): void {
		if ( ! $this->rendered ) {
			return;
		}

		$stories       = $this->active_stories();
		$allow_upload  = Config::on( 'allow_customer_upload' );
		$is_logged_in  = is_user_logged_in();
		$payload_items = array();

		// Prime linked product and overlay posts in one query to avoid N+1 lookups on storefront pages.
		if ( function_exists( '_prime_post_caches' ) && array() !== $stories ) {
			$prime_ids = array();
			foreach ( $stories as $row ) {
				$pid = (int) ( $row['product_id'] ?? 0 );
				$oid = (int) ( $row['overlay_id'] ?? 0 );
				if ( $pid > 0 ) {
					$prime_ids[] = $pid;
				}
				if ( $oid > 0 ) {
					$prime_ids[] = $oid;
				}
			}
			$prime_ids = array_values( array_unique( $prime_ids ) );
			if ( array() !== $prime_ids ) {
				_prime_post_caches( $prime_ids, false, false );
			}
		}

		foreach ( $stories as $row ) {
			$urls     = Storage::media_urls( $row );
			$file_url = $urls['file_url'];
			if ( '' === $file_url ) {
				continue;
			}
			$poster_url = $urls['poster_url'];
			$pub_at     = isset( $row['published_at'] ) && is_string( $row['published_at'] ) ? strtotime( $row['published_at'] . ' UTC' ) : false;
			$exp_at     = isset( $row['expires_at'] ) && is_string( $row['expires_at'] ) ? strtotime( $row['expires_at'] . ' UTC' ) : false;
			$product_id = (int) ( $row['product_id'] ?? 0 );
			$overlay_id = (int) ( $row['overlay_id'] ?? 0 );
			$link_url   = (string) ( $row['link_url'] ?? '' );
			$link_label = (string) ( $row['link_label'] ?? '' );
			if ( '' === $link_url && $product_id > 0 && function_exists( 'get_permalink' ) ) {
				$prod_url = get_permalink( $product_id );
				if ( is_string( $prod_url ) ) {
					$link_url = $prod_url;
				}
				if ( '' === $link_label ) {
					$link_label = __( 'View product', 'motored-core' );
				}
			}
			$overlay_html = $overlay_id > 0 ? self::overlay_html( $overlay_id, $row ) : '';

			$payload_items[] = array(
				'id'          => (int) ( $row['id'] ?? 0 ),
				'author'      => (string) ( $row['author_name'] ?? Config::store_label() ),
				'authorType'  => (string) ( $row['author_type'] ?? 'store' ),
				'mediaType'   => (string) ( $row['media_type'] ?? 'image' ),
				'src'         => $file_url,
				'poster'      => $poster_url,
				'duration'    => (int) ( $row['duration_sec'] ?? Config::image_duration() ),
				'muteVideo'   => ! empty( $row['mute_video'] ),
				'pinned'      => ! empty( $row['is_pinned'] ),
				'permanent'   => ! empty( $row['never_expires'] ),
				'caption'     => (string) ( $row['caption'] ?? '' ),
				'productId'   => $product_id,
				'linkCustom'  => '' !== (string) ( $row['link_url'] ?? '' ),
				'linkUrl'     => $link_url,
				'linkLabel'   => $link_label,
				'overlayHtml' => $overlay_html,
				'overlayPos'  => StoryRepository::sanitize_pos( (string) ( $row['overlay_pos'] ?? 'bottom' ) ),
				// Unix seconds: the script hides timed stories that expired while a full-page cache kept serving this HTML
				// and computes the relative time on the visitor's clock (0 = permanent / no expiration).
				'published'   => false !== $pub_at ? $pub_at : 0,
				'expires'     => ! empty( $row['never_expires'] ) ? 0 : ( false !== $exp_at ? $exp_at : 0 ),
			);
		}

		// The browser must refuse what PHP would drop anyway (upload_max_filesize / post_max_size).
		$server_max = function_exists( 'wp_max_upload_size' ) ? (int) wp_max_upload_size() : 0;
		$cap        = static fn( int $bytes ): int => $server_max > 0 ? min( $bytes, $server_max ) : $bytes;
		$has_ajax   = class_exists( \WC_AJAX::class );

		$config = array(
			'stories'          => $payload_items,
			'maxVideoDuration' => Config::max_video_duration(),
			'maxVideoBytes'    => $cap( Config::max_video_bytes() ),
			'maxImageBytes'    => $cap( Config::max_image_bytes() ),
			'viewsUrl'         => $has_ajax && array() !== $payload_items ? \WC_AJAX::get_endpoint( ViewTracker::AJAX_ACTION ) : '',
			'canUpload'        => $allow_upload && $is_logged_in,
			'uploadUrl'        => $allow_upload && $is_logged_in && $has_ajax
				? \WC_AJAX::get_endpoint( CustomerUpload::AJAX_ACTION )
				: '',
			'uploadNonce'      => $allow_upload && $is_logged_in ? wp_create_nonce( CustomerUpload::NONCE_ACTION ) : '',
			'i18n'             => array(
				'defaultCta' => __( 'View more', 'motored-core' ),
				'uploading'  => __( 'Uploading your story...', 'motored-core' ),
				/* translators: %d: upload progress percentage */
				'uploadPct'  => __( 'Uploading your story... %d%%', 'motored-core' ),
				'error'      => __( 'Could not upload your story. Please try again.', 'motored-core' ),
				'tooLarge'   => __( 'The selected file exceeds the maximum allowed size.', 'motored-core' ),
				'mute'       => __( 'Mute', 'motored-core' ),
				'unmute'     => __( 'Unmute', 'motored-core' ),
				'pause'      => __( 'Pause', 'motored-core' ),
				'play'       => __( 'Play', 'motored-core' ),
				'justNow'    => __( 'Just now', 'motored-core' ),
				/* translators: %d: minutes ago */
				'minAgo'     => __( '%d min ago', 'motored-core' ),
				/* translators: %d: hours ago */
				'hAgo'       => __( '%d h ago', 'motored-core' ),
			),
		);

		echo '<script type="application/json" id="motored-stories-data">' . wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP ) . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode escapes script-breaking characters.

		// Fullscreen Instagram-style viewer dialog.
		echo '<dialog id="motored-stories-viewer" class="motored-stories-viewer" aria-label="' . esc_attr__( 'Stories viewer', 'motored-core' ) . '">';
		echo '<div class="motored-stories-viewer__stage" data-motored-stories-stage>';
		echo '<div class="motored-stories-viewer__progress" data-motored-stories-progress></div>';
		echo '<div class="motored-stories-viewer__header">';
		echo '<div class="motored-stories-viewer__author">';
		echo '<img class="motored-stories-viewer__avatar" src="" alt="" width="34" height="34" data-motored-stories-avatar hidden />';
		echo '<span class="motored-stories-viewer__author-meta">';
		echo '<span class="motored-stories-viewer__author-row">';
		echo '<strong class="motored-stories-viewer__name" data-motored-stories-name></strong>';
		echo '<span class="motored-stories-viewer__pin" data-motored-stories-pin hidden>';
		echo '<svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16 12V4h1V2H7v2h1v8l-2 2v2h5.2v6h1.6v-6H18v-2l-2-2z"/></svg>';
		echo esc_html__( 'Pinned', 'motored-core' );
		echo '</span>';
		echo '</span>';
		echo '<span class="motored-stories-viewer__time" data-motored-stories-time></span>';
		echo '</span>';
		echo '</div>';
		echo '<div class="motored-stories-viewer__controls">';
		echo '<button type="button" class="motored-stories-viewer__btn" data-motored-stories-mute aria-label="' . esc_attr__( 'Mute', 'motored-core' ) . '" hidden>';
		echo '<svg class="motored-stories-viewer__icon" data-motored-icon="sound-on" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><path d="M15.54 8.46a5 5 0 0 1 0 7.07"/><path d="M19.07 4.93a10 10 0 0 1 0 14.14"/></svg>';
		echo '<svg class="motored-stories-viewer__icon" data-motored-icon="sound-off" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" hidden><polygon points="11 5 6 9 2 9 2 15 6 15 11 19 11 5"/><line x1="23" y1="9" x2="17" y2="15"/><line x1="17" y1="9" x2="23" y2="15"/></svg>';
		echo '</button>';
		echo '<button type="button" class="motored-stories-viewer__btn" data-motored-stories-pause aria-label="' . esc_attr__( 'Pause', 'motored-core' ) . '">';
		echo '<svg class="motored-stories-viewer__icon" data-motored-icon="pause" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><rect x="6" y="4" width="4" height="16" rx="1"/><rect x="14" y="4" width="4" height="16" rx="1"/></svg>';
		echo '<svg class="motored-stories-viewer__icon" data-motored-icon="play" width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" hidden><polygon points="7 4 20 12 7 20 7 4"/></svg>';
		echo '</button>';
		if ( $allow_upload && $is_logged_in ) {
			echo '<button type="button" class="motored-stories-viewer__btn" data-motored-stories-upload-open aria-label="' . esc_attr__( 'Add your story', 'motored-core' ) . '">';
			echo '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>';
			echo '</button>';
		}
		echo '<button type="button" class="motored-stories-viewer__btn motored-stories-viewer__close" data-motored-stories-close aria-label="' . esc_attr__( 'Close', 'motored-core' ) . '">';
		echo '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
		echo '</button>';
		echo '</div></div>';
		echo '<div class="motored-stories-viewer__media" data-motored-stories-media></div>';
		echo '<div class="motored-stories-viewer__overlay" data-motored-stories-overlay hidden></div>';
		echo '<button type="button" class="motored-stories-viewer__nav motored-stories-viewer__nav--prev" data-motored-stories-prev aria-label="' . esc_attr__( 'Previous story', 'motored-core' ) . '"></button>';
		echo '<button type="button" class="motored-stories-viewer__pause-zone" data-motored-stories-pause-zone aria-label="' . esc_attr__( 'Pause or play story', 'motored-core' ) . '"></button>';
		echo '<button type="button" class="motored-stories-viewer__nav motored-stories-viewer__nav--next" data-motored-stories-next aria-label="' . esc_attr__( 'Next story', 'motored-core' ) . '"></button>';
		echo '<span class="motored-stories-viewer__paused-pill" data-motored-stories-paused-pill hidden aria-hidden="true"><svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><polygon points="8 5 19 12 8 19 8 5"/></svg></span>';
		echo '<div class="motored-stories-viewer__footer" data-motored-stories-footer hidden>';
		echo '<p class="motored-stories-viewer__caption" data-motored-stories-caption hidden></p>';
		echo '<a class="motored-stories-viewer__cta" href="#" data-motored-stories-cta hidden></a>';
		echo '</div>';
		echo '</div></dialog>';

		// Logged-in customer upload dialog.
		if ( $allow_upload && $is_logged_in ) {
			echo '<dialog id="motored-stories-upload" class="motored-stories-upload" aria-labelledby="motored-stories-upload-title">';
			echo '<form method="dialog" class="motored-stories-upload__dismiss"><button type="submit" class="motored-stories-upload__x" aria-label="' . esc_attr__( 'Close', 'motored-core' ) . '">';
			echo '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>';
			echo '</button></form>';
			echo '<h2 id="motored-stories-upload-title" class="motored-stories-upload__title">' . esc_html__( 'Share your story', 'motored-core' ) . '</h2>';
			$ttl = Config::ttl_hours();
			echo '<p class="motored-stories-upload__lead">' . esc_html(
				sprintf(
					/* translators: %d: hours a story stays live */
					_n( 'Your story will be reviewed before appearing on the store. Once approved, it stays live for %d hour.', 'Your story will be reviewed before appearing on the store. Once approved, it stays live for %d hours.', $ttl, 'motored-core' ),
					$ttl
				)
			) . '</p>';
			echo '<form class="motored-stories-upload__form" data-motored-stories-upload-form>';
			echo '<label class="motored-stories-upload__picker">';
			echo '<input type="file" name="story_media" accept="image/jpeg,image/png,image/webp,video/mp4,video/webm,video/quicktime" required data-motored-stories-upload-input />';
			echo '<span class="motored-stories-upload__picker-label">' . esc_html__( 'Choose a photo or short video', 'motored-core' ) . '</span>';
			echo '</label>';
			echo '<div class="motored-stories-upload__preview" data-motored-stories-upload-preview hidden></div>';
			echo '<label class="motored-stories-upload__field">';
			echo '<span class="motored-stories-upload__field-label">' . esc_html__( 'Caption (optional)', 'motored-core' ) . '</span>';
			echo '<input type="text" name="caption" maxlength="240" placeholder="' . esc_attr__( 'Tell us about your bike or tires...', 'motored-core' ) . '" />';
			echo '</label>';
			echo '<p class="motored-stories-upload__status" data-motored-stories-upload-status hidden></p>';
			echo '<button type="submit" class="motored-stories-upload__submit" data-motored-stories-upload-submit>' . esc_html__( 'Submit for approval', 'motored-core' ) . '</button>';
			echo '</form>';
			echo '</dialog>';
		}
	}

	/**
	 * Renders the Instagram-style horizontal stories strip.
	 *
	 * @param string $context     Layout context (`bar` or `shortcode`).
	 * @param string $title       Optional heading above the strip.
	 * @param bool   $show_labels Whether to display author labels under each bubble.
	 */
	private function render_strip( string $context, string $title = '', bool $show_labels = false ): string {
		$stories      = $this->active_stories();
		$allow_upload = Config::on( 'allow_customer_upload' );
		if ( array() === $stories && ! $allow_upload ) {
			return '';
		}

		$this->enqueue_assets();
		$this->rendered = true;

		$classes = 'motored-stories-strip motored-stories-strip--' . $context . ( $show_labels ? '' : ' motored-stories-strip--no-labels' );
		$out     = '<section class="' . esc_attr( $classes ) . '" aria-label="' . esc_attr__( 'Stories', 'motored-core' ) . '" data-motored-stories-strip>';
		if ( '' !== $title ) {
			$out .= '<p class="motored-stories-strip__title">' . esc_html( $title ) . '</p>';
		}
		$out .= '<div class="motored-stories-strip__track">';

		// First circle: "Your story" (+) when customer uploads are enabled.
		if ( $allow_upload ) {
			$out .= $this->render_add_story_item( $show_labels );
		}

		foreach ( $stories as $index => $row ) {
			$id         = (int) ( $row['id'] ?? 0 );
			$author     = (string) ( $row['author_name'] ?? Config::store_label() );
			$is_pinned  = ! empty( $row['is_pinned'] );
			$urls       = Storage::media_urls( $row );
			$poster_url = $urls['poster_url'];
			$loading    = $index < 6 ? 'eager' : 'lazy';
			$item_cls   = 'motored-stories-strip__item is-unseen' . ( $is_pinned ? ' is-pinned' : '' );
			$aria_label = $is_pinned
				? sprintf( '%s · %s', $author, __( 'Pinned', 'motored-core' ) )
				: $author;

			$out .= '<button type="button" class="' . esc_attr( $item_cls ) . '" data-motored-story-open="' . esc_attr( (string) $index ) . '" data-motored-story-id="' . esc_attr( (string) $id ) . '" aria-label="' . esc_attr( $aria_label ) . '">';
			$out .= '<span class="motored-stories-strip__ring">';
			$out .= '<span class="motored-stories-strip__avatar-wrap">';
			if ( '' !== $poster_url ) {
				$out .= '<img class="motored-stories-strip__avatar" src="' . esc_url( $poster_url ) . '" alt="' . esc_attr( $author ) . '" width="72" height="72" loading="' . esc_attr( $loading ) . '" decoding="async" />';
			} else {
				$out .= '<span class="motored-stories-strip__placeholder" aria-hidden="true">';
				$out .= '<svg width="24" height="24" viewBox="0 0 24 24" fill="currentColor"><polygon points="8 5 19 12 8 19 8 5"/></svg>';
				$out .= '</span>';
			}
			$out .= '</span>';
			if ( $is_pinned ) {
				$out .= '<span class="motored-stories-strip__pin" aria-hidden="true"><svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M16 12V4h1V2H7v2h1v8l-2 2v2h5.2v6h1.6v-6H18v-2l-2-2z"/></svg></span>';
			}
			$out .= '</span>';
			if ( $show_labels ) {
				$out .= '<span class="motored-stories-strip__name">' . esc_html( $author ) . '</span>';
			}
			$out .= '</button>';
		}

		$out .= '</div></section>';
		return $out;
	}

	/**
	 * Renders the "+ Your story" first circle (button for logged-in customers, My Account link for guests).
	 *
	 * @param bool $show_labels Whether to display the label under the bubble.
	 */
	private function render_add_story_item( bool $show_labels = false ): string {
		$label = __( 'Your story', 'motored-core' );
		$inner = '<span class="motored-stories-strip__ring motored-stories-strip__ring--add">'
			. '<span class="motored-stories-strip__avatar-wrap motored-stories-strip__avatar-wrap--add">'
			. '<svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>'
			. '</span>'
			. '<span class="motored-stories-strip__plus" aria-hidden="true"><svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg></span>'
			. '</span>';
		if ( $show_labels ) {
			$inner .= '<span class="motored-stories-strip__name">' . esc_html( $label ) . '</span>';
		}

		if ( is_user_logged_in() ) {
			return '<button type="button" class="motored-stories-strip__item motored-stories-strip__item--add" data-motored-stories-upload-open aria-label="' . esc_attr( $label ) . '">' . $inner . '</button>';
		}

		$account_url = function_exists( 'wc_get_page_permalink' ) ? (string) wc_get_page_permalink( 'myaccount' ) : wp_login_url();
		return '<a class="motored-stories-strip__item motored-stories-strip__item--add" href="' . esc_url( $account_url ) . '" aria-label="' . esc_attr( $label ) . '">' . $inner . '</a>';
	}

	/**
	 * Renders the draggable floating button markup.
	 */
	private function render_fab_markup(): void {
		$stories = $this->active_stories();
		if ( array() === $stories || $this->fab_printed ) {
			return;
		}
		$this->fab_printed = true;

		$this->enqueue_assets();
		$this->rendered = true;

		$first      = $stories[0];
		$urls       = Storage::media_urls( $first );
		$poster_url = $urls['poster_url'];
		$pos        = 'right' === Config::get_string( 'button_position' ) ? 'right' : 'left';
		$count      = count( $stories );

		echo '<button type="button" class="motored-stories-fab motored-stories-fab--' . esc_attr( $pos ) . ' is-unseen" data-motored-stories-fab data-motored-story-open="0" aria-label="' . esc_attr__( 'Open stories', 'motored-core' ) . '">';
		echo '<span class="motored-stories-fab__ring">';
		echo '<span class="motored-stories-fab__thumb-wrap">';
		if ( '' !== $poster_url ) {
			echo '<img class="motored-stories-fab__thumb" src="' . esc_url( $poster_url ) . '" alt="" width="54" height="54" loading="lazy" decoding="async" />';
		} else {
			echo '<span class="motored-stories-fab__placeholder" aria-hidden="true"><svg width="20" height="20" viewBox="0 0 24 24" fill="currentColor"><polygon points="8 5 19 12 8 19 8 5"/></svg></span>';
		}
		echo '</span>';
		echo '<span class="motored-stories-fab__badge">' . esc_html( (string) $count ) . '</span>';
		echo '</span>';
		echo '</button>';
	}

	/**
	 * Overlay HTML of a story slide. Contract 1.24: a theme or page builder renders its block through
	 * `motored_stories_render_overlay`. Rendering a builder block is costly and the payload prints on every
	 * page with stories, so the result is cached per overlay revision (the block's modified time is in the key).
	 *
	 * @param int                 $overlay_id Overlay post/block ID.
	 * @param array<string,mixed> $row        Story DB row.
	 */
	private static function overlay_html( int $overlay_id, array $row ): string {
		$render = static function () use ( $overlay_id, $row ): string {
			/**
			 * Renders an optional theme/builder overlay block on top of a story slide.
			 * Contract 1.24.
			 *
			 * @param string              $html       Default empty HTML.
			 * @param int                 $overlay_id Overlay post/block ID.
			 * @param array<string,mixed> $row        Story DB row.
			 */
			$rendered = (string) apply_filters( 'motored_stories_render_overlay', '', $overlay_id, $row );
			if ( '' !== trim( $rendered ) ) {
				return $rendered;
			}
			// Theme-agnostic fallback for native `motored_story` canvas posts.
			$post = get_post( $overlay_id );
			if ( $post instanceof \WP_Post && StoryPostType::POST_TYPE === $post->post_type && '' !== trim( (string) $post->post_content ) ) {
				return trim( do_shortcode( (string) $post->post_content ) );
			}
			return '';
		};
		// Without Redis the cache falls back to transients (database rows): render directly on public pages.
		if ( ! Cache::is_persistent() ) {
			return $render();
		}
		$modified = (string) get_post_field( 'post_modified_gmt', $overlay_id, 'raw' );
		$key      = 'overlay_' . $overlay_id . '_' . (int) ( $row['id'] ?? 0 ) . '_' . md5( $modified );
		$html     = Cache::remember_locked( $key, $render, HOUR_IN_SECONDS, StoryRepository::CACHE_GROUP );
		return is_string( $html ) ? $html : '';
	}

	/**
	 * Enqueues stories CSS and deferred JS (idempotent).
	 */
	private function enqueue_assets(): void {
		$css_ver = self::asset_version( 'assets/css/stories.css' );
		$js_ver  = self::asset_version( 'assets/js/stories.js' );

		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/stories.css', array(), $css_ver );
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MOTORED_CORE_URL . 'assets/js/stories.js',
			array(),
			$js_ver,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Whether auto-placed stories (bar or fab) should load assets on this page.
	 */
	private function should_render_auto(): bool {
		if ( ! $this->can_render_on_page() ) {
			return false;
		}
		if ( ! Config::show_bar() && ! Config::show_floating() ) {
			return false;
		}
		return array() !== $this->active_stories() || ( Config::show_bar() && Config::on( 'allow_customer_upload' ) );
	}

	/**
	 * Whether the module is enabled and allowed on the current page.
	 */
	private function can_render_on_page(): bool {
		return Config::enabled() && ! $this->is_excluded_page();
	}

	/**
	 * Always excludes checkout (perf budget) and optionally cart.
	 */
	private function is_excluded_page(): bool {
		if ( function_exists( 'is_checkout' ) && is_checkout() ) {
			return true;
		}
		if ( Config::on( 'hide_on_cart_checkout' ) && function_exists( 'is_cart' ) && is_cart() ) {
			return true;
		}
		return false;
	}

	/**
	 * Memoized active stories for this request.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function active_stories(): array {
		if ( null === $this->stories ) {
			$this->stories = StoryRepository::active();
		}
		return $this->stories;
	}

	/**
	 * File-mtime asset version helper.
	 *
	 * @param string $rel Relative asset path.
	 */
	private static function asset_version( string $rel ): string {
		if ( defined( 'MOTORED_CORE_PATH' ) ) {
			$path = MOTORED_CORE_PATH . $rel;
			if ( is_file( $path ) ) {
				$mtime = filemtime( $path );
				if ( false !== $mtime ) {
					return (string) $mtime;
				}
			}
		}
		return MOTORED_CORE_VERSION;
	}
}
