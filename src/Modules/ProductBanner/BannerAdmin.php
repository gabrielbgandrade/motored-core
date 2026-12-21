<?php
/**
 * Admin side: the "Banners" settings section and the "Product banner" box of the product screen.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\ProductBanner;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Admin\Ui;
use Motored\Core\Integration\WooCommerce\AttributeHooks;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Only instantiated in admin requests. Since contract 2.11 the box and the section only choose WHICH banner shows and
 * open its design; the banner itself (image, texts, link, effects, end date, countdown) is edited in the theme's builder.
 */
final class BannerAdmin {

	public const SECTION      = 'product_banner';
	public const FIELD        = 'motored_banner';
	public const NONCE_FIELD  = 'motored_banner_nonce';
	public const NONCE_ACTION = 'motored_banner_box';
	public const HANDLE       = 'motored-product-banner-admin';
	public const DESIGN_TYPE  = 'motored_banner_design';
	public const ACTION       = 'motored_banner_design';

	/**
	 * Registers admin hooks.
	 */
	public function register(): void {
		SectionRegistry::add( self::SECTION, static fn(): string => __( 'Banners', 'motored-core' ), array( $this, 'settings' ), null, 45 );
		add_action( 'woocommerce_admin_field_' . self::DESIGN_TYPE, array( $this, 'render_design_setting' ) );
		AttributeHooks::register_product_box_hooks( array( $this, 'add_meta_box' ), array( $this, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 20 );
		add_action( 'admin_post_' . self::ACTION, array( $this, 'handle_design' ) );
		add_action( 'before_delete_post', array( $this, 'delete_product_design' ) );
	}

	/**
	 * Fields of WooCommerce > Settings > Motored > Banners.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function settings(): array {
		return array(
			array(
				'title' => __( 'Product page banner', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'A banner at the top of every product page (a sale, free installation, a launch), designed with the visual editor: background image or animated GIF, texts, link, effects, end date and countdown. Each product can use this banner, its own or none ("Product banner" box).', 'motored-core' ),
				'id'    => 'motored_product_banner_title',
			),
			array(
				'title'    => __( 'Show the general banner', 'motored-core' ),
				'desc'     => __( 'Print it on every product that does not choose its own or none.', 'motored-core' ),
				'id'       => 'motored_product_banner[enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['enabled'],
				'autoload' => false,
			),
			array(
				'title'     => __( 'Design', 'motored-core' ),
				'id'        => 'motored_product_banner_design',
				'type'      => self::DESIGN_TYPE,
				'is_option' => false, // Buttons only: the design id is written by handle_design().
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_product_banner_title',
			),
		);
	}

	/**
	 * "Design" row of the settings section (the general banner's designed post).
	 *
	 * @param array<string,mixed> $field WooCommerce field.
	 */
	public function render_design_setting( $field ): void {
		$id = (int) Config::general()['design_id'];
		echo '<tr valign="top"><th scope="row" class="titledesc">' . esc_html( (string) ( $field['title'] ?? '' ) ) . '</th><td class="forminp">';
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in design_controls().
		echo self::design_controls( 0, $id );
		echo '<p class="description">' . esc_html__( 'Opens the visual editor on a real product page: background image, texts, link and effects in the banner; end date and countdown in its settings.', 'motored-core' ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * "Design banner" or "Edit design" + "Remove design" (links to the admin-post action, nonce per owner).
	 *
	 * @param int $owner     Product id, 0 = general banner.
	 * @param int $design_id Current designed post (0 = none).
	 */
	private static function design_controls( int $owner, int $design_id ): string {
		$url = static fn( string $op ): string => wp_nonce_url(
			add_query_arg(
				array(
					'action' => self::ACTION,
					'owner'  => $owner,
					'op'     => $op,
				),
				admin_url( 'admin-post.php' )
			),
			self::ACTION . '_' . $owner
		);
		if ( BannerPostType::exists( $design_id ) ) {
			return '<span class="motored-actions"><a class="button button-primary" href="' . esc_url( $url( 'edit' ) ) . '">' . esc_html__( 'Edit design', 'motored-core' ) . '</a> '
				. '<a class="button-link button-link-delete" href="' . esc_url( $url( 'remove' ) ) . '" data-motored-banner-confirm="' . esc_attr__( 'Remove this banner? Its design is deleted for good.', 'motored-core' ) . '">' . esc_html__( 'Remove design', 'motored-core' ) . '</a></span>';
		}
		return '<a class="button" href="' . esc_url( $url( 'edit' ) ) . '">' . esc_html__( 'Design banner', 'motored-core' ) . '</a>';
	}

	/**
	 * Admin-post handler: creates the designed banner when missing ("edit") and opens its editor, or deletes it ("remove").
	 * A product's design also switches the product to "Use this product's banner".
	 */
	public function handle_design(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Verified right below with the owner's nonce.
		$owner = isset( $_GET['owner'] ) && is_scalar( $_GET['owner'] ) ? absint( $_GET['owner'] ) : 0;
		$op    = isset( $_GET['op'] ) && 'remove' === $_GET['op'] ? 'remove' : 'edit';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		check_admin_referer( self::ACTION . '_' . $owner );
		$product = $owner > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $owner ) : null;
		$allowed = $owner > 0 ? $product instanceof \WC_Product && current_user_can( 'edit_post', $owner ) : current_user_can( 'manage_woocommerce' );
		if ( ! $allowed ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to edit this item.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		$back = $product instanceof \WC_Product
			? (string) get_edit_post_link( $owner, 'raw' )
			: admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION );

		$raw     = $product instanceof \WC_Product ? $product->get_meta( Config::META_KEY ) : array();
		$raw     = is_array( $raw ) ? $raw : array();
		$general = Config::general();
		$current = $product instanceof \WC_Product ? (int) ( $raw['design_id'] ?? 0 ) : $general['design_id'];

		if ( 'remove' === $op ) {
			BannerPostType::delete( $current );
			if ( $product instanceof \WC_Product ) {
				unset( $raw['design_id'] );
				$product->update_meta_data( Config::META_KEY, $raw );
				$product->save();
			} else {
				Options::update( Config::OPTION_KEY, array( 'design_id' => '' ) );
			}
			wp_safe_redirect( $back );
			exit;
		}

		$title = $product instanceof \WC_Product
			/* translators: %s: product name. */
			? sprintf( __( 'Banner: %s', 'motored-core' ), $product->get_name() )
			: __( 'General product banner', 'motored-core' );
		$design = BannerPostType::exists( $current ) ? $current : BannerPostType::ensure( 0, $owner, $title, BannerPostType::seed( $owner, 0, '' ) );
		if ( $design < 1 ) {
			wp_die( esc_html__( 'Action could not be completed.', 'motored-core' ) );
		}
		if ( $product instanceof \WC_Product ) {
			$raw['design_id'] = $design;
			$raw['mode']      = Config::MODE_OWN;
			$product->update_meta_data( Config::META_KEY, $raw );
			$product->save();
		} elseif ( $design !== $current ) {
			Options::update( Config::OPTION_KEY, array( 'design_id' => $design ) );
		}

		/**
		 * Where a designed banner is edited. Default: the post editor. A theme with a visual builder returns its own
		 * editor, ideally on the product page itself (`$product_id`, the owner or, for the general banner, the newest
		 * published product; 0 when there is none).
		 *
		 * @param string $url        Editor URL.
		 * @param int    $design_id  Designed banner post.
		 * @param int    $product_id Product page to edit it on.
		 */
		$url = (string) apply_filters( 'motored_product_banner_builder_url', (string) get_edit_post_link( $design, 'raw' ), $design, $owner > 0 ? $owner : self::preview_product() );
		wp_safe_redirect( '' !== $url ? $url : $back );
		exit;
	}

	/**
	 * Newest published product, the page the general banner is designed on (0 when none).
	 */
	private static function preview_product(): int {
		$ids = function_exists( 'wc_get_products' ) ? wc_get_products(
			array(
				'status'  => 'publish',
				'limit'   => 1,
				'orderby' => 'date',
				'order'   => 'DESC',
				'return'  => 'ids',
			)
		) : array();
		return is_array( $ids ) && isset( $ids[0] ) && is_numeric( $ids[0] ) ? (int) $ids[0] : 0;
	}

	/**
	 * A deleted product takes its designed banner with it.
	 *
	 * @param mixed $post_id Post being deleted.
	 */
	public function delete_product_design( $post_id ): void {
		$id = is_numeric( $post_id ) ? (int) $post_id : 0;
		if ( $id < 1 || 'product' !== get_post_type( $id ) ) {
			return;
		}
		$raw = get_post_meta( $id, Config::META_KEY, true );
		if ( is_array( $raw ) && ! empty( $raw['design_id'] ) && is_numeric( $raw['design_id'] ) ) {
			BannerPostType::delete( (int) $raw['design_id'] );
		}
	}

	/**
	 * Adds the box in the side column of the product screen.
	 */
	public function add_meta_box(): void {
		add_meta_box( 'motored-product-banner', __( 'Product banner', 'motored-core' ), array( $this, 'render' ), 'product', 'side', 'low' );
	}

	/**
	 * Renders the product box.
	 *
	 * @param mixed $post Current post.
	 */
	public function render( $post ): void {
		$pid     = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		$product = $pid > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $pid ) : null;
		$raw     = $product instanceof \WC_Product ? $product->get_meta( Config::META_KEY ) : array();
		$raw     = is_array( $raw ) ? $raw : array();
		$mode    = Config::mode( $raw['mode'] ?? '' );
		$name    = self::FIELD;
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		Ui::box_open( true );
		echo '<input type="hidden" name="' . esc_attr( $name ) . '[present]" value="1" />';
		$options = '';
		foreach (
			array(
				Config::MODE_DEFAULT => __( 'Use the general banner', 'motored-core' ),
				Config::MODE_OWN     => __( 'Use this product\'s banner', 'motored-core' ),
				Config::MODE_NONE    => __( 'No banner', 'motored-core' ),
			) as $value => $label
		) {
			$options .= '<option value="' . esc_attr( $value ) . '"' . selected( $mode, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		Ui::field( __( 'Banner', 'motored-core' ), 'motored-banner-mode', '<select id="motored-banner-mode" name="' . esc_attr( $name ) . '[mode]">' . $options . '</select>' );
		$design = isset( $raw['design_id'] ) && is_numeric( $raw['design_id'] ) ? (int) $raw['design_id'] : 0;
		$draft  = is_object( $post ) && isset( $post->post_status ) && 'auto-draft' === $post->post_status;
		// Everything about the banner itself (image, texts, link, effects, end date, countdown) is edited in the
		// visual editor; this box only says which banner the product uses.
		Ui::field(
			__( 'This product\'s banner', 'motored-core' ),
			'motored-banner-design',
			$draft ? '<em>' . esc_html__( 'Save the product first to design its banner.', 'motored-core' ) . '</em>' : self::design_controls( $pid, $design ),
			__( 'Opens the visual editor on this product page: background image, texts, link and effects in the banner; end date and countdown in its settings.', 'motored-core' )
		);
		Ui::box_close();
	}

	/**
	 * Saves the box through the WooCommerce product CRUD (HPOS safe).
	 *
	 * @param mixed $product WC_Product being saved.
	 */
	public function save( $product ): void {
		if ( ! $product instanceof \WC_Product ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified right below.
		$posted = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : null;
		if ( null === $posted || empty( $posted['present'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified right below.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) && is_string( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}
		$data = array( 'mode' => Config::mode( $posted['mode'] ?? '' ) );
		// The design is created / removed by its own action (handle_design()), never by this form: keep it.
		$design = Config::own( $product )['design_id'];
		if ( BannerPostType::exists( $design ) ) {
			$data['design_id'] = $design;
		}
		if ( Config::MODE_DEFAULT === $data['mode'] && empty( $data['design_id'] ) ) {
			$product->delete_meta_data( Config::META_KEY );
			return;
		}
		$product->update_meta_data( Config::META_KEY, $data );
	}

	/**
	 * Picker script on the product screen and the Banners settings section only.
	 */
	public function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! is_object( $screen ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen check.
		$section     = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		$is_product  = 'product' === $screen->id && 'post' === $screen->base;
		$is_settings = 'woocommerce_page_wc-settings' === $screen->id && self::SECTION === $section;
		if ( ! $is_product && ! $is_settings ) {
			return;
		}
		wp_enqueue_script( self::HANDLE, MOTORED_CORE_URL . 'assets/admin/motored-product-banner.js', array(), \Motored\Core\Support\Assets::version( 'assets/admin/motored-product-banner.js' ), true );
	}
}
