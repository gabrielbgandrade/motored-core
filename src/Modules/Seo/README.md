# Module: Seo

## Purpose
Full-site, lightweight, Redis-compatible SEO engine (`Modules\Seo`) built directly on WordPress core and WooCommerce hooks — providing `<title>`, meta descriptions, clean canonicals, `wp_robots` (with `max-image-preview:large`), rich Open Graph / Product / Twitter tags, XML sitemap filtering + `<lastmod>`, virtual `robots.txt` crawl-budget protection, 301/302 Redirects Manager + auto-redirects on slug changes, and JSON-LD structured data (`AutoPartsStore`, `WebSite`/`SearchAction`, `BreadcrumbList`, `CollectionPage`, `Article`, `ItemList`, `FAQPage`, plus enriched WooCommerce `Product` schema) with zero frontend JS/CSS overhead.

## Public contracts
- `Seo\Config`: typed accessors for option `motored_seo` (`autoload=false`).
- `Seo\SeoContext`: `set()`, `get()`, `reset()` + filter `motored_seo_context`.
- `Seo\SiteContextBuilder`: automatic full-site SEO payload for Home, Products, Shop/Categories/Brands, Pages, Blog and Transactional views (never overwrites `BikePages` / `SizePages` / `HubLinks` contexts).
- `Seo\ProductSchemaEnhancer`: enriches WooCommerce's native `Product` JSON-LD (`woocommerce_structured_data_product`) with `Brand`, `mpn`, `itemCondition`, `seller`, gallery images and tire technical `PropertyValue`s (no duplicate `Product` node).
- `Seo\Redirects`: `add()`, `delete()`, `list_rules()`, `count_rules()`, `resolve_target()` (`sku:`, `id:`, `cat:`, `page:` references resolved at save time), `import_csv()` (`source,target[,status]`, `,` or `;`, optional header, `#` comments, max 5000 rows, dry run), `find()` (Redis-cached via `Support\Cache` bucket `seo_redirects`), `on_post_updated()` (auto-301 on slug changes).
- `Seo\SitemapFilters::INDEXABLE_META` (`_motored_indexable`): `'1'` or `'0'` controls sitemap inclusion; brand hub query cached in Redis (`seo_sitemap` bucket).
- `Seo\HeadRenderer`: per-post meta keys `_motored_seo_title`, `_motored_seo_desc`, `_motored_seo_canonical`, `_motored_seo_robots` on `product`, `page`, `post`, `motored_bike`, `motored_tire_size`.

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|---|---|---|---|
| `wp` (prio 20) | Frontend | `SiteContextBuilder::populate()` builds site-wide context when no specialized module set one | `partial` (VERIFY #124) |
| `pre_get_document_title` | Frontend | Applies `SeoContext` / per-post title overrides | `partial` (VERIFY #124) |
| `get_canonical_url` | Frontend | Emits clean base canonical URL (or per-post override) | `partial` (VERIFY #124) |
| `wp_robots` | Frontend | Enforces `noindex` on search, transactional pages, filtered archives and non-indexable landings. Preserves stricter WordPress and integration directives, including the global search visibility setting | `partial` (VERIFY #124) |
| `template_redirect` (prio 20) | Frontend with an external SEO plugin | Sends restrictive `X-Robots-Tag` directives even if the other plugin replaces the native robots meta output | Unit-tested policy; verify headers with the external plugin enabled |
| `wp_head` | Frontend | Outputs `<meta name="description">`, OG/Product/Article/Twitter tags, and `@graph` JSON-LD | `partial` (VERIFY #124) |
| `woocommerce_structured_data_product` | Frontend | Enriches WooCommerce's native `Product` JSON-LD with brand, SKU/MPN, condition, seller and tire specs | `unverified` |
| `wp_sitemaps_add_provider`, `wp_sitemaps_posts_query_args`, `wp_sitemaps_posts_entry`, `wp_sitemaps_taxonomies`, `wp_sitemaps_taxonomies_query_args` | Frontend | Removes the users and post-format sitemaps, excludes non-indexable/transactional/hidden items, adds `<lastmod>`, caches brand hub IDs in Redis | `partial` (VERIFY #125) |
| `robots_txt` | Frontend | Blocks add-to-cart actions and the faceted crawl trap (`SitemapFilters::ROBOTS_RULES`: URLs with 2+ parameters, `filter_`/`query_type_`, `orderby`, price and rating filters), inside the existing group with the provider's sitemap declaration last. Single clean filters, search and transaction pages remain crawlable so crawlers can read `noindex`. 2026-12-09: crawlers following ~120 filter links per catalog page saturated PHP in production | Verified on Studio |
| `template_redirect` (prio 1) | Frontend | Resolves cached 301/302 redirects on 404 GET/HEAD requests. The root WooCommerce aliases `/shop`, `/cart`, `/checkout` and `/my-account` fall back to the corresponding configured published pages after existing rules | `partial` (VERIFY #126) |
| `post_updated`, `transition_post_status` | Admin / Cron | Auto-creates 301 redirect on slug change; invalidates `seo_sitemap` Redis bucket | `unverified` |
| `add_meta_boxes`, `save_post`, `admin_enqueue_scripts` | Admin | "Motored SEO" meta box with live Google SERP preview on `product`, `page`, `post`, `motored_bike`, `motored_tire_size` | `unverified` |
| `admin_post_motored_seo_{add,del}_redirect`, `admin_post_motored_seo_import_redirects` | Admin | 301/302 Redirects Manager inside WooCommerce > Settings > Motored > SEO, with CSV import (file up to 2 MB) | own |
| `woocommerce_structured_data_type_for_page` | Frontend | Drops WooCommerce's footer `BreadcrumbList` on pages where this module printed its own, so a page carries one trail | WC 10 source read (`class-wc-structured-data.php`); checked on Studio |
| WP-CLI `wp motored seo import-redirects <file> [--dry-run]` | CLI | Same CSV import from a shell (e.g. the EasyPanel console) | own |

## Data model
- Option: `motored_seo` (`autoload=false`).
- Table: `{prefix}motored_seo_redirects` (migration `2026112405`, dropped on uninstall).
- Post meta: `_motored_seo_title`, `_motored_seo_desc`, `_motored_seo_canonical`, `_motored_seo_robots`, `_motored_indexable`.
- Redis cache buckets (`Support\Cache`): `seo_redirects` (1800 s TTL, bumped on add/delete) and `seo_sitemap` (3600 s TTL, bumped on post status/meta writes). Cache is never the source of truth; works cleanly with Redis down or flushed.
- The Merchant feed reads published products in batches of 100 and uses WooCommerce variation URLs for variant offers. Its XML cache uses a 30-minute TTL and invalidates on product and variation updates through WooCommerce.

## Performance and security notes
- 0 frontend JS/CSS; 0 extra SQL queries on normal 200 page views; redirect DB lookup runs only on 404 cache misses.
- External SEO plugin auto-detection (`HeadRenderer::external_seo_plugin()`) steps back cleanly if Yoast, Rank Math, AIOSEO, SEOPress or TSF is activated so tags never duplicate.
- Compatible with Flatsome (`header.php` emits no duplicate meta/canonical/OG tags) and WooCommerce native `Product` structured data.
- All admin actions enforce `manage_woocommerce` / `edit_post` + nonces; shared `Admin\Ui` + `motored-admin.css` classes only.

## How to test
- Unit tests: `tests/Unit/Modules/Seo/SeoModuleTest.php`
- Staging: `docs/STAGING-CHECKLIST.md` + `docs/VERIFY.md` (#124–#126).

## Changelog
- 2.2.0 — 2026-12-04 — Redirect CSV import (admin + `wp motored seo import-redirects`) with `sku:`/`id:`/`cat:`/`page:` targets resolved on the importing site; targets must be a path or an http(s) URL; one `BreadcrumbList` per page (WooCommerce's is dropped when ours prints). Tiendanube migration map: `docs/seo/tiendanube-redirects.csv`.
- 2.1.0 — 2026-11-26 — Phase 2 SEO: native Redis-cached Google Merchant Center XML feed (`/feed/motored-merchant/` via `MerchantFeed`), `hasMerchantReturnPolicy` (10 days AR default) + optional `shippingDetails` in `ProductSchemaEnhancer`, and per-term SEO overrides (`_motored_seo_title`, `_motored_seo_desc`, `_motored_seo_robots`) for `product_cat`, `product_brand`, and `motored_bike_brand`.
- 2.0.0 — 2026-11-26 — Full-site SEO upgrade: `SiteContextBuilder` (Home `AutoPartsStore`+`WebSite`/`SearchAction`, Products, Shop/Categories/Brands, Pages, Blog, Transactional `noindex,nofollow`), `ProductSchemaEnhancer` (Brand/MPN/NewCondition/specs), XML sitemap `<lastmod>` + `users`/hidden/transactional exclusions + Redis caching, `robots.txt` crawl-budget protection, Redis-cached 404 redirects + auto-301 on slug changes + admin Redirects Manager, and live Google SERP preview meta box across all public post types.
- 1.0.0 — 2026-11-24 — Initial core SEO module (`SeoContext`, `HeadRenderer`, `SitemapFilters`, `Redirects`, `SeoAdmin`).
