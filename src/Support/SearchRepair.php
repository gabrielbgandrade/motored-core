<?php
/**
 * Repairs what shoppers type before the store search reads it: glued sizes, roman numerals and typos.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Pure helpers, shared by the shop search and mirrored by the tire finder script (`search-finder.js`):
 * - "1407017" / "909021" / "8010018" become "140/70-17" / "90/90-21" / "80/100-18", only when that size is sold;
 * - "rosso ii" / "iii" / "iv" become "rosso 2" / "3" / "4" (tire lines are written with digits; "i" and "v" stay,
 *   a lone "V" is a speed index);
 * - a word nothing explains is swapped for the closest catalog word ("pireli" -> "pirelli", "metzler" ->
 *   "metzeler"): one letter off from 5 letters, two from 8; never shorter words, digits or ties.
 */
final class SearchRepair {

	private const ROMANS = array(
		'ii'  => '2',
		'iii' => '3',
		'iv'  => '4',
	);

	/**
	 * Turns runs of 6 to 8 digits into a size the catalog sells ("1407017" -> "140/70-17").
	 *
	 * @param string            $text  Query.
	 * @param array<string,int> $known Canonical sizes sold ("140/70-17" => 1).
	 */
	public static function glued_sizes( string $text, array $known ): string {
		if ( empty( $known ) ) {
			return $text;
		}
		return (string) preg_replace_callback(
			'/(?<![\d\/.-])\d{6,8}(?![\d\/.-])/',
			static function ( array $m ) use ( $known ): string {
				$size = self::split_digits( $m[0], $known );
				return null !== $size ? $size : $m[0];
			},
			$text
		);
	}

	/**
	 * The one way to read a digit run as width / aspect ratio - rim that names a sold size, or null.
	 *
	 * @param string            $digits Digits only.
	 * @param array<string,int> $known  Canonical sizes sold.
	 */
	public static function split_digits( string $digits, array $known ): ?string {
		$len   = strlen( $digits );
		$found = array();
		foreach ( array( 2, 3 ) as $w ) {
			foreach ( array( 2, 3 ) as $p ) {
				$r = $len - $w - $p;
				if ( 2 !== $r ) {
					continue;
				}
				$size = (int) substr( $digits, 0, $w ) . '/' . (int) substr( $digits, $w, $p ) . '-' . substr( $digits, $w + $p );
				if ( '0' !== $digits[0] && '0' !== $digits[ $w ] && isset( $known[ $size ] ) ) {
					$found[ $size ] = true;
				}
			}
		}
		return 1 === count( $found ) ? (string) array_key_first( $found ) : null;
	}

	/**
	 * "rosso iv" -> "rosso 4" (whole words "ii", "iii", "iv" only).
	 *
	 * @param string $text Query.
	 */
	public static function romans( string $text ): string {
		return (string) preg_replace_callback(
			'/(?<![\p{L}\d])(iii|ii|iv)(?![\p{L}\d])/iu',
			static fn( array $m ): string => self::ROMANS[ strtolower( $m[1] ) ],
			$text
		);
	}

	/**
	 * Swaps each unknown word for the closest catalog word; returns the text unchanged when nothing applies.
	 *
	 * @param string            $text  Normalized query.
	 * @param array<string,int> $vocab Catalog word => how many products use it (normalized, letters only).
	 */
	public static function fix_typos( string $text, array $vocab ): string {
		$words = explode( ' ', $text );
		foreach ( $words as $i => $word ) {
			if ( isset( $vocab[ $word ] ) || ! preg_match( '/^[a-z]{5,}$/', $word ) ) {
				continue;
			}
			$max  = strlen( $word ) >= 8 ? 2 : 1;
			$best = array(); // Candidates at the smallest distance: word => uses.
			$dist = $max + 1;
			foreach ( $vocab as $cand => $count ) {
				$cand = (string) $cand;
				if ( abs( strlen( $cand ) - strlen( $word ) ) > $max ) {
					continue;
				}
				$d = self::distance( $word, $cand, $max );
				if ( $d < $dist ) {
					$dist = $d;
					$best = array( $cand => (int) $count );
				} elseif ( $d === $dist && $d <= $max ) {
					$best[ $cand ] = (int) $count;
				}
			}
			arsort( $best );
			$uses = array_values( $best );
			$tie  = count( $uses ) > 1 && $uses[0] === $uses[1];
			$best = (string) array_key_first( $best );
			if ( '' !== $best && $dist <= $max && ! $tie ) {
				$words[ $i ] = $best;
			}
		}
		return implode( ' ', $words );
	}

	/**
	 * Optimal string alignment distance (insert, delete, replace, swap two neighbors), capped at $max + 1.
	 *
	 * @param string $a   First word.
	 * @param string $b   Second word.
	 * @param int    $max Stop counting past this.
	 */
	public static function distance( string $a, string $b, int $max = 2 ): int {
		$la = strlen( $a );
		$lb = strlen( $b );
		if ( abs( $la - $lb ) > $max ) {
			return $max + 1;
		}
		$d = array();
		for ( $i = 0; $i <= $la; $i++ ) {
			$d[ $i ][0] = $i;
		}
		for ( $j = 0; $j <= $lb; $j++ ) {
			$d[0][ $j ] = $j;
		}
		for ( $i = 1; $i <= $la; $i++ ) {
			$row_min = PHP_INT_MAX;
			for ( $j = 1; $j <= $lb; $j++ ) {
				$cost          = $a[ $i - 1 ] === $b[ $j - 1 ] ? 0 : 1;
				$d[ $i ][ $j ] = min( $d[ $i - 1 ][ $j ] + 1, $d[ $i ][ $j - 1 ] + 1, $d[ $i - 1 ][ $j - 1 ] + $cost );
				if ( $i > 1 && $j > 1 && $a[ $i - 1 ] === $b[ $j - 2 ] && $a[ $i - 2 ] === $b[ $j - 1 ] ) {
					$d[ $i ][ $j ] = min( $d[ $i ][ $j ], $d[ $i - 2 ][ $j - 2 ] + 1 );
				}
				$row_min = min( $row_min, $d[ $i ][ $j ] );
			}
			if ( $row_min > $max ) {
				return $max + 1;
			}
		}
		return min( $d[ $la ][ $lb ], $max + 1 );
	}
}
