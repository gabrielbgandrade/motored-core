<?php
/**
 * Native dashboard overview.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\AdminExperience;

use Motored\Core\Admin\Ui;

defined( 'ABSPATH' ) || exit;

/** Hide unauthorized sections entirely; isolate source failures per card. */
final class DashboardView {

	/** Runs only on the initial admin screen. */
	public static function render(): void {
		if ( ! Dashboard::active() ) {
			return;
		}
		echo '<section class="motored-admin-overview" aria-labelledby="motored-overview"><h2 id="motored-overview">' . esc_html__( 'Motored dashboard', 'motored-core' ) . '</h2>';
		self::section( array( DashboardHistory::class, 'render' ) );
		$orders    = DashboardOperations::orders_allowed();
		$statuses  = $orders && Config::on( 'show_statuses' );
		$inventory = Config::on( 'show_inventory' ) && DashboardOperations::inventory_allowed();
		$recent    = $orders && Config::on( 'show_recent' );
		if ( $statuses || $inventory || $recent ) {
			echo '<h3>' . esc_html__( 'Current activity', 'motored-core' ) . '</h3><p>' . esc_html__( 'Current status across all dates, regardless of the sales period.', 'motored-core' ) . '</p>';
			echo '<div class="motored-admin-panels">';
			if ( $statuses ) {
				self::section( self::statuses( ... ), __( 'Order status', 'motored-core' ) );
			}
			if ( $inventory ) {
				self::section( self::inventory( ... ), __( 'Inventory status', 'motored-core' ) );
			}
			echo '</div>';
			if ( $recent ) {
				self::section( self::recent( ... ), __( 'Recent orders', 'motored-core' ) );
			}
		}
		if ( Config::on( 'show_shortcuts' ) ) {
			self::section( self::shortcuts( ... ), __( 'Quick links', 'motored-core' ) );
		}
		/** Internal v1 extension point; each module must enforce its own capability before fetching data. */
		do_action( 'motored_admin_dashboard_sections_v1' );
		echo '</section>';
	}

	/**
	 * Discard partial markup on failure.
	 *
	 * @param callable $render Body.
	 * @param string   $title Optional card title.
	 */
	private static function section( callable $render, string $title = '' ): void {
		if ( '' !== $title ) {
			Ui::box_open();
			echo '<h4>' . esc_html( $title ) . '</h4>';
		}
		ob_start();
		try {
			$render();
			ob_end_flush();
		} catch ( \Throwable ) {
			ob_end_clean();
			echo '<p>' . esc_html__( 'Data unavailable. Try again later.', 'motored-core' ) . '</p>';
		}
		if ( '' !== $title ) {
			Ui::box_close();
		}
	}

	/** Registered order statuses, including extension statuses. */
	private static function statuses(): void {
		echo '<ul>';
		foreach ( DashboardOperations::statuses() as $slug => $count ) {
			self::row( wc_get_order_status_name( $slug ), $count, DashboardOperations::orders_url( $slug ) );
		}
		echo '</ul>';
	}

	/** Published parent counts and a separate Analytics alert. */
	private static function inventory(): void {
		$values = DashboardOperations::inventory();
		$url    = admin_url( 'edit.php?post_type=product&post_status=publish' );
		echo '<ul>';
		self::row( __( 'Published products', 'motored-core' ), $values['published'], $url );
		self::row( __( 'Out of stock', 'motored-core' ), $values['outofstock'], add_query_arg( 'stock_status', 'outofstock', $url ) );
		self::row( __( 'On backorder', 'motored-core' ), $values['onbackorder'], add_query_arg( 'stock_status', 'onbackorder', $url ) );
		self::row( __( 'Low stock (including variations)', 'motored-core' ), $values['lowstock'], null === $values['lowstock'] ? '' : admin_url( 'admin.php?page=wc-admin&path=/analytics/stock&type=lowstock' ) );
		echo '</ul><p class="description">' . esc_html__( 'Published products count once. The out-of-stock list also finds sold-out variations. Low stock includes private items and variations tracked by Analytics.', 'motored-core' ) . '</p>';
	}

	/**
	 * Render a linked count or an explicit unavailable state.
	 *
	 * @param string   $label Label.
	 * @param int|null $count Count.
	 * @param string   $url   Native screen.
	 */
	private static function row( string $label, ?int $count, string $url ): void {
		echo '<li>';
		if ( '' !== $url ) {
			echo '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
		} else {
			echo esc_html( $label );
		}
		echo '<strong>' . esc_html( null === $count ? __( 'Unavailable', 'motored-core' ) : number_format_i18n( $count ) ) . '</strong></li>';
	}

	/** No customer contact details. Order totals use each order's currency. */
	private static function recent(): void {
		$orders = DashboardOperations::recent();
		if ( $orders ) {
			Ui::table_open();
			Ui::table_head(
				array(
					__( 'Order', 'motored-core' )    => '',
					__( 'Date', 'motored-core' )     => '',
					__( 'Status', 'motored-core' )   => '',
					__( 'Customer', 'motored-core' ) => '',
					__( 'Total', 'motored-core' )    => '',
				)
			);
			echo '<tbody>';
			foreach ( $orders as $order ) {
				$date = $order->get_date_created();
				echo '<tr><td><a href="' . esc_url( $order->get_edit_order_url() ) . '">#' . esc_html( $order->get_order_number() ) . '</a></td>';
				echo '<td>' . esc_html( $date ? wc_format_datetime( $date, (string) get_option( 'date_format' ) ) : '—' ) . '</td>';
				echo '<td>' . esc_html( wc_get_order_status_name( $order->get_status() ) ) . '</td>';
				echo '<td>' . esc_html( $order->get_formatted_billing_full_name() ) . '</td>';
				echo '<td>' . wp_kses_post( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) . '</td></tr>';
			}
			echo '</tbody>';
			Ui::table_close();
		} else {
			echo '<p>' . esc_html__( 'No recent orders to show.', 'motored-core' ) . '</p>';
		}
		echo '<a href="' . esc_url( DashboardOperations::orders_url() ) . '">' . esc_html__( 'View all orders', 'motored-core' ) . '</a>';
	}

	/** Prefer registered menu destinations and honor explicit visibility settings. */
	private static function shortcuts(): void {
		global $submenu;
		$links    = array();
		$usermenu = Config::applies( 'customize_menu' );
		$products = get_post_type_object( 'product' );
		if ( $products && current_user_can( $products->cap->edit_posts ) && ! ( $usermenu && Config::on( 'hide_menu_products' ) ) ) {
			if ( current_user_can( $products->cap->create_posts ) ) {
				$links[ __( 'Create product', 'motored-core' ) ] = admin_url( 'post-new.php?post_type=product' );
			}
			$links[ __( 'Manage products', 'motored-core' ) ] = admin_url( 'edit.php?post_type=product' );
			foreach ( $submenu['edit.php?post_type=product'] ?? array() as $entry ) {
				if ( 'product-reviews' === ( $entry[2] ?? '' ) && current_user_can( $entry[1] ) ) {
					$links[ __( 'View reviews', 'motored-core' ) ] = admin_url( 'edit.php?post_type=product&page=product-reviews' );
				}
			}
		}
		if ( DashboardOperations::orders_allowed() && ! ( $usermenu && Config::on( 'hide_menu_woocommerce' ) ) ) {
			$links[ __( 'View orders', 'motored-core' ) ] = DashboardOperations::orders_url();
		}
		if ( DashboardOperations::inventory_allowed() && ! ( $usermenu && Config::on( 'hide_menu_analytics' ) ) && 'yes' === get_option( 'woocommerce_analytics_enabled', 'yes' ) && 'yes' === get_option( 'woocommerce_manage_stock' ) ) {
			$links[ __( 'Manage inventory', 'motored-core' ) ] = admin_url( 'admin.php?page=wc-admin&path=/analytics/stock' );
		}
		if ( wc_get_page_id( 'shop' ) > 0 ) {
			$links[ __( 'View store', 'motored-core' ) ] = wc_get_page_permalink( 'shop' );
		}
		/** Internal v1: translated label => URL; contributors check their own capabilities. */
		$links = apply_filters( 'motored_admin_dashboard_links_v1', $links );
		echo '<div class="motored-admin-links">';
		foreach ( (array) $links as $label => $url ) {
			if ( is_string( $label ) && is_string( $url ) && '' !== esc_url( $url ) ) {
				echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		echo '</div>';
	}
}
