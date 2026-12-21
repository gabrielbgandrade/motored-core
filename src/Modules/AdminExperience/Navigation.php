<?php
/**
 * AdminExperience side menu: shared catalog, ordering, titles and visibility.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Visibility only: items are taken out of the menu with remove_menu_page() / remove_submenu_page(). Post types,
 * taxonomies, capabilities, screens, REST routes and URLs are untouched, so every screen still opens from its
 * address for users allowed to use it (hiding is not authorization).
 *
 * Theme-agnostic: besides the WordPress and WooCommerce items below, every content type another package registers
 * with its own top-level menu is listed by itself (WordPress data only). A theme or a Motored module declares its
 * entry (label, default, optional priority) through the `motored_admin_experience_menu_items` filter
 * (docs/THEME-CONTRACT.md 2.9; compatible with existing 2.8 declarations).
 * Menu ordering uses native WordPress menu-order filters. Only catalogued slots move; unknown plugin entries retain
 * their slots and relative order. Capabilities and route registrations are never changed.
 */
final class Navigation {

	/** Priority on admin_menu: after WordPress, WooCommerce (incl. its React pages) and plugins added their items. */
	public const PRIORITY = 9999;

	/** Menu slugs that are never removed: the dashboard keeps the way back to these settings. */
	public const PROTECTED_SLUGS = array( 'index.php' );

	/** Item whose removal adds the fallback link under Dashboard (it hosts WooCommerce > Settings > Motored). */
	public const SETTINGS_HOST = 'woocommerce';

	/** Prefix of the ids of detected content types (`type_<post type>`). */
	public const TYPE_PREFIX = 'type_';

	/** Group keys, in display order. */
	public const GROUPS = array( 'commercial', 'storefront', 'motored', 'system' );

	/**
	 * Translated group labels, in display order.
	 *
	 * @return array<string,string>
	 */
	public static function group_labels(): array {
		return array(
			'commercial' => __( 'Commercial management', 'motored-core' ),
			'storefront' => __( 'Online store', 'motored-core' ),
			'motored'    => __( 'Motored', 'motored-core' ),
			'system'     => __( 'System', 'motored-core' ),
		);
	}

	/**
	 * Configurable menu items (id => slug, parent, group, label, default). Only call after init (labels are
	 * translated, content types registered). Core slugs were read from the local admin (WP 7.2, WC 11.3.2); see
	 * docs/VERIFY.md #156.
	 *
	 * @return array<string,array{slug:string,parent:string,group:string,label:string,default:string,priority:int}>
	 */
	public static function items(): array {
		$items = array_merge(
			array(
				'woocommerce' => self::item( 'woocommerce', 'woocommerce', 'commercial', __( 'WooCommerce (orders, customers, reports, settings)', 'motored-core' ) ),
				'products'    => self::item( 'products', 'edit.php?post_type=product', 'commercial', __( 'Products', 'motored-core' ) ),
				'marketing'   => self::item( 'marketing', 'woocommerce-marketing', 'commercial', __( 'Marketing', 'motored-core' ) ),
				'analytics'   => self::item( 'analytics', 'wc-admin&path=/analytics/overview', 'commercial', __( 'Analytics', 'motored-core' ) ),
				'pages'       => self::item( 'pages', 'edit.php?post_type=page', 'storefront', __( 'Pages', 'motored-core' ) ),
				'media'       => self::item( 'media', 'upload.php', 'storefront', __( 'Media', 'motored-core' ) ),
				'posts'       => self::item( 'posts', 'edit.php', 'storefront', __( 'Posts', 'motored-core' ) ),
				'comments'    => self::item( 'comments', 'edit-comments.php', 'storefront', __( 'General comments (product reviews stay under Products > Reviews)', 'motored-core' ) ),
				'appearance'  => self::item( 'appearance', 'themes.php', 'storefront', __( 'Appearance', 'motored-core' ) ),
				'plugins'     => self::item( 'plugins', 'plugins.php', 'system', __( 'Plugins', 'motored-core' ) ),
				'users'       => self::item( 'users', 'users.php', 'system', __( 'Users', 'motored-core' ) ),
				'tools'       => self::item( 'tools', 'tools.php', 'system', __( 'Tools', 'motored-core' ) ),
				'settings'    => self::item( 'settings', 'options-general.php', 'system', __( 'Settings (WordPress)', 'motored-core' ) ),
			),
			self::content_type_items()
		);

		/**
		 * Theme / module contract (docs/THEME-CONTRACT.md 2.9; backward-compatible with 2.8): add or relabel configurable menu items. Each item:
		 * `slug` (menu slug), optional `parent` (submenu of that slug), `group` (commercial, storefront, motored,
		 * system), `label` (translated), optional `default` ('yes' = hidden once the admin experience is on). An
		 * item with the slug of a detected content type replaces it. The setting key is `hide_menu_<id>`.
		 *
		 * @param array<string,array<string,string>> $items Items keyed by id.
		 */
		$filtered = apply_filters( 'motored_admin_experience_menu_items', $items );
		return self::sanitize_items( is_array( $filtered ) ? $filtered : $items );
	}

	/**
	 * Items the given settings hide (pure: no WordPress call). Without a stored value an item uses its default.
	 *
	 * @param array<string,array{slug:string,parent:string,group:string,label:string,default:string,priority:int}> $items    Items.
	 * @param array<string,mixed>                                                                                  $settings Module settings.
	 * @return array<string,array{slug:string,parent:string,group:string,label:string,default:string,priority:int}>
	 */
	public static function hidden( array $items, array $settings ): array {
		return array_filter(
			$items,
			static function ( array $item, $id ) use ( $settings ): bool {
				$value = $settings[ Config::MENU_PREFIX . $id ] ?? $item['default'];
				return ( 'yes' === $value || true === $value ) && ! in_array( $item['slug'], self::PROTECTED_SLUGS, true );
			},
			ARRAY_FILTER_USE_BOTH
		);
	}

	/**
	 * Hooked on admin_menu (PRIORITY). Removes the hidden items; WordPress then drops the duplicated separators.
	 */
	public static function apply(): void {
		if ( ! Config::enabled() ) {
			return;
		}
		$items    = self::items();
		$settings = Options::all( Config::OPTION_KEY );
		self::rename_items( $items, $settings );
		if ( 'yes' === ( $settings['customize_menu'] ?? 'yes' ) || true === ( $settings['customize_menu'] ?? false ) ) {
			$hidden = self::hidden( $items, $settings );
			foreach ( $hidden as $item ) {
				if ( '' !== $item['parent'] ) {
					remove_submenu_page( $item['parent'], $item['slug'] );
				} else {
					remove_menu_page( $item['slug'] );
				}
			}
			if ( isset( $hidden[ self::SETTINGS_HOST ] ) && ! AdminExperienceModule::locked() ) {
				// WooCommerce > Settings left the menu with it: keep a way back to this section.
				add_submenu_page(
					'index.php',
					__( 'Admin experience', 'motored-core' ),
					__( 'Admin experience', 'motored-core' ),
					Config::CAPABILITY,
					AdminExperienceAdmin::SETTINGS_PATH
				);
			}
		}
	}

	/**
	 * Native WordPress switch for its menu_order filter. The Original mode leaves core ordering untouched.
	 *
	 * @param mixed $enabled Incoming core/plugin value.
	 */
	public static function custom_order_enabled( $enabled ): bool {
		if ( ! Config::enabled() ) {
			return (bool) $enabled;
		}
		return (bool) $enabled || Config::MODE_ORIGINAL !== Config::mode();
	}

	/**
	 * Reorders known top-level menu items in their existing slots; unknown and separator entries are not re-created.
	 *
	 * @param array<int,string> $order Native menu slugs.
	 * @return array<int,string>
	 */
	public static function order( array $order ): array {
		if ( ! Config::enabled() || ! in_array( Config::mode(), array( Config::MODE_COMMERCIAL, Config::MODE_CUSTOM ), true ) ) {
			return $order;
		}
		$items     = self::items();
		$settings  = Config::MODE_CUSTOM === Config::mode() ? Options::all( Config::OPTION_KEY ) : array();
		$positions = array();
		foreach ( $order as $position => $slug ) {
			foreach ( $items as $id => $item ) {
				if ( '' === $item['parent'] && $slug === $item['slug'] ) {
					$positions[] = array(
						'position' => $position,
						'id'       => $id,
						'group'    => self::configured_group( $id, $item['group'], $settings ),
						'priority' => self::configured_priority( $id, $item['priority'], $settings ),
					);
					break;
				}
			}
		}
		$active_groups = array();
		foreach ( $positions as $entry ) {
			$active_groups[] = array_search( $entry['group'], self::GROUPS, true );
		}
		$active_groups = array_values( array_unique( $active_groups ) );
		sort( $active_groups );
		$boundaries  = array_slice( $active_groups, 1 );
		$separator_i = 0;
		foreach ( self::separator_positions( $order ) as $separator ) {
			if ( ! isset( $boundaries[ $separator_i ] ) ) {
				break;
			}
			$boundary_group = self::GROUPS[ $boundaries[ $separator_i ] ];
			$positions[]    = array(
				'position' => $separator['position'],
				'id'       => '',
				'slug'     => $separator['slug'],
				'group'    => $boundary_group,
				'priority' => -1,
			);
			++$separator_i;
		}
		$sortable_positions = array_column( $positions, 'position' );
		usort(
			$positions,
			static function ( array $left, array $right ): int {
				$group_order = array_flip( self::GROUPS );
				$group       = $group_order[ $left['group'] ] <=> $group_order[ $right['group'] ];
				if ( 0 !== $group ) {
					return $group;
				}
				$priority = $left['priority'] <=> $right['priority'];
				if ( 0 !== $priority ) {
					return $priority;
				}
				return $left['position'] <=> $right['position'];
			}
		);
		$sorted = array_map(
			static function ( array $entry ) use ( $items ): string {
				return '' === $entry['id'] ? ( $entry['slug'] ?? '' ) : $items[ $entry['id'] ]['slug'];
			},
			$positions
		);
		sort( $sortable_positions );
		foreach ( $sortable_positions as $index => $position ) {
			$order[ $position ] = $sorted[ $index ];
		}
		return $order;
	}

	/**
	 * Existing native separator slots only; no separator menu is created.
	 *
	 * @param array<int,string> $order Native menu slugs.
	 * @return list<array{position:int,slug:string}>
	 */
	private static function separator_positions( array $order ): array {
		global $menu;
		if ( ! is_array( $menu ) ) {
			return array();
		}
		$positions = array();
		foreach ( $menu as $entry ) {
			if ( ! isset( $entry[2], $entry[4] ) || ! is_string( $entry[2] ) || ! is_string( $entry[4] ) || ! str_contains( ' ' . $entry[4] . ' ', ' wp-menu-separator ' ) ) {
				continue;
			}
			$position = array_search( $entry[2], $order, true );
			if ( false !== $position ) {
				$positions[] = array(
					'position' => $position,
					'slug'     => $entry[2],
				);
			}
		}
		return $positions;
	}

	/**
	 * Rename native menu labels only for an explicit custom title; no URL, capability, or callback is touched.
	 *
	 * @param array<string,array{slug:string,parent:string,group:string,label:string,default:string,priority:int}> $items Items.
	 * @param array<string,mixed>                                                                                  $settings Settings.
	 */
	private static function rename_items( array $items, array $settings ): void {
		$mode = Config::mode();
		if ( ! in_array( $mode, array( Config::MODE_COMMERCIAL, Config::MODE_CUSTOM ), true ) ) {
			return;
		}
		$commercial_titles = Config::MODE_COMMERCIAL === $mode
			? array(
				'woocommerce' => __( 'Commercial management', 'motored-core' ),
				'analytics'   => __( 'Reports', 'motored-core' ),
			)
			: array();
		global $menu;
		if ( ! is_array( $menu ) ) {
			return;
		}
		foreach ( $items as $id => $item ) {
			if ( '' !== $item['parent'] ) {
				continue;
			}
			$title = Config::MODE_CUSTOM === $mode && isset( $settings[ 'menu_title_' . $id ] ) && is_string( $settings[ 'menu_title_' . $id ] )
				? trim( sanitize_text_field( $settings[ 'menu_title_' . $id ] ) )
				: '';
			$title = '' !== $title ? $title : ( $commercial_titles[ $id ] ?? '' );
			if ( '' === $title ) {
				continue;
			}
			if ( preg_match( '/^.{0,64}/us', $title, $matches ) ) {
				$title = $matches[0];
			}
			foreach ( $menu as &$entry ) {
				if ( isset( $entry[2] ) && $item['slug'] === $entry[2] ) {
					$entry[0] = $title;
					break;
				}
			}
			unset( $entry );
		}
	}

	/**
	 * Resolve and validate a configured group.
	 *
	 * @param string              $id       Item id.
	 * @param string              $fallback Catalog group.
	 * @param array<string,mixed> $settings Settings.
	 */
	private static function configured_group( string $id, string $fallback, array $settings ): string {
		$value = $settings[ 'menu_group_' . $id ] ?? $fallback;
		return is_string( $value ) && in_array( $value, self::GROUPS, true ) ? $value : $fallback;
	}

	/**
	 * Resolve and bound a configured order value.
	 *
	 * @param string              $id       Item id.
	 * @param int                 $fallback Catalog order.
	 * @param array<string,mixed> $settings Settings.
	 */
	private static function configured_priority( string $id, int $fallback, array $settings ): int {
		$value = $settings[ 'menu_order_' . $id ] ?? $fallback;
		return is_numeric( $value ) ? min( 9999, max( 0, (int) $value ) ) : $fallback;
	}

	/**
	 * Builds a top-level WordPress / WooCommerce item; its default comes from Config::DEFAULTS.
	 *
	 * @param string $id    Item id.
	 * @param string $slug  Menu slug.
	 * @param string $group Group key.
	 * @param string $label Translated label.
	 * @return array{slug:string,parent:string,group:string,label:string,default:string}
	 */
	private static function item( string $id, string $slug, string $group, string $label ): array {
		return array(
			'slug'    => $slug,
			'parent'  => '',
			'group'   => $group,
			'label'   => $label,
			'default' => Config::DEFAULTS[ Config::MENU_PREFIX . $id ] ?? 'no',
		);
	}

	/**
	 * Content types registered by the theme or other plugins with their own top-level menu (in-memory registry, no
	 * query). WooCommerce and Motored types are left out: products are a core item, the rest live in submenus.
	 * Visible by default; labels are the type's own menu name.
	 *
	 * @return array<string,array{slug:string,parent:string,group:string,label:string,default:string}>
	 */
	private static function content_type_items(): array {
		$items = array();
		$query = array(
			'show_ui'  => true,
			'_builtin' => false,
		);
		foreach ( get_post_types( $query, 'objects' ) as $name => $type ) {
			$name = (string) $name;
			if ( ! $type instanceof \WP_Post_Type || true !== $type->show_in_menu || 'product' === $name || str_starts_with( $name, 'motored_' ) || str_starts_with( $name, 'shop_' ) ) {
				continue;
			}
			$menu_name = isset( $type->labels->menu_name ) && is_string( $type->labels->menu_name ) ? $type->labels->menu_name : '';
			$id        = self::TYPE_PREFIX . (string) preg_replace( '/[^a-z0-9_]/', '_', strtolower( $name ) );

			$items[ $id ] = array(
				'slug'    => 'edit.php?post_type=' . $name,
				'parent'  => '',
				'group'   => 'storefront',
				'label'   => '' !== $menu_name ? $menu_name : ( '' !== $type->label ? $type->label : $name ),
				'default' => 'no',
			);
		}
		return $items;
	}

	/**
	 * Keeps well-formed items only (filter input is untrusted). A later item with the same slug and parent replaces
	 * an earlier one (a theme declaring its own content type).
	 *
	 * @param array<mixed> $items Raw items.
	 * @return array<string,array{slug:string,parent:string,group:string,label:string,default:string,priority:int}>
	 */
	private static function sanitize_items( array $items ): array {
		$clean = array();
		$seen  = array();
		foreach ( $items as $id => $item ) {
			if ( ! is_string( $id ) || 1 !== preg_match( '/^[a-z0-9_]+$/', $id ) || ! is_array( $item ) ) {
				continue;
			}
			$slug = isset( $item['slug'] ) && is_string( $item['slug'] ) ? trim( $item['slug'] ) : '';
			if ( '' === $slug ) {
				continue;
			}
			$parent   = isset( $item['parent'] ) && is_string( $item['parent'] ) ? trim( $item['parent'] ) : '';
			$priority = isset( $item['priority'] ) && is_numeric( $item['priority'] )
				? min( 9999, max( 0, (int) $item['priority'] ) )
				: count( $clean ) * 10;
			$key      = $parent . '|' . $slug;
			if ( isset( $seen[ $key ] ) ) {
				unset( $clean[ $seen[ $key ] ] );
			}
			$seen[ $key ] = $id;
			$clean[ $id ] = array(
				'slug'     => $slug,
				'parent'   => $parent,
				'group'    => isset( $item['group'] ) && in_array( $item['group'], self::GROUPS, true ) ? (string) $item['group'] : 'motored',
				'label'    => isset( $item['label'] ) && is_string( $item['label'] ) && '' !== $item['label'] ? $item['label'] : $id,
				'default'  => isset( $item['default'] ) && ( 'yes' === $item['default'] || true === $item['default'] ) ? 'yes' : 'no',
				'priority' => $priority,
			);
		}
		return $clean;
	}
}
