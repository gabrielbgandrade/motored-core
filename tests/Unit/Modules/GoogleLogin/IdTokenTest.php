<?php
namespace Motored\Core\Tests\Unit\Modules\GoogleLogin;

use Motored\Core\Modules\GoogleLogin\IdToken;
use PHPUnit\Framework\TestCase;

final class IdTokenTest extends TestCase {

	private const CLIENT = '123-abc.apps.googleusercontent.com';
	private const NONCE  = 'nonce-value-1';
	private const NOW    = 1800000000;

	/**
	 * @param array<string,mixed> $override Claims to change (null value removes the claim).
	 */
	private function jwt( array $override = array() ): string {
		$claims = array_merge(
			array(
				'iss'            => 'https://accounts.google.com',
				'aud'            => self::CLIENT,
				'azp'            => self::CLIENT,
				'sub'            => '110169484474386276334',
				'email'          => 'cliente@example.com',
				'email_verified' => true,
				'given_name'     => 'Ana',
				'family_name'    => 'Pérez',
				'nonce'          => self::NONCE,
				'iat'            => self::NOW - 10,
				'exp'            => self::NOW + 3000,
			),
			$override
		);
		$claims = array_filter( $claims, static fn( $v ) => null !== $v );
		$enc    = static fn( string $s ): string => rtrim( strtr( base64_encode( $s ), '+/', '-_' ), '=' );
		return $enc( '{"alg":"RS256","typ":"JWT"}' ) . '.' . $enc( (string) json_encode( $claims ) ) . '.' . $enc( 'signature' );
	}

	/**
	 * @param array<string,mixed> $override Claims.
	 * @return array{ok:bool,reason:string,claims:array<string,string>}
	 */
	private function check( array $override = array() ): array {
		return IdToken::validate( $this->jwt( $override ), self::CLIENT, self::NONCE, self::NOW );
	}

	public function test_a_valid_token_returns_the_claims(): void {
		$result = $this->check();
		$this->assertTrue( $result['ok'] );
		$this->assertSame( '', $result['reason'] );
		$this->assertSame( '110169484474386276334', $result['claims']['sub'] );
		$this->assertSame( 'cliente@example.com', $result['claims']['email'] );
		$this->assertSame( 'Ana', $result['claims']['given_name'] );
		$this->assertSame( 'Pérez', $result['claims']['family_name'] );
	}

	public function test_both_google_issuers_are_accepted_and_others_are_not(): void {
		$this->assertTrue( $this->check( array( 'iss' => 'accounts.google.com' ) )['ok'] );
		$this->assertSame( IdToken::FAIL_ISSUER, $this->check( array( 'iss' => 'https://evil.example.com' ) )['reason'] );
		$this->assertSame( IdToken::FAIL_ISSUER, $this->check( array( 'iss' => null ) )['reason'] );
	}

	public function test_audience_must_be_our_client(): void {
		$this->assertSame( IdToken::FAIL_AUDIENCE, $this->check( array( 'aud' => 'other-client' ) )['reason'] );
		$this->assertSame( IdToken::FAIL_AUDIENCE, $this->check( array( 'aud' => null ) )['reason'] );
	}

	public function test_an_audience_list_needs_the_client_and_a_matching_azp(): void {
		$this->assertTrue( $this->check( array( 'aud' => array( 'x', self::CLIENT ), 'azp' => self::CLIENT ) )['ok'] );
		$this->assertSame( IdToken::FAIL_AUDIENCE, $this->check( array( 'aud' => array( 'x', self::CLIENT ), 'azp' => 'x' ) )['reason'] );
		$this->assertSame( IdToken::FAIL_AUDIENCE, $this->check( array( 'aud' => array( 'x', self::CLIENT ), 'azp' => null ) )['reason'] );
		$this->assertSame( IdToken::FAIL_AUDIENCE, $this->check( array( 'aud' => array( 'x', 'y' ), 'azp' => self::CLIENT ) )['reason'] );
	}

	public function test_expiry_has_sixty_seconds_of_skew(): void {
		$this->assertTrue( $this->check( array( 'exp' => self::NOW - 59 ) )['ok'] );
		$this->assertSame( IdToken::FAIL_EXPIRED, $this->check( array( 'exp' => self::NOW - 60 ) )['reason'] );
		$this->assertSame( IdToken::FAIL_EXPIRED, $this->check( array( 'exp' => self::NOW - 3600 ) )['reason'] );
		$this->assertSame( IdToken::FAIL_EXPIRED, $this->check( array( 'exp' => null ) )['reason'] );
		$this->assertSame( IdToken::FAIL_EXPIRED, $this->check( array( 'exp' => '99999999999' ) )['reason'], 'must be an integer' );
	}

	public function test_the_nonce_must_match(): void {
		$this->assertSame( IdToken::FAIL_NONCE, $this->check( array( 'nonce' => 'other' ) )['reason'] );
		$this->assertSame( IdToken::FAIL_NONCE, $this->check( array( 'nonce' => null ) )['reason'] );
	}

	public function test_email_verified_must_be_the_boolean_true(): void {
		foreach ( array( false, 'true', 1, '1', null ) as $value ) {
			$this->assertSame( IdToken::FAIL_UNVERIFIED, $this->check( array( 'email_verified' => $value ) )['reason'], var_export( $value, true ) );
		}
	}

	public function test_sub_and_a_valid_email_are_required(): void {
		$this->assertSame( IdToken::FAIL_INCOMPLETE, $this->check( array( 'sub' => null ) )['reason'] );
		$this->assertSame( IdToken::FAIL_INCOMPLETE, $this->check( array( 'sub' => '' ) )['reason'] );
		$this->assertSame( IdToken::FAIL_INCOMPLETE, $this->check( array( 'email' => null ) )['reason'] );
		$this->assertSame( IdToken::FAIL_INCOMPLETE, $this->check( array( 'email' => 'not-an-email' ) )['reason'] );
	}

	public function test_names_are_optional(): void {
		$result = $this->check( array( 'given_name' => null, 'family_name' => null ) );
		$this->assertTrue( $result['ok'] );
		$this->assertSame( '', $result['claims']['given_name'] );
		$this->assertSame( '', $result['claims']['family_name'] );
	}

	public function test_malformed_tokens_are_rejected(): void {
		foreach ( array( '', 'abc', 'a.b', 'a.b.c.d', 'a..c', 'a.!!!.c', 'a.' . rtrim( strtr( base64_encode( '"string"' ), '+/', '-_' ), '=' ) . '.c' ) as $jwt ) {
			$this->assertSame( IdToken::FAIL_MALFORMED, IdToken::validate( $jwt, self::CLIENT, self::NONCE, self::NOW )['reason'], $jwt );
		}
		$this->assertSame( IdToken::FAIL_MALFORMED, IdToken::validate( $this->jwt(), self::CLIENT, '', self::NOW )['reason'], 'an empty expected nonce never matches' );
	}

	public function test_the_failure_result_never_carries_claims(): void {
		$result = $this->check( array( 'nonce' => 'other' ) );
		$this->assertFalse( $result['ok'] );
		$this->assertSame( '', $result['claims']['email'] );
		$this->assertSame( '', $result['claims']['sub'] );
	}
}
