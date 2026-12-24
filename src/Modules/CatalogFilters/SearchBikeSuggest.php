<?php
/**
 * Motorcycle suggestions on the product search page.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Api;
use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\Config as CompatConfig;
use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Support\SearchIntent;
use Motored\Core\Support\StorefrontAssets as SharedAssets;

defined( 'ABSPATH' ) || exit;

/**
 * "cubierta royal enfield interceptor" typed in the store search: above the grid (or in place of WooCommerce's "no
 * products" message) the shopper gets the motorcycles that text names, each linking to its page with the tires
 * that fit. Shown when the search found nothing, or when it answered through a named motorcycle. Contract 2.7:
 * `section.motored-search-bikes`. Costs nothing on other pages: one cached model index read on search pages only.
 */
final class SearchBikeSuggest {

	public const STYLE_HANDLE = 'motored-search-bikes';
	public const MAX_MODELS   = 4;

	/**
	 * The current request's suggestions (null until read).
	 *
	 * @var array{query:string,found:int,usage:string,models:list<array<string,mixed>>}|null
	 */
	private static ?array $current = null;

	/**
	 * Whether the block was printed in this request.
	 *
	 * @var bool
	 */
	private static bool $printed = false;

	/**
	 * Hooks the check after the main query ran (frontend only; no option read here).
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'prepare' ), 20 );
	}

	/**
	 * Hook: template_redirect. Queues the stylesheet and the two WooCommerce placements when there is something to show.
	 */
	public function prepare(): void {
		$current = self::current();
		if ( empty( $current['models'] ) && ( '' === $current['query'] || $current['found'] > 0 ) ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'woocommerce_before_shop_loop', array( self::class, 'render' ), 5 );
		add_action( 'woocommerce_no_products_found', array( self::class, 'render' ), 5 );
	}

	/**
	 * Resets the per-request state (unit tests).
	 */
	public static function reset(): void {
		self::$current = null;
		self::$printed = false;
	}

	/**
	 * Suggestions for the main product search of this request (also read by Analytics).
	 *
	 * @return array{query:string,found:int,usage:string,models:list<array<string,mixed>>}
	 */
	public static function current(): array {
		if ( null !== self::$current ) {
			return self::$current;
		}
		self::$current = array(
			'query'  => '',
			'found'  => 0,
			'usage'  => '',
			'models' => array(),
		);
		global $wp_query;
		if ( ! $wp_query instanceof \WP_Query || ! $wp_query->is_main_query() || ! $wp_query->is_search() ) {
			return self::$current;
		}
		if ( 'product' !== $wp_query->get( 'post_type' ) && 'product_query' !== $wp_query->get( 'wc_query' ) ) {
			return self::$current;
		}
		$raw = trim( (string) $wp_query->get( 's' ) );
		if ( strlen( $raw ) < 2 || ! Config::enabled() ) {
			return self::$current;
		}
		$found         = max( 0, (int) $wp_query->found_posts );
		$bike_hit      = ! empty( ProductSearch::bike_hits( $raw ) );
		self::$current = array(
			'query'  => $raw,
			'found'  => $found,
			'usage'  => SearchIntent::parse( $raw )['usage'],
			'models' => self::wanted( $raw, $found, $bike_hit ) && CompatConfig::enabled()
				? self::models_for( $raw, CatalogRepository::finder_model_index() )
				: array(),
		);
		return self::$current;
	}

	/**
	 * Whether a search deserves motorcycle suggestions: it found nothing, or it was answered through a motorcycle.
	 * Text with a tire size never does (the size already is the answer).
	 *
	 * @param string $raw      Raw query.
	 * @param int    $found    Products found.
	 * @param bool   $bike_hit The search matched a motorcycle's compatible tires.
	 */
	public static function wanted( string $raw, int $found, bool $bike_hit ): bool {
		if ( $found > 0 && ! $bike_hit ) {
			return false;
		}
		$pq = ProductSearch::analyze_query( $raw );
		return empty( $pq['sizes'] ) && empty( $pq['partials'] ) && 1 === preg_match( '/[a-z]/', SearchIntent::bike_text( $raw ) );
	}

	/**
	 * Motorcycle models named by a query (filler and riding style words aside), best first.
	 *
	 * @param string                                                                                            $raw   Raw query.
	 * @param list<array{b:string,m:string,cc:int,y:string,h:string,v:list<array{s:string,y:string,x:string}>}> $index Output of CatalogRepository::finder_model_index().
	 * @return list<array<string,mixed>>
	 */
	public static function models_for( string $raw, array $index ): array {
		$text = SearchIntent::bike_text( $raw );
		if ( '' === $text ) {
			return array();
		}
		// Each link targets a version slug. Never imply that the first version covers the whole family.
		$year    = preg_match( '/\b(?:19|20)\d{2}\b/', $raw, $match ) ? (int) $match[0] : 0;
		$choices = array();
		foreach ( RestController::find_models( $text, $index, self::MAX_MODELS )['models'] as $model ) {
			$versions = $model['versions'];
			$matching = array();
			if ( $year ) {
				foreach ( $versions as $version ) {
					$from = $version['year_from'];
					$to   = $version['year_to'] ? $version['year_to'] : max( $from, (int) gmdate( 'Y' ) );
					if ( $from > 0 && $from <= $year && $year <= $to ) {
						$matching[] = $version;
					}
				}
			}
			foreach ( $matching ? $matching : $versions as $version ) {
				$choices[] = array(
					'missing_year' => $year && ! $matching,
					'brand'        => $model['brand'],
					'model'        => trim( $model['model'] . ' ' . $version['variant'] ),
					'years'        => $version['years'],
					'versions'     => array( $version ),
				);
				if ( count( $choices ) >= self::MAX_MODELS ) {
					return $choices;
				}
			}
		}
		return $choices;
	}

	/**
	 * Hook: wp_enqueue_scripts. The small structural stylesheet, inlined.
	 */
	public static function enqueue(): void {
		wp_enqueue_style( self::STYLE_HANDLE, MOTORED_CORE_URL . 'assets/css/search-bikes.css', array(), \Motored\Core\Support\Assets::version( 'assets/css/search-bikes.css' ) );
		SharedAssets::inline_when_small( self::STYLE_HANDLE, 'assets/css/search-bikes.css' );
	}

	/**
	 * Hooks: woocommerce_before_shop_loop / woocommerce_no_products_found (priority 5). Printed once.
	 */
	public static function render(): void {
		$current = self::current();
		if ( self::$printed ) {
			return;
		}
		if ( 0 === $current['found'] ) {
			if ( '' === $current['query'] && empty( $current['models'] ) ) {
				return;
			}
			$profiles = array();
			if ( ! empty( $current['models'] ) && CompatConfig::enabled() ) {
				$slugs = array();
				foreach ( $current['models'] as $model ) {
					$slug = (string) ( $model['versions'][0]['slug'] ?? '' );
					if ( '' !== $slug ) {
						$slugs[] = $slug;
					}
				}
				if ( $slugs ) {
					$profiles = MatchEngine::bike_profile_many( $slugs );
				}
			}
			$combos   = FacetEngine::size_combinations( FacetEngine::snapshot(), true );
			$sizes    = self::suggested_sizes( $current['query'], $current['models'], $combos, $profiles );
			$whatsapp = Api::whatsapp_url();
			if ( empty( $current['models'] ) && empty( $sizes ) && '' === $whatsapp ) {
				return;
			}
			// Replace only the native notice for this loop. Keep other callbacks and later loops intact.
			if ( doing_action( 'woocommerce_no_products_found' ) && remove_action( 'woocommerce_no_products_found', 'wc_no_products_found', 10 ) ) {
				add_action( 'woocommerce_no_products_found', array( self::class, 'restore_notice' ), 11 );
			}
			self::$printed = true;
			echo self::html( $current['models'], false, $sizes, $whatsapp ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
			return;
		}
		if ( empty( $current['models'] ) ) {
			return;
		}
		self::$printed = true;
		echo self::html( $current['models'], true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
	}

	/** Restore WooCommerce's default notice after the search panel. */
	public static function restore_notice(): void {
		remove_action( 'woocommerce_no_products_found', array( self::class, 'restore_notice' ), 11 );
		add_action( 'woocommerce_no_products_found', 'wc_no_products_found', 10 );
	}

	/**
	 * Compatible or similar stocked tire sizes for a zero-result search.
	 *
	 * @param string                                                                                                       $raw      Raw search query.
	 * @param list<array<string,mixed>>                                                                                    $models   Matched motorcycles.
	 * @param list<array{w:string,wl:string,p:string|null,pl:string,r:string,rl:string,c:int,d:list<array<string,mixed>>}> $combos   Stocked size combinations.
	 * @param array<string,array<string,mixed>>                                                                            $profiles Optional MatchEngine::bike_profile_many() map keyed by slug.
	 * @return list<array{label:string,url:string,count:int}>
	 */
	public static function suggested_sizes( string $raw, array $models, array $combos, array $profiles = array() ): array {
		$out  = array();
		$seen = array();

		if ( ! empty( $models ) ) {
			$by_key = array();
			foreach ( $combos as $combo ) {
				$key = self::size_digits( self::combo_label( $combo ) );
				if ( '' !== $key && ! isset( $by_key[ $key ] ) ) {
					$by_key[ $key ] = $combo;
				}
			}
			foreach ( $models as $model ) {
				$slug    = (string) ( $model['versions'][0]['slug'] ?? '' );
				$profile = $profiles[ $slug ] ?? null;
				if ( ! is_array( $profile ) ) {
					continue;
				}
				foreach ( array( 'front', 'rear' ) as $axle ) {
					$axis = is_array( $profile[ $axle ] ?? null ) ? $profile[ $axle ] : array();
					foreach ( $axis as $canon => $entry ) {
						if ( ! is_array( $entry ) || TireSpecs::FIT_OEM !== ( $entry['type'] ?? '' ) ) {
							continue;
						}
						$desig = trim( (string) ( $entry['desig'] ?? $canon ) );
						$key   = self::size_digits( $desig );
						if ( '' === $desig || '' === $key || isset( $seen[ $key ] ) ) {
							continue;
						}
						$seen[ $key ] = true;
						if ( isset( $by_key[ $key ] ) ) {
							$combo = $by_key[ $key ];
							$out[] = array(
								'label' => $desig,
								'url'   => self::size_url( $combo ),
								'count' => (int) $combo['c'],
							);
						} else {
							$out[] = array(
								'label' => $desig,
								'url'   => add_query_arg(
									array(
										's'         => $desig,
										'post_type' => 'product',
									),
									home_url( '/' )
								),
								'count' => 0,
							);
						}
						if ( count( $out ) >= 4 ) {
							return $out;
						}
					}
				}
			}
			return $out;
		}

		$pq = ProductSearch::analyze_query( $raw );
		if ( ! empty( $pq['sizes'] ) ) {
			$parsed  = $pq['sizes'][0];
			$rim     = (int) ( $parsed['rim'] ?? 0 );
			$width   = (float) ( $parsed['width'] ?? 0 );
			$profile = (int) ( $parsed['profile'] ?? 0 );
			$matches = array();
			foreach ( $combos as $combo ) {
				if ( $rim > 0 && (int) $combo['rl'] !== $rim ) {
					continue;
				}
				$matches[] = array(
					'combo' => $combo,
					'dw'    => abs( (float) str_replace( ',', '.', $combo['wl'] ) - $width ),
					'dp'    => abs( (int) $combo['pl'] - $profile ),
					'c'     => (int) $combo['c'],
				);
			}
			usort(
				$matches,
				static function ( array $a, array $b ): int {
					if ( $a['dw'] !== $b['dw'] ) {
						return $a['dw'] <=> $b['dw'];
					}
					if ( $a['dp'] !== $b['dp'] ) {
						return $a['dp'] <=> $b['dp'];
					}
					return $b['c'] <=> $a['c'];
				}
			);
			foreach ( $matches as $match ) {
				$combo = $match['combo'];
				$label = self::combo_label( $combo );
				$key   = self::size_digits( $label );
				if ( '' === $key || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$out[]        = array(
					'label' => $label,
					'url'   => self::size_url( $combo ),
					'count' => (int) $combo['c'],
				);
				if ( count( $out ) >= 4 ) {
					return $out;
				}
			}
			return $out;
		}

		if ( ! empty( $pq['partials'] ) ) {
			$partial = (string) $pq['partials'][0];
			$matches = array();
			foreach ( $combos as $combo ) {
				$label = self::combo_label( $combo );
				if ( str_starts_with( $label, $partial ) ) {
					$matches[] = $combo;
				}
			}
			usort(
				$matches,
				static fn( array $a, array $b ): int => (int) $b['c'] <=> (int) $a['c']
			);
			foreach ( $matches as $combo ) {
				$label = self::combo_label( $combo );
				$key   = self::size_digits( $label );
				if ( '' === $key || isset( $seen[ $key ] ) ) {
					continue;
				}
				$seen[ $key ] = true;
				$out[]        = array(
					'label' => $label,
					'url'   => self::size_url( $combo ),
					'count' => (int) $combo['c'],
				);
				if ( count( $out ) >= 4 ) {
					return $out;
				}
			}
		}

		return $out;
	}

	/**
	 * Block markup (public BEM classes, contract 2.7 / 2.20).
	 *
	 * @param list<array<string,mixed>>                      $models       Output of models_for().
	 * @param bool                                           $has_results  The search also listed products.
	 * @param list<array{label:string,url:string,count:int}> $sizes        Compatible or similar stocked tire sizes.
	 * @param string                                         $whatsapp_url Configured WhatsApp URL (empty when hidden).
	 */
	public static function html( array $models, bool $has_results, array $sizes = array(), string $whatsapp_url = '' ): string {
		if ( ! empty( $models ) ) {
			$title = $has_results
				? __( 'Looking for tires for your motorcycle?', 'motored-core' )
				: __( 'We found these motorcycles', 'motored-core' );
			$lead  = $has_results
				? __( 'Choose it and we show you only the tires that fit it.', 'motored-core' )
				: __( 'No tire has that text. Choose your motorcycle to see the tires that fit it.', 'motored-core' );
			if ( ! in_array( false, array_column( $models, 'missing_year' ), true ) && ! empty( $models[0]['missing_year'] ) ) {
				$lead = __( 'We don’t have that year for this model. Which year is your motorcycle?', 'motored-core' );
			}
		} else {
			$title = __( 'We could not find tires for that search', 'motored-core' );
			$lead  = ! empty( $sizes )
				? __( 'Check these similar sizes in stock or write to us with your motorcycle model.', 'motored-core' )
				: __( 'Write to us with your motorcycle model or tire size and we will recommend the right option.', 'motored-core' );
		}
		$html  = '<section class="motored-search-bikes motored-search-bikes--' . ( $has_results ? 'results' : 'empty' ) . '" aria-labelledby="motored-search-bikes-title">';
		$html .= '<p class="motored-search-bikes__title" id="motored-search-bikes-title">' . esc_html( $title ) . '</p>';
		$html .= '<p class="motored-search-bikes__lead">' . esc_html( $lead ) . '</p>';
		if ( ! empty( $models ) ) {
			$html .= '<ul class="motored-search-bikes__list">';
			foreach ( $models as $model ) {
				$slug = (string) ( $model['versions'][0]['slug'] ?? '' );
				if ( '' === $slug ) {
					continue;
				}
				$html .= '<li class="motored-search-bikes__item"><a class="motored-search-bikes__link" href="' . esc_url( self::bike_url( $slug ) ) . '" data-moto="' . esc_attr( $slug ) . '">';
				$html .= '<span class="motored-search-bikes__name"><strong class="motored-search-bikes__brand">' . esc_html( (string) ( $model['brand'] ?? '' ) ) . '</strong> ' . esc_html( (string) ( $model['model'] ?? '' ) ) . '</span>';
				if ( '' !== (string) ( $model['years'] ?? '' ) ) {
					$html .= '<span class="motored-search-bikes__years">' . esc_html( (string) $model['years'] ) . '</span>';
				}
				$cta   = ! empty( $model['missing_year'] ) ? __( 'Check years and versions', 'motored-core' ) : __( 'See the tires that fit', 'motored-core' );
				$html .= '<span class="motored-search-bikes__cta">' . esc_html( $cta ) . '</span>';
				$html .= '</a></li>';
			}
			$html .= '</ul>';
		}
		if ( ! $has_results && ! empty( $sizes ) ) {
			$sizes_title = ! empty( $models )
				? __( 'Compatible sizes', 'motored-core' )
				: __( 'Similar sizes in stock', 'motored-core' );
			$html       .= '<div class="motored-search-bikes__sizes">';
			$html       .= '<p class="motored-search-bikes__sizes-title">' . esc_html( $sizes_title ) . '</p>';
			$html       .= '<ul class="motored-search-bikes__size-list">';
			foreach ( $sizes as $size ) {
				$html .= '<li class="motored-search-bikes__size-item"><a class="motored-search-bikes__size-link" href="' . esc_url( $size['url'] ) . '">' . esc_html( $size['label'] ) . '</a></li>';
			}
			$html .= '</ul></div>';
		}
		if ( ! $has_results && '' !== $whatsapp_url ) {
			$html .= '<p class="motored-search-bikes__help"><a class="motored-search-bikes__wa" href="' . esc_url( $whatsapp_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Ask us on WhatsApp', 'motored-core' ) . '</a></p>';
		}
		return $html . '</section>';
	}

	/**
	 * Formats a size combination row as a plain display label.
	 *
	 * @param array{w:string,wl:string,p:string|null,pl:string,r:string,rl:string,c:int,d:list<array<string,mixed>>} $combo Size combination.
	 */
	private static function combo_label( array $combo ): string {
		return '' !== $combo['pl'] ? $combo['wl'] . '/' . $combo['pl'] . '-' . $combo['rl'] : $combo['wl'] . '-' . $combo['rl'];
	}

	/**
	 * Strips construction letters and separators so "120/70ZR17" matches "120/70-17".
	 *
	 * @param string $label Size string.
	 */
	private static function size_digits( string $label ): string {
		return (string) preg_replace( '/[^0-9.]+/', '', $label );
	}

	/**
	 * Builds the catalog filter URL for a size combination row.
	 *
	 * @param array{w:string,wl:string,p:string|null,pl:string,r:string,rl:string,c:int,d:list<array<string,mixed>>} $combo Size combination.
	 */
	private static function size_url( array $combo ): string {
		$args = array(
			'filter_' . TireSpecs::ATTR_WIDTH     => $combo['w'],
			'query_type_' . TireSpecs::ATTR_WIDTH => 'or',
		);
		if ( null !== $combo['p'] && '' !== $combo['p'] ) {
			$args[ 'filter_' . TireSpecs::ATTR_PROFILE ]     = $combo['p'];
			$args[ 'query_type_' . TireSpecs::ATTR_PROFILE ] = 'or';
		}
		$args[ 'filter_' . TireSpecs::ATTR_RIM ]     = $combo['r'];
		$args[ 'query_type_' . TireSpecs::ATTR_RIM ] = 'or';
		return add_query_arg( $args, Config::shop_url() );
	}

	/**
	 * The motorcycle page, or the catalog filtered by the motorcycle when it has no page.
	 *
	 * @param string $slug Version slug.
	 */
	private static function bike_url( string $slug ): string {
		$page = apply_filters( 'motored_compat_bike_page_url', '', $slug );
		if ( is_string( $page ) && '' !== $page ) {
			return $page;
		}
		return add_query_arg( 'moto', rawurlencode( $slug ), Config::shop_url() );
	}
}
