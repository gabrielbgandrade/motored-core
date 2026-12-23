<?php
/**
 * Google sign-in buttons.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\Buttons;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

final class ButtonsTest extends TestCase {

	use StorefrontStubs;

	private function out( callable $fn ): string {
		ob_start();
		$fn();
		return (string) ob_get_clean();
	}

	public function test_current_url_drops_arguments_that_would_replay_an_action(): void {
		$this->fake_storage();
		$this->web();
		$_SERVER['REQUEST_URI'] = '/carrito/?keep=1&add-to-cart=55&quantity=3&remove_item=abc&undo_item=abc&removed_item=1&_wpnonce=n0nce&wc-ajax=get_refreshed_fragments&motored_google=login';
		$this->assertSame( 'https://shop.test/carrito/?keep=1', Buttons::current_url() );
	}

	public function test_nothing_renders_when_not_ready(): void {
		$this->fake_storage();
		$this->web();
		$this->options['motored_google_login'] = array( 'enabled' => 'yes' );
		Functions\expect( 'wp_enqueue_style' )->never();
		$this->assertSame( '', $this->out( array( Buttons::class, 'login_form' ) ) );
		$this->assertSame( '', $this->out( array( Buttons::class, 'register_form' ) ) );
		$this->assertSame( '', $this->out( array( Buttons::class, 'checkout_card' ) ) );
		$this->assertSame( '', Buttons::shortcode( array() ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_nothing_renders_for_logged_in_visitors_or_order_endpoints(): void {
		$this->ready();
		Functions\when( 'is_user_logged_in' )->justReturn( true );
		$this->assertSame( '', $this->out( array( Buttons::class, 'login_form' ) ) );
		$this->assertSame( '', $this->out( array( Buttons::class, 'checkout_card' ) ) );
		$this->assertSame( '', Buttons::shortcode( array() ) );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'is_wc_endpoint_url' )->alias( static fn( string $endpoint = '' ): bool => 'order-received' === $endpoint );
		$this->assertSame( '', $this->out( array( Buttons::class, 'login_form' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_login_form_markup_and_encoded_redirect(): void {
		$this->ready();
		$enqueued = array();
		Functions\when( 'wp_enqueue_style' )->alias(
			static function ( string $handle ) use ( &$enqueued ): void {
				$enqueued[] = $handle;
			}
		);
		$html = $this->out( array( Buttons::class, 'login_form' ) );
		$this->assertSame( array( 'motored-google-login' ), $enqueued );

		$this->assertStringContainsString( 'class="motored-google-login motored-google-login--login"', $html );
		$this->assertStringContainsString( 'class="motored-google motored-google--login"', $html );
		$this->assertStringContainsString( 'rel="nofollow"', $html );
		$this->assertStringContainsString( 'aria-hidden="true"', $html );
		$this->assertStringContainsString( '<span class="motored-google__label">Continue with Google</span>', $html );
		$this->assertStringContainsString( 'motored-google-login__divider"><span>or with your e-mail</span>', $html );
		// The current URL without our own result argument, encoded once.
		$this->assertStringContainsString(
			'href="https://shop.test/wp-json/motored-core/v1/google/start?redirect_to=' . rawurlencode( 'https://shop.test/mi-cuenta/?a=1' ) . '"',
			$html
		);
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_register_form_uses_the_sign_up_label(): void {
		$this->ready();
		$html = $this->out( array( Buttons::class, 'register_form' ) );
		$this->assertStringContainsString( 'motored-google--register', $html );
		$this->assertStringContainsString( 'Sign up with Google', $html );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_checkout_card_for_guests_and_login_form_button_is_skipped(): void {
		$this->ready();
		Functions\when( 'is_checkout' )->justReturn( true );
		$card = $this->out( array( Buttons::class, 'checkout_card' ) );
		$this->assertStringContainsString( 'class="motored-google-checkout motored-google-checkout--line"', $card );
		$this->assertStringContainsString( 'Already have an account?', $card );
		$this->assertStringContainsString( 'Continue with Google', $card );
		$this->assertStringContainsString( 'motored-google--checkout', $card );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( 'https://shop.test/checkout/' ), $card );
		$this->assertSame( '', $this->out( array( Buttons::class, 'login_form' ) ), 'the card already offers the button' );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_checkout_card_off_shows_the_login_form_button_on_checkout(): void {
		$this->ready( array( 'checkout_card' => 'no' ) );
		Functions\when( 'is_checkout' )->justReturn( true );
		$this->assertSame( '', $this->out( array( Buttons::class, 'checkout_card' ) ) );
		$this->assertStringContainsString( 'motored-google--login', $this->out( array( Buttons::class, 'login_form' ) ) );
	}

	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_shortcode_validates_the_redirect(): void {
		$this->ready();
		$own = Buttons::shortcode( array( 'label' => 'Entrar', 'redirect' => 'https://shop.test/cart/' ) );
		$this->assertStringContainsString( 'motored-google--shortcode', $own );
		$this->assertStringContainsString( '>Entrar<', $own );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( 'https://shop.test/cart/' ), $own );
		$this->assertStringNotContainsString( 'divider', $own );

		$foreign = Buttons::shortcode( array( 'redirect' => 'https://evil.test/' ) );
		$this->assertStringNotContainsString( 'evil.test', $foreign );
		$this->assertStringContainsString( 'redirect_to=' . rawurlencode( 'https://shop.test/mi-cuenta/?a=1' ), $foreign );
		$this->assertStringContainsString( 'Continue with Google', $foreign );
	}
}
