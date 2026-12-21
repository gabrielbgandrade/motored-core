<?php
namespace Motored\Core\Tests\Unit\Modules\AdminExperience;

require_once dirname( __DIR__, 2 ) . '/Fixtures/AdminExperienceDoubles.php';

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Motored\Core\Modules\AdminExperience\AdminBar;
use Motored\Core\Modules\AdminExperience\AdminExperienceAdmin;
use Motored\Core\Modules\AdminExperience\Config;
use Motored\Core\Modules\AdminExperience\Dashboard;
use Motored\Core\Modules\AdminExperience\Navigation;
use Motored\Core\Support\Options;
use Motored\Core\Tests\Unit\TestCase;

/**
 * Menu, dashboard and toolbar: what is hidden for each setting, and that nothing is touched while switched off.
 */
final class VisibilityTest extends TestCase {

	/** @var list<string> */
	private array $removed_menus = array();
	/** @var list<array{0:string,1:string}> */
	private array $removed_submenus = array();
	/** @var list<array<int,mixed>> */
	private array $added_submenus = array();
	/** @var list<array{0:string,1:string}> */
	private array $removed_boxes = array();

	protected function setUp(): void {
		parent::setUp();
		$this->fake_storage();
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		Functions\when( '__' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'is_admin' )->justReturn( true );
		// Registry like the store: a theme portfolio and UX blocks with their own menu, WooCommerce and Motored types
		// that live in submenus (or are the core Products item).
		Functions\when( 'get_post_types' )->justReturn(
			array(
				'featured_item'     => new \WP_Post_Type( 'featured_item', 'Portfolio' ),
				'blocks'            => new \WP_Post_Type( 'blocks', 'UX Blocks' ),
				'product'           => new \WP_Post_Type( 'product', 'Products' ),
				'shop_order'        => new \WP_Post_Type( 'shop_order', 'Orders', 'woocommerce' ),
				'shop_coupon'       => new \WP_Post_Type( 'shop_coupon', 'Coupons', true ),
				'motored_bike'      => new \WP_Post_Type( 'motored_bike', 'Bike pages', 'edit.php?post_type=product' ),
				'motored_story'     => new \WP_Post_Type( 'motored_story', 'Stories', true ),
				'hidden_ui'         => new \WP_Post_Type( 'hidden_ui', 'Submenu type', false ),
				'Some-Plugin.Event' => new \WP_Post_Type( 'Some-Plugin.Event', '' ),
			)
		);
		Functions\when( 'remove_menu_page' )->alias(
			function ( $slug ) {
				$this->removed_menus[] = $slug;
				return array();
			}
		);
		Functions\when( 'remove_submenu_page' )->alias(
			function ( $parent, $slug ) {
				$this->removed_submenus[] = array( $parent, $slug );
				return array();
			}
		);
		Functions\when( 'add_submenu_page' )->alias(
			function ( ...$args ) {
				$this->added_submenus[] = $args;
				return 'hook';
			}
		);
		Functions\when( 'remove_meta_box' )->alias(
			function ( $id, $screen, $context ) {
				$this->removed_boxes[] = array( $id, $context );
			}
		);
	}

	/**
	 * @param array<string,string> $values Stored values.
	 */
	private function store( array $values ): void {
		$this->options['motored_admin_experience'] = $values;
		Options::forget( Config::OPTION_KEY );
	}

	/**
	 * What the store theme declares through the contract filter (themes/…/inc/post-types/post-type-ux-portfolio.php).
	 */
	private function theme_declares_portfolio(): void {
		Filters\expectApplied( 'motored_admin_experience_menu_items' )->andReturnUsing(
			static function ( array $items ): array {
				$items['portfolio'] = array( 'slug' => 'edit.php?post_type=featured_item', 'group' => 'storefront', 'label' => 'Portfolio', 'default' => 'yes' );
				return $items;
			}
		);
	}

	public function test_catalog_uses_the_real_menu_slugs(): void {
		$slugs = array_map( static fn( array $item ): string => $item['slug'], Navigation::items() );
		$this->assertSame( 'edit.php', $slugs['posts'] );
		$this->assertSame( 'edit-comments.php', $slugs['comments'] );
		$this->assertSame( 'edit.php?post_type=product', $slugs['products'] );
		$this->assertSame( 'woocommerce', $slugs['woocommerce'] );
		$this->assertSame( 'wc-admin&path=/analytics/overview', $slugs['analytics'] );
		$this->assertSame( 'woocommerce-marketing', $slugs['marketing'] );
		$this->assertNotContains( 'index.php', $slugs, 'the dashboard is never configurable' );
		foreach ( Navigation::items() as $id => $item ) {
			if ( ! str_starts_with( $id, Navigation::TYPE_PREFIX ) ) {
				$this->assertSame( Config::DEFAULTS[ Config::MENU_PREFIX . $id ], $item['default'], $id . ' default comes from DEFAULTS' );
			}
		}
	}

	public function test_content_types_of_other_packages_are_detected_visible_by_default(): void {
		$items = Navigation::items();
		$types = array_filter( $items, static fn( $id ): bool => str_starts_with( $id, Navigation::TYPE_PREFIX ), ARRAY_FILTER_USE_KEY );
		$this->assertSame( array( 'type_featured_item', 'type_blocks', 'type_some_plugin_event' ), array_keys( $types ) );
		$this->assertSame( 'edit.php?post_type=featured_item', $types['type_featured_item']['slug'] );
		$this->assertSame( 'Portfolio', $types['type_featured_item']['label'], 'the type\'s own menu name' );
		$this->assertSame( 'storefront', $types['type_blocks']['group'] );
		$this->assertSame( 'edit.php?post_type=Some-Plugin.Event', $types['type_some_plugin_event']['slug'] );
		$this->assertSame( 'Some-Plugin.Event', $types['type_some_plugin_event']['label'], 'no label: the type name' );
		foreach ( $types as $type ) {
			$this->assertSame( 'no', $type['default'] );
		}

		$this->store( array( 'enabled' => 'yes' ) );
		Navigation::apply();
		$this->assertSame( array( 'edit.php', 'edit-comments.php' ), $this->removed_menus, 'without a declaration the portfolio stays' );
	}

	public function test_theme_declaration_replaces_the_detected_entry_and_hides_the_portfolio_by_default(): void {
		$this->theme_declares_portfolio();
		$items = Navigation::items();
		$this->assertArrayNotHasKey( 'type_featured_item', $items );
		$this->assertSame( 'yes', $items['portfolio']['default'] );
		$this->assertArrayHasKey( 'type_blocks', $items, 'UX blocks stay listed (visible)' );

		$this->store( array( 'enabled' => 'yes' ) );
		Navigation::apply();
		$this->assertSame( array( 'edit.php', 'edit-comments.php', 'edit.php?post_type=featured_item' ), $this->removed_menus );

		$this->removed_menus = array();
		$this->store( array( 'enabled' => 'yes', 'hide_menu_portfolio' => 'no' ) );
		Navigation::apply();
		$this->assertNotContains( 'edit.php?post_type=featured_item', $this->removed_menus, 'a stored choice wins over the default' );
	}

	public function test_switched_off_the_menu_is_untouched(): void {
		Navigation::apply();
		$this->store( array( 'enabled' => 'no', 'hide_menu_plugins' => 'yes' ) );
		Navigation::apply();
		$this->store( array( 'enabled' => 'yes', 'customize_menu' => 'no' ) );
		Navigation::apply();
		$this->assertSame( array(), $this->removed_menus );
		$this->assertSame( array(), $this->added_submenus );
	}

	public function test_enabling_with_defaults_hides_posts_general_comments_and_portfolio_only(): void {
		$this->theme_declares_portfolio();
		$this->store( array( 'enabled' => 'yes' ) );
		Navigation::apply();
		$this->assertSame( array( 'edit.php', 'edit-comments.php', 'edit.php?post_type=featured_item' ), $this->removed_menus );
		$this->assertNotContains( 'edit.php?post_type=product', $this->removed_menus, 'products and their Reviews screen stay' );
		$this->assertSame( array(), $this->removed_submenus, 'no WooCommerce submenu is moved or removed' );
		$this->assertSame( array(), $this->added_submenus );
	}

	public function test_each_item_follows_its_own_setting(): void {
		$this->store(
			array(
				'enabled'              => 'yes',
				'hide_menu_posts'      => 'no',
				'hide_menu_comments'   => 'no',
				'hide_menu_tools'      => 'yes',
				'hide_menu_type_blocks' => 'yes',
			)
		);
		Navigation::apply();
		$this->assertSame( array( 'tools.php', 'edit.php?post_type=blocks' ), $this->removed_menus );
	}

	public function test_hiding_woocommerce_keeps_a_way_back_to_the_settings(): void {
		$this->store( array( 'enabled' => 'yes', 'hide_menu_woocommerce' => 'yes' ) );
		Navigation::apply();
		$this->assertContains( 'woocommerce', $this->removed_menus );
		$this->assertCount( 1, $this->added_submenus );
		$this->assertSame( 'index.php', $this->added_submenus[0][0] );
		$this->assertSame( 'manage_options', $this->added_submenus[0][3], 'no permission is granted by the link' );
		$this->assertSame( AdminExperienceAdmin::SETTINGS_PATH, $this->added_submenus[0][4] );
	}

	public function test_modules_can_add_items_and_malformed_or_protected_ones_are_ignored(): void {
		Filters\expectApplied( 'motored_admin_experience_menu_items' )->andReturnUsing(
			static function ( array $items ): array {
				$items['coupons']   = array( 'slug' => 'edit.php?post_type=shop_coupon', 'parent' => 'woocommerce-marketing', 'group' => 'commercial', 'label' => 'Coupons' );
				$items['home']      = array( 'slug' => 'index.php', 'group' => 'system', 'label' => 'Home' );
				$items['Bad-Id']    = array( 'slug' => 'x.php' );
				$items['no_slug']   = array( 'label' => 'Nothing' );
				$items['odd_group'] = array( 'slug' => 'odd.php', 'group' => 'nope' );
				return $items;
			}
		);
		$this->store( array( 'enabled' => 'yes', 'hide_menu_posts' => 'no', 'hide_menu_comments' => 'no', 'hide_menu_coupons' => 'yes', 'hide_menu_home' => 'yes' ) );
		Navigation::apply();
		$this->assertSame( array( array( 'woocommerce-marketing', 'edit.php?post_type=shop_coupon' ) ), $this->removed_submenus );
		$this->assertSame( array(), $this->removed_menus, 'index.php is protected' );
	}

	public function test_sanitized_items_fall_back_to_safe_values(): void {
		Filters\expectApplied( 'motored_admin_experience_menu_items' )->andReturn(
			array(
				'odd_group' => array( 'slug' => ' odd.php ', 'group' => 'nope', 'default' => 'maybe' ),
				'Bad-Id'    => array( 'slug' => 'x.php' ),
				'flagged'   => array( 'slug' => 'flag.php', 'default' => true ),
			)
		);
		$items = Navigation::items();
		$this->assertSame( array( 'odd_group', 'flagged' ), array_keys( $items ) );
		$this->assertSame( 'odd.php', $items['odd_group']['slug'] );
		$this->assertSame( 'motored', $items['odd_group']['group'] );
		$this->assertSame( 'odd_group', $items['odd_group']['label'] );
		$this->assertSame( 'no', $items['odd_group']['default'] );
		$this->assertSame( 'yes', $items['flagged']['default'] );
	}

	public function test_filter_items_accept_optional_bounded_default_priorities(): void {
		Filters\expectApplied( 'motored_admin_experience_menu_items' )->andReturnUsing(
			static function ( array $items ): array {
				$items['module_default'] = array( 'slug' => 'module.php', 'group' => 'motored', 'label' => 'Module', 'priority' => 42 );
				$items['module_high']   = array( 'slug' => 'module-high.php', 'priority' => 99999 );
				$items['module_bad']    = array( 'slug' => 'module-bad.php', 'priority' => 'invalid' );
				return $items;
			}
		);
		$items = Navigation::items();
		$this->assertSame( 42, $items['module_default']['priority'] );
		$this->assertSame( 9999, $items['module_high']['priority'] );
		$this->assertIsInt( $items['module_bad']['priority'] );
		$this->assertGreaterThanOrEqual( 0, $items['module_bad']['priority'] );
	}

	public function test_original_mode_preserves_native_order_and_legacy_options_default_to_original(): void {
		$this->store( array( 'enabled' => 'yes' ) );
		$order = array( 'edit.php', 'woocommerce', 'plugin-menu', 'index.php' );
		$this->assertSame( Config::MODE_ORIGINAL, Config::mode() );
		$this->assertTrue( Navigation::custom_order_enabled( true ) );
		$this->assertFalse( Navigation::custom_order_enabled( false ) );
		$this->assertSame( $order, Navigation::order( $order ) );
	}

	public function test_master_switch_off_keeps_commercial_order_hook_inert(): void {
		$this->store( array( 'enabled' => 'no', Config::MODE_KEY => Config::MODE_COMMERCIAL ) );
		$order = array( 'edit.php', 'woocommerce', 'plugin-menu' );
		$this->assertFalse( Navigation::custom_order_enabled( false ) );
		$this->assertSame( $order, Navigation::order( $order ) );
	}

	public function test_commercial_mode_reorders_known_slots_and_preserves_unknown_menus(): void {
		$this->store( array( 'enabled' => 'yes', Config::MODE_KEY => Config::MODE_COMMERCIAL, 'menu_group_woocommerce' => 'system', 'menu_title_woocommerce' => 'Custom' ) );
		$GLOBALS['menu'] = array( array( 'WooCommerce', 'manage_woocommerce', 'woocommerce' ) );
		Navigation::apply();
		$this->assertSame( 'Commercial management', $GLOBALS['menu'][0][0] );
		unset( $GLOBALS['menu'] );
		$order = array( 'edit-comments.php', 'plugin-a', 'woocommerce', 'edit.php', 'plugin-b', 'plugins.php', 'index.php' );
		$this->assertTrue( Navigation::custom_order_enabled( false ) );
		$this->assertSame(
			array( 'woocommerce', 'plugin-a', 'edit.php', 'edit-comments.php', 'plugin-b', 'plugins.php', 'index.php' ),
			Navigation::order( $order )
		);
	}

	public function test_custom_mode_uses_validated_group_and_priority_and_invalid_mode_falls_back(): void {
		$this->store(
			array(
				'enabled'                 => 'yes',
				Config::MODE_KEY          => Config::MODE_CUSTOM,
				'menu_group_posts'        => 'commercial',
				'menu_order_posts'        => '1',
				'menu_group_woocommerce'  => 'not-a-group',
				'menu_order_woocommerce'  => '999999',
			)
		);
		$this->assertSame( array( 'edit.php', 'woocommerce' ), Navigation::order( array( 'woocommerce', 'edit.php' ) ) );
		$this->store( array( 'enabled' => 'yes', Config::MODE_KEY => 'invalid' ) );
		$this->assertSame( Config::MODE_ORIGINAL, Config::mode() );
	}

	public function test_duplicate_priorities_are_stable_and_missing_plugin_items_are_ignored(): void {
		$this->store(
			array(
				'enabled'                => 'yes',
				Config::MODE_KEY         => Config::MODE_CUSTOM,
				'menu_group_posts'       => 'commercial',
				'menu_group_woocommerce' => 'commercial',
				'menu_order_posts'       => '15',
				'menu_order_woocommerce' => '15',
			)
		);
		$order = array( 'edit.php', 'missing-plugin-menu', 'woocommerce', 'another-missing-menu' );
		$this->assertSame( $order, Navigation::order( $order ), 'equal priorities keep the native known-item order and stale plugin slugs do not fail' );
	}

	public function test_existing_native_separators_are_repositioned_at_group_boundaries(): void {
		$this->store( array( 'enabled' => 'yes', Config::MODE_KEY => Config::MODE_COMMERCIAL ) );
		$GLOBALS['menu'] = array(
			array( '', 'read', 'separator1', '', 'wp-menu-separator' ),
			array( '', 'read', 'separator2', '', 'wp-menu-separator' ),
		);
		$order = array( 'edit.php?post_type=page', 'separator1', 'woocommerce', 'separator2', 'plugins.php' );
		$this->assertSame(
			array( 'woocommerce', 'separator1', 'edit.php?post_type=page', 'separator2', 'plugins.php' ),
			Navigation::order( $order )
		);
		unset( $GLOBALS['menu'] );
	}

	public function test_custom_title_changes_only_the_native_label(): void {
		Functions\when( 'sanitize_text_field' )->justReturn( 'Catalog' );
		$this->store(
			array(
				'enabled'        => 'yes',
				Config::MODE_KEY => Config::MODE_CUSTOM,
				'menu_title_products' => '<b>Catalog</b>',
			)
		);
		$GLOBALS['menu'] = array(
			array( 'Products', 'edit_products', 'edit.php?post_type=product', 'Products', 'menu-icon-product' ),
		);
		Navigation::apply();
		$this->assertSame( 'Catalog', $GLOBALS['menu'][0][0] );
		$this->assertSame( 'edit_products', $GLOBALS['menu'][0][1] );
		$this->assertSame( 'edit.php?post_type=product', $GLOBALS['menu'][0][2] );
		unset( $GLOBALS['menu'] );
	}

	public function test_dashboard_is_untouched_unless_both_switches_are_on(): void {
		add_action( 'welcome_panel', 'wp_welcome_panel' );
		Dashboard::apply();
		$this->store( array( 'enabled' => 'no', 'simplify_dashboard' => 'yes' ) );
		Dashboard::apply();
		$this->store( array( 'enabled' => 'yes' ) );
		Dashboard::apply();
		$this->assertSame( array(), $this->removed_boxes );
		$this->assertNotFalse( has_action( 'welcome_panel', 'wp_welcome_panel' ) );
	}

	public function test_simplified_dashboard_removes_core_boxes_only(): void {
		add_action( 'welcome_panel', 'wp_welcome_panel' );
		$this->store( array( 'enabled' => 'yes', 'simplify_dashboard' => 'yes', 'hide_widget_activity' => 'no' ) );
		Dashboard::apply();
		$ids = array_values( array_unique( array_column( $this->removed_boxes, 0 ) ) );
		$this->assertSame( array( 'dashboard_primary', 'dashboard_quick_press', 'dashboard_right_now' ), $ids );
		$this->assertSame( array( 'normal', 'side' ), array_values( array_unique( array_column( $this->removed_boxes, 1 ) ) ) );
		$this->assertFalse( has_action( 'welcome_panel', 'wp_welcome_panel' ) );
		foreach ( array( 'woocommerce_dashboard_status', 'woocommerce_dashboard_recent_reviews', 'dashboard_site_health' ) as $kept ) {
			$this->assertNotContains( $kept, $ids );
		}
	}

	private function bar(): \WP_Admin_Bar {
		$bar = new \WP_Admin_Bar();
		foreach (
			array(
				'wp-logo'     => array( false, 'about.php' ),
				'about'       => array( 'wp-logo', 'about.php' ),
				'site-name'   => array( false, '/' ),
				'view-store'  => array( 'site-name', '/tienda/' ),
				'updates'     => array( false, 'update-core.php' ),
				'comments'    => array( false, 'edit-comments.php' ),
				'new-content' => array( false, 'post-new.php' ),
				'new-post'    => array( 'new-content', 'post-new.php' ),
				'new-media'   => array( 'new-content', 'media-new.php' ),
				'new-product' => array( 'new-content', 'post-new.php?post_type=product' ),
				'my-account'  => array( 'top-secondary', 'profile.php' ),
				'logout'      => array( 'user-actions', 'wp-login.php?action=logout' ),
			) as $id => $node
		) {
			$bar->add_node( array( 'id' => $id, 'parent' => $node[0], 'href' => $node[1] ) );
		}
		return $bar;
	}

	public function test_toolbar_is_untouched_when_off_or_outside_the_admin(): void {
		$bar = $this->bar();
		AdminBar::apply( $bar );
		$this->store( array( 'enabled' => 'yes', 'customize_admin_bar' => 'yes' ) );
		Functions\when( 'is_admin' )->justReturn( false );
		AdminBar::apply( $bar );
		$this->assertCount( 12, $bar->nodes );
	}

	public function test_customized_toolbar_drops_wordpress_shortcuts_and_keeps_the_essentials(): void {
		$bar = $this->bar();
		$this->store( array( 'enabled' => 'yes', 'customize_admin_bar' => 'yes' ) );
		AdminBar::apply( $bar );
		foreach ( array( 'wp-logo', 'comments', 'new-post' ) as $gone ) {
			$this->assertArrayNotHasKey( $gone, $bar->nodes, $gone );
		}
		foreach ( array( 'site-name', 'view-store', 'updates', 'new-content', 'new-media', 'new-product', 'my-account', 'logout' ) as $kept ) {
			$this->assertArrayHasKey( $kept, $bar->nodes, $kept );
		}
		$this->assertSame( 'post-new.php?post_type=product', $bar->nodes['new-content']->href, '"+ New" opens a new product' );
	}

	public function test_new_menu_without_entries_is_dropped(): void {
		$bar = new \WP_Admin_Bar();
		$bar->add_node( array( 'id' => 'new-content', 'href' => 'post-new.php' ) );
		$bar->add_node( array( 'id' => 'new-post', 'parent' => 'new-content', 'href' => 'post-new.php' ) );
		$this->store( array( 'enabled' => 'yes', 'customize_admin_bar' => 'yes' ) );
		AdminBar::apply( $bar );
		$this->assertSame( array(), $bar->nodes );
	}
}
