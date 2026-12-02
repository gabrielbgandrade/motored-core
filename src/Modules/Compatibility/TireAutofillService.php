<?php
/**
 * Safe 2-pass tire specification auto-fill service (dry-run preview, kit inheritance from unit tires,
 * Action Scheduler batch processing and WP-CLI execution).
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Compatibility;

use Motored\Core\Integration\ActionScheduler;
use Motored\Core\Integration\WooCommerce\AttributeHooks;
use Motored\Core\Modules\CatalogFilters\SnapshotInvalidator;
use Motored\Core\Support\SearchText;
use Motored\Core\Support\Db;

defined( 'ABSPATH' ) || exit;

/**
 * Populates tire technical attributes and kit sheets from product titles without touching prices,
 * stock, titles, slugs or SEO metadata. Never overwrites already-filled products unless explicitly asked.
 */
final class TireAutofillService {

	public const BATCH_HOOK = 'motored_compat_autofill_batch';
	public const JOB_OPTION = 'motored_compat_autofill_job';
	public const BATCH_SIZE = 25;
	public const JOB_LOCK   = 'motored_compat_autofill_lock';

	/**
	 * Per-request memoized fitment stats.
	 *
	 * @var array{by_size:array<string,array{front:int,rear:int}>,pairs:array<string,int>}|null
	 */
	private static ?array $fitment_stats_memo = null;

	/**
	 * Registers the Action Scheduler batch hook (called only in admin/cron/cli contexts).
	 */
	public function register(): void {
		add_action( self::BATCH_HOOK, array( $this, 'run_batch_action' ), 10, 3 );
	}

	/**
	 * Builds a dry-run analysis of published simple products in 2 passes (units first, then kits).
	 *
	 * @param bool $only_empty Skip products that already have managed tire attributes (default: true).
	 * @return array{
	 *   counts:array{total:int,ready:int,review:int,already_filled:int,skipped:int,kits_enriched:int,kits_partial:int,kits_plain:int},
	 *   items:list<array<string,mixed>>
	 * }
	 */
	public static function analyze_catalog( bool $only_empty = true ): array {
		$products      = self::load_catalog_products();
		$fitment_stats = self::load_fitment_stats();
		$unit_index    = array();

		$counts = array(
			'total'          => count( $products ),
			'ready'          => 0,
			'review'         => 0,
			'already_filled' => 0,
			'skipped'        => 0,
			'kits_enriched'  => 0,
			'kits_partial'   => 0,
			'kits_plain'     => 0,
		);

		$unit_rows = array();
		$kit_rows  = array();
		$other     = array();

		// Pass 0 + Pass 1: harvest already-filled unit tires into the inheritance index, and parse candidate units/kits.
		foreach ( $products as $p ) {
			$existing_pos = (string) $p['existing_pos'];
			if ( '' !== $existing_pos ) {
				if ( in_array( $existing_pos, array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_BOTH ), true ) ) {
					$u_entry = self::unit_entry_from_existing( $p );
					if ( null !== $u_entry ) {
						$unit_index[] = $u_entry;
					}
				}
			}
			if ( $only_empty && ! empty( $p['existing_attrs'] ) ) {
					++$counts['already_filled'];
					$other[] = array(
						'id'              => $p['id'],
						'title'           => $p['title'],
						'brand'           => $p['brand'],
						'bucket'          => 'already_filled',
						'status'          => 'already_filled',
						'reason'          => 'already_filled',
						'kind'            => TireSpecs::POS_KIT === $existing_pos ? 'kit' : 'unit',
						'confidence'      => '',
						'input'           => array(),
						'notes'           => array(),
						'errors'          => array(),
						'kit_enrichment'  => '',
						'source_front_id' => 0,
						'source_rear_id'  => 0,
					);
					continue;
			}

			$draft = TireTitleParser::parse_product( $p, $fitment_stats );
			if ( 'parsed' !== $draft['status'] ) {
				++$counts['skipped'];
				$other[] = array(
					'id'              => $p['id'],
					'title'           => $p['title'],
					'brand'           => $p['brand'],
					'bucket'          => 'skipped',
					'status'          => 'skip',
					'reason'          => $draft['reason'],
					'kind'            => '',
					'confidence'      => '',
					'input'           => array(),
					'notes'           => array(),
					'errors'          => array(),
					'kit_enrichment'  => '',
					'source_front_id' => 0,
					'source_rear_id'  => 0,
				);
				continue;
			}

			$row = array_merge(
				array(
					'id'     => $p['id'],
					'title'  => $p['title'],
					'brand'  => $p['brand'],
					'bucket' => 'review',
					'errors' => array(),
				),
				$draft
			);

			if ( 'kit' === $draft['kind'] ) {
				$kit_rows[] = $row;
			} else {
				// Register parsed unit tire in the in-memory index so Pass 2 kits can inherit its specs.
				$u_entry = self::unit_entry_from_draft( $p['id'], $draft );
				if ( null !== $u_entry ) {
					$unit_index[] = $u_entry;
				}
				$unit_rows[] = $row;
			}
		}

		// Validate Pass 1 unit rows via TireAttributePlan.
		$final_units = array();
		foreach ( $unit_rows as $row ) {
			$plan          = TireAttributePlan::build( $row['input'] );
			$row['errors'] = $plan['errors'];
			$valid         = empty( $plan['errors'] ) && ( null !== $plan['terms'][ TireSpecs::ATTR_FRONT_SIZE ] || null !== $plan['terms'][ TireSpecs::ATTR_REAR_SIZE ] );
			if ( $valid && TireTitleParser::CONF_HIGH === $row['confidence'] ) {
				$row['bucket'] = 'ready';
				++$counts['ready'];
			} else {
				$row['bucket'] = 'review';
				++$counts['review'];
			}
			$final_units[] = $row;
		}

		// Pass 2: enrich kits from the combined unit index (existing + Pass 1 units), then validate via TireAttributePlan.
		$final_kits = array();
		foreach ( $kit_rows as $row ) {
			$enriched = TireTitleParser::enrich_kit_from_units( $row, $unit_index );
			$plan     = TireAttributePlan::build( $enriched['input'] );

			$enriched['errors'] = $plan['errors'];
			$valid              = empty( $plan['errors'] ) && null !== $plan['terms'][ TireSpecs::ATTR_FRONT_SIZE ] && null !== $plan['terms'][ TireSpecs::ATTR_REAR_SIZE ];

			if ( 'matched' === $enriched['kit_enrichment'] ) {
				++$counts['kits_enriched'];
			} elseif ( 'partial' === $enriched['kit_enrichment'] ) {
				++$counts['kits_partial'];
			} else {
				++$counts['kits_plain'];
			}

			if ( $valid && TireTitleParser::CONF_HIGH === $enriched['confidence'] ) {
				$enriched['bucket'] = 'ready';
				++$counts['ready'];
			} else {
				$enriched['bucket'] = 'review';
				++$counts['review'];
			}
			$final_kits[] = $enriched;
		}

		return array(
			'counts' => $counts,
			'items'  => array_merge( $final_units, $final_kits, $other ),
		);
	}

	/**
	 * Produces a single-product suggestion for the "Fill from product title" button on the edit screen.
	 *
	 * @param int $product_id Product ID.
	 * @return array<string,mixed>|null
	 */
	public static function suggest_for_product( int $product_id ): ?array {
		if ( $product_id <= 0 || ! function_exists( 'get_post' ) ) {
			return null;
		}
		$post = get_post( $product_id );
		if ( ! $post instanceof \WP_Post || 'product' !== $post->post_type ) {
			return null;
		}
		$brand_terms = taxonomy_exists( 'product_brand' ) ? wp_get_object_terms( $product_id, 'product_brand', array( 'fields' => 'names' ) ) : array();
		$tag_terms   = wp_get_object_terms( $product_id, 'product_tag', array( 'fields' => 'names' ) );
		$cat_terms   = wp_get_object_terms( $product_id, 'product_cat', array( 'fields' => 'names' ) );

		$bundle = array(
			'id'         => $product_id,
			'title'      => (string) $post->post_title,
			'brand'      => is_array( $brand_terms ) && ! empty( $brand_terms ) ? (string) $brand_terms[0] : '',
			'tags'       => is_array( $tag_terms ) ? array_values( array_map( 'strval', $tag_terms ) ) : array(),
			'categories' => is_array( $cat_terms ) ? array_values( array_map( 'strval', $cat_terms ) ) : array(),
		);

		$draft = TireTitleParser::parse_product( $bundle, self::load_fitment_stats() );
		if ( 'parsed' !== $draft['status'] ) {
			return null;
		}
		if ( 'kit' === $draft['kind'] ) {
			$draft = TireTitleParser::enrich_kit_from_units( $draft, self::load_existing_unit_index() );
		}
		return $draft;
	}

	/**
	 * Schedules an Action Scheduler batch job to apply the given list of product entries (units first, then kits).
	 *
	 * @param list<array{id:int,kind:string,input:array<string,string>}> $entries   Validated items to apply.
	 * @param bool                                                       $overwrite Whether to overwrite already-filled products.
	 * @return array<string,mixed> Initial job state.
	 */
	public static function schedule_job( array $entries, bool $overwrite = false ): array {
		if ( ! Db::acquire_option_lock( self::JOB_LOCK ) ) {
			return array( 'status' => 'busy' );
		}
		try {
			$current = self::job_status();
			if ( 'running' === ( $current['status'] ?? '' ) ) {
				return array( 'status' => 'busy' );
			}
			// Ensure units always execute before kits.
			usort(
				$entries,
				static function ( array $a, array $b ): int {
					$ka = 'kit' === ( $a['kind'] ?? '' ) ? 1 : 0;
					$kb = 'kit' === ( $b['kind'] ?? '' ) ? 1 : 0;
					return $ka !== $kb ? ( $ka <=> $kb ) : ( (int) $a['id'] <=> (int) $b['id'] );
				}
			);

			$job = array(
				'generation'  => wp_generate_uuid4(),
				'status'      => empty( $entries ) ? 'done' : 'running',
				'total'       => count( $entries ),
				'processed'   => 0,
				'applied'     => 0,
				'skipped'     => 0,
				'errors'      => 0,
				'overwrite'   => $overwrite,
				'queue'       => $entries,
				'started_at'  => gmdate( 'Y-m-d H:i:s' ),
				'finished_at' => empty( $entries ) ? gmdate( 'Y-m-d H:i:s' ) : '',
			);

			update_option( self::JOB_OPTION, $job, false );

		} finally {
			self::release_job_lock();
		}

		if ( ! empty( $entries ) ) {
			if ( ActionScheduler::available() ) {
				ActionScheduler::schedule( time() + 1, self::BATCH_HOOK, array( $job['generation'], 0, 0 ), true );
			} else {
				// Fallback when Action Scheduler is not available: process synchronously.
				$job = self::run_all_batches_sync( (string) $job['generation'] ) ?? array( 'status' => 'stale' );
			}
		}

		return $job;
	}

	/**
	 * Action Scheduler callback: processes one batch of BATCH_SIZE products and queues the next tick.
	 *
	 * @param string $generation Job identity.
	 * @param int    $cursor Expected processed count.
	 * @param int    $attempt Lock-contention retry count.
	 */
	public function run_batch_action( string $generation = '', int $cursor = 0, int $attempt = 0 ): void {
		if ( '' === $generation || $cursor < 0 || $attempt < 0 || $attempt > 3 ) {
			return;
		}
		$result = self::process_next_batch( $generation, $cursor );
		if ( 'busy' === ( $result['status'] ?? '' ) && $attempt < 3 && ActionScheduler::available() ) {
			ActionScheduler::schedule( time() + 15, self::BATCH_HOOK, array( $generation, $cursor, $attempt + 1 ), true );
		}
	}

	/**
	 * Processes one batch from the persisted job queue and schedules the next batch if items remain.
	 *
	 * @param string|null $generation Expected job identity, or null for an explicit admin step.
	 * @param int|null    $cursor Expected processed count, or null for a synchronous runner.
	 * @return array<string,mixed>|null Updated job state.
	 */
	public static function process_next_batch( ?string $generation = null, ?int $cursor = null ): ?array {
		if ( ! Db::acquire_option_lock( self::JOB_LOCK ) ) {
			return array( 'status' => 'busy' );
		}
		try {
			$job = self::job_status();
			if ( null === $job || 'running' !== ( $job['status'] ?? '' ) ) {
				return $job;
			}
			if ( ( null !== $generation && (string) ( $job['generation'] ?? '' ) !== $generation ) || ( null !== $cursor && (int) ( $job['processed'] ?? 0 ) !== $cursor ) ) {
				return array( 'status' => 'stale' );
			}
			// Jobs created before generation IDs were introduced are resumed only by an explicit step.
			if ( empty( $job['generation'] ) ) {
				$job['generation'] = wp_generate_uuid4();
			}

			$queue     = is_array( $job['queue'] ?? null ) ? $job['queue'] : array();
			$overwrite = ! empty( $job['overwrite'] );
			$batch     = array_splice( $queue, 0, self::BATCH_SIZE );

			foreach ( $batch as $item ) {
				$pid   = (int) ( $item['id'] ?? 0 );
				$input = is_array( $item['input'] ?? null ) ? $item['input'] : array();
				++$job['processed'];
				$res = self::apply_single( $pid, $input, $overwrite );
				if ( 'applied' === $res ) {
					++$job['applied'];
				} elseif ( 'skipped' === $res ) {
					++$job['skipped'];
				} else {
					++$job['errors'];
				}
			}

			$job['queue'] = array_values( $queue );
			if ( empty( $queue ) ) {
				$job['status']      = 'done';
				$job['finished_at'] = gmdate( 'Y-m-d H:i:s' );
				update_option( self::JOB_OPTION, $job, false );
				CompatCache::bump_matches();
				SnapshotInvalidator::invalidate_now();
				return $job;
			}

			update_option( self::JOB_OPTION, $job, false );
			if ( ActionScheduler::available() ) {
				ActionScheduler::schedule( time() + 2, self::BATCH_HOOK, array( $job['generation'], (int) $job['processed'], 0 ), true );
			}
			return $job;
		} finally {
			self::release_job_lock();
		}
	}

	/**
	 * Processes all queued batches synchronously (used by WP-CLI or when Action Scheduler is absent).
	 *
	 * @param string|null $expected_generation Restrict execution to the job created by the caller.
	 * @return array<string,mixed>|null Final job state.
	 */
	public static function run_all_batches_sync( ?string $expected_generation = null ): ?array {
		$job        = self::job_status();
		$generation = is_array( $job ) ? (string) ( $job['generation'] ?? '' ) : '';
		if ( null !== $expected_generation && $generation !== $expected_generation ) {
			return array( 'status' => 'stale' );
		}
		while ( null !== $job && 'running' === ( $job['status'] ?? '' ) ) {
			$job = self::process_next_batch( $generation );
			if ( is_array( $job ) && '' === $generation && ! empty( $job['generation'] ) ) {
				$generation = (string) $job['generation'];
			}
		}
		return $job;
	}

	/**
	 * Applies a validated tire input array to a single simple product via TireAttributePlan + ProductTireAdmin::apply_plan().
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string,string> $input      Form values for TireAttributePlan::build().
	 * @param bool                 $overwrite  Whether to overwrite if pa_posicion is already set.
	 * @return string 'applied'|'skipped'|'error'
	 */
	public static function apply_single( int $product_id, array $input, bool $overwrite = false ): string {
		if ( $product_id <= 0 || ! function_exists( 'wc_get_product' ) ) {
			return 'error';
		}
		$product = wc_get_product( $product_id );
		if ( ! $product instanceof \WC_Product || ! $product->is_type( 'simple' ) ) {
			return 'skipped';
		}
		if ( ! $overwrite ) {
			foreach ( TireAttributePlan::MANAGED as $attribute ) {
				$taxonomy = AttributeHooks::taxonomy_name( $attribute );
				if ( taxonomy_exists( $taxonomy ) && has_term( '', $taxonomy, $product_id ) ) {
					return 'skipped';
				}
			}
			if ( '' !== $product->get_meta( KitSpec::META, true ) ) {
				return 'skipped';
			}
		}

		$plan = TireAttributePlan::build( $input );
		if ( ! empty( $plan['errors'] ) ) {
			return 'error';
		}
		if ( null === $plan['terms'][ TireSpecs::ATTR_FRONT_SIZE ] && null === $plan['terms'][ TireSpecs::ATTR_REAR_SIZE ] ) {
			return 'error';
		}

		ProductTireAdmin::apply_plan( $product, $plan, null );
		$product->save();
		ProductIndexSync::sync_product( $product_id );

		return 'applied';
	}

	/**
	 * Returns the current or most recent autofill job state, or null.
	 *
	 * @return array<string,mixed>|null
	 */
	public static function job_status(): ?array {
		$job = get_option( self::JOB_OPTION, null );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Cancels an active autofill job or clears a completed job notice.
	 */
	public static function clear_job(): bool {
		if ( ! Db::acquire_option_lock( self::JOB_LOCK ) ) {
			return false;
		}
		try {
			ActionScheduler::unschedule_hook( self::BATCH_HOOK );
			delete_option( self::JOB_OPTION );
			return true;
		} finally {
			self::release_job_lock();
		}
	}

	/** Releases the insert-only database lock, including stale option cache entries. */
	private static function release_job_lock(): void {
		wp_cache_delete( self::JOB_LOCK, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		delete_option( self::JOB_LOCK );
	}

	/**
	 * Loads aggregated front/rear fitment counts and front+rear pairs from motored_compat_fitments (2 SQL queries).
	 *
	 * @return array{by_size:array<string,array{front:int,rear:int}>,pairs:array<string,int>}
	 */
	public static function load_fitment_stats(): array {
		if ( null !== self::$fitment_stats_memo ) {
			return self::$fitment_stats_memo;
		}
		global $wpdb;
		$empty = array(
			'by_size' => array(),
			'pairs'   => array(),
		);
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return $empty;
		}

		$fitments = CatalogRepository::fitments_table();
		$sizes    = CatalogRepository::sizes_table();

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed plugin tables, admin/CLI maintenance only.
		$by_size_rows = $wpdb->get_results(
			"SELECT s.canonical, f.position, COUNT(DISTINCT f.version_id) AS cnt
			FROM {$fitments} f
			INNER JOIN {$sizes} s ON s.id = f.size_id
			WHERE f.position IN ('front', 'rear')
			GROUP BY s.canonical, f.position",
			ARRAY_A
		);

		$pair_rows = $wpdb->get_results(
			"SELECT sf.canonical AS front_c, sr.canonical AS rear_c, COUNT(DISTINCT ff.version_id) AS cnt
			FROM {$fitments} ff
			INNER JOIN {$fitments} fr ON fr.version_id = ff.version_id AND ff.position = 'front' AND fr.position = 'rear'
			INNER JOIN {$sizes} sf ON sf.id = ff.size_id
			INNER JOIN {$sizes} sr ON sr.id = fr.size_id
			GROUP BY sf.canonical, sr.canonical",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$by_size = array();
		foreach ( is_array( $by_size_rows ) ? $by_size_rows : array() as $r ) {
			$canon = (string) ( $r['canonical'] ?? '' );
			$pos   = (string) ( $r['position'] ?? '' );
			if ( '' === $canon || ! in_array( $pos, array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR ), true ) ) {
				continue;
			}
			if ( ! isset( $by_size[ $canon ] ) ) {
				$by_size[ $canon ] = array(
					'front' => 0,
					'rear'  => 0,
				);
			}
			$by_size[ $canon ][ $pos ] = (int) ( $r['cnt'] ?? 0 );
		}

		$pairs = array();
		foreach ( is_array( $pair_rows ) ? $pair_rows : array() as $r ) {
			$fc = (string) ( $r['front_c'] ?? '' );
			$rc = (string) ( $r['rear_c'] ?? '' );
			if ( '' !== $fc && '' !== $rc ) {
				$pairs[ $fc . '|' . $rc ] = (int) ( $r['cnt'] ?? 0 );
			}
		}

		self::$fitment_stats_memo = array(
			'by_size' => $by_size,
			'pairs'   => $pairs,
		);
		return self::$fitment_stats_memo;
	}

	/**
	 * Loads published simple products with their brands, categories, tags and existing tire attributes (2 SQL queries).
	 *
	 * @return list<array{
	 *   id:int,
	 *   title:string,
	 *   brand:string,
	 *   tags:list<string>,
	 *   categories:list<string>,
	 *   existing_pos:string,
	 *   existing_attrs:array<string,array{slug:string,name:string}>
	 * }>
	 */
	private static function load_catalog_products(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}

		$posts = $wpdb->posts;
		$tr    = $wpdb->term_relationships;
		$tt    = $wpdb->term_taxonomy;
		$t     = $wpdb->terms;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Admin/CLI catalog analysis over fixed core tables.
		$rows = $wpdb->get_results(
			"SELECT p.ID AS id, p.post_title AS title
			FROM {$posts} p
			WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
				AND p.post_parent = 0
			ORDER BY p.ID ASC",
			ARRAY_A
		);
		if ( ! is_array( $rows ) || empty( $rows ) ) {
			return array();
		}

		$by_id = array();
		foreach ( $rows as $r ) {
			$pid = (int) ( $r['id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$by_id[ $pid ] = array(
				'id'             => $pid,
				'title'          => (string) ( $r['title'] ?? '' ),
				'brand'          => '',
				'tags'           => array(),
				'categories'     => array(),
				'product_type'   => 'simple',
				'existing_pos'   => '',
				'existing_attrs' => array(),
			);
		}

		$ids_in = implode( ',', array_keys( $by_id ) );
		$taxes  = array( 'product_type', 'product_brand', 'product_cat', 'product_tag' );
		foreach ( TireAttributePlan::MANAGED as $attr_slug ) {
			$taxes[] = 'pa_' . $attr_slug;
		}
		$tax_in = "'" . implode( "','", array_map( 'esc_sql', $taxes ) ) . "'";

		$term_rows = $wpdb->get_results(
			"SELECT tr.object_id AS id, tt.taxonomy AS taxonomy, t.slug AS slug, t.name AS name
			FROM {$tr} tr
			INNER JOIN {$tt} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ({$tax_in})
			INNER JOIN {$t} t ON t.term_id = tt.term_id
			WHERE tr.object_id IN ({$ids_in})",
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( is_array( $term_rows ) ? $term_rows : array() as $tr_row ) {
			$pid = (int) ( $tr_row['id'] ?? 0 );
			if ( ! isset( $by_id[ $pid ] ) ) {
				continue;
			}
			$tax  = (string) ( $tr_row['taxonomy'] ?? '' );
			$slug = (string) ( $tr_row['slug'] ?? '' );
			$name = (string) ( $tr_row['name'] ?? '' );
			if ( 'product_type' === $tax ) {
				$by_id[ $pid ]['product_type'] = $slug;
			} elseif ( 'product_brand' === $tax && '' === $by_id[ $pid ]['brand'] ) {
				$by_id[ $pid ]['brand'] = $name;
			} elseif ( 'product_tag' === $tax ) {
				$by_id[ $pid ]['tags'][] = $name;
			} elseif ( 'product_cat' === $tax ) {
				$by_id[ $pid ]['categories'][] = $name;
			} elseif ( str_starts_with( $tax, 'pa_' ) ) {
				$attr_key = substr( $tax, 3 );
				if ( ! isset( $by_id[ $pid ]['existing_attrs'][ $attr_key ] ) ) {
					$by_id[ $pid ]['existing_attrs'][ $attr_key ] = array(
						'slug' => $slug,
						'name' => $name,
					);
				}
				if ( TireSpecs::ATTR_POSITION === $attr_key ) {
					$by_id[ $pid ]['existing_pos'] = TireSpecs::normalize_position( $slug );
				}
			}
		}

		$simple = array();
		foreach ( $by_id as $item ) {
			if ( 'simple' !== $item['product_type'] ) {
				continue;
			}
			unset( $item['product_type'] );
			$simple[] = $item;
		}
		return $simple;
	}

	/**
	 * Loads already-filled unit tires into the inheritance index (used by single-product kit suggestions).
	 *
	 * @return list<array{id:int,brand_norm:string,model_norm:string,canonical:string,position:string,designation:string,load:string,speed:string,construction:string,tube:string,line:string}>
	 */
	private static function load_existing_unit_index(): array {
		$out = array();
		foreach ( self::load_catalog_products() as $p ) {
			if ( in_array( $p['existing_pos'], array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR, TireSpecs::POS_BOTH ), true ) ) {
				$entry = self::unit_entry_from_existing( $p );
				if ( null !== $entry ) {
					$out[] = $entry;
				}
			}
		}
		return $out;
	}

	/**
	 * Builds a unit-index record from a product whose attributes are already saved.
	 *
	 * @param array<string,mixed> $p Product row from load_catalog_products().
	 * @return array{id:int,brand_norm:string,model_norm:string,canonical:string,position:string,designation:string,load:string,speed:string,construction:string,tube:string,line:string}|null
	 */
	private static function unit_entry_from_existing( array $p ): ?array {
		$attrs = is_array( $p['existing_attrs'] ?? null ) ? $p['existing_attrs'] : array();
		$pos   = (string) ( $p['existing_pos'] ?? '' );
		$raw   = TireSpecs::POS_REAR === $pos
			? (string) ( $attrs[ TireSpecs::ATTR_REAR_SIZE ]['name'] ?? $attrs[ TireSpecs::ATTR_FRONT_SIZE ]['name'] ?? '' )
			: (string) ( $attrs[ TireSpecs::ATTR_FRONT_SIZE ]['name'] ?? $attrs[ TireSpecs::ATTR_REAR_SIZE ]['name'] ?? '' );
		$canon = '' !== $raw ? SizeParser::canonical( $raw ) : null;
		if ( null === $canon ) {
			return null;
		}
		$parsed = SizeParser::parse( $canon );
		$const  = TireSpecs::normalize_construction( (string) ( $attrs[ TireSpecs::ATTR_CONSTRUCTION ]['slug'] ?? '' ) );
		$speed  = strtoupper( (string) ( $attrs[ TireSpecs::ATTR_SPEED_RATING ]['name'] ?? '' ) );
		$load   = (string) ( $attrs[ TireSpecs::ATTR_LOAD_INDEX ]['name'] ?? '' );
		$tube   = (string) ( $attrs[ TireSpecs::ATTR_TUBE ]['slug'] ?? '' );
		$line   = (string) ( $attrs[ TireSpecs::ATTR_LINE ]['name'] ?? '' );
		if ( '' === $line ) {
			$tmp  = TireTitleParser::parse_product( $p );
			$line = (string) ( $tmp['input']['line'] ?? '' );
		}
		$desig = null !== $parsed ? SizeParser::format_full_size( $parsed, $const, $speed ) : $canon;
		$brand = (string) ( $p['brand'] ?? '' );

		return array(
			'id'           => (int) $p['id'],
			'brand_norm'   => '' !== $brand ? SearchText::normalize( $brand ) : '',
			'model_norm'   => SearchText::compact( $line ),
			'canonical'    => $canon,
			'position'     => $pos,
			'designation'  => $desig,
			'load'         => $load,
			'speed'        => $speed,
			'construction' => $const,
			'tube'         => $tube,
			'line'         => $line,
		);
	}

	/**
	 * Builds a unit-index record from a Pass-1 parsed unit draft.
	 *
	 * @param int                 $product_id Product ID.
	 * @param array<string,mixed> $draft      Output of TireTitleParser::parse_product().
	 * @return array{id:int,brand_norm:string,model_norm:string,canonical:string,position:string,designation:string,load:string,speed:string,construction:string,tube:string,line:string}|null
	 */
	private static function unit_entry_from_draft( int $product_id, array $draft ): ?array {
		$in    = is_array( $draft['input'] ?? null ) ? $draft['input'] : array();
		$canon = SizeParser::canonical( (string) ( $in['size'] ?? '' ) );
		if ( null === $canon ) {
			return null;
		}
		return array(
			'id'           => $product_id,
			'brand_norm'   => (string) ( $draft['brand_norm'] ?? '' ),
			'model_norm'   => (string) ( $draft['model_norm'] ?? '' ),
			'canonical'    => $canon,
			'position'     => (string) ( $in['position'] ?? '' ),
			'designation'  => (string) ( $in['size'] ?? $canon ),
			'load'         => (string) ( $in['load'] ?? '' ),
			'speed'        => (string) ( $in['speed'] ?? '' ),
			'construction' => (string) ( $in['construction'] ?? '' ),
			'tube'         => (string) ( $in['tube'] ?? '' ),
			'line'         => (string) ( $in['line'] ?? '' ),
		);
	}
}
