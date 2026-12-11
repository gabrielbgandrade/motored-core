<?php
/**
 * Tests for the build-time CSS minifier.
 *
 * @package Motored\Core
 */

declare( strict_types=1 );

namespace Motored\Core\Tests\Unit\Build;

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 3 ) . '/bin/minify-css.php';

final class MinifyCssTest extends TestCase {

	public function test_comments_removed_but_license_kept(): void {
		$this->assertSame( 'a{color: red}', motored_minify_css( "/* x */ a { /* y */ color: red; } /* z */" ) );
		$this->assertSame( '/*! keep */ a{color: red}', motored_minify_css( "/*! keep */\na { color: red; }" ) );
	}

	public function test_strings_are_untouched(): void {
		$css = 'a::before{content:"/* not a comment { */  ";}';
		$this->assertSame( 'a::before{content:"/* not a comment { */  "}', motored_minify_css( $css ) );
	}

	public function test_url_data_uri_is_untouched(): void {
		$css = "a { background: url(data:image/svg+xml;utf8,<svg  xmlns='x' d='M0  0 {}'/>) no-repeat; }";
		$this->assertSame( "a{background: url(data:image/svg+xml;utf8,<svg  xmlns='x' d='M0  0 {}'/>) no-repeat}", motored_minify_css( $css ) );
	}

	public function test_descendant_and_combinators_keep_spaces(): void {
		$this->assertSame( '.a :focus-visible{outline: 0}', motored_minify_css( ".a  :focus-visible {\n outline: 0;\n}" ) );
		$this->assertSame( '.a > .b{x: y}', motored_minify_css( '.a > .b { x: y; }' ) );
		$this->assertSame( '.a + .b,.c{x: y}', motored_minify_css( '.a + .b, .c { x: y }' ) );
	}

	public function test_math_functions_keep_operator_spaces(): void {
		$this->assertSame( 'a{width: calc(100% - 2rem)}', motored_minify_css( 'a { width: calc(100% - 2rem); }' ) );
		$this->assertSame( 'a{width:clamp(1rem, 2vw + 1px, 3rem)}', motored_minify_css( 'a{width:clamp(1rem, 2vw + 1px, 3rem);}' ) );
	}

	public function test_media_and_supports_stay_valid(): void {
		$css = "@media (max-width: 549px) and (prefers-reduced-motion: reduce) {\n  .a { x: y; }\n}";
		$this->assertSame( '@media (max-width: 549px) and (prefers-reduced-motion: reduce){.a{x: y}}', motored_minify_css( $css ) );
		$css = "@supports (display: grid) {\n @supports not (color: color-mix(in srgb, red, blue)) {\n .a { x: y; }\n }\n}";
		$this->assertSame( '@supports (display: grid){@supports not (color: color-mix(in srgb, red, blue)){.a{x: y}}}', motored_minify_css( $css ) );
	}

	public function test_custom_properties_and_important(): void {
		$this->assertSame( ':where(:root){--x: 1px}', motored_minify_css( ':where(:root) { --x: 1px; }' ) );
		$css = ".a { --motored-fd-line: color-mix(in srgb, var(--a) 28%, transparent); color: red !important; }";
		$this->assertSame( '.a{--motored-fd-line: color-mix(in srgb, var(--a) 28%, transparent);color: red !important}', motored_minify_css( $css ) );
	}

	public function test_real_stylesheets_stay_balanced(): void {
		$files = glob( dirname( __DIR__, 3 ) . '/assets/css/*.css' );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$src = (string) file_get_contents( $file );
			$min = motored_minify_css( $src );
			$a   = motored_css_balance( $src );
			$b   = motored_css_balance( $min );
			$this->assertSame( $a['open'], $b['open'], basename( $file ) );
			$this->assertSame( $b['open'], $b['close'], basename( $file ) );
			$this->assertSame( $b['popen'], $b['pclose'], basename( $file ) );
			$this->assertLessThanOrEqual( strlen( $src ), strlen( $min ), basename( $file ) );
		}
	}
}
