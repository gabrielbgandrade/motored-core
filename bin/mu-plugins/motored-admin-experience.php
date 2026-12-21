<?php
/**
 * Plugin Name: Motored Admin Experience Policy
 * Description: Fixes the store's admin layout when Motored Core loads its AdminExperience module.
 *
 * @package Motored\Core
 */

defined( 'ABSPATH' ) || exit;

// Commercial mode uses the catalog's groups, priorities and native titles.
const MOTORED_ADMIN_EXPERIENCE_POLICY = array(
	'enabled'                 => 'yes',
	'customize_menu'          => 'yes',
	'menu_mode'               => 'commercial',
	'hide_menu_woocommerce'   => 'no',
	'hide_menu_products'      => 'no',
	'hide_menu_marketing'     => 'no',
	'hide_menu_analytics'     => 'no',
	'hide_menu_pages'         => 'no',
	'hide_menu_media'         => 'no',
	'hide_menu_posts'         => 'yes',
	'hide_menu_comments'      => 'yes',
	'hide_menu_appearance'    => 'no',
	'hide_menu_type_blocks'   => 'no',
	'hide_menu_portfolio'     => 'yes',
	'hide_menu_plugins'       => 'no',
	'hide_menu_users'         => 'no',
	'hide_menu_tools'         => 'no',
	'hide_menu_settings'      => 'no',
	'simplify_dashboard'      => 'yes',
	'dashboard_type'          => 'motored',
	'dashboard_period'        => 'month',
	'show_summary'            => 'yes',
	'show_trend'              => 'yes',
	'show_bestsellers'        => 'yes',
	'show_statuses'           => 'yes',
	'show_inventory'          => 'yes',
	'show_recent'             => 'yes',
	'show_shortcuts'          => 'yes',
	'hide_widget_welcome'     => 'yes',
	'hide_widget_news'        => 'yes',
	'hide_widget_quick_draft' => 'yes',
	'hide_widget_at_a_glance' => 'yes',
	'hide_widget_activity'    => 'yes',
	'customize_admin_bar'     => 'yes',
	'hide_bar_wp_logo'        => 'yes',
	'hide_bar_new_post'       => 'yes',
	'hide_bar_comments'       => 'yes',
);
