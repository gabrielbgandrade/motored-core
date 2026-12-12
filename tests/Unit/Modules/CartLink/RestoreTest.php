<?php
namespace Motored\Core\Tests\Unit\Modules\CartLink;

use Brain\Monkey\Functions;
use Motored\Core\Modules\CartLink\Link;
use Motored\Core\Modules\CartLink\Restore;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Restore::handle(): the signature is checked before any WooCommerce cart or session work (contract 1.20).
 */
final class RestoreTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'nocache_headers' )->justReturn( null );
		Functions\when( 'wp_hash' )->alias( static fn( $d ) => hash_hmac( 'md5', (string) $d, 'salt' ) );
		Functions\when( 'wc_get_cart_url' )->justReturn( 'https://shop.test/carrito/' );
		Functions\when( 'add_query_arg' )->alias( static fn( $k, $v, $u ) => $u . '?' . $k . '=' . $v );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( $url ) {
				throw new \RuntimeException( 'redirect:' . $url );
			}
		);
	}

	protected function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	private function redirect_of( Restore $restore ): string {
		try {
			$restore->handle();
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		}
		$this->fail( 'Expected a redirect.' );
	}

	public function test_a_tampered_link_never_touches_the_cart_or_session(): void {
		$_GET = array(
			Link::PARAM     => '21-1',
			Link::SIGNATURE => 'deadbeefdeadbeef',
		);
		Functions\expect( 'WC' )->never();
		$this->assertSame( 'redirect:https://shop.test/carrito/?' . Restore::INVALID . '=1', $this->redirect_of( new Restore() ) );
	}

	public function test_a_link_with_a_changed_coupon_is_rejected(): void {
		$args = Link::args( array( 21 => 1 ), array( 'verano' ) );
		$_GET = array(
			Link::PARAM     => $args[ Link::PARAM ],
			Link::COUPONS   => 'invierno',
			Link::SIGNATURE => $args[ Link::SIGNATURE ],
		);
		Functions\expect( 'WC' )->never();
		$this->assertStringContainsString( Restore::INVALID, $this->redirect_of( new Restore() ) );
	}
}
