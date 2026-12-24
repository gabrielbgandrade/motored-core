<?php
/**
 * Newsletter Config.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Support\Options;
defined( 'ABSPATH' ) || exit;

/** The settings tab is the sole intake switch. */
final class Config {
	/** Current capture state. */
	public static function enabled(): bool {
		return 'yes' === Options::get( 'newsletter', 'enabled', 'yes' );
	}
	/** Settings for WooCommerce.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function settings(): array {
		return array(
			array(
				'title' => __( 'Newsletter', 'motored-core' ),
				'type'  => 'title',
				'id'    => 'motored_newsletter_section',
			),
			array(
				'title'    => __( 'Newsletter', 'motored-core' ),
				'desc'     => __( 'Accept signups and send confirmation emails', 'motored-core' ),
				'type'     => 'checkbox',
				'id'       => 'motored_newsletter[enabled]',
				'default'  => 'yes',
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_newsletter_section',
			),
		);
	}
}
