<?php
/**
 * Sidebar faceted filters renderer ([motored_filtros] shortcode & FilterWidget body).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\ProductIndexRepository;
use Motored\Core\Modules\Compatibility\SizeParser;
use Motored\Core\Modules\Compatibility\TireSpecs;

defined( 'ABSPATH' ) || exit;

/**
 * Renders active filter chips, 11 collapsible disjunctive facet sections with real anchor links
 * (works 100% without JS), mobile Apply button and a "Clear all" link; plus the quick bar (layout="quick").
 */
final class FilterRenderer {

	public const SHORTCODE = 'motored_filtros';

	/**
	 * Monotonic counter for unique kit-size control IDs within a request.
	 *
	 * @var int
	 */
	private static int $kit_uid = 0;

	/**
	 * Per-request memoized facet contexts keyed by normalized REQUEST_URI.
	 *
	 * @var array<string,array<string,mixed>|null>
	 */
	private static array $ctx_memo = array();

	/**
	 * Resets per-request memoized context (tests and long-running workers).
	 */
	public static function reset(): void {
		self::$ctx_memo = array();
		self::$kit_uid  = 0;
	}

	/**
	 * Registers the [motored_filtros] shortcode (zero option reads or asset enqueues here).
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
	}

	/**
	 * Shortcode callback for [motored_filtros] (layout="sidebar" default, layout="quick" for the bar above the grid,
	 * 2.12 layout="positions" / "usage" for the position and riding style bars).
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'title'  => __( 'Filters', 'motored-core' ),
				'layout' => 'sidebar',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		if ( 'quick' === $atts['layout'] ) {
			return self::render_quick();
		}
		if ( 'positions' === $atts['layout'] ) {
			return self::render_positions();
		}
		if ( 'usage' === $atts['layout'] ) {
			return self::render_usage();
		}
		$title = is_string( $atts['title'] ) ? $atts['title'] : '';
		return self::render( $title );
	}

	/**
	 * Request-scoped facet context shared by the sidebar, the quick bar and Api::active_filter_labels().
	 *
	 * @return array<string,mixed>|null Null when the module is off or facets are unavailable.
	 */
	private static function context(): ?array {
		$key = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REQUEST_URI'] ) ) : '';
		if ( array_key_exists( $key, self::$ctx_memo ) ) {
			return self::$ctx_memo[ $key ];
		}
		if ( ! Config::enabled() || FilterGuard::is_rejected() ) {
			self::$ctx_memo[ $key ] = null;
			return null;
		}

		$state    = FilterState::from_query();
		$base_url = self::current_base_url();
		try {
			$snapshot = FacetEngine::snapshot( function_exists( 'is_search' ) && is_search() );
		} catch ( \RuntimeException $exception ) {
			\Motored\Core\Support\Logger::warning( 'Catalog facets are temporarily unavailable.' );
			self::$ctx_memo[ $key ] = null;
			return null;
		}
		FilterPopularity::record( $state, $snapshot['labels'] );

		$moto_ids       = null;
		$moto_lbl       = '';
		$moto_positions = array();
		$kit_matches    = null;
		if ( '' !== $state->moto() && \Motored\Core\Modules\Compatibility\Config::enabled() ) {
			$matches     = MatchEngine::matching_ids_by_position( $state->moto() );
			$kit_matches = $matches['kit'];
			$moto_ids    = array_fill_keys( $matches['all'], true );
			if ( empty( $state->attribute_terms( TireSpecs::ATTR_POSITION ) ) ) {
				foreach ( array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_KIT ) as $position ) {
					$moto_positions[ $position ] = array_fill_keys( $matches[ $position ], true );
				}
			}
			$prof     = MatchEngine::bike_profile( $state->moto() );
			$moto_lbl = is_array( $prof ) && ! empty( $prof['label'] ) ? (string) $prof['label'] : '';
		}

		$legacy_kit_ids = null;
		if ( '' !== $state->kit_size() ) {
			$legacy_kit_ids = ProductIndexRepository::kit_ids_with_size( $state->kit_size() );
		}

		$scope         = self::archive_scope();
		$only_in_stock = Config::grid_hides_out_of_stock() || $state->in_stock();
		$sale_ids      = FacetEngine::on_sale_id_map();
		$kit_options   = null;
		if ( in_array( 'combos', $scope['cat_slugs'], true ) || '' !== $state->kit_rear() ) {
			$kit_pairs   = FacetEngine::kit_pairs_map();
			$kit_options = FacetEngine::kit_size_options(
				$snapshot,
				$state,
				$kit_pairs,
				array(
					'only_in_stock'  => $only_in_stock,
					'moto_ids'       => $moto_ids,
					'moto_positions' => $moto_positions,
					'kit_ids'        => $legacy_kit_ids,
					'cat_slugs'      => $scope['cat_slugs'],
					'brand_slugs'    => $scope['brand_slugs'],
					'universe_ids'   => $scope['universe_ids'],
					'sale_ids'       => $sale_ids,
				)
			);
		}

		$kit_ids = $legacy_kit_ids;
		if ( '' !== $state->kit_rear() ) {
			$pos_kit_ids = ProductIndexRepository::kit_ids_by_position( $state->kit_rear(), $state->kit_front() );
			$kit_ids     = null !== $kit_ids ? array_intersect_key( $kit_ids, $pos_kit_ids ) : $pos_kit_ids;
		}

		$computed = FacetEngine::compute_facets(
			$snapshot,
			$state,
			array(
				// Counts must match the grid: out-of-stock items leave it when WooCommerce hides them or with ?stock=1.
				'only_in_stock'  => $only_in_stock,
				'moto_ids'       => $moto_ids,
				'moto_positions' => $moto_positions,
				'kit_ids'        => $kit_ids,
				'cat_slugs'      => $scope['cat_slugs'],
				'brand_slugs'    => $scope['brand_slugs'],
				'universe_ids'   => $scope['universe_ids'],
				'sale_ids'       => $sale_ids,
			)
		);

		global $wp_query;
		$total = $wp_query instanceof \WP_Query && 'product_query' === $wp_query->get( 'wc_query' )
			? (int) $wp_query->found_posts
			: $computed['total'];

		$kits_base_url = self::kits_base_url( $base_url );
		$kits_context  = array(
			'only_in_stock' => Config::grid_hides_out_of_stock() || $state->in_stock(),
			'moto_ids'      => $moto_ids,
			'cat_slugs'     => array(),
			'brand_slugs'   => $kits_base_url === $base_url ? $scope['brand_slugs'] : array(),
			'universe_ids'  => $kits_base_url === $base_url ? $scope['universe_ids'] : null,
			'sale_ids'      => $sale_ids,
		);

		self::$ctx_memo[ $key ] = array(
			'state'          => $state,
			'base_url'       => $base_url,
			'computed'       => $computed,
			'moto_positions' => $moto_positions,
			'chips'          => self::build_active_chips( $state, $base_url, $snapshot['labels'] ?? array(), $moto_lbl ),
			'moto_label'     => $moto_lbl,
			'size'           => self::selected_size( $state, $snapshot['labels'] ?? array() ),
			'kits'           => self::kits_hint( $state, $kits_base_url, $snapshot['labels'] ?? array(), $kit_matches, $snapshot, $kits_context ),
			'kit_options'    => $kit_options,
			'total'          => $total,
		);
		return self::$ctx_memo[ $key ];
	}

	/**
	 * Plain values of the active filters, in chip order (e.g. "Michelin", "Rim diameter 17", "In stock").
	 *
	 * @return list<string>
	 */
	public static function active_labels(): array {
		$ctx = self::context();
		return null === $ctx ? array() : array_values( array_map( 'strval', array_column( $ctx['chips'], 'value' ) ) );
	}

	/**
	 * Contextual kits link for the current single-size catalog view, or null when none applies.
	 *
	 * @return array{label:string,url:string,count:int}|null
	 */
	public static function current_kits_hint(): ?array {
		$ctx  = self::context();
		$kits = is_array( $ctx ) ? ( $ctx['kits'] ?? null ) : null;
		return is_array( $kits ) && isset( $kits['label'], $kits['url'] )
			? array(
				'label' => (string) $kits['label'],
				'url'   => (string) $kits['url'],
				'count' => (int) $kits['count'],
			)
			: null;
	}

	/**
	 * Position bar (2.12, `[motored_filtros layout="positions"]`): "Todas" + front / rear / kit with the counts of the
	 * current results, in the quick bar's markup (`div.motored-quick.motored-quick--positions[data-motored-quick]`, its own
	 * swap region). With a motorcycle it drives `?pos=` (one at a time: the counts are the bike's tires per axle);
	 * without one, the `pa_posicion` filter. A theme that prints it declares `add_theme_support( 'motored-position-bar' )`
	 * (the sidebar then leaves out its "Position" group, and the motorcycle bar keeps only its empty-state notice).
	 */
	public static function render_positions(): string {
		$ctx = self::context();
		if ( null === $ctx ) {
			return '';
		}
		$items = $ctx['computed']['facets'][ TireSpecs::ATTR_POSITION ] ?? array();
		if ( empty( $items ) ) {
			return '';
		}
		$state   = $ctx['state'];
		$base    = $ctx['base_url'];
		$action  = ! empty( $ctx['moto_positions'] ) || '' !== $state->pos() ? 'pos' : TireSpecs::ATTR_POSITION;
		$allowed = array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_KIT );
		$rows    = array();
		foreach ( $items as $item ) {
			$slug = (string) $item['slug'];
			$pos  = TireSpecs::normalize_position( $slug );
			if ( ! in_array( $pos, $allowed, true ) ) {
				continue;
			}
			$active = ! empty( $item['active'] );
			$label  = TireSpecs::POS_KIT === $pos
				? __( 'Kit', 'motored-core' )
				: self::facet_value_label( $action, $slug, (string) $item['label'] );
			$rows[] = array(
				'label'  => $label,
				'count'  => (int) $item['count'],
				'active' => $active,
				'url'    => $state->toggle_url( $base, $action, $slug ),
			);
		}
		// Nothing to choose: no quick position, or a single one that is not on.
		if ( empty( $rows ) || ( 1 === count( $rows ) && empty( $rows[0]['active'] ) ) ) {
			return '';
		}
		StorefrontAssets::enqueue_filters_js();

		return self::quick_group( 'positions', __( 'Position', 'motored-core' ), $rows );
	}

	/**
	 * Riding style bar (2.12, `[motored_filtros layout="usage"]`): the `Api::usage_tiles()` values as a quick bar group
	 * (`div.motored-quick.motored-quick--usage`), several can be on. Printed by a theme that declares
	 * `motored-usage-tiles` (the sidebar then leaves out its "Uso" group).
	 */
	public static function render_usage(): string {
		$rows = array();
		foreach ( self::usage_tiles() as $tile ) {
			$rows[] = array(
				'label'  => $tile['label'],
				'count'  => $tile['count'],
				'active' => $tile['active'],
				'url'    => $tile['url'],
			);
		}
		if ( empty( $rows ) ) {
			return '';
		}
		return self::quick_group( 'usage', self::facet_titles()[ TireSpecs::ATTR_USAGE ] ?? __( 'Riding style', 'motored-core' ), $rows );
	}

	/**
	 * One quick bar group (`div.motored-quick.motored-quick--{key}[data-motored-quick][data-motored-swap="motored-{key}"]`):
	 * a title and checkbox-style options with counts; a row without url is the current, unclickable one.
	 *
	 * @param string                                                     $key   Group key.
	 * @param string                                                     $title Group title.
	 * @param list<array{label:string,count:int,active:bool,url:string}> $rows  Options.
	 */
	private static function quick_group( string $key, string $title, array $rows ): string {
		ob_start();
		?>
		<div class="motored-quick motored-quick--<?php echo esc_attr( $key ); ?>" data-motored-quick data-motored-swap="motored-<?php echo esc_attr( $key ); ?>">
			<div class="motored-quick__popular">
				<span class="motored-quick__title"><?php echo esc_html( $title ); ?></span>
				<ul class="motored-quick__list">
					<?php foreach ( $rows as $row ) : ?>
						<li>
							<?php if ( '' === $row['url'] ) : ?>
								<span class="motored-opt is-active" aria-current="true">
							<?php else : ?>
								<a class="motored-opt<?php echo $row['active'] ? ' is-active' : ''; ?>" href="<?php echo esc_url( $row['url'] ); ?>" aria-pressed="<?php echo $row['active'] ? 'true' : 'false'; ?>" rel="nofollow">
							<?php endif; ?>
								<span class="motored-opt__box" aria-hidden="true"></span>
								<span class="motored-opt__label"><?php echo esc_html( $row['label'] ); ?></span>
								<?php if ( $row['count'] > 0 ) : ?>
									<span class="motored-opt__cnt">(<?php echo esc_html( (string) $row['count'] ); ?>)</span>
								<?php endif; ?>
							<?php echo '' === $row['url'] ? '</span>' : '</a>'; ?>
						</li>
					<?php endforeach; ?>
				</ul>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Riding style tiles of the current catalog view (contract 2.12, `Api::usage_tiles()`): the `pa_uso` values with
	 * products in the current results (moto, position, brand, size… applied; disjunctive, so the other styles keep their
	 * counts while one is on), plus the active ones. Each `url` toggles that value (several can be on: OR).
	 *
	 * @return list<array{slug:string,label:string,count:int,active:bool,url:string}>
	 */
	public static function usage_tiles(): array {
		$ctx = self::context();
		if ( null === $ctx ) {
			return array();
		}
		$out = array();
		foreach ( $ctx['computed']['facets'][ TireSpecs::ATTR_USAGE ] ?? array() as $item ) {
			$count  = (int) ( $item['count'] ?? 0 );
			$active = ! empty( $item['active'] );
			if ( $count <= 0 && ! $active ) {
				continue;
			}
			$out[] = array(
				'slug'   => (string) $item['slug'],
				'label'  => self::facet_value_label( TireSpecs::ATTR_USAGE, (string) $item['slug'], (string) $item['label'] ),
				'count'  => $count,
				'active' => $active,
				'url'    => $ctx['state']->toggle_url( $ctx['base_url'], TireSpecs::ATTR_USAGE, (string) $item['slug'] ),
			);
		}
		if ( ! empty( $out ) ) {
			StorefrontAssets::enqueue_filters_js();
		}
		return $out;
	}

	/**
	 * What the shopper is looking at, for the catalog heading (2.12, `Api::catalog_subject()`): the motorcycle label,
	 * the complete size ("110/70-17", from width + aspect ratio + rim), the kit size pair label, the product search text,
	 * and the values of the other active filters (position, brand, riding style…, without the ones already named).
	 *
	 * @return array{heading:string,moto:string,size:string,kit:string,search:string,labels:list<string>,in_stock:int,out_of_stock:int}
	 */
	public static function catalog_subject(): array {
		$ctx    = self::context();
		$search = function_exists( 'is_search' ) && is_search() ? trim( (string) get_search_query( false ) ) : '';
		if ( null === $ctx ) {
			return array(
				'heading'      => '',
				'moto'         => '',
				'size'         => '',
				'kit'          => '',
				'search'       => $search,
				'labels'       => array(),
				'in_stock'     => 0,
				'out_of_stock' => 0,
			);
		}
		$size   = (string) $ctx['size'];
		$skip   = array( 'moto', 'kit_medida', 'kit_trasera', 'kit_delantera' );
		$skip   = '' !== $size ? array_merge( $skip, array( TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE, TireSpecs::ATTR_RIM ) ) : $skip;
		$labels = array();
		foreach ( $ctx['chips'] as $chip ) {
			if ( ! in_array( $chip['facet'], $skip, true ) ) {
				$labels[] = (string) $chip['value'];
			}
		}
		$state = $ctx['state'];
		return array(
			'heading'      => self::catalog_heading( $state, (string) $ctx['moto_label'], $size ),
			'moto'         => (string) $ctx['moto_label'],
			'size'         => $size,
			'kit'          => '' !== $state->kit_rear() ? FilterState::kit_label( '' !== $state->kit_front() ? $state->kit_front() . '+' . $state->kit_rear() : $state->kit_rear() ) : FilterState::kit_label( $state->kit_size() ),
			'search'       => $search,
			'labels'       => $labels,
			'in_stock'     => (int) ( $ctx['computed']['in_stock'] ?? 0 ),
			'out_of_stock' => (int) ( $ctx['computed']['out_of_stock'] ?? 0 ),
		);
	}

	/**
	 * Common heading for the archive H1 and SEO context. Never print a raw motorcycle slug.
	 *
	 * @param FilterState $state Validated filters.
	 * @param string      $bike  Resolved motorcycle name.
	 * @param string      $size  Canonical single size.
	 */
	public static function catalog_heading( FilterState $state, string $bike, string $size ): string {
		if ( '' !== $bike ) {
			if ( $state->is_kit_context() ) {
				/* translators: %s: motorcycle. */
				return sprintf( __( 'Tire kits for %s', 'motored-core' ), $bike );
			}
			/* translators: %s: motorcycle. */
			return sprintf( __( 'Tires for %s', 'motored-core' ), $bike );
		}
		if ( '' !== $state->kit_rear() ) {
			if ( '' === $state->kit_front() ) {
				/* translators: %s: rear tire size. */
				return sprintf( __( 'Tire kits with rear %s', 'motored-core' ), $state->kit_rear() );
			}
			/* translators: %s: front tire size followed by rear tire size. */
			return sprintf( __( 'Tire kits %s', 'motored-core' ), FilterState::kit_label( $state->kit_front() . '+' . $state->kit_rear() ) );
		}
		if ( '' !== $state->kit_size() ) {
			if ( ! str_contains( $state->kit_size(), '+' ) ) {
				/* translators: %s: one tire size included in the kit. */
				return sprintf( __( 'Tire kits with %s', 'motored-core' ), $state->kit_size() );
			}
			/* translators: %s: pair of tire sizes. */
			return sprintf( __( 'Tire kits %s', 'motored-core' ), FilterState::kit_label( $state->kit_size() ) );
		}
		/* translators: %s: tire size. */
		return '' !== $size ? sprintf( __( 'Tires %s', 'motored-core' ), $size ) : '';
	}

	/**
	 * Renders the complete faceted filter panel HTML.
	 *
	 * @param string $title Optional panel heading.
	 */
	public static function render( string $title = '' ): string {
		$ctx = self::context();
		if ( null === $ctx ) {
			return '';
		}
		StorefrontAssets::enqueue_filters_js();

		$state          = $ctx['state'];
		$base_url       = $ctx['base_url'];
		$computed       = $ctx['computed'];
		$moto_positions = $ctx['moto_positions'];
		$chips          = $ctx['chips'];
		$kits           = $ctx['kits'];
		$kit_options    = $ctx['kit_options'] ?? null;
		$total          = $ctx['total'];
		$labels         = self::facet_titles();
		$render_kits    = is_array( $kit_options ) && ( ! empty( $kit_options['has_kits'] ) || '' !== $state->kit_rear() );

		// 2.12 / 2.15: a theme that moved the quick filters into the sidebar gets them inside the panel, at its top (above the head)
		// (own swap region, so they follow every AJAX change like the bar above the grid).
		$quick = current_theme_supports( 'motored-quick-in-sidebar' ) ? self::render_quick() : '';
		// 2.15: a theme that wants the primary groups open declares it; secondary/technical facets stay folded unless active.
		$expanded             = current_theme_supports( 'motored-filters-expanded' );
		$primary_facets       = array(
			TireSpecs::ATTR_WIDTH,
			TireSpecs::ATTR_PROFILE,
			TireSpecs::ATTR_RIM,
			TireSpecs::ATTR_POSITION,
			'product_brand',
		);
		$size_facets          = array(
			TireSpecs::ATTR_WIDTH,
			TireSpecs::ATTR_PROFILE,
			TireSpecs::ATTR_RIM,
		);
		$suppress_crawl_links = $state->filter_group_count() >= 2 || $state->total_value_count() >= 3;
		$show_clear           = $state->has_secondary_filters( false );
		$show_stock           = ! Config::grid_hides_out_of_stock() || $state->in_stock();
		$stock_printed        = false;
		$hide_kits            = current_theme_supports( 'motored-kits-hint-in-header' );

		ob_start();
		?>
		<aside class="motored-filters" data-motored-filters data-total="<?php echo (int) $total; ?>" data-active-count="<?php echo (int) count( $chips ); ?>" data-base-url="<?php echo esc_url( FilterState::strip_query_and_pagination( $base_url ) ); ?>" data-extra="<?php echo esc_attr( (string) wp_json_encode( $state->extra() ) ); ?>" data-moto="<?php echo esc_attr( $state->moto() ); ?>" data-pos="<?php echo esc_attr( $state->pos() ); ?>" data-kit="<?php echo esc_attr( $state->kit_size() ); ?>" data-kit-rear="<?php echo esc_attr( $state->kit_rear() ); ?>" data-kit-front="<?php echo esc_attr( $state->kit_front() ); ?>" data-stock="<?php echo $state->in_stock() ? '1' : ''; ?>" data-operators="<?php echo esc_attr( (string) wp_json_encode( $state->operators() ) ); ?>">
			<?php echo $quick; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in render_quick(). ?>
			<div class="motored-filters__head">
				<?php if ( '' !== $title ) : ?>
					<h3 class="motored-filters__title">
						<?php echo esc_html( $title ); ?>
						<?php if ( ! empty( $chips ) ) : ?>
							<span class="motored-filters__badge"><?php echo esc_html( (string) count( $chips ) ); ?></span>
						<?php endif; ?>
					</h3>
				<?php endif; ?>
				<?php if ( $show_clear ) : ?>
					<a class="motored-filters__clear-all" href="<?php echo esc_url( $state->clear_secondary_url( $base_url, false ) ); ?>" rel="nofollow"><?php esc_html_e( 'Clear filters', 'motored-core' ); ?></a>
				<?php endif; ?>
				<span class="motored-filters__count">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: number of matching products. */
							_n( '%d result', '%d results', $total, 'motored-core' ),
							$total
						)
					);
					?>
				</span>
			</div>

			<?php if ( ! empty( $chips ) ) : ?>
				<div class="motored-filters__chips" aria-label="<?php esc_attr_e( 'Active filters', 'motored-core' ); ?>">
					<?php foreach ( $chips as $chip ) : ?>
						<?php $is_primary = in_array( $chip['facet'], array( 'moto', 'kit_medida' ), true ); ?>
						<a class="motored-chip" href="<?php echo esc_url( $chip['url'] ); ?>"<?php echo $is_primary ? ' data-primary-context="1"' : ''; ?> rel="nofollow" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: filter name */ __( 'Remove filter %s', 'motored-core' ), $chip['label'] ) ); ?>">
							<span><?php echo esc_html( $chip['value'] ); ?></span>
							<span class="motored-chip__x" aria-hidden="true">&times;</span>
						</a>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>

			<?php if ( null !== $kits && ! $hide_kits ) : ?>
				<p class="motored-filters__kits">
					<a href="<?php echo esc_url( $kits['url'] ); ?>" rel="nofollow"><?php echo esc_html( $kits['label'] ); ?></a>
				</p>
			<?php endif; ?>

			<p class="motored-filters__error" data-role="error" role="alert" hidden></p>

			<div class="motored-filters__groups">
				<?php
				if ( $render_kits ) :
					++self::$kit_uid;
					$kit_uid          = self::$kit_uid;
					$kit_rear_val     = $state->kit_rear();
					$kit_front_val    = $state->kit_front();
					$kit_active_count = ( '' !== $kit_rear_val ? 1 : 0 ) + ( '' !== $kit_front_val ? 1 : 0 );
					$rear_input_id    = 'motored-kit-rear-' . $kit_uid;
					$rear_list_id     = 'motored-kit-rear-list-' . $kit_uid;
					$front_select_id  = 'motored-kit-front-' . $kit_uid;
					?>
					<details class="motored-acc motored-acc--kit-sizes" data-facet-group="kit-medidas" open>
						<summary class="motored-acc__btn">
							<span class="motored-acc__name"><?php esc_html_e( 'Kit sizes', 'motored-core' ); ?></span>
							<?php if ( $kit_active_count > 0 ) : ?>
								<span class="motored-acc__count" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number of selected values in this filter. */ _n( '%d selected', '%d selected', $kit_active_count, 'motored-core' ), $kit_active_count ) ); ?>"><?php echo esc_html( (string) $kit_active_count ); ?></span>
							<?php endif; ?>
							<span class="motored-acc__icon" aria-hidden="true"></span>
						</summary>
						<div class="motored-acc__panel">
							<div class="motored-kit-sizes" data-role="kit-sizes" data-kit-pairs="<?php echo esc_attr( (string) wp_json_encode( $kit_options['pairs_by_rear'] ?? array() ) ); ?>">
								<div class="motored-kit-size">
									<label class="motored-kit-size__label" for="<?php echo esc_attr( $rear_input_id ); ?>"><?php echo esc_html( _x( 'Rear', 'kit tire size', 'motored-core' ) ); ?></label>
									<div class="motored-kit-size__combo">
										<input type="search"
											id="<?php echo esc_attr( $rear_input_id ); ?>"
											class="motored-kit-size__input"
											data-role="kit-rear-input"
											role="combobox"
											aria-autocomplete="list"
											aria-expanded="false"
											aria-controls="<?php echo esc_attr( $rear_list_id ); ?>"
											placeholder="<?php esc_attr_e( 'e.g. 150/70-17', 'motored-core' ); ?>"
											value="<?php echo esc_attr( $kit_rear_val ); ?>"
											autocomplete="off" />
										<button type="button"
											class="motored-kit-size__clear"
											data-role="kit-rear-clear"
											aria-label="<?php esc_attr_e( 'Clear rear size', 'motored-core' ); ?>"<?php echo '' === $kit_rear_val ? ' hidden' : ''; ?>>&times;</button>
									</div>
									<ul id="<?php echo esc_attr( $rear_list_id ); ?>"
										class="motored-kit-size__list"
										data-role="kit-rear-list"
										role="listbox"
										aria-label="<?php esc_attr_e( 'Available rear sizes', 'motored-core' ); ?>"
										hidden>
										<?php foreach ( $kit_options['rear'] ?? array() as $idx => $rear_item ) : ?>
											<?php $rear_url = $state->with_kit_sizes( $rear_item['size'], '' )->build_url( $base_url ); ?>
											<li id="<?php echo esc_attr( $rear_list_id . '-' . $idx ); ?>"
												class="motored-kit-size__item<?php echo ! empty( $rear_item['active'] ) ? ' is-active' : ''; ?>"
												role="option"
												data-size="<?php echo esc_attr( $rear_item['size'] ); ?>"
												aria-selected="<?php echo ! empty( $rear_item['active'] ) ? 'true' : 'false'; ?>">
												<a class="motored-kit-size__opt" href="<?php echo esc_url( $rear_url ); ?>" tabindex="-1" rel="nofollow">
													<span class="motored-kit-size__val"><?php echo esc_html( $rear_item['size'] ); ?></span>
													<span class="motored-opt__cnt">(<?php echo esc_html( (string) $rear_item['count'] ); ?>)</span>
												</a>
											</li>
										<?php endforeach; ?>
									</ul>
									<p class="motored-kit-size__empty" data-role="kit-rear-empty" hidden><?php esc_html_e( 'No matching sizes', 'motored-core' ); ?></p>
								</div>
								<div class="motored-kit-size">
									<label class="motored-kit-size__label" for="<?php echo esc_attr( $front_select_id ); ?>"><?php echo esc_html( _x( 'Front', 'kit tire size', 'motored-core' ) ); ?></label>
									<select id="<?php echo esc_attr( $front_select_id ); ?>"
										class="motored-kit-size__select"
										data-role="kit-front-select"<?php echo '' === $kit_rear_val ? ' disabled' : ''; ?>>
										<?php if ( '' === $kit_rear_val ) : ?>
											<option value=""><?php esc_html_e( 'Choose rear first', 'motored-core' ); ?></option>
										<?php else : ?>
											<option value=""><?php esc_html_e( 'All front sizes', 'motored-core' ); ?></option>
											<?php foreach ( $kit_options['front'] ?? array() as $front_item ) : ?>
												<option value="<?php echo esc_attr( $front_item['size'] ); ?>"<?php echo ! empty( $front_item['active'] ) ? ' selected' : ''; ?>>
													<?php echo esc_html( $front_item['size'] . ' (' . $front_item['count'] . ')' ); ?>
												</option>
											<?php endforeach; ?>
										<?php endif; ?>
									</select>
								</div>
							</div>
						</div>
					</details>
					<?php
				endif;
				foreach ( Config::ALL_FACETS as $facet_key ) :
					if ( ! $stock_printed && $show_stock && ( 'oferta' === $facet_key || in_array( $facet_key, Config::ADVANCED_FACETS, true ) ) ) :
						$stock_printed = true;
						$stock_active  = $state->in_stock();
						?>
						<details class="motored-acc" data-facet-group="stock"<?php echo $stock_active ? ' open' : ''; ?>>
							<summary class="motored-acc__btn">
								<span class="motored-acc__name"><?php esc_html_e( 'Availability', 'motored-core' ); ?></span>
								<?php if ( $stock_active ) : ?>
									<span class="motored-acc__count" aria-label="<?php esc_attr_e( '1 selected', 'motored-core' ); ?>">1</span>
								<?php endif; ?>
								<span class="motored-acc__icon" aria-hidden="true"></span>
							</summary>
							<div class="motored-acc__panel">
								<ul class="motored-acc__list">
									<li>
										<a class="motored-opt<?php echo $stock_active ? ' is-active' : ''; ?>"
											href="<?php echo esc_url( $state->toggle_url( $base_url, 'stock' ) ); ?>"
											data-facet="stock"
											data-slug="1"
											aria-pressed="<?php echo $stock_active ? 'true' : 'false'; ?>"
											rel="nofollow">
											<span class="motored-opt__box" aria-hidden="true"></span>
											<span class="motored-opt__label"><?php esc_html_e( 'In stock', 'motored-core' ); ?></span>
										</a>
									</li>
								</ul>
							</div>
						</details>
						<?php
					endif;
					$items = $computed['facets'][ $facet_key ] ?? array();
					// A theme that shows the riding styles as tiles above the grid (Api::usage_tiles()) asks for no copy here.
					if ( empty( $items ) || ( TireSpecs::ATTR_USAGE === $facet_key && current_theme_supports( 'motored-usage-tiles' ) )
						|| ( TireSpecs::ATTR_POSITION === $facet_key && current_theme_supports( 'motored-position-bar' ) ) ) {
						continue;
					}
					// No meaningful position choice when the only inactive option includes every result.
					// Preserve an active option so the shopper can remove it.
					if ( TireSpecs::ATTR_POSITION === $facet_key && 1 === count( $items ) && empty( $items[0]['active'] )
						&& ( ( $total > 0 && (int) $items[0]['count'] === $total )
							|| ( ( $render_kits || $state->is_kit_context() ) && TireSpecs::POS_KIT === TireSpecs::normalize_position( (string) $items[0]['slug'] ) ) )
					) {
						continue;
					}
					$facet_action  = TireSpecs::ATTR_POSITION === $facet_key && ! empty( $moto_positions ) ? 'pos' : $facet_key;
					$facet_title   = $labels[ $facet_key ] ?? $facet_key;
					$items         = self::active_first( $items );
					$active_count  = count( array_filter( array_column( $items, 'active' ) ) );
					$is_size_facet = in_array( $facet_key, $size_facets, true );
					$is_open       = $active_count > 0 || ( $expanded && in_array( $facet_key, $primary_facets, true ) );
					$show_search   = ! $is_size_facet && count( $items ) >= 8;
					?>
					<details class="motored-acc" data-facet-group="<?php echo esc_attr( $facet_key ); ?>"<?php echo $is_open ? ' open' : ''; ?>>
						<summary class="motored-acc__btn">
							<span class="motored-acc__name"><?php echo esc_html( $facet_title ); ?></span>
							<?php if ( $active_count > 0 ) : ?>
								<span class="motored-acc__count" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number of selected values in this filter. */ _n( '%d selected', '%d selected', $active_count, 'motored-core' ), $active_count ) ); ?>"><?php echo esc_html( (string) $active_count ); ?></span>
							<?php endif; ?>
							<span class="motored-acc__icon" aria-hidden="true"></span>
						</summary>
						<div class="motored-acc__panel">
							<?php if ( $show_search ) : ?>
								<div class="motored-acc__search">
									<input type="search"
										class="motored-acc__search-input"
										data-role="facet-search"
										placeholder="<?php esc_attr_e( 'Search...', 'motored-core' ); ?>"
										aria-label="<?php echo esc_attr( sprintf( /* translators: %s: filter group name */ __( 'Search %s', 'motored-core' ), $facet_title ) ); ?>" />
								</div>
							<?php endif; ?>
							<ul class="motored-acc__list">
								<?php
								$is_advanced = in_array( $facet_key, Config::ADVANCED_FACETS, true );
								foreach ( $items as $item ) :
									$use_button = empty( $item['active'] ) && ( $suppress_crawl_links || ( $is_advanced && $state->has_catalog_filter() ) );
									?>
									<li>
										<?php if ( $use_button ) : ?>
											<button type="button"
												class="motored-opt"
												data-facet="<?php echo esc_attr( $facet_action ); ?>"
												data-slug="<?php echo esc_attr( $item['slug'] ); ?>"
												aria-pressed="false">
												<span class="motored-opt__box" aria-hidden="true"></span>
												<span class="motored-opt__label"><?php echo esc_html( self::facet_value_label( $facet_action, $item['slug'], $item['label'] ) ); ?></span>
												<span class="motored-opt__cnt">(<?php echo esc_html( (string) $item['count'] ); ?>)</span>
											</button>
										<?php else : ?>
											<?php $url = $state->toggle_url( $base_url, $facet_action, $item['slug'] ); ?>
											<a class="motored-opt<?php echo $item['active'] ? ' is-active' : ''; ?>"
												href="<?php echo esc_url( $url ); ?>"
												data-facet="<?php echo esc_attr( $facet_action ); ?>"
												data-slug="<?php echo esc_attr( $item['slug'] ); ?>"
												aria-pressed="<?php echo $item['active'] ? 'true' : 'false'; ?>"
												rel="nofollow">
												<span class="motored-opt__box" aria-hidden="true"></span>
												<span class="motored-opt__label"><?php echo esc_html( self::facet_value_label( $facet_action, $item['slug'], $item['label'] ) ); ?></span>
												<span class="motored-opt__cnt">(<?php echo esc_html( (string) $item['count'] ); ?>)</span>
											</a>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						</div>
					</details>
				<?php endforeach; ?>
			</div>

			<div class="motored-filters__foot">
				<button type="button" class="button motored-filters__apply" data-role="apply" data-total="<?php echo (int) $total; ?>">
					<?php
					echo esc_html(
						0 === $total
							? __( 'Close filters', 'motored-core' )
							: sprintf(
								/* translators: %d: number of matching products. */
								_n( 'View %d product', 'View %d products', $total, 'motored-core' ),
								$total
							)
					);
					?>
				</button>
			</div>
		</aside>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * A facet's options with the active ones first (2.15, motocard.com), each part in its own order.
	 *
	 * @param list<array<string,mixed>> $items Facet options.
	 * @return list<array<string,mixed>>
	 */
	public static function active_first( array $items ): array {
		$on  = array();
		$off = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['active'] ) ) {
				$on[] = $item;
			} else {
				$off[] = $item;
			}
		}
		return array_merge( $on, $off );
	}

	/**
	 * Quick filter bar: the most common values of the current results (brand, rim, width, sale). Links toggle one filter and apply at
	 * once (AJAX with JS, plain links without it). Marked `data-motored-swap` so it follows every catalog swap.
	 */
	public static function render_quick(): string {
		$ctx = self::context();
		if ( null === $ctx ) {
			return '';
		}
		StorefrontAssets::enqueue_filters_js();

		$state    = $ctx['state'];
		$base_url = $ctx['base_url'];
		$items    = self::quick_items( $ctx['computed']['facets'] ?? array(), (int) $ctx['total'] );
		if ( empty( $items ) ) {
			return '';
		}

		ob_start();
		?>
		<div class="motored-quick" data-motored-quick data-motored-swap="motored-quick">
				<div class="motored-quick__popular">
					<span class="motored-quick__title"><?php esc_html_e( 'Quick filters', 'motored-core' ); ?></span>
					<ul class="motored-quick__list">
						<?php foreach ( $items as $item ) : ?>
							<li>
								<a class="motored-opt<?php echo $item['active'] ? ' is-active' : ''; ?>" href="<?php echo esc_url( $state->toggle_url( $base_url, $item['facet'], $item['slug'] ) ); ?>" aria-pressed="<?php echo $item['active'] ? 'true' : 'false'; ?>" rel="nofollow">
									<span class="motored-opt__box" aria-hidden="true"></span>
									<span class="motored-opt__label"><?php echo esc_html( $item['label'] ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Quick filter suggestions for what is on screen (2.12): only values that narrow the current results (more than 0
	 * and fewer than all of them, so with a motorcycle or a size the values every tire shares are left out), ranked by
	 * how often shoppers use them (FilterPopularity), then by how many products they keep; at most 2 per filter and
	 * 5 in all. Active quick values stay listed first so they can be turned off. Position and riding style have their
	 * own bars.
	 *
	 * @param array<string,list<array<string,mixed>>> $facets Computed facets.
	 * @param int                                     $total  Products in the current results.
	 * @return list<array{facet:string,slug:string,label:string,active:bool}>
	 */
	private static function quick_items( array $facets, int $total = 0 ): array {
		$groups = array( 'product_brand', TireSpecs::ATTR_RIM, TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE, TireSpecs::ATTR_CONSTRUCTION, TireSpecs::ATTR_TUBE, 'oferta' );
		$titles = self::facet_titles();
		$active = array();
		$cands  = array();
		foreach ( $groups as $facet ) {
			foreach ( $facets[ $facet ] ?? array() as $item ) {
				$count = (int) ( $item['count'] ?? 0 );
				$row   = array(
					'facet' => $facet,
					'slug'  => (string) $item['slug'],
					'count' => $count,
				);
				if ( ! empty( $item['active'] ) ) {
					// Width / aspect ratio / rim on: the size is the catalog heading and a chip already.
					if ( ! in_array( $facet, array( TireSpecs::ATTR_RIM, TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE ), true ) ) {
						$active[] = $row;
					}
				} elseif ( $count > 0 && ( $total <= 0 || $count < $total ) ) {
					$cands[] = $row;
				}
			}
		}
		// Popularity is read for the 16 largest options only (one cache read each).
		usort(
			$cands,
			static function ( $a, $b ) {
				return $b['count'] <=> $a['count'];
			}
		);
		$cands  = array_slice( $cands, 0, 16 );
		$scores = FilterPopularity::scores(
			array_map(
				static function ( $c ) {
					return FilterPopularity::key( $c['facet'], $c['slug'] );
				},
				$cands
			)
		);
		usort(
			$cands,
			static function ( $a, $b ) use ( $scores ) {
				$sa = $scores[ FilterPopularity::key( $a['facet'], $a['slug'] ) ] ?? 0;
				$sb = $scores[ FilterPopularity::key( $b['facet'], $b['slug'] ) ] ?? 0;
				return 0 !== ( $sb <=> $sa ) ? $sb <=> $sa : $b['count'] <=> $a['count'];
			}
		);
		$picked = array();
		$per    = array();
		foreach ( $cands as $c ) {
			if ( count( $picked ) >= 5 || ( $per[ $c['facet'] ] ?? 0 ) >= 2 ) {
				continue;
			}
			$per[ $c['facet'] ] = ( $per[ $c['facet'] ] ?? 0 ) + 1;
			$picked[]           = $c;
		}

		$out = array();
		foreach ( array( array( $active, true ), array( $picked, false ) ) as $set ) {
			foreach ( $set[0] as $c ) {
				$facet = $c['facet'];
				$value = self::facet_value_label( $facet, $c['slug'], self::label_for( $facets, $facet, $c['slug'] ) );
				if ( in_array( $facet, array( TireSpecs::ATTR_RIM, TireSpecs::ATTR_WIDTH, TireSpecs::ATTR_PROFILE ), true ) ) {
					$value = ( $titles[ $facet ] ?? '' ) . ' ' . $value;
				} elseif ( 'oferta' === $facet ) {
					$value = $titles['oferta'] ?? $value;
				}
				$out[] = array(
					'facet'  => $facet,
					'slug'   => $c['slug'],
					'label'  => trim( $value ),
					'active' => $set[1],
				);
			}
		}
		return $out;
	}

	/**
	 * Label of a facet value as computed (its slug when missing).
	 *
	 * @param array<string,list<array<string,mixed>>> $facets Computed facets.
	 * @param string                                  $facet  Facet.
	 * @param string                                  $slug   Value slug.
	 */
	private static function label_for( array $facets, string $facet, string $slug ): string {
		foreach ( $facets[ $facet ] ?? array() as $item ) {
			if ( (string) $item['slug'] === $slug ) {
				return (string) ( $item['label'] ?? $slug );
			}
		}
		return $slug;
	}


	/**
	 * Builds the active filter chip descriptors (including active motorcycle).
	 *
	 * @param FilterState                        $state      Active state.
	 * @param string                             $base_url   Base archive URL.
	 * @param array<string,array<string,string>> $label_map Snapshot labels map.
	 * @param string                             $moto_label Human-readable active motorcycle label.
	 * @return list<array{label:string,value:string,url:string,facet:string}>
	 */
	public static function build_active_chips( FilterState $state, string $base_url, array $label_map, string $moto_label = '' ): array {
		$chips  = array();
		$titles = self::facet_titles();

		if ( '' !== $state->moto() ) {
			$chips[] = array(
				'label' => __( 'Motorcycle', 'motored-core' ) . ': ' . ( '' !== $moto_label ? $moto_label : $state->moto() ),
				'value' => '' !== $moto_label ? $moto_label : $state->moto(),
				'url'   => $state->toggle_url( $base_url, 'moto' ),
				'facet' => 'moto',
			);
			if ( '' !== $state->pos() ) {
				$chips[] = array(
					'label' => $titles[ TireSpecs::ATTR_POSITION ] . ': ' . TireSpecs::position_label( $state->pos() ),
					'value' => TireSpecs::position_label( $state->pos() ),
					'url'   => $state->toggle_url( $base_url, 'pos', $state->pos() ),
					'facet' => 'pos',
				);
			}
		}

		foreach ( $state->brands() as $b_slug ) {
			$b_name  = $label_map['product_brand'][ $b_slug ] ?? $b_slug;
			$chips[] = array(
				'label' => ( $titles['product_brand'] ?? __( 'Brand', 'motored-core' ) ) . ': ' . $b_name,
				'value' => $b_name,
				'url'   => $state->toggle_url( $base_url, 'product_brand', $b_slug ),
				'facet' => 'product_brand',
			);
		}

		foreach ( $state->attributes() as $attr_slug => $slugs ) {
			$prefix = $titles[ $attr_slug ] ?? $attr_slug;
			foreach ( $slugs as $slug ) {
				$t_name  = self::facet_value_label( $attr_slug, $slug, $label_map[ $attr_slug ][ $slug ] ?? $slug );
				$chips[] = array(
					'label' => $prefix . ': ' . $t_name,
					'value' => in_array( $attr_slug, Config::UNIT_ONLY_ATTRIBUTES, true ) ? $prefix . ' ' . $t_name : $t_name,
					'url'   => $state->toggle_url( $base_url, $attr_slug, $slug ),
					'facet' => (string) $attr_slug,
				);
			}
		}

		if ( $state->on_sale() ) {
			$chips[] = array(
				'label' => __( 'On sale', 'motored-core' ),
				'value' => __( 'On sale', 'motored-core' ),
				'url'   => $state->toggle_url( $base_url, 'oferta' ),
				'facet' => 'oferta',
			);
		}

		if ( $state->in_stock() ) {
			$chips[] = array(
				'label' => __( 'In stock', 'motored-core' ),
				'value' => __( 'In stock', 'motored-core' ),
				'url'   => $state->toggle_url( $base_url, 'stock' ),
				'facet' => 'stock',
			);
		}

		if ( '' !== $state->kit_size() ) {
			$chips[] = array(
				/* translators: %s: tire size, e.g. 130/70-17, or a front + rear pair, e.g. 120/80-18 + 90/90-21. */
				'label' => sprintf( __( 'Kits with %s', 'motored-core' ), FilterState::kit_label( $state->kit_size() ) ),
				/* translators: %s: tire size, e.g. 130/70-17, or a front + rear pair, e.g. 120/80-18 + 90/90-21. */
				'value' => sprintf( __( 'Kits with %s', 'motored-core' ), FilterState::kit_label( $state->kit_size() ) ),
				'url'   => $state->toggle_url( $base_url, 'kit_medida', $state->kit_size() ),
				'facet' => 'kit_medida',
			);
		}

		if ( '' !== $state->kit_rear() ) {
			/* translators: %s: rear tire size, e.g. 160/60-17. */
			$rear_chip = sprintf( __( 'Rear: %s', 'motored-core' ), $state->kit_rear() );
			$chips[]   = array(
				'label' => $rear_chip,
				'value' => $rear_chip,
				'url'   => $state->toggle_url( $base_url, 'kit_trasera', $state->kit_rear() ),
				'facet' => 'kit_trasera',
			);
			if ( '' !== $state->kit_front() ) {
				/* translators: %s: front tire size, e.g. 120/70-17. */
				$front_chip = sprintf( __( 'Front: %s', 'motored-core' ), $state->kit_front() );
				$chips[]    = array(
					'label' => $front_chip,
					'value' => $front_chip,
					'url'   => $state->toggle_url( $base_url, 'kit_delantera', $state->kit_front() ),
					'facet' => 'kit_delantera',
				);
			}
		}

		return $chips;
	}

	/**
	 * Localizes known position slugs without changing the stored taxonomy term.
	 *
	 * @param string $facet   Facet key.
	 * @param string $slug    Term or compatibility position slug.
	 * @param string $fallback Stored label for this option.
	 */
	private static function facet_value_label( string $facet, string $slug, string $fallback ): string {
		if ( TireSpecs::ATTR_POSITION === $facet ) {
			$label = TireSpecs::position_label( TireSpecs::normalize_position( $slug ) );
			return '' !== $label ? $label : $fallback;
		}
		if ( in_array( $facet, array( TireSpecs::ATTR_CONSTRUCTION, TireSpecs::ATTR_TUBE, TireSpecs::ATTR_USAGE ), true ) ) {
			$fixed = \Motored\Core\Modules\Compatibility\AttributeInstaller::fixed_term_sets();
			if ( isset( $fixed[ $facet ][ $slug ] ) ) {
				return (string) $fixed[ $facet ][ $slug ];
			}
		}
		return $fallback;
	}

	/**
	 * Contextual kits link for a single-size catalog view, guaranteed to match the destination kit count.
	 *
	 * Shown only when the filters name exactly one size: one width, one rim and at most one profile.
	 *
	 * @param FilterState                                                                              $state           Active state.
	 * @param string                                                                                   $base_url        Kits-capable archive URL (shop URL or brand archive).
	 * @param array<string,array<string,string>>                                                       $label_map       Snapshot labels map.
	 * @param list<int>|null                                                                           $compatible_kits Compatible kit IDs, or null without a motorcycle.
	 * @param array{products:list<array<string,mixed>>,labels:array<string,array<string,string>>}|null $snapshot        Optional facet snapshot to compute exact filtered counts.
	 * @param array<string,mixed>                                                                      $kits_context    Optional FacetEngine context for the destination view.
	 * @return array{label:string,url:string,count:int}|null
	 */
	public static function kits_hint( FilterState $state, string $base_url, array $label_map, ?array $compatible_kits = null, ?array $snapshot = null, array $kits_context = array() ): ?array {
		$canonical = self::selected_size( $state, $label_map );
		if ( '' === $canonical || $state->is_kit_context() ) {
			return null;
		}
		$kits = ProductIndexRepository::kit_ids_with_size( $canonical );
		if ( null !== $compatible_kits ) {
			$kits = array_intersect_key( $kits, array_fill_keys( $compatible_kits, true ) );
		}
		$raw_count = Config::grid_hides_out_of_stock() ? count( array_filter( $kits ) ) : count( $kits );
		if ( $raw_count <= 0 ) {
			return null;
		}

		$target_state = $state->kits_view( $canonical );
		$target_base  = $base_url;
		$count        = $raw_count;

		if ( is_array( $snapshot ) && isset( $snapshot['products'] ) ) {
			$eval_context                  = $kits_context;
			$eval_context['kit_ids']       = $kits;
			$eval_context['only_in_stock'] = Config::grid_hides_out_of_stock() || $target_state->in_stock();
			$filtered_count                = FacetEngine::compute_facets( $snapshot, $target_state, $eval_context )['total'];
			if ( $filtered_count > 0 ) {
				$count = $filtered_count;
			} else {
				// Active secondary filters (e.g. brand/usage) or brand archive exclude all kits of this size:
				// fall back to all kits of this size (preserving motorcycle context if any) on the shop catalog.
				$fallback_state                = $state->cleared_secondary( false )->kits_view( $canonical );
				$fallback_ctx                  = $eval_context;
				$fallback_ctx['cat_slugs']     = array();
				$fallback_ctx['universe_ids']  = null;
				$fallback_ctx['only_in_stock'] = Config::grid_hides_out_of_stock() || $fallback_state->in_stock();
				$fallback_count                = FacetEngine::compute_facets( $snapshot, $fallback_state, $fallback_ctx )['total'];
				if ( $fallback_count <= 0 ) {
					return null;
				}
				$count        = $fallback_count;
				$target_state = $fallback_state;
				$target_base  = Config::shop_url();
			}
		}

		// Avoid redundant ?product_brand=<term> on its own brand archive (prevents a 301 canonical redirect on AJAX fetch).
		if ( $target_base === $base_url && function_exists( 'is_tax' ) && is_tax( 'product_brand' ) ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term && array( (string) $term->slug ) === $target_state->brands() ) {
				$target_state = $target_state->with_toggled( 'product_brand', (string) $term->slug );
			}
		}

		return array(
			'label' => sprintf(
				/* translators: 1: number of kits, 2: tire size. */
				_n( 'There is also %1$d front + rear kit with %2$s. View kit', 'There are also %1$d front + rear kits with %2$s. View kits', $count, 'motored-core' ),
				$count,
				$canonical
			),
			'url'   => $target_state->build_url( $target_base ),
			'count' => $count,
		);
	}

	/**
	 * Base URL for the kits hint: keeps product_brand archives (which include that brand's kits),
	 * and switches category/tag/attribute/search archives to the main shop URL so kits are never excluded.
	 *
	 * @param string $current_base_url Current archive base URL.
	 */
	private static function kits_base_url( string $current_base_url ): string {
		if ( function_exists( 'is_tax' ) && is_tax( 'product_brand' ) ) {
			return $current_base_url;
		}
		if ( ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) || ( function_exists( 'is_search' ) && is_search() ) ) {
			return Config::shop_url();
		}
		return $current_base_url;
	}

	/**
	 * Canonical size named by the width/profile/rim filters, or '' when they do not name exactly one size.
	 *
	 * @param FilterState                        $state     Active state.
	 * @param array<string,array<string,string>> $label_map Snapshot labels map.
	 */
	public static function selected_size( FilterState $state, array $label_map ): string {
		$w = $state->attribute_terms( TireSpecs::ATTR_WIDTH );
		$p = $state->attribute_terms( TireSpecs::ATTR_PROFILE );
		$r = $state->attribute_terms( TireSpecs::ATTR_RIM );
		if ( 1 !== count( $w ) || 1 !== count( $r ) || count( $p ) > 1 ) {
			return '';
		}
		$wl  = (string) ( $label_map[ TireSpecs::ATTR_WIDTH ][ $w[0] ] ?? $w[0] );
		$rl  = (string) ( $label_map[ TireSpecs::ATTR_RIM ][ $r[0] ] ?? $r[0] );
		$raw = isset( $p[0] )
			? $wl . '/' . (string) ( $label_map[ TireSpecs::ATTR_PROFILE ][ $p[0] ] ?? $p[0] ) . '-' . $rl
			: $wl . '-' . $rl;
		return (string) SizeParser::canonical( $raw );
	}

	/**
	 * Human-readable titles for all 11 facets.
	 *
	 * @return array<string,string>
	 */
	public static function facet_titles(): array {
		return array(
			TireSpecs::ATTR_POSITION     => __( 'Position', 'motored-core' ),
			'product_brand'              => __( 'Brand', 'motored-core' ),
			TireSpecs::ATTR_WIDTH        => __( 'Width', 'motored-core' ),
			TireSpecs::ATTR_PROFILE      => __( 'Aspect ratio', 'motored-core' ),
			TireSpecs::ATTR_RIM          => __( 'Rim diameter', 'motored-core' ),
			TireSpecs::ATTR_LOAD_INDEX   => __( 'Load index', 'motored-core' ),
			TireSpecs::ATTR_SPEED_RATING => __( 'Speed rating', 'motored-core' ),
			TireSpecs::ATTR_CONSTRUCTION => __( 'Construction', 'motored-core' ),
			TireSpecs::ATTR_TUBE         => __( 'Tube type', 'motored-core' ),
			TireSpecs::ATTR_USAGE        => __( 'Riding style', 'motored-core' ),
			'oferta'                     => __( 'On sale', 'motored-core' ),
		);
	}

	/**
	 * Base product set of the current archive so facet counts match the grid.
	 *
	 * - Category archive: the category plus all descendants (WooCommerce includes child-category products).
	 * - Brand archive: matched directly in memory against the facet snapshot (0 extra SQL queries).
	 * - Other product taxonomy archive (tag, attribute): products in that term (1 query).
	 * - Product search: IDs of the search query without pagination (1 query, fields=ids).
	 *
	 * @return array{cat_slugs:list<string>,brand_slugs:list<string>,universe_ids:array<int,true>|null}
	 */
	private static function archive_scope(): array {
		$out = array(
			'cat_slugs'    => array(),
			'brand_slugs'  => array(),
			'universe_ids' => null,
		);
		if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
			$term = get_queried_object();
			if ( ! $term instanceof \WP_Term ) {
				return $out;
			}
			if ( 'product_cat' === $term->taxonomy ) {
				$out['cat_slugs'][] = (string) $term->slug;
				$children           = get_term_children( (int) $term->term_id, 'product_cat' );
				if ( is_array( $children ) && ! empty( $children ) ) {
					$slugs = get_terms(
						array(
							'taxonomy'   => 'product_cat',
							'include'    => array_map( 'intval', $children ),
							'hide_empty' => false,
							'fields'     => 'id=>slug',
						)
					);
					if ( is_array( $slugs ) ) {
						foreach ( $slugs as $slug ) {
							$out['cat_slugs'][] = (string) $slug;
						}
					}
				}
				return $out;
			}
			if ( 'product_brand' === $term->taxonomy ) {
				$out['brand_slugs'][] = (string) $term->slug;
				return $out;
			}
			$ids = get_objects_in_term( (int) $term->term_id, (string) $term->taxonomy );
			if ( is_array( $ids ) ) {
				$out['universe_ids'] = array_fill_keys( array_map( 'intval', $ids ), true );
			}
			return $out;
		}
		if ( function_exists( 'is_search' ) && is_search() ) {
			$raw_s = trim( (string) get_search_query( false ) );
			if ( strlen( $raw_s ) >= 2 ) {
				$ids                 = ProductSearch::search( $raw_s, Config::grid_hides_out_of_stock(), 200 );
				$out['universe_ids'] = array_fill_keys( $ids, true );
			} else {
				$query               = new \WP_Query(
					array(
						'post_type'              => 'product',
						'post_status'            => 'publish',
						's'                      => $raw_s,
						'fields'                 => 'ids',
						'posts_per_page'         => -1,
						'no_found_rows'          => true,
						'update_post_meta_cache' => false,
						'update_post_term_cache' => false,
					)
				);
				$out['universe_ids'] = array_fill_keys( array_map( 'intval', (array) $query->posts ), true );
			}
		}
		return $out;
	}

	/**
	 * Archive URL the filter links build on: the current product taxonomy term link, else the shop page.
	 */
	private static function current_base_url(): string {
		if ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) {
			$term = get_queried_object();
			if ( $term instanceof \WP_Term ) {
				$link = get_term_link( $term );
				if ( is_string( $link ) && '' !== $link ) {
					return $link;
				}
			}
		}
		return Config::shop_url();
	}
}
