<?php
/**
 * Shared WordPress stubs of the Google sign-in storefront tests.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\Config;

trait StorefrontStubs {

	/**
	 * Module configured and on. Call only in a separate process: it defines the wp-config constants.
	 *
	 * @param array<string,string> $settings Option overrides.
	 */
	protected function ready( array $settings = array() ): void {
		$this->fake_storage();
		if ( ! defined( Config::CONSTANT_ID ) ) {
			define( Config::CONSTANT_ID, 'client-id.apps.googleusercontent.com' );
		}
		if ( ! defined( Config::CONSTANT_SECRET ) ) {
			define( Config::CONSTANT_SECRET, 'client-secret' );
		}
		$this->options['motored_google_login'] = $settings + array(
			'enabled'       => 'yes',
			'checkout_card' => 'yes',
		);
		$this->web();
	}

	/**
	 * Request, URL and escaping stubs.
	 */
	protected function web(): void {
		Functions\stubTranslationFunctions();
		Functions\stubEscapeFunctions();
		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'is_checkout' )->justReturn( false );
		Functions\when( 'is_wc_endpoint_url' )->justReturn( false );
		Functions\when( 'rest_url' )->alias( static fn( string $path = '' ): string => 'https://shop.test/wp-json/' . $path );
		Functions\when( 'add_query_arg' )->alias(
			static fn( string $key, string $value, string $url ): string => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $key . '=' . $value
		);
		Functions\when( 'remove_query_arg' )->alias(
			static function ( $key, string $url ): string {
				foreach ( (array) $key as $one ) {
					$url = rtrim( (string) preg_replace( '/([?&])' . preg_quote( $one, '/' ) . '=[^&]*&?/', '$1', $url ), '?&' );
				}
				return $url;
			}
		);
		Functions\when( 'home_url' )->alias( static fn( string $path = '' ): string => 'https://shop.test' . $path );
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'wp_parse_url' )->alias( 'parse_url' );
		Functions\when( 'esc_url_raw' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'shortcode_atts' )->alias( static fn( array $pairs, array $atts ): array => array_merge( $pairs, array_intersect_key( $atts, $pairs ) ) );
		Functions\when( 'wp_validate_redirect' )->alias( static fn( string $url, string $fallback = '' ): string => str_starts_with( $url, 'https://shop.test' ) ? $url : $fallback );
		Functions\when( 'wc_get_checkout_url' )->justReturn( 'https://shop.test/checkout/' );
		Functions\when( 'wc_get_page_permalink' )->alias( static fn( string $page = '' ): string => 'https://shop.test/' . ( 'myaccount' === $page ? 'mi-cuenta/' : $page . '/' ) );
		Functions\when( 'wp_style_is' )->justReturn( false );
		Functions\when( 'wp_enqueue_style' )->justReturn( null );
		$_SERVER['REQUEST_URI'] = '/mi-cuenta/?a=1&motored_google=failed';
	}
}
