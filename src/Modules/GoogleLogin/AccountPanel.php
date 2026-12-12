<?php
/**
 * My Account: show the Google link and let the customer unlink it.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\GoogleLogin;

defined( 'ABSPATH' ) || exit;

/**
 * Linked customers only. Unlinking is a POST with a nonce.
 */
final class AccountPanel {

	public const NONCE_ACTION = 'motored_google_unlink';
	public const NONCE_FIELD  = 'motored_google_nonce';
	public const FIELD        = 'motored_google_unlink';

	/**
	 * Hook: woocommerce_after_edit_account_form.
	 */
	public static function render(): void {
		if ( ! is_user_logged_in() || ! self::linked( (int) get_current_user_id() ) ) {
			return;
		}
		Assets::enqueue();
		?>
		<section class="motored-google-account">
			<p class="motored-google-account__status"><?php echo Buttons::ICON; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static SVG. ?><span><?php esc_html_e( 'Account linked with Google', 'motored-core' ); ?></span></p>
			<form class="motored-google-account__form" method="post">
				<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD ); ?>
				<button type="submit" class="button motored-google-account__unlink" name="<?php echo esc_attr( self::FIELD ); ?>" value="1"><?php esc_html_e( 'Unlink Google', 'motored-core' ); ?></button>
			</form>
			<p class="motored-google-account__note"><?php esc_html_e( 'To keep logging in after unlinking, set a password with "Lost your password?".', 'motored-core' ); ?></p>
		</section>
		<?php
	}

	/**
	 * Hook: template_redirect (priority 5).
	 */
	public static function handle_unlink(): void {
		$url = self::unlink();
		if ( null !== $url ) {
			wp_safe_redirect( $url );
			exit;
		}
	}

	/**
	 * Unlink the current customer when the request is a valid POST.
	 *
	 * @return string|null The URL to go back to, or null when there is nothing to do.
	 */
	public static function unlink(): ?string {
		if ( 'POST' !== ( $_SERVER['REQUEST_METHOD'] ?? '' ) || ! isset( $_POST[ self::FIELD ] ) || ! is_user_logged_in() ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified below.
			return null;
		}
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return null;
		}
		delete_user_meta( (int) get_current_user_id(), Config::USER_META_SUB );
		return add_query_arg( Config::RESULT_PARAM, Config::RESULT_UNLINKED, wc_get_account_endpoint_url( 'edit-account' ) );
	}

	/**
	 * Whether the user has a Google account linked.
	 *
	 * @param int $user_id User ID.
	 */
	private static function linked( int $user_id ): bool {
		$sub = $user_id > 0 ? get_user_meta( $user_id, Config::USER_META_SUB, true ) : '';
		return is_string( $sub ) && '' !== $sub;
	}
}
