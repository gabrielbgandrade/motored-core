<?php
/**
 * Shared Analytics results for the dashboard summary and chart.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Admin\Ui;
use Motored\Core\Integration\WooCommerce\DashboardSales;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/** Historical cards never consume current status or inventory counts. */
final class DashboardHistory {

	/**
	 * Net revenue per parent order.
	 *
	 * @param float $net    Analytics net revenue.
	 * @param int   $orders Parent orders.
	 */
	public static function average( float $net, int $orders ): ?float {
		return $orders > 0 ? $net / $orders : null;
	}

	/**
	 * A nonpositive base does not support a meaningful growth rate.
	 *
	 * @param float|null $current  Current value.
	 * @param float|null $previous Comparison value.
	 */
	public static function change( ?float $current, ?float $previous ): ?float {
		return null !== $current && null !== $previous && $previous > 0 ? 100 * ( $current - $previous ) / $previous : null;
	}

	/**
	 * Plain text works in SVG titles too.
	 *
	 * @param float $value Store-currency amount.
	 */
	public static function money( float $value ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $value ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/** Render both cards from one report, fetching comparison only for the summary. */
	public static function render(): void {
		$summary  = Config::on( 'show_summary' );
		$trend    = Config::on( 'show_trend' );
		$products = Config::on( 'show_bestsellers' );
		// phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce report capability.
		if ( ! ( $summary || $trend || $products ) || ! current_user_can( 'view_woocommerce_reports' ) || ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$default = Options::get( Config::OPTION_KEY, 'dashboard_period' );
		$default = is_string( $default ) && isset( DashboardPeriod::presets()[ $default ] ) ? $default : 'last7';
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only dashboard filters.
		$key  = isset( $_GET['motored_period'] ) && is_string( $_GET['motored_period'] ) ? sanitize_key( wp_unslash( $_GET['motored_period'] ) ) : $default;
		$from = isset( $_GET['motored_from'] ) && is_string( $_GET['motored_from'] ) ? sanitize_text_field( wp_unslash( $_GET['motored_from'] ) ) : '';
		$to   = isset( $_GET['motored_to'] ) && is_string( $_GET['motored_to'] ) ? sanitize_text_field( wp_unslash( $_GET['motored_to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$now    = current_datetime();
		$period = DashboardPeriod::resolve( $now, $key, $from, $to );
		self::selector( $period, $now->format( 'Y-m-d' ) );
		if ( ! $period ) {
			echo '<p role="alert">' . esc_html__( 'Choose a valid period of up to 90 days ending no later than today.', 'motored-core' ) . '</p>';
			return;
		}
		echo '<p class="motored-admin-range"><strong>' . esc_html( $period->label() ) . '</strong> · ' . esc_html( wp_timezone_string() ) . ' · ';
		echo esc_html__( 'WooCommerce Analytics may lag behind orders. Check synchronization before interpreting empty periods.', 'motored-core' ) . '</p>';
		$sales = new DashboardSales();
		if ( $summary || $trend ) {
			self::overview( $sales, $period, $summary, $trend );
		}
		if ( $products ) {
			Ui::box_open();
			echo '<h3>' . esc_html__( 'Best-selling products', 'motored-core' ) . '</h3>';
			try {
				$ranking = $sales->best_sellers( $period->start, $period->end );
				if ( $ranking ) {
					self::ranking( $ranking );
				} else {
					echo '<p>' . esc_html__( 'No products with positive net units in this period.', 'motored-core' ) . '</p>';
					if ( in_array( $period->key, array( 'today', 'yesterday', 'last7', 'month' ), true ) ) {
						echo '<a href="' . esc_url( admin_url( 'index.php?motored_period=last30' ) ) . '">' . esc_html__( 'View the last 30 days', 'motored-core' ) . '</a>';
					}
				}
			} catch ( \Throwable ) {
				echo '<p>' . esc_html__( 'Data unavailable. Try again later.', 'motored-core' ) . '</p>';
			}
			Ui::box_close();
		}
	}

	/**
	 * Resolve current names and edit permissions outside the numeric report cache.
	 *
	 * @param list<array{id:int,units:int,net:float}> $products Top five by quantity.
	 */
	private static function ranking( array $products ): void {
		echo '<p class="description">' . esc_html__( 'Top 5 by net units, using the creation dates in the WooCommerce product report.', 'motored-core' ) . '</p>';
		echo '<div class="motored-admin-ranking">';
		Ui::table_open( true );
		Ui::table_head(
			array(
				__( 'Product', 'motored-core' )   => '',
				__( 'Net units', 'motored-core' ) => '',
				__( 'Net sales', 'motored-core' ) => '',
			)
		);
		echo '<tbody>';
		foreach ( $products as $product ) {
			$id   = $product['id'];
			$name = '#' . $id;
			$link = '';
			if ( 'product' === get_post_type( $id ) && current_user_can( 'read_post', $id ) ) {
				$title = get_the_title( $id );
				$name  = '' !== $title ? $title : $name;
				$link  = get_edit_post_link( $id, 'raw' );
			}
			echo '<tr><td>';
			if ( $link ) {
				echo '<a href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a>';
			} else {
				echo esc_html( $name );
			}
			echo '</td><td>' . esc_html( number_format_i18n( $product['units'] ) ) . '</td><td>' . esc_html( self::money( $product['net'] ) ) . '</td></tr>';
		}
		echo '</tbody>';
		Ui::table_close();
		echo '</div>';
	}

	/**
	 * Order summary and chart share the same data.
	 *
	 * @param DashboardSales  $sales   Per-render adapter.
	 * @param DashboardPeriod $period  Selected window.
	 * @param bool            $summary Show summary.
	 * @param bool            $trend   Show chart.
	 */
	private static function overview( DashboardSales $sales, DashboardPeriod $period, bool $summary, bool $trend ): void {
		try {
			$data = $sales->report( $period->start, $period->end );
		} catch ( \Throwable $error ) {
			echo '<p>' . esc_html__( 'Analytics unavailable. Check report permissions and historical data synchronization.', 'motored-core' ) . '</p>';
			return;
		}
		if ( $summary ) {
			$compare = $period->comparison();
			try {
				$prior = $sales->report( $compare->start, $compare->end );
			} catch ( \Throwable $error ) {
				$prior = null;
			}
			echo '<h3>' . esc_html__( 'Commercial summary', 'motored-core' ) . '</h3>';
			echo '<p>' . esc_html( $prior ? __( 'Compared with:', 'motored-core' ) . ' ' . $compare->label() : __( 'Comparison unavailable.', 'motored-core' ) ) . '</p>';
			echo '<div class="motored-admin-metrics">';
			self::metric( __( 'Net sales', 'motored-core' ), $data['net'], $prior['net'] ?? null );
			self::metric( __( 'Orders', 'motored-core' ), $data['orders'], $prior['orders'] ?? null, false );
			self::metric( __( 'Average order value', 'motored-core' ), self::average( $data['net'], $data['orders'] ), $prior ? self::average( $prior['net'], $prior['orders'] ) : null );
			echo '</div>';
			echo '<p class="description">' . esc_html__( 'Average order value here is net sales after refunds divided by orders. Analytics calculates its average before refunds.', 'motored-core' ) . '</p>';
		}
		if ( $trend ) {
			self::chart( $data['daily'] );
		}
	}

	/**
	 * Read-only GET form, never a settings change.
	 *
	 * @param DashboardPeriod|null $period Validated period.
	 * @param string               $today  Last valid day.
	 */
	private static function selector( ?DashboardPeriod $period, string $today ): void {
		echo '<form class="motored-admin-filter" method="get" action="' . esc_url( admin_url( 'index.php' ) ) . '">';
		echo '<label>' . esc_html__( 'Sales period', 'motored-core' ) . '<select name="motored_period">';
		foreach ( DashboardPeriod::presets() + array( 'custom' => __( 'Custom date range', 'motored-core' ) ) as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '" ' . selected( $period->key ?? 'custom', $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></label>';
		foreach ( array(
			'from' => __( 'From', 'motored-core' ),
			'to'   => __( 'To', 'motored-core' ),
		) as $key => $label ) {
			$date = 'from' === $key ? $period?->start : $period?->end;
			echo '<label class="motored-admin-custom">' . esc_html( $label ) . '<input type="date" name="motored_' . esc_attr( $key ) . '" max="' . esc_attr( $today ) . '" value="' . esc_attr( $date?->format( 'Y-m-d' ) ?? '' ) . '"></label>';
		}
		echo '<button class="button button-primary" type="submit">' . esc_html__( 'Apply', 'motored-core' ) . '</button></form>';
	}

	/**
	 * Render one summary card.
	 *
	 * @param string     $label    Label.
	 * @param float|null $value    Current.
	 * @param float|null $previous Prior.
	 * @param bool       $money    Currency rather than count.
	 */
	private static function metric( string $label, ?float $value, ?float $previous, bool $money = true ): void {
		$delta = self::change( $value, $previous );
		$text  = null === $value ? '—' : ( $money ? self::money( $value ) : number_format_i18n( $value ) );
		$rate  = null === $delta ? __( 'No comparable base', 'motored-core' ) : ( $delta > 0 ? '+' : '' ) . number_format_i18n( $delta, 1 ) . '%';
		Ui::box_open();
		echo esc_html( $label ) . '<strong>' . esc_html( $text ) . '</strong><span>' . esc_html( $rate ) . '</span>';
		Ui::box_close();
	}

	/**
	 * Positive and negative bars share a visible zero line. The table carries exact values.
	 *
	 * @param array<string,float> $daily Day => net revenue.
	 */
	private static function chart( array $daily ): void {
		if ( ! $daily ) {
			return;
		}
		Ui::box_open();
		echo '<h3>' . esc_html__( 'Sales trend', 'motored-core' ) . '</h3>';
		$min  = min( 0.0, min( $daily ) );
		$max  = max( 0.0, max( $daily ) );
		$step = 900 / count( $daily );
		$zero = $max > $min ? 160 * $max / ( $max - $min ) : 160;
		$days = array();
		foreach ( $daily as $day => $value ) {
			$date   = new \DateTimeImmutable( $day, wp_timezone() );
			$days[] = array( wp_date( (string) get_option( 'date_format' ), $date->getTimestamp() ), self::money( $value ), $value );
		}
		if ( $max === $min ) {
			echo '<p>' . esc_html__( 'No net sales recorded for this period.', 'motored-core' ) . '</p>';
		} else {
			echo '<div class="motored-admin-axis"><span>' . esc_html( self::money( $max ) ) . '</span><span>' . esc_html( self::money( $min ) ) . '</span></div>';
			echo '<svg class="motored-admin-chart" viewBox="0 -2 900 164" preserveAspectRatio="none" aria-hidden="true" focusable="false">';
			echo '<line x1="0" x2="900" y1="' . esc_attr( (string) $zero ) . '" y2="' . esc_attr( (string) $zero ) . '" stroke="currentColor"/>';
			foreach ( $days as $i => [ $date, $money, $value ] ) {
				$height = 160 * abs( $value ) / ( $max - $min );
				$width  = min( 48, 0.78 * $step );
				printf(
					'<rect x="%s" y="%s" width="%s" height="%s"><title>%s</title></rect>',
					esc_attr( (string) ( ( $i + 0.5 ) * $step - $width / 2 ) ),
					esc_attr( (string) ( $value > 0 ? $zero - $height : $zero ) ),
					esc_attr( (string) $width ),
					esc_attr( (string) $height ),
					esc_html( $date . ': ' . $money )
				);
			}
			echo '</svg><div class="motored-admin-axis"><span>' . esc_html( (string) $days[0][0] ) . '</span><span>' . esc_html( (string) $days[ count( $days ) - 1 ][0] ) . '</span></div>';
		}
		echo '<details><summary>' . esc_html__( 'Daily net sales', 'motored-core' ) . '</summary>';
		Ui::table_open( true );
		Ui::table_head(
			array(
				__( 'Date', 'motored-core' )      => '',
				__( 'Net sales', 'motored-core' ) => '',
			)
		);
		echo '<tbody>';
		foreach ( $days as [ $date, $money ] ) {
			echo '<tr><td>' . esc_html( (string) $date ) . '</td><td>' . esc_html( $money ) . '</td></tr>';
		}
		echo '</tbody>';
		Ui::table_close();
		echo '</details>';
		Ui::box_close();
	}
}
