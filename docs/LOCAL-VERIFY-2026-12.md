# Local verification — 2026-12-12

This is evidence from a disposable installation, not staging approval. IDs refer to
[VERIFY](VERIFY.md). A row below covers only the observations stated; the remaining
acceptance criteria in VERIFY and [the checklist](STAGING-CHECKLIST.md) stay open.

## Reproduction boundary

* Both trees were clean on `main`, tracking `origin/main`: engine 0.1.0
  `e6327131901d74b10541e2ec45578fefdd479b65`, skin 3.20.13
  `b189561c3278dc2c055b12da2523d0601d2023b5`. `Api::CONTRACT` 2.6, theme major 2.
* Shared baseline only: `@wordpress/env` 12.3.0, Node 24.19.0, WP 7.2, WC 11.3.2,
  Checkout Pro 8.11.1, PHP 8.4.28 web and CLI (sodium, GD, Imagick), MariaDB
  12.3.4, `mred_`, HPOS on. `docker inspect` matched web and CLI mounts for
  plugins, themes, MU plugins, uploads and languages; DB home `http://localhost:8888`,
  stylesheet `flatsome`, static jQuery HTTP 200. No updates or shared restarts.
  Local image IDs (web, CLI, DB respectively):
  `34a06eede6937f5e114c8af543f4b027f1dd00cfb499760904a83a6ca46d6321`,
  `b353fae47f3f3ee26f272ddce8d51f1afd802caff2cd0b7eb84f8dfe52cb77a9`,
  `627879448e584e4483ca080e2278c504e222324a745185b4e313a4e9a5ae3bba`.
  These identify local images, not portable registry tags. Docker became unavailable
  during PHPStan (Desktop engine pipe missing); the network-disabled Docker fixture
  did not finish WC activation. Docker later recovered without operator intervention.
  See the separate PHP 8.4 restore and retest below.
* Fallback: fresh Windows PHP 8.5.13 (mysqli, sodium, GD) and SHA-256 checked
  MariaDB 12.3.4 portable on loopback only (`127.0.0.1:31941`), new `qasynthetic`
  schema. Use WP 7.2 core only, WC 11.3.2, paired ZIPs, es_AR, AR:C, ARS, Buenos Aires,
  `/%postname%/`, classic cart and checkout, BACS, flat rate 1,000. No copied database,
  wp-config, uploads, customer data, gateway credentials or imported jobs. PHP server
  `127.0.0.1:18941`, WP environment local, `DISABLE_WP_CRON`, `WP_HTTP_BLOCK_EXTERNAL`,
  `SAVEQUERIES`, `MOTORED_BACKUP_DIR` outside document root. MU filters: `pre_wp_mail`
  counts and returns true, `pre_http_request` returns WP_Error, async AS runner off.
  Disable PHP mail, socket clients, process launchers, external URL streams and cURL
  execution. Playwright 1.56.0, fresh Chrome context, block service workers and abort
  all requests except this loopback origin. Run only synthetic actions explicitly.

## Checks and packaging

* `composer install --dry-run --no-scripts --no-plugins` found no changes. CLI PHPCS
  passed 321 files before Docker stopped responding. Windows PHPStan level 6 passed
  with a temporary config including `phpstan.neon.dist`, `parallel.maximumNumberOfProcesses: 1`,
  `--memory-limit=1G` (parallel processes hit Windows paging limits). Baseline PHPUnit
  11.5.58 with sodium loaded in child processes: 1,146 tests, 7,148 assertions,
  1 Node detection skip, 1 PHPUnit deprecation. `node --test tests/js/*.test.js`:
  17 passed including parity; `node --check` per JS file passed. Theme PHP lint passed.
* polib 1.2.0: 2,133 unique context/msgid pairs each in POT, PO, MO, identical
  translations in PO and MO, no fuzzy or untranslated entries. This compares installed
  catalogs, not a new source extraction or a linguistic review.
* Dry run `bash bin/build-zip.sh <absolute-temporary-directory>`: original theme ZIP
  included five `.codegraph` files. After exclusion, CRC and root exclusions passed
  (363 plugin / 1,889 theme files); CSS minified, JS unminified without esbuild.
  The same index is now skipped by backup scans. A second temporary paired build
  with esbuild 0.25.12 also passed CRC and exclusions (capture JS 1,563 bytes).
  Updated catalogs after concurrent payment edits: 2,134 entries, still in sync.
  Neither ZIP is a release artifact. Integrated Windows run: 321 files clean,
  PHPStan level 6 passed, PHPUnit 1,163 tests / 7,211 assertions, one deprecation
  and one skip (`command -v node` on Windows); Node separately passed all 17.

## Verification matrix

| IDs | Local evidence and remaining boundary |
|---|---|
| 1–7, 24–26, 72, 87–89 | WC returned `SettingsTab`, last entries Estado and Avanzado. Chrome: all 21 sections HTTP 200 with admin wrapper, status had no Save; both Advanced fields persisted across save/reload and were restored. Shop manager lacked Advanced link and fields, direct URL showed denial; valid-nonce attempted save left General unchanged. WAHA synthetic key saved/replaced by handler, constant took precedence, manager URL/key changes denied, admin origin change deleted the secret. Sodium round-trip OK. `motored_general` autoload `off`, `motored_bike_pages` `on`. Other tools/form actions and salt rotation across deploys open. |
| 8–10, 18–19 | WP-CLI refused activation without WC; both order stores exercised on 11.3.2. WC 10 minimum, feature notices and Blocks compatibility not certified. |
| 11–13, 21, 71 | Both REST entry points and refreshed fragments HTTP 200. AS stored two pending `motored_waha_send` actions, five positional arguments each, low/high in position five. No real sending. |
| 14–15, 20 | es_AR pages rendered. Setup logged a WooCommerce-domain early translation notice and a missing WC attribute table during WC's own initial activation. Threshold/UI still open. |
| 16–17, 149 | No persistent cache. Expiring `Cache::set` returned the value and transient rows had autoload `off`. Redis atomicity, outage and stale-lock behavior open. |
| 22–23, 27–28, 59, 135 | No external session. Unit scenarios only for transport, retry, typing, circuit and stock fallback. |
| 29–33, 54, 90–92 | Private and customer notes yielded one customer-visible note per BACS order. Both completed orders set the carried-email flag; subsequent scheduled tracking callback made zero calls to the injected mailer. UI metabox, WhatsApp delivery and message editor not tested. |
| 34, 55, 80–83, 85–86 | Installed MP 8.11.1 header with simulated active-plugin list: `version_matches()` false against 8.10.2. No sandbox or active MP callback; keep version guard. |
| 35–40, 49, 56, 68b | Real classic inputs populated, guest nonce and two capture POSTs HTTP 200; active recovery stored. `checkout-capture.js` only Motored checkout script, defer, 2,817 source bytes. Browser network-idle wait timed out; subsequent BACS requests used FormData. Integrated capture `{ok:true}` then checkout success left one active order recovery for the fixture contact. Beacon and Blocks input parity open. |
| 41, 58 | `as_has_scheduled_action` for recovery cleanup true → false → true on deactivate/reactivate; opt-out HMAC verified across requests and cycle. |
| 42–48, 50–53, 57, 70b | Recovery export 2 → 0 after erase. Signed cart URL restored the tire to checkout, opt-out GET displayed standalone form and POST returned standalone confirmation. Both WC recovery email classes returned true with interception. Recovery and suppression migrations reran successfully; unique session and hash/channel indexes present. Admin UI, variation/coupon restore and unpaid/cancelled timing open. |
| 60–64, 69b, 111–114, 117–122, 142 | Synthetic JPEG 2,048 → 1,600 via photo processor, renamed GIF/SVG rejected. Dry and live bulk callbacks completed on two attachments with tested URL stable. Review approval/hold/reapproval added/removed/restored the gallery entry, deletion removed the file and entry. One installation section rendered in each of four hook placements and tab mode. EXIF GPS, lightbox, editor, real upload hooks, Blocks and production Imagick still open. |
| 65–70 | Review opt-out GET standalone form, two POSTs 200, two suppression rows for raw and normalized contacts. Proxy IP, anchor, reviewed-product exclusion, metabox and timed job still open. |
| 73–79, 84 | Real WC cart, item 100,000 minus coupon 1,000, shipping 1,000 excluded. Cash/3/6/9/12 fees −9,900 / −4,950 / 0 / 9,900 / 19,800; reloaded metadata and amounts matched with HPOS off and on. Explicit fee callback, no taxes. Synthetic MP 9 vs 3 moved processing → on-hold, `diverged`, mismatch flag 1 in both stores. No live gateway, checkout plan switching, tax or side-effect certification. |
| 93–99, 103–104, 110, 138 | Seven compatibility tables, `idx_stock(in_stock,position)`, both migrations reran successfully. 12 attributes created, 12 existing on rerun, max slug 16, no archives, 68 terms seeded, four positions, `product_brand` registered. Auto-fill put two titles in review, skipped unrelated product, applied kit and unit after supplying missing rear position, preserved existing kit on rescan. Cancel removed pending batch and job option. On indexed unit, 20→19 quantity and price-only edits wrote zero index rows; out/in wrote one each and flipped flag. Shop SQL contained one compatibility `IN` query. Admin metabox and full-size metadata not certified. |
| 100–101, 105–109, 115–116, 123, 136–137 | Shop and product HTTP 200, one H1 and no horizontal overflow at 1,366 and 375 px. Account garage 200; public garage 404 until a `[motored_mi_garage]` page was created, then 200. Filtered shop contained noindex. Drawer, facet parity, cache hydration, aliases, notifications and theme matrix not certified. |
| 102, 129 | Garage and demand exporters each 1 → 0 after erase. Guest notify accepted known version, rejected unknown slug (404); logged-in controller missing nonces 403, both present 200. CSV UI and logout storage not checked. |
| 124–128, 130–134, 150 | Synthetic model sync created one page, size sync three. Bike, brand and size hub HTTP 200, one H1, BreadcrumbList, FAQPage and ItemList, no Product. Twenty Twenty-Five template override rendered bike and size too. Stock sweep pending once and manually invoked: sitemap flag 1 → 0 → 1. Simulated Yoast constant flipped detection. Sitemap index, product image namespace, robots, llms and Merchant endpoint 200; feed had no items. Deletion/rename and installed SEO plugin coexistence open. |
| 139–141 | 1425, B1900ABC, 7600 returned synthetic flat rate and session; blank failed without session. Signed link restored two units and session; tampered quantity created none. Cutoff, free-rate priority, actual geocoding, variable links and HTTPS sharing pending. |
| 143 | See restore evidence below. |
| 144 | Initial 413-rule dry run and import: 13 resolved, 398 SKU and 2 category targets absent. With 396 distinct SKU lookup fixtures and two categories: dry run 413/0, count stayed 17; import 413/0, count 417. All 413 source paths returned 301 with a loopback Location; no external redirects followed. Cross-host same-path and local-loop preview matched write after fix. No live migration, IndexNow, proxy or Search Console. |
| 145–147 | Node privacy tests; real HPOS analytics journal writes and forced rereads returned expected checkpoints. Two concurrent PHP processes claiming one key: one winner. No Umami server, production events, live refunds or webhook concurrency. |
| 148 | Two classic checkout AJAX BACS successes with order-received redirects on HPOS. Both tax IDs persisted; exactly one populated invoice flag and business name. Guest response did not contain raw tax ID. Admin, logged-in prefill and delivered mail not certified. |
| 151–155 | Synthetic claim validator accepted boolean true, rejected string true and false. Simulated claims passed to real Woo account linker: signup, auth cookie call, `wp_login` once, subsequent login, staff blocked. Real HTTPS OAuth, provider claims and guest cart migration open. |
| Stories | First insert without Redis returned the transient option ID, not the story ID. Regression failed 109 vs 41 before fix. After capturing the ID before cache invalidation, both returned rows loaded, expiry 86,400 seconds / no expiry. Purge removed the expired fixture only. Video transcoding pending. |

## Stage 7: performance and restore

* PHP built-in server, no Redis, three synthetic products before SKU seeding.
  Eight sequential GETs per route, all 200: disabled-feature Twenty Twenty-Five page
  median 232 ms / max 250 ms, Flatsome shop 330 / 535 ms. Feature switches and
  alternate template selected by temporary request filters. These are local timings,
  not production capacity, Query Monitor or Core Web Vitals.
* Query-filter stack attribution: plain page **2 SQL / 0 HTTP / 0 Motored assets**,
  not zero SQL. The autoloaded rewrite read no longer primes other options; Analytics
  still initiates a batch, and WC feature declaration reaches a WC transient lookup.
  Integrated repeat: plain page 2/2, shop 17/14 attributed SQL on consecutive
  requests, one compatibility `IN` per shop request, no redirect lookup.
  One measured guest capture request had 17 attributed queries (9 cache, 3 repository,
  2 history, 2 options, 1 WC compatibility). The no-Redis SQL budget remains open.
* Invoked backup batches manually with automated runners off: mine 8 batches,
  full 11. GNU tar and Python tarfile read 8,277 / 11,813 entries respectively;
  both had `RESTORE.txt` and `database.sql`. No wp-content cache, drop-in, wc-logs,
  CodeGraph or backup directory. Full includes the legitimate core object-cache
  class and Archives block. Imported each SQL file into a separate fresh MariaDB
  schema, zero SQL errors. Both dumps and restores had 33 posts, 452 postmeta,
  12 WC orders, 403 options. Options changed during backup (398/401 at start);
  counts match dump contents, not a transactionally frozen source. Extracted full
  and mine (onto clean WP core), pointed each at its own restored DB, booted both:
  WP 7.2, WC 11.3.2, Flatsome, API 2.6, product and HPOS order loaded.
  Automatic cron, 7-Zip, XAMPP, EasyPanel, MySQL 8,
  Nginx denial, Redis outage, CDN cache and production performance remain open.

## Paired ZIP integration retest

* Chrome at 375 and 1,366 px: home, shop (three cards), product, garage, cart and
  classic checkout 200, no horizontal overflow. Excluded an initial WC Coming Soon
  response. Local PerformanceObserver samples need follow-up: cumulative shifts
  without recent input reached 0.444 on mobile checkout and 0.125 on desktop
  product. Single runs with concurrent traffic, not field CLS or pass/fail grades.
* IDs 29–33, 65–70, 90–99, 111–114: HPOS order editor showed tracking and review
  boxes, product editor showed tire and gallery boxes. Replaying completion kept
  one low-priority review job per order (about seven days out). No delivery.
  IDs 42–53: pending, failed and on-hold each produced active order recovery;
  `needs_payment()` was false for on-hold only. Processing converted all three.
  Plain permalinks: account garage and shortcode page both 200, noindex.
* IDs 37, 49, 68b, 139, 142, 143, 148: after Docker recovered, imported the full
  SQL into isolated MariaDB 12.3.4 (same four counts), extracted files and overlaid
  paired ZIPs on PHP 8.4.28 Apache, no external network. Windows fixture had no
  Apache rewrite file; pretty routes initially 404. Installed the image's default
  WordPress `.htaccess`: shop, product, bike, sitemap, REST, llms and checkout
  returned 200. Twelve shop requests at concurrency two, 0.75 CPU, all 200,
  344–1,415 ms. Imagick recompressed synthetic lossless WebP 270,080 → 65,134
  bytes, same dimensions, then detected lossy. Repeated five HPOS fee cases and
  divergence hold. Windows ZIP retest also returned the flat rate for three CPAs
  and rejected blank input.
* Switched disposable pages to WC blocks. Store API cart add 201, cart and checkout
  markup 200, checkout loaded capture JS. Store API BACS submission 200, success,
  on-hold, one active order recovery. No classic tax metadata on this order;
  browser validation, tax and installment parity remain open.
* Killed only the isolated PHP backup worker during scan (exit 137). Simulated
  elapsed lock TTL by aging the job and removing its lock; resume scheduled a
  batch, manual batches completed. `gzip -t` passed, tar 8,281 entries with no
  duplicate names. This does not test a crash during an archive write.
