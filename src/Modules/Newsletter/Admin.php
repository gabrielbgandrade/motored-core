<?php
/**
 * Newsletter Admin.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Newsletter;

use Motored\Core\Admin\Ui;
use Motored\Core\Modules\Newsletter\SubscriberRepository as Store;
defined( 'ABSPATH' ) || exit;

/** Native marketing submenu and POST actions. */
final class Admin {
	/** Register under the existing WooCommerce parent. */
	public static function register(): void {
		add_action(
			'admin_menu',
			static function () {
				$title = __( 'Newsletter', 'motored-core' );
				add_submenu_page( 'woocommerce-marketing', $title, $title, 'manage_woocommerce', 'motored-newsletter', array( self::class, 'screen' ) );
			}
		);
		add_filter(
			'motored_admin_experience_menu_items',
			static function ( $items ) {
				$items['newsletter'] = array(
					'slug'    => 'motored-newsletter',
					'parent'  => 'woocommerce-marketing',
					'group'   => 'commercial',
					'label'   => __( 'Newsletter', 'motored-core' ),
					'default' => 'no',
				);
				return $items;
			}
		);
		add_action( 'admin_post_motored_newsletter', array( self::class, 'handle' ) );
	}
	/** State labels.
	 *
	 * @return array<string,string>
	 */
	public static function labels(): array {
		return array(
			'subscribed'   => __( 'Subscribed', 'motored-core' ),
			'pending'      => __( 'Pending confirmation', 'motored-core' ),
			'unsubscribed' => __( 'Unsubscribed', 'motored-core' ),
		);
	}
	/** Shared permission gate. */
	private static function guard(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'Access denied.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
	}
	/** Base screen. */
	private static function url(): string {
		return admin_url( 'admin.php?page=motored-newsletter' );
	}
	/** Common POST form.
	 *
	 * @param int $id Subscriber or zero for CSV.
	 */
	private static function form( int $id ): void {
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post"><input type="hidden" name="action" value="motored_newsletter"><input type="hidden" name="subscriber" value="' . esc_attr( (string) $id ) . '">';
		echo '<input type="hidden" name="_wpnonce" value="' . esc_attr( wp_create_nonce( 'motored_newsletter_' . $id ) ) . '">';
	}
	/** Filtered list. */
	public static function screen(): void {
		self::guard();
		$labels = self::labels();
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filters.
		$query = map_deep( wp_unslash( $_GET ), 'sanitize_text_field' );
	// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$status = is_string( $query['state'] ?? null ) && isset( $labels[ $query['state'] ] ) ? $query['state'] : '';
		$search = is_string( $query['s'] ?? null ) ? $query['s'] : '';
		$sort   = is_string( $query['sort'] ?? null ) ? $query['sort'] : 'registered_at';
		$asc    = 'asc' === ( $query['dir'] ?? '' );
		$page   = max( 1, min( 10000000, (int) ( $query['paged'] ?? 1 ) ) );
		$counts = Store::counts( $search );
		$total  = $status ? ( $counts[ $status ] ?? 0 ) : array_sum( $counts );
		$url    = add_query_arg(
			array(
				'state' => $status,
				's'     => rawurlencode( $search ),
			),
			self::url()
		);
		echo '<div class="wrap"><h1>' . esc_html__( 'Newsletter', 'motored-core' ) . '</h1>';
		if ( isset( $query['result'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( 'ok' === $query['result'] ? __( 'Done.', 'motored-core' ) : __( 'Action unavailable. Check the status or try again later.', 'motored-core' ) ) . '</p></div>';
		}
		echo '<div class="motored-admin-metrics">';
		foreach ( $labels as $key => $label ) {
			Ui::box_open();
			echo esc_html( $label ) . '<strong>' . esc_html( number_format_i18n( $counts[ $key ] ?? 0 ) ) . '</strong>';
			Ui::box_close();
		}
		echo '</div>';
		echo '<p>';
		foreach ( array( '' => _x( 'All', 'Newsletter subscribers', 'motored-core' ) ) + $labels as $key => $label ) {
			echo $key ? ' | ' : '';
			if ( $key === $status ) {
				echo '<strong>' . esc_html( $label ) . '</strong>';
			} else {
						echo '<a href="' . esc_url( add_query_arg( 'state', $key, $url ) ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		echo '</p><div class="motored-admin-filter"><form class="motored-admin-filter" method="get"><input type="hidden" name="page" value="motored-newsletter"><input type="hidden" name="state" value="' . esc_attr( $status ) . '"><input type="search" size="32" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Search by email', 'motored-core' ) . '" aria-label="' . esc_attr__( 'Search by email', 'motored-core' ) . '"> <button class="button">' . esc_html__( 'Filter', 'motored-core' ) . '</button></form>';
		self::form( 0 );
		echo '<input type="hidden" name="state" value="' . esc_attr( $status ? $status : 'subscribed' ) . '"><input type="hidden" name="s" value="' . esc_attr( $search ) . '"><button class="button" name="operation" value="csv">' . esc_html__( 'Export CSV', 'motored-core' ) . ' · ' . esc_html( $labels[ $status ? $status : 'subscribed' ] ) . '</button></form></div>';
		Ui::table_open();
		echo '<thead><tr>';
		foreach ( array(
			'email'         => __( 'Email address', 'motored-core' ),
			'status'        => __( 'Status', 'motored-core' ),
			'source'        => __( 'Source', 'motored-core' ),
			'registered_at' => __( 'Registration date', 'motored-core' ),
			'confirmed_at'  => __( 'Confirmation date', 'motored-core' ),
			'actions'       => __( 'Actions', 'motored-core' ),
		) as $key => $label ) {
			echo '<th scope="col">';
			if ( in_array( $key, array( 'source', 'actions' ), true ) ) {
				echo esc_html( $label );
			} else {
				echo '<a href="' . esc_url(
					add_query_arg(
						array(
							'sort' => $key,
							'dir'  => $sort === $key && $asc ? 'desc' : 'asc',
						),
						$url
					)
				) . '">' . esc_html( $label ) . '</a>';
			}
				echo '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( Store::rows( $status, $search, $sort, $asc, ( $page - 1 ) * 25 ) as $row ) {
			$state = $row['status'];
			echo '<tr><td>' . esc_html( $row['email'] ) . '</td><td><span class="motored-table__badge">' . esc_html( $labels[ $state ] ) . '</span></td><td>' . esc_html( 'footer' === $row['source'] ? __( 'Footer', 'motored-core' ) : __( 'Shortcode', 'motored-core' ) ) . '</td>';
			foreach ( array( 'registered_at', 'confirmed_at' ) as $field ) {
				echo '<td>' . esc_html( $row[ $field ] ? get_date_from_gmt( $row[ $field ], 'd/m/Y H:i' ) : '—' ) . '</td>';
			}
			echo '<td>';
			self::form( (int) $row['id'] );
			if ( 'pending' === $state && Config::enabled() ) {
				echo '<button class="button button-small" name="operation" value="resend">' . esc_html__( 'Resend confirmation', 'motored-core' ) . '</button> ';
			}
			if ( 'unsubscribed' !== $state ) {
				echo '<button class="button button-small" name="operation" value="cancel">' . esc_html__( 'Unsubscribe', 'motored-core' ) . '</button> ';
			}
			echo '<details><summary>' . esc_html__( 'Delete', 'motored-core' ) . '</summary><button class="button-link-delete" name="operation" value="delete">' . esc_html__( 'Confirm permanent deletion', 'motored-core' ) . '</button></details></form></td></tr>';
		}
		echo '</tbody>';
		Ui::table_close();
		echo '<p>' . wp_kses_post(
			(string) paginate_links(
				array(
					'base'     => add_query_arg(
						array(
							'sort'  => $sort,
							'dir'   => $asc ? 'asc' : 'desc',
							'paged' => '%#%',
						),
						$url
					),
					'format'   => '',
					'total'    => (int) ceil( $total / 25 ),
					'current'  => $page,
					'add_args' => array(),
				)
			)
		) . '</p></div>';
	}
	/** Verify row-bound nonces before changes or export. */
	public static function handle(): void {
		self::guard();
		$id = isset( $_POST['subscriber'] ) ? absint( $_POST['subscriber'] ) : 0;
		check_admin_referer( 'motored_newsletter_' . $id );
		$op = isset( $_POST['operation'] ) ? sanitize_key( wp_unslash( $_POST['operation'] ) ) : '';
		if ( 'csv' === $op && ! $id ) {
			$state = isset( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
			self::csv( isset( self::labels()[ $state ] ) ? $state : 'subscribed', isset( $_POST['s'] ) ? sanitize_text_field( wp_unslash( $_POST['s'] ) ) : '' );
			exit;
		}
		$row = Store::find( $id );
		$ok  = $row && match ( $op ) {
			'delete'=>Store::delete( $id ),
			'cancel'=>Store::cancel( $id, (int) $row['generation'] ),
			'resend'=>Service::request( $row['email'], $row['source'], $id ),
			default=>false,
		};
		wp_safe_redirect( add_query_arg( 'result', $ok ? 'ok' : 'error', self::url() ) );
		exit;
	}
	/** Stream bounded batches.
	 *
	 * @param string $state Explicit state.
	 * @param string $search Email filter.
	 */
	private static function csv( string $state, string $search ): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="newsletter.csv"' );
		$out = fopen( 'php://output', 'w' );
		if ( ! $out ) {
			return;
		}
		fputcsv( $out, array( 'email', 'status', 'source', 'registered_at_utc', 'confirmed_at_utc' ), ',', '"', '' );
		for ( $offset = 0;;$offset += 25 ) {
			$rows = Store::rows( $state, $search, 'registered_at', false, $offset );
			foreach ( $rows as $row ) {
				$email = $row['email'];
				if ( preg_match( '/^[=+@\-\s]/', $email ) ) {
					$email = "'" . $email;
				}
				fputcsv( $out, array( $email, $row['status'], $row['source'], $row['registered_at'], $row['confirmed_at'] ), ',', '"', '' );
			}
			if ( count( $rows ) < 25 ) {
				break;
			}
		}
	}
}
