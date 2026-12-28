<?php
/**
 * Stage 6: Opt-in tire-size landing pages (/medidas/{size}/) synced from motored_compat_sizes.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\BikePages;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\CompatCache;
use Motored\Core\Modules\Compatibility\ProductIndexRepository;
use Motored\Core\Modules\Compatibility\SizeParser;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\MiGarage\GarageAssets;
use Motored\Core\Modules\Seo\Config as SeoConfig;
use Motored\Core\Modules\Seo\SeoContext;
use Motored\Core\Modules\Seo\SitemapFilters;
use Motored\Core\Support\StorefrontAssets;

defined( 'ABSPATH' ) || exit;

// Queries over motored_compat_* and wp_posts are cached or run inside Action Scheduler.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

/**
 * Registers CPT motored_tire_size (`medidas`), syncs sizes in batches and renders [motored_medida].
 */
final class SizePages {

	public const POST_TYPE         = 'motored_tire_size';
	public const BASE_SLUG         = 'medidas';
	public const SHORTCODE         = 'motored_medida';
	public const REWRITE_VER_OPT   = 'motored_size_pages_rewrite_ver';
	public const REWRITE_VERSION   = '1';
	public const SYNC_HOOK         = 'motored_bike_pages_sync_sizes';
	public const META_CANONICAL    = '_motored_size_canonical';
	public const META_SYNCED_TITLE = '_motored_synced_title';
	public const META_SYNCED_BODY  = '_motored_synced_content';
	public const CONTENT_MARKER    = '[motored_medida]';
	public const META_ORPHANED     = '_motored_size_orphaned';

	/**
	 * Per-request memo of canonical size -> permalink.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $url_map = null;

	/**
	 * Per-request memo of the data of one size page (SEO context and shortcode share it).
	 *
	 * @var array<string,array{pids:list<int>,equivs:list<array{canonical:string,url:string}>,bikes:list<array{label:string,url:string}>,min_price:float|null}>
	 */
	private static array $data_memo = array();

	/**
	 * Registers CPT, hooks and Action Scheduler worker when dimension_pages() is enabled.
	 *
	 * @param bool $is_admin Whether running in admin context.
	 */
	public function register( bool $is_admin = false ): void {
		if ( ! Config::dimension_pages() ) {
			return;
		}
		add_action( 'init', array( $this, 'register_post_type' ), 5 );
		add_filter( 'motored_compat_size_page_url', array( $this, 'filter_size_page_url' ), 10, 2 );
		add_shortcode( self::SHORTCODE, array( $this, 'shortcode' ) );
		add_action( 'wp', array( $this, 'prepare_seo_context' ) );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'the_content', array( $this, 'ensure_singular_rendered' ), 20 );
		add_action( self::SYNC_HOOK, array( $this, 'run_sync_batch' ), 10, 1 );

		if ( $is_admin ) {
			add_action( 'admin_init', array( $this, 'maybe_flush_rewrite_rules' ) );
		}
	}

	/**
	 * Registers CPT `motored_tire_size` under `/medidas/`.
	 */
	public function register_post_type(): void {
		if ( ! function_exists( 'register_post_type' ) ) {
			return;
		}
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'             => array(
					'name'          => __( 'Tire size pages', 'motored-core' ),
					'singular_name' => __( 'Tire size page', 'motored-core' ),
				),
				'public'             => true,
				'has_archive'        => self::BASE_SLUG,
				'hierarchical'       => false,
				'show_ui'            => true,
				'show_in_menu'       => 'edit.php?post_type=product',
				'show_in_rest'       => true,
				'supports'           => array( 'title', 'editor', 'revisions', 'custom-fields' ),
				'publicly_queryable' => true,
				'rewrite'            => array(
					'slug'       => self::BASE_SLUG,
					'with_front' => false,
				),
			)
		);
	}

	/**
	 * Flushes rewrite rules once on admin_init when enabled.
	 */
	public function maybe_flush_rewrite_rules(): void {
		if ( ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) || self::REWRITE_VERSION === (string) get_option( self::REWRITE_VER_OPT, '' ) ) {
			return;
		}
		$this->register_post_type();
		\Motored\Core\Support\RewriteFlush::request();
		update_option( self::REWRITE_VER_OPT, self::REWRITE_VERSION, false );
	}

	/**
	 * Schedules batched size page sync via Action Scheduler.
	 */
	public static function schedule_sync(): bool {
		return ActionScheduler::schedule( time(), self::SYNC_HOOK, array( 0 ), true );
	}

	/**
	 * Keeps size pages in step with the catalog: a new size (import, product save, fitment edit) gets its page and a
	 * size that disappeared loses it. Registered only where catalog writes happen (admin, cron, AJAX, REST, CLI).
	 */
	public static function register_listeners(): void {
		if ( ! Config::dimension_pages() ) {
			return;
		}
		add_action( 'motored_compat_catalog_changed', array( self::class, 'queue_resync' ), 20, 0 );
		add_action( 'motored_compat_product_index_changed', array( self::class, 'queue_resync' ), 20, 0 );
	}

	/**
	 * Debounced resync: one pending job however many catalog writes a bulk import fires.
	 */
	public static function queue_resync(): void {
		ActionScheduler::schedule( time() + 120, self::SYNC_HOOK, array( 0 ), true );
	}

	/**
	 * Admin figures: published size pages, sizes in the catalog and whether a sync is queued.
	 *
	 * @return array{pages:int,sizes:int,pending:bool}
	 */
	public static function counts(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array(
				'pages'   => 0,
				'sizes'   => 0,
				'pending' => false,
			);
		}
		$s = CatalogRepository::sizes_table();
		return array(
			'pages'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'", self::POST_TYPE ) ),
			'sizes'   => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$s}" ),
			'pending' => ActionScheduler::has_scheduled( self::SYNC_HOOK ),
		);
	}

	/**
	 * Settings saved: turning the pages on queues the first sync and a rewrite flush (next admin load); turning them
	 * off drops the /medidas/ rules now, so a later re-enable flushes again.
	 *
	 * @param bool $enabled Whether size pages are enabled after the save.
	 */
	public static function on_settings_saved( bool $enabled ): void {
		if ( $enabled ) {
			delete_option( self::REWRITE_VER_OPT );
			self::schedule_sync();
			return;
		}
		if ( '' === (string) get_option( self::REWRITE_VER_OPT, '' ) ) {
			return;
		}
		delete_option( self::REWRITE_VER_OPT );
		if ( function_exists( 'unregister_post_type' ) && post_type_exists( self::POST_TYPE ) ) {
			unregister_post_type( self::POST_TYPE );
		}
		\Motored\Core\Support\RewriteFlush::request();
	}

	/**
	 * Action Scheduler batch callback syncing 20 sizes per job.
	 *
	 * @param int $offset Zero-based size offset.
	 */
	public function run_sync_batch( int $offset = 0 ): void {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}
		$s    = CatalogRepository::sizes_table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, canonical FROM {$s} ORDER BY id ASC LIMIT %d OFFSET %d",
				20,
				max( 0, $offset )
			),
			ARRAY_A
		);
		$list = is_array( $rows ) ? $rows : array();
		foreach ( $list as $row ) {
			$this->upsert_size_post( (int) $row['id'], (string) $row['canonical'] );
		}
		if ( 20 === count( $list ) ) {
			ActionScheduler::schedule( time() + 1, self::SYNC_HOOK, array( $offset + 20 ), true );
		} else {
			self::unpublish_orphans();
		}
		self::reset();
		CompatCache::bump_catalog();
	}

	/**
	 * Last batch: a published size page whose size left the catalog goes back to draft (its URL then 404s instead of
	 * showing an empty page). Edited content is kept, so a size that comes back is published again by the next sync.
	 */
	private static function unpublish_orphans(): void {
		global $wpdb;
		$s   = CatalogRepository::sizes_table();
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				LEFT JOIN {$s} s ON s.canonical = pm.meta_value
				WHERE p.post_type = %s AND p.post_status = 'publish' AND s.id IS NULL
				LIMIT 200",
				self::META_CANONICAL,
				self::POST_TYPE
			)
		);
		foreach ( is_array( $ids ) ? $ids : array() as $id ) {
			wp_update_post(
				array(
					'ID'          => (int) $id,
					'post_status' => 'draft',
				)
			);
			update_post_meta( (int) $id, self::META_ORPHANED, '1' );
		}
	}

	/**
	 * Resolves a canonical or printed tire size to its `/medidas/{size}/` permalink.
	 *
	 * @param mixed  $url      Existing URL.
	 * @param string $raw_size Canonical or printed tire size.
	 */
	public function filter_size_page_url( $url, string $raw_size ): string {
		$parsed = SizeParser::parse( $raw_size );
		$canon  = null !== $parsed ? $parsed['canonical'] : trim( $raw_size );
		if ( '' === $canon ) {
			return is_string( $url ) ? $url : '';
		}
		$map = self::size_url_map();
		return $map[ $canon ] ?? ( is_string( $url ) ? $url : '' );
	}

	/**
	 * Enqueues storefront CSS/JS on size landing pages.
	 */
	public function enqueue_assets(): void {
		if ( function_exists( 'is_singular' ) && is_singular( self::POST_TYPE ) ) {
			StorefrontAssets::enqueue_compat_css();
			GarageAssets::enqueue();
		}
	}

	/**
	 * Populates SeoContext for singular size pages (with OG image + BreadcrumbList + WebPage + ItemList; never Product).
	 */
	public function prepare_seo_context(): void {
		if ( is_admin() || ! function_exists( 'is_singular' ) || ! is_singular( self::POST_TYPE ) ) {
			return;
		}
		$pid = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $pid <= 0 ) {
			return;
		}
		$canon = (string) get_post_meta( $pid, self::META_CANONICAL, true );
		if ( '' === $canon ) {
			return;
		}
		$sd        = self::size_data( $canon );
		$pids      = $sd['pids'];
		$indexable = count( $pids ) >= Config::index_min_products();
		$link      = function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : home_url( '/' );
		$archive   = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( self::POST_TYPE ) : home_url( '/' . self::BASE_SLUG . '/' );
		$brand     = SeoConfig::brand_name();
		$sep       = SeoConfig::title_separator();
		$title     = self::seo_title( $canon, $brand, $sep );
		$desc      = self::seo_description( $canon, count( $pids ), $sd['min_price'] );

		$og_image    = '';
		$og_image_id = 0;
		$items       = array();
		if ( ! empty( $pids ) && function_exists( 'wc_get_product' ) ) {
			foreach ( array_slice( $pids, 0, 12 ) as $prod_id ) {
				$product = wc_get_product( $prod_id );
				if ( ! $product instanceof \WC_Product ) {
					continue;
				}
				if ( '' === $og_image && function_exists( 'wp_get_attachment_image_url' ) ) {
					$img_id = (int) $product->get_image_id();
					if ( $img_id > 0 ) {
						$img = wp_get_attachment_image_url( $img_id, 'large' );
						if ( is_string( $img ) && '' !== $img ) {
							$og_image    = $img;
							$og_image_id = $img_id;
						}
					}
				}
				$items[] = array(
					'name' => $product->get_name(),
					'url'  => (string) get_permalink( $prod_id ),
				);
			}
		}

		$schema = array(
			array(
				'@type'       => 'WebPage',
				'@id'         => $link . '#webpage',
				'url'         => $link,
				'name'        => $title,
				'description' => $desc,
				'isPartOf'    => array( '@id' => home_url( '/' ) . '#website' ),
				'breadcrumb'  => array( '@id' => $link . '#breadcrumb' ),
			),
			array(
				'@type'           => 'BreadcrumbList',
				'@id'             => $link . '#breadcrumb',
				'itemListElement' => array(
					array(
						'@type'    => 'ListItem',
						'position' => 1,
						'name'     => __( 'Home', 'motored-core' ),
						'item'     => home_url( '/' ),
					),
					array(
						'@type'    => 'ListItem',
						'position' => 2,
						'name'     => __( 'Tire sizes', 'motored-core' ),
						'item'     => $archive,
					),
					array(
						'@type'    => 'ListItem',
						'position' => 3,
						'name'     => $canon,
						'item'     => $link,
					),
				),
			),
		);
		if ( ! empty( $items ) ) {
			$list_elements = array();
			foreach ( $items as $i => $item ) {
				$list_elements[] = array(
					'@type'    => 'ListItem',
					'position' => $i + 1,
					'name'     => $item['name'],
					'url'      => $item['url'],
				);
			}
			$schema[] = array(
				'@type'           => 'ItemList',
				'@id'             => $link . '#itemlist',
				'itemListElement' => $list_elements,
			);
		}

		$faq_node = HubPage::faq_node( $link, self::faq( $canon, $sd ) );
		if ( null !== $faq_node ) {
			$schema[] = $faq_node;
		}

		SeoContext::set(
			array(
				'title'       => $title,
				'description' => $desc,
				'canonical'   => $link,
				'robots'      => $indexable ? 'index,follow' : 'noindex,follow',
				'og_image'    => $og_image,
				'og_image_id' => $og_image_id,
				'og_type'     => 'website',
				'schema'      => $schema,
			)
		);
	}

	/**
	 * Shortcode callback for `[motored_medida]`. Contract 1.34: `part="head"` prints the breadcrumb + H1 + what the
	 * size means (on a size page) or the archive header (on `/medidas/`); `part="hub"` the archive directory grouped
	 * by rim; no `part` = the size page body (tires, meaning, equivalents, motorcycles, FAQ).
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public function shortcode( $atts = array() ): string {
		$atts       = shortcode_atts(
			array(
				'size' => '',
				'part' => '',
			),
			is_array( $atts ) ? $atts : array(),
			self::SHORTCODE
		);
		$part       = sanitize_key( (string) $atts['part'] );
		$is_archive = function_exists( 'is_post_type_archive' ) && is_post_type_archive( self::POST_TYPE );
		if ( 'hub' === $part ) {
			return self::hub_html();
		}
		if ( 'head' === $part && $is_archive ) {
			return self::head_html( '' );
		}
		$pid = function_exists( 'is_singular' ) && is_singular( self::POST_TYPE ) && function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
		if ( $pid <= 0 && function_exists( 'get_the_ID' ) ) {
			$pid = (int) get_the_ID();
		}
		$size = trim( (string) ( $atts['size'] ?? '' ) );
		if ( '' === $size && $pid > 0 ) {
			$size = (string) get_post_meta( $pid, self::META_CANONICAL, true );
		}
		if ( '' === $size ) {
			return '';
		}
		if ( 'head' === $part ) {
			return self::head_html( $size );
		}
		StorefrontAssets::enqueue_compat_css();
		GarageAssets::enqueue();

		$sd      = self::size_data( $size );
		$pids    = $sd['pids'];
		$meaning = self::meaning( $size );

		ob_start();
		?>
		<div class="motored-bike-page motored-size-page">
			<section class="motored-bike-section">
				<h2>
					<?php
					echo esc_html(
						sprintf(
							/* translators: 1: tire size, 2: matching product count. */
							__( 'Tires in size %1$s (%2$d)', 'motored-core' ),
							$size,
							count( $pids )
						)
					);
					?>
				</h2>
				<?php if ( empty( $pids ) ) : ?>
					<p class="motored-bike-section__empty"><?php esc_html_e( 'No in-stock tires in this exact size right now.', 'motored-core' ); ?></p>
				<?php else : ?>
					<?php
					// Same WooCommerce product cards as the motorcycle pages (theme may override via motored_bike_product_grid_html).
					echo BikeRenderer::render_product_grid( $pids ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce loop templates escape their own output.
					?>
				<?php endif; ?>
			</section>

			<?php if ( '' !== $meaning ) : ?>
				<section class="motored-bike-section motored-size-explain">
					<h2>
						<?php
						/* translators: %s: tire size. */
						echo esc_html( sprintf( __( 'What does %s mean?', 'motored-core' ), $size ) );
						?>
					</h2>
					<p class="motored-size-explain__text"><?php echo esc_html( $meaning ); ?></p>
					<p class="motored-size-explain__note"><?php esc_html_e( 'The same size can come in radial (R) or bias (-) construction: use the construction your motorcycle maker specifies.', 'motored-core' ); ?></p>
				</section>
			<?php endif; ?>

			<?php if ( ! empty( $sd['equivs'] ) ) : ?>
				<section class="motored-bike-section motored-size-equivs">
					<h2><?php esc_html_e( 'Approved equivalent sizes', 'motored-core' ); ?></h2>
					<ul class="motored-bike-hub__tags">
						<?php foreach ( $sd['equivs'] as $eq ) : ?>
							<li class="motored-bike-hub__tag">
								<?php if ( '' !== $eq['url'] ) : ?>
									<a href="<?php echo esc_url( $eq['url'] ); ?>"><strong class="motored-bike-hub__tag-size"><?php echo esc_html( $eq['canonical'] ); ?></strong></a>
								<?php else : ?>
									<strong class="motored-bike-hub__tag-size"><?php echo esc_html( $eq['canonical'] ); ?></strong>
								<?php endif; ?>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>

			<?php if ( ! empty( $sd['bikes'] ) ) : ?>
				<section class="motored-bike-section motored-size-bikes">
					<h2><?php esc_html_e( 'Motorcycles using this tire size', 'motored-core' ); ?></h2>
					<ul class="motored-bike-hub__tags">
						<?php foreach ( $sd['bikes'] as $bk ) : ?>
							<li class="motored-bike-hub__tag"><a href="<?php echo esc_url( $bk['url'] ); ?>"><?php echo esc_html( $bk['label'] ); ?></a></li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endif; ?>

			<?php echo HubPage::faq_html( self::faq( $size, $sd ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside the helper. ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Products, equivalents, motorcycles and lowest price of one size (memoized per request).
	 *
	 * @param string $canonical Canonical size.
	 * @return array{pids:list<int>,equivs:list<array{canonical:string,url:string}>,bikes:list<array{label:string,url:string}>,min_price:float|null}
	 */
	private static function size_data( string $canonical ): array {
		if ( isset( self::$data_memo[ $canonical ] ) ) {
			return self::$data_memo[ $canonical ];
		}
		$pids = self::matching_product_ids_for_size( $canonical );
		$min  = null;
		if ( ! empty( $pids ) && function_exists( 'wc_get_product' ) && function_exists( 'wc_get_price_to_display' ) ) {
			// Cheapest product by its stored `_price` (one query over every match), then its display price (taxes).
			global $wpdb;
			$in       = implode( ',', array_map( 'absint', $pids ) );
			$cheapest = (int) $wpdb->get_var( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_price' AND meta_value > 0 AND post_id IN ({$in}) ORDER BY meta_value + 0 ASC LIMIT 1" );
			$product  = $cheapest > 0 ? wc_get_product( $cheapest ) : null;
			$price    = $product instanceof \WC_Product ? (float) wc_get_price_to_display( $product ) : 0.0;
			$min      = $price > 0 ? $price : null;
		}
		self::$data_memo[ $canonical ] = array(
			'pids'      => $pids,
			'equivs'    => self::equivalents_for_size( $canonical ),
			'bikes'     => self::bikes_for_size( $canonical ),
			'min_price' => $min,
		);
		return self::$data_memo[ $canonical ];
	}

	/**
	 * What a size means in plain words ("A 120/70-17 tire is 120 mm wide, …"); '' when it cannot be parsed.
	 *
	 * @param string $canonical Canonical size.
	 */
	public static function meaning( string $canonical ): string {
		$p = SizeParser::parse( $canonical );
		if ( null === $p ) {
			return '';
		}
		$rim = (string) $p['rim'];
		if ( SizeParser::NOTATION_METRIC === $p['notation'] && null !== $p['aspect'] ) {
			$height = (int) round( (int) $p['width'] * (int) $p['aspect'] / 100 );
			return sprintf(
				/* translators: 1: tire size, 2: width in mm, 3: aspect ratio in percent, 4: sidewall height in mm, 5: rim diameter in inches. */
				__( 'A %1$s tire is %2$s mm wide, its sidewall height is %3$s%% of the width (about %4$s mm) and it fits a %5$s-inch rim.', 'motored-core' ),
				$canonical,
				$p['width'],
				(string) $p['aspect'],
				(string) $height,
				$rim
			);
		}
		if ( SizeParser::NOTATION_IMPERIAL === $p['notation'] ) {
			return sprintf(
				/* translators: 1: tire size, 2: width in inches, 3: width in mm, 4: rim diameter in inches. */
				__( 'A %1$s tire is %2$s inches wide (about %3$s mm) and fits a %4$s-inch rim.', 'motored-core' ),
				$canonical,
				$p['width'],
				(string) (int) round( (float) $p['width'] * 25.4 ),
				$rim
			);
		}
		return sprintf(
			/* translators: 1: tire size, 2: alphanumeric width code, 3: rim diameter in inches. */
			__( 'A %1$s tire uses the alphanumeric code %2$s for its width and fits a %3$s-inch rim.', 'motored-core' ),
			$canonical,
			$p['width'],
			$rim
		);
	}

	/**
	 * `<title>` for a tire size page: "Cubierta 150/70-17 para Moto | Precio y Stock | Motored" (<= 65 chars).
	 *
	 * @param string $canon     Canonical tire size (e.g. "150/70-17").
	 * @param string $site_name Store brand name.
	 * @param string $separator Title separator (`|` by default).
	 */
	public static function seo_title( string $canon, string $site_name, string $separator = '|' ): string {
		$canon     = trim( $canon );
		$site_name = trim( $site_name );
		$sep       = '' !== trim( $separator ) ? trim( $separator ) : '|';
		/* translators: %s: tire size. */
		$lead  = sprintf( __( 'Tire %s for Motorcycle', 'motored-core' ), $canon );
		$topic = __( 'Price and Stock', 'motored-core' );

		$full = '' !== $site_name
			? $lead . ' ' . $sep . ' ' . $topic . ' ' . $sep . ' ' . $site_name
			: $lead . ' ' . $sep . ' ' . $topic;
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $full, 'UTF-8' ) : strlen( $full );
		if ( $len <= 65 ) {
			return $full;
		}
		return '' !== $site_name ? $lead . ' ' . $sep . ' ' . $site_name : $lead;
	}

	/**
	 * Meta description for a tire size page using real stock count and lowest price (never claims stock when 0).
	 *
	 * @param string     $canon     Canonical tire size.
	 * @param int        $count     Matching in-stock product count.
	 * @param float|null $min_price Lowest real display price (null when unavailable).
	 */
	public static function seo_description( string $canon, int $count, ?float $min_price = null ): string {
		$canon = trim( $canon );
		if ( $count <= 0 ) {
			return sprintf(
				/* translators: %s: tire size. */
				__( 'Motorcycle tires %s: check available options, equivalent sizes and motorcycles using this size.', 'motored-core' ),
				$canon
			);
		}
		$count_str = function_exists( 'number_format_i18n' ) ? number_format_i18n( $count ) : (string) $count;
		$price_str = '';
		if ( null !== $min_price && $min_price > 0 ) {
			$raw       = function_exists( 'wc_price' ) ? wp_strip_all_tags( (string) wc_price( $min_price ) ) : '$' . number_format( $min_price, 0, ',', '.' );
			$clean     = preg_replace( '/\x{00A0}+|\s+/u', ' ', html_entity_decode( $raw, ENT_QUOTES, 'UTF-8' ) );
			$price_str = is_string( $clean ) ? trim( $clean ) : trim( $raw );
		}
		if ( '' !== $price_str ) {
			return sprintf(
				/* translators: 1: tire size, 2: product count, 3: lowest formatted price. */
				_n( 'Buy %1$s motorcycle tires: %2$s option in stock, from %3$s. Check prices, brands and motorcycles using this size.', 'Buy %1$s motorcycle tires: %2$s options in stock, from %3$s. Check prices, brands and motorcycles using this size.', $count, 'motored-core' ),
				$canon,
				$count_str,
				$price_str
			);
		}
		return sprintf(
			/* translators: 1: tire size, 2: product count. */
			_n( 'Buy %1$s motorcycle tires: %2$s option in stock. Check prices, brands and motorcycles using this size.', 'Buy %1$s motorcycle tires: %2$s options in stock. Check prices, brands and motorcycles using this size.', $count, 'motored-core' ),
			$canon,
			$count_str
		);
	}

	/**
	 * FAQ of a size page (visible and FAQPage JSON-LD), built only from catalog data.
	 *
	 * @param string                                                                                                                                $canonical Canonical size.
	 * @param array{pids:list<int>,equivs:list<array{canonical:string,url:string}>,bikes:list<array{label:string,url:string}>,min_price:float|null} $sd        Size data.
	 * @return list<array{q:string,a:string}>
	 */
	private static function faq( string $canonical, array $sd ): array {
		if ( ! Config::faq_enabled() ) {
			return array();
		}
		$faq = array();
		if ( ! empty( $sd['bikes'] ) ) {
			$faq[] = array(
				/* translators: %s: tire size. */
				'q' => sprintf( __( 'Which motorcycles use the %s tire size?', 'motored-core' ), $canonical ),
				'a' => sprintf(
					/* translators: 1: tire size, 2: comma-separated motorcycles. */
					__( 'From the factory, the %1$s size is used by %2$s, among others. Check the size of your exact model and year before buying.', 'motored-core' ),
					$canonical,
					implode( ', ', array_column( array_slice( $sd['bikes'], 0, 6 ), 'label' ) )
				),
			);
		}
		if ( ! empty( $sd['equivs'] ) ) {
			$faq[] = array(
				/* translators: %s: tire size. */
				'q' => sprintf( __( 'Which sizes are equivalent to %s?', 'motored-core' ), $canonical ),
				'a' => sprintf(
					/* translators: 1: tire size, 2: comma-separated equivalent sizes. */
					__( 'Approved equivalents of %1$s: %2$s. They keep the rim diameter; check that the load index and speed rating match or exceed your motorcycle\'s before switching.', 'motored-core' ),
					$canonical,
					implode( ', ', array_column( $sd['equivs'], 'canonical' ) )
				),
			);
		}
		$count = count( $sd['pids'] );
		if ( $count > 0 && null !== $sd['min_price'] ) {
			$price = function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( (string) wc_price( $sd['min_price'] ) ), ENT_QUOTES, 'UTF-8' ) : (string) $sd['min_price'];
			$faq[] = array(
				/* translators: %s: tire size. */
				'q' => sprintf( __( 'How much does a %s motorcycle tire cost?', 'motored-core' ), $canonical ),
				'a' => sprintf(
					/* translators: 1: number of tires in stock, 2: tire size, 3: lowest price. */
					_n( 'We have %1$s %2$s tire in stock, from %3$s.', 'We have %1$s %2$s tires in stock, from %3$s.', $count, 'motored-core' ),
					number_format_i18n( $count ),
					$canonical,
					$price
				),
			);
		}
		return $faq;
	}

	/**
	 * Header of a size page (breadcrumb, H1, what the size means) or of the `/medidas/` archive ('' size).
	 *
	 * @param string $canonical Canonical size, or '' for the archive.
	 */
	private static function head_html( string $canonical ): string {
		$archive = function_exists( 'get_post_type_archive_link' ) ? (string) get_post_type_archive_link( self::POST_TYPE ) : home_url( '/' . self::BASE_SLUG . '/' );
		$crumbs  = array(
			array(
				'name' => __( 'Home', 'motored-core' ),
				'url'  => home_url( '/' ),
			),
			array(
				'name' => __( 'Tire sizes', 'motored-core' ),
				'url'  => $archive,
			),
		);
		if ( '' !== $canonical ) {
			$crumbs[] = array(
				'name' => $canonical,
				'url'  => '',
			);
		}
		$last = count( $crumbs ) - 1;
		$out  = '<header class="motored-bike-head motored-bike-head--size"><nav class="motored-bike-crumbs" aria-label="' . esc_attr__( 'Breadcrumb', 'motored-core' ) . '"><ol class="motored-bike-crumbs__list">';
		foreach ( $crumbs as $i => $crumb ) {
			$out .= '<li class="motored-bike-crumbs__item">' . ( $i === $last
				? '<span aria-current="page">' . esc_html( $crumb['name'] ) . '</span>'
				: '<a href="' . esc_url( $crumb['url'] ) . '">' . esc_html( $crumb['name'] ) . '</a>' ) . '</li>';
		}
		$out .= '</ol></nav><h1 class="motored-bike-head__title">';
		if ( '' === $canonical ) {
			$out .= esc_html__( 'Motorcycle tire sizes', 'motored-core' ) . '</h1><p class="motored-bike-head__answer">'
				. esc_html__( 'Find your tire size to see the tires in stock, the approved equivalents and the motorcycles that use it.', 'motored-core' ) . '</p>';
			return $out . '</header>';
		}
		$out    .= '<span class="motored-bike-head__kicker">' . esc_html__( 'Motorcycle tires', 'motored-core' ) . '</span> ' . esc_html( $canonical ) . '</h1>';
		$meaning = self::meaning( $canonical );
		if ( '' !== $meaning ) {
			$out .= '<p class="motored-bike-head__answer">' . esc_html( $meaning ) . '</p>';
		}
		return $out . '</header>';
	}

	/**
	 * `/medidas/` directory: every size page grouped by rim diameter (from the cached size => URL map, 0 queries
	 * when warm).
	 */
	private static function hub_html(): string {
		$groups = array();
		foreach ( self::size_url_map() as $canon => $url ) {
			$parsed                   = SizeParser::parse( (string) $canon );
			$rim                      = null !== $parsed ? (int) $parsed['rim'] : 0;
			$groups[ $rim ][ $canon ] = $url;
		}
		if ( empty( $groups ) ) {
			return '';
		}
		ksort( $groups );
		$out = '<div class="motored-size-hub">';
		foreach ( $groups as $rim => $sizes ) {
			uksort( $sizes, 'strnatcmp' );
			$out .= '<section class="motored-size-hub__group"><h2 class="motored-bike-hub__title">'
				. ( $rim > 0
					/* translators: %s: rim diameter in inches. */
					? esc_html( sprintf( __( 'Rim %s"', 'motored-core' ), (string) $rim ) )
					: esc_html__( 'Other sizes', 'motored-core' ) )
				. '</h2><ul class="motored-bike-hub__tags">';
			foreach ( $sizes as $canon => $url ) {
				$out .= '<li class="motored-bike-hub__tag"><a href="' . esc_url( $url ) . '"><strong class="motored-bike-hub__tag-size">' . esc_html( (string) $canon ) . '</strong></a></li>';
			}
			$out .= '</ul></section>';
		}
		return $out . '</div>';
	}

	/**
	 * Ensures `[motored_medida]` renders on singular size pages even when marker was removed.
	 *
	 * @param mixed $content Post content.
	 */
	public function ensure_singular_rendered( $content ): string {
		$html = is_string( $content ) ? $content : '';
		if ( is_admin() || ! function_exists( 'is_singular' ) || ! is_singular( self::POST_TYPE ) || str_contains( $html, 'motored-bike-page' ) ) {
			return $html;
		}
		return $html . $this->shortcode();
	}

	/**
	 * Upserts one size landing post keyed by `_motored_size_canonical`.
	 *
	 * @param int    $size_id   Size ID.
	 * @param string $canonical Canonical size.
	 */
	private function upsert_size_post( int $size_id, string $canonical ): void {
		if ( $size_id <= 0 || '' === $canonical ) {
			return;
		}
		global $wpdb;
		$existing_id = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT p.ID
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
				WHERE p.post_type = %s AND pm.meta_value = %s
				LIMIT 1",
				self::META_CANONICAL,
				self::POST_TYPE,
				$canonical
			)
		);
		$title       = sprintf(
			/* translators: %s: canonical tire size. */
			__( 'Tire %s', 'motored-core' ),
			$canonical
		);
		$slug      = sanitize_title( str_replace( array( '/', '.' ), '-', $canonical ) );
		$indexable = count( self::matching_product_ids_for_size( $canonical ) ) >= Config::index_min_products();

		if ( $existing_id <= 0 ) {
			$pid = wp_insert_post(
				array(
					'post_type'    => self::POST_TYPE,
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_content' => self::CONTENT_MARKER,
				),
				true
			);
			if ( is_int( $pid ) && $pid > 0 ) {
				update_post_meta( $pid, self::META_CANONICAL, $canonical );
				update_post_meta( $pid, self::META_SYNCED_TITLE, $title );
				update_post_meta( $pid, self::META_SYNCED_BODY, self::CONTENT_MARKER );
				update_post_meta( $pid, SitemapFilters::INDEXABLE_META, $indexable ? '1' : '0' );
			}
			return;
		}

		update_post_meta( $existing_id, SitemapFilters::INDEXABLE_META, $indexable ? '1' : '0' );
		// A size that left the catalog and came back: publish again only the pages this sync unpublished (marker meta);
		// a page the owner set to draft, private or trash stays as is.
		if ( '1' === (string) get_post_meta( $existing_id, self::META_ORPHANED, true ) ) {
			delete_post_meta( $existing_id, self::META_ORPHANED );
			if ( 'draft' === get_post_status( $existing_id ) ) {
				wp_update_post(
					array(
						'ID'          => $existing_id,
						'post_status' => 'publish',
					)
				);
			}
		}
	}

	/**
	 * Cached canonical_size => permalink map.
	 *
	 * @return array<string,string>
	 */
	private static function size_url_map(): array {
		if ( null !== self::$url_map ) {
			return self::$url_map;
		}
		self::$url_map = CompatCache::remember(
			'size_page_urls_v1',
			static function (): array {
				global $wpdb;
				if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! isset( $wpdb->posts, $wpdb->postmeta ) ) {
					return array();
				}
				$rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT p.ID, pm.meta_value AS canon
						FROM {$wpdb->posts} p
						INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
						WHERE p.post_type = %s AND p.post_status = 'publish'",
						self::META_CANONICAL,
						self::POST_TYPE
					),
					ARRAY_A
				);
				$map  = array();
				foreach ( is_array( $rows ) ? $rows : array() as $row ) {
					$url = function_exists( 'get_permalink' ) ? get_permalink( (int) $row['ID'] ) : '';
					if ( is_string( $url ) && '' !== $url ) {
						$map[ (string) $row['canon'] ] = $url;
					}
				}
				return $map;
			},
			CompatCache::BUCKET_CATALOG,
			CompatCache::TTL_CATALOG
		);
		return self::$url_map;
	}

	/**
	 * Lists published in-stock product IDs carrying a given canonical tire size.
	 *
	 * @param string $canonical Canonical size.
	 * @return list<int>
	 */
	private static function matching_product_ids_for_size( string $canonical ): array {
		$size = CatalogRepository::find_size_by_canonical( $canonical );
		if ( null === $size ) {
			return array();
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$idx  = ProductIndexRepository::table();
		$rows = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT i.product_id
				FROM {$idx} i
				INNER JOIN {$wpdb->posts} p ON p.ID = i.product_id
				WHERE p.post_type = 'product' AND p.post_status = 'publish' AND i.in_stock = 1
					AND (i.front_size_id = %d OR i.rear_size_id = %d)
				ORDER BY i.product_id DESC",
				(int) $size['id'],
				(int) $size['id']
			)
		);
		return array_values( array_filter( array_map( 'intval', is_array( $rows ) ? $rows : array() ), static fn( int $id ): bool => $id > 0 ) );
	}

	/**
	 * Lists approved target equivalents for a canonical size.
	 *
	 * @param string $canonical Canonical size.
	 * @return list<array{canonical:string,url:string}>
	 */
	private static function equivalents_for_size( string $canonical ): array {
		$size = CatalogRepository::find_size_by_canonical( $canonical );
		if ( null === $size ) {
			return array();
		}
		$eqs = CatalogRepository::equivalences_from_sizes_batch( array( (int) $size['id'] ) );
		$map = self::size_url_map();
		$out = array();
		foreach ( $eqs as $eq ) {
			$c     = (string) $eq['target_canonical'];
			$out[] = array(
				'canonical' => $c,
				'url'       => $map[ $c ] ?? '',
			);
		}
		return $out;
	}

	/**
	 * Lists published bike pages using this size as an OEM fitment.
	 *
	 * @param string $canonical Canonical size.
	 * @return list<array{label:string,url:string}>
	 */
	private static function bikes_for_size( string $canonical ): array {
		$size = CatalogRepository::find_size_by_canonical( $canonical );
		if ( null === $size ) {
			return array();
		}
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$f    = CatalogRepository::fitments_table();
		$v    = CatalogRepository::versions_table();
		$m    = CatalogRepository::models_table();
		$b    = CatalogRepository::brands_table();
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DISTINCT v.slug, b.name AS brand_name, m.name AS model_name
				FROM {$f} f
				INNER JOIN {$v} v ON v.id = f.version_id
				INNER JOIN {$m} m ON m.id = v.model_id
				INNER JOIN {$b} b ON b.id = m.brand_id
				WHERE f.size_id = %d AND f.fit_type = %s AND v.status = 'published'
				ORDER BY b.name ASC, m.name ASC
				LIMIT 24",
				(int) $size['id'],
				TireSpecs::FIT_OEM
			),
			ARRAY_A
		);
		$urls = HubLinks::version_slug_url_map();
		$seen = array();
		$out  = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$u = $urls[ (string) $row['slug'] ] ?? '';
			if ( '' === $u || isset( $seen[ $u ] ) ) {
				continue;
			}
			$seen[ $u ] = true;
			$out[]      = array(
				'label' => trim( (string) $row['brand_name'] . ' ' . (string) $row['model_name'] ),
				'url'   => $u,
			);
		}
		return $out;
	}

	/**
	 * Resets per-request memo (for unit tests).
	 */
	public static function reset(): void {
		self::$url_map   = null;
		self::$data_memo = array();
	}
}
