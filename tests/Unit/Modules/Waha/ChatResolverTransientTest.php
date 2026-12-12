<?php
namespace Motored\Core\Tests\Unit\Modules\Waha;

use Motored\Core\Integration\Waha\Result;
use Motored\Core\Integration\Waha\WahaClient;
use Motored\Core\Modules\Waha\ChatResolver;
use Motored\Core\Tests\Unit\TestCase;

/**
 * A transport failure while asking the "54" form must not cache a valid number as "not on WhatsApp".
 */
final class ChatResolverTransientTest extends TestCase {

	/** @var \Mockery\MockInterface&WahaClient */
	private $client;

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		$this->fake_logger();
		$this->client = \Mockery::mock( WahaClient::class );
	}

	private static function exists( bool $exists ): Result {
		return Result::success( 200, array( 'exists' => $exists, 'chat_id' => '' ) );
	}

	public function test_transport_failure_on_fallback_form_is_returned_and_not_cached(): void {
		// First resolution: 549 form says no, 54 form times out. Nothing is known, so the failure is retryable.
		$this->client->shouldReceive( 'checkExists' )->once()->with( '5492281652744' )->andReturn( self::exists( false ) );
		$this->client->shouldReceive( 'checkExists' )->once()->with( '542281652744' )->andReturn( Result::failure( 'timeout', 'x', true ) );
		$resolver = new ChatResolver( $this->client, '54' );

		$first = $resolver->resolve( '+5492281652744' );
		$this->assertFalse( $first->ok );
		$this->assertSame( 'timeout', $first->code );
		$this->assertTrue( $first->retryable );

		// Next message, WAHA healthy again: the number must be asked again (no negative cache) and succeed.
		$this->client->shouldReceive( 'checkExists' )->once()->with( '5492281652744' )->andReturn( self::exists( true ) );
		$second = $resolver->resolve( '+5492281652744' );
		$this->assertTrue( $second->ok );
		$this->assertSame( '5492281652744@c.us', $second->data['chat_id'] );
	}

	public function test_definitive_no_on_both_forms_is_still_cached_as_negative(): void {
		$this->client->shouldReceive( 'checkExists' )->once()->with( '5492281652744' )->andReturn( self::exists( false ) );
		$this->client->shouldReceive( 'checkExists' )->once()->with( '542281652744' )->andReturn( self::exists( false ) );
		$resolver = new ChatResolver( $this->client, '54' );

		$this->assertSame( 'no_whatsapp', $resolver->resolve( '+5492281652744' )->code );
		// Cached: no further WAHA request (the mocks above allow exactly one call per form).
		$this->assertSame( 'no_whatsapp', $resolver->resolve( '+5492281652744' )->code );
	}
}
