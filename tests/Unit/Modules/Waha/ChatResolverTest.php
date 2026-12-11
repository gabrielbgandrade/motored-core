<?php
namespace Motored\Core\Tests\Unit\Modules\Waha;

use Motored\Core\Integration\Waha\Result;
use Motored\Core\Integration\Waha\WahaClient;
use Motored\Core\Modules\Waha\ChatResolver;
use Motored\Core\Tests\Unit\TestCase;

final class ChatResolverTest extends TestCase {

	/** @var \Mockery\MockInterface&WahaClient */
	private $client;

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		$this->fake_logger();
		$this->client = \Mockery::mock( WahaClient::class );
	}

	private static function exists( bool $exists, string $chat_id = '' ): Result {
		return Result::success(
			200,
			array(
				'exists'  => $exists,
				'chat_id' => $chat_id,
			)
		);
	}

	public function test_argentine_mobile_falls_back_to_number_without_the_nine(): void {
		$this->client->shouldReceive( 'checkExists' )->once()->with( '5492281652744' )->andReturn( self::exists( false ) );
		$this->client->shouldReceive( 'checkExists' )->once()->with( '542281652744' )->andReturn( self::exists( true ) );

		$result = ( new ChatResolver( $this->client, '54' ) )->resolve( '+5492281652744' );

		$this->assertTrue( $result->ok );
		$this->assertSame( '542281652744@c.us', $result->data['chat_id'] );
	}

	public function test_returned_chat_id_wins(): void {
		$this->client->shouldReceive( 'checkExists' )->once()->with( '5492281652744' )->andReturn( self::exists( true, '5492281652744@c.us' ) );

		$result = ( new ChatResolver( $this->client, '54' ) )->resolve( '02281 15-652744' );

		$this->assertSame( '5492281652744@c.us', $result->data['chat_id'] );
	}

	public function test_cached_negative_is_reused_unless_fresh(): void {
		$this->client->shouldReceive( 'checkExists' )->twice()->with( '5492281652744' )->andReturn( self::exists( false ), self::exists( true ) );
		$this->client->shouldReceive( 'checkExists' )->once()->with( '542281652744' )->andReturn( self::exists( false ) );
		$resolver = new ChatResolver( $this->client, '54' );

		$this->assertSame( 'no_whatsapp', $resolver->resolve( '+5492281652744' )->code );
		$this->assertSame( 'no_whatsapp', $resolver->resolve( '+5492281652744' )->code ); // Cached, no request.
		$this->assertTrue( $resolver->resolve( '+5492281652744', true )->ok ); // Manual retry asks again.
	}

	public function test_transport_failure_is_not_cached_and_skips_fallback(): void {
		$this->client->shouldReceive( 'checkExists' )->once()->with( '5492281652744' )->andReturn( Result::failure( 'timeout', 'x', true ) );

		$this->assertSame( 'timeout', ( new ChatResolver( $this->client, '54' ) )->resolve( '+5492281652744' )->code );
	}
}
