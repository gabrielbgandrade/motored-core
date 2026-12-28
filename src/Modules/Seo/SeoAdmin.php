<?php
/**
 * Admin interface for Seo: WooCommerce settings section, standalone Redirects/404 manager and live SERP editors.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Admin\SectionRegistry;
use Motored\Core\Admin\Ui;
use Motored\Core\Modules\BikePages\BikeRenderer;
use Motored\Core\Modules\BikePages\SizePages;
use Motored\Core\Support\Cache;

defined( 'ABSPATH' ) || exit;

/**
 * Uses shared Admin\Ui and motored-admin.css classes only (no inline attributes or raw tables).
 */
final class SeoAdmin {

	public const SECTION           = 'seo';
	public const NONCE_FIELD       = '_motored_seo_nonce';
	public const NONCE_ACTION      = 'motored_seo_metabox';
	public const ACTION_ADD_REDIR  = 'motored_seo_add_redirect';
	public const ACTION_DEL_REDIR  = 'motored_seo_del_redirect';
	public const ACTION_IMP_REDIR  = 'motored_seo_import_redirects';
	public const ACTION_EXP_REDIR  = 'motored_seo_export_redirects';
	public const ACTION_CLR_404    = 'motored_seo_clear_404s';
	public const IMPORT_FILE_FIELD = 'motored_seo_redirects_csv';
	private const IMPORT_MAX_BYTES = 2097152;
	private const RULES_PER_PAGE   = 50;
	public const REDIR_NONCE_ACT   = 'motored_seo_redirects';
	public const REDIR_NONCE_FIELD = 'motored_seo_redir_nonce';
	public const SCRIPT_HANDLE     = 'motored-seo-admin';
	private const NOTICE_BUCKET    = 'seo_admin';

	/**
	 * Registers settings section, post/term SERP boxes, standalone redirects/404 panel and admin-post handlers.
	 */
	public function register(): void {
		SectionRegistry::add(
			self::SECTION,
			static fn(): string => __( 'SEO', 'motored-core' ),
			array( $this, 'settings' ),
			null,
			65
		);
		add_action( 'woocommerce_after_settings_motored', array( $this, 'render_tools_panel' ) );
		add_action( 'admin_post_' . self::ACTION_ADD_REDIR, array( $this, 'handle_add_redirect' ) );
		add_action( 'admin_post_' . self::ACTION_DEL_REDIR, array( $this, 'handle_delete_redirect' ) );
		add_action( 'admin_post_' . self::ACTION_IMP_REDIR, array( $this, 'handle_import_redirects' ) );
		add_action( 'admin_post_' . self::ACTION_EXP_REDIR, array( $this, 'handle_export_redirects' ) );
		add_action( 'admin_post_' . self::ACTION_CLR_404, array( $this, 'handle_clear_404s' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post', array( $this, 'save_post_meta' ), 10, 2 );
		foreach ( HeadRenderer::MANAGED_TAXONOMIES as $tax ) {
			add_action( $tax . '_edit_form_fields', array( $this, 'render_term_fields' ), 20 );
			add_action( 'edited_' . $tax, array( $this, 'save_term_meta' ), 10, 1 );
		}
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ), 20 );
	}

	/**
	 * WooCommerce > Settings > Motored > SEO fields.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function settings(): array {
		$key_const_active = defined( 'MOTORED_INDEXNOW_KEY' ) && is_string( MOTORED_INDEXNOW_KEY ) && '' !== trim( MOTORED_INDEXNOW_KEY );

		return array(
			array(
				'title' => __( 'General SEO & Home Page', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Full-site SEO built natively on WordPress core and Redis: titles, meta descriptions, canonicals, Open Graph, JSON-LD, XML sitemaps, robots.txt and 301 redirects.', 'motored-core' ),
				'id'    => 'motored_seo_title',
			),
			array(
				'title'    => __( 'Enable Motored SEO', 'motored-core' ),
				'desc'     => __( 'Activate titles, descriptions, canonicals, sitemaps, redirects and JSON-LD (automatically steps back if Yoast/Rank Math is active).', 'motored-core' ),
				'id'       => 'motored_seo[enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Manage full site SEO', 'motored-core' ),
				'desc'     => __( 'Extend SEO to Home, Products, Shop, Categories, Brands, Pages and Blog posts (not just motorcycle landing pages).', 'motored-core' ),
				'id'       => 'motored_seo[site_wide]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['site_wide'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Title separator', 'motored-core' ),
				'desc'     => __( 'Symbol between the page title and your store name.', 'motored-core' ),
				'id'       => 'motored_seo[title_separator]',
				'type'     => 'select',
				'default'  => Config::DEFAULTS['title_separator'],
				'options'  => array(
					'|' => '|',
					'–' => '–',
					'-' => '-',
					'·' => '·',
				),
				'autoload' => false,
			),
			array(
				'title'       => __( 'Home page SEO title', 'motored-core' ),
				'desc'        => __( 'Leave blank to use "Site name | Tagline". Ideal length: 50–60 characters.', 'motored-core' ),
				'id'          => 'motored_seo[home_title]',
				'type'        => 'text',
				'class'       => 'motored-input-wide',
				'placeholder' => __( 'Motored Neumáticos | Motorcycle tires in Argentina', 'motored-core' ),
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'       => __( 'Home page meta description', 'motored-core' ),
				'desc'        => __( 'Shown in Google search snippets for your home page. Ideal length: 130–155 characters.', 'motored-core' ),
				'id'          => 'motored_seo[home_description]',
				'type'        => 'textarea',
				'class'       => 'motored-input-wide motored-textarea',
				'placeholder' => __( 'Find the exact tire for your motorcycle. Real stock, installments and nationwide shipping.', 'motored-core' ),
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'    => __( 'Noindex search results', 'motored-core' ),
				'desc'     => __( 'Emit noindex, follow on internal search pages (?s=).', 'motored-core' ),
				'id'       => 'motored_seo[noindex_search]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['noindex_search'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Noindex author, date & attachment archives', 'motored-core' ),
				'desc'     => __( 'Emit noindex, follow on thin author, date and media attachment pages to protect crawl budget.', 'motored-core' ),
				'id'       => 'motored_seo[noindex_author_date]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['noindex_author_date'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Noindex paginated archives', 'motored-core' ),
				'desc'     => __( 'Emit noindex, follow on /page/2+ URLs. Leave off so Google can crawl deep catalog pages with self-referencing canonicals.', 'motored-core' ),
				'id'       => 'motored_seo[noindex_paged]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['noindex_paged'],
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_seo_title',
			),

			array(
				'title' => __( 'Business Identity, Local SEO & Social (Schema / Open Graph)', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Powers Google Organization / AutoPartsStore Knowledge Graph, Sitelinks Searchbox, enriched WooCommerce Product snippets and WhatsApp/social cards. Fill street, postcode and city/province to upgrade Organization to AutoPartsStore.', 'motored-core' ),
				'id'    => 'motored_seo_schema_title',
			),
			array(
				'title'    => __( 'Open Graph & Twitter cards', 'motored-core' ),
				'desc'     => __( 'Output og:*, product:* and twitter:card tags for crisp WhatsApp, Instagram and Facebook link previews.', 'motored-core' ),
				'id'       => 'motored_seo[og_enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['og_enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'JSON-LD structured data', 'motored-core' ),
				'desc'     => __( 'Output connected Organization/AutoPartsStore, WebSite (SearchAction), BreadcrumbList, CollectionPage, Article, ItemList and FAQPage schema.', 'motored-core' ),
				'id'       => 'motored_seo[schema_enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['schema_enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Enrich WooCommerce Product schema', 'motored-core' ),
				'desc'     => __( 'Align technical tire name and add Brand URL, GTIN, MPN/SKU, NewCondition, connected seller @id, gallery images and tire specs to WooCommerce native Product JSON-LD.', 'motored-core' ),
				'id'       => 'motored_seo[enhance_wc_product_schema]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['enhance_wc_product_schema'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Default Open Graph image URL', 'motored-core' ),
				'desc'     => __( 'Fallback social share image (recommended 1200×630 px) when a page has no featured image.', 'motored-core' ),
				'id'       => 'motored_seo[default_og_image]',
				'type'     => 'url',
				'class'    => 'motored-input-wide',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'       => __( 'Business name (Organization)', 'motored-core' ),
				'desc'        => __( 'Leave blank to use the WordPress site title.', 'motored-core' ),
				'id'          => 'motored_seo[org_name]',
				'type'        => 'text',
				'class'       => 'motored-input-wide',
				'placeholder' => 'Motored Neumáticos',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'    => __( 'Organization logo URL', 'motored-core' ),
				'desc'     => __( 'Leave blank to use the theme custom logo automatically.', 'motored-core' ),
				'id'       => 'motored_seo[org_logo]',
				'type'     => 'url',
				'class'    => 'motored-input-wide',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'       => __( 'Business phone (Local SEO)', 'motored-core' ),
				'desc'        => __( 'International format, e.g. +54 9 11 1234-5678.', 'motored-core' ),
				'id'          => 'motored_seo[org_phone]',
				'type'        => 'text',
				'placeholder' => '+54 9 11 0000-0000',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'       => __( 'Business email (Local SEO)', 'motored-core' ),
				'id'          => 'motored_seo[org_email]',
				'type'        => 'email',
				'placeholder' => 'contacto@motored.com.ar',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'       => __( 'Street address (Local SEO)', 'motored-core' ),
				'desc'        => __( 'Required together with postcode and city/province to emit AutoPartsStore LocalBusiness schema.', 'motored-core' ),
				'id'          => 'motored_seo[org_street]',
				'type'        => 'text',
				'class'       => 'motored-input-wide',
				'placeholder' => 'Av. Ejemplo 1234',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'       => __( 'Postal code (Local SEO)', 'motored-core' ),
				'id'          => 'motored_seo[org_postcode]',
				'type'        => 'text',
				'placeholder' => 'B1900',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'    => __( 'City (Local SEO)', 'motored-core' ),
				'id'       => 'motored_seo[org_city]',
				'type'     => 'text',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'    => __( 'Province / Region (Local SEO)', 'motored-core' ),
				'id'       => 'motored_seo[org_region]',
				'type'     => 'text',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'       => __( 'Latitude (optional)', 'motored-core' ),
				'desc'        => __( 'Decimal degrees for GeoCoordinates (e.g. -34.9214). Leave blank to omit.', 'motored-core' ),
				'id'          => 'motored_seo[org_lat]',
				'type'        => 'text',
				'placeholder' => '-34.9214',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'       => __( 'Longitude (optional)', 'motored-core' ),
				'desc'        => __( 'Decimal degrees for GeoCoordinates (e.g. -57.9544). Leave blank to omit.', 'motored-core' ),
				'id'          => 'motored_seo[org_lng]',
				'type'        => 'text',
				'placeholder' => '-57.9544',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'       => __( 'Opening hours (optional)', 'motored-core' ),
				'desc'        => __( 'One schema.org openingHours line per row, e.g. "Mo-Fr 09:00-18:00" and "Sa 09:00-13:00".', 'motored-core' ),
				'id'          => 'motored_seo[org_hours]',
				'type'        => 'textarea',
				'class'       => 'motored-input-wide motored-textarea',
				'placeholder' => "Mo-Fr 09:00-18:00\nSa 09:00-13:00",
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'    => __( 'Social profile URLs (sameAs)', 'motored-core' ),
				'desc'     => __( 'One URL per line (Instagram, Facebook, YouTube, TikTok). Links your official profiles in Google Knowledge Graph.', 'motored-core' ),
				'id'       => 'motored_seo[social_profiles]',
				'type'     => 'textarea',
				'class'    => 'motored-input-wide motored-textarea',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_seo_schema_title',
			),

			array(
				'title' => __( 'Google Merchant Center & Shipping / Returns (Schema)', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Enables free Google Shopping listings via a lightweight Redis-cached XML feed (no Google plugin required) and fills Return/Shipping fields in Product JSON-LD.', 'motored-core' ),
				'id'    => 'motored_seo_merchant_title',
			),
			array(
				'title'    => __( 'Enable Google Merchant XML feed', 'motored-core' ),
				'desc'     => __( 'Expose /feed/motored-merchant/ for Google Merchant Center scheduled fetch (Redis-cached, simple & variable products).', 'motored-core' ),
				'id'       => 'motored_seo[merchant_feed_enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['merchant_feed_enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Google product category', 'motored-core' ),
				'desc'     => __( 'Official Google taxonomy ID (913 = Motor Vehicle Tires).', 'motored-core' ),
				'id'       => 'motored_seo[merchant_google_category]',
				'type'     => 'text',
				'default'  => Config::DEFAULTS['merchant_google_category'],
				'autoload' => false,
			),
			array(
				'title'             => __( 'Return policy window (days)', 'motored-core' ),
				'desc'              => __( 'Emits hasMerchantReturnPolicy in Product JSON-LD (10 days in Argentina; 0 to omit).', 'motored-core' ),
				'id'                => 'motored_seo[return_days]',
				'type'              => 'number',
				'default'           => Config::DEFAULTS['return_days'],
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '365',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'       => __( 'Flat shipping cost (optional)', 'motored-core' ),
				'desc'        => __( 'Enter 0 for free shipping or a flat ARS estimate for shippingDetails & Merchant feed. Leave blank if shipping varies by postcode.', 'motored-core' ),
				'id'          => 'motored_seo[shipping_cost]',
				'type'        => 'text',
				'placeholder' => '0',
				'default'     => '',
				'autoload'    => false,
			),
			array(
				'title'             => __( 'Handling time (max business days)', 'motored-core' ),
				'id'                => 'motored_seo[shipping_handling_days]',
				'type'              => 'number',
				'default'           => Config::DEFAULTS['shipping_handling_days'],
				'custom_attributes' => array(
					'min'  => '0',
					'max'  => '30',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'title'             => __( 'Transit time (max business days)', 'motored-core' ),
				'id'                => 'motored_seo[shipping_transit_days]',
				'type'              => 'number',
				'default'           => Config::DEFAULTS['shipping_transit_days'],
				'custom_attributes' => array(
					'min'  => '1',
					'max'  => '60',
					'step' => '1',
				),
				'autoload'          => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_seo_merchant_title',
			),

			array(
				'title' => __( 'XML Sitemap, robots.txt, Crawl Cleanup & Indexing', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Protects crawl budget, prevents duplicate filter indexing, adds <lastmod> and product gallery images to sitemaps, notifies IndexNow asynchronously and caches 404 redirects in Redis.', 'motored-core' ),
				'id'    => 'motored_seo_crawl_title',
			),
			array(
				'title'    => __( 'Disable users XML sitemap', 'motored-core' ),
				'desc'     => __( 'Remove /wp-sitemap-users-1.xml to avoid exposing admin usernames and thin author archives.', 'motored-core' ),
				'id'       => 'motored_seo[disable_user_sitemap]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['disable_user_sitemap'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Include product images in XML sitemap', 'motored-core' ),
				'desc'     => __( 'Serve xmlns:image tags with product and gallery photography inside the products XML sitemap (Redis-cached).', 'motored-core' ),
				'id'       => 'motored_seo[product_image_sitemap]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['product_image_sitemap'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Include product tags in XML sitemap', 'motored-core' ),
				'desc'     => __( 'Opt in to expose product tags with 2+ products (e.g. riding styles) in the XML sitemap. Leave off if tags are thin.', 'motored-core' ),
				'id'       => 'motored_seo[product_tag_sitemap]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['product_tag_sitemap'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Optimize virtual robots.txt', 'motored-core' ),
				'desc'     => __( 'Block faceted filters, sorting, search and cart actions inside User-agent: * without blocking UTM/ad parameters.', 'motored-core' ),
				'id'       => 'motored_seo[robots_txt_enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['robots_txt_enabled'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Clean up head tags & redundant RSS feeds', 'motored-core' ),
				'desc'     => __( 'Remove shortlinks, generator, RSD and product/comment/search RSS links and 301-redirect redundant feeds (keeps /feed/motored-merchant/ untouched).', 'motored-core' ),
				'id'       => 'motored_seo[head_cleanup]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['head_cleanup'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Automatic 301 on slug changes', 'motored-core' ),
				'desc'     => __( 'Automatically save a 301 redirect whenever you change the URL slug of a published product, page, post, bike page or managed taxonomy term.', 'motored-core' ),
				'id'       => 'motored_seo[auto_product_redirects]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['auto_product_redirects'],
				'autoload' => false,
			),
			array(
				'title'    => __( 'Enable IndexNow instant indexing', 'motored-core' ),
				'desc'     => __( 'Notify Bing, Yandex and partner engines asynchronously (via Action Scheduler) whenever products or pages are published, updated or removed.', 'motored-core' ),
				'id'       => 'motored_seo[indexnow_enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['indexnow_enabled'],
				'autoload' => false,
			),
			array(
				'title'             => __( 'IndexNow API key', 'motored-core' ),
				'desc'              => $key_const_active
					? __( 'Defined via MOTORED_INDEXNOW_KEY constant in wp-config.php.', 'motored-core' )
					: __( 'Leave blank to generate automatically when IndexNow is enabled. Served virtually at /{key}.txt.', 'motored-core' ),
				'id'                => 'motored_seo[indexnow_key]',
				'type'              => 'text',
				'class'             => 'motored-input-wide motored-mono',
				'default'           => '',
				'custom_attributes' => $key_const_active ? array( 'readonly' => 'readonly' ) : array(),
				'autoload'          => false,
			),
			array(
				'title'    => __( 'Enable /llms.txt catalog overview', 'motored-core' ),
				'desc'     => __( 'Serve a Redis-cached Markdown guide at /llms.txt listing your store, top categories, tire brands and motorcycle hubs for AI assistants.', 'motored-core' ),
				'id'       => 'motored_seo[llms_txt_enabled]',
				'type'     => 'checkbox',
				'default'  => Config::DEFAULTS['llms_txt_enabled'],
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_seo_crawl_title',
			),

			array(
				'title' => __( 'Webmaster Ownership Verification', 'motored-core' ),
				'type'  => 'title',
				'desc'  => __( 'Paste only the verification code (content value) or the full meta tag; rendered on the home page only.', 'motored-core' ),
				'id'    => 'motored_seo_verify_title',
			),
			array(
				'title'    => __( 'Google Search Console', 'motored-core' ),
				'id'       => 'motored_seo[verify_google]',
				'type'     => 'text',
				'class'    => 'motored-input-wide motored-mono',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'    => __( 'Bing Webmaster Tools', 'motored-core' ),
				'id'       => 'motored_seo[verify_bing]',
				'type'     => 'text',
				'class'    => 'motored-input-wide motored-mono',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'    => __( 'Pinterest', 'motored-core' ),
				'id'       => 'motored_seo[verify_pinterest]',
				'type'     => 'text',
				'class'    => 'motored-input-wide motored-mono',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'title'    => __( 'Meta / Facebook domain verification', 'motored-core' ),
				'id'       => 'motored_seo[verify_meta]',
				'type'     => 'text',
				'class'    => 'motored-input-wide motored-mono',
				'default'  => '',
				'autoload' => false,
			),
			array(
				'type' => 'sectionend',
				'id'   => 'motored_seo_verify_title',
			),
		);
	}

	/**
	 * Renders Quick Links, standalone Redirects Manager (add / import / export / search / paginate) and Recent 404 Monitor
	 * OUTSIDE WooCommerce's `#mainform` (`woocommerce_after_settings_motored`), preventing nested-form collisions.
	 */
	public function render_tools_panel(): void {
		global $current_section;
		$section = is_string( $current_section ?? null ) ? $current_section : '';
		if ( '' === $section ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only section check.
			$section = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';
		}
		if ( self::SECTION !== $section ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search/pagination params.
		$search = isset( $_GET['redir_q'] ) && is_string( $_GET['redir_q'] ) ? sanitize_text_field( wp_unslash( $_GET['redir_q'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only pagination param.
		$page   = isset( $_GET['redir_p'] ) && is_scalar( $_GET['redir_p'] ) ? max( 1, absint( wp_unslash( $_GET['redir_p'] ) ) ) : 1;
		$total  = Redirects::count_rules( $search );
		$pages  = max( 1, (int) ceil( $total / self::RULES_PER_PAGE ) );
		$page   = min( $page, $pages );
		$offset = ( $page - 1 ) * self::RULES_PER_PAGE;
		$rules  = Redirects::list_rules( self::RULES_PER_PAGE, $offset, $search );

		$notice     = $this->pull_notice();
		$post_to    = admin_url( 'admin-post.php' );
		$base_url   = admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION );
		$export_url = wp_nonce_url(
			add_query_arg( array( 'action' => self::ACTION_EXP_REDIR ), $post_to ),
			self::REDIR_NONCE_ACT
		);
		$clear_404  = wp_nonce_url(
			add_query_arg( array( 'action' => self::ACTION_CLR_404 ), $post_to ),
			self::REDIR_NONCE_ACT
		);
		$top_404s   = Redirects::top_404s( 25 );

		echo '<div class="motored-admin">';

		// 1. Endpoints & Quick Links box.
		Ui::box_open();
		echo '<h3 class="motored-box__title">' . esc_html__( 'SEO Endpoints & Quick Links', 'motored-core' ) . '</h3>';
		if ( null !== $notice ) {
			printf(
				'<div class="notice notice-%1$s inline"><p>%2$s</p></div>',
				esc_attr( $notice['ok'] ? 'success' : 'error' ),
				esc_html( $notice['text'] )
			);
		}
		echo '<p class="motored-actions">';
		echo '<a class="button" href="' . esc_url( home_url( '/wp-sitemap.xml' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open XML Sitemap', 'motored-core' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( home_url( '/robots.txt' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open robots.txt', 'motored-core' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( MerchantFeed::feed_url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open Google Merchant Feed (XML)', 'motored-core' ) . '</a> ';
		if ( Config::llms_txt_enabled() ) {
			echo '<a class="button" href="' . esc_url( LlmsTxt::url() ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open llms.txt', 'motored-core' ) . '</a> ';
		}
		$key_url = Config::indexnow_enabled() ? IndexNow::key_location() : '';
		if ( '' !== $key_url ) {
			echo '<a class="button" href="' . esc_url( $key_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Open IndexNow key file', 'motored-core' ) . '</a>';
		}
		echo '</p>';
		Ui::box_close();

		// 2. Standalone 301/302 Redirects Manager box.
		Ui::box_open();
		echo '<h3 class="motored-box__title">' . esc_html__( '301/302 Redirects Manager', 'motored-core' ) . '</h3>';
		echo '<p class="motored-box__intro description">' . esc_html__( 'Rules run automatically on 404 responses (existing live pages are never hijacked; multi-hop chains are flattened and UTM/gclid/fbclid parameters are preserved).', 'motored-core' ) . '</p>';

		// Add Redirect standalone POST form.
		echo '<form method="post" action="' . esc_url( $post_to ) . '">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_ADD_REDIR ) . '" />';
		wp_nonce_field( self::REDIR_NONCE_ACT, self::REDIR_NONCE_FIELD, false );
		echo '<div class="motored-box__grid">';
		echo '<div class="motored-box__cell">';
		Ui::field(
			__( 'Source path (old URL)', 'motored-core' ),
			'motored-redir-src',
			'<input id="motored-redir-src" type="text" name="motored_seo_redir[source]" placeholder="/producto/viejo-slug/" />'
		);
		echo '</div><div class="motored-box__cell">';
		Ui::field(
			__( 'Target URL or path', 'motored-core' ),
			'motored-redir-dst',
			'<input id="motored-redir-dst" type="text" name="motored_seo_redir[target]" placeholder="/producto/nuevo-slug/" />'
		);
		echo '</div><div class="motored-box__cell">';
		$code_sel = '<select id="motored-redir-code" name="motored_seo_redir[code]">'
			. '<option value="301">' . esc_html__( '301 (Permanent)', 'motored-core' ) . '</option>'
			. '<option value="302">' . esc_html__( '302 (Temporary)', 'motored-core' ) . '</option>'
			. '</select>';
		Ui::field( __( 'HTTP status', 'motored-core' ), 'motored-redir-code', $code_sel );
		echo '</div></div>';
		echo '<p class="motored-actions"><button type="submit" class="button button-primary">' . esc_html__( 'Add redirect', 'motored-core' ) . '</button></p>';
		echo '</form>';

		// Import / Export CSV standalone POST form.
		echo '<form method="post" action="' . esc_url( $post_to ) . '" enctype="multipart/form-data">';
		echo '<input type="hidden" name="action" value="' . esc_attr( self::ACTION_IMP_REDIR ) . '" />';
		wp_nonce_field( self::REDIR_NONCE_ACT, self::REDIR_NONCE_FIELD, false );
		Ui::field(
			__( 'Import or export redirects (CSV)', 'motored-core' ),
			'motored-redir-csv',
			'<input id="motored-redir-csv" type="file" name="' . esc_attr( self::IMPORT_FILE_FIELD ) . '" accept=".csv,text/csv" />',
			__( 'One rule per line: old path, target, optional status (301 by default). The target can be a URL, a path, sku:SKU, id:ID, cat:category or page:shop. Existing paths are updated.', 'motored-core' )
		);
		echo '<p class="motored-actions">';
		echo '<button type="submit" class="button">' . esc_html__( 'Import CSV', 'motored-core' ) . '</button> ';
		echo '<a class="button" href="' . esc_url( $export_url ) . '">' . esc_html__( 'Export CSV', 'motored-core' ) . '</a>';
		echo '</p>';
		echo '</form>';

		// Search redirects standalone GET form.
		echo '<form method="get" action="' . esc_url( admin_url( 'admin.php' ) ) . '">';
		echo '<input type="hidden" name="page" value="wc-settings" />';
		echo '<input type="hidden" name="tab" value="motored" />';
		echo '<input type="hidden" name="section" value="' . esc_attr( self::SECTION ) . '" />';
		echo '<div class="motored-actions">';
		echo '<input type="search" name="redir_q" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Filter by source or target…', 'motored-core' ) . '" /> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Search', 'motored-core' ) . '</button> ';
		if ( '' !== $search ) {
			echo '<a class="button" href="' . esc_url( $base_url ) . '">' . esc_html__( 'Clear', 'motored-core' ) . '</a>';
		}
		echo '</div>';
		echo '</form>';

		if ( array() === $rules ) {
			echo '<p class="description">' . esc_html(
				'' !== $search
					? __( 'No redirects match your search.', 'motored-core' )
					: __( 'No 301/302 redirects recorded yet. Slug changes and manual rules will appear here.', 'motored-core' )
			) . '</p>';
		} else {
			$from_idx = $offset + 1;
			$to_idx   = $offset + count( $rules );
			echo '<p class="description">' . esc_html(
				sprintf(
					/* translators: 1: first item number, 2: last item number, 3: total rules. */
					__( 'Showing %1$d–%2$d of %3$d redirects.', 'motored-core' ),
					$from_idx,
					$to_idx,
					$total
				)
			) . '</p>';

			Ui::table_open();
			Ui::table_head(
				array(
					__( 'Source path', 'motored-core' ) => 'grow',
					__( 'Target URL', 'motored-core' )  => 'grow',
					__( 'Code', 'motored-core' )        => 'xs',
					__( 'Action', 'motored-core' )      => 'sm',
				)
			);
			$confirm_msg = __( 'Delete this redirect rule?', 'motored-core' );
			foreach ( $rules as $rule ) {
				$del_url = wp_nonce_url(
					add_query_arg(
						array(
							'action' => self::ACTION_DEL_REDIR,
							'id'     => $rule['id'],
						),
						$post_to
					),
					self::REDIR_NONCE_ACT
				);
				echo '<tr>';
				echo '<td class="motored-mono">' . esc_html( $rule['source_path'] ) . '</td>';
				echo '<td class="motored-mono">' . esc_html( $rule['target_url'] ) . '</td>';
				echo '<td>' . (int) $rule['status_code'] . '</td>';
				echo '<td><a class="button button-small button-link-delete" href="' . esc_url( $del_url ) . '" data-motored-confirm="' . esc_attr( $confirm_msg ) . '">' . esc_html__( 'Delete', 'motored-core' ) . '</a></td>';
				echo '</tr>';
			}
			Ui::table_close();

			if ( $pages > 1 ) {
				$pager_args = '' !== $search ? array( 'redir_q' => $search ) : array();
				echo '<p class="motored-actions">';
				if ( $page > 1 ) {
					$prev_url = add_query_arg( array_merge( $pager_args, array( 'redir_p' => $page - 1 ) ), $base_url );
					echo '<a class="button" href="' . esc_url( $prev_url ) . '">' . esc_html__( 'Previous', 'motored-core' ) . '</a> ';
				}
				echo '<span>' . esc_html(
					sprintf(
						/* translators: 1: current page, 2: total pages. */
						__( 'Page %1$d of %2$d', 'motored-core' ),
						$page,
						$pages
					)
				) . '</span> ';
				if ( $page < $pages ) {
					$next_url = add_query_arg( array_merge( $pager_args, array( 'redir_p' => $page + 1 ) ), $base_url );
					echo '<a class="button" href="' . esc_url( $next_url ) . '">' . esc_html__( 'Next', 'motored-core' ) . '</a>';
				}
				echo '</p>';
			}
		}
		Ui::box_close();

		// 3. Recent 404 Monitor box (Redis-backed, 0 DB writes).
		Ui::box_open();
		echo '<div class="motored-box__head">';
		echo '<h3 class="motored-box__title">' . esc_html__( 'Recent 404 Paths (Redis Monitor)', 'motored-core' ) . '</h3>';
		if ( array() !== $top_404s ) {
			echo '<a class="button button-small" href="' . esc_url( $clear_404 ) . '" data-motored-confirm="' . esc_attr__( 'Clear recorded 404 paths?', 'motored-core' ) . '">' . esc_html__( 'Clear 404 log', 'motored-core' ) . '</a>';
		}
		echo '</div>';
		if ( array() === $top_404s ) {
			echo '<p class="description">' . esc_html__( 'No recent non-static 404 paths recorded in Redis yet.', 'motored-core' ) . '</p>';
		} else {
			Ui::table_open();
			Ui::table_head(
				array(
					__( 'Missing path', 'motored-core' ) => 'grow',
					__( 'Hits', 'motored-core' )         => 'xs',
					__( 'Last seen', 'motored-core' )    => 'md',
					__( 'Action', 'motored-core' )       => 'sm',
				)
			);
			foreach ( $top_404s as $row ) {
				$seen = $row['last'] > 0 && function_exists( 'wp_date' )
					? wp_date( 'Y-m-d H:i', $row['last'] )
					: gmdate( 'Y-m-d H:i', $row['last'] );
				echo '<tr>';
				echo '<td class="motored-mono">' . esc_html( $row['path'] ) . '</td>';
				echo '<td>' . (int) $row['hits'] . '</td>';
				echo '<td>' . esc_html( $seen ) . '</td>';
				echo '<td><button type="button" class="button button-small" data-motored-prefill-src="' . esc_attr( $row['path'] ) . '">' . esc_html__( 'Create 301', 'motored-core' ) . '</button></td>';
				echo '</tr>';
			}
			Ui::table_close();
		}
		Ui::box_close();

		echo '</div>';
	}

	/**
	 * Handles adding a manual 301/302 redirect rule (manage_woocommerce + nonce).
	 */
	public function handle_add_redirect(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REDIR_NONCE_ACT, self::REDIR_NONCE_FIELD );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per field below.
		$raw    = isset( $_POST['motored_seo_redir'] ) && is_array( $_POST['motored_seo_redir'] ) ? wp_unslash( $_POST['motored_seo_redir'] ) : array();
		$source = isset( $raw['source'] ) && is_string( $raw['source'] ) ? sanitize_text_field( $raw['source'] ) : '';
		$target = isset( $raw['target'] ) && is_string( $raw['target'] ) ? sanitize_text_field( $raw['target'] ) : '';
		$code   = isset( $raw['code'] ) && is_scalar( $raw['code'] ) ? (int) $raw['code'] : 301;

		$ok = Redirects::add( $source, $target, $code );
		$this->push_notice(
			$ok,
			$ok
				? __( 'Redirect saved.', 'motored-core' )
				: __( 'Could not save redirect. Check source path and target URL (loops are not allowed).', 'motored-core' )
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION ) );
		exit;
	}

	/**
	 * Handles a CSV import of redirect rules (manage_woocommerce + nonce, uploaded file up to 2 MB).
	 */
	public function handle_import_redirects(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REDIR_NONCE_ACT, self::REDIR_NONCE_FIELD );

		$file = isset( $_FILES[ self::IMPORT_FILE_FIELD ] ) && is_array( $_FILES[ self::IMPORT_FILE_FIELD ] ) ? $_FILES[ self::IMPORT_FILE_FIELD ] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only tmp_name/size are read; contents are validated row by row.
		$tmp  = isset( $file['tmp_name'] ) && is_string( $file['tmp_name'] ) ? $file['tmp_name'] : '';
		$size = isset( $file['size'] ) && is_numeric( $file['size'] ) ? (int) $file['size'] : 0;
		$csv  = '';
		if ( '' !== $tmp && $size > 0 && $size <= self::IMPORT_MAX_BYTES && is_uploaded_file( $tmp ) ) {
			$csv = (string) file_get_contents( $tmp ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Uploaded temp file.
		}
		if ( '' === trim( $csv ) ) {
			$this->push_notice( false, __( 'Choose a CSV file (up to 2 MB) to import.', 'motored-core' ) );
		} else {
			$result = Redirects::import_csv( $csv );
			$failed = count( $result['failed'] );
			$text   = sprintf(
				/* translators: 1: rules saved, 2: rows that could not be saved. */
				__( 'Redirects imported: %1$d saved, %2$d not saved.', 'motored-core' ),
				$result['added'],
				$failed
			);
			if ( $failed > 0 ) {
				$text .= ' ' . sprintf(
					/* translators: %s: comma-separated "line: path" list. */
					__( 'Check these lines (target not found or loop): %s', 'motored-core' ),
					implode( ', ', array_slice( $result['failed'], 0, 10 ) ) . ( $failed > 10 ? ' …' : '' )
				);
			}
			if ( $result['truncated'] ) {
				$text .= ' ' . sprintf(
					/* translators: %d: maximum rows per import. */
					__( 'Only the first %d rows were read.', 'motored-core' ),
					Redirects::IMPORT_MAX_ROWS
				);
			}
			$this->push_notice( 0 === $failed && $result['added'] > 0, $text );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION ) );
		exit;
	}

	/**
	 * Streams all stored redirect rules as a downloadable UTF-8 CSV file (manage_woocommerce + nonce).
	 */
	public function handle_export_redirects(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REDIR_NONCE_ACT );

		$filename = 'motored-seo-redirects-' . gmdate( 'Y-m-d' ) . '.csv';
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/csv; charset=UTF-8', true );
			header( 'Content-Disposition: attachment; filename="' . $filename . '"', true );
			header( 'X-Content-Type-Options: nosniff', true );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain text CSV download.
		echo "\xEF\xBB\xBF" . Redirects::export_csv();
		exit;
	}

	/**
	 * Handles deleting a redirect rule (manage_woocommerce + nonce).
	 */
	public function handle_delete_redirect(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REDIR_NONCE_ACT );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nonce checked right above.
		$id = isset( $_GET['id'] ) && is_scalar( $_GET['id'] ) ? absint( wp_unslash( $_GET['id'] ) ) : 0;
		$ok = $id > 0 && Redirects::delete( $id );
		$this->push_notice(
			$ok,
			$ok ? __( 'Redirect deleted.', 'motored-core' ) : __( 'Could not delete redirect.', 'motored-core' )
		);
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION ) );
		exit;
	}

	/**
	 * Clears the Redis 404 monitor bucket (manage_woocommerce + nonce).
	 */
	public function handle_clear_404s(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'motored-core' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REDIR_NONCE_ACT );
		Redirects::clear_404s();
		$this->push_notice( true, __( '404 monitor log cleared.', 'motored-core' ) );
		wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=motored&section=' . self::SECTION ) );
		exit;
	}

	/**
	 * Registers the Motored SEO meta box across Products, Pages, Posts, BikePages and SizePages.
	 */
	public function add_meta_boxes(): void {
		foreach ( HeadRenderer::MANAGED_POST_TYPES as $pt ) {
			if ( function_exists( 'post_type_exists' ) && ! post_type_exists( $pt ) ) {
				continue;
			}
			add_meta_box(
				'motored-seo-overrides',
				__( 'Motored SEO', 'motored-core' ),
				array( $this, 'render_meta_box' ),
				$pt,
				'normal',
				'default'
			);
		}
	}

	/**
	 * Renders live Google SERP preview + per-post SEO override fields using Admin\Ui.
	 *
	 * @param mixed $post Current WP_Post.
	 */
	public function render_meta_box( $post ): void {
		$pid       = is_object( $post ) && isset( $post->ID ) ? (int) $post->ID : 0;
		$post_type = is_object( $post ) && isset( $post->post_type ) ? (string) $post->post_type : '';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		$title     = $pid > 0 ? (string) get_post_meta( $pid, HeadRenderer::META_TITLE, true ) : '';
		$desc      = $pid > 0 ? (string) get_post_meta( $pid, HeadRenderer::META_DESC, true ) : '';
		$robots    = $pid > 0 ? (string) get_post_meta( $pid, HeadRenderer::META_ROBOTS, true ) : '';
		$canonical = $pid > 0 ? (string) get_post_meta( $pid, HeadRenderer::META_CANONICAL, true ) : '';

		$fallbacks  = self::post_preview_fallbacks( $pid, $post_type );
		$fallback_t = $fallbacks['title'];
		$fallback_d = $fallbacks['desc'];
		$permalink  = $pid > 0 && function_exists( 'get_permalink' ) ? (string) get_permalink( $pid ) : home_url( '/' );

		Ui::box_open( true );
		echo '<div id="motored-seo-box" data-fallback-title="' . esc_attr( $fallback_t ) . '" data-fallback-desc="' . esc_attr( $fallback_d ) . '">';
		echo '<div class="motored-box__preview motored-box__serp">';
		echo '<div class="motored-box__serp-url">' . esc_html( $permalink ) . '</div>';
		echo '<div class="motored-box__serp-title" data-serp-title="1">' . esc_html( '' !== $title ? $title : $fallback_t ) . '</div>';
		echo '<div class="motored-box__serp-desc" data-serp-desc="1">' . esc_html( '' !== $desc ? $desc : $fallback_d ) . '</div>';
		echo '</div>';

		Ui::field(
			__( 'SEO title override', 'motored-core' ),
			'motored-seo-title',
			'<input id="motored-seo-title" data-seo-title-input="1" type="text" name="motored_seo_meta[title]" value="' . esc_attr( $title ) . '" maxlength="90" /><span class="motored-field__hint motored-box__counter" data-counter-for="motored-seo-title" data-max="60"></span>',
			__( 'Ideal: 50–60 characters. Leave blank to generate automatically.', 'motored-core' )
		);
		Ui::field(
			__( 'Meta description override', 'motored-core' ),
			'motored-seo-desc',
			'<textarea id="motored-seo-desc" data-seo-desc-input="1" name="motored_seo_meta[desc]" maxlength="240">' . esc_textarea( $desc ) . '</textarea><span class="motored-field__hint motored-box__counter" data-counter-for="motored-seo-desc" data-max="155"></span>',
			__( 'Ideal: 130–155 characters. Leave blank to generate automatically.', 'motored-core' )
		);
		Ui::field(
			__( 'Canonical URL override', 'motored-core' ),
			'motored-seo-canonical',
			'<input id="motored-seo-canonical" type="url" name="motored_seo_meta[canonical]" value="' . esc_attr( $canonical ) . '" placeholder="' . esc_attr( $permalink ) . '" />',
			__( 'Optional. Leave blank to use the clean self-referencing permalink.', 'motored-core' )
		);
		$bot_sel = '<select id="motored-seo-robots" name="motored_seo_meta[robots]">'
			. '<option value=""' . selected( $robots, '', false ) . '>' . esc_html__( 'Automatic (recommended)', 'motored-core' ) . '</option>'
			. '<option value="index,follow"' . selected( $robots, 'index,follow', false ) . '>' . esc_html__( 'Force index, follow', 'motored-core' ) . '</option>'
			. '<option value="noindex,follow"' . selected( $robots, 'noindex,follow', false ) . '>' . esc_html__( 'Force noindex, follow', 'motored-core' ) . '</option>'
			. '<option value="noindex,nofollow"' . selected( $robots, 'noindex,nofollow', false ) . '>' . esc_html__( 'Force noindex, nofollow', 'motored-core' ) . '</option>'
			. '</select>';
		Ui::field( __( 'Search engine indexing (robots)', 'motored-core' ), 'motored-seo-robots', $bot_sel );
		echo '</div>';
		Ui::box_close();
	}

	/**
	 * Saves per-post SEO overrides when editing any managed post type and invalidates sitemap/feed caches.
	 *
	 * @param int   $post_id Post ID.
	 * @param mixed $post    Post object.
	 */
	public function save_post_meta( int $post_id, $post ): void {
		if ( ! is_object( $post ) || ! isset( $post->post_type ) || ! in_array( (string) $post->post_type, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per field below.
		$raw   = isset( $_POST['motored_seo_meta'] ) && is_array( $_POST['motored_seo_meta'] ) ? wp_unslash( $_POST['motored_seo_meta'] ) : array();
		$title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';
		$desc  = isset( $raw['desc'] ) && is_string( $raw['desc'] ) ? sanitize_textarea_field( $raw['desc'] ) : '';
		$canon = isset( $raw['canonical'] ) && is_string( $raw['canonical'] ) ? esc_url_raw( trim( $raw['canonical'] ) ) : '';
		$bot   = isset( $raw['robots'] ) && is_string( $raw['robots'] ) ? sanitize_text_field( $raw['robots'] ) : '';
		if ( ! in_array( $bot, array( '', 'index,follow', 'noindex,follow', 'noindex,nofollow' ), true ) ) {
			$bot = '';
		}

		self::sync_meta( $post_id, HeadRenderer::META_TITLE, $title );
		self::sync_meta( $post_id, HeadRenderer::META_DESC, $desc );
		self::sync_meta( $post_id, HeadRenderer::META_CANONICAL, $canon );
		self::sync_meta( $post_id, HeadRenderer::META_ROBOTS, $bot );
		SitemapFilters::invalidate_cache();
		if ( 'product' === (string) $post->post_type ) {
			MerchantFeed::invalidate_cache();
		}
	}

	/**
	 * Renders live SERP preview + SEO override fields on Edit Category / Edit Brand / Edit Bike Brand screens.
	 *
	 * @param mixed $term WP_Term being edited.
	 */
	public function render_term_fields( $term ): void {
		$tid       = is_object( $term ) && isset( $term->term_id ) ? (int) $term->term_id : 0;
		$title     = $tid > 0 ? (string) get_term_meta( $tid, HeadRenderer::META_TITLE, true ) : '';
		$desc      = $tid > 0 ? (string) get_term_meta( $tid, HeadRenderer::META_DESC, true ) : '';
		$canonical = $tid > 0 ? (string) get_term_meta( $tid, HeadRenderer::META_CANONICAL, true ) : '';
		$robots    = $tid > 0 ? (string) get_term_meta( $tid, HeadRenderer::META_ROBOTS, true ) : '';

		$term_name  = is_object( $term ) && isset( $term->name ) ? trim( wp_strip_all_tags( (string) $term->name ) ) : '';
		$brand      = Config::brand_name();
		$sep        = Config::title_separator();
		$fallback_t = '' !== $term_name ? ( '' !== $brand ? $term_name . ' ' . $sep . ' ' . $brand : $term_name ) : $brand;
		$raw_tdesc  = is_object( $term ) && isset( $term->description ) ? trim( wp_strip_all_tags( (string) $term->description ) ) : '';
		$fallback_d = '' !== $raw_tdesc
			? self::clip_preview( $raw_tdesc, 155 )
			: sprintf(
				/* translators: 1: category or brand name, 2: store name. */
				__( 'Browse %1$s at %2$s. Filter by tire size, motorcycle model and real stock.', 'motored-core' ),
				$term_name,
				$brand
			);
		$term_link = $term instanceof \WP_Term && function_exists( 'get_term_link' ) ? get_term_link( $term ) : '';
		$term_url  = is_string( $term_link ) && '' !== $term_link ? $term_link : home_url( '/' );

		echo '<tr class="form-field"><th scope="row">' . esc_html__( 'Motored SEO', 'motored-core' ) . '</th><td>';
		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );
		Ui::box_open();
		echo '<div id="motored-seo-box" data-fallback-title="' . esc_attr( $fallback_t ) . '" data-fallback-desc="' . esc_attr( $fallback_d ) . '">';
		echo '<div class="motored-box__preview motored-box__serp">';
		echo '<div class="motored-box__serp-url">' . esc_html( $term_url ) . '</div>';
		echo '<div class="motored-box__serp-title" data-serp-title="1">' . esc_html( '' !== $title ? $title : $fallback_t ) . '</div>';
		echo '<div class="motored-box__serp-desc" data-serp-desc="1">' . esc_html( '' !== $desc ? $desc : $fallback_d ) . '</div>';
		echo '</div>';

		Ui::field(
			__( 'SEO title override', 'motored-core' ),
			'motored-seo-term-title',
			'<input id="motored-seo-term-title" data-seo-title-input="1" type="text" name="motored_seo_term[title]" value="' . esc_attr( $title ) . '" maxlength="90" /><span class="motored-field__hint motored-box__counter" data-counter-for="motored-seo-term-title" data-max="60"></span>',
			__( 'Ideal: 50–60 characters. Leave blank to generate automatically.', 'motored-core' )
		);
		Ui::field(
			__( 'Meta description override', 'motored-core' ),
			'motored-seo-term-desc',
			'<textarea id="motored-seo-term-desc" data-seo-desc-input="1" name="motored_seo_term[desc]" maxlength="240">' . esc_textarea( $desc ) . '</textarea><span class="motored-field__hint motored-box__counter" data-counter-for="motored-seo-term-desc" data-max="155"></span>',
			__( 'Ideal: 130–155 characters. Leave blank to generate automatically.', 'motored-core' )
		);
		Ui::field(
			__( 'Canonical URL override', 'motored-core' ),
			'motored-seo-term-canonical',
			'<input id="motored-seo-term-canonical" type="url" name="motored_seo_term[canonical]" value="' . esc_attr( $canonical ) . '" placeholder="' . esc_attr( $term_url ) . '" />',
			__( 'Optional. Leave blank to use the clean self-referencing archive URL.', 'motored-core' )
		);
		$bot_sel = '<select id="motored-seo-term-robots" name="motored_seo_term[robots]">'
			. '<option value=""' . selected( $robots, '', false ) . '>' . esc_html__( 'Automatic (recommended)', 'motored-core' ) . '</option>'
			. '<option value="index,follow"' . selected( $robots, 'index,follow', false ) . '>' . esc_html__( 'Force index, follow', 'motored-core' ) . '</option>'
			. '<option value="noindex,follow"' . selected( $robots, 'noindex,follow', false ) . '>' . esc_html__( 'Force noindex, follow', 'motored-core' ) . '</option>'
			. '<option value="noindex,nofollow"' . selected( $robots, 'noindex,nofollow', false ) . '>' . esc_html__( 'Force noindex, nofollow', 'motored-core' ) . '</option>'
			. '</select>';
		Ui::field( __( 'Search engine indexing (robots)', 'motored-core' ), 'motored-seo-term-robots', $bot_sel );
		echo '</div>';
		Ui::box_close();
		echo '</td></tr>';
	}

	/**
	 * Saves per-term SEO overrides on product categories, tire brands and bike brands.
	 *
	 * @param int $term_id Term ID.
	 */
	public function save_term_meta( int $term_id ): void {
		if ( ! isset( $_POST[ self::NONCE_FIELD ] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ), self::NONCE_ACTION ) ) {
			return;
		}
		if ( ! current_user_can( 'manage_woocommerce' ) && ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized per field below.
		$raw   = isset( $_POST['motored_seo_term'] ) && is_array( $_POST['motored_seo_term'] ) ? wp_unslash( $_POST['motored_seo_term'] ) : array();
		$title = isset( $raw['title'] ) && is_string( $raw['title'] ) ? sanitize_text_field( $raw['title'] ) : '';
		$desc  = isset( $raw['desc'] ) && is_string( $raw['desc'] ) ? sanitize_textarea_field( $raw['desc'] ) : '';
		$canon = isset( $raw['canonical'] ) && is_string( $raw['canonical'] ) ? esc_url_raw( trim( $raw['canonical'] ) ) : '';
		$bot   = isset( $raw['robots'] ) && is_string( $raw['robots'] ) ? sanitize_text_field( $raw['robots'] ) : '';
		if ( ! in_array( $bot, array( '', 'index,follow', 'noindex,follow', 'noindex,nofollow' ), true ) ) {
			$bot = '';
		}
		self::sync_term_meta( $term_id, HeadRenderer::META_TITLE, $title );
		self::sync_term_meta( $term_id, HeadRenderer::META_DESC, $desc );
		self::sync_term_meta( $term_id, HeadRenderer::META_CANONICAL, $canon );
		self::sync_term_meta( $term_id, HeadRenderer::META_ROBOTS, $bot );
		SitemapFilters::invalidate_cache();
	}

	/**
	 * Enqueues tiny vanilla admin script on managed post/term edit screens and the SEO settings screen.
	 */
	public function enqueue_assets(): void {
		$load = false;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
		$page = isset( $_GET['page'] ) && is_string( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
		$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen detection.
		$sec = isset( $_GET['section'] ) && is_string( $_GET['section'] ) ? sanitize_key( wp_unslash( $_GET['section'] ) ) : '';

		if ( 'wc-settings' === $page && 'motored' === $tab && self::SECTION === $sec ) {
			$load = true;
		} else {
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( $screen instanceof \WP_Screen ) {
				if ( 'post' === $screen->base && in_array( $screen->id, HeadRenderer::MANAGED_POST_TYPES, true ) ) {
					$load = true;
				} elseif ( 'term' === $screen->base && in_array( (string) $screen->taxonomy, HeadRenderer::MANAGED_TAXONOMIES, true ) ) {
					$load = true;
				}
			}
		}

		if ( ! $load ) {
			return;
		}

		wp_enqueue_script(
			self::SCRIPT_HANDLE,
			MOTORED_CORE_URL . 'assets/admin/motored-seo.js',
			array(),
			\Motored\Core\Support\Assets::version( 'assets/admin/motored-seo.js' ),
			array(
				'strategy'  => 'defer',
				'in_footer' => true,
			)
		);
	}

	/**
	 * Computes storefront-accurate fallback title and description for the live SERP preview inside the post meta box.
	 *
	 * @param int    $pid       Post ID.
	 * @param string $post_type Post type slug.
	 * @return array{title:string,desc:string}
	 */
	private static function post_preview_fallbacks( int $pid, string $post_type ): array {
		$brand      = Config::brand_name();
		$sep        = Config::title_separator();
		$post_title = $pid > 0 && function_exists( 'get_the_title' ) ? trim( wp_strip_all_tags( (string) get_the_title( $pid ) ) ) : '';
		$default_d  = __( 'Auto-generated from product/page summary when left blank.', 'motored-core' );

		if ( 'product' === $post_type && $pid > 0 && function_exists( 'wc_get_product' ) ) {
			$product = wc_get_product( $pid );
			if ( $product instanceof \WC_Product ) {
				$title = ProductLabel::seo_title( $product, $brand, $sep, 65 );
				$raw_d = trim( wp_strip_all_tags( (string) $product->get_short_description() ) );
				if ( '' === $raw_d ) {
					$raw_d = trim( wp_strip_all_tags( (string) $product->get_description() ) );
				}
				$desc = '' !== $raw_d ? self::clip_preview( $raw_d, 155 ) : ProductLabel::seo_description( $product, $brand );
				return array(
					'title' => $title,
					'desc'  => $desc,
				);
			}
		}

		if ( 'motored_tire_size' === $post_type && $pid > 0 ) {
			$canon = trim( (string) get_post_meta( $pid, SizePages::META_CANONICAL, true ) );
			if ( '' !== $canon ) {
				return array(
					'title' => SizePages::seo_title( $canon, $brand, $sep ),
					'desc'  => $default_d,
				);
			}
		}

		if ( 'motored_bike' === $post_type && '' !== $post_title ) {
			return array(
				'title' => BikeRenderer::seo_title( $post_title, $brand, $sep ),
				'desc'  => $default_d,
			);
		}

		if ( $pid > 0 && (int) get_option( 'page_on_front', 0 ) === $pid ) {
			$home_t = Config::home_title();
			if ( '' === $home_t ) {
				$tagline = function_exists( 'get_bloginfo' ) ? trim( (string) get_bloginfo( 'description' ) ) : '';
				$home_t  = '' !== $tagline ? Config::org_name() . ' ' . $sep . ' ' . $tagline : Config::org_name();
			}
			$home_d = Config::home_description();
			return array(
				'title' => $home_t,
				'desc'  => '' !== $home_d ? $home_d : $default_d,
			);
		}

		$fallback_t = '' !== $post_title ? ( '' !== $brand ? $post_title . ' ' . $sep . ' ' . $brand : $post_title ) : $brand;
		$excerpt    = $pid > 0 && function_exists( 'get_the_excerpt' ) ? trim( wp_strip_all_tags( (string) get_the_excerpt( $pid ) ) ) : '';
		return array(
			'title' => $fallback_t,
			'desc'  => '' !== $excerpt ? self::clip_preview( $excerpt, 155 ) : $default_d,
		);
	}

	/**
	 * Truncates preview description text cleanly at a word boundary.
	 *
	 * @param string $text Raw text.
	 * @param int    $max  Max characters.
	 */
	private static function clip_preview( string $text, int $max ): string {
		$clean = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $clean, 'UTF-8' ) : strlen( $clean );
		if ( $len <= $max ) {
			return $clean;
		}
		$cut = function_exists( 'mb_substr' ) ? mb_substr( $clean, 0, $max - 1, 'UTF-8' ) : substr( $clean, 0, $max - 1 );
		$pos = strrpos( $cut, ' ' );
		return rtrim( false !== $pos ? substr( $cut, 0, $pos ) : $cut, ' ,.·;:' ) . '…';
	}

	/**
	 * Updates or deletes a post meta key cleanly.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Meta key.
	 * @param string $value   Sanitized value.
	 */
	private static function sync_meta( int $post_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, $key );
			return;
		}
		update_post_meta( $post_id, $key, $value );
	}

	/**
	 * Updates or deletes a term meta key cleanly.
	 *
	 * @param int    $term_id Term ID.
	 * @param string $key     Meta key.
	 * @param string $value   Sanitized value.
	 */
	private static function sync_term_meta( int $term_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_term_meta( $term_id, $key );
			return;
		}
		update_term_meta( $term_id, $key, $value );
	}

	/**
	 * Stores a short-lived admin flash notice in Support\Cache.
	 *
	 * @param bool   $ok   Success flag.
	 * @param string $text Notice text.
	 */
	private function push_notice( bool $ok, string $text ): void {
		Cache::set(
			'notice:' . get_current_user_id(),
			array(
				'ok'   => $ok,
				'text' => $text,
			),
			120,
			self::NOTICE_BUCKET
		);
	}

	/**
	 * Reads and clears the pending admin flash notice.
	 *
	 * @return array{ok:bool,text:string}|null
	 */
	private function pull_notice(): ?array {
		$key    = 'notice:' . get_current_user_id();
		$found  = false;
		$notice = Cache::get( $key, self::NOTICE_BUCKET, $found );
		if ( ! $found || ! is_array( $notice ) ) {
			return null;
		}
		Cache::delete( $key, self::NOTICE_BUCKET );
		return array(
			'ok'   => ! empty( $notice['ok'] ),
			'text' => isset( $notice['text'] ) && is_string( $notice['text'] ) ? $notice['text'] : '',
		);
	}
}
