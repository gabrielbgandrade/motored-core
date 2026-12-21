<?php
/**
 * AdminExperience dashboard: removes WordPress boxes that do not help run the store.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Admin\AdminAssets;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Only WordPress core boxes are candidates; WooCommerce, Site Health, Redis and other plugins' boxes always stay.
 * A full-width overview precedes the native columns in explicit Motored mode.
 */
final class Dashboard {

	/** Priority on wp_dashboard_setup (core boxes are registered before the action fires). */
	public const PRIORITY = 999;

	/**
	 * Setting id => core dashboard box id (wp-admin/includes/dashboard.php). 'welcome' is the welcome panel action.
	 *
	 * @var array<string,string>
	 */
	public const WIDGETS = array(
		'welcome'     => 'welcome_panel',
		'news'        => 'dashboard_primary',
		'quick_draft' => 'dashboard_quick_press',
		'at_a_glance' => 'dashboard_right_now',
		'activity'    => 'dashboard_activity',
	);

	/**
	 * Translated labels, in WIDGETS order.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'welcome'     => __( 'WordPress welcome panel', 'motored-core' ),
			'news'        => __( 'WordPress Events and News', 'motored-core' ),
			'quick_draft' => __( 'Quick Draft', 'motored-core' ),
			'at_a_glance' => __( 'At a Glance', 'motored-core' ),
			'activity'    => __( 'Activity (recent posts and comments)', 'motored-core' ),
		);
	}

	/**
	 * Setting ids the given settings hide (pure).
	 *
	 * @param array<string,mixed> $settings Module settings.
	 * @return list<string>
	 */
	public static function hidden( array $settings ): array {
		$hidden = array();
		foreach ( array_keys( self::WIDGETS ) as $id ) {
			$value = $settings[ Config::WIDGET_PREFIX . $id ] ?? 'no';
			if ( 'yes' === $value || true === $value ) {
				$hidden[] = $id;
			}
		}
		return $hidden;
	}

	/**
	 * Hooked on wp_dashboard_setup (runs before wp-admin/index.php checks has_action( 'welcome_panel' )).
	 */
	public static function apply(): void {
		if ( ! Config::enabled() || 'original' === Config::dashboard_type() ) {
			return;
		}
		if ( 'motored' === Config::dashboard_type() ) {
			if ( ! self::active() ) {
				return;
			}
			// The welcome panel is restricted to theme editors and may be dismissed. Native boxes are column-bound.
			add_action( 'admin_enqueue_scripts', array( AdminAssets::class, 'enqueue_shared' ) );
			add_action( 'all_admin_notices', array( DashboardView::class, 'render' ), 100 );
		}
		foreach ( self::hidden( Options::all( Config::OPTION_KEY ) ) as $id ) {
			if ( 'welcome' === $id ) {
				remove_action( 'welcome_panel', 'wp_welcome_panel' );
				continue;
			}
			// Core registers News and Quick Draft in "side", the others in "normal"; both cover user-moved boxes.
			remove_meta_box( self::WIDGETS[ $id ], 'dashboard', 'normal' );
			remove_meta_box( self::WIDGETS[ $id ], 'dashboard', 'side' );
		}
	}

	/** Only interactive site dashboards with WooCommerce privileges. */
	public static function active(): bool {
		return Config::enabled() && 'motored' === Config::dashboard_type()
			&& current_user_can( 'manage_woocommerce' ) && 'dashboard' === get_current_screen()?->id;
	}
}
