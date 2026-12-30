<?php
namespace Motored\Core\Tests\Unit\Support;

use Motored\Core\Api;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Guard of the engine/skin contract (docs/THEME-CONTRACT.md, AGENTS.md rule 9).
 *
 * The plugin owns structure and behavior; the theme owns the look. Storefront CSS may only reach visual
 * values through --motored-* tokens (literals only as var() fallbacks), never uses !important, and no
 * storefront asset or PHP class knows a theme. Breaking this is what made plugin and theme overwrite each other.
 */
final class ThemeContractTest extends TestCase {

	/**
	 * Plugin root directory.
	 */
	private function root(): string {
		return dirname( __DIR__, 3 );
	}

	/**
	 * Storefront stylesheets (admin CSS has its own guard).
	 *
	 * @return list<string>
	 */
	private function storefront_css(): array {
		$files = array_values( array_filter( (array) glob( $this->root() . '/assets/css/*.css' ), 'is_string' ) );
		$this->assertGreaterThanOrEqual( 3, count( $files ), 'storefront stylesheets were found' );
		return $files;
	}

	/**
	 * CSS without comments.
	 *
	 * @param string $file Path.
	 */
	private function css( string $file ): string {
		return (string) preg_replace( '#/\*.*?\*/#s', '', (string) file_get_contents( $file ) );
	}

	public function test_storefront_css_never_uses_important(): void {
		foreach ( $this->storefront_css() as $file ) {
			$this->assertStringNotContainsString( '!important', $this->css( $file ), basename( $file ) . ': win with specificity, or leave the look to the theme' );
		}
	}

	public function test_storefront_css_reads_no_theme_tokens_or_selectors(): void {
		foreach ( $this->storefront_css() as $file ) {
			$this->assertDoesNotMatchRegularExpression(
				'/--mt-|flatsome|storefront-|\.mfp-|#search-lightbox|\.header\b|\.nav-dropdown/i',
				$this->css( $file ),
				basename( $file ) . ': theme tokens and selectors belong to the theme'
			);
		}
	}

	public function test_color_literals_are_only_token_fallbacks(): void {
		foreach ( $this->storefront_css() as $file ) {
			preg_match_all( '/(--?[a-z][a-z0-9-]*|[a-z][a-z-]*)\s*:\s*([^;{}]+)(?=[;}])/i', $this->css( $file ), $decls, PREG_SET_ORDER );
			$this->assertNotEmpty( $decls, basename( $file ) . ': declarations were parsed' );
			foreach ( $decls as $decl ) {
				$value = $decl[2];
				if ( ! preg_match_all( '/#[0-9a-f]{3,8}\b|\b(?:rgba?|hsla?)\(/i', $value, $hits, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				foreach ( $hits[0] as $hit ) {
					$before = substr( $value, 0, (int) $hit[1] );
					$this->assertMatchesRegularExpression(
						'/var\(\s*--motored-[a-z0-9-]+\s*,/',
						$before,
						basename( $file ) . ": '{$decl[1]}: " . trim( $value ) . "' hard-codes a color; read a --motored-* token"
					);
				}
			}
		}
	}

	public function test_storefront_js_never_calls_theme_code(): void {
		$files = array_values( array_filter( (array) glob( $this->root() . '/assets/js/*.js' ), 'is_string' ) );
		$this->assertNotEmpty( $files );
		foreach ( $files as $file ) {
			$code = (string) preg_replace( '#/\*.*?\*/|^\s*//.*$#sm', '', (string) file_get_contents( $file ) );
			$this->assertDoesNotMatchRegularExpression( '/Flatsome|flatsome|magnificPopup|\.mfp-/', $code, basename( $file ) . ': dispatch a motored:* event and let the theme react' );
		}
	}

	public function test_php_never_names_a_theme(): void {
		$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->root() . '/src', \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $it as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}
			$this->assertDoesNotMatchRegularExpression( '/flatsome|get_template_directory|get_stylesheet_directory_uri/i', (string) file_get_contents( $file->getPathname() ), $file->getFilename() );
		}
	}

	public function test_contract_version_is_documented(): void {
		$doc = (string) file_get_contents( $this->root() . '/docs/THEME-CONTRACT.md' );
		$this->assertStringContainsString( 'Contract version: **' . Api::CONTRACT . '**', $doc );
		$this->assertTrue( Api::supports( (string) strtok( Api::CONTRACT, '.' ) ) );
		$this->assertFalse( Api::supports( '0' ) );
		$this->assertStringContainsString( 'Api::search_finder()', $doc, '2.3 finder mount API is documented' );
		$this->assertTrue( method_exists( Api::class, 'search_finder' ) );
		$this->assertStringContainsString( 'Google sign-in (2.4)', $doc, '2.4 Google sign-in surface is documented' );
		$this->assertStringContainsString( '[motored_google_login]', $doc );
		$this->assertStringContainsString( 'Compatibility slot (2.5)', $doc );
		$this->assertStringContainsString( 'Api::product_title( $product )', $doc, '2.6 display name API is documented' );
		$this->assertTrue( method_exists( Api::class, 'product_title' ) );
		$this->assertStringContainsString( 'Search page motorcycle suggestions (2.7)', $doc, '2.7 search suggestions are documented' );
		$this->assertStringContainsString( 'Admin experience menu items (2.8; additive priority support in 2.9)', $doc, 'admin menu extension is documented as additive' );
		$this->assertStringContainsString( "'motored_admin_experience_menu_items'", $doc );
		$this->assertStringContainsString( 'shortLabel', $doc, '2.13 garage shortLabel is documented' );
		$this->assertStringContainsString( 'style', $doc, '2.14 garage style is documented' );
		$this->assertStringContainsString( 'motored-filters-expanded', $doc, '2.15 filter groups are documented' );
		$this->assertStringContainsString( 'Global search (2.17)', $doc );
		$this->assertStringContainsString( 'Global search clear control (2.18)', $doc );
		$this->assertStringContainsString( 'Stories card carousel (2.19)', $doc );
		$this->assertStringContainsString( 'Storefront audit fixes (2.20)', $doc );
		$this->assertStringContainsString( 'Checkout API payment plans (2.22)', $doc );
		$this->assertStringContainsString( 'Shipping promise, free-shipping progress bar and checkout clarity (2.23)', $doc );
		$this->assertStringContainsString( 'motored-catalog-compact-actions', $doc );
		$this->assertSame( '2.26', Api::CONTRACT );
	}

	/**
	 * The store theme states which contract major it implements (its docs/MOTORED-CONTRACT.md). When the theme
	 * sits next to the plugin (the Studio site), both sides must agree, so a contract change cannot land on one
	 * side only. Skipped when the plugin is checked out alone (CI, zip build).
	 */
	public function test_paired_theme_implements_the_same_contract_major(): void {
		$theme_side = dirname( $this->root(), 2 ) . '/themes/flatsome/docs/MOTORED-CONTRACT.md';
		if ( ! is_file( $theme_side ) ) {
			$this->markTestSkipped( 'Store theme not found next to the plugin.' );
		}
		$this->assertMatchesRegularExpression( '/Implements contract version: \*\*(\d+)\*\*/', (string) file_get_contents( $theme_side ), 'theme side states its contract major' );
		preg_match( '/Implements contract version: \*\*(\d+)\*\*/', (string) file_get_contents( $theme_side ), $m );
		$this->assertTrue( Api::supports( $m[1] ), 'theme implements contract ' . $m[1] . ', plugin is ' . Api::CONTRACT . ': update both sides together' );
	}
}
