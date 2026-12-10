<?php
/**
 * Seo module bootstrap.
 *
 * @package Motored\Core
 */

namespace Motored\Core\Modules\Seo;

use Motored\Core\Contracts\Module;
use Motored\Core\Support\Context;
use Motored\Core\Support\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Registers lightweight full-site SEO hooks strictly by request context (0 extra queries on normal requests, Redis-cached).
 */
final class SeoModule implements Module {

	/**
	 * Module identifier.
	 */
	public function id(): string {
		return 'seo';
	}

	/**
	 * Loads on frontend, wp-admin (incl. Quick Edit admin-ajax), cron, REST and CLI; skips public wc-ajax.
	 *
	 * @param Context $context Request context.
	 */
	public function should_load( Context $context ): bool {
		return $context->is_frontend() || $context->is_admin() || $context->is_cron() || $context->is_rest() || $context->is_cli();
	}

	/**
	 * Attaches context-specific SEO hooks (zero option reads or SQL queries during register).
	 */
	public function register(): void {
		Options::register_defaults( Config::OPTION_KEY, Config::DEFAULTS );
		$context = new Context();

		if ( $context->is_frontend() ) {
			( new SiteContextBuilder() )->register();
			( new HeadRenderer() )->register();
			( new ProductSchemaEnhancer() )->register();
			( new SitemapFilters() )->register();
			( new MerchantFeed() )->register();
			( new CrawlCleanup() )->register();
			( new LlmsTxt() )->register();
			( new IndexNow() )->register_frontend();
			add_action( 'template_redirect', array( new Redirects(), 'maybe_redirect' ), 1 );
		}

		// Admin screens and admin-post only: skip admin-ajax (Heartbeat, Quick Edit) so SeoAdmin/MerchantFeed stay idle there.
		if ( $context->is_admin() && ! $context->is_ajax() ) {
			( new SeoAdmin() )->register();
			// The feed rule must also exist in admin, or saving Settings > Permalinks drops it.
			( new MerchantFeed() )->register();
			add_action( 'admin_init', array( MerchantFeed::class, 'maybe_flush_rewrites' ) );
			foreach ( array( 'add_option_motored_seo', 'update_option_motored_seo' ) as $opt_hook ) {
				add_action( $opt_hook, array( MerchantFeed::class, 'invalidate_cache' ) );
				add_action( $opt_hook, array( SitemapFilters::class, 'invalidate_cache' ) );
				add_action( $opt_hook, array( IndexNow::class, 'on_settings_saved' ) );
			}
		}

		if ( $context->is_cli() ) {
			CliCommands::register();
		}

		// Mutation / background contexts (admin screens, Quick Edit admin-ajax, REST/ERP sync, Action Scheduler cron, CLI).
		if ( $context->is_admin() || $context->is_cron() || $context->is_rest() || $context->is_cli() ) {
			add_action( 'post_updated', array( Redirects::class, 'on_post_updated' ), 10, 3 );
			add_action( 'edit_terms', array( Redirects::class, 'capture_term_url' ), 10, 2 );
			add_action( 'edited_term', array( Redirects::class, 'on_term_edited' ), 10, 3 );
			add_action( 'transition_post_status', array( SitemapFilters::class, 'on_post_status_transition' ), 10, 3 );
			add_action( 'transition_post_status', array( MerchantFeed::class, 'on_post_status_transition' ), 10, 3 );
			add_action( 'transition_post_status', array( IndexNow::class, 'on_post_status_transition' ), 10, 3 );
			add_action( 'woocommerce_update_product', array( MerchantFeed::class, 'invalidate_cache' ) );
			add_action( 'woocommerce_new_product_variation', array( MerchantFeed::class, 'invalidate_cache' ) );
			add_action( 'woocommerce_update_product_variation', array( MerchantFeed::class, 'invalidate_cache' ) );
			( new IndexNow() )->register_worker();
		}

		// Stock transitions can also occur during customer checkout: invalidate feed immediately.
		add_action( 'woocommerce_product_set_stock_status', array( MerchantFeed::class, 'invalidate_cache' ) );
		add_action( 'woocommerce_variation_set_stock_status', array( MerchantFeed::class, 'invalidate_cache' ) );
	}
}
