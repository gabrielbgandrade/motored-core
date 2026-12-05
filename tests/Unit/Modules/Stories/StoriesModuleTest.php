<?php
namespace Motored\Core\Tests\Unit\Modules\Stories;

use Brain\Monkey\Functions;
use Motored\Core\Integration\FreesoundClient;
use Motored\Core\Modules\Stories\Config;
use Motored\Core\Modules\Stories\MediaProcessor;
use Motored\Core\Modules\Stories\Purger;
use Motored\Core\Modules\Stories\Storage;
use Motored\Core\Modules\Stories\StoriesMigration;
use Motored\Core\Modules\Stories\StoriesModule;
use Motored\Core\Modules\Stories\StoryRepository;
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
		$this->assertStringContainsString( 'expires_at datetime', $sql );
		$this->assertStringContainsString( 'KEY idx_status_expires (status,expires_at)', $sql );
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
