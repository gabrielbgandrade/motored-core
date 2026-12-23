<?php
namespace Motored\Core\Tests\Unit\Modules\Stories;

use Brain\Monkey\Functions;
use Motored\Core\Integration\FreesoundClient;
use Motored\Core\Modules\Stories\Config;
use Motored\Core\Modules\Stories\MediaProcessor;
use Motored\Core\Modules\Stories\PendingNotifier;
use Motored\Core\Modules\Stories\Purger;
use Motored\Core\Modules\Stories\Storage;
use Motored\Core\Modules\Stories\Storefront;
use Motored\Core\Modules\Stories\StoriesMigration;
use Motored\Core\Modules\Stories\StoriesModule;
use Motored\Core\Modules\Stories\StoryPostType;
use Motored\Core\Modules\Stories\StoryRepository;
use Motored\Core\Modules\Stories\ViewTracker;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Unit tests for the Stories module (contexts, config bounds, schema, storage sanitization, relative time).
 */
final class StoriesModuleTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Options::reset();
	}

	public function test_insert_returns_story_id_even_when_cache_bump_inserts_a_transient(): void {
		$db = new class() {
			public string $prefix = 'wp_';
			public int $insert_id = 0;

			public function insert(): int {
				$this->insert_id = 41;
				return 1;
			}
		};
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		Functions\when( 'set_transient' )->alias(
			static function () use ( $db ) {
				$db->insert_id = 109;
				return true;
			}
		);
		$previous        = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $db;
		try {
			$id = StoryRepository::insert( array( 'never_expires' => true, 'duration_sec' => 5 ) );
			$this->assertSame( 109, $db->insert_id );
			$this->assertSame( 41, $id );
		} finally {
			$GLOBALS['wpdb'] = $previous;
		}
	}

	public function test_module_id_and_contexts(): void {
		$module = new StoriesModule();
		$this->assertSame( 'stories', $module->id() );

		// Frontend context loads.
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
		Functions\when( 'rest_get_url_prefix' )->justReturn( 'wp-json' );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		$_SERVER['REQUEST_URI'] = '/tienda/';
		$this->assertTrue( $module->should_load( new Context() ) );

		// REST context does not load.
		$_SERVER['REQUEST_URI'] = '/wp-json/wc/v3/products';
		$this->assertFalse( $module->should_load( new Context() ) );
		unset( $_SERVER['REQUEST_URI'] );
	}

	public function test_config_defaults_and_bounds(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn( array() );

		$this->assertFalse( Config::enabled() );
		$this->assertSame( Config::DISPLAY_BOTH, Config::display_mode() );
		$this->assertTrue( Config::show_bar() );
		$this->assertTrue( Config::show_floating() );
		$this->assertSame( 24, Config::ttl_hours() );
		$this->assertSame( 5, Config::image_duration() );
		$this->assertSame( 30, Config::max_video_duration() );
		$this->assertSame( 15 * 1024 * 1024, Config::max_video_bytes() );
		$this->assertSame( 5 * 1024 * 1024, Config::max_image_bytes() );
		$this->assertSame( 3, Config::customer_daily_limit() );
		$this->assertSame( 'Motored', Config::store_label() );
	}

	public function test_config_display_modes(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn( array( 'display_mode' => 'floating' ) );

		$this->assertTrue( Config::show_floating() );
		$this->assertFalse( Config::show_bar() );

		Options::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn( array( 'display_mode' => 'bar' ) );

		$this->assertFalse( Config::show_floating() );
		$this->assertTrue( Config::show_bar() );

		Options::reset();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn( array( 'display_mode' => 'invalid_value' ) );

		$this->assertSame( Config::DISPLAY_BOTH, Config::display_mode() );
	}

	public function test_migration_schema_contains_expected_columns_and_indexes(): void {
		$sql = StoriesMigration::statement( 'wp_motored_stories', 'DEFAULT CHARACTER SET utf8mb4' );

		$this->assertStringContainsString( 'CREATE TABLE wp_motored_stories', $sql );
		$this->assertStringContainsString( 'author_type varchar(20)', $sql );
		$this->assertStringContainsString( 'media_type varchar(16)', $sql );
		$this->assertStringContainsString( 'file_path varchar(255)', $sql );
		$this->assertStringContainsString( 'poster_path varchar(255)', $sql );
		$this->assertStringContainsString( 'is_pinned tinyint(1)', $sql );
		$this->assertStringContainsString( 'sort_order int(10)', $sql );
		$this->assertStringContainsString( 'never_expires tinyint(1)', $sql );
		$this->assertStringContainsString( 'expires_at datetime', $sql );
		$this->assertStringContainsString( 'KEY idx_status_expires (status,expires_at)', $sql );
		$this->assertStringContainsString( 'KEY idx_pin_order (is_pinned,sort_order,id)', $sql );
	}

	public function test_story_post_type_excluded_from_sitemaps(): void {
		$types = array(
			'post'                   => (object) array( 'name' => 'post' ),
			StoryPostType::POST_TYPE => (object) array( 'name' => StoryPostType::POST_TYPE ),
		);
		// phpcs:ignore PHPCompatibility.Variables -- Test stub object array.
		$filtered = StoryPostType::exclude_from_sitemaps( $types );
		$this->assertArrayHasKey( 'post', $filtered );
		$this->assertArrayNotHasKey( StoryPostType::POST_TYPE, $filtered );
	}

	public function test_storage_sanitize_relative_rejects_traversal(): void {
		$this->assertSame( '2026/12/st_abc123.webp', Storage::sanitize_relative( '2026/12/st_abc123.webp' ) );
		$this->assertSame( '2026/12/st_abc123.mp4', Storage::sanitize_relative( '/2026/12/st_abc123.mp4' ) );
		$this->assertSame( '', Storage::sanitize_relative( '../wp-config.php' ) );
		$this->assertSame( '', Storage::sanitize_relative( '2026/../../secret.txt' ) );
		$this->assertSame( '', Storage::sanitize_relative( "2026/12/file\0.jpg" ) );
		$this->assertSame( '', Storage::sanitize_relative( '2026/12/bad file name.jpg' ) );
	}

	public function test_pixel_guard_rejects_decompression_bombs(): void {
		$dir   = sys_get_temp_dir();
		$small = $dir . '/motored-story-small.png';
		$bomb  = $dir . '/motored-story-bomb.png';
		file_put_contents( $small, self::png_header( 1080, 1920 ) );
		file_put_contents( $bomb, self::png_header( 20000, 20000 ) );

		$this->assertTrue( MediaProcessor::pixels_within_limit( $small ) );
		$this->assertFalse( MediaProcessor::pixels_within_limit( $bomb ) );
		$this->assertFalse( MediaProcessor::pixels_within_limit( $dir . '/motored-story-missing.png' ) );

		unlink( $small );
		unlink( $bomb );
	}

	public function test_ffmpeg_reads_only_the_local_input_file(): void {
		$method = new \ReflectionMethod( MediaProcessor::class, 'ffmpeg_input_args' );
		$args   = $method->invoke( null, '/usr/bin/ffmpeg', '/uploads/motored-stories/2026/12/st_a.mp4' );

		$this->assertSame( '/usr/bin/ffmpeg', $args[0] );
		$this->assertContains( '-nostdin', $args );
		$whitelist = array_search( '-protocol_whitelist', $args, true );
		$this->assertIsInt( $whitelist );
		$this->assertSame( 'file', $args[ $whitelist + 1 ] );
		$this->assertSame( 'file:/uploads/motored-stories/2026/12/st_a.mp4', end( $args ) );
	}

	public function test_ffmpeg_transcode_args_cap_threads_bitrate_and_audio(): void {
		$args = MediaProcessor::ffmpeg_transcode_args( '/usr/bin/ffmpeg', '/in.mov', '/out.mp4', 30, false );
		$this->assertContains( '-threads', $args );
		$this->assertContains( '2', $args );
		$this->assertContains( '-profile:v', $args );
		$this->assertContains( 'main', $args );
		$this->assertContains( '-maxrate', $args );
		$this->assertContains( '1800k', $args );
		$this->assertContains( '+faststart', $args );
		$this->assertContains( 'aac', $args );
		$this->assertNotContains( '-an', $args );

		$muted = MediaProcessor::ffmpeg_transcode_args( '/usr/bin/ffmpeg', '/in.mov', '/out.mp4', 15, true );
		$this->assertContains( '-an', $muted );
		$this->assertNotContains( 'aac', $muted );
	}

	public function test_purge_action_callback_returns_nothing(): void {
		$method = new \ReflectionMethod( Purger::class, 'run_job' );
		$type   = $method->getReturnType();
		$this->assertInstanceOf( \ReflectionNamedType::class, $type );
		$this->assertSame( 'void', $type->getName() );
	}

	public function test_freesound_preview_url_allowlist_and_overlay_pos(): void {
		Functions\when( 'wp_parse_url' )->alias( static fn( string $url ) => parse_url( $url ) );

		$this->assertTrue( FreesoundClient::is_allowed_preview_url( 'https://cdn.freesound.org/previews/1/1-hq.mp3' ) );
		$this->assertFalse( FreesoundClient::is_allowed_preview_url( 'http://cdn.freesound.org/previews/1/1-hq.mp3' ) );
		$this->assertFalse( FreesoundClient::is_allowed_preview_url( 'https://evil.example/sound.mp3' ) );

		$this->assertSame( 'bottom', StoryRepository::sanitize_pos( 'bottom' ) );
		$this->assertSame( 'center', StoryRepository::sanitize_pos( 'center' ) );
		$this->assertSame( 'top', StoryRepository::sanitize_pos( 'top' ) );
		$this->assertSame( 'bottom', StoryRepository::sanitize_pos( 'invalid' ) );
	}

	public function test_process_success_needs_exit_code_zero_and_no_timeout(): void {
		$this->assertTrue( MediaProcessor::exit_ok( false, 0 ) );
		// proc_close() returns -1 once proc_get_status() consumed the code (PHP < 8.3): that is not a success.
		$this->assertFalse( MediaProcessor::exit_ok( false, -1 ) );
		$this->assertFalse( MediaProcessor::exit_ok( false, 1 ) );
		$this->assertFalse( MediaProcessor::exit_ok( true, 0 ) );
	}

	public function test_edit_never_moves_a_story_out_of_moderation(): void {
		// Page builder saves send "draft" for anything not published: pending/rejected must stay put.
		$this->assertSame( 'pending', StoryRepository::target_status( 'pending', 'draft', false ) );
		$this->assertSame( 'rejected', StoryRepository::target_status( 'rejected', 'published', false ) );
		// Explicit publish (approve from an edit) still works.
		$this->assertSame( 'published', StoryRepository::target_status( 'pending', '', true ) );
		// Store stories switch freely between draft and published.
		$this->assertSame( 'draft', StoryRepository::target_status( 'published', 'draft', false ) );
		$this->assertSame( 'published', StoryRepository::target_status( 'draft', 'published', false ) );
		$this->assertSame( 'draft', StoryRepository::target_status( 'draft', 'bogus', false ) );
	}

	public function test_text_is_cut_by_characters_not_bytes(): void {
		$cut = StoryRepository::clip( str_repeat( 'ñ', 300 ), 240 );
		$this->assertSame( 240, mb_strlen( $cut, 'UTF-8' ) );
		$this->assertTrue( mb_check_encoding( $cut, 'UTF-8' ) );

		Functions\when( 'esc_url_raw' )->returnArg();
		$this->assertSame( 'https://motored.ar/x', StoryRepository::link( ' https://motored.ar/x ' ) );
		// A URL longer than the column is dropped, never cut into a different address.
		$this->assertSame( '', StoryRepository::link( 'https://motored.ar/' . str_repeat( 'a', 600 ) ) );
	}

	public function test_view_ids_are_parsed_unique_positive_and_capped(): void {
		$this->assertSame( array( 12, 15 ), ViewTracker::parse_ids( '12, 15,15,abc,-3,0,1.5' ) );
		$this->assertSame( array(), ViewTracker::parse_ids( '' ) );
		$many = implode( ',', range( 1, 80 ) );
		$this->assertCount( ViewTracker::MAX_IDS, ViewTracker::parse_ids( $many ) );
	}

	public function test_story_analytics_events_are_allowlisted_without_free_text(): void {
		$catalog = \Motored\Core\Modules\Analytics\Events::catalog();
		foreach ( array( 'story_open', 'story_view', 'story_close', 'story_cta_click', 'story_upload' ) as $name ) {
			$this->assertSame( 'modules', $catalog[ $name ]['group'], $name );
			$this->assertSame( 'browser', $catalog[ $name ]['transport'], $name );
			// No caption, author name or URL may ever reach Umami.
			$keys = array_keys( $catalog[ $name ]['required'] + $catalog[ $name ]['optional'] );
			$this->assertSame( array(), array_intersect( $keys, array( 'caption', 'author', 'author_name', 'link_url', 'url' ) ), $name );
		}

		$view = \Motored\Core\Modules\Analytics\Events::normalize(
			'story_view',
			array(
				'story_id'   => 12,
				'media_type' => 'video',
				'pinned'     => true,
				'caption'    => 'Mi moto',
			)
		);
		$this->assertSame(
			array(
				'story_id'   => 12,
				'media_type' => 'video',
				'pinned'     => true,
			),
			$view
		);
		$this->assertNull( \Motored\Core\Modules\Analytics\Events::normalize( 'story_view', array( 'media_type' => 'image' ) ) );
		$this->assertSame(
			array(
				'viewed_count' => 0,
				'completed'    => false,
			),
			\Motored\Core\Modules\Analytics\Events::normalize(
				'story_close',
				array(
					'viewed_count' => 0,
					'completed'    => false,
				)
			)
		);
	}

	public function test_pending_notification_defaults_on_and_is_skipped_when_disabled(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn( array( 'notify_pending' => 'no' ) );
		$this->assertSame( 'yes', Config::DEFAULTS['notify_pending'] );
		$this->assertFalse( PendingNotifier::schedule( 10 ) );
		$this->assertFalse( PendingNotifier::schedule( 0 ) );
	}

	public function test_storefront_shortcode_returns_empty_without_active_stories_even_if_uploads_enabled(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn(
			array(
				'enabled'               => 'yes',
				'allow_customer_upload' => 'yes',
			)
		);
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();

		$storefront = new Storefront();
		$this->set_storefront_stories( $storefront, array() );

		$this->assertSame( '', $storefront->shortcode( array( 'layout' => 'strip' ) ) );
	}

	public function test_storefront_renders_card_carousel_without_frontend_publish_ui(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( 'get_option' )->justReturn(
			array(
				'enabled'               => 'yes',
				'allow_customer_upload' => 'yes',
			)
		);
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_cart' )->justReturn( false );
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( '__' )->returnArg();
		Functions\when( 'esc_attr' )->returnArg();
		Functions\when( 'esc_attr__' )->returnArg();
		Functions\when( 'esc_html' )->returnArg();
		Functions\when( 'esc_html__' )->returnArg();
		Functions\when( 'esc_url' )->returnArg();
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		Functions\when( 'wp_enqueue_script' )->justReturn( null );
		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => '/tmp/uploads',
				'baseurl' => 'https://example.test/wp-content/uploads',
			)
		);
		Functions\when( 'wp_json_encode' )->alias( static fn( $val ) => json_encode( $val ) );
		if ( ! defined( 'MOTORED_CORE_URL' ) ) {
			define( 'MOTORED_CORE_URL', 'https://example.test/wp-content/plugins/motored-core/' );
		}

		$storefront = new Storefront();
		$this->set_storefront_stories(
			$storefront,
			array(
				array(
					'id'          => 7,
					'author_name' => 'Motored',
					'author_type' => 'store',
					'media_type'  => 'image',
					'file_path'   => '2026/12/st_a.webp',
					'poster_path' => '2026/12/st_a_poster.webp',
					'is_pinned'   => 1,
					'duration_sec'=> 5,
				),
			)
		);

		$html = $storefront->shortcode( array( 'layout' => 'strip' ) );
		$this->assertStringContainsString( 'motored-stories-strip__viewport', $html );
		$this->assertStringContainsString( 'data-motored-stories-strip-prev', $html );
		$this->assertStringContainsString( 'data-motored-stories-strip-next', $html );
		$this->assertStringContainsString( 'motored-stories-strip__card', $html );
		$this->assertStringContainsString( 'motored-stories-strip__media', $html );
		$this->assertStringContainsString( 'width="108" height="192"', $html );
		$this->assertStringContainsString( 'motored-stories-strip__pin', $html );
		$this->assertStringNotContainsString( 'motored-stories-strip__item--add', $html );
		$this->assertStringNotContainsString( 'data-motored-stories-upload-open', $html );
		$this->assertStringNotContainsString( 'motored-stories-strip__ring', $html );

		ob_start();
		$storefront->render_dialogs();
		$dialogs = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'id="motored-stories-upload"', $dialogs );
		$this->assertStringNotContainsString( 'data-motored-stories-upload-open', $dialogs );
		$this->assertStringContainsString( '"canUpload":false', $dialogs );
		$this->assertStringContainsString( '"uploadUrl":""', $dialogs );
		$this->assertStringContainsString( '"uploadNonce":""', $dialogs );
	}

	public function test_poster_dimensions_are_hd_portrait_and_local_urls_bust_cache(): void {
		$this->assertSame( 450, MediaProcessor::POSTER_WIDTH );
		$this->assertSame( 800, MediaProcessor::POSTER_HEIGHT );

		$tmp_base = sys_get_temp_dir() . '/motored-story-cache-test-' . uniqid();
		$dir      = $tmp_base . '/motored-stories/2026/12';
		mkdir( $dir, 0777, true );
		$poster_file = $dir . '/st_test_poster.webp';
		file_put_contents( $poster_file, "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . pack( 'NNCCCCC', 450, 800, 8, 2, 0, 0, 0 ) . pack( 'N', 0 ) );
		$mtime = (int) filemtime( $poster_file );

		Functions\when( 'wp_upload_dir' )->justReturn(
			array(
				'basedir' => $tmp_base,
				'baseurl' => 'https://example.test/wp-content/uploads',
			)
		);
		Functions\when( 'trailingslashit' )->alias( static fn( string $s ): string => rtrim( $s, '/\\' ) . '/' );

		try {
			$urls = Storage::media_urls(
				array(
					'media_type'  => 'video',
					'file_path'   => '2026/12/st_test.mp4',
					'poster_path' => '2026/12/st_test_poster.webp',
				)
			);
			$this->assertSame( 'https://example.test/wp-content/uploads/motored-stories/2026/12/st_test_poster.webp?v=' . $mtime, $urls['poster_url'] );
		} finally {
			unlink( $poster_file );
			rmdir( $dir );
			rmdir( dirname( $dir ) );
			rmdir( dirname( $dir, 2 ) );
			rmdir( $tmp_base );
		}
	}

	/**
	 * Injects memoized stories into Storefront without hitting the database.
	 *
	 * @param Storefront                    $storefront Storefront instance.
	 * @param list<array<string,mixed>>     $stories    Story rows.
	 */
	private function set_storefront_stories( Storefront $storefront, array $stories ): void {
		$prop = new \ReflectionProperty( Storefront::class, 'stories' );
		$prop->setValue( $storefront, $stories );
	}

	/**
	 * Minimal PNG signature + IHDR chunk declaring the given size (enough for getimagesize()).
	 *
	 * @param int $width  Width.
	 * @param int $height Height.
	 */
	private static function png_header( int $width, int $height ): string {
		$ihdr = pack( 'NNCCCCC', $width, $height, 8, 2, 0, 0, 0 );
		return "\x89PNG\r\n\x1a\n" . pack( 'N', 13 ) . 'IHDR' . $ihdr . pack( 'N', crc32( 'IHDR' . $ihdr ) );
	}
}
