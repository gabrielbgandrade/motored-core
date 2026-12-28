<?php
namespace Motored\Core\Tests\Unit\Integration;

use Brain\Monkey\Functions;
use Motored\Core\Integration\Umami;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class UmamiTest extends TestCase {

	private const WEBSITE = '94db1cb1-74f4-4a40-ad6c-962362670409';
	private const SETTINGS = array(
		'base_url'   => 'https://stats.example.com/umami',
		'website_id' => self::WEBSITE,
	);

	protected function setUp(): void {
		parent::setUp();
		Functions\when( 'home_url' )->justReturn( 'https://store.example.com' );
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'is_wp_error' )->alias( fn( $response ) => $response instanceof \WP_Error );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn( $response ) => $response['response']['code'] ?? '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn( $response ) => $response['body'] ?? '' );
		Functions\when( 'wp_remote_retrieve_header' )->alias( fn( $response, $name ) => $response['headers'][ $name ] ?? '' );
	}

	public function test_destination_requires_an_explicit_https_dns_host(): void {
		self::assertSame( 'https://stats.example.com/umami', Umami::destination( 'HTTPS://Stats.Example.com:443/umami/' ) );
		foreach ( array(
			'http://stats.example.com',
			'https://localhost',
			'https://127.0.0.1',
			'https://[::1]',
			'https://stats.example.com@localhost',
			'https://stats.example.com:8080',
			'https://stats.example.com/?redirect=elsewhere',
			'https://stats.example.com/../private',
			'https://stats.example.com/%2e%2e/private',
			'https://stats.example.com#fragment',
		) as $url ) {
			self::assertSame( '', Umami::destination( $url ), $url );
		}
		self::assertFalse( Umami::website_id( 'website' ) );
		self::assertTrue( Umami::website_id( self::WEBSITE ) );
	}

	public function test_transaction_uses_only_the_public_collection_contract(): void {
		Functions\expect( 'wp_safe_remote_post' )->once()->andReturnUsing(
			static function ( $url, $args ) {
				self::assertSame( 'https://stats.example.com/umami/api/send', $url );
				self::assertSame( 0, $args['redirection'] );
				self::assertTrue( $args['sslverify'] );
				self::assertSame( array( 'Content-Type' => 'application/json' ), $args['headers'] );
				self::assertIsString( $args['user-agent'] );
				self::assertNotSame( '', $args['user-agent'] );
				self::assertStringNotContainsStringIgnoringCase( 'server', $args['user-agent'] );
				self::assertStringNotContainsStringIgnoringCase( 'motored analytics', $args['user-agent'] );
				self::assertSame(
					array(
						'type'    => 'event',
						'payload' => array(
							'website'  => self::WEBSITE,
							'hostname' => 'store.example.com',
							'url'      => '/analytics/transactions',
							'name'     => 'purchase',
							'data'     => array(
								'revenue'  => 49.95,
								'currency' => 'ARS',
							),
						),
					),
					json_decode( $args['body'], true )
				);
				return array(
					'response' => array( 'code' => 200 ),
					'body'     => json_encode(
						array(
							'sessionId' => self::WEBSITE,
							'visitId'   => self::WEBSITE,
						)
					),
				);
			}
		);
		self::assertSame( 'sent', Umami::send( self::SETTINGS, 'purchase', array( 'revenue' => 49.95, 'currency' => 'ARS' ) ) );
	}

	#[DataProvider( 'outcomes' )]
	public function test_failures_return_only_categorical_outcomes( int $code, string $body, string $expected ): void {
		Functions\expect( 'wp_safe_remote_post' )->once()->andReturn(
			0 === $code ? new \WP_Error( 'http_request_failed', 'Timeout' ) : array(
				'response' => array( 'code' => $code ),
				'body'     => $body,
			)
		);
		self::assertSame( $expected, Umami::send( self::SETTINGS, 'purchase', array() ) );
	}

	public static function outcomes(): array {
		return array(
			'bot discarded'     => array( 200, '{"beep":"boop"}', 'rejected' ),
			'fake success page' => array( 200, '<html>Hello</html>', 'ambiguous' ),
			'not acknowledged'  => array( 204, '', 'ambiguous' ),
			'redirect'          => array( 302, '', 'ambiguous' ),
			'bad website'       => array( 400, '', 'rejected' ),
			'client timeout'    => array( 408, '', 'ambiguous' ),
			'proxy throttled'   => array( 429, '', 'ambiguous' ),
			'gateway timeout'   => array( 504, '', 'ambiguous' ),
			'transport error'   => array( 0, '', 'ambiguous' ),
		);
	}

	public function test_diagnostic_reads_script_without_writing_events(): void {
		Functions\expect( 'wp_safe_remote_get' )->once()->with(
			'https://stats.example.com/script.js',
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => 4096,
			)
		)->andReturn(
			array(
				'response' => array( 'code' => 200 ),
				'headers'  => array( 'content-type' => 'application/javascript; charset=utf-8' ),
			)
		);
		Functions\expect( 'wp_safe_remote_post' )->never();
		self::assertTrue( Umami::script_available( 'https://stats.example.com/script.js' ) );
	}
}
