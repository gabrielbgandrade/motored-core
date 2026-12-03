<?php
/**
 * Admin side: the "Shipping" settings section and the Motored fields of the native shipping methods.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Shipping;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Admin\Ui;
use Motored\Core\Integration\WooCommerce\ShippingHooks;

defined( 'ABSPATH' ) || exit;

/**
 * Zones, postcodes, costs and methods are configured where WooCommerce keeps them (Settings > Shipping). This
 * class only adds five fields to each method's own settings modal and a read-only summary of every zone.
 */
final class ShippingAdmin {

	public const SECTION      = 'shipping';
	public const SUMMARY_TYPE = 'motored_shipping_summary';

	/**
	 * Registers admin hooks.
	 */
	public function register(): void {
		SectionRegistry::add( self::SECTION, static fn(): string => __( 'Shipping', 'motored-core' ), array( $this, 'settings' ), null, 40 );
		add_action( 'woocommerce_admin_field_' . self::SUMMARY_TYPE, array( $this, 'render_summary' ) );
		ShippingHooks::register_method_fields( array( $this, 'method_fields' ) );
	}

	/**
	 * Fields added to a native method instance (saved by WooCommerce with the method).
	 *
	 * @param array<string,mixed> $fields    Existing fields.
	 * @param string              $method_id Method id.
	 * @return array<string,mixed>
	 */
	public function method_fields( array $fields, string $method_id ): array {
		$fields[ Config::FIELD_ETA ]     = array(
			'title'       => __( 'Delivery time (Motored)', 'motored-core' ),
			'type'        => 'text',
			'placeholder' => 'local_pickup' === $method_id ? __( 'Ready today from 4 pm', 'motored-core' ) : __( 'Arrives tomorrow', 'motored-core' ),
			'description' => __( 'Shown on the product page, cart and checkout, and saved on the order.', 'motored-core' ),
			'desc_tip'    => true,
			'default'     => '',
		);
		$fields[ Config::FIELD_BENEFIT ] = array(
			'title'       => __( 'Benefit (Motored)', 'motored-core' ),
			'type'        => 'text',
			'placeholder' => __( 'Free fitting and balancing at our shop', 'motored-core' ),
			'description' => __( 'Optional. Highlighted to customers of this zone.', 'motored-core' ),
			'desc_tip'    => true,
			'default'     => '',
		);
		$fields[ Config::FIELD_DAYS ]    = array(
			'title'             => __( 'Delivery days (Motored)', 'motored-core' ),
			'type'              => 'number',
			'placeholder'       => 'local_pickup' === $method_id ? '0' : '1',
			'description'       => __( 'Optional. Business days until it arrives (pickup: until it is ready); 0 = the same day. When set, customers see "Arrives today", "Arrives tomorrow" or the weekday instead of the delivery time text.', 'motored-core' ),
			'desc_tip'          => true,
			'default'           => '',
			'custom_attributes' => array(
				'min'  => '0',
				'max'  => '30',
				'step' => '1',
			),
		);
		$fields[ Config::FIELD_CUTOFF ]  = array(
			'title'       => __( 'Cut-off time (Motored)', 'motored-core' ),
			'type'        => 'text',
			'placeholder' => '13:00',
			'description' => __( 'Optional, with "Delivery days". Orders after this time (store timezone) count from the next business day. Business days are Monday to Friday; holidays are not known.', 'motored-core' ),
			'desc_tip'    => true,
			'default'     => '',
		);
		if ( 'flat_rate' === $method_id ) {
			$fields[ Config::FIELD_FREE_FROM ] = array(
				'title'       => __( 'Free from (Motored)', 'motored-core' ),
				'type'        => 'price',
				'placeholder' => '150000',
				'description' => __( 'Optional. Order amount from which this method costs nothing. Empty = always charge the cost.', 'motored-core' ),
				'desc_tip'    => true,
				'default'     => '',
			);
		}
		return $fields;
	}

	/**
	 * Fields of WooCommerce > Settings > Motored > Shipping.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function settings(): array {
		return array(
			array(
				'title' => __( 'Shipping estimate', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Customers enter their postcode once (header, product page or "Use my current location") and see, for their area, each way to get the product: cost or "Free", arrival and benefits. Everything comes from the native shipping zones; each method gets "Delivery time", "Delivery days", "Cut-off time", "Benefit" and, for flat rate, "Free from" in its own settings.', 'motored-core' ),
				'id'    => 'motored_shipping_title',
			),
			array(
				'title'    => __( 'Enable', 'motored-core' ),
				'desc'     => __( 'Apply delivery times, benefits and "Free from" in cart and checkout.', 'motored-core' ),
				'id'       => 'motored_shipping[enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Product page box', 'motored-core' ),
				'desc'     => __( 'Show "Shipping and pickup" with the postcode field below Add to cart.', 'motored-core' ),
				'id'       => 'motored_shipping[product_widget]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['product_widget'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Free shipping tags', 'motored-core' ),
				'desc'     => __( 'Once the customer\'s postcode is known, product cards and the product price show "Free shipping" and the arrival day when the price reaches a free delivery of their zone.', 'motored-core' ),
				'id'       => 'motored_shipping[loop_tags]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['loop_tags'],
				'autoload' => false,
			),
			array(
				'title'    => __( '"Use my current location"', 'motored-core' ),
				'desc'     => __( 'The location dialog offers the browser location. The browser asks the customer first and sends the coordinates to OpenStreetMap (Nominatim) to read the postcode; nothing passes through this site.', 'motored-core' ),
				'id'       => 'motored_shipping[geolocate]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['geolocate'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Floating benefit', 'motored-core' ),
				'desc'     => __( 'When the customer\'s zone has a benefit (e.g. free fitting and balancing at the shop), show it in a floating notice until they close it.', 'motored-core' ),
				'id'       => 'motored_shipping[perk]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['perk'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Benefit link', 'motored-core' ),
				'desc_tip' => __( 'Page the notice links to, e.g. your store page with the map. Empty = no link.', 'motored-core' ),
				'id'       => 'motored_shipping[perk_url]',
				'type'     => 'single_select_page_with_search',
				'default'  => '',
				'class'    => 'wc-page-search',
				'args'     => array( 'exclude' => array() ),
				'autoload' => false,
			),
			array(
				'title'       => __( 'Benefit link text', 'motored-core' ),
				'id'          => 'motored_shipping[perk_label]',
				'type'        => 'text',
				'placeholder' => __( 'See how to get there', 'motored-core' ),
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'    => __( 'Hide paid shipping when one is free', 'motored-core' ),
				'desc'     => __( 'When a delivery is free, paid flat rates of the same zone are not offered. Pickup always stays.', 'motored-core' ),
				'id'       => 'motored_shipping[hide_paid]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['hide_paid'],
				'autoload' => false,
			),
			array(
				'title'    => __( '"I don\'t know my postcode" link', 'motored-core' ),
				'desc_tip' => __( 'Empty hides the link.', 'motored-core' ),
				'id'       => 'motored_shipping[help_url]',
				'type'     => 'url',
				'default'  => Config::DEFAULTS['help_url'],
				'autoload' => false,
			),
			array(
				'title' => __( 'Your zones', 'motored-core' ),
				'id'    => 'motored_shipping_summary',
				'type'  => self::SUMMARY_TYPE,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_shipping_title',
			),
		);
	}

	/**
	 * Read-only table: zone, where it applies, and what each method shows.
	 *
	 * @param mixed $field WooCommerce field.
	 */
	public function render_summary( $field ): void {
		$title = is_array( $field ) && isset( $field['title'] ) && is_string( $field['title'] ) ? $field['title'] : '';
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( $title ) . '</th><td class="forminp">';
		echo '<p class="description">';
		printf(
			/* translators: %s: link to WooCommerce > Settings > Shipping. */
			esc_html__( 'Zones are matched top to bottom; the first one that fits the postcode wins. Edit them in %s.', 'motored-core' ),
			'<a href="' . esc_url( admin_url( 'admin.php?page=wc-settings&tab=shipping' ) ) . '">' . esc_html__( 'WooCommerce > Settings > Shipping', 'motored-core' ) . '</a>'
		);
		echo '</p>';
		Ui::table_open( false, true );
		Ui::table_head(
			array(
				__( 'Zone', 'motored-core' )          => 'md',
				__( 'Applies to', 'motored-core' )    => 'lg',
				__( 'Method', 'motored-core' )        => 'md',
				__( 'Delivery time', 'motored-core' ) => 'md',
				__( 'Benefit', 'motored-core' )       => 'grow',
				__( 'Free from', 'motored-core' )     => 'sm',
			)
		);
		echo '<tbody>';
		foreach ( ShippingHooks::all_zones() as $zone ) {
			$name    = 0 === $zone['id'] ? __( 'Rest of the locations', 'motored-core' ) : $zone['name'];
			$where   = array() === $zone['locations'] ? '—' : implode( ', ', array_slice( $zone['locations'], 0, 12 ) ) . ( count( $zone['locations'] ) > 12 ? ' …' : '' );
			$methods = $zone['methods'];
			if ( array() === $methods ) {
				echo '<tr><td>' . esc_html( $name ) . '</td><td>' . esc_html( $where ) . '</td><td colspan="4">' . esc_html__( 'No methods: customers here see "We do not ship to this postcode yet".', 'motored-core' ) . '</td></tr>';
				continue;
			}
			foreach ( $methods as $i => $method ) {
				$settings = ShippingHooks::instance_settings( $method );
				$free     = 'flat_rate' === $method->id ? RateRules::free_from( $settings ) : ( 'free_shipping' === $method->id ? RateRules::money( $settings['min_amount'] ?? '' ) : 0.0 );
				$off      = 'yes' === $method->enabled ? '' : ' (' . __( 'disabled', 'motored-core' ) . ')';
				echo '<tr>'
					. '<td>' . ( 0 === $i ? esc_html( $name ) : '' ) . '</td>'
					. '<td>' . ( 0 === $i ? esc_html( $where ) : '' ) . '</td>'
					. '<td>' . esc_html( $method->get_title() . $off ) . '</td>'
					. '<td>' . esc_html( self::delivery( $settings ) ) . '</td>'
					. '<td>' . esc_html( RateRules::benefit( $settings ) ) . '</td>'
					. '<td>' . ( $free > 0 ? wp_kses_post( wc_price( $free ) ) : '' ) . '</td>'
					. '</tr>';
			}
		}
		echo '</tbody>';
		Ui::table_close();
		echo '</td></tr>';
	}

	/**
	 * Delivery column: days and cut-off when set, else the fixed text.
	 *
	 * @param array<string,mixed> $settings Instance settings.
	 */
	private static function delivery( array $settings ): string {
		$days = Arrival::days( $settings[ Config::FIELD_DAYS ] ?? '' );
		if ( $days < 0 ) {
			return RateRules::eta( $settings );
		}
		$cutoff = Arrival::cutoff( $settings[ Config::FIELD_CUTOFF ] ?? '' );
		/* translators: %d: business days. */
		$text = sprintf( _n( '%d business day', '%d business days', $days, 'motored-core' ), $days );
		if ( $cutoff >= 0 ) {
			/* translators: %s: time, e.g. "13:00". */
			$text .= ' · ' . sprintf( __( 'cut-off %s', 'motored-core' ), sprintf( '%02d:%02d', intdiv( $cutoff, 60 ), $cutoff % 60 ) );
		}
		return $text;
	}
}
