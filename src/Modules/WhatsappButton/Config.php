<?php
/**
 * WhatsappButton configuration and link rules.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\WhatsappButton;

use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Reads option `motored_whatsapp_button` (autoload=false). Link rules are pure (unit tested).
 */
final class Config {

	public const OPTION_KEY = 'whatsapp_button';

	public const DEFAULTS = array(
		'enabled'          => 'no',
		'phone'            => '',
		'message'          => 'Hola Motored, tengo una consulta.',
		'product_message'  => 'Hola Motored, quiero consultar por {product} ({url})',
		'label'            => '¿Te ayudamos?',
		'position'         => 'right',
		'hide_on_checkout' => 'yes',
	);

	/**
	 * Fields of WooCommerce > Settings > Motored > WhatsApp button.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function settings(): array {
		return array(
			array(
				'title' => __( 'WhatsApp button', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'A floating button that opens a WhatsApp chat with the store. On product pages the message names the product.', 'motored-core' ),
				'id'    => 'motored_whatsapp_button_title',
			),
			array(
				'title'    => __( 'Show the button', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[enabled]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'WhatsApp number', 'motored-core' ),
				'desc_tip' => __( 'International format with country and area code, digits only (e.g. 5491112345678 for +54 9 11 1234-5678).', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[phone]',
				'type'     => 'text',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'    => __( 'Message', 'motored-core' ),
				'desc_tip' => __( 'Text the chat starts with on any page.', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[message]',
				'type'     => 'text',
				'default'  => self::DEFAULTS['message'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Message on product pages', 'motored-core' ),
				'desc_tip' => __( '{product} is replaced by the product name and {url} by its link.', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[product_message]',
				'type'     => 'text',
				'default'  => self::DEFAULTS['product_message'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Label', 'motored-core' ),
				'desc_tip' => __( 'Short text next to the icon on desktop (empty = icon only).', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[label]',
				'type'     => 'text',
				'default'  => self::DEFAULTS['label'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Position', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[position]',
				'type'     => 'select',
				'default'  => self::DEFAULTS['position'],
				'options'  => array(
					'right' => __( 'Bottom right', 'motored-core' ),
					'left'  => __( 'Bottom left', 'motored-core' ),
				),
				'autoload' => false,
			),
			array(
				'title'    => __( 'Hide on cart and checkout', 'motored-core' ),
				'desc'     => __( 'Keep the purchase steps free of distractions.', 'motored-core' ),
				'id'       => 'motored_whatsapp_button[hide_on_checkout]',
				'type'     => 'checkbox',
				'default'  => self::DEFAULTS['hide_on_checkout'],
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_whatsapp_button_title',
			),
		);
	}

	/**
	 * Option value as a trimmed string.
	 *
	 * @param string $key Key.
	 */
	public static function get( string $key ): string {
		$value = Options::get( self::OPTION_KEY, $key, self::DEFAULTS[ $key ] ?? '' );
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Whether a yes/no option is on.
	 *
	 * @param string $key Key.
	 */
	public static function on( string $key ): bool {
		return Options::is_enabled( self::OPTION_KEY, $key );
	}

	/**
	 * Digits of a phone number; '' when it cannot be a full international number (8-15 digits).
	 *
	 * @param string $raw Phone as typed ("+54 9 11 1234-5678").
	 */
	public static function phone_digits( string $raw ): string {
		$digits = (string) preg_replace( '/\D+/', '', $raw );
		$length = strlen( $digits );
		return $length >= 8 && $length <= 15 ? $digits : '';
	}

	/**
	 * The message with {product} and {url} filled (both '' outside product pages).
	 *
	 * @param string $template Message template.
	 * @param string $product  Product name.
	 * @param string $url      Product link.
	 */
	public static function message( string $template, string $product, string $url ): string {
		$text = strtr(
			$template,
			array(
				'{product}' => $product,
				'{url}'     => $url,
			)
		);
		$text = (string) preg_replace( '/\(\s*\)/', '', $text );
		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}

	/**
	 * Builds the wa.me link ('' without a valid number).
	 *
	 * @param string $phone   Raw phone.
	 * @param string $message Message.
	 */
	public static function link( string $phone, string $message ): string {
		$digits = self::phone_digits( $phone );
		if ( '' === $digits ) {
			return '';
		}
		return 'https://wa.me/' . $digits . ( '' !== $message ? '?text=' . rawurlencode( $message ) : '' );
	}
}
