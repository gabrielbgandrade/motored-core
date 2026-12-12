<?php
namespace Motored\Core\Tests\Unit\Modules\Recovery;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Recovery\CaptureService;
use Motored\Core\Modules\Recovery\CartChangeCapture;
use Motored\Core\Modules\Recovery\Status;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Capture flow against an in-memory table (2026-12-09 review): captured guests follow their cart, an emptied cart
 * closes the row, and the same shopper keeps one row across sessions (login, another device).
 * Separate processes: the fake WooCommerce runtime defines the global WC().
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class CaptureFlowTest extends TestCase {

	private const CONTACT = array(
		'email'      => 'cliente@correo.com.ar',
		'phone'      => '+5491123456789',
		'first_name' => 'Ana',
	);

	private FakeRecoveryDb $db;
	private \Motored_Test_WC $wc;
	private int $user_id = 0;

	protected function setUp(): void {
		parent::setUp();
		require_once __DIR__ . '/woocommerce-runtime.php';
		$this->fake_storage();
		Functions\stubTranslationFunctions();
		Functions\when( 'wp_json_encode' )->alias( 'json_encode' );
		Functions\when( 'wp_strip_all_tags' )->alias( 'strip_tags' );
		Functions\when( 'get_woocommerce_currency' )->justReturn( 'ARS' );
		Functions\when( 'get_current_user_id' )->alias( fn(): int => $this->user_id );
		$this->options['motored_recovery'] = array( 'enabled' => 'yes' );

		$this->db                       = new FakeRecoveryDb();
		$GLOBALS['wpdb']                = $this->db;
		$this->wc                       = new \Motored_Test_WC();
		\Motored_Test_WC::$instance     = $this->wc;
		$this->wc->cart->add( 11, 1, 50000.0 );
	}

	public function test_a_guest_without_contact_is_never_stored_by_a_cart_change(): void {
		$capture = new CartChangeCapture();
		$capture->on_change();

		$this->assertNull( CaptureService::refresh( 't_guest', 0, 'cart' ) );
		$this->assertSame( array(), $this->db->rows );
		$this->assertFalse( has_action( 'shutdown', array( $capture, 'flush' ) ), 'An untracked guest costs nothing.' );
	}

	public function test_the_checkout_capture_remembers_the_row_and_sums_an_uncalculated_cart(): void {
		$id = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );

		$this->assertIsInt( $id );
		$row = $this->db->rows[ $id ];
		$this->assertSame( '50000.0000', $row['total'], 'The total is summed from the lines when WooCommerce has not calculated it.' );
		$this->assertSame( Status::ACTIVE, $row['status'] );
		$this->assertSame( array( 'id' => $id, 'hash' => $row['cart_hash'] ), CaptureService::tracked() );
	}

	public function test_a_captured_guest_who_changes_the_cart_updates_the_same_row(): void {
		$id = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$this->wc->cart->add( 22, 2, 30000.0 );

		$capture = new CartChangeCapture();
		$capture->on_change();
		$capture->flush();

		$this->assertCount( 1, $this->db->rows );
		$row = $this->db->rows[ $id ];
		$this->assertSame( '110000.0000', $row['total'] );
		$this->assertCount( 2, json_decode( (string) $row['items'], true ) );
		$this->assertSame( self::CONTACT['email'], $row['email'], 'The contact typed at checkout is kept.' );
		$this->assertSame( 'cart_updated', end( $this->db->events )['event'] );
	}

	public function test_an_unchanged_cart_is_not_written_again(): void {
		CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$events = count( $this->db->events );

		( new CartChangeCapture() )->flush();

		$this->assertCount( $events, $this->db->events );
	}

	public function test_emptying_the_cart_before_any_message_deletes_the_row(): void {
		$id                    = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$this->wc->cart->items = array();

		( new CartChangeCapture() )->flush();

		$this->assertArrayNotHasKey( $id, $this->db->rows );
		$this->assertNull( CaptureService::tracked() );
	}

	public function test_emptying_the_cart_after_a_reminder_stops_the_sequence_but_keeps_the_history(): void {
		$id                                = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$this->db->rows[ $id ]['step']     = '1';
		$this->wc->cart->items             = array();

		( new CartChangeCapture() )->flush();

		$this->assertSame( Status::EXPIRED, $this->db->rows[ $id ]['status'] );
		$this->assertNull( $this->db->rows[ $id ]['next_action_gmt'] );
		$this->assertNull( $this->db->rows[ $id ]['session_key'], 'The session is free for the next cart.' );
	}

	public function test_a_guest_who_logs_in_keeps_the_same_row(): void {
		$id = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );

		// WooCommerce moves the guest session data to the customer id on login.
		$this->user_id                  = 7;
		$this->wc->session->customer_id = '7';
		$second                         = CaptureService::capture( '7', 7, self::CONTACT, 'account' );

		$this->assertSame( $id, $second );
		$this->assertCount( 1, $this->db->rows );
		$this->assertSame( '7', $this->db->rows[ $id ]['session_key'] );
		$this->assertSame( 7, $this->db->rows[ $id ]['user_id'] );
	}

	public function test_a_guest_row_is_not_taken_over_by_an_account_with_the_same_typed_email(): void {
		// Identity is not proven by a typed e-mail (2026-12-12 review): another browser's guest row stays untouched.
		$id = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );

		$this->wc->session = new \WC_Session(); // Another browser: nothing tracked.
		$this->user_id     = 7;
		$second            = CaptureService::capture( '7', 7, self::CONTACT, 'account' );

		$this->assertNotSame( $id, $second );
		$this->assertSame( 't_guest', $this->db->rows[ $id ]['session_key'] );
		$this->assertSame( 0, (int) $this->db->rows[ $id ]['user_id'] );
	}

	public function test_a_guest_typing_the_same_email_never_takes_over_another_cart(): void {
		$id       = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$original = $this->db->rows[ $id ];

		$this->wc->session = new \WC_Session(); // Another browser, anyone can type any e-mail.
		$this->wc->cart->add( 33, 1, 1000.0 );
		$second = CaptureService::capture( 't_other', 0, self::CONTACT, 'checkout' );

		$this->assertNotSame( $id, $second );
		$this->assertSame( $original['items'], $this->db->rows[ $id ]['items'], 'The first cart is untouched.' );
		$this->assertSame( 't_guest', $this->db->rows[ $id ]['session_key'] );
	}

	public function test_a_guest_session_cannot_take_back_a_logged_in_customers_row(): void {
		$id = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$this->db->rows[ $id ]['user_id']     = 7;
		$this->db->rows[ $id ]['session_key'] = '7';

		$this->wc->cart->add( 33, 1, 1000.0 ); // The old guest browser still tracks the row.
		$this->assertNull( CaptureService::refresh( 't_guest', 0, 'cart' ) );
		$this->assertSame( '7', $this->db->rows[ $id ]['session_key'] );
		$this->assertNull( CaptureService::tracked() );
	}

	public function test_a_finished_row_is_not_continued(): void {
		$id                              = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );
		$this->db->rows[ $id ]['status'] = Status::CONVERTED;

		$second = CaptureService::capture( 't_guest', 0, self::CONTACT, 'checkout' );

		$this->assertNotSame( $id, $second );
		$this->assertNull( $this->db->rows[ $id ]['session_key'] );
		$this->assertCount( 2, $this->db->rows );
	}
}
