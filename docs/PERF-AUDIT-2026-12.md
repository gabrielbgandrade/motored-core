# Performance audit — server load (2026-12-09)

Scope: `motored-core` public requests, Redis object cache usage, dynamic endpoints, background jobs and SQL.
Method: local measurement with `SAVEQUERIES` on the Studio site (SQLite, **no** persistent cache, so `Support\Cache`
falls back to transients there) plus four read-only reviews (frontend path, Redis/Cache, endpoints/jobs, SQL/indexes).
Each item below was checked against the code; impact is estimated for **production with Redis**.

## Status (2026-12-09, implemented)

| # | State | What changed |
|---|---|---|
| 1 | Done | `shipping.js` caches quotes in `sessionStorage` (5 min, successful answers only); `QuoteEndpoint::remember()` skips the customer save when postcode and province are unchanged and a session exists; quote/zone limited to 40/min per IP (`Support\RateLimiter`, 429). Asset `-ship7` |
| 2 | Done | `CartLink\Restore` redirects an unsigned/invalid link to `?carrito_invalido=1` before any session work (notice shown there, no cookie); robots `Disallow: /*?*carrito=` |
| 3 | Done | `CompatCache` debounces invalidation: 1 immediate bump per request (+1 at shutdown), at most 1 per 10 s across requests, then one trailing Action Scheduler run (`motored_compat_cache_bump`) |
| 4 | Done | `ProductSearch::index()` keeps one `{ver, docs}` entry (no orphaned blobs, TTL 1 h), rebuilt under a lock while others serve the previous docs; `search()` memoized per request; query capped at 80 chars |
| 5 | Done | A dirty facet snapshot is served and rebuilt by Action Scheduler (`motored_catalog_snapshot_rebuild`, deduped per cooldown); a cold miss waits ≤1 s for the lock holder |
| 6 | Done | `/filters/suggest` 90/min per IP, `q` capped; robots `Disallow: /*?s=` and `/wp-json/motored/` |
| 7 | Done | `Cache::remember_locked()` (lock + last good value outside the bucket version); used by `CompatCache::remember`, Merchant feed, sitemap brand terms, stories HTML |
| 8 | Partial | `sibling_pages` cached in the catalog bucket. Product grids keep one `WP_Query` per position: their posts are already primed by `Availability`, so each is one PK query |
| 9 | Done | `ProductIndexRepository::find_many()` caches rows per product (`Cache::get_many` → `wp_cache_get_multiple`, `false` for non-tires), dropped on upsert / stock update / delete |
| 10 | Done | `INSERT … ON DUPLICATE KEY UPDATE` |
| 11 | Done | `Options` primes every registered `motored_*` option in one `wp_prime_option_caches()` call and memoizes the merged array |
| 12 | Done | `resolve_full_size_label` reads `get_post_meta()`; `TireCard::for_product()` memoized per request. `tire_properties` unchanged (term cache already primed by the loop) |
| 13 | Partial | Indexability batch primes meta in one query; debounce 5 → 15 min. Slug lookups still one per post |
| 14 | Partial | Recovery scanner scheduled only while the module is on (also on settings save). Stories purger kept at 15 min: it is one indexed query and enforces the 24-hour deletion promise |
| 15 | Partial | Purge query gets an outer `updated_gmt` range (index walk). Events `KEY (recovery_id)` already includes the PK in InnoDB; `MAX(created_gmt)` stays (admin only; sync inserts out of order). Fitments index left (needs a migration for a small write gain) |
| 16 | Covered | The `Options` memo removes the repeated option reads; the rest are WordPress in-memory caches |
| 17 | Done | Stories views beacon 20/min per IP |
| 18 | Deferred | Lazy garage drawer needs a theme contract change (`window.Motored.garage` is read by the header) |
| 19 | Done | Status screen row "Object cache responding" (write + forced read) |

Local after-profile (SQLite, no Redis, so items 3–9 do not show here): shop 136 → 121 queries (motored 33 → 18),
search 124 → 119, product 144 → 139, home 91 → 89, cart 89 → 87.

## Baseline (local, queries per request: total / from motored-core)

| Page | Total | Motored | Main motored callers |
|---|---|---|---|
| Home | 91 | 16 | `Options::all` 7, `Seo\Config::org_logo` 2, `Stories\Storage::media_urls` 2, `garage_url` 2 |
| Shop | 136 | 33 | `resolve_full_size_label` 12 (1 per card), `Options::all` 8, `TireCard::attribute` 4, facet snapshot |
| Single product | 144 | 41 | `Options::all` 12, `ProductIndexRepository::find_many` 3, `TireCard` 4 + `tire_properties` 2–5, gallery 5 |
| Bike page | 124 | 68 | candidates query, `Availability::prime` 5, one `WP_Query` per position, `sibling_pages`, `query_other_bikes` |
| Cart | 89 | 9 | `Options::all` 7, `garage_url` 2 |

Seven plugin scripts load on every page except checkout (the header fires `motored_garage_trigger`, which mounts the
garage drawer and its scripts).

## Priority 1 — high impact, low risk

1. **Shipping auto-quote on every product view** (`assets/js/shipping.js` `init()` → `quote()`;
   `Shipping/QuoteEndpoint.php:25-61,122-152`). A returning visitor with a saved postcode sends a POST
   `wc-ajax=motored_shipping_quote` on each product page (full WP+WC boot, `nocache_headers`), and the handler always
   calls `remember()`: `WC_Customer::save()` + session cookie, i.e. a `wp_woocommerce_sessions` write.
   Fix: client cache of the quote in `sessionStorage` (product|variation|qty|postcode, ~10 min); call `remember()` only
   when the postcode differs from the session's; short server cache by product+zone; per-IP limiter.
2. **`?carrito=` creates a session before checking the signature** (`CartLink/Restore.php:34-53`). Any
   `?carrito=x` sets the session cookie (DB row), adds a notice and redirects, uncached. robots.txt does not cover it.
   Fix: parse first; on an invalid link redirect without notice/session; add `Disallow: /*?*carrito=`.
3. **Cache bump storm during ERP imports** (`ProductIndexRepository.php:148,181,199`, `CompatCache::bump_matches`).
   Every changed index row or stock flip replaces the `compat_matches` version: N products → N full invalidations,
   so match lists are recomputed continuously while the import runs (old keys linger until TTL).
   Fix: mark dirty and bump once at `shutdown`, at most once per ~15 s across requests (`Cache::add` gate). Same pattern
   for `bump_catalog()` (≈25 call sites in `CatalogRepository`).
4. **Search index churn and rebuild race** (`CatalogFilters/ProductSearch.php:117-139`,
   `SnapshotInvalidator.php:247,262-284`). The index key uses `SnapshotInvalidator::version()` (`sizes_ver`), which
   `finish_rebuild()` resets to `time()` after every facet rebuild (up to 1/min while stock flips), so the search index
   is thrown away and every concurrent search rebuilds it (2–3 catalog-wide queries, no lock). `search()` is also run
   twice per search page (`QueryFilter.php:54` and `FilterRenderer.php:579`) with no memo.
   Fix: key by the dirty generation, lock the rebuild and serve the previous copy, memo `search()` per request
   (+ short cache by normalized query).
5. **Facet snapshot rebuilt inside a customer request** (`FacetEngine.php:61-96`, `SnapshotInvalidator`). After any
   tracked change the next visitor pays the full-catalog rebuild; on a cold miss (eviction) every worker runs
   `build_snapshot_from_db` (stampede, line 95).
   Fix: rebuild in one deduped Action Scheduler job; requests always read the last snapshot; on a cold miss only the
   lock winner builds.
6. **Public search endpoints and crawl surface** (`CatalogFilters/RestController.php:273-330,624-665`, `?s=`).
   `/filters/suggest` and product search run a full in-PHP scan per distinct query, with no rate limit; random queries
   defeat the per-query cache. robots.txt allows `?s=` and the REST routes.
   Fix: per-IP limiter (429), normalize/cap `q`, `Disallow: /*?s=` and `/*?*post_type=product`.

## Priority 2 — medium

7. **`Cache::remember()` has no lock / stale grace** (`Support/Cache.php:94-103`). When a bucket is bumped, all workers
   recompute at once: Merchant feed XML, compat catalog lists, size/hub URL maps, story HTML.
   Fix: `remember_locked()` storing `{v, exp}` with a grace TTL; the lock winner recomputes, others serve stale
   (persistent cache only; DB stays the source of truth).
8. **Bike pages compute everything live** (`BikePages/BikeRenderer.php:372-456,795,947,1166`). `sibling_pages` is an
   uncached join on `wp_postmeta.meta_value`; availability, summary, hub/size links and one `WP_Query` per position run on
   every view. Fix: cache the derived block per bike post (~2 min, matches bucket), one `WP_Query` for all ids.
9. **`ProductIndexRepository::find_many` never cached** (`:55-98`): 1–3 joined queries per page. Fix: per-product
   cache with `wp_cache_get_multiple`, deleted on `upsert`/`update_stock_status`/`delete`.
10. **`REPLACE INTO` on the product index** (`ProductIndexRepository.php:137`): delete+insert touches 4 secondary
    indexes per changed row. Fix: `INSERT … ON DUPLICATE KEY UPDATE`.
11. **Module options read one by one** (`Support/Options.php:110-116`): 7–12 Redis GETs per page. Fix: one
    `wp_prime_option_caches()` of the registered `motored_*` options on the first read (WP ≥ 6.4; plugin requires 6.8;
    present in the stubs) and memo the merged array.
12. **Per-card attribute/meta reads**: `resolve_full_size_label` uses `$product->get_meta()` (local: 1 SQL per card;
    with Redis WooCommerce caches product meta, so 1 GET per card); `TireCard::attribute` and
    `ProductSchemaEnhancer::tire_properties` call `get_attribute()` up to 14× per product. Fix: `get_post_meta()` (primed
    by the loop) and a shared per-request term memo.
13. **Bike indexability sweep** (`BikePageSync.php:91-99,355-406`): every 5 min while stock flips, it walks all bike
    posts with per-post meta reads and one query per slug. Fix: prime meta per batch, batch slug lookups, longer debounce,
    sweep only models linked to the changed product.

## Priority 3 — low

14. Recurring jobs run when the module is off: Stories `Purger` every 15 min, Recovery `Scanner` 15 min (exits early).
    Schedule only when enabled; Purger at the next expiry or hourly.
15. Recovery tables: purge query `OR` + `NOT IN` scans by PK (`Repository.php:553-564`); `MAX(created_gmt)` without
    index (`:376`); events need `KEY (recovery_id, id)`. `compat_fitments.version_id` index is redundant.
16. Per-request memos: `garage_url()` (called 3×, 2 reads each), `Seo\Config::org_logo`, `Stories\Storage::media_urls`,
    `PaymentPlans\Config::plans()` per card.
17. Stories views beacon and wc-ajax endpoints: add a cheap per-IP throttle.
18. Garage drawer + 4 scripts on every page: lazy-load on first `[data-motored-garage-open]` click. Needs a theme
    contract change (the header reads `window.Motored.garage`), so plan it separately.
19. Without Redis the Merchant feed, facets and search are rebuilt on every hit (by design); production must keep the
    Redis drop-in connected (`Cache::is_persistent()`), worth a health row in the Status screen.

## Checked and fine

No `wp_cache_flush`; version tokens are the only no-expiry keys (1 per bucket); `add()` locks have bounded TTLs;
`terms_hash` skips unchanged products; ProductIndexSync chunks >20 dirty ids into AS jobs; no guest session or cookie on
ordinary pageviews other than items 1–2; no external HTTP in customer requests; `checkout-capture.js` is debounced and
rate limited; admin-post handlers are capability + nonce gated; migrations run only on activation/`admin_init`.
