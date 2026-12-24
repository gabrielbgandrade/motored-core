<?php
/**
 * Newsletter Privacy.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/** Native personal data requests. */
final class Privacy {
	/** Expose one record per normalized address. */
	public static function register(): void {
		foreach ( array(
			'exporters' => 'export',
			'erasers'   => 'erase',
		) as $hook => $callback ) {
			add_filter(
				'wp_privacy_personal_data_' . $hook,
				static function ( $items ) use ( $callback ) {
					$items['motored-newsletter'] = array(
						( 'export' === $callback ? 'exporter_friendly_name' : 'eraser_friendly_name' ) => __( 'Newsletter', 'motored-core' ),
						'callback' => array( self::class, $callback ),
					);
					return $items;
				}
			);
		}
	}
	/** Export consent evidence, excluding secrets.
	 *
	 * @param string $email Requested address.
	 * @return array<string,mixed>
	 */
	public static function export( string $email ): array {
		$row  = SubscriberRepository::find( Service::normalize( $email ) );
		$data = array();
		if ( $row ) {
			$fields = array();
			foreach ( array( 'email', 'status', 'registered_at', 'confirmed_at', 'cancelled_at', 'source', 'consent_version', 'attempted_at', 'updated_at' ) as $field ) {
				$fields[] = array(
					'name'  => $field,
					'value' => $row[ $field ] ?? '',
				);
			}
			$data[] = array(
				'group_id'    => 'motored-newsletter',
				'group_label' => __( 'Newsletter', 'motored-core' ),
				'item_id'     => 'subscriber-' . $row['id'],
				'data'        => $fields,
			);
		}
		return array(
			'data' => $data,
			'done' => true,
		);
	}
	/** Erase all states, including withdrawn consent.
	 *
	 * @param string $email Requested address.
	 * @return array<string,mixed>
	 */
	public static function erase( string $email ): array {
		$row     = SubscriberRepository::find( Service::normalize( $email ) );
		$removed = $row && SubscriberRepository::delete( (int) $row['id'] );
		return array(
			'items_removed'  => $removed,
			'items_retained' => $row && ! $removed,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
