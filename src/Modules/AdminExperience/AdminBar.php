<?php
/**
 * AdminExperience toolbar: removes WordPress shortcuts the store does not use, inside the admin only.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * The module loads only in admin requests, so the toolbar shown on the storefront is never changed. Updates, site
 * name / Visit store, the account menu (profile, Log out), recovery mode and plugin nodes always stay.
 */
final class AdminBar {

	/** Priority on admin_bar_menu: after core (wp-logo 10, comments 60, new-content 70) and before the account item (9991). */
	public const PRIORITY = 999;

	/**
	 * Setting id => core toolbar node id (wp-includes/admin-bar.php). Removing a parent hides its children.
	 *
	 * @var array<string,string>
	 */
	public const NODES = array(
		'wp_logo'  => 'wp-logo',
		'new_post' => 'new-post',
		'comments' => 'comments',
	);

	/**
	 * Translated labels, in NODES order.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'wp_logo'  => __( 'WordPress logo and its links (About WordPress, WordPress.org, Documentation, Support)', 'motored-core' ),
			'new_post' => __( '"Post" in the "+ New" menu', 'motored-core' ),
			'comments' => __( 'Comments shortcut', 'motored-core' ),
		);
	}

	/**
	 * Node ids the given settings hide (pure).
	 *
	 * @param array<string,mixed> $settings Module settings.
	 * @return list<string>
	 */
	public static function hidden( array $settings ): array {
		$hidden = array();
		foreach ( self::NODES as $id => $node ) {
			$value = $settings[ Config::BAR_PREFIX . $id ] ?? 'no';
			if ( 'yes' === $value || true === $value ) {
				$hidden[] = $node;
			}
		}
		return $hidden;
	}

	/**
	 * Hooked on admin_bar_menu.
	 *
	 * @param mixed $bar \WP_Admin_Bar instance.
	 */
	public static function apply( $bar ): void {
		if ( ! $bar instanceof \WP_Admin_Bar || ! is_admin() || ! Config::applies( 'customize_admin_bar' ) ) {
			return;
		}
		$hidden = self::hidden( Options::all( Config::OPTION_KEY ) );
		foreach ( $hidden as $node ) {
			$bar->remove_node( $node );
		}
		if ( in_array( 'new-post', $hidden, true ) ) {
			self::repoint_new_content( $bar );
		}
	}

	/**
	 * "+ New" itself links to post-new.php: point it at "Product" (WooCommerce core node) or, without it, at the
	 * first remaining entry.
	 *
	 * @param \WP_Admin_Bar $bar Toolbar.
	 */
	private static function repoint_new_content( \WP_Admin_Bar $bar ): void {
		if ( ! is_object( $bar->get_node( 'new-content' ) ) ) {
			return;
		}
		$target = '';
		foreach ( (array) $bar->get_nodes() as $node ) {
			$fields = is_object( $node ) ? get_object_vars( $node ) : array();
			$href   = isset( $fields['href'] ) && is_string( $fields['href'] ) ? $fields['href'] : '';
			if ( 'new-content' !== ( $fields['parent'] ?? '' ) || '' === $href ) {
				continue;
			}
			if ( 'new-product' === ( $fields['id'] ?? '' ) ) {
				$target = $href;
				break;
			}
			$target = '' === $target ? $href : $target;
		}
		if ( '' === $target ) {
			// Nothing left to create from "+ New": drop the empty menu.
			$bar->remove_node( 'new-content' );
			return;
		}
		$bar->add_node(
			array(
				'id'   => 'new-content',
				'href' => $target,
			)
		);
	}
}
