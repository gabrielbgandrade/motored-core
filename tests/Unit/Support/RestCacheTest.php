<?php
namespace Motored\Core\Tests\Unit\Support;

use Brain\Monkey\Functions;
use Motored\Core\Support\RestCache;
use Motored\Core\Tests\Unit\TestCase;

final class RestCacheTest extends TestCase {

	private const DATA = array( 'brands' => array( 'a' ) );

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'wp_json_encode' )->alias( static fn( $d ) => json_encode( $d ) );
		Functions\when( 'add_filter' )->justReturn( true );
		if ( ! class_exists( 'WP_REST_Response' ) ) {
			eval( 'class WP_REST_Response { public array $headers = array(); public function __construct( public mixed $data = null, public int $status = 200 ) {} public function header( string $k, string $v ): void { $this->headers[ $k ] = $v; } }' );
		}
	}

	private function etag(): string {
		return '"' . substr( md5( json_encode( self::DATA ) ), 0, 16 ) . '"';
	}

	private function request( ?string $header ): \WP_REST_Request {
		$request = \Mockery::mock( \WP_REST_Request::class );
		$request->shouldReceive( 'get_header' )->with( 'if_none_match' )->andReturn( $header );
		return $request;
	}

	public function test_no_validator_returns_full_response_with_headers(): void {
		$res = RestCache::response( $this->request( null ), self::DATA, 60, 300 );
		$this->assertSame( 200, $res->status );
		$this->assertSame( self::DATA, $res->data );
		$this->assertSame( 'public, max-age=60, stale-while-revalidate=300', $res->headers['Cache-Control'] );
		$this->assertSame( $this->etag(), $res->headers['ETag'] );
	}

	/**
	 * @return array<string,array{0:string|null,1:bool}>
	 */
	public static function validators(): array {
		$tag = '"' . substr( md5( json_encode( self::DATA ) ), 0, 16 ) . '"';
		return array(
			'exact'     => array( $tag, true ),
			'weak'      => array( 'W/' . $tag, true ),
			'list'      => array( '"zzz", W/' . $tag . ' , "yyy"', true ),
			'star'      => array( '*', true ),
			'mismatch'  => array( '"other"', false ),
			'empty'     => array( '', false ),
			'null'      => array( null, false ),
		);
	}

	/**
	 * @dataProvider validators
	 */
	public function test_if_none_match( ?string $header, bool $expect_304 ): void {
		$res = RestCache::response( $this->request( $header ), self::DATA, 300, 600 );
		if ( $expect_304 ) {
			$this->assertSame( 304, $res->status );
			$this->assertNull( $res->data );
			$this->assertTrue( RestCache::skip_body( false, $res ) );
		} else {
			$this->assertSame( 200, $res->status );
			$this->assertSame( self::DATA, $res->data );
			$this->assertFalse( RestCache::skip_body( false, $res ) );
		}
		$this->assertSame( 'public, max-age=300, stale-while-revalidate=600', $res->headers['Cache-Control'] );
		$this->assertSame( $this->etag(), $res->headers['ETag'] );
	}

	public function test_skip_body_ignores_foreign_responses(): void {
		$this->assertFalse( RestCache::skip_body( false, new \WP_REST_Response( null, 304 ) ) );
		$this->assertTrue( RestCache::skip_body( true, new \WP_REST_Response( null, 200 ) ) );
	}
}
