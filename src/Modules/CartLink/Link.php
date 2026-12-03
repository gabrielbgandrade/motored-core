<?php
/**
 * Shareable cart link: encoding, decoding and signature.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\CartLink;

defined( 'ABSPATH' ) || exit;

/**
 * `?carrito=21-1.298-2&cupon=verano&firma=…`: product or variation id and quantity per line, coupons, and a
 * signature (`wp_hash`, the site's salts) so only links made in the store fill a cart. No storage: the link is the
 * cart. Pure except `wp_hash()`.
 */
final class Link {

	public const PARAM     = 'carrito';
	public const COUPONS   = 'cupon';
	public const SIGNATURE = 'firma';
	public const MAX_LINES = 40;
	public const MAX_QTY   = 999;

	/**
	 * Query arguments for a cart.
	 *
	 * @param array<int,int> $items   Product or variation id => quantity.
	 * @param string[]       $coupons Coupon codes.
	 * @return array<string,string>
	 */
	public static function args( array $items, array $coupons ): array {
		$lines = array();
		foreach ( $items as $id => $qty ) {
			if ( $id > 0 && $qty > 0 ) {
				$lines[] = $id . '-' . min( self::MAX_QTY, $qty );
			}
		}
		$lines   = implode( '.', array_slice( $lines, 0, self::MAX_LINES ) );
		$coupons = implode( ',', self::clean_coupons( $coupons ) );
		$args    = array( self::PARAM => $lines );
		if ( '' !== $coupons ) {
			$args[ self::COUPONS ] = $coupons;
		}
		$args[ self::SIGNATURE ] = self::sign( $lines, $coupons );
		return $args;
	}

	/**
	 * Lines and coupons of a link, or null when it is malformed or not signed by this store.
	 *
	 * @param string $lines     `21-1.298-2`.
	 * @param string $coupons   `code1,code2` (may be empty).
	 * @param string $signature Signature.
	 * @return array{items:array<int,int>,coupons:list<string>}|null
	 */
	public static function parse( string $lines, string $coupons, string $signature ): ?array {
		if ( '' === $lines || ! hash_equals( self::sign( $lines, $coupons ), $signature ) ) {
			return null;
		}
		$items = array();
		foreach ( explode( '.', $lines ) as $line ) {
			if ( 1 !== preg_match( '/^(\d{1,10})-(\d{1,3})$/', $line, $m ) || (int) $m[1] <= 0 || (int) $m[2] <= 0 ) {
				return null;
			}
			$items[ (int) $m[1] ] = min( self::MAX_QTY, ( $items[ (int) $m[1] ] ?? 0 ) + (int) $m[2] );
		}
		if ( count( $items ) > self::MAX_LINES ) {
			return null;
		}
		return array(
			'items'   => $items,
			'coupons' => self::clean_coupons( '' === $coupons ? array() : explode( ',', $coupons ) ),
		);
	}

	/**
	 * Short signature of a link.
	 *
	 * @param string $lines   Lines.
	 * @param string $coupons Coupons.
	 */
	public static function sign( string $lines, string $coupons ): string {
		return substr( (string) wp_hash( 'motored_cart_link|' . $lines . '|' . $coupons ), 0, 16 );
	}

	/**
	 * Coupon codes as WooCommerce stores them (lowercase), without separators.
	 *
	 * @param array<int,string> $coupons Raw codes.
	 * @return list<string>
	 */
	private static function clean_coupons( array $coupons ): array {
		$out = array();
		foreach ( $coupons as $code ) {
			$code = strtolower( trim( str_replace( array( ',', '&', '=' ), '', (string) $code ) ) );
			if ( '' !== $code && strlen( $code ) <= 50 ) {
				$out[] = $code;
			}
		}
		return array_values( array_unique( $out ) );
	}
}
