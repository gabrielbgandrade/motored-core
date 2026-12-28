<?php
/**
 * Allowlist shared by the storefront bridge and transaction transport.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

defined( 'ABSPATH' ) || exit;

/**
 * Normalizes event properties and queues eligible browser events for this request.
 */
final class Events {

	public const SCHEMA_VERSION = 1;
	private const LIMIT         = 32;

	private const MONETARY_FIELDS = array(
		'revenue',
		'order_value',
		'shipping_value',
		'discount_value',
		'tax_value',
	);

	private const PRODUCT = array(
		'variation_id'  => 'int',
		'sku'           => 'string',
		'product_name'  => 'string',
		'brand'         => 'string',
		'product_model' => 'string',
		'tire_size'     => 'string',
	);

	private const ORDER = array(
		'attribution'    => 'string',
		'currency'       => 'string',
		'order_value'    => 'number',
		'items_count'    => 'int',
		'total_quantity' => 'int',
		'payment_method' => 'string',
	);

	/**
	 * Request-local queue.
	 *
	 * @var list<array{name:string,data:array<string,string|int|float|bool>}>
	 */
	private static array $queue = array();

	/**
	 * Public analytics schema (internal to the analytics module).
	 *
	 * String properties describe public product/catalog data, controlled labels or opaque references only.
	 *
	 * @return array<string,array{group:string,transport:'browser'|'server'|'both',required:array<string,string>,optional:array<string,string>}>
	 */
	public static function catalog(): array {
		static $catalog = null;
		if ( null === $catalog ) {
			$line    = array(
				'product_id' => 'int',
				'quantity'   => 'int',
			);
			$ref     = array( 'transaction_ref' => 'string' );
			$results = array( 'results_count' => 'int' );
			$contact = array(
				'page_type'  => 'string',
				'source'     => 'string',
				'product_id' => 'int',
			);
			$change  = array(
				'changes' => 'int',
				'mode'    => 'string',
			);
			$quote   = array(
				'variation_id'       => 'int',
				'destination_region' => 'string',
			);
			$catalog = array(
				'view_item_list'               => self::event(
					'ecommerce',
					array( 'list_type' => 'string' ) + $results,
					array(
						'term_id'      => 'int',
						'page'         => 'int',
						'catalog_type' => 'string',
						'tire_size'    => 'string',
						'moto'         => 'string',
						'position'     => 'string',
						'brand'        => 'string',
						'facets'       => 'string',
					)
				),
				'view_item'                    => self::event(
					'ecommerce',
					array( 'product_id' => 'int' ),
					self::PRODUCT + array(
						'price'    => 'number',
						'currency' => 'string',
						'in_stock' => 'bool',
					)
				),
				'view_out_of_stock'            => self::event( 'ecommerce', array( 'product_id' => 'int' ), self::PRODUCT ),
				'select_variation'             => self::event(
					'ecommerce',
					array(
						'product_id'   => 'int',
						'variation_id' => 'int',
					),
					array( 'in_stock' => 'bool' )
				),
				'select_item'                  => self::event( 'ecommerce', array( 'product_id' => 'int' ) ),
				'view_cart'                    => self::event( 'ecommerce', array(), array( 'total_quantity' => 'int' ) ),
				'begin_checkout'               => self::event( 'ecommerce', array(), array( 'total_quantity' => 'int' ) ),
				'add_to_cart'                  => self::event( 'ecommerce', $line, self::PRODUCT ),
				'remove_from_cart'             => self::event( 'ecommerce', $line, self::PRODUCT ),
				'restore_cart_item'            => self::event( 'ecommerce', $line, self::PRODUCT ),
				'update_cart'                  => self::event( 'ecommerce', $line + array( 'previous_quantity' => 'int' ), self::PRODUCT ),
				'apply_coupon'                 => self::event( 'ecommerce' ),
				'remove_coupon'                => self::event( 'ecommerce' ),
				// search_intent: what the text asked for (moto, size, kit, brand, usage or text); usage: the riding
				// style read from it (dual = mixtas / doble propósito, knobby = con tacos); moto: the version slug the
				// text named; bike_suggestions: motorcycles offered on the search page for it.
				'search'                       => self::event(
					'search',
					$results,
					array(
						'tire_size'        => 'string',
						'search_term'      => 'string',
						'source'           => 'string',
						'search_intent'    => 'string',
						'usage'            => 'string',
						'moto'             => 'string',
						'bike_suggestions' => 'int',
						'tab'              => 'string',
					)
				),
				'search_no_results'            => self::event(
					'search',
					array(),
					array(
						'tire_size'        => 'string',
						'search_term'      => 'string',
						'source'           => 'string',
						'moto'             => 'string',
						'search_intent'    => 'string',
						'usage'            => 'string',
						'bike_suggestions' => 'int',
						'tab'              => 'string',
					)
				),
				// The finder closed with typed text and nothing chosen: what was looked for and not followed.
				'search_abandon'               => self::event(
					'search',
					array( 'source' => 'string' ),
					array(
						'search_term'   => 'string',
						'search_intent' => 'string',
						'usage'         => 'string',
						'tab'           => 'string',
						'results_count' => 'int',
					)
				),
				'size_search'                  => self::event(
					'search',
					array(),
					array(
						'width'     => 'string',
						'profile'   => 'string',
						'rim'       => 'string',
						'tire_size' => 'string',
						'source'    => 'string',
						'kind'      => 'string',
						'kit_sizes' => 'string',
					)
				),
				'finder_open'                  => self::event( 'search', array( 'tab' => 'string' ) ),
				'search_suggestion_select'     => self::event(
					'search',
					array( 'type' => 'string' ),
					array(
						'value'       => 'string',
						'source'      => 'string',
						'search_term' => 'string',
						'usage'       => 'string',
					)
				),
				'filter_apply'                 => self::event(
					'filters',
					array(
						'changes' => 'int',
						'mode'    => 'string',
					)
				),
				'filter_add'                   => self::event(
					'filters',
					$change,
					array(
						'facet' => 'string',
						'value' => 'string',
					)
				),
				'filter_remove'                => self::event(
					'filters',
					$change,
					array(
						'facet' => 'string',
						'value' => 'string',
					)
				),
				'filter_clear'                 => self::event( 'filters', $change ),
				'catalog_sort'                 => self::event( 'filters', array( 'sort' => 'string' ) ),
				'catalog_paginate'             => self::event( 'filters', array( 'page' => 'int' ) ),
				'result_count'                 => self::event(
					'filters',
					$results,
					array(
						'facets_count'    => 'int',
						'with_motorcycle' => 'bool',
						'moto'            => 'string',
						'catalog_type'    => 'string',
						'tire_size'       => 'string',
						'position'        => 'string',
						'brand'           => 'string',
						'facets'          => 'string',
						'page'            => 'int',
					)
				),
				'moto_select'                  => self::event(
					'modules',
					array(
						'moto'   => 'string',
						'source' => 'string',
					),
					array( 'position' => 'string' )
				),
				'garage_cta'                   => self::event( 'modules', array( 'moto' => 'string' ) ),
				'garage_add'                   => self::event( 'modules', array( 'moto' => 'string' ) ),
				'garage_open'                  => self::event( 'modules', array(), array( 'source' => 'string' ) ),
				'garage_switch'                => self::event(
					'modules',
					array(
						'moto'   => 'string',
						'source' => 'string',
					)
				),
				'garage_remove'                => self::event( 'modules', array( 'moto' => 'string' ) ),
				'compatibility_open'           => self::event( 'modules' ),
				'compatibility_search'         => self::event(
					'modules',
					array(
						'results_count' => 'int',
						'position'      => 'string',
					),
					array(
						'moto'         => 'string',
						'catalog_type' => 'string',
						'tire_size'    => 'string',
						'brand'        => 'string',
						'page'         => 'int',
					)
				),
				'compatibility_check'          => self::event(
					'modules',
					array(
						'product_id' => 'int',
						'moto'       => 'string',
						'fits'       => 'bool',
					)
				),
				'compatibility_product_select' => self::event( 'modules', array( 'product_id' => 'int' ) ),
				'bike_page_view'               => self::event(
					'modules',
					array(
						'page_id'   => 'int',
						'page_type' => 'string',
					),
					array( 'moto' => 'string' )
				),
				'bike_page_product_select'     => self::event( 'modules', array( 'product_id' => 'int' ) ),
				'stock_notification_request'   => self::event( 'modules', array( 'position' => 'string' ), array( 'moto' => 'string' ) ),
				'shipping_location_set'        => self::event(
					'modules',
					array( 'has_delivery' => 'bool' ),
					array(
						'destination_region' => 'string',
						'has_free_shipping'  => 'bool',
						'has_pickup'         => 'bool',
						'source'             => 'string',
					)
				),
				'shipping_location_clear'      => self::event( 'modules' ),
				'shipping_quote_request'       => self::event( 'modules', array( 'product_id' => 'int' ), $quote ),
				'shipping_quote_success'       => self::event(
					'modules',
					array( 'product_id' => 'int' ),
					$quote + array(
						'options_count'     => 'int',
						'has_free_shipping' => 'bool',
						'has_pickup'        => 'bool',
					)
				),
				'shipping_quote_error'         => self::event( 'modules', array( 'product_id' => 'int' ), $quote ),
				'shipping_quote_unavailable'   => self::event( 'modules', array( 'product_id' => 'int' ), $quote ),
				'shipping_method_select'       => self::event(
					'modules',
					array(
						'method_type' => 'string',
						'source'      => 'string',
						'pickup'      => 'bool',
					)
				),
				'payment_options_view'         => self::event( 'modules' ),
				// Google sign-in (browser, published on the page that receives the result). Only the method is sent.
				'login'                        => self::event( 'modules', array( 'method' => 'string' ) ),
				'sign_up'                      => self::event( 'modules', array( 'method' => 'string' ) ),
				'cart_link_open'               => self::event( 'modules' ),
				'cart_link_restore'            => self::event( 'modules', array( 'items_count' => 'int' ) ),
				// Stories / Reels (browser only). Story IDs are internal opaque references; captions,
				// author names and uploaded files are never sent.
				'story_open'                   => self::event(
					'modules',
					array(
						'source'        => 'string',
						'stories_count' => 'int',
					),
					array( 'story_id' => 'int' )
				),
				'story_view'                   => self::event(
					'modules',
					array( 'story_id' => 'int' ),
					array(
						'media_type'  => 'string',
						'author_type' => 'string',
						'position'    => 'int',
						'pinned'      => 'bool',
						'first_view'  => 'bool',
					)
				),
				'story_close'                  => self::event(
					'modules',
					array(
						'viewed_count' => 'int',
						'completed'    => 'bool',
					)
				),
				'story_cta_click'              => self::event(
					'modules',
					array(
						'story_id'  => 'int',
						'link_type' => 'string',
					),
					array( 'product_id' => 'int' )
				),
				'story_upload'                 => self::event(
					'modules',
					array(
						'media_type' => 'string',
						'success'    => 'bool',
					)
				),
				'whatsapp_click'               => self::event( 'contact', array(), $contact ),
				'phone_click'                  => self::event( 'contact', array(), $contact ),
				'order_created'                => self::event( 'ecommerce', $ref, self::ORDER, 'server' ),
				'order_cancelled'              => self::event( 'ecommerce', $ref, self::ORDER, 'server' ),
				'purchase'                     => self::event(
					'ecommerce',
					$ref,
					self::ORDER + array(
						'revenue'         => 'number',
						'shipping_value'  => 'number',
						'discount_value'  => 'number',
						'tax_value'       => 'number',
						'shipping_method' => 'string',
					),
					'both'
				),
				'purchase_item'                => self::event(
					'ecommerce',
					$ref + $line,
					self::PRODUCT + array(
						'unit_price'  => 'number',
						'item_value'  => 'number',
						'currency'    => 'string',
						'attribution' => 'string',
					),
					'server'
				),
				'refund'                       => self::event(
					'ecommerce',
					$ref,
					array(
						'refund_value' => 'number',
						'currency'     => 'string',
						'attribution'  => 'string',
						'refund_ref'   => 'string',
					),
					'server'
				),
			);
		}
		return $catalog;
	}

	/**
	 * Make one schema definition.
	 *
	 * @param string                    $group     Settings flag.
	 * @param array<string,string>      $required  Required properties.
	 * @param array<string,string>      $optional  Optional properties.
	 * @param 'browser'|'server'|'both' $transport Transport.
	 * @return array{group:string,transport:'browser'|'server'|'both',required:array<string,string>,optional:array<string,string>}
	 */
	private static function event( string $group, array $required = array(), array $optional = array(), string $transport = 'browser' ): array {
		return array(
			'group'     => $group,
			'transport' => $transport,
			'required'  => $required,
			'optional'  => $optional,
		);
	}

	/**
	 * Check the global and group settings, then the request context.
	 *
	 * @param string $group Settings flag.
	 */
	public static function allows( string $group ): bool {
		$settings = Settings::get();
		return 'yes' === ( $settings['enabled'] ?? 'no' )
			&& 'yes' === ( $settings['custom_events'] ?? 'no' )
			&& 'yes' === ( $settings[ $group ] ?? 'no' )
			&& Eligibility::allows();
	}

	/**
	 * Strip unlisted data, validate types and bound payloads.
	 *
	 * @param string              $name Event name.
	 * @param array<string,mixed> $data Candidate properties.
	 * @return array<string,string|int|float|bool>|null
	 */
	public static function normalize( string $name, array $data ): ?array {
		$schema = self::catalog()[ $name ] ?? null;
		if ( null === $schema ) {
			return null;
		}

		$clean = array();
		foreach ( $schema['required'] + $schema['optional'] as $key => $type ) {
			$value = self::value( $data[ $key ] ?? null, $type );
			if ( null !== $value ) {
				$clean[ $key ] = $value;
			} elseif ( isset( $schema['required'][ $key ] ) ) {
				return null;
			}
		}
		return $clean;
	}

	/**
	 * Return the browser-safe schema for an event, stripping order-level monetary fields for dual-transport events.
	 *
	 * @param string $name Event name.
	 * @return array{group:string,required:array<string,string>,optional:array<string,string>}|null
	 */
	public static function browser_schema( string $name ): ?array {
		$schema = self::catalog()[ $name ] ?? null;
		if ( null === $schema || ! in_array( $schema['transport'], array( 'browser', 'both' ), true ) ) {
			return null;
		}
		$required = $schema['required'];
		$optional = $schema['optional'];
		if ( 'both' === $schema['transport'] ) {
			$drop     = array_fill_keys( self::MONETARY_FIELDS, true );
			$required = array_diff_key( $required, $drop );
			$optional = array_diff_key( $optional, $drop );
		}
		return array(
			'group'    => $schema['group'],
			'required' => $required,
			'optional' => $optional,
		);
	}

	/**
	 * Publish an eligible browser event (never send HTTP here).
	 *
	 * @param string              $name Browser event name.
	 * @param array<string,mixed> $data Event properties.
	 */
	public static function publish( string $name, array $data ): void {
		$schema = self::browser_schema( $name );
		if ( null === $schema || count( self::$queue ) >= self::LIMIT || ! self::allows( $schema['group'] ) ) {
			return;
		}
		$raw = self::catalog()[ $name ] ?? null;
		if ( null !== $raw && 'both' === $raw['transport'] ) {
			$data = array_diff_key( $data, array_fill_keys( self::MONETARY_FIELDS, true ) );
		}
		$clean = self::normalize( $name, $data );
		if ( null !== $clean ) {
			self::$queue[] = array(
				'name' => $name,
				'data' => $clean,
			);
		}
	}

	/**
	 * Consume the queue once. Encode an empty properties map as an object at the bridge boundary.
	 *
	 * @return list<array{name:string,data:array<string,string|int|float|bool>}>
	 */
	public static function drain(): array {
		$queue       = self::$queue;
		self::$queue = array();
		return $queue;
	}

	/**
	 * Validate a scalar without coercing arbitrary text to IDs, counts or money.
	 *
	 * @param mixed  $value Candidate property.
	 * @param string $type  Expected type.
	 * @return string|int|float|bool|null
	 */
	private static function value( mixed $value, string $type ): string|int|float|bool|null {
		switch ( $type ) {
			case 'int':
				return is_int( $value ) && $value >= 0 && $value < 1e14 ? $value : null;
			case 'number':
				return ( is_int( $value ) || is_float( $value ) ) && is_finite( (float) $value ) && abs( $value ) < 1e14
					? ( is_int( $value ) ? $value : round( $value, 4 ) )
					: null;
			case 'bool':
				return is_bool( $value ) ? $value : null;
			case 'string':
				if ( ! is_string( $value ) || strlen( $value ) > 160 || preg_match( '~[\x00-\x1f\x7f<>@]|://~u', $value ) !== 0 ) {
					return null;
				}
				$value = trim( $value );
				return '' !== $value && ! preg_match( '/\A[\p{Z}\s]*[=+\-@]/u', $value ) ? $value : null;
		}
		return null;
	}
}
