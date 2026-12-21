<?php
/**
 * Motorcycle riding-style options from pa_uso, sanitization, labels and deterministic icon mapping.
 *
 * @package Motored\Core
 */

declare(strict_types=1);

namespace Motored\Core\Modules\Compatibility;

defined( 'ABSPATH' ) || exit;

/**
 * Resolves a motorcycle's pa_uso riding style and maps any usage slug to a canonical storefront icon group.
 */
final class BikeStyle {

	public const DEFAULT_STYLE = 'sport';

	public const ICON_STYLES = array( 'sport', 'touring', 'trail', 'scooter', 'custom', 'motocross' );

	/**
	 * Sanitizes a pa_uso riding-style term slug (lowercase ASCII slug a-z0-9-, max 64 chars).
	 *
	 * @param string $style Raw style slug.
	 */
	public static function sanitize( string $style ): string {
		$raw   = trim( $style );
		$slug  = function_exists( 'sanitize_title' ) ? sanitize_title( $raw ) : $raw;
		$clean = (string) preg_replace( '/[^a-z0-9-]+/', '-', strtolower( $slug ) );
		$clean = trim( $clean, '-' );
		if ( '' === $clean ) {
			return '';
		}
		$clean = trim( substr( $clean, 0, 64 ), '-' );
		return $clean;
	}

	/**
	 * Sanitizes a canonical icon key against the fixed 6-icon allowlist.
	 *
	 * @param string $icon Raw icon key.
	 */
	public static function sanitize_icon( string $icon ): string {
		$clean = strtolower( trim( $icon ) );
		return in_array( $clean, self::ICON_STYLES, true ) ? $clean : '';
	}

	/**
	 * Live riding-style options sourced from WooCommerce's global pa_uso attribute (or fixed defaults).
	 *
	 * @return array<string,string> Slug => display label.
	 */
	public static function options(): array {
		$out = array();
		$tax = 'pa_' . TireSpecs::ATTR_USAGE;
		if ( function_exists( 'taxonomy_exists' ) && taxonomy_exists( $tax ) && function_exists( 'get_terms' ) ) {
			$terms  = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
					'orderby'    => 'name',
					'order'      => 'ASC',
				)
			);
			$is_err = function_exists( 'is_wp_error' ) && is_wp_error( $terms );
			if ( ! $is_err && is_array( $terms ) ) {
				foreach ( $terms as $term ) {
					if ( is_object( $term ) && property_exists( $term, 'slug' ) && property_exists( $term, 'name' ) ) {
						$slug = self::sanitize( (string) $term->slug );
						if ( '' !== $slug ) {
							$out[ $slug ] = (string) $term->name;
						}
					}
				}
			}
		}
		if ( ! empty( $out ) ) {
			return $out;
		}

		$fallback = AttributeInstaller::fixed_term_sets()[ TireSpecs::ATTR_USAGE ] ?? array();
		foreach ( $fallback as $slug => $name ) {
			$clean = self::sanitize( (string) $slug );
			if ( '' !== $clean ) {
				$out[ $clean ] = (string) $name;
			}
		}
		return $out;
	}

	/**
	 * Display label for a pa_uso riding-style slug from live options (with legacy alias and slug fallback).
	 *
	 * @param string                    $slug    Usage slug.
	 * @param array<string,string>|null $options Optional pre-fetched options map.
	 */
	public static function label( string $slug, ?array $options = null ): string {
		$clean = self::sanitize( $slug );
		if ( '' === $clean ) {
			return '';
		}
		$map = null !== $options ? $options : self::options();
		if ( isset( $map[ $clean ] ) ) {
			return $map[ $clean ];
		}
		if ( 'motocross' === $clean && isset( $map['cross'] ) ) {
			return $map['cross'];
		}
		return ucfirst( str_replace( '-', ' ', $clean ) );
	}

	/**
	 * Resolves the real pa_uso riding-style slug from an explicit override or deterministic brand/model/rim rules.
	 *
	 * @param string              $explicit_style Explicit pa_uso slug stored on the model.
	 * @param string              $brand          Motorcycle brand name.
	 * @param string              $model          Motorcycle model name.
	 * @param array<string,mixed> $front_axes     Front axle size map keyed by canonical size.
	 * @param array<string,mixed> $rear_axes      Rear axle size map keyed by canonical size.
	 */
	public static function resolve_usage( string $explicit_style, string $brand, string $model, array $front_axes = array(), array $rear_axes = array() ): string {
		$explicit = self::sanitize( $explicit_style );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		$front_rims = self::extract_rims( $front_axes );
		$rear_rims  = self::extract_rims( $rear_axes );
		$front_max  = empty( $front_rims ) ? 0 : max( $front_rims );
		$rear_min   = empty( $rear_rims ) ? 0 : min( $rear_rims );

		$b    = self::normalize( $brand );
		$m    = self::normalize( $model );
		$full = trim( $b . ' ' . $m );

		// 1. Scooter.
		if (
			1 === preg_match( '/\b(scooter|vespa|nmax|xmax|tmax|pcx|forza|burgman|citycom|downtown|agility|cruisym|joyride|fiddle|primavera|sprint\s*\d+|gts\s*\d+|c\s*400|c\s*650|x-?adv|adv\s*1[56]0|368\s*g|sh\s*1[25]0|sh\s*3[05]0|elite\s*125|dio|lead|bws|ray\s*zr|navi|kymco|sym)\b/', $full )
			|| ( $rear_min > 0 && $rear_min <= 14 )
			|| ( $front_max > 0 && $front_max <= 14 )
		) {
			return 'scooter';
		}

		// 2. Enduro / Dual-sport.
		if ( 1 === preg_match( '/\b(enduro|xr\s*1[59]0|xr\s*250|xr\s*300|tornado|xtz\s*\d+|klx\s*\d+|exc(?:-?f)?|xc-?w|wr\s*\d+|dr-?z|ttr\s*\d+|skua|triax|beta\s*rr|gasgas|sherco|crf\s*230|crf\s*250[fx]|crf\s*450[fx])\b/', $full ) ) {
			return 'enduro';
		}

		// 3. Motocross.
		if ( 1 === preg_match( '/\b(motocross|crf\s*\d{2,3}r|yz\s*\d+|kx\s*\d+|sx-?f|sx\s*\d+|rm-?z)\b/', $full ) ) {
			return 'cross';
		}

		// 4. Trail / Adventure.
		if (
			1 === preg_match( '/\b(trail|adventure|adv|africa\s*twin|transalp|tenere|trk|srt\s*\d+|versys|v-?strom|dl\s*\d+|himalayan|multistrada|tiger|pan\s*america|tuareg|desert\s*x|norden|x-?cape|granpasso|stelvio|nx\s*500|nc\s*750\s*x|cb\s*500\s*x|klr\s*\d+|dr\s*650|rally|800x|ds\s*\d+x?|\d{3}\s*ds|\d{3}\s*mt(?:-?x)?)\b/', $full )
			|| ( 'bmw' === $b && 1 === preg_match( '/\b[fgr]\s*\d{3,4}\s*gs\b/', $m ) )
		) {
			return 'trail';
		}

		// 5. Custom / Classic.
		if (
			in_array( $b, array( 'harley-davidson', 'indian' ), true )
			|| 1 === preg_match( '/\b(custom|cruiser|clasica|classic|vintage|sportster|dyna|softail|road\s*king|fat\s*boy|fat\s*bob|iron\s*883|vulcan|shadow|rebel|virago|v-?star|boulevard|intruder|v-?max|meteor|bullet|interceptor|continental\s*gt|shotgun|hunter\s*350|imperiale|bonneville|speed\s*twin|speed\s*400|thruxton|bobber|rocket\s*3|scrambler|leoncino|heritage|r\s*nine|r\s*18|w\s*800|z\s*900\s*rs|xsr|gb\s*350|h\'?ness|500\s*ac|300\s*ac|patagonian|diavel|v7|v9|v11|grr\s*450)\b/', $full )
			|| 1 === preg_match( '/\d{3}\s*cl-?c\b/', $full )
		) {
			return 'custom';
		}

		// 6. Touring.
		if ( 1 === preg_match( '/\b(touring|tourer|fjr\s*\d*|gold\s*wing|gl\s*1800|concours|gtr\s*1400|norge|breva|deauville|nt\s*1100|pan\s*european|st\s*1[13]00|tracer|tdm\s*\d+|diversion|trophy|sprint\s*[sg]t|vfr\s*\d*[a-z]*|f\s*800\s*gt|f\s*900\s*xr|s\s*1000\s*xr|k\s*1[1236]00[a-z]*|r\s*1[12][05]0\s*r[st]|1290\s*super\s*duke\s*gt|ninja\s*1000\s*sx|gsx-?s\s*1000\s*gt)\b/', $full ) ) {
			return 'touring';
		}

		// 7. Rim fallback.
		if ( $front_max >= 21 ) {
			return 'trail';
		}

		// 8. Default fallback.
		return self::DEFAULT_STYLE;
	}

	/**
	 * Maps any pa_uso slug (built-in or custom) to one of the 6 canonical icon keys without DB queries.
	 *
	 * @param string $usage_slug Usage term slug.
	 */
	public static function icon_for( string $usage_slug ): string {
		$s = self::sanitize( $usage_slug );
		if ( '' === $s ) {
			return self::DEFAULT_STYLE;
		}
		if ( 1 === preg_match( '/(?:scooter|maxiscooter|\bscoot\b|\bcub\b|\bmoped\b|\bvespa\b)/', $s ) ) {
			return 'scooter';
		}
		if ( 1 === preg_match( '/(?:cross|motocross|\benduro\b|off-?road|\bmx\b|\btrial\b|\bdirt\b)/', $s ) ) {
			return 'motocross';
		}
		if ( 1 === preg_match( '/(?:\btrail\b|adventure|\badv\b|doble-?proposito|\bmixta\b|\brally\b)/', $s ) ) {
			return 'trail';
		}
		if ( 1 === preg_match( '/(?:\bcustom\b|clasic[a-z]*|classic|cruiser|vintage|retro|cafe-?racer|\bcafe\b|scrambler|bobber|chopper)/', $s ) ) {
			return 'custom';
		}
		if ( 1 === preg_match( '/(?:touring|tourer|\bturismo\b|\bviaje\b|\bruta\b|gran-?turismo)/', $s ) ) {
			return 'touring';
		}
		return self::DEFAULT_STYLE;
	}

	/**
	 * Resolves the canonical storefront icon group from an explicit pa_uso style or brand/model/rim heuristics.
	 *
	 * @param string              $explicit_style Explicit pa_uso slug stored on the model.
	 * @param string              $brand          Motorcycle brand name.
	 * @param string              $model          Motorcycle model name.
	 * @param array<string,mixed> $front_axes     Front axle size map keyed by canonical size.
	 * @param array<string,mixed> $rear_axes      Rear axle size map keyed by canonical size.
	 */
	public static function resolve( string $explicit_style, string $brand, string $model, array $front_axes = array(), array $rear_axes = array() ): string {
		return self::icon_for( self::resolve_usage( $explicit_style, $brand, $model, $front_axes, $rear_axes ) );
	}

	/**
	 * Extracts integer rim diameters from an axle map, preferring OEM entries when present.
	 *
	 * @param array<string,mixed> $axes Axle size map keyed by canonical size string.
	 * @return list<int>
	 */
	private static function extract_rims( array $axes ): array {
		$oem_keys = array();
		$all_keys = array();
		foreach ( $axes as $size => $entry ) {
			$key        = (string) $size;
			$all_keys[] = $key;
			if ( is_array( $entry ) && TireSpecs::FIT_OEM === ( $entry['type'] ?? '' ) ) {
				$oem_keys[] = $key;
			}
		}

		$rims = array();
		foreach ( empty( $oem_keys ) ? $all_keys : $oem_keys as $size ) {
			if ( 1 === preg_match( '/(?:R|ZR|B|-)\s*(\d{1,2})\b/i', $size, $m ) ) {
				$rim = (int) $m[1];
				if ( $rim >= 8 && $rim <= 23 ) {
					$rims[] = $rim;
				}
			}
		}
		return $rims;
	}

	/**
	 * Strips accents/diacritics, lowercases and collapses whitespace.
	 *
	 * @param string $text Raw brand or model text.
	 */
	private static function normalize( string $text ): string {
		if ( function_exists( 'remove_accents' ) ) {
			$text = remove_accents( $text );
		}
		$text = strtr(
			$text,
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
				'ç' => 'c',
				'à' => 'a',
				'è' => 'e',
				'ì' => 'i',
				'ò' => 'o',
				'ù' => 'u',
				'Á' => 'A',
				'É' => 'E',
				'Í' => 'I',
				'Ó' => 'O',
				'Ú' => 'U',
				'Ü' => 'U',
				'Ñ' => 'N',
				'Ç' => 'C',
				'À' => 'A',
				'È' => 'E',
				'Ì' => 'I',
				'Ò' => 'O',
				'Ù' => 'U',
			)
		);
		$text = strtolower( $text );
		$text = (string) preg_replace( '/\s+/', ' ', $text );
		return trim( $text );
	}
}
