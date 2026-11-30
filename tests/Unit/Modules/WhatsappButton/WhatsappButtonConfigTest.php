<?php
namespace Motored\Core\Tests\Unit\Modules\WhatsappButton;

use Motored\Core\Modules\WhatsappButton\Config;
use Motored\Core\Tests\Unit\TestCase;

final class WhatsappButtonConfigTest extends TestCase {

	public function test_phone_keeps_digits_of_a_full_international_number(): void {
		$this->assertSame( '5491112345678', Config::phone_digits( '+54 9 11 1234-5678' ) );
		$this->assertSame( '', Config::phone_digits( '1234' ), 'too short' );
		$this->assertSame( '', Config::phone_digits( '' ) );
	}

	public function test_message_fills_placeholders_and_drops_empty_parentheses(): void {
		$this->assertSame(
			'Hola, quiero consultar por Cubierta MT60 (https://x.test/p/)',
			Config::message( 'Hola, quiero consultar por {product} ({url})', 'Cubierta MT60', 'https://x.test/p/' )
		);
		$this->assertSame( 'Hola, quiero consultar por', Config::message( 'Hola, quiero consultar por {product} ({url})', '', '' ) );
	}

	public function test_link_needs_a_valid_number_and_encodes_the_text(): void {
		$this->assertSame( '', Config::link( '12', 'Hola' ) );
		$this->assertSame( 'https://wa.me/5491112345678?text=Hola%20Motored', Config::link( '+54 9 11 1234-5678', 'Hola Motored' ) );
		$this->assertSame( 'https://wa.me/5491112345678', Config::link( '5491112345678', '' ) );
	}
}
