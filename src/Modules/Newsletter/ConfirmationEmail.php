<?php
/**
 * Newsletter ConfirmationEmail.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

defined( 'ABSPATH' ) || exit;

/** Transactional message using the existing WooCommerce sender and templates. */
final class ConfirmationEmail extends \WC_Email {
	/** Register with WooCommerce. */
	public function __construct() {
		$this->id             = 'motored_newsletter';
		$this->title          = __( 'Newsletter confirmation', 'motored-core' );
		$this->customer_email = true;
		parent::__construct();
	}
	/** No second settings panel. */
	public function init_form_fields(): void {
		$this->form_fields = array();
	}
	/** Send the request without changing consent.
	 *
	 * @param string $email Recipient.
	 * @param string $confirm Confirmation URL.
	 * @param string $cancel Opt-out URL.
	 */
	public function deliver( string $email, string $confirm, string $cancel ): bool {
		$this->recipient  = $email;
		$subject          = __( 'Confirm your newsletter subscription', 'motored-core' );
		$body             = '<p>' . esc_html__( 'Confirm within 24 hours to receive news from Motored. If you did not request this, ignore this email.', 'motored-core' ) . '</p><p><a href="' . esc_url( $confirm ) . '">' . esc_html__( 'Confirm subscription', 'motored-core' ) . '</a></p><p><a href="' . esc_url( $cancel ) . '">' . esc_html__( 'Unsubscribe', 'motored-core' ) . '</a></p>';
		$this->email_type = 'html';
		return $this->send( $email, $subject, WC()->mailer()->wrap_message( $subject, $body ), $this->get_headers(), array() );
	}
}
