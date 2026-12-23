<?php
/**
 * Broad, cache-backed product search engine for CatalogFilters (AJAX live search + shop ?s= queries).
 *
 * Searches across titles, SKUs, descriptions, excerpts, brands, categories, tags, all tire technical
 * attributes (model, construction, tube, usage, load/speed), kit front+rear sizes and compatible motorcycles.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CatalogFilters;

use Motored\Core\Modules\Compatibility\AttributeInstaller;
use Motored\Core\Modules\Compatibility\CatalogRepository;
use Motored\Core\Modules\Compatibility\Config as CompatConfig;
use Motored\Core\Modules\Compatibility\KitSpec;
use Motored\Core\Modules\Compatibility\MatchEngine;
use Motored\Core\Modules\Compatibility\ProductIndexRepository;
use Motored\Core\Modules\Compatibility\SizeParser;
use Motored\Core\Modules\Compatibility\TireSpecs;
use Motored\Core\Modules\Compatibility\Storefront as CompatStorefront;
use Motored\Core\Support\Cache;
use Motored\Core\Support\SearchIntent;
use Motored\Core\Support\SearchRepair;
use Motored\Core\Support\SearchText;

defined( 'ABSPATH' ) || exit;

/**
 * In-memory scored search over a compact cached product document index (0 extra DB tables, Redis-safe).
 */
final class ProductSearch {

	public const CACHE_KEY       = 'product_search_index_v6';
	private const LOCK_KEY       = 'product_search_lock';
	private const LOCK_TTL       = 30;
	public const MAX_QUERY_CHARS = 80;

	/**
	 * Points per searchable field: [whole word, word prefix]. Description hits never count as "exact".
	 *
	 * @var array<string,array{0:int,1:int}>
	 */
	private const FIELD_POINTS = array(
		'sku_hay'   => array( 140, 90 ),
		'model_hay' => array( 110, 60 ),
		'title_hay' => array( 100, 55 ),
		'spec_hay'  => array( 60, 30 ),
		'desc_hay'  => array( 20, 10 ),
	);

	/**
	 * Precision tiers: the grid keeps only the products of the best tier found (see search()).
	 */
	private const TIER_PARTIAL = 1; // Every word found, some only as a word prefix or in the description.
	private const TIER_EXACT   = 2; // Every word found as a whole word in SKU, model, title or specs (or a matched bike).
	private const TIER_PHRASE  = 3; // The words, in order, form (part of) the tire model ("trail 3" -> "Scorpion Trail 3").
	public const CACHE_TTL     = 3600; // Refreshed when SnapshotInvalidator::version() changes; the previous copy serves meanwhile.

	/**
	 * Common Spanish connectors and generic tire nouns ignored when paired with specific tokens/sizes.
	 *
	 * @var array<string,true>
	 */
	private const STOP_WORDS = array(
		'de'         => true,
		'del'        => true,
		'para'       => true,
		'con'        => true,
		'sin'        => true,
		'en'         => true,
		'el'         => true,
		'la'         => true,
		'los'        => true,
		'las'        => true,
		'un'         => true,
		'una'        => true,
		'y'          => true,
		'e'          => true,
		'o'          => true,
		'x'          => true,
		'moto'       => true,
		'motos'      => true,
		'cubierta'   => true,
		'cubiertas'  => true,
		'neumatico'  => true,
		'neumaticos' => true,
		'goma'       => true,
		'gomas'      => true,
		'llanta'     => true,
		'llantas'    => true,
	);

	/**
	 * Words signalling that the shopper is looking for a front+rear kit/pair.
	 *
	 * @var array<string,true>
	 */
	private const KIT_WORDS = array(
		'kit'    => true,
		'kits'   => true,
		'combo'  => true,
		'combos' => true,
		'par'    => true,
		'juego'  => true,
		'set'    => true,
		'pack'   => true,
	);

	/**
	 * Per-request memoized search documents.
	 *
	 * @var list<array<string,mixed>>|null
	 */
	private static ?array $memo = null;

	/**
	 * Per-request results of search(), keyed by normalized query, stock flag and limit.
	 *
	 * @var array<string,list<int>>
	 */
	private static array $search_memo = array();

	/**
	 * Motorcycle version slugs a query named (bike_leftovers()), keyed by normalized query.
	 *
	 * @var array<string,list<string>>
	 */
	private static array $bike_hits = array();

	/**
	 * Slugs picked by the last bike_leftovers() run.
	 *
	 * @var list<string>
	 */
	private static array $picked_bikes = array();

	/**
	 * Typed query (normalized) => the repaired text the search used.
	 *
	 * @var array<string,string>
	 */
	private static array $repaired = array();

	/**
	 * Returns the compact search index (per-request memo -> Support\Cache -> 2-3 batch SQL queries).
	 *
	 * @param bool $preview Allow a short-lived shared snapshot for live requests without an object cache.
	 * @return list<array<string,mixed>>
	 */
	public static function index( bool $preview = false ): array {
		if ( null !== self::$memo ) {
			return self::$memo;
		}

		if ( ! Cache::is_persistent() ) {
			// One catalog snapshot for all previews. Never persist search text or per-query results.
			if ( $preview ) {
				$key = self::CACHE_KEY . '_' . SnapshotInvalidator::version();
				/**
				 * Cached preview documents.
				 *
				 * @var list<array<string,mixed>>|null $cached
				 */
				$cached = Cache::get( $key, SnapshotInvalidator::BUCKET );
				if ( null !== $cached ) {
					self::$memo = $cached;
					return self::$memo;
				}
				self::$memo = self::build_index_from_db();
				Cache::set( $key, self::$memo, 60, SnapshotInvalidator::BUCKET );
			} else {
				self::$memo = self::build_index_from_db();
			}
			return self::$memo;
		}
		// One key holding {ver, docs}: a new catalog version does not orphan the old blob, and while one request
		// rebuilds (lock) the others keep answering from the previous docs instead of running the same scan.
		$ver    = SnapshotInvalidator::version();
		$found  = false;
		$cached = Cache::get( self::CACHE_KEY, SnapshotInvalidator::BUCKET, $found );
		/**
		 * Last known document list for this catalog.
		 *
		 * @var list<array<string,mixed>>|null $stale
		 */
		$stale = $found && is_array( $cached ) && isset( $cached['docs'] ) && is_array( $cached['docs'] ) ? $cached['docs'] : null;
		if ( null !== $stale && ( $cached['ver'] ?? '' ) === $ver ) {
			self::$memo = $stale;
			return self::$memo;
		}
		if ( null !== $stale && ! Cache::add( self::LOCK_KEY, 1, self::LOCK_TTL, SnapshotInvalidator::BUCKET ) ) {
			self::$memo = $stale;
			return self::$memo;
		}
		$docs       = self::build_index_from_db();
		self::$memo = $docs;
		Cache::set(
			self::CACHE_KEY,
			array(
				'ver'  => $ver,
				'docs' => $docs,
			),
			self::CACHE_TTL,
			SnapshotInvalidator::BUCKET
		);
		Cache::delete( self::LOCK_KEY, SnapshotInvalidator::BUCKET );
		return $docs;
	}

	/**
	 * Resets the per-request memo (tests / invalidation).
	 */
	public static function reset(): void {
		self::$memo         = null;
		self::$search_memo  = array();
		self::$bike_hits    = array();
		self::$picked_bikes = array();
		self::$repaired     = array();
	}

	/**
	 * Motorcycle version slugs whose compatible tires answered this query in this request (search() ran first).
	 *
	 * @param string $raw_q Raw user query.
	 * @return list<string>
	 */
	public static function bike_hits( string $raw_q ): array {
		return self::$bike_hits[ SearchText::normalize( mb_substr( $raw_q, 0, self::MAX_QUERY_CHARS ) ) ] ?? array();
	}

	/**
	 * Scores and returns matching product IDs for any shopper query (sizes, kits, partial kit pairs,
	 * brands, models, specs, SKUs, descriptions, excerpts and compatible motorcycles).
	 *
	 * @param string                         $raw_q         Raw user query.
	 * @param bool                           $only_in_stock Exclude out-of-stock products.
	 * @param int                            $limit         Max product IDs to return.
	 * @param list<array<string,mixed>>|null $docs          Optional preloaded docs (tests).
	 * @param list<array<string,mixed>>|null $bikes         Optional preloaded bikes index (tests).
	 * @param bool                           $strict_pairs  Require full pair matches for two-size/kit-pair queries (no single-size fallback).
	 * @return list<int>
	 */
	public static function search(
		string $raw_q,
		bool $only_in_stock = true,
		int $limit = 20,
		?array $docs = null,
		?array $bikes = null,
		bool $strict_pairs = false
	): array {
		// Long input is never a tire query and the scoring cost grows with every word: score only its start.
		$raw_q = mb_substr( $raw_q, 0, self::MAX_QUERY_CHARS );
		$norm  = SearchText::normalize( $raw_q );
		if ( strlen( $norm ) < 2 ) {
			return array();
		}
		// The catalog query and the sidebar scope ask the same question in one request: score the docs once.
		$memo_key = null === $docs && null === $bikes ? $norm . '|' . (int) $only_in_stock . '|' . $limit . '|' . (int) $strict_pairs : '';
		if ( '' !== $memo_key && isset( self::$search_memo[ $memo_key ] ) ) {
			return self::$search_memo[ $memo_key ];
		}
		$result = self::score( $raw_q, $only_in_stock, $limit, $docs, $bikes, false, $strict_pairs );
		if ( '' !== $memo_key ) {
			self::$search_memo[ $memo_key ] = $result;
		}
		return $result;
	}

	/**
	 * Scores the documents for search().
	 *
	 * @param string                         $raw_q         Raw user query.
	 * @param bool                           $only_in_stock Exclude out-of-stock products.
	 * @param int                            $limit         Max product IDs to return.
	 * @param list<array<string,mixed>>|null $docs          Optional preloaded docs (tests).
	 * @param list<array<string,mixed>>|null $bikes         Optional preloaded bikes index (tests).
	 * @param bool                           $retry         Second pass after typo repair (no further repair).
	 * @param bool                           $strict_pairs  Require full pair matches for two-size/kit-pair queries (no single-size fallback).
	 * @return list<int>
	 */
	private static function score( string $raw_q, bool $only_in_stock, int $limit, ?array $docs, ?array $bikes, bool $retry = false, bool $strict_pairs = false ): array {
		$all_docs = null !== $docs ? $docs : self::index();
		if ( empty( $all_docs ) ) {
			return array();
		}
		// "1407017" -> "140/70-17" (only sizes we sell), "rosso iv" -> "rosso 4".
		$typed = $raw_q;
		$raw_q = SearchRepair::glued_sizes( SearchRepair::romans( $raw_q ), self::known_sizes( $all_docs ) );
		$norm  = SearchText::normalize( $raw_q );
		if ( $raw_q !== $typed ) {
			self::$repaired[ SearchText::normalize( $typed ) ] = $norm;
		}

		$parsed_query = self::analyze_query( $raw_q );
		$tokens       = $parsed_query['tokens'];
		$usage        = $parsed_query['usage'];
		$tube         = $parsed_query['tube'];
		// "mixtas", "sin cámara": nothing else to match, every tire of that kind answers.
		$intent_only = ( '' !== $usage || '' !== $tube ) && empty( $tokens ) && empty( $parsed_query['sizes'] )
			&& empty( $parsed_query['partials'] ) && ! $parsed_query['wants_kit'];

		// Pass 1: how each word matches each product; words the catalog explains as a whole word somewhere.
		$candidates = array();
		$explained  = array();
		foreach ( $all_docs as $doc ) {
			if ( $only_in_stock && empty( $doc['in_stock'] ) ) {
				continue;
			}
			$tm = array();
			foreach ( $tokens as $tok ) {
				$tm[ $tok ] = self::match_token( $doc, $tok );
				if ( $tm[ $tok ][1] ) {
					$explained[ $tok ] = true;
				}
			}
			$candidates[] = array( $doc, $tm );
		}

		// Words no product explains ("tornado", "klx 300") name a motorcycle: use its compatible tires.
		self::$picked_bikes       = array();
		$bike_leftovers           = self::bike_leftovers( $parsed_query, $explained, $bikes );
		self::$bike_hits[ $norm ] = self::$picked_bikes;

		$scored = array();
		foreach ( $candidates as $cand ) {
			list( $doc, $tm ) = $cand;
			$fits             = self::fits_intent( $doc, $usage, $tube );
			if ( $intent_only ) {
				if ( ! $fits ) {
					continue;
				}
				$score = 100;
				$tier  = self::TIER_EXACT;
			} else {
				list( $score, $tier ) = self::score_document( $doc, $parsed_query, $tm, $bike_leftovers );
			}
			if ( $score <= 0 ) {
				continue;
			}
			// Small stock & sales tie-breaker while keeping relevance dominant.
			if ( ! empty( $doc['in_stock'] ) ) {
				$score += 5;
			}
			$scored[] = array(
				'id'         => (int) $doc['id'],
				'score'      => $score,
				'tier'       => $tier,
				'menu_order' => (int) ( $doc['menu_order'] ?? 0 ),
				'fits'       => $fits,
			);
		}

		// A riding style or tube intent narrows the answer only when some tire has it ("interceptor con tacos" with
		// no knobby tire for that bike still lists the tires that fit it).
		$scored    = self::narrow_to_intent( $scored );
		$best_tier = 0;
		foreach ( $scored as $item ) {
			$best_tier = max( $best_tier, $item['tier'] );
		}

		// Precision: when some products match every word exactly (or as the model phrase), drop the looser ones, so
		// "trail 3" lists Scorpion Trail 3 only, not Trailmax or every tire whose SKU contains a 3.
		if ( $best_tier >= self::TIER_EXACT ) {
			$scored = array_values(
				array_filter(
					$scored,
					static fn( array $item ): bool => $item['tier'] >= $best_tier
				)
			);
		}
		$is_pair = self::is_pair_query( $parsed_query );
		if ( $strict_pairs && $is_pair && $best_tier < self::TIER_EXACT ) {
			$scored = array();
		}

		// Broad fallback: if strict multi-token matching found nothing and there were 2+ text tokens,
		// allow matching products that hit at least one full size or a majority of tokens so the shopper is never stuck.
		if ( empty( $scored ) && ! ( $strict_pairs && $is_pair ) && ( count( $tokens ) >= 2 || ( ! empty( $parsed_query['sizes'] ) && ! empty( $tokens ) ) ) ) {
			foreach ( $all_docs as $doc ) {
				if ( $only_in_stock && empty( $doc['in_stock'] ) ) {
					continue;
				}
				$score = self::score_document_relaxed( $doc, $parsed_query );
				if ( $score > 0 ) {
					$scored[] = array(
						'id'         => (int) $doc['id'],
						'score'      => $score,
						'tier'       => self::TIER_PARTIAL,
						'menu_order' => (int) ( $doc['menu_order'] ?? 0 ),
						'fits'       => self::fits_intent( $doc, $usage, $tube ),
					);
				}
			}
			$scored = self::narrow_to_intent( $scored );
		}

		usort(
			$scored,
			static function ( array $a, array $b ): int {
				$cmp = $b['score'] <=> $a['score'];
				if ( 0 !== $cmp ) {
					return $cmp;
				}
				$cmp = $a['menu_order'] <=> $b['menu_order'];
				return 0 !== $cmp ? $cmp : ( $b['id'] <=> $a['id'] );
			}
		);

		$out = array();
		foreach ( array_slice( $scored, 0, max( 1, $limit ) ) as $item ) {
			$out[] = $item['id'];
		}
		// Nothing found: one more try with misspelled words swapped for catalog words ("pireli" -> "pirelli").
		if ( empty( $out ) && ! $retry ) {
			$fixed = SearchRepair::fix_typos( $norm, self::vocabulary( $all_docs ) );
			if ( $fixed !== $norm ) {
				self::$repaired[ SearchText::normalize( $typed ) ] = $fixed;
				$out = self::score( $fixed, $only_in_stock, $limit, $docs, $bikes, true, $strict_pairs );
				// The page asks bike_hits() with what was typed.
				self::$bike_hits[ $norm ] = self::$bike_hits[ $fixed ] ?? array();
			}
		}
		$typed_norm = SearchText::normalize( $typed );
		if ( ! $retry && $typed_norm !== $norm ) {
			self::$bike_hits[ $typed_norm ] = self::$bike_hits[ $norm ] ?? array();
		}
		return $out;
	}

	/**
	 * The text the search really used when it repaired the query ("pireli" -> "pirelli"), '' when unchanged.
	 *
	 * @param string $raw_q Raw user query.
	 */
	public static function repaired_query( string $raw_q ): string {
		return self::$repaired[ SearchText::normalize( mb_substr( $raw_q, 0, self::MAX_QUERY_CHARS ) ) ] ?? '';
	}

	/**
	 * Canonical sizes of the indexed products ("140/70-17" => 1), for glued size digits.
	 *
	 * @param list<array<string,mixed>> $docs Index documents.
	 * @return array<string,int>
	 */
	private static function known_sizes( array $docs ): array {
		$out = array();
		foreach ( $docs as $doc ) {
			foreach ( array( 'front', 'rear' ) as $k ) {
				if ( ! empty( $doc[ $k ] ) ) {
					$out[ (string) $doc[ $k ] ] = 1;
				}
			}
		}
		return $out;
	}

	/**
	 * Words of the catalog (titles, tire lines, specs) with how many products use each, for typo repair.
	 *
	 * @param list<array<string,mixed>> $docs Index documents.
	 * @return array<string,int>
	 */
	private static function vocabulary( array $docs ): array {
		$out = array();
		foreach ( $docs as $doc ) {
			$words = array();
			foreach ( array( 'title_hay', 'model_hay', 'spec_hay' ) as $field ) {
				$split = preg_split( '/[^a-z]+/', (string) ( $doc[ $field ] ?? '' ) );
				foreach ( false === $split ? array() : $split as $w ) {
					if ( strlen( $w ) >= 4 ) {
						$words[ $w ] = true;
					}
				}
			}
			foreach ( array_keys( $words ) as $w ) {
				$out[ $w ] = ( $out[ $w ] ?? 0 ) + 1;
			}
		}
		return $out;
	}

	/**
	 * Parses a raw query into full sizes, partial size prefixes (e.g. "+ 120" or "+ 120/70"),
	 * kit intent flag and normalized text tokens.
	 *
	 * Riding style and tube phrases ("mixtas", "doble propósito", "con tacos", "sin cámara") become `usage` / `tube`
	 * intents (see SearchIntent) instead of words a product must contain.
	 *
	 * @param string $raw_q Raw query.
	 * @return array{raw:string,norm:string,sizes:list<array<string,mixed>>,partials:list<string>,tokens:list<string>,wants_kit:bool,usage:string,tube:string}
	 */
	public static function analyze_query( string $raw_q ): array {
		$intent = SearchIntent::parse( $raw_q );
		// Accept "120-80-18" and "120/80x18" in search without changing how compatibility data is parsed.
		$size_query = self::normalize_size_separators( $intent['text'] );
		$norm       = SearchText::normalize( $raw_q );
		$sizes      = SizeParser::parse_all( $size_query );
		$wants_kit  = count( $sizes ) >= 2 || str_contains( $raw_q, '+' );

		// Strip full size tokens (using the same validity ranges as SizeParser::parse_all()) so we can detect partial sizes and text words.
		$rest = strtoupper( trim( $size_query ) );
		$rest = str_replace( array( ',', '–', '—', '−' ), array( '.', '-', '-', '-' ), $rest );
		$rest = (string) preg_replace_callback(
			'/(?<!\d)(\d{2,3})\s*(?:\/|\s+)\s*(\d{2,3})\s*(?:ZR|VR|VB|R|B|D|-|\s+)\s*(\d{1,2})(?!\d)/',
			static function ( array $m ): string {
				$w = (int) $m[1];
				$p = (int) $m[2];
				$r = (int) $m[3];
				return ( $w >= 50 && $w <= 360 && $p >= 25 && $p <= 100 && $r >= 4 && $r <= 30 ) ? ' ' : $m[0];
			},
			$rest
		);
		$rest = (string) preg_replace_callback(
			'/\bM[HJMNPRSTUV]\d{2}\s*(?:ZR|R|B|D|-)?\s*(\d{1,2})(?!\d)/',
			static function ( array $m ): string {
				$r = (int) $m[1];
				return ( $r >= 12 && $r <= 23 ) ? ' ' : $m[0];
			},
			$rest
		);
		$rest = (string) preg_replace_callback(
			'/(?<!\d)(\d+\.\d{1,2})\s*(?:R|B|X|-|\s+)\s*(\d{1,2})(?!\d)/',
			static function ( array $m ): string {
				$w = (float) $m[1];
				$r = (int) $m[2];
				return ( $w >= 1.50 && $w <= 7.50 && $r >= 4 && $r <= 30 ) ? ' ' : $m[0];
			},
			$rest
		);

		$partials = array();
		// Match partial metric sizes like "120/70", "120/70-1", "80/1", "120/70zr" or "120 70".
		if ( preg_match_all( '/(?<!\d)(\d{2,3})\s*(?:(\/)|\s+)\s*(\d{1,3})(?:\s*(?:ZR|VR|VB|R|B|D|-)\s*(\d)?)?(?!\d)/', $rest, $pm, PREG_SET_ORDER ) ) {
			foreach ( $pm as $m ) {
				$w          = (int) $m[1];
				$has_slash  = '/' === $m[2];
				$aspect_str = $m[3];
				$p          = (int) $aspect_str;
				$rim_d      = $m[4] ?? '';
				$valid_p    = $has_slash
					? ( ( 1 === strlen( $aspect_str ) && $p >= 1 && $p <= 9 ) || ( $p >= 25 && $p <= 100 ) )
					: ( strlen( $aspect_str ) >= 2 && $p >= 25 && $p <= 100 && 0 === $p % 5 );
				if ( $w >= 50 && $w <= 360 && $valid_p ) {
					$part = $w . '/' . $aspect_str;
					if ( strlen( $aspect_str ) >= 2 && '' !== $rim_d ) {
						$part .= '-' . $rim_d;
					}
					$partials[] = $part;
					$rest       = str_replace( $m[0], ' ', $rest );
				}
			}
		}
		if ( preg_match_all( '/(?<!\d)(\d+\.\d{1,2})(?:\s*(?:R|B|X|-)\s*(\d)?)?(?!\d)/', $rest, $im, PREG_SET_ORDER ) ) {
			foreach ( $im as $m ) {
				$w_raw = $m[1];
				$w_num = (float) $w_raw;
				$rim_d = $m[2] ?? '';
				if ( $w_num >= 1.50 && $w_num <= 7.50 ) {
					if ( '' !== $rim_d ) {
						$dot = strpos( $w_raw, '.' );
						if ( false !== $dot && 1 === strlen( substr( $w_raw, $dot + 1 ) ) ) {
							$w_raw .= '0';
						}
						$partials[] = $w_raw . '-' . $rim_d;
					} else {
						$partials[] = $w_raw;
					}
					$rest = str_replace( $m[0], ' ', $rest );
				}
			}
		}
		// Trailing 2-3 digit tire width (e.g. "160 60 17 + 120" or "120/70-17 + 160").
		if ( ( ! empty( $sizes ) || str_contains( $raw_q, '+' ) ) && preg_match_all( '/(?<!\d)(\d{2,3})(?!\d)/', $rest, $wm, PREG_SET_ORDER ) ) {
			foreach ( $wm as $m ) {
				$w = (int) $m[1];
				if ( $w >= 60 && $w <= 360 ) {
					$partials[] = (string) $w;
					$rest       = str_replace( $m[0], ' ', $rest );
				}
			}
		}
		if ( ! empty( $sizes ) && ! empty( $partials ) ) {
			$wants_kit = true;
		}

		$clean_rest = SearchText::normalize( (string) preg_replace( '/[+&,\/]+/', ' ', $rest ) );
		$raw_tokens = '' !== $clean_rest ? explode( ' ', $clean_rest ) : array();
		$tokens     = array();
		foreach ( $raw_tokens as $tok ) {
			$tok = trim( $tok, '-_.' );
			if ( '' === $tok ) {
				continue;
			}
			if ( isset( self::KIT_WORDS[ $tok ] ) ) {
				$wants_kit = true;
				continue;
			}
			if ( isset( self::STOP_WORDS[ $tok ] ) ) {
				continue;
			}
			if ( strlen( $tok ) >= 2 || is_numeric( $tok ) ) {
				$tokens[] = $tok;
			}
		}

		// Preserve single meaningful stopword when nothing else was typed (e.g. user literally searched "cubiertas").
		$has_intent = '' !== $intent['usage'] || '' !== $intent['tube'];
		if ( empty( $tokens ) && empty( $sizes ) && empty( $partials ) && ! $wants_kit && ! $has_intent && ! empty( $raw_tokens ) ) {
			foreach ( $raw_tokens as $tok ) {
				$tok = trim( $tok, '-_.' );
				if ( strlen( $tok ) >= 2 ) {
					$tokens[] = $tok;
				}
			}
		}

		return array(
			'raw'       => $raw_q,
			'norm'      => $norm,
			'sizes'     => $sizes,
			'partials'  => array_values( array_unique( $partials ) ),
			'tokens'    => array_values( array_unique( $tokens ) ),
			'wants_kit' => $wants_kit,
			'usage'     => $intent['usage'],
			'tube'      => $intent['tube'],
		);
	}

	/**
	 * Whether an analyzed query asks for a front+rear pair of sizes.
	 *
	 * @param array<string,mixed> $pq Analyzed query.
	 */
	private static function is_pair_query( array $pq ): bool {
		$size_count    = count( $pq['sizes'] ?? array() );
		$partial_count = count( $pq['partials'] ?? array() );
		return $size_count >= 2
			|| ( $size_count >= 1 && $partial_count >= 1 )
			|| ( $partial_count >= 2 && ! empty( $pq['wants_kit'] ) );
	}

	/**
	 * Strict relevance scorer for one product document.
	 *
	 * @param array<string,mixed>               $doc            Product search document.
	 * @param array<string,mixed>               $pq             Analyzed query.
	 * @param array<string,array{0:int,1:bool}> $tm             Per-token match_token() results for this document.
	 * @param array<int,list<string>>           $bike_leftovers Product ID => words left after a matched motorcycle.
	 * @return array{0:int,1:int} Score and precision tier.
	 */
	private static function score_document( array $doc, array $pq, array $tm, array $bike_leftovers ): array {
		$score              = 0;
		$is_kit             = ! empty( $doc['is_kit'] );
		$doc_sizes          = is_array( $doc['sizes'] ?? null ) ? $doc['sizes'] : array();
		$doc_consts         = is_array( $doc['constructions'] ?? null ) ? $doc['constructions'] : array();
		$sizes              = $pq['sizes'];
		$partials           = $pq['partials'];
		$tokens             = $pq['tokens'];
		$wants_kit          = ! empty( $pq['wants_kit'] );
		$partial_size_match = false;

		// 1. Size matching (2+ sizes, 1 size + partial 2nd size, 1 size, or partial size).
		if ( ! empty( $sizes ) ) {
			$matched_sizes = 0;
			$const_bonus   = 0;
			$used          = array();
			foreach ( $sizes as $sp ) {
				$canon = (string) $sp['canonical'];
				$need  = (string) ( $sp['construction'] ?? '' );
				$hit   = false;
				foreach ( $doc_sizes as $idx => $ds ) {
					if ( ! isset( $used[ $idx ] ) && $ds === $canon ) {
						$used[ $idx ] = true;
						++$matched_sizes;
						$hit = true;
						if ( '' !== $need && in_array( $need, $doc_consts, true ) ) {
							$const_bonus += 25;
						}
						break;
					}
				}
				if ( ! $hit && self::size_matches_haystack( $doc, $canon ) ) {
					++$matched_sizes;
				}
			}

			$matched_partials = 0;
			foreach ( $partials as $part ) {
				foreach ( $doc_sizes as $idx => $ds ) {
					if ( ! isset( $used[ $idx ] ) && str_starts_with( (string) $ds, $part ) ) {
						$used[ $idx ] = true;
						++$matched_partials;
						break;
					}
				}
			}

			if ( count( $sizes ) >= 2 ) {
				if ( $is_kit && $matched_sizes >= 2 ) {
					$score += 320 + $const_bonus;
				} elseif ( $matched_sizes >= 2 ) {
					$score += 280 + $const_bonus;
				} elseif ( $is_kit && 1 === $matched_sizes ) {
					$score             += 110 + $const_bonus;
					$partial_size_match = true;
				} elseif ( $matched_sizes >= 1 ) {
					$score             += 65 + $const_bonus;
					$partial_size_match = true;
				} else {
					return array( 0, 0 );
				}
			} elseif ( ! empty( $partials ) ) {
				// 1 full size + partial 2nd size (e.g. "160 60 17 + 120" or "160/60-17 + 120/70").
				if ( $is_kit && $matched_sizes >= 1 && $matched_partials >= 1 ) {
					$score += 300 + $const_bonus;
				} elseif ( $matched_sizes >= 1 && $matched_partials >= 1 ) {
					$score += 260 + $const_bonus;
				} elseif ( $is_kit && $matched_sizes >= 1 ) {
					$score             += 130 + $const_bonus;
					$partial_size_match = true;
				} elseif ( $matched_sizes >= 1 ) {
					$score             += 80 + $const_bonus;
					$partial_size_match = true;
				} else {
					return array( 0, 0 );
				}
			} else {
				// Single full size.
				if ( $matched_sizes < 1 ) {
					return array( 0, 0 );
				}
				if ( $is_kit ) {
					$score += ( $wants_kit ? 260 : 140 ) + $const_bonus;
				} else {
					$score += ( $wants_kit ? 110 : 190 ) + $const_bonus;
				}
			}
		} elseif ( ! empty( $partials ) ) {
			$hit  = 0;
			$used = array();
			foreach ( $partials as $part ) {
				$matched_p = false;
				foreach ( $doc_sizes as $idx => $ds ) {
					if ( ! isset( $used[ $idx ] ) && str_starts_with( (string) $ds, $part ) ) {
						$used[ $idx ] = true;
						$matched_p    = true;
						break;
					}
				}
				if ( ! $matched_p && 1 === count( $partials ) && ! $wants_kit && self::token_in_doc( $doc, $part ) ) {
					$matched_p = true;
				}
				if ( $matched_p ) {
					++$hit;
				}
			}
			if ( $hit < count( $partials ) ) {
				return array( 0, 0 );
			}
			$score += 120 * $hit;
			if ( $wants_kit && $is_kit ) {
				$score += 90;
			}
		} elseif ( $wants_kit && empty( $tokens ) ) {
			// A bare word such as kit or combo favors grouped products.
			if ( $is_kit ) {
				$score += 200;
			} elseif ( self::token_in_doc( $doc, 'kit' ) ) {
				$score += 60;
			} else {
				return array( 0, 0 );
			}
		}

		// 2. Text tokens (SKU, model, title, specs/attributes/brand, description/excerpt), matched as words.
		$tier = self::TIER_EXACT; // Size-only and kit-word queries: every scored product is equally precise.
		if ( ! empty( $tokens ) ) {
			$all_matched = true;
			$all_exact   = true;
			$tok_score   = 0;
			foreach ( $tokens as $tok ) {
				list( $ts, $exact ) = $tm[ $tok ] ?? self::match_token( $doc, $tok );
				if ( $ts <= 0 ) {
					$all_matched = false;
					break;
				}
				$tok_score += $ts;
				$all_exact  = $all_exact && $exact;
			}

			$pid = (int) $doc['id'];
			if ( $all_matched ) {
				$score += $tok_score;
				$tier   = $all_exact ? self::TIER_EXACT : self::TIER_PARTIAL;
				// Words typed in order: inside the tire model it is the product asked for ("trail 3", "tourance next",
				// "mt60 rs"); in the title or specs it is only a boost (titles mix brand, size and model).
				if ( count( $tokens ) >= 2 ) {
					if ( self::phrase_in( (string) ( $doc['model_hay'] ?? '' ), $tokens ) ) {
						$score += 150;
						if ( $all_exact ) {
							$tier = self::TIER_PHRASE;
						}
					} elseif ( self::phrase_in( (string) $doc['title_hay'], $tokens ) ) {
						$score += 45;
					} elseif ( self::phrase_in( (string) $doc['spec_hay'], $tokens ) ) {
						$score += 30;
					}
				}
			} elseif ( isset( $bike_leftovers[ $pid ] ) ) {
				// Fits a motorcycle named in the query ("Honda Tornado", "klx 300 pirelli"); other words must match too.
				$score += 110;
				foreach ( $bike_leftovers[ $pid ] as $tok ) {
					list( $ts ) = $tm[ $tok ] ?? self::match_token( $doc, $tok );
					if ( $ts <= 0 ) {
						return array( 0, 0 );
					}
					$score += $ts;
				}
				$tier = self::TIER_EXACT;
			} else {
				return array( 0, 0 );
			}
		}

		if ( $partial_size_match ) {
			$tier = self::TIER_PARTIAL;
		}

		if ( $wants_kit && $is_kit && $score > 0 ) {
			$score += 75;
		} elseif ( ! $wants_kit && ! $is_kit && empty( $sizes ) && empty( $partials ) && $score > 0 ) {
			// Generic brand/model searches show individual tires ahead of kits (kits follow right after).
			$score += 2;
		}

		// Inner tubes and accessories stay searchable when requested explicitly, but never crowd out tires.
		if ( $score > 0 && ! self::is_tube_query( $pq ) && self::is_tube_doc( $doc ) ) {
			$score = max( 1, $score - 60 );
		}

		return array( $score, $tier );
	}

	/**
	 * Whether the query explicitly asks for an inner tube or accessory.
	 *
	 * @param array<string,mixed> $pq Analyzed query.
	 */
	private static function is_tube_query( array $pq ): bool {
		$tube_words = array( 'camara', 'camaras', 'tubo', 'tubos', 'mousse', 'valvula', 'valvulas', 'parche', 'parches', 'accesorio', 'accesorios' );
		foreach ( $pq['tokens'] ?? array() as $tok ) {
			if ( in_array( (string) $tok, $tube_words, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a document is an inner tube/accessory rather than a tire (no tire sizes, title mentions cámara).
	 *
	 * @param array<string,mixed> $doc Product search document.
	 */
	private static function is_tube_doc( array $doc ): bool {
		if ( ! empty( $doc['sizes'] ) || ! empty( $doc['is_kit'] ) ) {
			return false;
		}
		$title = (string) ( $doc['title_hay'] ?? '' );
		return '' !== $title && 1 === preg_match( '/\bcamaras?\b/', $title );
	}

	/**
	 * Products compatible with the motorcycle(s) named by the words the catalog itself does not explain.
	 *
	 * A bike qualifies when it contains every unexplained word; among them, those matching the most query words win
	 * (max 5 versions). The words a bike does not contain are returned as leftovers the product must still match.
	 *
	 * @param array<string,mixed>            $pq        Analyzed query.
	 * @param array<string,true>             $explained Words found as a whole word in some product.
	 * @param list<array<string,mixed>>|null $bikes     Optional preloaded bikes index (tests).
	 * @return array<int,list<string>> Product ID => leftover words.
	 */
	private static function bike_leftovers( array $pq, array $explained, ?array $bikes ): array {
		$tokens = $pq['tokens'];
		if ( ! empty( $pq['sizes'] ) || ! empty( $pq['partials'] ) || empty( $tokens ) ) {
			return array();
		}
		$unexplained = array_values( array_diff( $tokens, array_keys( $explained ) ) );
		if ( empty( $unexplained ) || ( null === $bikes && ! CompatConfig::enabled() ) ) {
			return array();
		}

		$abs    = SearchIntent::abs_variant( $pq['norm'] );
		$best   = 0;
		$picked = array();
		foreach ( null !== $bikes ? $bikes : CatalogRepository::published_bike_search_index() as $bk ) {
			if ( '' !== $abs && SearchIntent::abs_variant( (string) ( $bk['label'] ?? '' ) ) !== $abs ) {
				continue;
			}
			$hay = (string) ( $bk['haystack'] ?? '' );
			$hit = array();
			foreach ( $tokens as $tok ) {
				if ( self::word_level_any( $hay, $tok ) >= ( self::exact_only( $tok ) ? 2 : 1 ) ) {
					$hit[] = $tok;
				}
			}
			if ( array_diff( $unexplained, $hit ) ) {
				continue;
			}
			$n = count( $hit );
			if ( $n > $best ) {
				$best   = $n;
				$picked = array();
			}
			if ( $n === $best && count( $picked ) < 5 ) {
				$picked[] = array(
					'slug' => (string) ( $bk['slug'] ?? '' ),
					'ids'  => $bk['ids'] ?? null, // Preloaded compatible IDs (tests); live data asks MatchEngine.
					'left' => array_values( array_diff( $tokens, $hit ) ),
				);
			}
		}

		self::$picked_bikes = array_values( array_filter( array_column( $picked, 'slug' ) ) );
		$out                = array();
		foreach ( $picked as $bike ) {
			$ids = isset( $bike['ids'] ) ? (array) $bike['ids'] : MatchEngine::matching_product_ids( $bike['slug'] );
			foreach ( $ids as $pid ) {
				if ( ! isset( $out[ (int) $pid ] ) ) {
					$out[ (int) $pid ] = $bike['left'];
				}
			}
		}
		return $out;
	}

	/**
	 * Whether the words appear consecutively (spaces, hyphens, slashes or dots optional) as whole words.
	 *
	 * @param string            $hay    Haystack.
	 * @param array<int,string> $tokens Normalized query words.
	 */
	private static function phrase_in( string $hay, array $tokens ): bool {
		if ( '' === $hay || empty( $tokens ) ) {
			return false;
		}
		$parts = array_map( static fn( string $t ): string => preg_quote( $t, '/' ), $tokens );
		$first = (string) reset( $tokens );
		$last  = (string) end( $tokens );
		$re    = '/' . self::boundary_before( $first ) . implode( '[\s\-\/\.]*', $parts ) . self::boundary_after( $last ) . '/';
		return 1 === preg_match( $re, $hay );
	}

	/**
	 * Whether a product has the riding style and tube the query asked for (no intent = true).
	 *
	 * @param array<string,mixed> $doc   Product search document.
	 * @param string              $usage SearchIntent usage key or ''.
	 * @param string              $tube  'tl', 'tt' or ''.
	 */
	private static function fits_intent( array $doc, string $usage, string $tube ): bool {
		$usages = is_array( $doc['usage'] ?? null ) ? array_map( 'strval', $doc['usage'] ) : array();
		$tubes  = is_array( $doc['tube'] ?? null ) ? array_map( 'strval', $doc['tube'] ) : array();
		return SearchIntent::usage_matches( $usage, array_values( $usages ) ) && SearchIntent::tube_matches( $tube, array_values( $tubes ) );
	}

	/**
	 * Keeps the scored products that fit the query's intent when at least one does; otherwise keeps them all.
	 *
	 * @param list<array{id:int,score:int,tier:int,menu_order:int,fits:bool}> $scored Scored products.
	 * @return list<array{id:int,score:int,tier:int,menu_order:int,fits:bool}>
	 */
	private static function narrow_to_intent( array $scored ): array {
		$fitting = array_values( array_filter( $scored, static fn( array $item ): bool => $item['fits'] ) );
		return ! empty( $fitting ) ? $fitting : $scored;
	}

	/**
	 * Word match level of a token in a haystack: 2 whole word, 1 word prefix ("trail" in "trailmax"), 0 none.
	 *
	 * Letters only border letters and digits only border digits, so "3" never matches inside "130/80" or a SKU
	 * number, while "rs" still matches "mt60rs" and "300" matches "klx300".
	 *
	 * @param string $hay Haystack (normalized).
	 * @param string $tok Normalized token.
	 */
	private static function word_level( string $hay, string $tok ): int {
		if ( '' === $tok || '' === $hay || ! str_contains( $hay, $tok ) ) {
			return 0;
		}
		$pre = self::boundary_before( $tok );
		$q   = preg_quote( $tok, '/' );
		if ( 1 === preg_match( '/' . $pre . $q . self::boundary_after( $tok ) . '/', $hay ) ) {
			return 2;
		}
		return 1 === preg_match( '/' . $pre . $q . '/', $hay ) ? 1 : 0;
	}

	/**
	 * Best word_level() of the token and its compact spelling ("mt-60" -> "mt60").
	 *
	 * @param string $hay Haystack.
	 * @param string $tok Normalized token.
	 */
	private static function word_level_any( string $hay, string $tok ): int {
		$level   = self::word_level( $hay, $tok );
		$compact = SearchText::compact( $tok );
		if ( $level < 2 && '' !== $compact && $compact !== $tok ) {
			$level = max( $level, self::word_level( $hay, $compact ) );
		}
		return $level;
	}

	/**
	 * Lookbehind that stops a token from starting in the middle of a word or number.
	 *
	 * @param string $tok Token.
	 */
	private static function boundary_before( string $tok ): string {
		$c = substr( $tok, 0, 1 );
		if ( ctype_digit( $c ) ) {
			return '(?<![0-9])';
		}
		return ctype_alpha( $c ) ? '(?<![a-z])' : '';
	}

	/**
	 * Lookahead that stops a token from ending in the middle of a word or number.
	 *
	 * @param string $tok Token.
	 */
	private static function boundary_after( string $tok ): string {
		$c = substr( $tok, -1 );
		if ( ctype_digit( $c ) ) {
			return '(?![0-9])';
		}
		return ctype_alpha( $c ) ? '(?![a-z])' : '';
	}

	/**
	 * Short words and short numbers ("3", "rs", "17") only count as whole words, never as a prefix or in descriptions.
	 *
	 * @param string $tok Normalized token.
	 */
	private static function exact_only( string $tok ): bool {
		return strlen( $tok ) <= 2 || ( ctype_digit( $tok ) && strlen( $tok ) <= 3 );
	}

	/**
	 * Relaxed fallback scorer when strict AND across all tokens returned 0 products.
	 *
	 * @param array<string,mixed> $doc Product search document.
	 * @param array<string,mixed> $pq  Analyzed query.
	 */
	private static function score_document_relaxed( array $doc, array $pq ): int {
		$score = 0;
		foreach ( $pq['sizes'] as $sp ) {
			$canon = (string) $sp['canonical'];
			if ( in_array( $canon, $doc['sizes'] ?? array(), true ) || self::size_matches_haystack( $doc, $canon ) ) {
				$score += 100;
			}
		}
		$hits = 0;
		foreach ( $pq['tokens'] as $tok ) {
			$ts = self::score_token( $doc, $tok );
			if ( $ts > 0 ) {
				++$hits;
				$score += $ts;
			}
		}
		if ( ! empty( $pq['tokens'] ) && 0 === $hits && 0 === $score ) {
			return 0;
		}
		// Require at least half of the text tokens when no size matched.
		if ( empty( $pq['sizes'] ) && $hits < (int) ceil( count( $pq['tokens'] ) / 2 ) ) {
			return 0;
		}
		return $score;
	}

	/**
	 * Matches one normalized token as a word across SKU, model, title, technical specs and description.
	 *
	 * @param array<string,mixed> $doc Document.
	 * @param string              $tok Normalized token.
	 * @return array{0:int,1:bool} Best score and whether it is a whole-word hit outside the description.
	 */
	private static function match_token( array $doc, string $tok ): array {
		$exact_only = self::exact_only( $tok );
		$best       = 0;
		$exact      = false;
		foreach ( self::FIELD_POINTS as $field => $points ) {
			if ( $exact_only && 'desc_hay' === $field ) {
				continue;
			}
			$level = self::word_level_any( (string) ( $doc[ $field ] ?? '' ), $tok );
			if ( 2 === $level ) {
				$best  = max( $best, $points[0] );
				$exact = $exact || 'desc_hay' !== $field;
			} elseif ( 1 === $level && ! $exact_only ) {
				$best = max( $best, $points[1] );
			}
		}
		return array( $best, $exact );
	}

	/**
	 * Scores a single normalized token (see match_token()).
	 *
	 * @param array<string,mixed> $doc Document.
	 * @param string              $tok Normalized token.
	 */
	private static function score_token( array $doc, string $tok ): int {
		return self::match_token( $doc, $tok )[0];
	}

	/**
	 * Boolean check whether a token exists as a word anywhere in a document.
	 *
	 * @param array<string,mixed> $doc Document.
	 * @param string              $tok Token.
	 */
	private static function token_in_doc( array $doc, string $tok ): bool {
		return self::score_token( $doc, $tok ) > 0;
	}

	/**
	 * Builds the compact search index from WordPress/WooCommerce tables in 2-3 batch SQL queries (0 N+1).
	 *
	 * @return list<array<string,mixed>>
	 */
	private static function build_index_from_db(): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}

		/**
		 * WordPress database connection.
		 *
		 * @var \wpdb $wpdb
		 */
		$posts    = $wpdb->posts;
		$postmeta = $wpdb->postmeta;
		$tr       = $wpdb->term_relationships;
		$tt       = $wpdb->term_taxonomy;
		$t        = $wpdb->terms;

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Fixed core/plugin tables, cached in Support\Cache.
		$prod_rows = $wpdb->get_results(
			"SELECT p.ID AS id,
				p.post_title AS title,
				p.post_excerpt AS excerpt,
				p.post_content AS content,
				p.menu_order AS menu_order,
				COALESCE(pm_st.meta_value, 'instock') AS stock_status,
				COALESCE(pm_sku.meta_value, '') AS sku,
				COALESCE(pm_fs.meta_value, '') AS full_size,
				COALESCE(pm_ks.meta_value, '') AS kit_spec
			FROM {$posts} p
			LEFT JOIN {$postmeta} pm_st  ON pm_st.post_id  = p.ID AND pm_st.meta_key  = '_stock_status'
			LEFT JOIN {$postmeta} pm_sku ON pm_sku.post_id = p.ID AND pm_sku.meta_key = '_sku'
			LEFT JOIN {$postmeta} pm_fs  ON pm_fs.post_id  = p.ID AND pm_fs.meta_key  = '" . esc_sql( CompatStorefront::FULL_SIZE_META ) . "'
			LEFT JOIN {$postmeta} pm_ks  ON pm_ks.post_id  = p.ID AND pm_ks.meta_key  = '" . esc_sql( KitSpec::META ) . "'
			WHERE p.post_type = 'product'
				AND p.post_status = 'publish'
				AND p.post_parent = 0
				AND NOT EXISTS (
					SELECT 1
					FROM {$tr} trv
					INNER JOIN {$tt} ttv ON ttv.term_taxonomy_id = trv.term_taxonomy_id AND ttv.taxonomy = 'product_visibility'
					INNER JOIN {$t} tv ON tv.term_id = ttv.term_id AND tv.slug = 'exclude-from-search'
					WHERE trv.object_id = p.ID
				)",
			ARRAY_A
		);

		if ( ! is_array( $prod_rows ) || empty( $prod_rows ) ) {
			return array();
		}

		$by_id = array();
		foreach ( $prod_rows as $r ) {
			$pid = (int) ( $r['id'] ?? 0 );
			if ( $pid <= 0 ) {
				continue;
			}
			$by_id[ $pid ] = array(
				'id'           => $pid,
				'title'        => (string) ( $r['title'] ?? '' ),
				'excerpt'      => (string) ( $r['excerpt'] ?? '' ),
				'content'      => (string) ( $r['content'] ?? '' ),
				'menu_order'   => (int) ( $r['menu_order'] ?? 0 ),
				'in_stock'     => 'outofstock' !== strtolower( trim( (string) ( $r['stock_status'] ?? 'instock' ) ) ),
				'sku'          => (string) ( $r['sku'] ?? '' ),
				'full_size'    => (string) ( $r['full_size'] ?? '' ),
				'kit_spec'     => KitSpec::normalize( maybe_unserialize( (string) ( $r['kit_spec'] ?? '' ) ) ),
				'terms'        => array(),
				'attr_map'     => array(),
				'compat_index' => null,
			);
		}

		$ids_in = implode( ',', array_keys( $by_id ) );
		$taxes  = array( 'product_brand', 'product_cat', 'product_tag' );
		foreach ( array_keys( TireSpecs::attribute_order_map() ) as $attr_slug ) {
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
		foreach ( is_array( $term_rows ) ? $term_rows : array() as $tr_row ) {
			$pid = (int) ( $tr_row['id'] ?? 0 );
			if ( ! isset( $by_id[ $pid ] ) ) {
				continue;
			}
			$tax                      = (string) ( $tr_row['taxonomy'] ?? '' );
			$slug                     = (string) ( $tr_row['slug'] ?? '' );
			$name                     = (string) ( $tr_row['name'] ?? '' );
			$by_id[ $pid ]['terms'][] = $name;
			if ( str_starts_with( $tax, 'pa_' ) ) {
				$by_id[ $pid ]['attr_map'][ substr( $tax, 3 ) ][] = array(
					'slug' => $slug,
					'name' => $name,
				);
			}
		}

		// Attach compatibility product index rows (covers kits & normalized sizes/constructions).
		if ( CompatConfig::enabled() ) {
			$compat_rows = ProductIndexRepository::find_many( array_keys( $by_id ) );
			foreach ( $compat_rows as $pid => $crow ) {
				if ( isset( $by_id[ $pid ] ) ) {
					$by_id[ $pid ]['compat_index'] = $crow;
				}
			}
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$fixed_terms = AttributeInstaller::fixed_term_sets();
		$docs        = array();
		foreach ( $by_id as $raw ) {
			$docs[] = self::compile_document( $raw, $fixed_terms );
		}
		return $docs;
	}

	/**
	 * Normalizes informal tire-size separators ("120-80-18", "120/80x18") before SizeParser::parse_all().
	 *
	 * @param string $text Raw query or product text.
	 */
	private static function normalize_size_separators( string $text ): string {
		$text = (string) preg_replace( '/(?<![\w-])(\d{2,3})\s*-\s*(\d{2,3})\s*-\s*(\d{1,2})(?![\d-])/', '$1/$2-$3', $text );
		return (string) preg_replace( '/(?<![\w-])(\d{2,3})\s*\/\s*(\d{2,3})\s*[xX]\s*(\d{1,2})(?![\d-])/', '$1/$2-$3', $text );
	}

	/**
	 * Extracts unique canonical tire sizes from a product title/excerpt when technical attributes are absent.
	 *
	 * @param string $text Raw product text.
	 * @return list<array<string,mixed>>
	 */
	private static function extract_sizes_from_text( string $text ): array {
		$text = trim( $text );
		if ( '' === $text ) {
			return array();
		}
		$parsed = SizeParser::parse_all( self::normalize_size_separators( $text ) );
		$unique = array();
		$seen   = array();
		foreach ( $parsed as $item ) {
			$canon = $item['canonical'];
			if ( '' === $canon || isset( $seen[ $canon ] ) ) {
				continue;
			}
			$seen[ $canon ] = true;
			$unique[]       = $item;
		}
		return $unique;
	}

	/**
	 * Checks whether a product title explicitly names a kit/combo/pair.
	 *
	 * @param string $title Raw product title.
	 */
	private static function title_indicates_kit( string $title ): bool {
		$norm = SearchText::normalize( $title );
		if ( '' === $norm ) {
			return false;
		}
		foreach ( explode( ' ', $norm ) as $tok ) {
			$tok = trim( $tok, '-_.' );
			if ( isset( self::KIT_WORDS[ $tok ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Haystack fallback for canonical tire sizes not present in $doc['sizes'] (e.g. unindexed text).
	 *
	 * @param array<string,mixed> $doc   Document.
	 * @param string              $canon Canonical size (e.g. "120/80-18").
	 */
	private static function size_matches_haystack( array $doc, string $canon ): bool {
		$spaced  = SearchText::normalize( str_replace( array( '/', '-' ), ' ', $canon ) );
		$compact = SearchText::compact( $canon );
		if ( '' === $spaced && '' === $compact ) {
			return false;
		}
		foreach ( array( 'title_hay', 'spec_hay' ) as $field ) {
			$hay = (string) ( $doc[ $field ] ?? '' );
			if ( '' === $hay ) {
				continue;
			}
			if ( '' !== $spaced && str_contains( $hay, $spaced ) ) {
				return true;
			}
			if ( '' !== $compact && strlen( $compact ) >= 5 && str_contains( $hay, $compact ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Compiles one raw DB product bundle into a compact searchable document.
	 *
	 * @param array<string,mixed>                    $raw         Raw product data.
	 * @param array<string,array<int|string,string>> $fixed_terms Localized fixed terms.
	 * @return array<string,mixed>
	 */
	public static function compile_document( array $raw, array $fixed_terms = array() ): array {
		$attrs = is_array( $raw['attr_map'] ?? null ) ? $raw['attr_map'] : array();
		$cidx  = is_array( $raw['compat_index'] ?? null ) ? $raw['compat_index'] : null;
		$kspec = is_array( $raw['kit_spec'] ?? null ) ? $raw['kit_spec'] : null;

		$pos = '';
		if ( null !== $cidx && ! empty( $cidx['position'] ) ) {
			$pos = (string) $cidx['position'];
		} elseif ( ! empty( $attrs[ TireSpecs::ATTR_POSITION ][0] ) ) {
			$pos = TireSpecs::normalize_position( (string) $attrs[ TireSpecs::ATTR_POSITION ][0]['slug'] );
		}
		$is_kit          = TireSpecs::POS_KIT === $pos;
		$size_from_title = false;

		$front_canon = '';
		$rear_canon  = '';
		$front_desig = '';
		$rear_desig  = '';
		$const_set   = array();

		if ( null !== $cidx ) {
			$front_canon = (string) ( $cidx['front_canonical'] ?? '' );
			$rear_canon  = (string) ( $cidx['rear_canonical'] ?? '' );
			foreach ( array( 'construction', 'front_construction', 'rear_construction' ) as $ck ) {
				if ( ! empty( $cidx[ $ck ] ) ) {
					$const_set[ (string) $cidx[ $ck ] ] = true;
				}
			}
		}

		// Fallback to attribute terms if product is not in the compatibility index yet.
		if ( '' === $front_canon && ! empty( $attrs[ TireSpecs::ATTR_FRONT_SIZE ][0]['name'] ) ) {
			$front_canon = (string) SizeParser::canonical( (string) $attrs[ TireSpecs::ATTR_FRONT_SIZE ][0]['name'] );
		}
		if ( '' === $rear_canon && ! empty( $attrs[ TireSpecs::ATTR_REAR_SIZE ][0]['name'] ) ) {
			$rear_canon = (string) SizeParser::canonical( (string) $attrs[ TireSpecs::ATTR_REAR_SIZE ][0]['name'] );
		}
		if ( '' === $front_canon && '' === $rear_canon && ! $is_kit ) {
			$w = (string) ( $attrs[ TireSpecs::ATTR_WIDTH ][0]['name'] ?? '' );
			$p = (string) ( $attrs[ TireSpecs::ATTR_PROFILE ][0]['name'] ?? '' );
			$r = (string) ( $attrs[ TireSpecs::ATTR_RIM ][0]['name'] ?? '' );
			if ( '' !== $w && '' !== $r ) {
				$front_canon = (string) SizeParser::canonical( '' !== $p ? $w . '/' . $p . '-' . $r : $w . '-' . $r );
			}
		}

		// Fallback to product title / full_size meta (and short excerpt if still empty) when technical attributes are missing.
		$title_raw = (string) ( $raw['title'] ?? '' );
		if ( '' === $front_canon || '' === $rear_canon ) {
			$parsed_text = self::extract_sizes_from_text( trim( $title_raw . ' ' . (string) ( $raw['full_size'] ?? '' ) ) );
			if ( empty( $parsed_text ) && '' === $front_canon && '' === $rear_canon ) {
				$excerpt_plain = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( (string) ( $raw['excerpt'] ?? '' ) ) : strip_tags( (string) ( $raw['excerpt'] ?? '' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback outside WP.
				$parsed_text   = self::extract_sizes_from_text( $excerpt_plain );
			}

			if ( ! empty( $parsed_text ) ) {
				if ( '' === $front_canon && '' === $rear_canon ) {
					$first           = $parsed_text[0];
					$front_canon     = (string) $first['canonical'];
					$front_desig     = (string) ( $first['designation'] ?? $front_canon );
					$size_from_title = true;
					if ( ! empty( $first['construction'] ) ) {
						$const_set[ (string) $first['construction'] ] = true;
					}
					if ( count( $parsed_text ) >= 2 ) {
						$second     = $parsed_text[1];
						$rear_canon = (string) $second['canonical'];
						$rear_desig = (string) ( $second['designation'] ?? $rear_canon );
						if ( ! empty( $second['construction'] ) ) {
							$const_set[ (string) $second['construction'] ] = true;
						}
						if ( '' === $pos ) {
							$is_kit = true;
						}
					} elseif ( '' === $pos && self::title_indicates_kit( $title_raw ) ) {
						$is_kit = true;
					}
				} elseif ( '' !== $front_canon && '' === $rear_canon && count( $parsed_text ) >= 2 ) {
					// Half-attributed kit: one size in attributes, second distinct size only in the title.
					foreach ( $parsed_text as $pt ) {
						$pt_canon = (string) $pt['canonical'];
						if ( $pt_canon !== $front_canon ) {
							$rear_canon      = $pt_canon;
							$rear_desig      = (string) ( $pt['designation'] ?? $pt_canon );
							$size_from_title = true;
							if ( ! empty( $pt['construction'] ) ) {
								$const_set[ (string) $pt['construction'] ] = true;
							}
							if ( '' === $pos ) {
								$is_kit = true;
							}
							break;
						}
					}
				} elseif ( '' === $front_canon && '' !== $rear_canon && count( $parsed_text ) >= 2 ) {
					// Half-attributed kit: rear size in attributes, front distinct size only in the title.
					foreach ( $parsed_text as $pt ) {
						$pt_canon = (string) $pt['canonical'];
						if ( $pt_canon !== $rear_canon ) {
							$front_canon     = $pt_canon;
							$front_desig     = (string) ( $pt['designation'] ?? $pt_canon );
							$size_from_title = true;
							if ( ! empty( $pt['construction'] ) ) {
								$const_set[ (string) $pt['construction'] ] = true;
							}
							if ( '' === $pos ) {
								$is_kit = true;
							}
							break;
						}
					}
				}
			}
		}

		foreach ( $attrs[ TireSpecs::ATTR_CONSTRUCTION ] ?? array() as $ct ) {
			$nc = TireSpecs::normalize_construction( (string) $ct['slug'] );
			if ( '' !== $nc ) {
				$const_set[ $nc ] = true;
			}
		}

		// Resolve printed designations (with R / ZR / B / -) for front & rear.
		if ( $is_kit && null !== $kspec ) {
			$front_desig = (string) ( $kspec[ TireSpecs::POS_FRONT ]['designation'] ?? '' );
			$rear_desig  = (string) ( $kspec[ TireSpecs::POS_REAR ]['designation'] ?? '' );
			foreach ( array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR ) as $ax ) {
				if ( ! empty( $kspec[ $ax ]['construction'] ) ) {
					$const_set[ (string) $kspec[ $ax ]['construction'] ] = true;
				}
			}
		}
		if ( '' === $front_desig && '' !== $front_canon ) {
			$fp          = SizeParser::parse( $front_canon );
			$f_con       = (string) ( $cidx['front_construction'] ?? $cidx['construction'] ?? array_key_first( $const_set ) ?? '' );
			$f_spd       = null !== $cidx && null !== ( $cidx['front_speed_rank'] ?? null )
				? TireSpecs::speed_code_for_rank( (int) $cidx['front_speed_rank'] )
				: (string) ( $attrs[ TireSpecs::ATTR_SPEED_RATING ][0]['name'] ?? '' );
			$front_desig = null !== $fp ? SizeParser::format_full_size( $fp, $f_con, $f_spd ) : $front_canon;
		}
		if ( '' === $rear_desig && '' !== $rear_canon ) {
			$rp         = SizeParser::parse( $rear_canon );
			$r_con      = (string) ( $cidx['rear_construction'] ?? $cidx['construction'] ?? array_key_first( $const_set ) ?? '' );
			$r_spd      = null !== $cidx && null !== ( $cidx['rear_speed_rank'] ?? null )
				? TireSpecs::speed_code_for_rank( (int) $cidx['rear_speed_rank'] )
				: (string) ( $attrs[ TireSpecs::ATTR_SPEED_RATING ][0]['name'] ?? '' );
			$rear_desig = null !== $rp ? SizeParser::format_full_size( $rp, $r_con, $r_spd ) : $rear_canon;
		}

		$sizes = array();
		if ( '' !== $front_canon ) {
			$sizes[] = $front_canon;
		}
		if ( '' !== $rear_canon && ( $is_kit || $rear_canon !== $front_canon ) ) {
			$sizes[] = $rear_canon;
		}

		// Assemble rich technical-specs haystack (attributes, sizes in all formats, synonyms, kit sheet).
		$spec_parts = is_array( $raw['terms'] ?? null ) ? $raw['terms'] : array();
		if ( '' !== (string) ( $raw['full_size'] ?? '' ) ) {
			$spec_parts[] = (string) $raw['full_size'];
		}
		foreach ( array_filter( array( $front_canon, $rear_canon, $front_desig, $rear_desig ) ) as $sz ) {
			$spec_parts[] = $sz;
			$spec_parts[] = str_replace( array( '/', '-' ), ' ', $sz );
		}
		if ( '' !== $pos ) {
			$spec_parts[] = TireSpecs::position_label( $pos );
			if ( $is_kit ) {
				$spec_parts[] = 'kit combo par juego delantero trasero';
			} elseif ( TireSpecs::POS_FRONT === $pos ) {
				$spec_parts[] = 'delantero delantera front';
			} elseif ( TireSpecs::POS_REAR === $pos ) {
				$spec_parts[] = 'trasero trasera rear';
			} elseif ( TireSpecs::POS_BOTH === $pos ) {
				$spec_parts[] = 'delantero delantera trasero trasera ambas';
			}
		}
		foreach ( array_keys( $const_set ) as $cs ) {
			$spec_parts[] = $cs;
			if ( isset( $fixed_terms[ TireSpecs::ATTR_CONSTRUCTION ][ $cs ] ) ) {
				$spec_parts[] = (string) $fixed_terms[ TireSpecs::ATTR_CONSTRUCTION ][ $cs ];
			}
		}
		foreach ( $attrs[ TireSpecs::ATTR_TUBE ] ?? array() as $tb ) {
			$slug = (string) $tb['slug'];
			if ( 'tl' === $slug || 'tl-tt' === $slug ) {
				$spec_parts[] = 'tl tubeless sin camara';
			}
			if ( 'tt' === $slug || 'tl-tt' === $slug ) {
				$spec_parts[] = 'tt tube type con camara';
			}
		}
		$load  = (string) ( $attrs[ TireSpecs::ATTR_LOAD_INDEX ][0]['name'] ?? '' );
		$speed = (string) ( $attrs[ TireSpecs::ATTR_SPEED_RATING ][0]['name'] ?? '' );
		if ( '' !== $load && '' !== $speed ) {
			$spec_parts[] = $load . $speed;
		}
		if ( null !== $kspec ) {
			foreach ( array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR ) as $ax ) {
				$a = $kspec[ $ax ];
				if ( '' !== (string) $a['line'] ) {
					$spec_parts[] = (string) $a['line'];
				}
				if ( null !== $a['load'] && '' !== (string) $a['speed'] ) {
					$spec_parts[] = (string) $a['load'] . (string) $a['speed'];
				}
			}
		}

		// Tire model lines ("Scorpion Trail 3", kits: one line per axle) for exact model phrases.
		$models = array();
		foreach ( $attrs[ TireSpecs::ATTR_LINE ] ?? array() as $ln ) {
			$models[] = (string) $ln['name'];
		}
		if ( null !== $kspec ) {
			foreach ( array( TireSpecs::POS_FRONT, TireSpecs::POS_REAR ) as $ax ) {
				$models[] = (string) ( $kspec[ $ax ]['line'] ?? '' );
			}
		}
		$models = array_values( array_unique( array_filter( $models ) ) );

		$desc_raw = trim( (string) ( $raw['excerpt'] ?? '' ) . ' ' . (string) ( $raw['content'] ?? '' ) );
		if ( '' !== $desc_raw ) {
			if ( function_exists( 'strip_shortcodes' ) ) {
				$desc_raw = strip_shortcodes( $desc_raw );
			}
			$desc_raw = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $desc_raw ) : strip_tags( $desc_raw ); // phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Fallback outside WP.
			$desc_raw = substr( $desc_raw, 0, 2500 );
		}

		return array(
			'id'              => (int) $raw['id'],
			'in_stock'        => ! empty( $raw['in_stock'] ),
			'is_kit'          => $is_kit,
			'size_from_title' => $size_from_title,
			'menu_order'      => (int) ( $raw['menu_order'] ?? 0 ),
			'front'           => $front_canon,
			'rear'            => $rear_canon,
			'front_desig'     => $front_desig,
			'rear_desig'      => $rear_desig,
			'sizes'           => $sizes,
			'constructions'   => array_keys( $const_set ),
			// pa_uso / pa_tubo slugs for "mixtas", "con tacos", "sin cámara" intents (SearchIntent).
			'usage'           => array_values( array_unique( array_map( static fn( $t ): string => (string) ( $t['slug'] ?? '' ), $attrs[ TireSpecs::ATTR_USAGE ] ?? array() ) ) ),
			'tube'            => array_values( array_unique( array_map( static fn( $t ): string => (string) ( $t['slug'] ?? '' ), $attrs[ TireSpecs::ATTR_TUBE ] ?? array() ) ) ),
			'title_hay'       => SearchText::haystack( (string) ( $raw['title'] ?? '' ) ),
			'sku_hay'         => SearchText::haystack( (string) ( $raw['sku'] ?? '' ) ),
			// " | " keeps two kit lines from forming a phrase across each other.
			'model_hay'       => implode( ' | ', array_map( array( SearchText::class, 'haystack' ), $models ) ),
			'spec_hay'        => SearchText::haystack( implode( ' ', $spec_parts ) ),
			'desc_hay'        => '' !== $desc_raw ? SearchText::haystack( $desc_raw ) : '',
		);
	}
}
