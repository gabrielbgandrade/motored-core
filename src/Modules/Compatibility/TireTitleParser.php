<?php
/**
 * Pure motorcycle tire specification parser from product titles, fitment evidence and unit catalog.
 *
 * @package Motored\Core
 */

declare(strict_types=1);

namespace Motored\Core\Modules\Compatibility;

use Motored\Core\Support\SearchText;

defined( 'ABSPATH' ) || exit;

/**
 * Extracts structured tire form values (compatible with TireAttributePlan::build()) from product titles
 * without touching the database. Unit-tested and reused by TireAutofillService and ProductTireAdmin.
 */
final class TireTitleParser {

	public const CONF_HIGH   = 'high';
	public const CONF_MEDIUM = 'medium';
	public const CONF_LOW    = 'low';

	/**
	 * Title keywords signalling a product is NOT a motorcycle tire (unless paired with tire nouns).
	 *
	 * @var list<string>
	 */
	private const NON_TIRE_WORDS = array(
		'camara',
		'camaras',
		'valvula',
		'valvulas',
		'pico',
		'picos',
		'aceite',
		'lubricante',
		'casco',
		'cascos',
		'guante',
		'guantes',
		'cadena',
		'cadenas',
		'pinon',
		'corona',
		'transmision',
		'pastilla',
		'pastillas',
		'bateria',
		'bujia',
		'filtro',
		'filtros',
		'inflador',
		'parche',
		'parches',
		'tarugo',
		'tarugos',
		'antipinchazo',
		'sellador',
		'espejo',
		'funda',
		'linga',
		'candado',
		'traba',
	);

	/**
	 * Words signalling a tire product (override non-tire words like "sin camara" / "con camara").
	 *
	 * @var list<string>
	 */
	private const TIRE_NOUNS = array(
		'cubierta',
		'cubiertas',
		'neumatico',
		'neumaticos',
		'goma',
		'gomas',
	);

	/**
	 * Words signalling a front + rear kit product.
	 *
	 * @var list<string>
	 */
	private const KIT_WORDS = array(
		'kit',
		'kits',
		'combo',
		'combos',
		'par',
		'juego',
		'set',
		'pack',
	);

	/**
	 * Approximate millimeter widths for alpha tire designations (used when ordering mixed kits).
	 *
	 * @var array<string,float>
	 */
	private const ALPHA_WIDTH_MM = array(
		'MH90' => 80.0,
		'MJ90' => 90.0,
		'MM90' => 90.0,
		'MN90' => 90.0,
		'MP85' => 100.0,
		'MR90' => 100.0,
		'MS85' => 110.0,
		'MT90' => 130.0,
		'MU85' => 140.0,
		'MV85' => 150.0,
	);

	/**
	 * Common motorcycle tire brand tokens stripped from model extraction when product_brand is absent.
	 *
	 * @var list<string>
	 */
	private const KNOWN_BRANDS = array(
		'pirelli',
		'metzeler',
		'michelin',
		'dunlop',
		'bridgestone',
		'mitas',
		'continental',
		'maxxis',
		'cst',
		'rinaldi',
		'maggion',
		'levorin',
		'imperial cord',
		'horng fortune',
		'kenda',
		'shinko',
		'avon',
		'heidenau',
		'irc',
		'vee rubber',
		'celimo',
		'nayasa',
		'technic',
		'vipal',
	);

	/**
	 * Tag/category keyword -> fixed pa_uso slug.
	 *
	 * @var array<string,string>
	 */
	private const USAGE_MAP = array(
		'touring'   => 'touring',
		'sport'     => 'sport',
		'pista'     => 'pista',
		'deportiv'  => 'sport',
		'trail'     => 'trail',
		'adventure' => 'trail',
		'mixt'      => 'trail',
		'doble'     => 'trail',
		'enduro'    => 'enduro',
		'motocross' => 'cross',
		'cross'     => 'cross',
		'off'       => 'enduro',
		'custom'    => 'custom',
		'clasic'    => 'custom',
		'cruiser'   => 'custom',
		'chopper'   => 'custom',
		'scooter'   => 'scooter',
		'ciudad'    => 'calle',
		'urbano'    => 'calle',
		'street'    => 'calle',
		'calle'     => 'calle',
	);

	/**
	 * Parses a product bundle into a structured draft suitable for TireAttributePlan::build().
	 *
	 * @param array<string,mixed> $product       Product metadata.
	 * @param array<string,mixed> $fitment_stats Aggregated fitment evidence from motored_compat_fitments.
	 * @phpstan-param array{id?:int,title:string,brand?:string,tags?:list<string>,categories?:list<string>,excerpt?:string} $product
	 * @phpstan-param array{by_size?:array<string,array{front:int,rear:int}>,pairs?:array<string,int>} $fitment_stats
	 * @return array{
	 *   status:string,
	 *   reason:string,
	 *   kind:string,
	 *   confidence:string,
	 *   brand_norm:string,
	 *   model_norm:string,
	 *   input:array<string,string>,
	 *   notes:list<string>,
	 *   kit_enrichment:string,
	 *   source_front_id:int,
	 *   source_rear_id:int
	 * }
	 */
	public static function parse_product( array $product, array $fitment_stats = array() ): array {
		$title      = trim( (string) ( $product['title'] ?? '' ) );
		$brand      = trim( (string) ( $product['brand'] ?? '' ) );
		$tags       = is_array( $product['tags'] ?? null ) ? $product['tags'] : array();
		$categories = is_array( $product['categories'] ?? null ) ? $product['categories'] : array();

		if ( '' === $title ) {
			return self::skipped( 'empty_title' );
		}
		if ( self::is_non_tire( $title, $categories ) ) {
			return self::skipped( 'non_tire' );
		}

		$occurrences = self::extract_size_occurrences( $title );
		if ( empty( $occurrences ) ) {
			return self::skipped( 'no_size' );
		}

		$is_kit_hint = self::has_kit_hint( $title, $categories );
		$tube        = self::extract_tube( $title );
		$usage       = self::extract_usage( $tags, $categories );
		$model       = self::extract_model( $title, $brand, $occurrences );
		$brand_norm  = '' !== $brand ? SearchText::normalize( $brand ) : self::detect_brand_norm( $title );
		$model_norm  = SearchText::compact( $model );
		// Unknown rating suffixes require review even when they occur after the model name.
		$unclear_rating = 1 === preg_match( '/(?<!\w)\d{2,3}[JKLMNPQRSTUHVWY](?:SMT|MT|M)(?!\w)/i', $title );

		// Kit branch: 2+ size occurrences in title (including identical scooter pairs like "120/70-12 + 120/70-12").
		if ( count( $occurrences ) >= 2 ) {
			$ordered = self::order_kit_axles( $occurrences[0], $occurrences[1], $fitment_stats );
			$front   = $ordered['front'];
			$rear    = $ordered['rear'];
			$notes   = array();
			if ( '' !== $ordered['note'] ) {
				$notes[] = $ordered['note'];
			}
			if ( $unclear_rating ) {
				$ordered['confidence'] = self::CONF_LOW;
			}

			$input = array(
				'position'          => TireSpecs::POS_KIT,
				'size'              => $front['designation'],
				'line'              => $model,
				'load'              => null !== $front['load'] ? (string) $front['load'] : '',
				'speed'             => $front['speed'],
				'construction'      => $front['construction'],
				'tube'              => $tube,
				'rear_size'         => $rear['designation'],
				'rear_line'         => $model,
				'rear_load'         => null !== $rear['load'] ? (string) $rear['load'] : '',
				'rear_speed'        => $rear['speed'],
				'rear_construction' => $rear['construction'],
				'rear_tube'         => $tube,
				'usage'             => $usage,
			);

			return array(
				'status'          => 'parsed',
				'reason'          => '',
				'kind'            => 'kit',
				'confidence'      => $ordered['confidence'],
				'brand_norm'      => $brand_norm,
				'model_norm'      => $model_norm,
				'input'           => $input,
				'notes'           => $notes,
				'kit_enrichment'  => 'none',
				'source_front_id' => 0,
				'source_rear_id'  => 0,
			);
		}

		// Single tire branch (if the title says "Kit" with only 1 size, flag low confidence for review).
		$one      = $occurrences[0];
		$pos_info = self::resolve_unit_position( $one, $title, $categories, $fitment_stats );
		$notes    = array();
		if ( '' !== $pos_info['note'] ) {
			$notes[] = $pos_info['note'];
		}
		$confidence = $pos_info['confidence'];
		if ( $unclear_rating ) {
			$confidence = self::CONF_LOW;
		}
		if ( $is_kit_hint ) {
			$confidence = self::CONF_LOW;
			$notes[]    = 'kit_single_size';
		}

		$input = array(
			'position'     => $pos_info['position'],
			'size'         => $one['designation'],
			'line'         => $model,
			'load'         => null !== $one['load'] ? (string) $one['load'] : '',
			'speed'        => $one['speed'],
			'construction' => $one['construction'],
			'tube'         => $tube,
			'usage'        => $usage,
		);

		return array(
			'status'          => 'parsed',
			'reason'          => '',
			'kind'            => 'unit',
			'confidence'      => $confidence,
			'brand_norm'      => $brand_norm,
			'model_norm'      => $model_norm,
			'input'           => $input,
			'notes'           => $notes,
			'kit_enrichment'  => '',
			'source_front_id' => 0,
			'source_rear_id'  => 0,
		);
	}

	/**
	 * Enriches a parsed kit draft by matching each axle (front and rear) against unit tires in the catalog.
	 *
	 * Only inherits load, speed, tube and construction/designation upgrades when candidates agree (never guesses
	 * when two unit tires of the same brand + model + size disagree on ratings).
	 *
	 * @param array<string,mixed>            $draft      Output of parse_product() with kind === 'kit'.
	 * @param array<int,array<string,mixed>> $unit_index Catalog unit tires.
	 * @phpstan-param list<array{id:int,brand_norm:string,model_norm:string,canonical:string,position:string,designation:string,load:string,speed:string,construction:string,tube:string,line:string}> $unit_index
	 * @return array<string,mixed>
	 */
	public static function enrich_kit_from_units( array $draft, array $unit_index ): array {
		if ( 'parsed' !== ( $draft['status'] ?? '' ) || 'kit' !== ( $draft['kind'] ?? '' ) || empty( $unit_index ) ) {
			return $draft;
		}

		$brand_norm = (string) ( $draft['brand_norm'] ?? '' );
		$model_norm = (string) ( $draft['model_norm'] ?? '' );
		if ( '' === $brand_norm || '' === $model_norm ) {
			return $draft;
		}

		$matched_axles = 0;
		$has_conflict  = false;
		foreach ( array(
			TireSpecs::POS_FRONT => '',
			TireSpecs::POS_REAR  => 'rear_',
		) as $axle => $prefix ) {
			$size_key = TireSpecs::POS_FRONT === $axle ? 'size' : 'rear_size';
			$raw_size = (string) ( $draft['input'][ $size_key ] ?? '' );
			$canon    = SizeParser::canonical( $raw_size );
			if ( null === $canon ) {
				continue;
			}

			$match = self::find_matching_unit( $unit_index, $brand_norm, $model_norm, $canon, $axle );
			if ( null === $match ) {
				continue;
			}
			if ( ! empty( $match['conflict'] ) ) {
				$has_conflict = true;
				continue;
			}

			++$matched_axles;
			$u = $match['unit'];
			if ( TireSpecs::POS_FRONT === $axle ) {
				$draft['source_front_id'] = (int) $u['id'];
			} else {
				$draft['source_rear_id'] = (int) $u['id'];
			}

			// Upgrade generic "-" designation to unit's printed designation (e.g. "120/70-17" -> "120/70ZR17")
			// only when the kit title did not already specify radial/belted construction.
			$kit_const = (string) ( $draft['input'][ $prefix . 'construction' ] ?? '' );
			if ( '' === $kit_const || TireSpecs::CONST_DIAGONAL === $kit_const ) {
				if ( '' !== $u['construction'] && TireSpecs::CONST_DIAGONAL !== $u['construction'] && ! str_contains( strtoupper( $raw_size ), 'D' ) ) {
					// If the kit title explicitly wrote "-" while the matching unit is radial/belted, inherit both.
					if ( str_contains( $raw_size, '-' ) ) {
						$draft['input'][ $prefix . 'construction' ] = $u['construction'];
						if ( '' !== $u['designation'] ) {
							$draft['input'][ $size_key ] = $u['designation'];
						}
					}
				} elseif ( '' === $kit_const && '' !== $u['construction'] ) {
					$draft['input'][ $prefix . 'construction' ] = $u['construction'];
				}
			}

			if ( '' === (string) ( $draft['input'][ $prefix . 'load' ] ?? '' ) && '' !== $u['load'] ) {
				$draft['input'][ $prefix . 'load' ] = $u['load'];
			}
			if ( '' === (string) ( $draft['input'][ $prefix . 'speed' ] ?? '' ) && '' !== $u['speed'] ) {
				$draft['input'][ $prefix . 'speed' ] = $u['speed'];
			}
			if ( '' === (string) ( $draft['input'][ $prefix . 'tube' ] ?? '' ) && '' !== $u['tube'] ) {
				$draft['input'][ $prefix . 'tube' ] = $u['tube'];
			}
			if ( '' === (string) ( $draft['input'][ $prefix . 'line' ] ?? '' ) && '' !== $u['line'] ) {
				$draft['input'][ $prefix . 'line' ] = $u['line'];
			}
		}

		if ( 2 === $matched_axles ) {
			$draft['kit_enrichment'] = 'matched';
		} elseif ( 1 === $matched_axles ) {
			$draft['kit_enrichment'] = 'partial';
		} elseif ( $has_conflict ) {
			$draft['kit_enrichment'] = 'conflict';
			$draft['notes'][]        = 'unit_conflict';
		} else {
			$draft['kit_enrichment'] = 'none';
		}

		return $draft;
	}

	/**
	 * Finds a consistent unit-tire match for one axle of a kit.
	 *
	 * @param array<int,array<string,mixed>> $unit_index Units.
	 * @param string                         $brand_norm Normalized brand.
	 * @param string                         $model_norm Compact normalized model.
	 * @param string                         $canonical  Canonical size.
	 * @param string                         $axle       'front'|'rear'.
	 * @phpstan-param list<array{id:int,brand_norm:string,model_norm:string,canonical:string,position:string,designation:string,load:string,speed:string,construction:string,tube:string,line:string}> $unit_index
	 * @return array{conflict:bool,unit:array{id:int,brand_norm:string,model_norm:string,canonical:string,position:string,designation:string,load:string,speed:string,construction:string,tube:string,line:string}}|null
	 */
	private static function find_matching_unit( array $unit_index, string $brand_norm, string $model_norm, string $canonical, string $axle ): ?array {
		$candidates = array();
		foreach ( $unit_index as $u ) {
			if ( $u['canonical'] !== $canonical ) {
				continue;
			}
			if ( '' !== $u['position'] && $u['position'] !== $axle && TireSpecs::POS_BOTH !== $u['position'] ) {
				continue;
			}
			if ( '' === $brand_norm || $u['brand_norm'] !== $brand_norm ) {
				continue;
			}
			if ( '' === $model_norm || $u['model_norm'] !== $model_norm ) {
				continue;
			}
			$candidates[] = $u;
		}

		if ( empty( $candidates ) ) {
			return null;
		}
		if ( 1 === count( $candidates ) ) {
			return array(
				'conflict' => false,
				'unit'     => $candidates[0],
			);
		}

		// Multiple matching unit SKUs: allow inheritance only if they agree on non-empty load/speed/tube/construction.
		$merged = $candidates[0];
		foreach ( array_slice( $candidates, 1 ) as $other ) {
			foreach ( array( 'load', 'speed', 'construction', 'tube' ) as $k ) {
				if ( '' !== $merged[ $k ] && '' !== $other[ $k ] && $merged[ $k ] !== $other[ $k ] ) {
					return array(
						'conflict' => true,
						'unit'     => $candidates[0],
					);
				}
				if ( '' === $merged[ $k ] && '' !== $other[ $k ] ) {
					$merged[ $k ] = $other[ $k ];
				}
			}
		}
		return array(
			'conflict' => false,
			'unit'     => $merged,
		);
	}

	/**
	 * Extracts all tire size occurrences in left-to-right order along with any adjacent load/speed suffix.
	 *
	 * @param string $title Raw product title.
	 * @return list<array{
	 *   raw:string,
	 *   start:int,
	 *   end:int,
	 *   canonical:string,
	 *   designation:string,
	 *   notation:string,
	 *   width:string,
	 *   aspect:int|null,
	 *   rim:int,
	 *   construction:string,
	 *   load:int|null,
	 *   speed:string,
	 *   suffix_raw:string
	 * }>
	 */
	public static function extract_size_occurrences( string $title ): array {
		$work = str_replace( array( '–', '—', '−' ), '-', $title );
		// Normalize "120-80-18" and "120/80x18" while preserving character offsets as closely as possible.
		$work = (string) preg_replace( '/(?<![\w-])(\d{2,3})-(\d{2,3})-(\d{1,2})(?![\d-])/', '$1/$2-$3', $work );
		$work = (string) preg_replace( '/(?<![\w-])(\d{2,3})\/(\d{2,3})[xX](\d{1,2})(?![\d-])/', '$1/$2-$3', $work );

		$patterns = array(
			// Metric: 120/70ZR17, 150/70-17, 140/80R17, 120/70 17.
			'/(?<!\d)(\d{2,3})\s*\/\s*(\d{2,3})\s*(ZR|VR|VB|R|B|D|-|\s+)\s*(\d{1,2})(?!\d)/i',
			// Alpha: MT90B16, MU85-16.
			'/\b(M[HJMNPRSTUV]\d{2})\s*(ZR|R|B|D|-)?\s*(\d{1,2})(?!\d)/i',
			// Imperial: 3.00-18, 4.10-18, 2.75R18, 4,10-18.
			'/(?<!\d)(\d+[.,]\d{1,2})\s*(R|B|X|-|\s+)\s*(\d{1,2})(?!\d)/i',
		);

		$hits = array();
		foreach ( $patterns as $pattern ) {
			if ( preg_match_all( $pattern, $work, $matches, PREG_OFFSET_CAPTURE ) ) {
				foreach ( $matches[0] as $hit ) {
					$raw   = (string) $hit[0];
					$start = (int) $hit[1];
					$end   = $start + strlen( $raw );
					// Skip overlaps with an already captured span.
					$overlaps = false;
					foreach ( $hits as $existing ) {
						if ( $start < $existing['end'] && $end > $existing['start'] ) {
							$overlaps = true;
							break;
						}
					}
					if ( $overlaps ) {
						continue;
					}
					$parsed = SizeParser::parse( $raw );
					$desig  = SizeParser::designation( $raw );
					if ( null === $parsed || null === $desig ) {
						continue;
					}

					// Inspect the text immediately after the size (up to the next "+" or end) for load + speed.
					$tail       = substr( $work, $end, 18 );
					$plus_pos   = strpos( $tail, '+' );
					$slice      = false !== $plus_pos ? substr( $tail, 0, $plus_pos ) : $tail;
					$suffix     = TireSpecs::parse_load_speed_suffix( $raw . $slice );
					$suffix_raw = '';
					if ( ( null !== $suffix['load'] || '' !== $suffix['speed'] ) && 1 === preg_match( '/^\s*\(?\s*\d{2,3}\s*(?:\(W\)|[JKLMNPQRSTUHVWY])\)?/i', $slice, $sm ) ) {
						$suffix_raw = (string) $sm[0];
					} elseif ( 1 === preg_match( '/^\s*\d{2,3}[JKLMNPQRSTUHVWY](?:SMT|MT|M)\b/i', $slice, $sm ) ) {
						// Remove the unrecognized rating from the model, but do not guess its meaning.
						$suffix_raw = (string) $sm[0];
					}
					$speed = $suffix['speed'];
					if ( '' === $speed && 1 === preg_match( '/\d{2,3}\s*\/\s*\d{2,3}\s*(ZR|VR)\s*\d/i', $raw, $zrm ) ) {
						$speed = strtoupper( $zrm[1] );
					}

					$hits[] = array(
						'raw'          => $raw,
						'start'        => $start,
						'end'          => $end,
						'canonical'    => $parsed['canonical'],
						'designation'  => $desig['designation'],
						'notation'     => $parsed['notation'],
						'width'        => $parsed['width'],
						'aspect'       => $parsed['aspect'],
						'rim'          => $parsed['rim'],
						'construction' => $desig['construction'],
						'load'         => $suffix['load'],
						'speed'        => $speed,
						'suffix_raw'   => $suffix_raw,
					);
				}
			}
		}

		usort( $hits, static fn( array $a, array $b ): int => $a['start'] <=> $b['start'] );
		return $hits;
	}

	/**
	 * Orders two kit sizes into (front, rear) using motorcycle fitments first, then tire geometry.
	 *
	 * @param array<string,mixed> $a             First size occurrence.
	 * @param array<string,mixed> $b             Second size occurrence.
	 * @param array<string,mixed> $fitment_stats Fitment stats.
	 * @return array{front:array<string,mixed>,rear:array<string,mixed>,confidence:string,note:string}
	 */
	private static function order_kit_axles( array $a, array $b, array $fitment_stats ): array {
		$ca = (string) $a['canonical'];
		$cb = (string) $b['canonical'];
		if ( $ca === $cb ) {
			return array(
				'front'      => $a,
				'rear'       => $b,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'identical_kit_sizes',
			);
		}

		// 1. Exact motorcycle pairs in motored_compat_fitments (strongest signal).
		$pairs = is_array( $fitment_stats['pairs'] ?? null ) ? $fitment_stats['pairs'] : array();
		$ab    = (int) ( $pairs[ $ca . '|' . $cb ] ?? 0 );
		$ba    = (int) ( $pairs[ $cb . '|' . $ca ] ?? 0 );
		if ( $ab > $ba ) {
			return array(
				'front'      => $a,
				'rear'       => $b,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'pair_fitment',
			);
		}
		if ( $ba > $ab ) {
			return array(
				'front'      => $b,
				'rear'       => $a,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'pair_fitment',
			);
		}

		// 2. Individual axle frequencies in motored_compat_fitments.
		$by_size  = is_array( $fitment_stats['by_size'] ?? null ) ? $fitment_stats['by_size'] : array();
		$fa       = (int) ( $by_size[ $ca ]['front'] ?? 0 );
		$ra       = (int) ( $by_size[ $ca ]['rear'] ?? 0 );
		$fb       = (int) ( $by_size[ $cb ]['front'] ?? 0 );
		$rb       = (int) ( $by_size[ $cb ]['rear'] ?? 0 );
		$score_ab = ( $fa - $ra ) + ( $rb - $fb );
		$score_ba = ( $fb - $rb ) + ( $ra - $fa );
		if ( $score_ab > 0 && $score_ab > $score_ba ) {
			return array(
				'front'      => $a,
				'rear'       => $b,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'size_fitment',
			);
		}
		if ( $score_ba > 0 && $score_ba > $score_ab ) {
			return array(
				'front'      => $b,
				'rear'       => $a,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'size_fitment',
			);
		}

		// 3. Tire physics (handles metric + metric AND metric + imperial like 130/90-15 + 3.00-18).
		$wa = self::width_mm( $a );
		$wb = self::width_mm( $b );
		if ( abs( $wa - $wb ) >= 5.0 ) {
			return $wa < $wb
				? array(
					'front'      => $a,
					'rear'       => $b,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'width_geometry',
				)
				: array(
					'front'      => $b,
					'rear'       => $a,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'width_geometry',
				);
		}

		// Equal widths: larger rim goes on the front axle (e.g. 90/90-21 front + 90/90-18 rear).
		$rima = (int) $a['rim'];
		$rimb = (int) $b['rim'];
		if ( $rima !== $rimb ) {
			return $rima > $rimb
				? array(
					'front'      => $a,
					'rear'       => $b,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'rim_geometry',
				)
				: array(
					'front'      => $b,
					'rear'       => $a,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'rim_geometry',
				);
		}

		return array(
			'front'      => $a,
			'rear'       => $b,
			'confidence' => self::CONF_MEDIUM,
			'note'       => 'title_order',
		);
	}

	/**
	 * Determines front / rear / both for a single tire using explicit markers, fitments, then geometry.
	 *
	 * @param array<string,mixed> $occ           Parsed size occurrence.
	 * @param string              $title         Product title.
	 * @param array<int,string>   $categories    Category names/slugs.
	 * @param array<string,mixed> $fitment_stats Fitment stats.
	 * @return array{position:string,confidence:string,note:string}
	 */
	private static function resolve_unit_position( array $occ, string $title, array $categories, array $fitment_stats ): array {
		$norm_title = ' ' . SearchText::normalize( $title ) . ' ';
		$norm_cats  = ' ' . SearchText::normalize( implode( ' ', $categories ) ) . ' ';

		// 1. Explicit front/rear/both markers in title or category.
		$has_front = 1 === preg_match( '/\b(?:delantera|delantero|delanteras|delanteros|front|del\.?)\b/', $norm_title )
			|| 1 === preg_match( '/\(\s*F\s*\)/i', $title )
			|| 1 === preg_match( '/\b(?:delantera|delantero|delanteras|delanteros|front)\b/', $norm_cats );
		$has_rear  = 1 === preg_match( '/\b(?:trasera|trasero|traseras|traseros|rear|tras\.?)\b/', $norm_title )
			|| 1 === preg_match( '/\(\s*R\s*\)/i', $title )
			|| 1 === preg_match( '/\b(?:trasera|trasero|traseras|traseros|rear)\b/', $norm_cats );
		$has_both  = 1 === preg_match( '/\b(?:ambas|universal|del\/tras|f\/r)\b/', $norm_title );

		if ( $has_both || ( $has_front && $has_rear ) ) {
			return array(
				'position'   => TireSpecs::POS_BOTH,
				'confidence' => self::CONF_HIGH,
				'note'       => 'explicit_title',
			);
		}
		if ( $has_front ) {
			return array(
				'position'   => TireSpecs::POS_FRONT,
				'confidence' => self::CONF_HIGH,
				'note'       => 'explicit_title',
			);
		}
		if ( $has_rear ) {
			return array(
				'position'   => TireSpecs::POS_REAR,
				'confidence' => self::CONF_HIGH,
				'note'       => 'explicit_title',
			);
		}

		// 2. Fitment evidence from motored_compat_fitments.
		$canon   = (string) $occ['canonical'];
		$by_size = is_array( $fitment_stats['by_size'] ?? null ) ? $fitment_stats['by_size'] : array();
		$front_n = (int) ( $by_size[ $canon ]['front'] ?? 0 );
		$rear_n  = (int) ( $by_size[ $canon ]['rear'] ?? 0 );
		$total   = $front_n + $rear_n;
		if ( $total > 0 ) {
			if ( $front_n > 0 && 0 === $rear_n ) {
				return array(
					'position'   => TireSpecs::POS_FRONT,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'fitment_front',
				);
			}
			if ( $rear_n > 0 && 0 === $front_n ) {
				return array(
					'position'   => TireSpecs::POS_REAR,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'fitment_rear',
				);
			}
			if ( $front_n / $total >= 0.90 && $front_n >= 2 ) {
				return array(
					'position'   => TireSpecs::POS_FRONT,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'fitment_front_dominant',
				);
			}
			if ( $rear_n / $total >= 0.90 && $rear_n >= 2 ) {
				return array(
					'position'   => TireSpecs::POS_REAR,
					'confidence' => self::CONF_MEDIUM,
					'note'       => 'fitment_rear_dominant',
				);
			}
			return array(
				'position'   => TireSpecs::POS_BOTH,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'fitment_ambiguous',
			);
		}

		// 3. Dimensional fallback when no motorcycle fitment references this size yet.
		$w_mm = self::width_mm( $occ );
		$rim  = (int) $occ['rim'];
		if ( $rim >= 19 && $w_mm <= 125.0 ) {
			return array(
				'position'   => TireSpecs::POS_FRONT,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'rim_front_heuristic',
			);
		}
		if ( $w_mm >= 140.0 ) {
			return array(
				'position'   => TireSpecs::POS_REAR,
				'confidence' => self::CONF_MEDIUM,
				'note'       => 'width_rear_heuristic',
			);
		}

		return array(
			'position'   => '',
			'confidence' => self::CONF_LOW,
			'note'       => 'position_unknown',
		);
	}

	/**
	 * Converts metric, imperial or alpha tire width into approximate millimeters for axle comparisons.
	 *
	 * @param array<string,mixed> $occ Parsed size occurrence.
	 */
	private static function width_mm( array $occ ): float {
		$notation = (string) ( $occ['notation'] ?? '' );
		$width    = (string) ( $occ['width'] ?? '' );
		if ( SizeParser::NOTATION_IMPERIAL === $notation ) {
			return (float) $width * 25.4;
		}
		if ( SizeParser::NOTATION_ALPHA === $notation ) {
			return self::ALPHA_WIDTH_MM[ strtoupper( $width ) ] ?? 110.0;
		}
		return (float) $width;
	}

	/**
	 * Extracts tube type slug ('tl', 'tt', 'tl-tt' or '') from the title.
	 *
	 * @param string $title Raw product title.
	 */
	private static function extract_tube( string $title ): string {
		$upper = strtoupper( $title );
		if ( 1 === preg_match( '/\b(?:TL\s*\/\s*TT|TT\s*\/\s*TL)\b/', $upper ) ) {
			return 'tl-tt';
		}
		$has_tl = 1 === preg_match( '/\bTL\b/', $upper ) || str_contains( SearchText::normalize( $title ), 'tubeless' ) || str_contains( SearchText::normalize( $title ), 'sin camara' );
		$has_tt = 1 === preg_match( '/\bTT\b/', $upper ) || str_contains( SearchText::normalize( $title ), 'tube type' ) || str_contains( SearchText::normalize( $title ), 'con camara' );
		if ( $has_tl && $has_tt ) {
			return 'tl-tt';
		}
		if ( $has_tl ) {
			return 'tl';
		}
		if ( $has_tt ) {
			return 'tt';
		}
		return '';
	}

	/**
	 * Maps product tags / categories to a fixed pa_uso slug when possible.
	 *
	 * @param array<int,string> $tags       Product tag names.
	 * @param array<int,string> $categories Product category names.
	 */
	private static function extract_usage( array $tags, array $categories ): string {
		$fixed = AttributeInstaller::fixed_term_sets();
		$valid = is_array( $fixed[ TireSpecs::ATTR_USAGE ] ?? null ) ? $fixed[ TireSpecs::ATTR_USAGE ] : array();
		if ( empty( $valid ) ) {
			return '';
		}
		foreach ( array_merge( $tags, $categories ) as $label ) {
			$norm = SearchText::normalize( $label );
			foreach ( self::USAGE_MAP as $needle => $slug ) {
				if ( isset( $valid[ $slug ] ) && str_contains( $norm, $needle ) ) {
					return $slug;
				}
			}
		}
		return '';
	}

	/**
	 * Extracts the clean tire model name from the title by stripping generic nouns, brand, sizes and spec tokens.
	 *
	 * @param string                         $title       Raw title.
	 * @param string                         $brand       Product brand name.
	 * @param array<int,array<string,mixed>> $occurrences Extracted size occurrences.
	 */
	private static function extract_model( string $title, string $brand, array $occurrences ): string {
		$clean = str_replace( array( '–', '—', '−' ), '-', $title );
		// Remove extracted sizes and their immediate load/speed suffixes.
		foreach ( $occurrences as $occ ) {
			$raw_plus_suffix = (string) $occ['raw'] . (string) $occ['suffix_raw'];
			$clean           = str_ireplace( $raw_plus_suffix, ' ', $clean );
			$clean           = str_ireplace( (string) $occ['raw'], ' ', $clean );
		}
		// Remove informal size forms if they differed from matched normalized text.
		$clean = (string) preg_replace( '/(?<![\w-])\d{2,3}\s*[-xX\/]\s*\d{2,3}\s*[-xX]\s*\d{1,2}(?![\d-])/', ' ', $clean );

		// Strip leading kit/tire phrases.
		$clean = (string) preg_replace( '/\b(?:kit|combo|par|juego|set|pack)\s+(?:de\s+)?(?:cubiertas?|neum[aá]ticos?|gomas?)\b/iu', ' ', $clean );
		$clean = (string) preg_replace( '/\b(?:kit|combo|par|juego|cubiertas?|neum[aá]ticos?|gomas?|para\s+motos?|de\s+motos?|moto)\b/iu', ' ', $clean );

		// Strip brand name (from product_brand or known brand list).
		if ( '' !== $brand ) {
			$clean = (string) preg_replace( '/\b' . preg_quote( $brand, '/' ) . '\b/iu', ' ', $clean );
		}
		foreach ( self::KNOWN_BRANDS as $kb ) {
			$clean = (string) preg_replace( '/\b' . preg_quote( $kb, '/' ) . '\b/iu', ' ', $clean );
		}

		// Strip spec tokens: load/speed, tube, position, M/C, reinforced, connectors.
		$clean = (string) preg_replace( '/\b(?:TL\s*\/\s*TT|TT\s*\/\s*TL|TL|TT|TUBELESS|TUBE\s+TYPE|SIN\s+C[AÁ]MARA|CON\s+C[AÁ]MARA|M\/C|REINF\.?|RF|XL|NHS|M\+S|DELANTER[AO]S?|TRASER[AO]S?|FRONT|REAR|DEL\.?|TRAS\.?|AMBAS)\b/iu', ' ', $clean );
		$clean = (string) preg_replace( '/\(\s*[FR]\s*\)/i', ' ', $clean );
		$clean = (string) preg_replace( '/(?<!\w)\d{2,3}[JKLMNPQRSTUHVWY](?:SMT|MT|M)(?!\w)/i', ' ', $clean );
		$clean = (string) preg_replace( '/(?<!\w)\(?\d{2,3}(?:\(W\)|[JKLMNPQRSTUHVWY])\)?(?!\w)/', ' ', $clean );
		$clean = (string) preg_replace( '/(?<!\w)\+S\b/i', ' ', $clean );
		$clean = (string) preg_replace( '/[+&,|]+/', ' ', $clean );
		$clean = (string) preg_replace( '/\b(?:de|del|y|e|para|con|sin)\b/iu', ' ', $clean );
		$clean = (string) preg_replace( '/\s+/', ' ', $clean );
		$clean = trim( $clean, " \t\n\r\0\x0B-/.,()" );

		// Ignore 1-char leftovers.
		if ( strlen( $clean ) < 2 ) {
			return '';
		}
		return $clean;
	}

	/**
	 * Detects a known tire brand from the title when product_brand taxonomy is not assigned yet.
	 *
	 * @param string $title Raw title.
	 */
	private static function detect_brand_norm( string $title ): string {
		$norm = ' ' . SearchText::normalize( $title ) . ' ';
		foreach ( self::KNOWN_BRANDS as $kb ) {
			if ( str_contains( $norm, ' ' . $kb . ' ' ) ) {
				return $kb;
			}
		}
		return '';
	}

	/**
	 * Detects products that are clearly NOT tires (inner tubes like "Camara de aire MB 18", valves, oil, etc.).
	 *
	 * @param string            $title      Product title.
	 * @param array<int,string> $categories Category names/slugs.
	 */
	private static function is_non_tire( string $title, array $categories ): bool {
		$norm_title = SearchText::normalize( $title );
		if ( '' === $norm_title ) {
			return true;
		}
		$tokens = explode( ' ', $norm_title );
		foreach ( $tokens as $tok ) {
			if ( in_array( $tok, self::TIRE_NOUNS, true ) ) {
				return false;
			}
		}
		// Phrases like "sin camara" / "con camara" describe a tire, not an inner tube product.
		$without_tube_phrase = str_replace( array( 'sin camara', 'con camara' ), '', $norm_title );
		foreach ( explode( ' ', trim( $without_tube_phrase ) ) as $tok ) {
			if ( '' !== $tok && in_array( $tok, self::NON_TIRE_WORDS, true ) ) {
				return true;
			}
		}
		foreach ( $categories as $cat ) {
			$c_norm = SearchText::normalize( $cat );
			if ( '' !== $c_norm && in_array( $c_norm, array( 'camaras', 'camara', 'accesorios', 'lubricantes', 'aceites', 'cascos', 'repuestos' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether the title or categories explicitly indicate a kit/combo.
	 *
	 * @param string            $title      Title.
	 * @param array<int,string> $categories Categories.
	 */
	private static function has_kit_hint( string $title, array $categories ): bool {
		$norm = SearchText::normalize( $title . ' ' . implode( ' ', $categories ) );
		foreach ( explode( ' ', $norm ) as $tok ) {
			if ( in_array( $tok, self::KIT_WORDS, true ) ) {
				return true;
			}
		}
		// M+S and the standalone +S marker are not kit separators.
		$without_markings = (string) preg_replace( '/\bM\s*\+\s*S\b|(?<!\w)\+S\b/i', ' ', $title );
		return str_contains( $without_markings, '+' );
	}

	/**
	 * Helper for skipped products.
	 *
	 * @param string $reason Machine-readable skip reason.
	 * @return array{
	 *   status:string,
	 *   reason:string,
	 *   kind:string,
	 *   confidence:string,
	 *   brand_norm:string,
	 *   model_norm:string,
	 *   input:array<string,string>,
	 *   notes:list<string>,
	 *   kit_enrichment:string,
	 *   source_front_id:int,
	 *   source_rear_id:int
	 * }
	 */
	private static function skipped( string $reason ): array {
		return array(
			'status'          => 'skip',
			'reason'          => $reason,
			'kind'            => '',
			'confidence'      => '',
			'brand_norm'      => '',
			'model_norm'      => '',
			'input'           => array(),
			'notes'           => array(),
			'kit_enrichment'  => '',
			'source_front_id' => 0,
			'source_rear_id'  => 0,
		);
	}
}
