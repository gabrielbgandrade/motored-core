<?php
/**
 * My Account panel of the Google sign-in.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\AccountPanel;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Tests\Unit\TestCase;

final class AccountPanelTest extends TestCase {

	use StorefrontStubs;

	protected function setUp(): void {
		parent::setUp();
		$this->web();
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wc_get_account_endpoint_url' )->justReturn( 'https://shop.test/mi-cuenta/edit-account/' );
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST                     = array(
			AccountPanel::FIELD       => '1',
			AccountPanel::NONCE_FIELD => 'abc',
		);
	}

	protected function tearDown(): void {
		$_POST = array();
		unset( $_SERVER['REQUEST_METHOD'] );
		parent::tearDown();
	}

	private function render(): string {
		ob_start();
		AccountPanel::render();
		return (string) ob_get_clean();
	}

	public function test_panel_prints_only_for_linked_users(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_nonce_field' )->alias( static function (): void { echo '<input type="hidden" name="nonce">'; } );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		$this->assertSame( '', $this->render() );

		Functions\when( 'get_user_meta' )->alias( static fn( int $id, string $key ) => Config::USER_META_SUB === $key ? 'sub-123' : '' );
		$html = $this->render();
		$this->assertStringContainsString( 'class="motored-google-account"', $html );
		$this->assertStringContainsString( 'Account linked with Google', $html );
		$this->assertStringContainsString( 'method="post"', $html );
		$this->assertStringContainsString( 'Unlink Google', $html );
		$this->assertStringContainsString( 'Lost your password?', $html );
	}

	public function test_panel_is_hidden_for_guests(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\expect( 'get_user_meta' )->never();
		$this->assertSame( '', $this->render() );
	}

	public function test_unlink_deletes_the_meta_and_redirects_with_the_result(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\expect( 'wp_verify_nonce' )->once()->with( 'abc', 'motored_google_unlink' )->andReturn( 1 );
		Functions\expect( 'delete_user_meta' )->once()->with( 7, Config::USER_META_SUB );
		$this->assertSame( 'https://shop.test/mi-cuenta/edit-account/?motored_google=unlinked', AccountPanel::unlink() );
	}

	public function test_unlink_needs_post_nonce_and_a_session(): void {
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'wp_verify_nonce' )->justReturn( false );
		Functions\expect( 'delete_user_meta' )->never();
		$this->assertNull( AccountPanel::unlink(), 'bad nonce' );

		$_POST[ AccountPanel::NONCE_FIELD ] = '';
		$this->assertNull( AccountPanel::unlink(), 'missing nonce' );

		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->assertNull( AccountPanel::unlink(), 'GET' );

		$_SERVER['REQUEST_METHOD'] = 'POST';
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		$this->assertNull( AccountPanel::unlink(), 'logged out' );
	}
}
