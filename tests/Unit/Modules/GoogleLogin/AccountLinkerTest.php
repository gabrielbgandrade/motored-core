<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

require_once dirname( __DIR__, 2 ) . '/Fixtures/GoogleLoginDoubles.php';

use Brain\Monkey\Actions;
use Brain\Monkey\Filters;
use Brain\Monkey\Functions;
use Motored\Core\Modules\GoogleLogin\AccountLinker;
use Motored\Core\Modules\GoogleLogin\Config;
use Motored\Core\Tests\Unit\TestCase;

final class AccountLinkerTest extends TestCase {

	private const SUB = '110169484474386276334';

	/** @var array<int,array<string,mixed>> */
	private array $meta = array();

	/** @var array<string,\WP_User> */
	private array $by_email = array();

	/** @var array<string,int> sub => user id */
	private array $by_sub = array();

	/** @var array<int,list<string>> */
	private array $caps = array();

	/** @var array<string,mixed> */
	private array $wc_options = array();

	/** @var list<array{0:string,1:int}> */
	private array $passwords = array();

	/** @var list<array{0:string,1:array<string,mixed>}> */
	private array $logged = array();

	protected function setUp(): void {
		parent::setUp();
		\WC_Customer::$paying = array();
		$this->passwords      = array();
		$this->logged         = array();
		$this->meta       = array();
		$this->by_email   = array();
		$this->by_sub     = array();
		$this->caps       = array();
		$this->wc_options = array(
			'woocommerce_enable_myaccount_registration'         => 'yes',
			'woocommerce_enable_signup_and_login_from_checkout' => 'no',
		);

		Functions\when( 'sanitize_email' )->returnArg();
		Functions\when( 'sanitize_text_field' )->returnArg();
		$this->wc_options['motored_general'] = array( 'log_level' => 'debug' );
		Functions\when( 'get_option' )->alias( fn( $name, $default = false ) => $this->wc_options[ $name ] ?? $default );
		$logger = \Mockery::mock( 'WC_Logger_Fake' );
		$logger->shouldReceive( 'log' )->andReturnUsing(
			function ( $level, $message, $context ) {
				$this->logged[] = array( $message, $context );
			}
		);
		Functions\when( 'wc_get_logger' )->justReturn( $logger );
		Functions\when( 'get_users' )->alias(
			function ( $args ) {
				$this->assertSame( Config::USER_META_SUB, $args['meta_key'] );
				$this->assertSame( 1, $args['number'] );
				return isset( $this->by_sub[ $args['meta_value'] ] ) ? array( (string) $this->by_sub[ $args['meta_value'] ] ) : array();
			}
		);
		Functions\when( 'get_user_by' )->alias(
			function ( $field, $value ) {
				if ( 'email' === $field ) {
					return $this->by_email[ $value ] ?? false;
				}
				return new \WP_User( (int) $value, 'user' . $value );
			}
		);
		Functions\when( 'get_user_meta' )->alias( fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' );
		Functions\when( 'update_user_meta' )->alias(
			function ( $id, $key, $value ) {
				$this->meta[ $id ][ $key ] = $value;
				return true;
			}
		);
		Functions\when( 'user_can' )->alias( fn( $id, $cap ) => in_array( $cap, $this->caps[ $id ] ?? array(), true ) );
		Functions\when( 'wp_generate_password' )->justReturn( 'rotated-random-password' );
		Functions\when( 'wp_set_password' )->alias(
			function ( $password, $id ) {
				$this->passwords[] = array( $password, $id );
			}
		);
		Functions\when( 'is_wp_error' )->alias( fn( $thing ) => $thing instanceof \WP_Error );
	}

	/**
	 * @return array{sub:string,email:string,given_name:string,family_name:string}
	 */
	private function claims( string $email = 'cliente@example.com' ): array {
		return array(
			'sub'         => self::SUB,
			'email'       => $email,
			'given_name'  => 'Ana',
			'family_name' => 'Pérez',
		);
	}

	public function test_a_user_linked_to_the_sub_logs_in(): void {
		$this->by_sub[ self::SUB ] = 12;
		$out                       = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( array( 'code' => 'login', 'user_id' => 12 ), $out );
	}

	public function test_a_user_with_the_email_is_linked_and_logs_in(): void {
		$this->by_email['cliente@example.com'] = new \WP_User( 33, 'ana' );
		$out                                   = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( array( 'code' => 'login', 'user_id' => 33 ), $out );
		$this->assertSame( self::SUB, $this->meta[33][ Config::USER_META_SUB ] );
	}

	public function test_first_link_by_email_rotates_the_password_of_a_non_paying_account(): void {
		$this->by_email['cliente@example.com'] = new \WP_User( 33, 'ana' );
		$out                                   = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( 'login', $out['code'] );
		$this->assertSame( array( array( 'rotated-random-password', 33 ) ), $this->passwords );
		$this->assertSame( self::SUB, $this->meta[33][ Config::USER_META_SUB ] );
		$this->assertSame( 'linked by e-mail (password rotated)', $this->logged[0][0] );
		$this->assertSame( 33, $this->logged[0][1]['user'] );
		$this->assertStringNotContainsString( 'cliente@example.com', (string) json_encode( $this->logged ) );
	}

	public function test_first_link_by_email_keeps_the_password_of_a_paying_customer(): void {
		\WC_Customer::$paying[33]             = true;
		$this->by_email['cliente@example.com'] = new \WP_User( 33, 'ana' );
		$out                                   = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( 'login', $out['code'] );
		$this->assertSame( array(), $this->passwords );
		$this->assertSame( self::SUB, $this->meta[33][ Config::USER_META_SUB ] );
		$this->assertSame( 'linked by e-mail (password kept)', $this->logged[0][0] );
	}

	public function test_an_already_linked_user_is_not_rotated_again_and_the_sub_path_never_rotates(): void {
		$this->by_email['cliente@example.com']   = new \WP_User( 33, 'ana' );
		$this->meta[33][ Config::USER_META_SUB ] = self::SUB;
		( new AccountLinker() )->resolve( $this->claims() );
		$this->by_sub[ self::SUB ] = 12;
		( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( array(), $this->passwords );
	}

	public function test_an_editor_like_user_is_blocked_on_every_path(): void {
		$this->caps[7]                         = array( 'edit_posts' );
		$this->by_email['cliente@example.com'] = new \WP_User( 7, 'editor' );
		$this->assertSame( array( 'code' => 'blocked', 'user_id' => 0 ), ( new AccountLinker() )->resolve( $this->claims() ) );
		$this->assertArrayNotHasKey( 7, $this->meta );
		$this->assertSame( array(), $this->passwords );

		$this->by_sub[ self::SUB ] = 7;
		$this->assertSame( 'blocked', ( new AccountLinker() )->resolve( $this->claims() )['code'] );

		Functions\expect( 'wc_set_customer_auth_cookie' )->never();
		$this->assertFalse( ( new AccountLinker() )->sign_in( 7 ) );
	}

	public function test_a_plain_customer_is_allowed(): void {
		$this->caps[8]             = array( 'read' );
		$this->by_sub[ self::SUB ] = 8;
		$this->assertSame( 'login', ( new AccountLinker() )->resolve( $this->claims() )['code'] );
	}

	public function test_the_blocked_caps_filter_can_add_a_cap_and_is_sanitized(): void {
		$this->caps[8]             = array( 'view_vip' );
		$this->by_sub[ self::SUB ] = 8;
		$this->assertSame( 'login', ( new AccountLinker() )->resolve( $this->claims() )['code'] );

		Filters\expectApplied( 'motored_google_blocked_caps' )->once()->andReturn( array( 'view_vip', '', 5, ' edit_posts ', 'view_vip' ) );
		$this->assertSame( array( 'view_vip', 'edit_posts' ), AccountLinker::blocked_caps() );

		Filters\expectApplied( 'motored_google_blocked_caps' )->once()->andReturn( array( 'view_vip' ) );
		$this->assertSame( 'blocked', ( new AccountLinker() )->resolve( $this->claims() )['code'] );
	}

	public function test_an_account_tied_to_another_google_identity_is_not_repointed(): void {
		$this->by_email['cliente@example.com']      = new \WP_User( 33, 'ana' );
		$this->meta[33][ Config::USER_META_SUB ] = 'another-sub';
		$out                                        = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( array( 'code' => 'failed', 'user_id' => 0 ), $out );
		$this->assertSame( 'another-sub', $this->meta[33][ Config::USER_META_SUB ] );
	}

	public function test_staff_is_blocked_by_sub(): void {
		foreach ( array( 'manage_options', 'manage_woocommerce' ) as $cap ) {
			$this->by_sub[ self::SUB ] = 5;
			$this->caps[5]             = array( $cap );
			$out                       = ( new AccountLinker() )->resolve( $this->claims() );
			$this->assertSame( array( 'code' => 'blocked', 'user_id' => 0 ), $out, $cap );
		}
	}

	public function test_staff_is_blocked_by_email_and_never_linked(): void {
		foreach ( array( 'manage_options', 'manage_woocommerce' ) as $cap ) {
			$this->by_email['cliente@example.com'] = new \WP_User( 6, 'boss' );
			$this->caps[6]                         = array( $cap );
			$out                                   = ( new AccountLinker() )->resolve( $this->claims() );
			$this->assertSame( array( 'code' => 'blocked', 'user_id' => 0 ), $out, $cap );
			$this->assertArrayNotHasKey( 6, $this->meta );
		}
	}

	public function test_a_new_customer_is_created_with_names_and_billing_names(): void {
		Functions\expect( 'wc_create_new_customer' )
			->once()
			->with(
				'cliente@example.com',
				'',
				'',
				array(
					'first_name' => 'Ana',
					'last_name'  => 'Pérez',
				)
			)
			->andReturn( 77 );

		$out = ( new AccountLinker() )->resolve( $this->claims() );

		$this->assertSame( array( 'code' => 'signup', 'user_id' => 77 ), $out );
		$this->assertSame( self::SUB, $this->meta[77][ Config::USER_META_SUB ] );
		$this->assertSame( 'Ana', $this->meta[77]['billing_first_name'] );
		$this->assertSame( 'Pérez', $this->meta[77]['billing_last_name'] );
	}

	public function test_signup_from_checkout_setting_alone_also_allows_creation(): void {
		$this->wc_options = array(
			'woocommerce_enable_myaccount_registration'         => 'no',
			'woocommerce_enable_signup_and_login_from_checkout' => 'yes',
		);
		Functions\expect( 'wc_create_new_customer' )->once()->andReturn( 78 );
		$this->assertSame( 'signup', ( new AccountLinker() )->resolve( $this->claims() )['code'] );
	}

	public function test_with_registration_closed_no_account_is_created(): void {
		$this->wc_options = array();
		Functions\expect( 'wc_create_new_customer' )->never();
		$out = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( array( 'code' => 'noaccount', 'user_id' => 0 ), $out );
	}

	public function test_registration_closed_still_logs_in_existing_users(): void {
		$this->wc_options                      = array();
		$this->by_email['cliente@example.com'] = new \WP_User( 33, 'ana' );
		$this->assertSame( 'login', ( new AccountLinker() )->resolve( $this->claims() )['code'] );
	}

	public function test_a_woocommerce_error_while_creating_is_a_failure(): void {
		Functions\when( 'wc_create_new_customer' )->justReturn( new \WP_Error( 'registration-error-email-exists', 'x' ) );
		$out = ( new AccountLinker() )->resolve( $this->claims() );
		$this->assertSame( array( 'code' => 'failed', 'user_id' => 0 ), $out );
		$this->assertSame( array(), $this->meta );
	}

	public function test_sign_in_sets_the_woocommerce_cookie_and_fires_wp_login(): void {
		Functions\expect( 'wc_set_customer_auth_cookie' )->once()->with( 12 );
		Actions\expectDone( 'wp_login' )->once()->with( 'user12', \Mockery::type( \WP_User::class ) );
		$this->assertTrue( ( new AccountLinker() )->sign_in( 12 ) );
	}

	public function test_sign_in_refuses_staff_and_unknown_users(): void {
		Functions\expect( 'wc_set_customer_auth_cookie' )->never();
		$this->caps[9] = array( 'manage_woocommerce' );
		$this->assertFalse( ( new AccountLinker() )->sign_in( 9 ) );

		Functions\when( 'get_user_by' )->justReturn( false );
		$this->assertFalse( ( new AccountLinker() )->sign_in( 10 ) );
	}
}
