<?php
namespace Motored\Core\Tests\Unit\Modules\Recovery;

use Brain\Monkey\Functions;
use Motored\Core\Modules\Recovery\CaptureService;
use Motored\Core\Tests\Unit\TestCase;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Regression (review R3, Recovery): a logged-in shopper who types a guest's e-mail at checkout must not take over
 * that guest's recovery row. Only rows already owned by the account continue on another device.
 * Separate processes: the fake WooCommerce runtime defines the global WC().
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class CaptureIdentityTest extends TestCase {

	private const VICTIM_EMAIL = 'victima@correo.com.ar';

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

		$this->db                   = new FakeRecoveryDb();
		$GLOBALS['wpdb']            = $this->db;
		$this->wc                   = new \Motored_Test_WC();
		\Motored_Test_WC::$instance = $this->wc;
		$this->wc->cart->add( 11, 1, 50000.0 );
	}

	/** Forgets the tracked row, as a different browser would have no cookie for it. */
	private function another_browser(): void {
		CaptureService::forget();
	}

	public function test_logged_in_user_cannot_take_over_a_guest_row_by_typing_its_email(): void {
		$this->user_id = 0;
		$victim        = CaptureService::capture( 'sess_victim', 0, array( 'email' => self::VICTIM_EMAIL, 'phone' => '', 'first_name' => 'Vic' ), 'checkout' );
		$before        = $this->db->rows[ $victim ];

		// The attacker logs in and types the victim's e-mail at checkout, from another browser and session.
		$this->another_browser();
		$this->user_id = 77;
		$attacker_row  = CaptureService::capture( 'sess_attacker', 77, array( 'email' => self::VICTIM_EMAIL, 'phone' => '', 'first_name' => 'Att' ), 'checkout' );

		$this->assertNotSame( $victim, $attacker_row, 'A new row is started for the attacker instead of adopting the guest row.' );
		$row = $this->db->rows[ $victim ];
		$this->assertSame( 'sess_victim', $row['session_key'], 'The guest keeps its session.' );
		$this->assertSame( 0, (int) $row['user_id'], 'The guest row is not re-attributed to the attacker.' );
		$this->assertSame( $before['cart_hash'], $row['cart_hash'], 'The guest cart is untouched.' );
	}

	public function test_logged_in_user_continues_its_own_row_on_another_device(): void {
		$this->user_id = 55;
		$first         = CaptureService::capture( 'sess_phone', 55, array( 'email' => self::VICTIM_EMAIL, 'phone' => '', 'first_name' => 'Ana' ), 'checkout' );

		$this->another_browser();
		$second = CaptureService::capture( 'sess_laptop', 55, array( 'email' => self::VICTIM_EMAIL, 'phone' => '', 'first_name' => 'Ana' ), 'checkout' );

		$this->assertSame( $first, $second, 'The same account keeps one recovery row across devices.' );
		$this->assertSame( 'sess_laptop', $this->db->rows[ $first ]['session_key'] );
	}
}
