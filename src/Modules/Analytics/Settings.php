<?php
/**
 * WooCommerce settings for the Umami integration.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Analytics;

use Motored\Core\Admin\Ui;
use Motored\Core\Integration\Umami;
use Motored\Core\Support\Cache;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Runtime settings and explicit, read-only connectivity diagnostic.
 */
final class Settings {

	/**
	 * Settings defaults.
	 *
	 * @var array<string,string>
	 */
	public const DEFAULTS = array(
		'enabled'        => 'no',
		'website_id'     => '',
		'base_url'       => '',
		'script_url'     => '',
		'pageviews'      => 'yes',
		'custom_events'  => 'no',
		'ecommerce'      => 'no',
		'revenue'        => 'no',
		'search'         => 'no',
		'filters'        => 'no',
		'contact'        => 'no',
		'performance'    => 'no',
		'modules'        => 'no',
		'diagnostics'    => 'no',
		'respect_dnt'    => 'yes',
		'respect_gpc'    => 'yes',
		'domains'        => '',
		'nonproduction'  => 'no',
		'excluded_roles' => 'administrator,shop_manager,editor,author,contributor',
		'preserve_utm'   => 'no',
	);

	/**
	 * Read and normalize known fields. Invalid privacy switches fail in the restrictive direction.
	 *
	 * @return array<string,string>
	 */
	public static function get(): array {
		$saved  = Options::all( AnalyticsModule::ID );
		$result = self::DEFAULTS;
		foreach ( self::DEFAULTS as $key => $default ) {
			$value = $saved[ $key ] ?? $default;
			if ( 'excluded_roles' === $key && ( is_array( $value ) || is_string( $value ) ) ) {
				$result[ $key ] = implode( ',', self::role_ids( $value ) );
			} elseif ( 'yes' === $default || 'no' === $default ) {
				$result[ $key ] = in_array( $value, array( 'yes', 'no' ), true ) ? $value : $default;
			} elseif ( is_string( $value ) ) {
				$result[ $key ] = trim( $value );
			}
		}
		return $result;
	}

	/**
	 * Normalize current multiselect values and legacy comma-delimited role IDs.
	 *
	 * @param array<array-key,mixed>|string $value Saved role selection.
	 * @return list<string>
	 */
	private static function role_ids( array|string $value ): array {
		$roles = is_string( $value ) ? preg_split( '/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) : $value;
		$out   = array();
		foreach ( false === $roles ? array() : $roles as $role ) {
			if ( is_string( $role ) && preg_match( '/\A[a-z0-9_-]{1,100}\z/i', $role ) ) {
				$out[] = $role;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Validate the whole WooCommerce settings save atomically before writing the option.
	 *
	 * @param mixed $proposed Proposed option.
	 * @param mixed $old      Previous value.
	 * @return mixed
	 */
	public static function validate_save( mixed $proposed, mixed $old ): mixed {
		if ( ! current_user_can( 'manage_options' ) || ! is_array( $proposed ) ) {
			return $old;
		}
		$base   = is_string( $proposed['base_url'] ?? null ) ? trim( $proposed['base_url'] ) : '';
		$script = is_string( $proposed['script_url'] ?? null ) ? trim( $proposed['script_url'] ) : '';
		$id     = is_string( $proposed['website_id'] ?? null ) ? strtolower( trim( $proposed['website_id'] ) ) : '';
		if ( ( '' !== $id && ! Umami::website_id( $id ) ) ||
			( '' !== $base && '' === Umami::destination( $base ) ) ||
			( '' !== $script && ( '' === $base || '' === Umami::destination( $script ) ||
				wp_parse_url( Umami::destination( $script ), PHP_URL_HOST ) !== wp_parse_url( Umami::destination( $base ), PHP_URL_HOST ) ) ) ||
			( 'yes' === ( $proposed['enabled'] ?? 'no' ) && ( '' === $id || '' === $base ) ) ) {
			\WC_Admin_Settings::add_error( __( 'Analytics settings were not saved. Check the website ID, HTTPS base URL and optional same-origin script URL.', 'motored-core' ) );
			return $old;
		}

		$domains = is_string( $proposed['domains'] ?? null ) ? strtolower( trim( $proposed['domains'] ) ) : '';
		if ( '' !== $domains ) {
			$entered = preg_split( '/[\s,]+/', $domains, -1, PREG_SPLIT_NO_EMPTY );
			$allowed = Eligibility::domains( $domains );
			if ( false === $entered || array() === $allowed || array_diff( $entered, $allowed ) ) {
				\WC_Admin_Settings::add_error( __( 'Analytics settings were not saved. Enter exact storefront hostnames without schemes, ports or wildcards.', 'motored-core' ) );
				return $old;
			}
			$domains = implode( ',', $allowed );
		}
		$proposed['base_url']   = Umami::destination( $base );
		$proposed['script_url'] = Umami::destination( $script );
		$proposed['website_id'] = $id;
		$proposed['domains']    = $domains;
		if ( '' !== $base && ! self::separate_host( $proposed['base_url'], $domains ) ) {
			\WC_Admin_Settings::add_error( __( 'Analytics settings were not saved. Use an Umami hostname separate from every storefront hostname.', 'motored-core' ) );
			return $old;
		}
		$roles = $proposed['excluded_roles'] ?? self::DEFAULTS['excluded_roles'];
		if ( is_array( $roles ) || is_string( $roles ) ) {
			$proposed['excluded_roles'] = self::role_ids( $roles );
		}
		Cache::bump( 'analytics' );
		return $proposed;
	}

	/**
	 * Resolve valid public tracker coordinates. A custom script cannot change collector origin.
	 *
	 * @param array<string,string> $options Normalized options.
	 * @return array{website:string,base:string,script:string}|null
	 */
	public static function destination( array $options ): ?array {
		$website = strtolower( $options['website_id'] );
		$base    = Umami::destination( $options['base_url'] );
		if ( '' === $base || ! Umami::website_id( $website ) || ! self::separate_host( $base, $options['domains'] ) ) {
			return null;
		}
		$base   = rtrim( $base, '/' );
		$script = '' === $options['script_url'] ? $base . '/script.js' : Umami::destination( $options['script_url'] );
		if ( '' === $script || wp_parse_url( $script, PHP_URL_HOST ) !== wp_parse_url( $base, PHP_URL_HOST ) ) {
			return null;
		}
		return array(
			'website' => $website,
			'base'    => $base,
			'script'  => $script,
		);
	}

	/**
	 * The document's default referrer policy relies on a distinct collector origin. Compare explicit
	 * storefront aliases plus the home host: disabling tracking on home is not permission to use it.
	 *
	 * @param string $base    Normalized Umami URL.
	 * @param string $domains Configured storefront domains.
	 */
	private static function separate_host( string $base, string $domains ): bool {
		$host = wp_parse_url( $base, PHP_URL_HOST );
		return is_string( $host ) && ! in_array( $host, array_merge( Eligibility::domains( '' ), Eligibility::domains( $domains ) ), true );
	}

	/**
	 * WooCommerce settings fields.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function fields(): array {
		$labels = array(
			'enabled'       => __( 'Enable Analytics (Umami 2.18 or newer)', 'motored-core' ),
			'website_id'    => __( 'Umami website ID', 'motored-core' ),
			'base_url'      => __( 'Umami base URL (HTTPS)', 'motored-core' ),
			'script_url'    => __( 'Tracker script URL (optional, same Umami origin)', 'motored-core' ),
			'pageviews'     => __( 'Pageviews', 'motored-core' ),
			'custom_events' => __( 'Custom events', 'motored-core' ),
			'ecommerce'     => __( 'Ecommerce events', 'motored-core' ),
			'revenue'       => __( 'Revenue events', 'motored-core' ),
			'search'        => __( 'Search events', 'motored-core' ),
			'filters'       => __( 'Filter events', 'motored-core' ),
			'contact'       => __( 'Contact events', 'motored-core' ),
			'performance'   => __( 'Performance (I confirm Umami 3.2 or newer)', 'motored-core' ),
			'modules'       => __( 'Motored module events', 'motored-core' ),
			'diagnostics'   => __( 'Enable the Analytics configuration check', 'motored-core' ),
			'respect_dnt'   => __( 'Respect Do Not Track', 'motored-core' ),
			'respect_gpc'   => __( 'Respect Global Privacy Control', 'motored-core' ),
			'domains'       => __( 'Allowed storefront hosts (comma-separated, blank uses the site host)', 'motored-core' ),
			'nonproduction' => __( 'Allow tracking in non-production WordPress environments', 'motored-core' ),
			'preserve_utm'  => __( 'Keep validated UTM campaign parameters', 'motored-core' ),
		);
		$fields = array(
			array(
				'id'    => 'motored_analytics_title',
				'type'  => 'title',
				'title' => __( 'Analytics', 'motored-core' ),
				'desc'  => __( 'Use a trusted Umami installation. The plugin does not detect the installed Umami version. Purge any shared storefront page cache after changing these settings.', 'motored-core' ),
			),
		);
		foreach ( $labels as $key => $label ) {
			$default  = self::DEFAULTS[ $key ];
			$fields[] = array(
				'id'       => 'motored_analytics[' . $key . ']',
				'title'    => $label,
				'type'     => in_array( $default, array( 'yes', 'no' ), true ) ? 'checkbox' : 'text',
				'class'    => Ui::FIELD,
				'default'  => $default,
				'autoload' => false,
			);
		}
		$roles    = array_map( 'translate_user_role', wp_roles()->get_names() );
		$fields[] = array(
			'id'       => 'motored_analytics[excluded_roles]',
			'title'    => __( 'Excluded WordPress roles', 'motored-core' ),
			'desc'     => __( 'Clear the selection to allow all roles. Other privacy exclusions still apply.', 'motored-core' ),
			'type'     => 'multiselect',
			'options'  => $roles,
			'default'  => self::role_ids( self::DEFAULTS['excluded_roles'] ),
			'value'    => self::role_ids( self::get()['excluded_roles'] ),
			'class'    => Ui::FIELD . ' wc-enhanced-select',
			'autoload' => false,
		);
		$fields[] = array(
			'type' => 'motored_analytics_privacy_help',
		);
		$fields[] = array( 'type' => 'motored_analytics_diagnostic' );
		$fields[] = array(
			'id'   => 'motored_analytics_title',
			'type' => 'sectionend',
		);
		return $fields;
	}

	/**
	 * Explain how a consent manager may suppress tracking without an additional storefront UI.
	 */
	public static function render_privacy_help(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<tr><th scope="row">' . esc_html__( 'Manual opt-out', 'motored-core' ) . '</th><td>';
		Ui::box_open();
		echo '<p>' . esc_html__( 'Set the host-only cookie motored_analytics_privacy=off to opt out of browser and checkout tracking. Clear both this cookie and the Umami browser opt-out to opt back in.', 'motored-core' ) . '</p>';
		echo '<p>' . esc_html__( 'Browsers where an excluded role logs in or opens wp-admin get this cookie automatically for a year, so the team is not measured while logged out either.', 'motored-core' ) . '</p>';
		Ui::box_close();
		echo '</td></tr>';
	}

	/**
	 * Show locally computed status and an explicit nonce-protected check. Never sends an event.
	 */
	public static function render_diagnostic(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$options = self::get();
		$target  = self::destination( $options );
		$url     = admin_url( 'admin.php?page=wc-settings&tab=motored&section=analytics' );
		$state   = 'yes' === $options['enabled'] && null !== $target
			? __( 'Analytics is enabled.', 'motored-core' )
			: __( 'Analytics is not collecting.', 'motored-core' );

		echo '<tr><th scope="row">' . esc_html__( 'Analytics status', 'motored-core' ) . '</th><td>';
		Ui::box_open();
		echo '<p>' . esc_html( $state ) . '</p>';
		if ( null === $target ) {
			echo '<p>' . esc_html__( 'Enter a valid website ID, HTTPS base URL and, if set, a same-origin tracker script URL.', 'motored-core' ) . '</p>';
		} else {
			echo '<p><a href="' . esc_url( $target['base'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Open Umami dashboard', 'motored-core' ) . '</a></p>';
		}
		if ( 'yes' !== $options['diagnostics'] ) {
			Ui::box_close();
			echo '</td></tr>';
			return;
		}
		if ( null !== $target ) {
			echo '<p>' . esc_html__( 'Configuration is valid. The check only requests the tracker script; it does not send analytics data or verify the Umami version.', 'motored-core' ) . '</p>';
			echo '<a class="button" href="' . esc_url( wp_nonce_url( add_query_arg( 'motored_analytics_check', '1', $url ), 'motored_analytics_check' ) ) . '">' . esc_html__( 'Check tracker script', 'motored-core' ) . '</a>';

			if ( isset( $_GET['motored_analytics_check'], $_GET['_wpnonce'] ) &&
				is_string( $_GET['_wpnonce'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'motored_analytics_check' ) ) {
				echo '<p>' . ( Umami::script_available( $target['script'] )
					? esc_html__( 'Tracker script is reachable.', 'motored-core' )
					: esc_html__( 'Tracker script is not reachable via a safe HTTPS request.', 'motored-core' ) ) . '</p>';
			}
		}

		$enabled = array();
		foreach ( self::fields() as $field ) {
			if ( preg_match( '/^motored_analytics\[(pageviews|custom_events|ecommerce|revenue|search|filters|contact|performance|modules)\]$/', $field['id'] ?? '', $match ) &&
				'yes' === $options[ $match[1] ] ) {
				$enabled[] = $field['title'];
			}
		}
		echo '<p>' . esc_html__( 'Configured tracking groups:', 'motored-core' ) . ' ' .
			esc_html( $enabled ? implode( ', ', $enabled ) : __( 'None', 'motored-core' ) ) . '</p>';
		$integrations         = class_exists( Events::class ) && class_exists( WooCommerce::class ) && class_exists( Modules::class ) && class_exists( Transactions::class );
		$worker               = function_exists( 'as_enqueue_async_action' );
		$status               = class_exists( Transactions::class ) ? Transactions::diagnostic() : '';
		$integrations_message = $integrations
			? __( 'Analytics integrations are available.', 'motored-core' )
			: __( 'One or more Analytics integrations are unavailable.', 'motored-core' );
		$worker_message       = $worker
			? __( 'The asynchronous worker is available.', 'motored-core' )
			: __( 'The asynchronous worker is unavailable.', 'motored-core' );
		echo '<p>' . esc_html( $integrations_message ) . '</p>';
		echo '<p>' . esc_html( $worker_message ) . '</p>';
		$errors = array(
			'queue'           => __( 'Queue unavailable', 'motored-core' ),
			'storage'         => __( 'Worker storage unavailable', 'motored-core' ),
			'ambiguous'       => __( 'Delivery could not be confirmed', 'motored-core' ),
			'rejected'        => __( 'Collector rejected the event', 'motored-core' ),
			'retry_exhausted' => __( 'Retry limit reached', 'motored-core' ),
		);
		echo '<p>' . esc_html__( 'Last worker error:', 'motored-core' ) . ' ' . esc_html( $errors[ $status ] ?? __( 'None', 'motored-core' ) ) . '</p>';
		Ui::box_close();
		echo '</td></tr>';
	}
}
