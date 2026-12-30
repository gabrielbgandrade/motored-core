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

## 2026-12-30 — Faceted navigation, Redis write/egress storm and crawl-trap hardening

Scope: production incident investigation (`motored.ar`: 135–155% Docker CPU, Load 5.17/7.08/6.91, ~1.65M Redis keys,
131M commands in ~14h, 3,188 ops/s, ~406 GB Redis egress, 162 GB disk writes, 920 MB Redis RAM, 315 RDB saves,
`maxmemory:0`, `maxmemory-policy:noeviction`; GET 78.7M, MGET 38.4M, SET 10.1M, INCRBY 1.92M, SETEX 690k, ZADD 489k).

### Proven root causes in `motored-core`

1. **Uncompressed `FacetEngine` snapshot (~921.5 KB per read):** serialized PHP payload stored raw in Redis and
   fetched on catalog/filter renders. At ~450k hits that single key accounts for ~414 GB egress, matching the observed
   ~406 GB Redis egress. Compressed with `gzcompress( wp_json_encode( $snapshot ), 1 )` → **43.5 KB** (`-95.3%`), with
   legacy raw-array read fallback and zero `unserialize()` gadget surface.
2. **Unbounded popularity counter writes (`FilterPopularity::record()`):** wrote/incremented Redis keys on every
   filtered request across all facets and arbitrary multi-value combinations (driving `SET`/`INCRBY`/`EXISTS` churn
   and unbounded key cardinality during bot crawls). Restricted to `TRACKED_FACETS` (7 facets used by `quick_items()`),
   shallow requests (`<= 2` groups, `<= 2` values/group), and 1-in-10 sampling; `scores()` now uses one batched
   `Cache::counters()` (`MGET`) call plus per-request memoization.
3. **Unnormalized, unguarded faceted URLs (`FilterState`, `QueryFilter`, `FilterGuard`):** permuted query parameters,
   unsorted comma-separated values, redundant archive brand args, abusive parameter/value counts, malformed array inputs,
   nonexistent slugs, and extreme pagination bypassed cache reuse and triggered unnecessary WooCommerce lookup SQL and
   facet work. Added canonical normalization, proportional `FilterGuard` limits (returning cacheable `400` with
   `X-Robots-Tag: noindex, nofollow`), idempotent `301` redirects for non-canonical permutations, `X-Robots-Tag: noindex, follow`
   for filtered pages, and `woocommerce_enable_post_clause_filtering = false` when a requested term does not exist.
4. **Crawlable combinatorial anchor explosion (`FilterRenderer`):** sidebar rendered `<a href="...">` links for
   every facet option at arbitrary depth. Inactive options now render as `<button type="button" class="motored-opt">`
   (no `href`) when `filter_group_count() >= 2 || total_value_count() >= 3` or for `ADVANCED_FACETS` when any filter is
   active; active chips remain removable `<a class="motored-opt is-active" rel="nofollow">`.
5. **Redundant reads/queries and long negative TTLs:**
   - `FilterRenderer::archive_scope()` eliminated `get_objects_in_term()` on `product_brand` archives (passed `brand_slugs`
     directly to `FacetEngine`).
   - `FacetEngine` consolidated `kit_pairs_<ver>` into single-key `kit_pairs_v1`, memoized `on_sale_id_map()`, and
     replaced per-product `array_flip`/`array_fill_keys`/`array_intersect_key` churn with direct `foreach`/`isset` loops.
   - `SnapshotInvalidator::should_rebuild_now()` batches reads via `Cache::get_many()` (`MGET`) with per-request memo.
   - `MatchEngine::bike_profile_many()` fixed unknown slugs to use `NEGATIVE_TTL` (60 s) instead of `TTL_CATALOG` (6 h).
   - `Compatibility\RestController` validates `brand_id` against cached `rest_brands` before querying/caching and skips
     persisting empty `get_years()` results for nonexistent `model_id`s.
   - `Seo\SitemapFilters` added `kit_trasera=` / `kit_delantera=` to `ROBOTS_RULES`; `Seo\Redirects::record_404()`
     skips `filter_`/`query_type_` URIs and known non-empty bot user agents.

### Discarded hypotheses & out-of-scope causes

- **`ZADD` (488,759):** 0 calls in `motored-core/src`. Originates from `plugins/redis-cache/includes/class-metrics.php:216`
  (Redis Object Cache metrics enabled).
- **Extra `GET` on every `INCRBY`:** `plugins/redis-cache/includes/object-cache.php:2690-2691` calls `incrBy()`
  followed by `get()` on every `wp_cache_incr()`. `Cache::incr()` keeps `wp_cache_add()` first because `incrBy()` does
  not set a TTL.
- **Infrastructure settings (outside plugin scope):** `maxmemory:0`, `maxmemory-policy:noeviction`, 315 RDB saves /
  162 GB disk writes, and Nginx `fastcgi_cache_key "$scheme$request_method$host$request_uri"` (unsorted/redundant query
  strings fragment FastCGI Cache).
- **Native WooCommerce & theme links:** `WC_Query::get_layered_nav_chosen_attributes()` and
  `Filterer::filter_by_attribute_post_clauses()` process `filter_*`/`query_type_*` URLs; theme shortcodes/headers emit
  `?filter_uso=...&query_type_uso=or`.

### Measured before vs. after (isolated CLI harness)

Environment: PHP 8.4.28, 2,000-product synthetic catalog, instrumented in-memory Redis fake mirroring
`plugins/redis-cache/includes/object-cache.php` (no live MariaDB/Redis daemon in sandbox; **zero** Docker/TCP latency).

| Scenario / Metric | Before | After | Delta |
|---|---:|---:|---:|
| **`bot_1000`** (500 combos × 2 permutations) `wall_ms` | 11,237.49 | 3,370.55 | -70.0% |
| `bot_1000` `cpu_ms` | 11,236.05 | 3,370.32 | -70.0% |
| `bot_1000` `sql_queries` | 2,501 | 208 | -91.7% |
| `bot_1000` `redis_cmds` | 21,568 | 426 | -98.0% |
| `bot_1000` `redis_get` | 10,501 | 417 | -96.0% |
| `bot_1000` `redis_set` | 63 | 6 | -90.5% |
| `bot_1000` `redis_incrby` | 5,500 | 0 | -100.0% |
| `bot_1000` `redis_read_mb` | 899.1 | 8.75 | -99.0% |
| `bot_1000` `redis_write_mb` | 0.90 | 0.04 | -95.6% |
| `bot_1000` `crawlable_links` | 19,302 | 2,277 | -88.2% |
| `bot_1000` `redis_keys_final` | 62 | 5 | -91.9% |
| `bot_1000` `redis_mem_kb` | 926.6 | 43.9 | -95.3% |
| `bot_1000` `unique_canonical_urls` | 1,000 | 500 | -50.0% |
| `bot_1000` `redirects` (cacheable 301) | 0 | 793 | — |
| Cold `no_filter_cat` SQL / Redis mem (KB) | 3 / 921.8 | 2 / 43.9 | -1 SQL / -95.2% |
| Cold `no_filter_brand` SQL / Redis mem (KB) | 4 / 921.8 | 2 / 43.9 | -2 SQL / -95.2% |
| Cold `combos_catalog` SQL / Redis mem (KB) | 4 / 929.5 | 3 / 51.6 | -1 SQL / -94.4% |
| Warm `no_filter_brand` SQL / cmds / read (KB) | 3 / 4 / 921.5 | 1 / 3 / 43.6 | -2 SQL / -95.3% read |
| Warm `two_filters` SQL / cmds / links | 2 / 12 / 11 | 1 / 2 / 5 | -50% SQL / -83% cmds |
| Warm `multi_filters_prod_ex1` (301) ms / SQL / cmds | 9.40 / 2 / 28 | 0.17 / 0 / 0 | short-circuited |
| Warm `multi_values_prod_ex2` (301) ms / SQL / cmds | 5.48 / 3 / 21 | 0.03 / 0 / 0 | short-circuited |
| Warm `equiv_order_b` (301) ms / SQL / cmds | 7.85 / 2 / 11 | 0.10 / 0 / 0 | short-circuited |
| Warm `paged_2` (301) ms / SQL / cmds | 6.95 / 2 / 8 | 0.11 / 0 / 0 | short-circuited |
| Warm `abusive_10_values` (400) ms / SQL / cmds | 5.18 / 3 / 45 | 0.08 / 0 / 0 | rejected early |
| Warm `abusive_9_groups` (400) ms / SQL / cmds | 8.41 / 3 / 35 | 0.02 / 0 / 0 | rejected early |
| Warm `abusive_malformed_array` (400) ms / SQL / cmds | 9.75 / 2 / 4 | 0.01 / 0 / 0 | rejected early |
| Warm `paged_999` (400) ms / SQL / cmds | 7.49 / 2 / 8 | 0.03 / 0 / 0 | rejected early |
| Warm `invalid_nonexistent_slug` `post_clauses_on` | `true` (SQL 2) | `false` (SQL 1) | skipped lookup JOIN |

**Codec trade-off note:** in single warm *in-memory* hits (no network/TCP Redis hop), `gzcompress` + `json_decode()`
adds ~3–4 ms CPU over raw PHP `unserialize()` (e.g., `no_filter_brand`: 6.14 → 12.46 ms; `no_filter_cat`: 16.39 →
28.58 ms; `two_filters`: 8.30 → 10.55 ms; `stock_only`: 9.73 → 13.01 ms; `combos_catalog`: 6.47 → 11.16 ms;
`moto_compat`: 7.10 → 11.18 ms; `moto_unknown`: 6.10 → 10.03 ms; `invalid_nonexistent_slug`: 7.48 → 11.46 ms).
Micro-benchmark (2,000 products, 50 decodes): `raw_ser` 976.4 KB / 9.05 ms vs. `gz_json` **9.5 KB / 10.14 ms** vs.
`gz_ser_L1` 16.1 KB / 10.69 ms vs. `gz_ser_L6` 14.2 KB / 10.44 ms. In production over Docker TCP, shrinking Redis
egress by 878 KB per request outweighs the small local CPU cost while eliminating `unserialize()` gadget exposure.

### Verification

- `npm test`: 80/80 pass.
- Sequential `./vendor/bin/phpunit`: 1,376/1,377 pass (single failure in new `MatchEngineTest` case fixed and re-run:
  9/9 pass, 43 assertions).
- PHPCS on all 13 touched PHP files: 13/13 clean (0 errors, 0 warnings after fixing alignment in
  `SnapshotInvalidator.php`).
- Scoped PHPStan level 8 (`--memory-limit=512M` on 13 touched files): 0 new errors (1 pre-existing uncommitted error in
  `QueryFilter.php:228`).

### Infrastructure recommendations (not applied to production)

- **Redis:** set bounded `maxmemory` (e.g., `512mb`), `maxmemory-policy allkeys-lru`, relax RDB `save` frequency /
  disable snapshots if cache-only, and disable `WP_REDIS_METRICS` to stop `ZADD` traffic from `redis-cache`.
- **Nginx:** normalize or drop unrecognized query args before `fastcgi_cache_key`, cache `301` and `400` responses
  briefly (`fastcgi_cache_valid 301 10m; fastcgi_cache_valid 400 5m;`), and rate-limit heavy filtered endpoints.
- **Cloudflare:** WAF/rate-limiting rules for high-entropy `filter_*` bursts and bot challenges independent of User-Agent.
- **PHP-FPM:** right-size `pm.max_children` to 2 vCPUs / 8 GB RAM and verify `opcache` sizing after Redis pressure drops.

### Pre-deploy final review & remediations (2026-12-30)

Six pre-deploy defects were identified and fixed before sign-off (production infra untouched: Cloudflare protection,
1 GB Redis with `allkeys-lru` and persistence disabled, and `WP_DEBUG` fix are already handled outside the plugin):

1. **Bidirectional cache key versioning (`FacetEngine`):** renamed `SNAPSHOT_KEY` / `SNAPSHOT_SEARCH_KEY` from `v1` to
   `facet_snapshot_v2` / `facet_snapshot_search_v2` (disjoint from legacy `v1` keys). Rolling deploys and rollbacks
   never overwrite each other or trigger `COLD_WAIT` sleeps, with zero `FLUSHALL`/`FLUSHDB`.
2. **Unified canonical URL ordering & `+` preservation (`FilterGuard`, `FilterState`, `catalog-filters.js`):** removed
   `ksort()` from `FilterGuard::canonical_redirect_url()` and aligned `catalog-filters.js::buildUrl()` to the exact
   `FilterState::to_query_args()` order (`extra` → `moto`/`pos` → `ATTRIBUTE_SLUGS` → `product_brand` → `oferta` →
   `stock` → `kit_medida` → `kit_trasera`/`kit_delantera` → `paged`/`product-page`). Unescaped `%2B` only for
   `kit_medida` so literal `+` in `?s=` search queries stays `%2B` and idempotent. Plugin-built URLs produce zero 301s.
3. **Proportional `FilterGuard` limits & pretty pagination:** bumped `FilterState::MAX_EXTRA_PARAMS` to `16` and
   recalibrated `FilterGuard` to `MAX_QUERY_STRING_BYTES = 2048`, `MAX_QUERY_PARAMS = 36`, `MAX_FILTER_GROUPS = 13`,
   `MAX_VALUES_PER_FACET = 8`, `MAX_TOTAL_VALUES = 20`, `MAX_UNKNOWN_FILTER_PARAMS = 3`, `MAX_FILTERED_PAGE = 50`.
   `QueryFilter::guard_and_normalize_query()` now also passes `(int) $query->get( 'paged' )` to catch `/page/999/`.
4. **Header deduplication (`QueryFilter::send_noindex_header()`):** switched `header( 'X-Robots-Tag: noindex, follow', true )`
   to replace duplicates instead of appending.
5. **Button CSS reset (`assets/css/catalog-filters.css`):** expanded `.motored-filters button.motored-opt, button.motored-opt`
   to explicitly reset `margin`, `min-height`, `padding`, `font-size: 0.92em`, `font-weight`, `line-height`,
   `letter-spacing`, `text-transform: none`, `border-radius: 0`, and `box-shadow: none` (zero `!important`, zero bare colors).
6. **Bounded 404 bot UA regex (`Seo\Redirects::record_404()`):** replaced unanchored substrings (`bot`, `preview`, etc.)
   with word-bounded crawler/HTTP-client tokens so legitimate 404s from devices like `CUBOT P80` and
   `Safari Technology Preview` remain tracked.

#### 2-hop HTTP flow benchmark (PHP 8.4.28, 2,000 synthetic products, `facet_snapshot_v2`, Redis mem 40.1 KB)

- **Legitimate canonical `200` direct (9/9):** `0` redirects, `post_clauses_on: true`, 1–2 SQL, 2–8 Redis cmds, 31.5–39.7 KB read
  (including `all_13_ui_groups_valid`: 9.264 ms, 2 SQL, 2 Redis cmds, 31.5 KB).
- **Normalized `301 → 200` (all loop-free, `0` SQL / `0` Redis on Hop 1):**
  - `multi_filters_prod_ex1`: Hop 1 `0.123 ms` + Hop 2 `9.359 ms` = **`9.482 ms`** total (1 SQL, 2 cmds, 31.5 KB)
  - `multi_values_prod_ex2`: Hop 1 `0.112 ms` + Hop 2 `9.483 ms` = **`9.595 ms`** total (1 SQL, 2 cmds, 31.5 KB)
  - `equiv_order_b`: Hop 1 `0.107 ms` + Hop 2 `10.087 ms` = **`10.194 ms`** total (1 SQL, 2 cmds, 31.5 KB)
  - `paged_2`: Hop 1 `0.139 ms` + Hop 2 `11.187 ms` = **`11.326 ms`** total (1 SQL, 2 cmds, 31.5 KB)
  - With FastCGI caching canonical `200` responses, subsequent permutations incur only Hop 1 (`~0.11–0.14 ms`).
- **Invalid / abusive:** all 6 structural/pagination abuse cases rejected `400` in `0.009–0.089 ms` (0 SQL, 0 Redis),
  including `paged_999_pretty` (`0.009 ms`); `invalid_nonexistent_slug` skipped lookup clauses (`post_clauses_on: false`).

#### Snapshot codec CPU impact (N=30 warmed-up, median / p95, including outer phpredis `serialize`/`unserialize`)

| Catalog size | Codec | Payload | Encode median / p95 (ms) | Decode median / p95 (ms) |
|---:|---|---:|---:|---:|
| 500 | `raw_serialize` | 228.2 KB | 0.674 / 1.014 | 1.172 / 1.905 |
| 500 | `gz_json` | **9.1 KB** (-96.0%) | 1.031 / 1.287 | 1.757 / 2.351 |
| 500 | `gz_serialize` | 11.9 KB | 1.309 / 1.528 | 1.667 / 2.833 |
| 1,000 | `raw_serialize` | 454.5 KB | 1.329 / 1.497 | 3.729 / 5.176 |
| 1,000 | `gz_json` | **16.6 KB** (-96.3%) | 2.069 / 2.335 | 4.530 / 5.186 |
| 1,000 | `gz_serialize` | 21.7 KB | 2.484 / 2.786 | 4.478 / 5.506 |
| 2,000 | `raw_serialize` | 909.3 KB | 2.522 / 3.023 | 8.029 / 9.220 |
| 2,000 | `gz_json` | **31.5 KB** (-96.5%) | 3.853 / 4.367 | 9.716 / 10.713 |
| 2,000 | `gz_serialize` | 41.4 KB | 4.662 / 5.399 | 9.294 / 10.937 |

`gz_json` adds only `+0.59 ms` (500), `+0.80 ms` (1,000), and `+1.69 ms` (2,000) median decode CPU over `raw_serialize`
while reducing Redis payload by **96.0–96.5%**, outperforming `gz_serialize` in size (24% smaller at 2,000) and avoiding
inner PHP `unserialize()` gadget surface.

#### Verification & deploy / rollback runbook

- `npm test`: **80/80 pass** (5.88 s).
- PHPCS (13 touched PHP files): **13/13 clean** (2.03 s, 44 MB).
- Scoped PHPStan level 8 (`--memory-limit=512M`): **0 new errors** (1 pre-existing uncommitted error in `QueryFilter.php:228`).
- Full sequential `./vendor/bin/phpunit`: **1,377 tests, 8,972 assertions, 0 failures, 0 errors, 1 pre-existing deprecation** (45.2 s, 101.50 MB).
- Local `php -S` browser harness (`desktop 1280×800`, `mobile 375×812`, keyboard `Tab`+`Space`, `popstate` Back/Forward,
  1-hop `301`, `400`, `?nojs=1`): **all checks pass**, 0 JS console errors.
- **Safe deploy (zero `FLUSHALL`/`FLUSHDB`):** deploy `motored-core` to staging first; `facet_snapshot_v2` keys build on
  first miss without touching legacy `v1` keys. Confirm in staging with real WordPress + MariaDB + Redis (`SAVEQUERIES`
  and `wp_using_ext_object_cache() === true`) that guards skip `WC_Query` lookup SQL on abusive/impossible URLs, cache
  consistency holds after WooCommerce/ERP updates, and `X-Robots-Tag` headers are non-duplicated.
- **Safe rollback:** revert only the changed plugin files (or restore the previous plugin release). Because `v2` keys are
  disjoint from `v1`, rolled-back workers immediately read/rebuild legacy `facet_snapshot_v1` without clearing Redis.
- **Environment boundary & verdict:** only `wp-content/` is mounted locally (no WP core, `wp-cli`, MariaDB, Redis daemon,
  or `mysqli`/`redis` extensions). **GO for staging / NO-GO for direct production** until live staging smoke checks pass.

#### SEO impact audit & commercial-parameter redirect fix

- **Audit scope:** `git diff HEAD` across `QueryFilter.php`, `FilterGuard.php`, `FilterRenderer.php`, `SitemapFilters.php`,
  `Redirects.php`, `HeadRenderer.php`, `SiteContextBuilder.php`, `MerchantFeed.php`, `ProductSchemaEnhancer.php`, and
  `BikePages/` (`BikeRenderer.php`, `SizePages.php`, `HubLinks.php`).
- **Zero regressions on indexable commercial pages & structured data:** `HeadRenderer`, `SiteContextBuilder`,
  `MerchantFeed`, `ProductSchemaEnhancer`, and `BikePages` were untouched. Home, products (including `?utm_*`/`?gclid=`),
  clean categories/combos/brands/shop, clean pagination (`/page/2/`+), bike pages, bike brand hubs, tire size landings
  (`/medidas/*`), and future clean SEO landings stay `200`, `index, follow`, self canonical, crawlable, with intact
  `Product`/`Offer`/price/availability JSON-LD and Merchant Center links.
- **Commercial-parameter fix (`FilterGuard::raw_query_matches_canonical()`):** enforced exact canonical relative order
  only for filter-owned keys (`moto`, `pos`, `filter_*`, `query_type_*`, `product_brand`, `oferta`, `stock`,
  `kit_medida`, `kit_trasera`, `kit_delantera`). Already-canonical filter URLs with trailing `utm_*`, `gclid`, `fbclid`,
  `orderby`, `s`, `post_type`, `paged`, or `product-page` now serve `200` directly with zero 301 redirect.
- **Verified (sequential, WSL-safe):** PHPCS `FilterGuard.php` clean (635 ms, 28 MB); PHPStan level 8 `FilterGuard.php`
  0 errors; full single-run PHPUnit **1,377 tests / 8,975 assertions / 0 failures / 0 errors / 1 pre-existing
  deprecation** (40.40 s, 101.50 MB); 26-row code-backed SEO matrix (`verify_seo_matrix.php`) verified.
- **Owner policy decisions kept reversible (no irreversible changes applied):** (1) keeping all `?filter_*` views
  `noindex, follow` in favor of clean SEO landing pages (`/medidas/*`, `/cubiertas-para/*`, etc.); (2) `robots.txt`
  `Disallow: /*?*filter_` vs temporarily allowing crawl if legacy `filter_*` URLs are already indexed in Search Console;
  (3) `<button type="button">` threshold in `FilterRenderer` (currently `ADVANCED_FACETS` when filtered + depth ≥ 2
  groups / ≥ 3 values).
