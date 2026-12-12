<?php
/**
 * Admin side of the Google sign-in module: settings section, write-only Client Secret, callback URL, status rows.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Support\Logger;
use Motored\Core\Support\Secrets;

defined( 'ABSPATH' ) || exit;

/**
 * Only instantiated in admin requests. The Client Secret follows the WAHA API key decision (docs/PROJECT.md,
 * "WAHA API key from the panel (secure)"): own encrypted option, write-only field (never rendered back, not even
 * encrypted), empty keeps, Replace / Delete with an own nonce and confirmation, administrators only, a constant wins.
 */
final class GoogleAdmin {

	public const SECTION = 'google_login';

	/** Client Secret: administrators only (shop managers have manage_woocommerce, not this). */
	public const SECRET_CAPABILITY = 'manage_options';

	public const ACTION_DELETE_SECRET = 'motored_google_delete_secret';
	public const SECRET_NONCE         = 'motored_google_secret';
	public const SECRET_NONCE_FIELD   = 'motored_google_secret_nonce';
	public const NEW_SECRET_FIELD     = 'motored_google_new_secret';
	public const CONFIRM_FIELD        = 'motored_google_confirm_delete';
	public const NOTICE_PARAM         = 'motored_google_notice';

	/**
	 * Registers admin hooks.
	 */
	public function register(): void {
		SectionRegistry::add(
			self::SECTION,
			static fn(): string => __( 'Google sign-in', 'motored-core' ),
			array( Config::class, 'settings' ),
			null,
			36,
			self::SECRET_CAPABILITY
		);
		// Custom field types rendered by WooCommerce through woocommerce_admin_field_{type}.
		add_action( 'woocommerce_admin_field_motored_google_secret', array( $this, 'render_secret' ) );
		add_action( 'woocommerce_admin_field_motored_google_callback', array( $this, 'render_callback' ) );
		add_action( 'woocommerce_admin_field_motored_google_client_id_locked', array( $this, 'render_locked_client_id' ) );
		add_action( 'woocommerce_update_options_motored', array( $this, 'save_secret' ) );
		add_action( 'admin_post_' . self::ACTION_DELETE_SECRET, array( $this, 'handle_delete_secret' ) );
		add_filter( 'motored_status_rows', array( $this, 'status_rows' ) );
	}

	/**
	 * Prints the Client ID row when a wp-config.php constant defines it (read-only, nothing is saved).
	 */
	public function render_locked_client_id(): void {
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html__( 'Client ID', 'motored-core' ) . '</th><td class="forminp">';
		printf(
			'<input type="text" class="motored-input-wide" value="%1$s" readonly="readonly" disabled="disabled" autocomplete="off" />',
			esc_attr( Config::client_id() )
		);
		echo '<p class="description">';
		/* translators: %s: constant name. */
		echo wp_kses( sprintf( __( 'Defined in wp-config.php (%s). Read-only here.', 'motored-core' ), '<code>' . esc_html( Config::CONSTANT_ID ) . '</code>' ), array( 'code' => array() ) );
		echo '</p></td></tr>';
	}

	/**
	 * Prints the redirect URI row: read-only, to copy into Google Cloud.
	 */
	public function render_callback(): void {
		echo '<tr valign="top"><th scope="row" class="titledesc"><label for="motored-google-callback">' . esc_html__( 'Callback URL', 'motored-core' ) . '</label></th><td class="forminp">';
		printf(
			'<input type="text" id="motored-google-callback" class="motored-input-wide" value="%s" readonly="readonly" />',
			esc_attr( Config::callback_url() )
		);
		echo '<p class="description">' . esc_html__( 'Copy it into "Authorized redirect URIs" of the OAuth client in Google Cloud. It must match the registered one exactly (https, no trailing slash).', 'motored-core' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Prints the Client Secret row. WRITE-ONLY: the secret (plain or encrypted) is never printed, not even masked,
	 * and nothing the admin typed is ever repopulated. Administrators only.
	 */
	public function render_secret(): void {
		if ( ! current_user_can( self::SECRET_CAPABILITY ) ) {
			return;
		}
		$source = Config::secret_source();
		echo '<tr valign="top"><th scope="row" class="titledesc"><label for="' . esc_attr( self::NEW_SECRET_FIELD ) . '">' . esc_html__( 'Client Secret', 'motored-core' ) . '</label></th><td class="forminp">';

		$notice = $this->notice_text();
		if ( '' !== $notice ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html( $notice ) . '</p></div>';
		}

		if ( Config::SOURCE_CONSTANT === $source ) {
			echo '<p><strong>' . esc_html__( 'Secret defined', 'motored-core' ) . '</strong> &mdash; ';
			/* translators: %s: constant name. */
			echo wp_kses( sprintf( __( 'defined in wp-config.php (%s). Read-only here.', 'motored-core' ), '<code>' . esc_html( Config::CONSTANT_SECRET ) . '</code>' ), array( 'code' => array() ) ) . '</p>';
			echo '</td></tr>';
			return;
		}

		wp_nonce_field( self::SECRET_NONCE, self::SECRET_NONCE_FIELD, false );

		if ( Config::SOURCE_UNREADABLE === $source ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The saved Client Secret could not be read. Enter it again.', 'motored-core' ) . '</p></div>';
		}

		$input = '<input type="password" name="' . esc_attr( self::NEW_SECRET_FIELD ) . '" id="' . esc_attr( self::NEW_SECRET_FIELD ) . '" autocomplete="new-password" autocapitalize="off" spellcheck="false" class="regular-text" />';
		if ( Config::SOURCE_PANEL === $source ) {
			echo '<p><strong>' . esc_html__( 'Secret saved', 'motored-core' ) . '</strong> &mdash; ' . esc_html__( 'saved in the panel.', 'motored-core' ) . '</p>';
			echo '<details><summary>' . esc_html__( 'Replace', 'motored-core' ) . '</summary><p>' . $input . '</p></details>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
		} else {
			if ( Config::SOURCE_NONE === $source ) {
				echo '<p>' . esc_html__( 'No secret saved.', 'motored-core' ) . '</p>';
			}
			echo '<p>' . $input . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts above.
		}

		if ( Config::SOURCE_NONE !== $source ) {
			printf(
				'<details><summary>%1$s</summary><p><label><input type="checkbox" name="%2$s" value="1" /> %3$s</label> <button type="submit" class="button" name="action" value="%4$s" formmethod="post" formaction="%5$s">%1$s</button></p></details>',
				esc_html__( 'Delete secret', 'motored-core' ),
				esc_attr( self::CONFIRM_FIELD ),
				esc_html__( 'Yes, delete the saved secret', 'motored-core' ),
				esc_attr( self::ACTION_DELETE_SECRET ),
				esc_url( admin_url( 'admin-post.php' ) )
			);
		}
		echo '<p class="description">' . esc_html__( 'Stored encrypted and never shown again; leave the field empty to keep the current secret. Defining it in wp-config.php is preferred.', 'motored-core' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Stores a secret typed in the settings form (WooCommerce action `woocommerce_update_options_motored`).
	 * Empty field = keep the current secret. Capability, own nonce and format are checked; the value is never echoed.
	 */
	public function save_secret(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified below with our own nonce.
		if ( ! isset( $_POST[ self::SECRET_NONCE_FIELD ] ) ) {
			return; // The row was not rendered (other section or no capability).
		}
		if ( ! current_user_can( self::SECRET_CAPABILITY ) ) {
			\WC_Admin_Settings::add_error( __( 'You are not allowed to do this.', 'motored-core' ) );
			return;
		}
		$nonce = is_string( $_POST[ self::SECRET_NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::SECRET_NONCE_FIELD ] ) ) : '';
		if ( 1 !== wp_verify_nonce( $nonce, self::SECRET_NONCE ) && 2 !== wp_verify_nonce( $nonce, self::SECRET_NONCE ) ) {
			\WC_Admin_Settings::add_error( __( 'The security check failed. Reload the page and try again.', 'motored-core' ) );
			return;
		}
		if ( Config::secret_locked() ) {
			return; // The constant wins; nothing is stored.
		}
		// A password: no sanitize_text_field (it would alter valid characters). Validated by format instead.
		$secret = isset( $_POST[ self::NEW_SECRET_FIELD ] ) && is_string( $_POST[ self::NEW_SECRET_FIELD ] ) ? trim( wp_unslash( $_POST[ self::NEW_SECRET_FIELD ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( '' === $secret ) {
			return; // Keeps the current secret.
		}
		if ( 1 !== preg_match( '/^[\x21-\x7E]{1,512}$/', $secret ) ) {
			\WC_Admin_Settings::add_error( __( 'The Client Secret has invalid characters (no spaces or line breaks) or is too long. It was not saved.', 'motored-core' ) );
			return;
		}
		$replaced = Secrets::has( Config::SECRET_OPTION );
		if ( ! Secrets::store( Config::SECRET_OPTION, $secret ) ) {
			\WC_Admin_Settings::add_error( __( 'The Client Secret could not be stored securely (libsodium is not available). Define it in wp-config.php instead.', 'motored-core' ) );
			return;
		}
		Config::reset();
		Logger::protect( $secret );
		Logger::info( $replaced ? 'Google Client Secret replaced.' : 'Google Client Secret saved.', array( 'user' => get_current_user_id() ) );
	}

	/**
	 * "Delete secret" button (admin-post): administrators only, own nonce and an explicit confirmation.
	 */
	public function handle_delete_secret(): void {
		if ( ! current_user_can( self::SECRET_CAPABILITY ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SECRET_NONCE, self::SECRET_NONCE_FIELD );
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		if ( empty( $_POST[ self::CONFIRM_FIELD ] ) ) {
			$this->finish( 'unconfirmed' );
		}
		if ( Config::secret_locked() ) {
			$this->finish( 'locked' );
		}
		Secrets::forget( Config::SECRET_OPTION );
		Config::reset();
		Logger::info( 'Google Client Secret deleted.', array( 'user' => get_current_user_id() ) );
		$this->finish( 'deleted' );
	}

	/**
	 * Adds Google rows to the Status section (state only, never the secret).
	 *
	 * @param mixed $rows Label => value rows.
	 * @return array<string,string>
	 */
	public function status_rows( $rows ): array {
		$rows = is_array( $rows ) ? $rows : array();

		if ( ! Config::enabled() ) {
			$state = __( 'Off', 'motored-core' );
		} else {
			$state = Config::is_ready() ? __( 'Ready', 'motored-core' ) : __( 'On, but the Client ID or Client Secret is missing', 'motored-core' );
		}
		$rows[ __( 'Google sign-in', 'motored-core' ) ]       = $state;
		$rows[ __( 'Google Client Secret', 'motored-core' ) ] = self::secret_label( Config::secret_source() );
		return $rows;
	}

	/**
	 * Status label of the secret (never the secret).
	 *
	 * @param string $source Config::SOURCE_*.
	 */
	public static function secret_label( string $source ): string {
		switch ( $source ) {
			case Config::SOURCE_CONSTANT:
				return __( 'Configured (constant)', 'motored-core' );
			case Config::SOURCE_PANEL:
				return __( 'Configured (panel)', 'motored-core' );
			case Config::SOURCE_UNREADABLE:
				return __( 'Unreadable', 'motored-core' );
			default:
				return __( 'Not configured', 'motored-core' );
		}
	}

	/**
	 * Redirects back to the section with a short notice code.
	 *
	 * @param string $code unconfirmed, locked or deleted.
	 */
	private function finish( string $code ): never {
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION . '&' . self::NOTICE_PARAM . '=' . $code ) );
		exit;
	}

	/**
	 * Notice text for the code in the URL (fixed list: the code itself is never printed).
	 */
	private function notice_text(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only message selector.
		$code = isset( $_GET[ self::NOTICE_PARAM ] ) && is_string( $_GET[ self::NOTICE_PARAM ] ) ? sanitize_key( wp_unslash( $_GET[ self::NOTICE_PARAM ] ) ) : '';
		switch ( $code ) {
			case 'deleted':
				return __( 'Client Secret deleted.', 'motored-core' );
			case 'unconfirmed':
				return __( 'The secret was not deleted: tick the confirmation box first.', 'motored-core' );
			case 'locked':
				return __( 'The secret is defined in wp-config.php and cannot be deleted here.', 'motored-core' );
			default:
				return '';
		}
	}
}
