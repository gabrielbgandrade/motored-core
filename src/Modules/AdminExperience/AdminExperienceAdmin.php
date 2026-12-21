<?php
/**
 * AdminExperience settings section, "Restore the original admin" action and status row.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Only instantiated in admin requests. The section and the restore action need Config::CAPABILITY
 * (manage_options): the options change the admin of every user, administrators included.
 */
final class AdminExperienceAdmin {

	public const SECTION                 = 'admin_experience';
	public const SETTINGS_PATH           = 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION;
	public const RESTORE_NAVIGATION_TYPE = 'motored_admin_experience_restore_navigation';

	public const ACTION_RESTORE                 = 'motored_admin_experience_restore';
	public const ACTION_RESTORE_NAVIGATION      = 'motored_admin_experience_restore_navigation';
	public const RESTORE_NONCE                  = 'motored_admin_experience_restore';
	public const RESTORE_NAVIGATION_NONCE       = 'motored_admin_experience_restore_navigation';
	public const NONCE_FIELD                    = 'motored_admin_experience_nonce';
	public const RESTORE_NAVIGATION_NONCE_FIELD = 'motored_admin_experience_navigation_nonce';
	public const CONFIRM_FIELD                  = 'motored_admin_experience_confirm';
	public const NOTICE_PARAM                   = 'motored_admin_experience_notice';

	/**
	 * Registers the section, the restore row and handler, and the status row.
	 */
	public function register(): void {
		add_filter( 'motored_status_rows', array( $this, 'status_rows' ) );
		if ( AdminExperienceModule::locked() ) {
			// A bookmarked section URL would otherwise show WooCommerce's empty Save form.
			add_action( 'woocommerce_settings_motored', array( $this, 'hide_locked_save' ) );
			return;
		}
		SectionRegistry::add(
			self::SECTION,
			static fn(): string => __( 'Admin experience', 'motored-core' ),
			array( Config::class, 'settings' ),
			null,
			85,
			Config::CAPABILITY
		);
		// Custom field type rendered by WooCommerce through woocommerce_admin_field_{type} (same pattern as Google sign-in).
		add_action( 'woocommerce_admin_field_' . Config::RESTORE_TYPE, array( $this, 'render_restore' ) );
		add_action( 'woocommerce_admin_field_' . self::RESTORE_NAVIGATION_TYPE, array( $this, 'render_restore_navigation' ) );
		add_action( 'admin_post_' . self::ACTION_RESTORE, array( $this, 'handle_restore' ) );
		add_action( 'admin_post_' . self::ACTION_RESTORE_NAVIGATION, array( $this, 'handle_restore_navigation' ) );
	}

	/** Suppress Save only for the retired section on this tab. */
	public function hide_locked_save(): void {
		if ( self::SECTION === ( $GLOBALS['current_section'] ?? '' ) ) {
			$GLOBALS['hide_save_button'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- WooCommerce settings view flag.
		}
	}

	/**
	 * Prints the scoped "restore navigation defaults" action inside the settings form.
	 */
	public function render_restore_navigation(): void {
		if ( ! current_user_can( Config::CAPABILITY ) ) {
			return;
		}
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Restore default navigation', 'motored-core' ) . '</th><td class="forminp">';
		// Detached form: Enter in a settings field must submit WooCommerce Save, never a reset.
		add_action( 'admin_footer', array( $this, 'restore_forms' ) );
		printf(
			'<p><button form="motored-reset-navigation" type="submit" class="button" name="action" value="%1$s" formmethod="post" formaction="%2$s">%3$s</button></p><p class="description">%4$s</p>',
			esc_attr( self::ACTION_RESTORE_NAVIGATION ),
			esc_url( admin_url( 'admin-post.php' ) ),
			esc_html__( 'Restore default navigation', 'motored-core' ),
			esc_html__( 'Resets only the navigation mode, groups, order and custom titles. Visibility, dashboard and toolbar settings stay unchanged.', 'motored-core' )
		);
		echo '</td></tr>';
	}

	/**
	 * Prints the "Restore the original admin" row (a submit button aimed at admin-post.php, own nonce, confirmation).
	 */
	public function render_restore(): void {
		if ( ! current_user_can( Config::CAPABILITY ) ) {
			return;
		}
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Restore the original admin', 'motored-core' ) . '</th><td class="forminp">';

		$notice = $this->notice_text();
		if ( '' !== $notice ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $notice ) . '</p></div>';
		}

		add_action( 'admin_footer', array( $this, 'restore_forms' ) );
		printf(
			'<details><summary>%1$s</summary><p><label><input form="motored-reset-admin" type="checkbox" name="%2$s" value="1" /> %3$s</label> <button form="motored-reset-admin" type="submit" class="button" name="action" value="%4$s" formmethod="post" formaction="%5$s">%1$s</button></p></details>',
			esc_html__( 'Restore the original admin', 'motored-core' ),
			esc_attr( self::CONFIRM_FIELD ),
			esc_html__( 'Yes, show the admin as WordPress and WooCommerce do', 'motored-core' ),
			esc_attr( self::ACTION_RESTORE ),
			esc_url( admin_url( 'admin-post.php' ) )
		);
		echo '<p class="description">' . esc_html__( 'Turns the Motored admin experience off and puts every option of this section back to its default. Nothing else is deleted: content, products, orders, reviews, users and the settings of other modules stay as they are. Deactivating the module or the plugin also brings the original admin back.', 'motored-core' ) . '</p>';
		echo '</td></tr>';
	}

	/** Separate form owners outside WooCommerce's settings form. */
	public function restore_forms(): void {
		if ( ! current_user_can( Config::CAPABILITY ) ) {
			return;
		}
		echo '<form id="motored-reset-navigation" method="post">';
		wp_nonce_field( self::RESTORE_NAVIGATION_NONCE, self::RESTORE_NAVIGATION_NONCE_FIELD, false );
		echo '</form><form id="motored-reset-admin" method="post">';
		wp_nonce_field( self::RESTORE_NONCE, self::NONCE_FIELD, false );
		echo '</form>';
	}

	/**
	 * Restore handler (admin-post): capability, own nonce and an explicit confirmation. Deletes ONLY this module's option.
	 */
	public function handle_restore(): void {
		if ( AdminExperienceModule::locked() || ! current_user_can( Config::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::RESTORE_NONCE, self::NONCE_FIELD );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( empty( $_POST[ self::CONFIRM_FIELD ] ) ) {
			$this->finish( 'unconfirmed' );
		}
		Options::delete( Config::OPTION_KEY );
		Logger::info( 'Admin experience restored to the original admin.', array( 'user' => get_current_user_id() ) );
		$this->finish( 'restored' );
	}

	/**
	 * Removes only navigation-specific values and retains all Phase 1 settings.
	 */
	public function handle_restore_navigation(): void {
		if ( AdminExperienceModule::locked() || ! current_user_can( Config::CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::RESTORE_NAVIGATION_NONCE, self::RESTORE_NAVIGATION_NONCE_FIELD );
		$option_name = Options::option_name( Config::OPTION_KEY );
		$settings    = get_option( $option_name, array() );
		$settings    = is_array( $settings ) ? $settings : array();
		foreach ( array_keys( $settings ) as $key ) {
			if ( Config::MODE_KEY === $key || str_starts_with( (string) $key, 'menu_group_' ) || str_starts_with( (string) $key, 'menu_order_' ) || str_starts_with( (string) $key, 'menu_title_' ) ) {
				unset( $settings[ $key ] );
			}
		}
		update_option( $option_name, $settings, false );
		Options::forget( Config::OPTION_KEY );
		Logger::info( 'Admin experience navigation restored to defaults.', array( 'user' => get_current_user_id() ) );
		$this->finish( 'navigation_restored' );
	}

	/**
	 * Adds the state of the module to the Status section.
	 *
	 * @param mixed $rows Label => value rows.
	 * @return array<string,string>
	 */
	public function status_rows( $rows ): array {
		$rows = is_array( $rows ) ? $rows : array();
		$rows[ __( 'Admin experience', 'motored-core' ) ] = Config::enabled() ? __( 'On', 'motored-core' ) : __( 'Off', 'motored-core' );
		return $rows;
	}

	/**
	 * Redirects back to the section with a short notice code.
	 *
	 * @param string $code restored or unconfirmed.
	 */
	private function finish( string $code ): never {
		wp_safe_redirect( admin_url( self::SETTINGS_PATH . '&' . self::NOTICE_PARAM . '=' . $code ) );
		exit;
	}

	/**
	 * Notice text for the code in the URL (fixed list: the code itself is never printed).
	 */
	private function notice_text(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message selector.
		$code = isset( $_GET[ self::NOTICE_PARAM ] ) && is_string( $_GET[ self::NOTICE_PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_PARAM ] ) ) : '';
		switch ( $code ) {
			case 'restored':
				return __( 'The original admin is back: the Motored admin experience is off and its options are at their defaults.', 'motored-core' );
			case 'unconfirmed':
				return __( 'Nothing was changed: tick the confirmation box first.', 'motored-core' );
			case 'navigation_restored':
				return __( 'Navigation settings were restored; visibility, dashboard and toolbar settings were kept.', 'motored-core' );
			default:
				return '';
		}
	}
}
