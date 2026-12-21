<?php
/**
 * AdminExperience configuration: defaults, switches and the settings fields.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_admin_experience` (autoload=false). Everything is off until the master switch is turned on
 * explicitly, so installing or updating the plugin never changes the admin by itself.
 */
final class Config {

	public const OPTION_KEY = 'admin_experience';

	/** Who may see and change the section (it changes the admin of every user, administrators included). */
	public const CAPABILITY = 'manage_options';

	/** Custom WooCommerce field type of the "Restore the original admin" row. */
	public const RESTORE_TYPE = 'motored_admin_experience_restore';

	/** Prefixes of the per-item keys: `hide_menu_<id>`, `hide_widget_<id>`, `hide_bar_<id>`. */
	public const MENU_PREFIX   = 'hide_menu_';
	public const WIDGET_PREFIX = 'hide_widget_';
	public const BAR_PREFIX    = 'hide_bar_';
	public const MODE_KEY      = 'menu_mode';

	public const MODE_ORIGINAL   = 'original';
	public const MODE_COMMERCIAL = 'commercial';
	public const MODE_CUSTOM     = 'custom';

	/**
	 * Defaults. Master switch off; once it is on, Posts and general Comments leave the menu (`hide_menu_*` of the
	 * WordPress / WooCommerce items of Navigation::items()); a theme or module item declared through the contract
	 * filter brings its own default (the store theme declares its Portfolio hidden). Dashboard and toolbar
	 * simplification have their own switches (off): the `hide_widget_*` (Dashboard::WIDGETS) and `hide_bar_*`
	 * (AdminBar::NODES) items are what each one hides when on.
	 *
	 * @var array<string,string>
	 */
	public const DEFAULTS = array(
		'enabled'                 => 'no',
		'customize_menu'          => 'yes',
		'menu_mode'               => self::MODE_ORIGINAL,
		'dashboard_period'        => 'last7',
		'show_summary'            => 'yes',
		'show_trend'              => 'yes',
		'show_bestsellers'        => 'yes',
		'show_statuses'           => 'yes',
		'show_inventory'          => 'yes',
		'show_recent'             => 'yes',
		'show_shortcuts'          => 'yes',
		'customize_admin_bar'     => 'no',
		'hide_menu_posts'         => 'yes',
		'hide_menu_comments'      => 'yes',
		'hide_menu_pages'         => 'no',
		'hide_menu_media'         => 'no',
		'hide_menu_woocommerce'   => 'no',
		'hide_menu_products'      => 'no',
		'hide_menu_marketing'     => 'no',
		'hide_menu_analytics'     => 'no',
		'hide_menu_appearance'    => 'no',
		'hide_menu_plugins'       => 'no',
		'hide_menu_users'         => 'no',
		'hide_menu_tools'         => 'no',
		'hide_menu_settings'      => 'no',
		'hide_widget_welcome'     => 'yes',
		'hide_widget_news'        => 'yes',
		'hide_widget_quick_draft' => 'yes',
		'hide_widget_at_a_glance' => 'yes',
		'hide_widget_activity'    => 'yes',
		'hide_bar_wp_logo'        => 'yes',
		'hide_bar_new_post'       => 'yes',
		'hide_bar_comments'       => 'yes',
	);

	/**
	 * Whether a yes/no key is on (unknown keys read as off).
	 *
	 * @param string $key Key.
	 */
	public static function on( string $key ): bool {
		return Options::is_enabled( self::OPTION_KEY, $key );
	}

	/**
	 * Whether the master switch is on.
	 */
	public static function enabled(): bool {
		return self::on( 'enabled' );
	}

	/**
	 * Validated navigation mode; pre-Phase-2 options and invalid values remain Original.
	 */
	public static function mode(): string {
		$value = Options::get( self::OPTION_KEY, self::MODE_KEY, self::MODE_ORIGINAL );
		return is_string( $value ) && in_array( $value, array( self::MODE_ORIGINAL, self::MODE_COMMERCIAL, self::MODE_CUSTOM ), true )
			? $value
			: self::MODE_ORIGINAL;
	}

	/**
	 * Whether one part applies: master switch AND its own.
	 *
	 * @param string $feature Feature switch key.
	 */
	public static function applies( string $feature ): bool {
		return self::enabled() && self::on( $feature );
	}

	/** Resolve the pre-selector checkbox only when no explicit type has been saved. */
	public static function dashboard_type(): string {
		$settings = Options::all( self::OPTION_KEY );
		if ( ! array_key_exists( 'dashboard_type', $settings ) ) {
			return self::on( 'simplify_dashboard' ) ? 'simplified' : 'original';
		}
		$type = $settings['dashboard_type'];
		return is_string( $type ) && in_array( $type, array( 'simplified', 'motored' ), true ) ? $type : 'original';
	}

	/**
	 * Settings of WooCommerce > Settings > Motored > Admin experience.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function settings(): array {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return array();
		}
		$fields = array(
			array(
				'title' => __( 'Admin experience', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Keeps the WordPress admin focused on running the store. Hiding is not deleting or blocking: content, products, orders, reviews and permissions stay as they are, and every screen still opens from its address for users allowed to use it.', 'motored-core' ),
				'id'    => 'motored_admin_experience_title',
			),
			self::checkbox( 'enabled', __( 'Enable the Motored admin experience', 'motored-core' ), __( 'Applies the options below to the admin of every user. Off, the admin looks exactly as WordPress and WooCommerce show it.', 'motored-core' ) ),
			self::checkbox( 'customize_menu', __( 'Customize the admin menu', 'motored-core' ), __( 'Removes the items ticked under "Side menu" from the left menu.', 'motored-core' ) ),
			array(
				'title'    => __( 'Admin menu organization', 'motored-core' ),
				'desc'     => __( 'Original keeps the native order. Commercial organizes known Motored, WordPress and WooCommerce items into commercial, storefront and system groups. Custom lets you choose each known item’s group, order and title. Unknown plugin menus remain in place.', 'motored-core' ),
				'id'       => 'motored_admin_experience[' . self::MODE_KEY . ']',
				'type'     => 'select',
				'options'  => array(
					self::MODE_ORIGINAL   => __( 'Original', 'motored-core' ),
					self::MODE_COMMERCIAL => __( 'Commercial', 'motored-core' ),
					self::MODE_CUSTOM     => __( 'Personalized', 'motored-core' ),
				),
				'default'  => self::MODE_ORIGINAL,
				'autoload' => false,
			),
			self::checkbox( 'customize_admin_bar', __( 'Customize the admin toolbar', 'motored-core' ), __( 'Removes the toolbar items ticked under "Toolbar", only inside the admin (the store keeps its own toolbar). Updates, your profile and Log out always stay.', 'motored-core' ) ),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_admin_experience_title',
			),
			array(
				'title' => __( 'Side menu', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Tick what to hide. Content types added by the theme or other plugins are listed with their own name; menus that are not listed here are never touched. If you hide WooCommerce, a link to this section appears under Dashboard so you can always come back.', 'motored-core' ),
				'id'    => 'motored_admin_experience_menu',
			),
		);

		$groups = array();
		$items  = Navigation::items();
		foreach ( $items as $id => $item ) {
			$groups[ $item['group'] ][ $id ] = array(
				'label'   => $item['label'],
				'default' => $item['default'],
			);
		}
		foreach ( Navigation::group_labels() as $group => $group_label ) {
			if ( empty( $groups[ $group ] ) ) {
				continue;
			}
			$fields = array_merge( $fields, self::checkbox_group( $group_label, self::MENU_PREFIX, $groups[ $group ] ) );
		}
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'motored_admin_experience_menu',
		);
		$fields   = array_merge( $fields, self::navigation_fields( $items ) );
		$fields[] = array(
			'title' => __( 'Dashboard', 'motored-core' ),
			'type'  => 'title',
			'id'    => 'motored_admin_experience_dashboard',
		);
		$fields[] = array(
			'title'    => __( 'Dashboard type', 'motored-core' ),
			'id'       => 'motored_admin_experience[dashboard_type]',
			'type'     => 'select',
			'options'  => array(
				'original'   => __( 'Original', 'motored-core' ),
				'simplified' => __( 'Simplified', 'motored-core' ),
				'motored'    => __( 'Motored', 'motored-core' ),
			),
			'desc'     => __( 'Simplified and Motored hide the selected WordPress boxes. Only Motored adds the commercial sections for authorized users.', 'motored-core' ),
			'default'  => self::dashboard_type(),
			'autoload' => false,
		);
		$fields[] = array(
			'title'    => __( 'Default period', 'motored-core' ),
			'id'       => 'motored_admin_experience[dashboard_period]',
			'type'     => 'select',
			'options'  => DashboardPeriod::presets(),
			'default'  => self::DEFAULTS['dashboard_period'],
			'autoload' => false,
		);
		$sections = array(
			'summary'     => __( 'Show commercial summary', 'motored-core' ),
			'trend'       => __( 'Show sales trend', 'motored-core' ),
			'bestsellers' => __( 'Show best-selling products', 'motored-core' ),
			'statuses'    => __( 'Show order status', 'motored-core' ),
			'inventory'   => __( 'Show inventory status', 'motored-core' ),
			'recent'      => __( 'Show recent orders', 'motored-core' ),
			'shortcuts'   => __( 'Show quick links', 'motored-core' ),
		);
		$fields   = array_merge( $fields, self::checkbox_group( __( 'Motored', 'motored-core' ), 'show_', self::with_defaults( 'show_', $sections ) ) );
		$fields   = array_merge( $fields, self::checkbox_group( __( 'Hide', 'motored-core' ), self::WIDGET_PREFIX, self::with_defaults( self::WIDGET_PREFIX, Dashboard::labels() ) ) );
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'motored_admin_experience_dashboard',
		);
		$fields[] = array(
			'title' => __( 'Toolbar', 'motored-core' ),
			'type'  => 'title',
			'id'    => 'motored_admin_experience_bar',
		);
		$fields   = array_merge( $fields, self::checkbox_group( __( 'Hide', 'motored-core' ), self::BAR_PREFIX, self::with_defaults( self::BAR_PREFIX, AdminBar::labels() ) ) );
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'motored_admin_experience_bar',
		);
		$fields[] = array(
			'title' => __( 'Restore', 'motored-core' ),
			'type'  => 'title',
			'id'    => 'motored_admin_experience_restore',
		);
		$fields[] = array(
			'type' => self::RESTORE_TYPE,
			'id'   => 'motored_admin_experience_restore_button',
		);
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'motored_admin_experience_restore',
		);
		return $fields;
	}

	/**
	 * Custom organization controls for catalog items. They affect menu presentation only.
	 *
	 * @param array<string,array{slug:string,parent:string,group:string,label:string,default:string,priority:int}> $items Items.
	 * @return array<int,array<string,mixed>>
	 */
	private static function navigation_fields( array $items ): array {
		$fields = array(
			array(
				'title' => __( 'Custom navigation', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'These controls apply only in Custom mode. Leave a title empty to keep the native title. Ordering never changes access permissions.', 'motored-core' ),
				'id'    => 'motored_admin_experience_custom_navigation',
			),
		);
		$groups = Navigation::group_labels();
		foreach ( $items as $id => $item ) {
			if ( '' !== $item['parent'] ) {
				continue;
			}
			$fields[] = array(
				'title'    => $item['label'],
				'desc'     => __( 'Group', 'motored-core' ),
				'id'       => 'motored_admin_experience[menu_group_' . $id . ']',
				'type'     => 'select',
				'options'  => $groups,
				'default'  => $item['group'],
				'autoload' => false,
			);
			$fields[] = array(
				'desc'              => __( 'Priority', 'motored-core' ),
				'id'                => 'motored_admin_experience[menu_order_' . $id . ']',
				'type'              => 'number',
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '9999',
					'step' => '1',
				),
				'default'           => $item['priority'],
				'autoload'          => false,
			);
			$fields[] = array(
				'desc'     => __( 'Custom title (optional)', 'motored-core' ),
				'id'       => 'motored_admin_experience[menu_title_' . $id . ']',
				'type'     => 'text',
				'default'  => '',
				'autoload' => false,
			);
		}
		$fields[] = array(
			'type' => AdminExperienceAdmin::RESTORE_NAVIGATION_TYPE,
			'id'   => 'motored_admin_experience_restore_navigation',
		);
		$fields[] = array(
			'type' => 'sectionend',
			'id'   => 'motored_admin_experience_custom_navigation',
		);
		return $fields;
	}


	/**
	 * One checkbox field.
	 *
	 * @param string $key   Option key.
	 * @param string $title Translated title.
	 * @param string $desc  Translated description.
	 * @return array<string,mixed>
	 */
	private static function checkbox( string $key, string $title, string $desc ): array {
		return array(
			'title'    => $title,
			'desc'     => $desc,
			'id'       => 'motored_admin_experience[' . $key . ']',
			'type'     => 'checkbox',
			'default'  => self::DEFAULTS[ $key ] ?? 'no',
			'autoload' => false,
		);
	}

	/**
	 * Labels paired with their defaults from DEFAULTS.
	 *
	 * @param string               $prefix Key prefix.
	 * @param array<string,string> $labels Item id => translated label.
	 * @return array<string,array{label:string,default:string}>
	 */
	private static function with_defaults( string $prefix, array $labels ): array {
		$items = array();
		foreach ( $labels as $id => $label ) {
			$items[ $id ] = array(
				'label'   => $label,
				'default' => self::DEFAULTS[ $prefix . $id ] ?? 'no',
			);
		}
		return $items;
	}

	/**
	 * A WooCommerce checkbox group (one title, one checkbox per item).
	 *
	 * @param string                                           $title  Translated group title.
	 * @param string                                           $prefix Key prefix.
	 * @param array<string,array{label:string,default:string}> $items  Item id => label and default.
	 * @return array<int,array<string,mixed>>
	 */
	private static function checkbox_group( string $title, string $prefix, array $items ): array {
		$fields = array();
		$last   = count( $items ) - 1;
		$index  = 0;
		foreach ( $items as $id => $item ) {
			$field = array(
				'desc'     => $item['label'],
				'id'       => 'motored_admin_experience[' . $prefix . $id . ']',
				'type'     => 'checkbox',
				'default'  => $item['default'],
				'autoload' => false,
			);
			if ( 0 === $index ) {
				$field['title'] = $title;
			}
			if ( $last > 0 ) {
				$field['checkboxgroup'] = 0 === $index ? 'start' : ( $last === $index ? 'end' : '' );
			}
			$fields[] = $field;
			++$index;
		}
		return $fields;
	}
}
