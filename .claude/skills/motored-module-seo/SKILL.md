---
name: motored-module-seo
description: Rules for Modules\Seo (titles, meta descriptions, canonicals, wp_robots, OG, JSON-LD, wp_sitemaps filtering, product image sitemap, MerchantFeed, 404 redirects, CrawlCleanup, IndexNow, llms.txt). Use when editing src/Modules/Seo.
---

# Module Seo
Read `src/Modules/Seo/README.md` first.

- **Core-first & zero bloat:** built exclusively on WordPress core (`pre_get_document_title`, `get_canonical_url`, `wp_robots`, `wp_sitemaps_*`). Never fork third-party SEO plugins; 0 frontend JS/CSS; never read options on `init` (`MerchantFeed::register_feed()` registers unconditionally).
- **Query & context budget:** 0 DB queries on unrelated 200 requests. `Redirects::maybe_redirect()`, `IndexNow::serve_key_file()`, and `LlmsTxt::maybe_serve()` run only when `is_404()` is true. `SeoAdmin` never registers on `admin-ajax.php`.
- **Canonical vs noindex discipline:** never emit `<link rel="canonical">` or `max-image-preview`/`max-snippet` directives on `noindex` views (`filter_canonical_url()` returns `false`). Search (`is_search()`) is always evaluated before `is_shop()` / catalog archives.
- **Landing-page & local schema rules:** never emit `Product` schema on `motored_bike` or `motored_tire_size` landing pages (`WebPage`, `ItemList`, `BreadcrumbList`, `Motorcycle`, `FAQPage` only); never emit `FAQPage` without visible FAQ items; upgrade `Organization` to `['AutoPartsStore', 'Organization']` only when a complete address (`street`, `postcode`, `city`/`region`) is configured. Always keep `Organization` + `WebSite` connected via `@id` (`#organization`, `#website`) across indexable pages and merge `#organization` into WooCommerce `Offer.seller`.
- **Theme contract (`motored_seo_org_logo`, 1.32):** `Config::org_logo()` falls back to `apply_filters( 'motored_seo_org_logo', '' )` so themes with non-core logo mods (e.g. Flatsome `site_logo`) supply the logo without plugin theme-coupling.
- **Crawl cleanup & feeds:** `CrawlCleanup` must never redirect or alter `MerchantFeed::FEED_SLUG` (`motored-merchant`). `robots.txt` rules insert strictly inside `User-agent: *` and never use blanket `Disallow: /*?*&` (which blocks UTM/ad query strings).
- **Async indexing:** `IndexNow` never sends synchronous HTTP inside customer or admin requests — batch via `Support\Cache` + `Integration\ActionScheduler` (`motored_seo_indexnow_submit`).
- **Redirect rules & imports:** UTF-8 normalized paths, chain flattening on single `add()`, attribution params (`utm_*`, `gclid`, `fbclid`) preserved, CSV `source,target[,status]` with `sku:`/`id:`/`cat:`/`page:` resolved on import; standalone forms render in `woocommerce_after_settings_motored` (outside `#mainform`).
- **Deduplication & coexistence:** drop WooCommerce's `breadcrumblist` and `website` via `woocommerce_structured_data_type_for_page` when ours print; step back automatically when a full SEO plugin is active (`HeadRenderer::external_seo_plugin()`).
- **Admin UI:** `SeoAdmin` uses `Admin\Ui` + `motored-admin.css` only (`SharedAdminUiTest`); `AdminAssets` loads `motored-admin.css` on managed `term` screens (`MANAGED_TAXONOMIES`) as well as post edit screens.
- After changes: `composer check`, `motored-review`, update `docs/VERIFY.md` and `docs/PROJECT.md`.
