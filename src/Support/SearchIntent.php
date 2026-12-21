<?php
/**
 * What a shopper's free text asks for beyond its words: riding style synonyms and filler words.
 *
 * @package Motored\Core
 */

declare(strict_types=1);

namespace Motored\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Pure query reader shared by the catalog search, the finder endpoint and (through client_config()) the finder script.
 *
 * "cubierta royal enfield interceptor con tacos" reads as the motorcycle "royal enfield interceptor" plus the
 * knobby riding style; "mixtas", "doble propósito" and "doble terreno" are one style (dual purpose, pa_uso `trail`).
 * "sin cámara" / "con cámara" become a tube intent instead of the bare word "camara", which both kinds contain.
 */
final class SearchIntent {

	public const USAGE_DUAL   = 'dual';
	public const USAGE_KNOBBY = 'knobby';

	/**
	 * Riding style keyword or phrase (normalized) => intent. Words that also name motorcycles ("adventure",
	 * "trail", "enduro", "cross") stay out: they are matched as plain words against bikes and tire specs.
	 *
	 * @var array<string,string>
	 */
	private const USAGE_PHRASES = array(
		'doble proposito' => self::USAGE_DUAL,
		'doble terreno'   => self::USAGE_DUAL,
		'doble uso'       => self::USAGE_DUAL,
		'dual sport'      => self::USAGE_DUAL,
		'dual purpose'    => self::USAGE_DUAL,
		'on off'          => self::USAGE_DUAL,
		'onoff'           => self::USAGE_DUAL,
		'mixta'           => self::USAGE_DUAL,
		'mixtas'          => self::USAGE_DUAL,
		'mixto'           => self::USAGE_DUAL,
		'mixtos'          => self::USAGE_DUAL,
		'taco'            => self::USAGE_KNOBBY,
		'tacos'           => self::USAGE_KNOBBY,
		'taquera'         => self::USAGE_KNOBBY,
		'taqueras'        => self::USAGE_KNOBBY,
		'taquero'         => self::USAGE_KNOBBY,
		'taqueros'        => self::USAGE_KNOBBY,
		'taqueada'        => self::USAGE_KNOBBY,
		'taqueadas'       => self::USAGE_KNOBBY,
		'taqueado'        => self::USAGE_KNOBBY,
		'taqueados'       => self::USAGE_KNOBBY,
		'tacuda'          => self::USAGE_KNOBBY,
		'tacudas'         => self::USAGE_KNOBBY,
	);

	/**
	 * Fixed pa_uso slugs each intent accepts (see AttributeInstaller::fixed_term_sets()).
	 *
	 * @var array<string,list<string>>
	 */
	public const USAGE_SLUGS = array(
		self::USAGE_DUAL   => array( 'trail' ),
		self::USAGE_KNOBBY => array( 'trail', 'enduro', 'cross' ),
	);

	/**
	 * Tube phrase (normalized) => pa_tubo intent (`tl` tubeless, `tt` tube type).
	 *
	 * @var array<string,string>
	 */
	private const TUBE_PHRASES = array(
		'sin camara' => 'tl',
		'con camara' => 'tt',
	);

	/**
	 * Words that carry no motorcycle name: tire nouns, connectors and shopping verbs. Removed before matching a
	 * motorcycle, never from the product search (it has its own stop words).
	 *
	 * @var list<string>
	 */
	public const NOISE_WORDS = array(
		'cubierta',
		'cubiertas',
		'neumatico',
		'neumaticos',
		'goma',
		'gomas',
		'llanta',
		'llantas',
		'rueda',
		'ruedas',
		'moto',
		'motos',
		'modelo',
		'ano',
		'motocicleta',
		'motocicletas',
		'para',
		'de',
		'del',
		'con',
		'sin',
		'la',
		'el',
		'los',
		'las',
		'mi',
		'un',
		'una',
		'y',
		'o',
		'e',
		'en',
		'busco',
		'quiero',
		'necesito',
		'precio',
		'precios',
		'comprar',
		'venta',
		'delantera',
		'delantero',
		'trasera',
		'trasero',
		'kit',
		'juego',
		'par',
	);

	/**
	 * Reads riding style and tube intents and returns the normalized text without them.
	 *
	 * @param string $raw Raw user query.
	 * @return array{text:string,usage:string,usage_slugs:list<string>,tube:string}
	 */
	public static function parse( string $raw ): array {
		// "on/off", "on-off": one separator between letters reads as a space.
		$text  = (string) preg_replace( '/(?<=[a-z])[\/\-](?=[a-z])/', ' ', SearchText::normalize( $raw ) );
		$usage = '';
		foreach ( self::by_length( self::USAGE_PHRASES ) as $phrase => $intent ) {
			$cut = self::cut( $text, $phrase );
			if ( null !== $cut ) {
				$text  = $cut;
				$usage = self::USAGE_KNOBBY === $usage ? $usage : $intent; // Knobby is the wider style: it wins.
			}
		}
		$tube = '';
		foreach ( self::TUBE_PHRASES as $phrase => $intent ) {
			$cut = self::cut( $text, $phrase );
			if ( null !== $cut ) {
				$text = $cut;
				$tube = $intent;
			}
		}
		return array(
			'text'        => trim( (string) preg_replace( '/\s+/', ' ', $text ) ),
			'usage'       => $usage,
			'usage_slugs' => '' !== $usage ? self::USAGE_SLUGS[ $usage ] : array(),
			'tube'        => $tube,
		);
	}

	/**
	 * The words of a query that can name a motorcycle: intents and filler removed ('' when nothing is left).
	 *
	 * @param string $raw Raw user query.
	 */
	public static function bike_text( string $raw ): string {
		$noise = array_flip( self::NOISE_WORDS );
		$words = array();
		// Keep the year for the choice step, outside the family name. Preserve "sin ABS" as a variant.
		$text  = (string) preg_replace( '/(\d)-?abs\b/', '$1 abs', self::parse( $raw )['text'] );
		$parts = explode( ' ', $text );
		foreach ( $parts as $i => $word ) {
			if ( preg_match( '/^(?:19|20)\d{2}$/', $word ) ) {
				continue;
			}
			if ( ( 'sin' === $word && 'abs' === ( $parts[ $i + 1 ] ?? '' ) ) || ( '' !== $word && ! isset( $noise[ $word ] ) ) ) {
				$words[] = $word;
			}
		}
		return implode( ' ', $words );
	}

	/**
	 * A model alias may name ABS even on versions explicitly marked "Sin ABS".
	 *
	 * @param string $text Motorcycle query or published version label.
	 */
	public static function abs_variant( string $text ): string {
		return preg_match( '/(?:\b|(?<=\d))(sin\s+)?abs\b/i', $text, $match ) ? ( empty( $match[1] ) ? 'abs' : 'sin abs' ) : '';
	}

	/**
	 * Whether a tire's pa_uso slugs satisfy a riding style intent ('' = no intent, always true).
	 *
	 * @param string   $usage Intent key.
	 * @param string[] $slugs The tire's pa_uso slugs.
	 */
	public static function usage_matches( string $usage, array $slugs ): bool {
		if ( '' === $usage ) {
			return true;
		}
		return (bool) array_intersect( self::USAGE_SLUGS[ $usage ] ?? array(), $slugs );
	}

	/**
	 * Whether a tire's pa_tubo slugs satisfy a tube intent ('' = no intent; `tl-tt` serves both).
	 *
	 * @param string   $tube  Intent: '', 'tl' or 'tt'.
	 * @param string[] $slugs The tire's pa_tubo slugs.
	 */
	public static function tube_matches( string $tube, array $slugs ): bool {
		return '' === $tube || in_array( $tube, $slugs, true ) || in_array( 'tl-tt', $slugs, true );
	}

	/**
	 * The same vocabulary for the finder script (it reads queries the same way while typing).
	 *
	 * @return array{noise:list<string>,usage:array<string,string>,tube:list<string>}
	 */
	public static function client_config(): array {
		return array(
			'noise' => self::NOISE_WORDS,
			'usage' => self::by_length( self::USAGE_PHRASES ),
			'tube'  => array_keys( self::TUBE_PHRASES ),
		);
	}

	/**
	 * Removes every whole-word occurrence of a phrase; null when it does not occur.
	 *
	 * @param string $text   Normalized text.
	 * @param string $phrase Normalized phrase.
	 */
	private static function cut( string $text, string $phrase ): ?string {
		if ( ! str_contains( $text, $phrase ) ) {
			return null;
		}
		$count = 0;
		$out   = (string) preg_replace( '/(?<![a-z0-9])' . preg_quote( $phrase, '/' ) . '(?![a-z0-9])/', ' ', $text, -1, $count );
		return $count > 0 ? $out : null;
	}

	/**
	 * Longest phrases first, so "doble proposito" is read before a shorter phrase inside it.
	 *
	 * @param array<string,string> $phrases Phrase => intent.
	 * @return array<string,string>
	 */
	private static function by_length( array $phrases ): array {
		uksort(
			$phrases,
			static function ( string $a, string $b ): int {
				$cmp = strlen( $b ) <=> strlen( $a );
				return 0 !== $cmp ? $cmp : strcmp( $a, $b );
			}
		);
		return $phrases;
	}
}
