<?php
/**
 * Shared tire finder assets and the standalone motorcycle/size dialog.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Api;
use Motored\Core\Integration\WooCommerce\ShippingHooks;
use Motored\Core\Modules\Compatibility\AttributeInstaller;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\MiGarage\GarageAssets;
use Motored\Core\Support\StorefrontAssets as SharedAssets;

defined( 'ABSPATH' ) || exit;

/**
 * The global field and standalone dialog share one deferred script and the finder services. The footer
 * dialog mounts only when a standalone caller needs it. Its stylesheet loads on demand. Checkout uses
 * the native product search form. Data comes from the ranked product preview, the cached motorcycle
 * and size lookups, and the selected motorcycle's catalog counts. Requests omit cookies to allow HTTP caching.
 */
final class SearchFinder {

	public const TRIGGER       = 'motored_search_trigger';
	public const DIALOG_ID     = 'motored-finder';
	public const STYLE_HANDLE  = 'motored-finder-trigger';
	public const SCRIPT_HANDLE = 'motored-finder';

	/**
	 * Whether the assets and the footer dialog are queued in this request.
	 *
	 * @var bool
	 */
	private static bool $mounted = false;

	/**
	 * Whether the standalone dialog is queued for this request.
	 *
	 * @var bool
	 */
	private static bool $dialog_mounted = false;

	/**
	 * Hooks the theme trigger (no option reads, no enqueues).
	 */
	public function register(): void {
		add_action( self::TRIGGER, array( $this, 'trigger' ), 10, 0 );
	}

	/**
	 * `do_action( 'motored_search_trigger' )`: a theme renders its own `[data-motored-search-open]` element.
	 */
	public function trigger(): void {
		self::mount();
	}

	/**
	 * Queues the shared assets and, if requested, the standalone dialog once.
	 *
	 * @param bool $dialog Whether this caller needs a standalone dialog.
	 */
	public static function mount( bool $dialog = true ): bool {
		if ( self::$mounted && ( ! $dialog || self::$dialog_mounted ) ) {
			return true;
		}
		if ( ! Config::enabled() || ShippingHooks::is_checkout() || wp_doing_ajax() || did_action( 'wp_footer' ) ) {
			return false;
		}
		if ( $dialog ) {
			self::$dialog_mounted = true;
			add_action( 'wp_footer', array( self::class, 'render_dialog' ), 20 );
		}
		if ( self::$mounted ) {
			return true;
		}
		self::$mounted = true;
		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/search-trigger.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/search-trigger.css' ) );
		SharedAssets::inline_when_small( self::STYLE_HANDLE, 'assets/css/search-trigger.css' );
		if ( \Motored\Core\Modules\Compatibility\Config::enabled() ) {
			GarageAssets::enqueue();
		}
		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MOTORED_CORE_URL . 'assets/js/search-finder.js',
			array(),
			\Motored\Core\Support\Assets::version( 'assets/js/search-finder.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
		wp_add_inline_script( self::SCRIPT_HANDLE, 'window.motoredFinderCfg=' . wp_json_encode( self::config() ) . ';', 'before' );
		return true;
	}

	/**
	 * Resets the per-request guard (unit tests).
	 */
	public static function reset(): void {
		self::$mounted        = false;
		self::$dialog_mounted = false;
	}

	/**
	 * Script settings: endpoints, catalog query keys and the strings the script composes. Page-cache safe.
	 *
	 * @return array<string,mixed>
	 */
	public static function config(): array {
		$constructions = AttributeInstaller::fixed_term_sets()[ TireSpecs::ATTR_CONSTRUCTION ] ?? array();
		return array(
			'bikes'       => \Motored\Core\Modules\Compatibility\Config::enabled() ? rest_url( RestController::NAMESPACE . '/finder/bikes' ) : '',
			'bike'        => rest_url( RestController::NAMESPACE . '/compat/bike/' ),
			'sizes'       => rest_url( RestController::NAMESPACE . '/filters/sizes' ),
			'products'    => rest_url( RestController::NAMESPACE . '/finder/products' ),
			'help'        => esc_url_raw( Api::whatsapp_url() ),
			'css'         => \Motored\Core\Support\Assets::versioned_url( 'assets/css/search-finder.css' ),
			'shop'        => Config::shop_url(),
			'home'        => home_url( '/' ),
			'brandParam'  => 'product_brand',
			'attrs'       => array(
				'w' => TireSpecs::ATTR_WIDTH,
				'p' => TireSpecs::ATTR_PROFILE,
				'r' => TireSpecs::ATTR_RIM,
				'k' => TireSpecs::ATTR_CONSTRUCTION,
				'u' => TireSpecs::ATTR_USAGE,
			),
			'kinds'       => $constructions,
			// Riding style and filler vocabulary shared with the catalog search (Support\SearchIntent).
			'intent'      => \Motored\Core\Support\SearchIntent::client_config(),
			'usageSlugs'  => \Motored\Core\Support\SearchIntent::USAGE_SLUGS,
			'events'      => \Motored\Core\Modules\Compatibility\Config::analytics_events(),
			'inStockOnly' => Config::only_in_stock(),
			'i18n'        => array(
				'globalSuggestions'           => __( 'Suggestions', 'motored-core' ),
				'globalMotos'                 => __( 'Motorcycles', 'motored-core' ),
				'globalSizes'                 => __( 'Sizes', 'motored-core' ),
				'globalProducts'              => __( 'Products', 'motored-core' ),
				'globalAvailableSizes'        => __( 'Available tire sizes', 'motored-core' ),
				'globalBikeSizes'             => __( 'Your motorcycle sizes', 'motored-core' ),
				'globalChooseBike'            => __( 'Choose your motorcycle', 'motored-core' ),
				/* translators: %s: motorcycle label. */
				'globalCompatibleProducts'    => __( 'Compatible with %s', 'motored-core' ),
				'globalCategories'            => __( 'Brands and categories', 'motored-core' ),
				'globalRecent'                => __( 'Recent searches', 'motored-core' ),
				'globalAll'                   => __( 'See all results', 'motored-core' ),
				'globalEmpty'                 => __( 'Search for tires by model, size or brand.', 'motored-core' ),
				'globalPlaceholderMoto'       => __( 'Type your motorcycle model. E.g.: Kawasaki Z400', 'motored-core' ),
				'globalPlaceholderSize'       => __( 'Type your tire size. E.g.: 110/70-17', 'motored-core' ),
				'globalPlaceholderMotoMobile' => __( 'Type the model. E.g.: Z400', 'motored-core' ),
				'globalPlaceholderSizeMobile' => __( 'Type the size. E.g.: 110/70-17', 'motored-core' ),
				'globalMotoEmpty'             => __( 'Type your motorcycle brand or model and pick it from the list.', 'motored-core' ),
				'globalSizeGuide'             => __( '110/70-17: width 110 mm · aspect ratio 70 % · rim 17″', 'motored-core' ),
				'globalNoResults'             => __( 'We found no suggestions. Try a different brand, model or size.', 'motored-core' ),
				'globalHelp'                  => __( 'Ask us on WhatsApp', 'motored-core' ),
				'globalSimilarSizes'          => __( 'Similar sizes in stock', 'motored-core' ),
				'oemSize'                     => __( 'Original size', 'motored-core' ),
				'globalClear'                 => __( 'Clear search', 'motored-core' ),
				'pickBike'                    => __( 'Choose the brand or model of your motorcycle', 'motored-core' ),
				'bikeHint'                    => __( 'For example: Honda CB 190R, Yamaha FZ 25 or Benelli TRK 251', 'motored-core' ),
				'noBikes'                     => __( 'We could not find that motorcycle', 'motored-core' ),
				'yourBike'                    => __( 'Your motorcycle', 'motored-core' ),
				'myGarage'                    => __( 'My Garage', 'motored-core' ),
				'lastSearch'                  => __( 'Last search', 'motored-core' ),
				/* translators: %s: motorcycle label. */
				'removeGarage'                => __( 'Remove %s from My Garage', 'motored-core' ),
				'clearLast'                   => __( 'Clear last search', 'motored-core' ),
				'missingYear'                 => __( 'We don’t have that year for this model. Which year is your motorcycle?', 'motored-core' ),
				'pickYear'                    => __( 'Which year is your motorcycle?', 'motored-core' ),
				'pickVersion'                 => __( 'Which version is your motorcycle?', 'motored-core' ),
				'pickPos'                     => __( 'Which tires are you looking for?', 'motored-core' ),
				'posFront'                    => __( 'Front', 'motored-core' ),
				'posRear'                     => __( 'Rear', 'motored-core' ),
				'posKit'                      => __( 'Front and rear (kit)', 'motored-core' ),
				'posKitFull'                  => __( 'Complete kit', 'motored-core' ),
				'kit'                         => __( 'Kit', 'motored-core' ),
				'pickKit'                     => __( 'Choose your front + rear kit', 'motored-core' ),
				'noKits'                      => __( 'We could not find a kit with those sizes', 'motored-core' ),
				'brand'                       => __( 'Brand', 'motored-core' ),
				'model'                       => __( 'Model', 'motored-core' ),
				'year'                        => __( 'Year', 'motored-core' ),
				/* translators: %s: what the chip removes, e.g. "Brand: Honda". */
				'remove'                      => __( 'Remove %s', 'motored-core' ),
				'moto'                        => __( 'Motorcycle', 'motored-core' ),
				'size'                        => __( 'Tire size', 'motored-core' ),
				'rim'                         => __( 'Rim', 'motored-core' ),
				'tireOne'                     => __( '1 tire', 'motored-core' ),
				/* translators: %d: number of tires. */
				'tireMany'                    => __( '%d tires', 'motored-core' ),
				'tireOneInStock'              => __( '1 tire in stock', 'motored-core' ),
				/* translators: %d: number of tires in stock. */
				'tireManyInStock'             => __( '%d tires in stock', 'motored-core' ),
				'kitOne'                      => __( '1 kit', 'motored-core' ),
				/* translators: %d: number of kits. */
				'kitMany'                     => __( '%d kits', 'motored-core' ),
				'kitOneInStock'               => __( '1 kit in stock', 'motored-core' ),
				/* translators: %d: number of kits in stock. */
				'kitManyInStock'              => __( '%d kits in stock', 'motored-core' ),
				'outOfStock'                  => __( 'Out of stock', 'motored-core' ),
				/* translators: %s: available model years when the typed year is missing. */
				'confirmYear'                 => __( '%s · Confirm year', 'motored-core' ),
				'noMatch'                     => __( 'We have no tires in stock for this search yet.', 'motored-core' ),
				'bikePage'                    => __( 'See the motorcycle page', 'motored-core' ),
				'pickSize'                    => __( 'Choose your tire size', 'motored-core' ),
				'topSizes'                    => __( 'Most searched sizes', 'motored-core' ),
				'noSizes'                     => __( 'We could not find that size', 'motored-core' ),
				/* translators: %s: rim diameter in inches. */
				'rimAll'                      => __( 'Rim %s: all sizes', 'motored-core' ),
				/* translators: %s: the typed search. */
				'searchAll'                   => __( 'Search "%s" in the whole catalog', 'motored-core' ),
				'pickBrand'                   => __( 'Tire brands', 'motored-core' ),
				'pickUsage'                   => __( 'Tire type', 'motored-core' ),
				'usageDual'                   => __( 'Dual-purpose tires (mixed)', 'motored-core' ),
				'usageKnobby'                 => __( 'Knobby tires (off-road)', 'motored-core' ),
				'options'                     => __( 'Options', 'motored-core' ),
				'tryAgain'                    => __( 'Try again', 'motored-core' ),
				'loading'                     => __( 'Loading...', 'motored-core' ),
				'error'                       => __( 'Could not load options. Please try again.', 'motored-core' ),
				'oneResult'                   => __( 'One option available.', 'motored-core' ),
				/* translators: %d: number of options in the list. */
				'results'                     => __( '%d options. Use the up and down arrows to browse.', 'motored-core' ),
			),
		);
	}

	/**
	 * Footer `<dialog>`; the script fills the list, chips and result. Hook: wp_footer.
	 */
	public static function render_dialog(): void {
		$moto = \Motored\Core\Modules\Compatibility\Config::enabled();
		$logo = (string) apply_filters( 'motored_finder_logo', '' );
		$id   = self::DIALOG_ID;
		?>
		<dialog id="<?php echo esc_attr( $id ); ?>" class="motored-finder" aria-labelledby="<?php echo esc_attr( $id ); ?>-title" data-motored-finder>
			<div class="motored-finder__inner">
				<div class="motored-finder__top">
					<?php if ( '' !== $logo ) : ?>
						<img class="motored-finder__logo" src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( get_bloginfo( 'name' ) ); ?>" decoding="async" />
					<?php endif; ?>
					<p class="motored-finder__title<?php echo '' !== $logo ? ' screen-reader-text' : ''; ?>" id="<?php echo esc_attr( $id ); ?>-title"><?php esc_html_e( 'Find your tires', 'motored-core' ); ?></p>
					<form method="dialog" class="motored-finder__dismiss">
						<button type="submit" class="motored-finder__x" aria-label="<?php esc_attr_e( 'Close', 'motored-core' ); ?>"><?php echo SharedAssets::CLOSE_ICON; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG constant. ?></button>
					</form>
				</div>
				<div class="motored-finder__tabs" role="tablist" aria-label="<?php esc_attr_e( 'Search by', 'motored-core' ); ?>">
					<?php if ( $moto ) : ?>
						<button type="button" role="tab" class="motored-finder__tab is-active" id="<?php echo esc_attr( $id ); ?>-tab-moto" aria-selected="true" aria-controls="<?php echo esc_attr( $id ); ?>-body" data-finder-tab="moto"><?php echo self::icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'Motorcycle', 'motored-core' ); ?></button>
					<?php endif; ?>
					<button type="button" role="tab" class="motored-finder__tab<?php echo $moto ? '' : ' is-active'; ?>" id="<?php echo esc_attr( $id ); ?>-tab-size" aria-selected="<?php echo $moto ? 'false' : 'true'; ?>" aria-controls="<?php echo esc_attr( $id ); ?>-body" data-finder-tab="size"><?php echo self::icon(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><?php esc_html_e( 'Tire size', 'motored-core' ); ?></button>
				</div>
				<form class="motored-finder__form" role="search" method="get" action="<?php echo esc_url( home_url( '/' ) ); ?>" data-finder-form>
					<input type="hidden" name="post_type" value="product" />
					<label class="screen-reader-text" for="<?php echo esc_attr( $id ); ?>-q"><?php esc_html_e( 'Search by motorcycle, size or brand', 'motored-core' ); ?></label>
					<div class="motored-finder__field" data-finder-field>
						<span class="motored-finder__placeholder" aria-hidden="true" data-finder-placeholder></span>
						<input id="<?php echo esc_attr( $id ); ?>-q" class="motored-finder__input" type="search" name="s" autocomplete="off" autocapitalize="off" spellcheck="false" enterkeyhint="search" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="<?php echo esc_attr( $id ); ?>-list" data-finder-input data-moto="<?php esc_attr_e( "Type your motorcycle's brand or model", 'motored-core' ); ?>" data-size="<?php esc_attr_e( 'Type your tire size, e.g. 120/70-17', 'motored-core' ); ?>" />
					</div>
				</form>
				<div class="motored-finder__body" id="<?php echo esc_attr( $id ); ?>-body" role="tabpanel" aria-labelledby="<?php echo esc_attr( $id ); ?>-tab-<?php echo $moto ? 'moto' : 'size'; ?>">
					<div class="motored-finder__chips" data-finder-chips hidden></div>
					<p class="motored-finder__label" id="<?php echo esc_attr( $id ); ?>-label" data-finder-label hidden></p>
					<span class="motored-finder__loading" aria-hidden="true" data-finder-loading></span>
					<ul class="motored-finder__list" id="<?php echo esc_attr( $id ); ?>-list" role="listbox" aria-labelledby="<?php echo esc_attr( $id ); ?>-label" data-finder-list hidden></ul>
					<p class="screen-reader-text" aria-live="polite" data-finder-live></p>
				</div>
			</div>
		</dialog>
		<?php
	}

	/**
	 * Small magnifier shown on the active tab.
	 */
	private static function icon(): string {
		return '<svg class="motored-finder__tab-icon" viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="6.5" fill="none" stroke="currentColor" stroke-width="2.4"/><path d="m16 16 4.5 4.5" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"/></svg>';
	}
}
