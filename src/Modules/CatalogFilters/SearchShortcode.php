<?php
/**
 * Storefront search shortcode [motored_buscador layout="tabs|split|smart|global" show="both|moto|size"].
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\MiGarage\GarageAssets;

defined( 'ABSPATH' ) || exit;

/**
 * Renders the tire search box (motorcycle + size cascades) or, with layout="smart", the search field that opens the
 * full-screen tire finder (contract 2.0).
 */
final class SearchShortcode {

	public const SHORTCODE = 'motored_buscador';

	/**
	 * Registers the shortcode (zero option reads or asset enqueues here).
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'render' ) );
	}

	/**
	 * Shortcode callback for [motored_buscador layout="tabs|split|smart|global" show="both|moto|size"].
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function render( $atts ): string {
		if ( ! Config::enabled() ) {
			return '';
		}
		$atts = shortcode_atts(
			array(
				'layout' => Config::default_layout(),
				'show'   => 'both',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);

		// Contract 2.0: the old smart="yes" tab is gone (the header finder replaced it); the attribute is ignored.
		$layout        = in_array( $atts['layout'], array( 'split', 'smart', 'global' ), true ) ? (string) $atts['layout'] : 'tabs';
		$compat_active = \Motored\Core\Modules\Compatibility\Config::enabled();
		$shop_url      = Config::shop_url();
		$uid           = 'motored-busc-' . wp_unique_id();

		// Contract 1.17: show="moto|size" renders only that search, without tabs;
		// "moto" falls back to "size" while the Compatibility module is off.
		$show = in_array( $atts['show'], array( 'moto', 'size' ), true ) ? (string) $atts['show'] : 'both';
		if ( 'moto' === $show && ! $compat_active ) {
			$show = 'size';
		}
		$with_moto = $compat_active && 'size' !== $show;
		$with_size = 'moto' !== $show;
		$with_tabs = 'tabs' === $layout && 'both' === $show;
		$size_wait = $with_tabs && $with_moto; // The size panel waits behind its tab.

		if ( 'global' === $layout ) {
			return self::render_global( $uid );
		}

		if ( 'smart' === $layout ) {
			return self::render_trigger( $uid );
		}

		if ( $compat_active ) {
			GarageAssets::enqueue();
		}
		if ( $with_moto ) {
			// "Search" on the motorcycle cascade continues in the tire finder (front / rear / kit step); where the
			// finder cannot mount (checkout, AJAX, after the footer) the cascade keeps going straight to the catalog.
			SearchFinder::mount();
		}
		StorefrontAssets::enqueue_search_js();

		ob_start();
		?>
		<section class="motored-search motored-search--<?php echo esc_attr( $layout ); ?>" data-motored-search data-layout="<?php echo esc_attr( $layout ); ?>" data-shop-url="<?php echo esc_url( $shop_url ); ?>">
			<?php if ( $with_tabs ) : ?>
				<div class="motored-search__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Search tires', 'motored-core' ); ?>">
					<?php if ( $with_moto ) : ?>
						<button type="button" role="tab" class="motored-search__tab is-active" id="<?php echo esc_attr( $uid ); ?>-t-moto" aria-selected="true" aria-controls="<?php echo esc_attr( $uid ); ?>-p-moto" data-tab="moto">
							<?php esc_html_e( 'By motorcycle', 'motored-core' ); ?>
						</button>
					<?php endif; ?>
					<button type="button" role="tab" class="motored-search__tab<?php echo $with_moto ? '' : ' is-active'; ?>" id="<?php echo esc_attr( $uid ); ?>-t-size" aria-selected="<?php echo $with_moto ? 'false' : 'true'; ?>" aria-controls="<?php echo esc_attr( $uid ); ?>-p-size" data-tab="size">
						<?php esc_html_e( 'By tire size', 'motored-core' ); ?>
					</button>
				</div>
			<?php endif; ?>

			<div class="motored-search__grid">
				<?php if ( $with_size ) : ?>
				<div class="motored-search__panel<?php echo $size_wait ? '' : ' is-active'; ?>" id="<?php echo esc_attr( $uid ); ?>-p-size"<?php echo $with_tabs ? ' role="tabpanel"' : ''; ?> data-panel="size"<?php echo $size_wait ? ' hidden' : ''; ?>>
					<h3 class="motored-search__title"><?php esc_html_e( 'Search tires by size', 'motored-core' ); ?></h3>
					<form class="motored-search__form" data-role="size-form">
						<div class="motored-search__fields">
							<div class="motored-search__field">
								<label for="<?php echo esc_attr( $uid ); ?>-w"><?php esc_html_e( 'Width', 'motored-core' ); ?></label>
								<select id="<?php echo esc_attr( $uid ); ?>-w" data-role="width">
									<option value=""><?php esc_html_e( 'Width', 'motored-core' ); ?></option>
								</select>
							</div>
							<div class="motored-search__field">
								<label for="<?php echo esc_attr( $uid ); ?>-p"><?php esc_html_e( 'Aspect ratio', 'motored-core' ); ?></label>
								<select id="<?php echo esc_attr( $uid ); ?>-p" data-role="profile">
									<option value=""><?php esc_html_e( 'Aspect ratio', 'motored-core' ); ?></option>
								</select>
							</div>
							<div class="motored-search__field">
								<label for="<?php echo esc_attr( $uid ); ?>-r"><?php esc_html_e( 'Rim', 'motored-core' ); ?></label>
								<select id="<?php echo esc_attr( $uid ); ?>-r" data-role="rim">
									<option value=""><?php esc_html_e( 'Rim', 'motored-core' ); ?></option>
								</select>
							</div>
						</div>
						<button type="submit" class="button motored-search__btn" data-role="size-submit" disabled>
							<?php esc_html_e( 'Search', 'motored-core' ); ?>
						</button>
						<p class="motored-search__msg" data-role="size-msg" aria-live="polite" hidden></p>
					</form>
				</div>
				<?php endif; ?>

				<?php if ( $with_moto ) : ?>
					<div class="motored-search__panel is-active" id="<?php echo esc_attr( $uid ); ?>-p-moto"<?php echo $with_tabs ? ' role="tabpanel"' : ''; ?> data-panel="moto">
						<h3 class="motored-search__title"><?php esc_html_e( 'Search tires by motorcycle', 'motored-core' ); ?></h3>
						<form class="motored-search__form" data-role="moto-form">
							<div class="motored-search__fields" data-role="moto-fields">
								<div class="motored-search__field">
									<label for="<?php echo esc_attr( $uid ); ?>-b"><?php esc_html_e( 'Brand', 'motored-core' ); ?></label>
									<select id="<?php echo esc_attr( $uid ); ?>-b" data-role="brand" required>
										<option value=""><?php esc_html_e( 'Select brand...', 'motored-core' ); ?></option>
									</select>
								</div>
								<div class="motored-search__field">
									<label for="<?php echo esc_attr( $uid ); ?>-m"><?php esc_html_e( 'Model', 'motored-core' ); ?></label>
									<select id="<?php echo esc_attr( $uid ); ?>-m" data-role="model" disabled required>
										<option value=""><?php esc_html_e( 'Select model...', 'motored-core' ); ?></option>
									</select>
								</div>
								<div class="motored-search__field">
									<label for="<?php echo esc_attr( $uid ); ?>-y"><?php esc_html_e( 'Year', 'motored-core' ); ?></label>
									<select id="<?php echo esc_attr( $uid ); ?>-y" data-role="year" disabled required>
										<option value=""><?php esc_html_e( 'Select year...', 'motored-core' ); ?></option>
									</select>
								</div>
								<div class="motored-search__field" data-role="variant-wrap" hidden>
									<label for="<?php echo esc_attr( $uid ); ?>-v"><?php esc_html_e( 'Version', 'motored-core' ); ?></label>
									<select id="<?php echo esc_attr( $uid ); ?>-v" data-role="variant">
										<option value=""><?php esc_html_e( 'Select version...', 'motored-core' ); ?></option>
									</select>
								</div>
							</div>
							<button type="submit" class="button motored-search__btn" data-role="moto-submit" disabled>
								<?php esc_html_e( 'Search', 'motored-core' ); ?>
							</button>
							<p class="motored-search__msg" data-role="moto-msg" aria-live="polite" hidden></p>
						</form>
					</div>
				<?php endif; ?>

			</div>
		</section>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The unified header form and its anchored suggestions. Without scripts the form goes to the product search.
	 *
	 * @param string $uid Unique ID prefix.
	 */
	private static function render_global( string $uid ): string {
		$enhanced = SearchFinder::mount( false );
		ob_start();
		?>
		<div class="motored-search motored-search--global"<?php echo $enhanced ? ' data-motored-global-search' : ''; ?>>
			<form class="motored-search__form motored-search__form--global" role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" data-finder-form>
				<input type="hidden" name="post_type" value="product" />
				<input type="hidden" name="motored_search_source" value="header" />
				<div class="motored-search__global-field" data-finder-field>
					<label class="screen-reader-text" for="<?php echo esc_attr( $uid ); ?>-q"><?php esc_html_e( 'Search tires, sizes or your motorcycle', 'motored-core' ); ?></label>
					<input id="<?php echo esc_attr( $uid ); ?>-q" class="motored-search__input" type="search" name="s" value="<?php echo esc_attr( get_search_query( false ) ); ?>" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" placeholder="<?php esc_attr_e( 'Search tires, sizes or your motorcycle', 'motored-core' ); ?>" data-finder-input />
					<?php if ( $enhanced ) : ?>
						<button type="button" class="motored-search__clear" data-finder-clear hidden aria-label="<?php esc_attr_e( 'Clear search', 'motored-core' ); ?>"><svg width="16" height="16" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3.5 3.5l9 9M12.5 3.5l-9 9"/></svg></button>
					<?php endif; ?>
					<button class="motored-search__submit" type="submit" aria-label="<?php esc_attr_e( 'Search', 'motored-core' ); ?>">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
					</button>
				</div>
			</form>
			<?php if ( $enhanced ) : ?>
				<div class="motored-search__dropdown" data-finder-panel hidden>
					<div class="motored-finder__chips" data-finder-chips hidden></div>
					<p class="motored-finder__label" id="<?php echo esc_attr( $uid ); ?>-label" data-finder-label hidden></p>
					<ul class="motored-finder__list" id="<?php echo esc_attr( $uid ); ?>-list" role="listbox" aria-label="<?php esc_attr_e( 'Options', 'motored-core' ); ?>" data-finder-list hidden></ul>
					<a class="motored-search__help" data-finder-help hidden></a>
				</div>
				<p class="screen-reader-text" role="status" data-finder-live></p>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * The header search field (layout="smart"): a plain WooCommerce product search form that, once the finder script
	 * runs, opens the full-screen tire finder instead of submitting. Without JS, or on checkout, it still searches.
	 *
	 * @param string $uid Unique id prefix.
	 */
	private static function render_trigger( string $uid ): string {
		$finder = SearchFinder::mount();
		ob_start();
		?>
		<div class="motored-search motored-search--smart" data-layout="smart"<?php echo $finder ? ' data-motored-search-open=""' : ''; ?>>
			<form class="motored-search__form motored-search__form--smart" role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>">
				<input type="hidden" name="post_type" value="product" />
				<div class="motored-search__smart-wrap">
					<span class="motored-search__icon" aria-hidden="true">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
					</span>
					<label class="screen-reader-text" for="<?php echo esc_attr( $uid ); ?>-q"><?php esc_html_e( 'Search by motorcycle, size or brand', 'motored-core' ); ?></label>
					<input id="<?php echo esc_attr( $uid ); ?>-q" class="motored-search__input" type="search" name="s" value="<?php echo esc_attr( get_search_query() ); ?>" autocomplete="off" placeholder="<?php esc_attr_e( 'Search by size (120/70-17), motorcycle or brand...', 'motored-core' ); ?>"<?php echo $finder ? ' aria-haspopup="dialog" aria-controls="' . esc_attr( SearchFinder::DIALOG_ID ) . '"' : ''; ?> />
				</div>
			</form>
		</div>
		<?php
		return (string) ob_get_clean();
	}
}
