# Project

## Decisions

- 2026-12-22 — Outgoing `wp_mail()` uses Hostinger SMTP when `MOTORED_SMTP_PASS` is set in `wp-config.php`. No admin UI, no plugin, no DB option. From is forced to `Motored <ventas@motored.com.ar>`. PHPMailer tries 465/SSL then 587/TLS. Missing constant leaves mail unchanged (local wp-env). — Owner request; secrets stay constants.
- 2026-12-16 — `dashboard_type=motored` opts authorized operators into a full-width commercial section before
  the native WordPress widget columns. No migration, theme API change, SPA or new role. Ticket is net revenue
  per included order after refunds. See [definitions](../src/Modules/AdminExperience/README.md#commercial-dashboard).
- 2026-12-17 — `.mo` compiled by `bin/po2mo.py` (used by `bin/i18n.sh` when `msgfmt` is missing). The earlier ad hoc
  writer dropped `msgctxt`, so every `_x()` string (position "Delantera / Trasera / Delantera / Trasera" on the catalog
  position bar) showed in English in production, and contextless "Front"/"Rear" were overwritten by the contextual
  ones. Verified with Python `gettext.pgettext`. — Production bug report.
- 2026-12-17 — Contract 2.15: filter groups get `span.motored-acc__name` + `span.motored-acc__count` (selected values),
  active values first (`FilterRenderer::active_first()`), theme support `motored-filters-expanded` (main groups open),
  quick bar title "Filtros más usados", printed inside `aside.motored-filters` (first child, above the head) with
  `motored-quick-in-sidebar` (panel JS now binds only `.motored-opt[data-facet]`). Catalog bar bands that overflow use
  motocard.com's ‹ › arrows. — Align filters with motocard.com.
Format: date — decision — reason. Divergences from the original brief are marked **DIVERGENCE**.

- 2026-11-17 — No consent checkbox in this phase; opt-out link in commercial messages (module-level). — Product decision.
- 2026-11-17 — WhatsApp messages are text only. — Product decision.
- 2026-11-17 — Backend and frontend always `es_AR`; English source strings + es_AR `.po/.mo`. — Store locale.
- 2026-11-17 — Cart recovery and pending/failed-order recovery are one module ("Recovery"), with per-item event history and its own admin screen. — Shared pipeline.
- 2026-11-17 — PSR-4 autoloader of our own, no Composer in runtime. — Zero runtime dependencies, lazy loading.
- 2026-11-17 — One option per module (`motored_{module}`), autoload=false; WooCommerce fields use `motored_{module}[key]` ids with `'autoload' => false` (verified in `WC_Admin_Settings::save_fields` source). — Avoid autoload bloat.
- 2026-11-17 — Migrations registry is `Plugin::migrations()` (id => callable), not a collection filled by modules. — Modules may not be loaded in the admin/activation context where migrations must run.
- 2026-11-17 — Migration ids are `YYYYMMDDNN`, a single high-water-mark version option. — Simple ordering; ids must increase over time.
- 2026-11-17 — **DIVERGENCE:** `Support/Cache` has a `counter()` reader and `bump()` in addition to the requested methods. — Counters are stored unwrapped so `wp_cache_incr` works; invalidation needs `bump`.
- 2026-11-17 — **DIVERGENCE:** no `Contracts/Migration.php`; migrations are plain callables. — Keeps the requested structure.
- 2026-11-17 — **DIVERGENCE:** `.mo` compiled with a small Python writer (no `msgfmt` in dev env; round-trip verified with Python `gettext`); `.pot` hand-maintained (no `xgettext`). Re-run `bin/i18n.sh` where gettext exists. — Tool availability.
- 2026-11-17 — Uninstall removes options and transients only; table drops and Action Scheduler cleanup are added by the first module that creates them. — No tables exist yet.
- 2026-11-17 — No `WC requires at least` header; minimum WooCommerce version unverified (see `VERIFY.md`). — Unverified.
- 2026-11-17 — Multisite is out of scope (single-site store). — Infra.

- 2026-11-17 — Waha module is transport only; other modules enqueue by kind and register a handler that builds phone + text at send time (nothing personal in Action Scheduler args). — Privacy and fresh data.
- 2026-11-17 — Jitter (3-15 s) is applied when scheduling, never with `sleep()`. Rate limit / breaker hold = reschedule. — No blocked workers.
- 2026-11-17 — **DIVERGENCE:** `Result` has an extra `data` array (whitelisted parsed fields); core filter `motored_status_rows` added so modules extend the Status section; `Plugin::MODULES` now lists Waha. — Needed by the spec.
- 2026-11-17 — Default limits: 6/min, 100/h, breaker after 5 consecutive service failures for 15 min (all configurable). — Conservative WhatsApp anti-ban defaults, to tune on staging.
- 2026-11-17 — `OrderNotifications` uses `Waha\Sender` (`kind = 'order_event'`, `step = event slug`); per-event `{enabled, text}` is rendered via custom WC field type + `woocommerce_update_options_motored_messages` because `WC_Admin_Settings` bracket parsing only handles one level (`option[key]`). — Preserves requested option structure cleanly.
- 2026-11-17 — `customer_note` idempotency stores `md5($note)` in `_motored_wa_customer_note` (instead of a static `'1'`) so duplicate triggers are suppressed while subsequent distinct notes still send. — Practical order note flow.
- 2026-11-17 — `Plugin::MODULES` now also registers `OrderNotificationsModule`; loads in admin/ajax/rest/cron/cli and `wc-api`/POST requests (never public GET pages). — Supports Store API and Mercado Pago IPN without touching public GET pages.

- 2026-11-17 — **DIVERGENCE:** Recovery roadmap re-split as requested: stage 4 = part A (data, capture, admin, history, privacy), stage 5 = sending flows for carts, stage 6 = pending/failed orders. The privacy exporter/eraser and admin screen moved into stage 4. — Product request.
- 2026-11-17 — Recovery stores IDs/qty/attributes only (no names or prices); admin reads product data and totals fresh; the cart content never comes from the client. — Data minimization and integrity.
- 2026-11-17 — "Abandoned" is derived on read (active + inactive longer than the setting); nothing writes it. Capture rate limit: 6 hits/min per session, 30/min per IP (Cache, hashed keys). Logged-in capture: 5 min throttle per user, written at `shutdown`. — Keeps the 3-query budget and avoids jobs.
- 2026-11-17 — Retention: converted/recovered rows 7 days, the rest 30 days (setting); daily Action Scheduler job in batches of 500, scheduled on activation and repaired from `admin_init` (1 h Cache flag). Tables and the job are removed on uninstall (delete-data option). — Minimal data kept.
- 2026-11-17 — **DIVERGENCE:** phpstan runs with `treatPhpDocTypesAsCertain: false` and the WooCommerce *packages* stubs (Action Scheduler functions); `phpcs.xml.dist` declares `manage_woocommerce` as a known capability; `Plugin::migrations()` entries may be closures (first-class callable). — WooCommerce stubs type runtime-nullable properties via PHPDoc.
- 2026-11-18 — Recovery part B: 3-step sequence (channel, delay min, text), Action Scheduler scanner (15 min, LIMIT 50), send handler enforcing window (09:00-21:00) and frequency limits (1/24h, 3/week), email fallback via `AbandonedCartEmail` (`WC_Email`), recovery tokens/links (`?motored_recover`, SHA-256, 7-day validity, coupon, nocache), opt-out suppression table `motored_suppressions` (`2026111901`), and admin manual send/link actions. — Automated abandoned cart messaging with privacy compliance.

- 2026-11-18 — Unpaid-order recovery reuses the cart tables/scanner/Sender/Renderer/window/suppression/limits/history/screens; the cart row of the same session (or recent same e-mail) is CONVERTED into the order row (one sequence, progress kept). Registration costs <= 2 queries (lookup + write), no HTTP; an extra history insert only when a recovery is attributed. — Part C requirements.
- 2026-11-18 — Order cases and defaults: pending/failed = WhatsApp 30 min (before WooCommerce's unpaid-order cancellation, 60 min by default) + e-mail 24 h; on-hold = WhatsApp 24 h, step 2 off; delays count from the status event; separate es_AR texts per case (on-hold text differs from the OrderNotifications notice). Configurable in Settings > Motored > Recovery. — Part C requirements.
- 2026-11-18 — The order is ALWAYS reloaded at send time (Mercado Pago/IPN can confirm late). `needs_payment()` gates pending/failed only, because WooCommerce never treats on-hold orders as payable; on-hold `{pay_url}` is the order-received page with the payment instructions. Mercado Pago internals are never read (VERIFY #55). — Part C requirements.
- 2026-11-18 — **DIVERGENCE:** "recovered" requires a delivered message (step > 0 AND sends > 0) rather than step > 0 alone, and is decided when the order is PAID (not on creation, which also changes the cart behavior of part B). A cancellation by a logged-in person stops the sequence; a timeout cancellation uses the configurable fallback (restore through the existing recovery link, or expire); trashed/deleted orders expire. — Avoids false attribution and messaging customers whose order was cancelled on purpose.
- 2026-11-18 — Part C needs no migration: `type = order` and `order_id` already exist; `session_key` stays on the converted row so cart capture is skipped while the order row is active, and finished order rows release it. — Reuse of tables.

- 2026-11-18 — Recovery/opt-out tokens are HMACs keyed with `wp_salt('motored_recovery')` (no raw token stored or cached; recovery token reused until expiry; opt-out token stateless). Opt-out requires a POST confirmation. — Review: cache-loss rotation broke sent links; raw tokens sat in cache/transients; link prefetchers could opt people out.
- 2026-11-18 — Action Scheduler jobs are removed on deactivation and on every uninstall (data only when "delete data" is on). — Review: recurring jobs kept firing with no listener.

- 2026-11-18 — Waha anti-block hardening (low expected volume, so soft guarantees only): job priority (`high` OrderNotifications, `normal`, `low` Recovery; 5th AS arg, old 4-arg jobs run as normal); global random spacing 20-60 s via a Cache slot (empty cache = scheduling jitter only); daily cap 150 per site-timezone day in Cache, `low` limited to 60% of it, over-cap = reschedule to local midnight; typing simulation (startTyping, 0.5-3 s pause in the worker, stopTyping; on by default, failures ignored); session health cached 60 s (down = reschedule + breaker failure); `{a|b}` text variation in `Renderer` with 1-2 variations in the es_AR default texts (stored custom texts unchanged). New settings in WhatsApp section, "sent today" in Status. Endpoints unverified (VERIFY #59). — Reduce WhatsApp ban risk.

- 2026-11-18 — ReviewPhotos module: photos on the native WooCommerce review form; Media Library attachments + comment meta (`_motored_review_photos`), no tables; disabled by default. Upload only on `comment_post` (never loses the comment); JPEG/PNG/WebP validated by `wp_check_filetype_and_ext` + `getimagesize`; re-encoded with the GD editor only (1600 px, q82, drops EXIF/GPS; rejects the photo on failure); per-IP limit 5 photos/hour in Cache; photos deleted with the comment and by the privacy eraser. A top-level `comment` on a product is also treated as a review (WooCommerce versions differ, VERIFY #62). Uninstall keeps the Media Library files. — Customer photos on reviews with minimal surface.

- 2026-11-18 — ReviewRequests module: ONE WhatsApp review request per order, scheduled with `Sender::enqueue` (priority LOW, delay = days moved to the Recovery window start) from the existing status listener; no own AS hook and no tables; idempotency by order meta `_motored_review_req`; everything is re-checked at send time (status, full refund, phone, suppression, window, per-number limit, already reviewed). Reuses Recovery's suppression, per-number limiter and window settings; own stateless per-order opt-out link (Recovery's link needs a recovery row). Manual "Send now" uses priority NORMAL and skips trigger/window/limit only. Settings share the "Reseñas" section with ReviewPhotos through the `motored_reviews_section_fields` filter (`Admin\ReviewsSection`). `Renderer` gained `{review_links}` and `{store_review_url}`. Disabled by default. — Reviews without new infrastructure.

- 2026-11-18 — PaymentPlans module, part A: the ERP price is the 6-installment list price; plans (cash -10%, 3 -5%, 6 0%, 9 +10%, 12 +20%) are rows in option `motored_payment_plans` (OFF by default) edited in Motored > Planes de pago. Money is integer cents (`PlanCalculator`, half up, leftover cents on the last installment); texts are formatted on the server only (discounts show "% OFF", surcharges never show the percentage). Storefront uses core hooks (single/loop priority 11) + shortcode, ONE shared `<dialog>` and a < 3 KB defer script only on pages with a link. Classic checkout only: plan in the WC session while `woo-mercado-pago-basic` is chosen, untaxed native fee on base = product lines after coupons + taxes (no shipping), order meta `_motored_plan_*`. Blocks and the Mercado Pago installments/preference integration (part B) are deferred. — Product request.
- 2026-11-18 — **DIVERGENCE:** the storefront needs the plans, so public product/shop pages read option `motored_payment_plans` once (0 queries with Redis, 1 without) instead of 0 queries; `register()` itself reads nothing and nothing loads when the module is off beyond that read. The variation script listens to WooCommerce's jQuery events only when `window.jQuery` exists (the script itself uses no jQuery). — The spec requires the price to come from the server and `found_variation` updates.
- 2026-11-18 — The MP gateway option keys (`gateway_discount`, `commission`, effective only with `<key>_checkbox` = yes; `installments`, 0 = 12) were read in the MP plugin 8.10.2 source copy under `reference/`; read-only admin warnings. — Verification of an unverified API (VERIFY #77).

- 2026-11-18 — PaymentPlans part B: the MP plugin (8.10.2, read in `reference/`) has no preference filter, so `PreferenceFilter` rewrites the outgoing POST to `/v1/asgard/preferences` (`http_request_args` 9999) and blocks through `pre_http_request` (priority 1) when the plan limit cannot be applied (**fail closed**: unreadable body, bad plan meta, total mismatch, unidentifiable order while plans are enabled). Installments = min(plugin, plan max); cash plans merge `credit_card`+`debit_card` exclusions (never `account_money`). New order meta `_motored_plan_type`. Version guard `VALIDATED_VERSION` = 8.10.2 (warning only). `Reconciler` (status change + 120 s Action Scheduler job `motored_plans_reconcile`) compares the plugin's order meta (`Mercado Pago - <id> - installments`; `mp_installments` is NOT written by Checkout Pro) with the plan: divergence = note + on-hold + admin e-mail, never cancel/refund. The module now also loads in cron. — Product request.

- 2026-11-18 — OrderNotifications: the internal admin new-order alert (field "Número de WhatsApp del admin", event `admin_new_order`, listener branch, defaults, texts) was REMOVED; the module sends customer messages only. Old stored `admin_phone` / `admin_new_order` values stay in the option and are ignored (no migration). The PaymentPlans divergence e-mail to the administrator is another flow and stays. — Product request.

- 2026-11-19 — Admin CSS root cause (inconsistent th/td padding, per-table rules, inline styles): ONE shared stylesheet `assets/admin/motored-admin.css` (moved from `assets/css/`) with reusable `.motored-table` (same th/td padding, column width classes, 100% inputs, horizontal scroll), `.motored-box` and `.motored-field`, emitted through `Admin\Ui`; loaded by `AdminAssets` only on the Motored tab, the order edit screen (legacy and HPOS edit/new) and the Recovery screen (also a plugin screen with tables; it had inline styles). All tables/meta boxes/Mensajes boxes/WhatsApp tests were converted; inline styles and the WC field `css` option were removed. Rule in AGENTS.md (#10), `motored-add-module`, `motored-review` and `SharedAdminUiTest` (fails on `<table` outside `Ui`, inline `style=`/`css`, unknown `motored-` classes, meta boxes without `.motored-box`). Not covered: the ReviewPhotos comment meta box has the class but the CSS is not loaded on the comment screen (kept to the requested screens); WC e-mail settings keep the WC `css` option (WooCommerce screen, not ours). OrderTracking carriers: no editable id (slug of the name, read-only after save), template must be https + `{code}` (row rejected with an es_AR error and example), static preview. — Product request.
- 2026-11-18 — Admin spacing (superseded by the entry above; file now `assets/admin/motored-admin.css`, rules start with `.motored-`): one stylesheet `assets/css/motored-admin.css` (CSS only, no JS/dependencies), enqueued by `Admin\AdminAssets` only on WooCommerce > Settings > Motored; every rule is scoped with `.motored-admin` (wrapper printed by `SettingsTab::output`), no own colors or fonts (borders derive from `currentColor`). Wide tables (plans, recovery steps) scroll horizontally inside `.motored-table-wrap`. Inline styles and the hard-coded notice colors of the WhatsApp tests were replaced by classes / WP `notice-*`. — Product request.

- 2026-11-18 — Settings menu: the "General" section was renamed "Avanzado" (id `advanced`, option `motored_general` unchanged) and is always the LAST section (priority 2000, after "Estado"). The tab's default section ('' in the URL) is now the first registered section instead of General. — Product request.

- 2026-11-18 — "Avanzado" needs `manage_options`: `SectionRegistry::add(..., $capability)` + `allowed()/visible()`; shop managers (`manage_woocommerce`) do not see it in the menu, get an error notice on the direct URL (nothing is read or rendered), and `SettingsTab::save()` (nonce `woocommerce-settings` + capability) ignores the POST with a notice; `advanced_settings()` returns no fields without the capability; `uninstall.php` also requires `delete_plugins` when a user is logged in. Reading the option `motored_general` by code (log level) is unchanged. — Product request.

- 2026-11-19 — Compatibility + Mi Garage module (Phases 1–7): motorcycles map to canonical tire sizes (`motored_compat_*`, `year_to = 0` sentinel for open-ended "present", immutable version slug), products expose native global attributes (`pa_posicion` with 4 terms including `delantero-trasero`, ETRTO `menu_order` on `pa_indice-velocidad`, `name` on size attributes, native `product_brand`) synced via `terms_hash` into `motored_compat_product_index` (`product_id` PK only, no `variation_id` since store uses simple products exclusively, including simple-product kits/combos). Kits omit `Ancho`/`Alto`/`Rodado` and never infer shared `min(front, rear)` load/speed. Directed 1-hop equivalences originate ONLY from OEM fitments (non-transitive). Public HTML stays page-cache safe (`<span hidden data-motored-fit>` primed in 1 `the_posts` query; client-side evaluation from `localStorage` with 12 h TTL revalidation and 0 REST calls during normal browsing); `?moto=` + `&pos=` add `noindex, follow` via `wp_robots`. Product tabs: `Additional information` -> `Technical information` (+ `_motored_full_size` / generated Full size) and lazy-loaded `Compatibility` tab (`IntersectionObserver`, shared Redis spec cache). JSON v1 import/export only (no CSV) with dry-run, AS 50-version batching, draft default, and AI constraint import disabled by default. — Product request.
- 2026-11-19 — **DIVERGENCE:** Compatibility storefront hooks read `motored_compatibility` once on WooCommerce catalog/product/account requests (0 queries with Redis, 1 non-autoloaded read without) and `CompatCache` uses `Support\Cache` ONLY when `Cache::is_persistent()` is true (never falling back to `wp_options` transients on public paths). Conditionally loads up to 4 small vanilla `defer` scripts (`compat-selector.js` 2.7 KB, `compat-tab.js` 2.5 KB, `compat-garage-page.js` 1.4 KB on `mi-garage`, `compat-garage.js` 3.8 KB on WC shop/product/account pages — never on checkout). — Performance & page-cache safety.

- 2026-11-20 — InstallGallery overhaul (Phase 1 fixes): `before_tabs` default placement (`after_tabs`, `tab`, `shortcode` via `ProductPageHooks`), dedicated theme-agnostic `install-gallery.css`, native `<dialog>` centered via inner container (no `position: relative` on `<dialog>`) with capture-phase `.no-lightbox` theme isolation, source filters + review star ratings, admin `media-views` dep + `post` context in `wp_enqueue_media()`, caption preview & reorder arrows, quick-edit `present` guard, one-click review backfill (`motored_ig_sync_reviews`) + migration `2026112401` (`GalleryStore::rebuild_all()`). — Product & storefront reliability.

- 2026-11-20 — Shared `Support\ImageProcessor` + `ImageOptimizer` module (Phase 2): extracted upload/in-place processing out of `ReviewPhotos` into `Support\ImageProcessor`; added `ImageOptimizerModule` (`should_load` = `! $context->is_frontend()`, 0 public overhead), native WP upload filters (`big_image_size_threshold`, `wp_editor_set_quality`, `image_editor_output_format`, `intermediate_image_sizes_advanced`, `image_strip_meta`, `wp_generate_attachment_metadata`), and Action Scheduler cursor-batched bulk compression (`motored_image_opt_batch`) with dry-run scan and ERP-safe in-place defaults (`bulk_webp_subsizes` OFF by default so attachment filenames/URLs remain unchanged). — Media weight & ERP safety.

- 2026-11-27 — Motored is ONE product in two packages: motored-core = engine (data, rules, markup, behavior, structural CSS), the store theme = skin (look and placement). They meet only at `docs/THEME-CONTRACT.md` (contract 1.0: `--motored-*` input tokens, shortcodes, BEM classes, `Motored\Core\Api`, `window.Motored.garage`, `motored:garage` / `motored:filters-updated`, `motored_garage_trigger`). Plugin storefront CSS has no `!important` and color literals only as token fallbacks (`ThemeContractTest`). — Plugin CSS shipped the brand look and the theme overrode it with 153 `!important`; the theme read plugin localStorage keys and options; the plugin called `Flatsome.attach`. Each side kept overwriting the other.

- 2026-12-01 — Keep portable Motored agent skills in `.agents/skills/`, with native role definitions for each client. Existing core skills keep their detailed guidance in `.claude/skills/`. — One workflow can serve several clients without duplicating module instructions.

- 2026-12-04 — Backup module built into motored-core instead of a third-party plugin (owner: keep the app light). Two types: "full" (whole WordPress + `database.sql`, restore anywhere such as XAMPP) and "my content" (`wp-content/` + `database.sql`, for EasyPanel's clean WordPress template). Format: `.tar.gz` written by our own append-only tar writer, one gzip member per Action Scheduler batch, instead of ZipArchive (libzip rewrites the whole archive on every reopen, quadratic on big sites) or PharData (rewrites on every add). Manual for now; storage behind a `Destination` interface (local today, Google Drive later via `motored_backup_completed`), schedule later via `BackupRunner::start( $type, 'schedule' )`. Admin-only (`manage_options`), not `manage_woocommerce`: an archive holds every password hash and `wp-config.php`. — Native PHP only, resumable, zero storefront cost.

- 2026-12-15 — Admin experience is a motored-core module (`AdminExperience`), not theme code or a third-party plugin. Phase 1 changes **visibility only** through `remove_menu_page()` / `remove_submenu_page()` / `remove_meta_box()` / `WP_Admin_Bar::remove_node()` at runtime: no CSS/JS hiding, no data, post type, taxonomy, comment, capability, role, REST or rewrite change, no screen blocking (visibility is not authorization). Off by default (installing or updating never changes the admin); the master switch then hides Posts, general Comments and Portfolio; dashboard and toolbar have their own switches. Theme-agnostic (rule 9, owner choice between the options): the plugin never hardcodes the theme's portfolio; it lists every third-party content type with its own menu from the post type registry (visible), and the store theme declares its Portfolio as hidden by default through the new contract filter `motored_admin_experience_menu_items` (contract 2.8; ~25 lines in the theme's `post-type-ux-portfolio.php`, the file that owns the post type). "Restaurar administración original" deletes only `motored_admin_experience`; switching off or deactivating restores at once. Settings for `manage_options` only (they change every user's admin); when the WooCommerce menu is hidden a Dashboard link keeps the way back. WooCommerce submenus are never moved (active menu, React admin, HPOS, Analytics). Only module allowed to hook every admin screen (PHP only, no asset). — Owner brief "Motored Core — Admin Experience", Phase 1.

## Roadmap
| Stage | Scope | Status |
|-------|-------|--------|
| 1 | Base plugin: skeleton, quality tools, module infrastructure, settings tab, i18n, docs, skills | **done** (staging validation and independent review pending) |
| 2 | WAHA module: client, session health, send text via Action Scheduler, masked logging | **implemented** (transport only; tests/phpcs/phpstan not yet run, see review log) |
| 3 | Notifications module (`OrderNotifications`): order status + customer note messages, admin alert, templates (text only) | **implemented** (tests/phpcs/phpstan not yet run, see review log) |
| 4 | Recovery part A: tables, cart capture (checkout script + logged-in), conversion, cleanup job, admin screen, history, privacy exporter/eraser | **implemented** (see review log) |
| 5 | Recovery part B: sending flows for abandoned carts (WhatsApp via `Sender`), recovery link/token, coupons, Mercado Pago return handling | **implemented** (see review log) |
| 6 | Recovery part C: pending/failed/on-hold orders (`type = order`) | **implemented** (see review log; reporting deferred) |
| 7 | Hardening: load/perf validation on staging, docs/skills final pass, release | in progress — [isolated local evidence](LOCAL-VERIFY-2026-12.md); staging and release open |
| 8 | ReviewPhotos: photos on native product reviews | **implemented** (see decisions; VERIFY #60-#65 pending staging) |
| 9 | ReviewRequests: one review request per order after N days | **implemented** (VERIFY #66-#70 pending staging) |
| 10 | PaymentPlans part A: plans, calculator, storefront line + dialog, classic checkout selector and fee, admin warnings | **implemented** (VERIFY #73-#79 pending staging); part B (Mercado Pago limit, fail closed, reconciliation) **implemented** (VERIFY #80-#85 pending sandbox); Blocks planned |
| 11 | Compatibility + Mi Garage: size parser, 12 global attributes, 7 tables + ERP-safe index sync, admin CRUD + JSON v1 import/export, `?moto=` + selector, 3 product tabs, Mi Garage (`mi-garage`) & client-side badges | **implemented** (Phases 1–7; VERIFY #93–#103 pending staging; needs independent `motored-review`) |
| 12 | InstallGallery: second product gallery (installation photos + approved review photos), placement modes, filter pills, native media picker & dialog | **implemented** (fixed & upgraded; VERIFY #112–#114, #117 pending staging) |
| 13 | ImageOptimizer + shared `Support\ImageProcessor`: native WP upload compression/WebP/EXIF strip + AS ERP-safe bulk optimizer | **implemented** (VERIFY #118–#120 pending staging) |
| 14 | Backup: full / "my content" `.tar.gz` + `database.sql` in resumable AS batches, protected folder, authenticated download, retention, restore guide | **implemented** (local Studio verified; VERIFY #143 pending production MySQL/nginx; schedule + Google Drive planned) |
| 15 | Analytics: opt-in storefront and WooCommerce measurement in self-hosted Umami | See [operational setup and reports](ANALYTICS.md) and VERIFY #145–#147. |
| 16 | AdminExperience: WordPress admin focused on the store (phases below) | Phases 1–3 **implemented** (local WP 7.2 / WC 11.3.2; VERIFY #156–#160; staging pending) |

Each module stage delivers: module README, module skill (`motored-module-<name>`), VERIFY.md rows, tests, es_AR strings.

### AdminExperience phases
| Phase | Scope | Status |
|-------|-------|--------|
| 1 — Admin Experience Foundation | Module, settings section, side menu visibility, initial grouping (catalog groups), dashboard and toolbar simplification, restore, security, tests | **implemented** |
| 2 — Commercial Navigation | Original/Commercial/Custom modes; native menu ordering and custom group/priority/title settings; preserve unknown plugins and WooCommerce-owned destinations | **implemented** (hidden-menu React/HPOS matrix still needs staging) |
| 3 — Motored Dashboard | Opt-in summary and daily chart, current statuses, inventory, recent orders and shortcuts. Integration diagnostics deferred to Phase 6. | **implemented**; see #159–#160 |
| 4 — User Experience and Permissions | Experiences per profile (administrators, sellers, stock operators), specific capabilities, contextual navigation. Needs an explicit decision before any role/capability change | planned |
| 5 — Administrative Design System | Motored admin identity, reusable components on `assets/admin/motored-admin.css` / `Admin\Ui`, forms, tables and filters, empty states, operation feedback, responsiveness, accessibility | planned |
| 6 — System Administration | Integrations hub, diagnostics, operational logs, service status, system information, maintenance tools | planned |

## Review log

### 2026-12-30 — Faceted navigation, Redis write/egress storm and crawl-trap hardening

- **Root causes & fixes:** see [PERF-AUDIT-2026-12.md](PERF-AUDIT-2026-12.md). Compressed `FacetEngine` snapshots
  (`gzcompress` + JSON, `921.5 KB → 43.5 KB`, `-95.3%`), added `FilterGuard` + canonical `FilterState` / JS URL
  ordering (cacheable `400` rejections, idempotent `301` redirects, `X-Robots-Tag: noindex, follow`, WC post-clause
  bypass on nonexistent terms), bounded/sampled `FilterPopularity` with batched `Cache::counters()`, batched
  `SnapshotInvalidator::should_rebuild_now()` reads, eliminated `get_objects_in_term()` on `product_brand` archives,
  consolidated `kit_pairs_v1`, rendered deep/advanced inactive sidebar options as `<button type="button">`, fixed
  `MatchEngine::bike_profile_many()` negative TTL (`6 h → 60 s`), validated `Compatibility\RestController` IDs, and
  tightened `SitemapFilters` / `Redirects::record_404()`.
- **External / out-of-scope causes documented:** `redis-cache` metrics (`ZADD`), `incrBy()`+`get()` behavior, Redis
  `maxmemory:0` / `noeviction` / RDB saves, and Nginx `fastcgi_cache_key` fragmentation. No production settings modified.
- **Measured (isolated CLI, PHP 8.4.28, 2,000 synthetic products, simulated phpredis/redis-cache):** 1,000-request bot
  crawl reduced wall/CPU time `-70.0%` (`11,237 → 3,371 ms`), SQL `-91.7%` (`2,501 → 208`), Redis commands `-98.0%`
  (`21,568 → 426`), `INCRBY` `-100%` (`5,500 → 0`), Redis egress `-99.0%` (`899.1 → 8.75 MB`), crawlable links
  `-88.2%` (`19,302 → 2,277`), and final Redis keys `-91.9%` (`62 → 5`). Single warm in-memory hits pay ~3–4 ms extra
  CPU for `json_decode` without network latency; production over TCP benefits from 878 KB less payload per read.
- **Checks (sequential, WSL-safe):** `npm test` 80/80 pass; PHPUnit 1,376/1,377 on full run (fixed new
  `MatchEngineTest` case, re-ran 9/9 pass — 1,377/1,377 total); PHPCS 13/13 clean on touched PHP files; scoped
  PHPStan level 8 (`--memory-limit=512M`) 0 new errors (1 pre-existing uncommitted error in `QueryFilter.php:228`).
- **Pre-deploy final review (same day):** fixed 6 defects before sign-off — versioned cache keys (`facet_snapshot_v2` /
  `facet_snapshot_search_v2`) for collision-free rollback without `FLUSHDB`; aligned `FilterGuard` + JS `buildUrl()`
  exact order to `FilterState::to_query_args()` (preserving `%2B` outside `kit_medida`, zero 301s on internal URLs);
  recalibrated `FilterGuard` limits for all 13 UI groups plus pretty `/page/N/` pagination checks and
  `MAX_EXTRA_PARAMS = 16`; replaced `X-Robots-Tag` header flag with `true`; completed `button.motored-opt` CSS reset;
  and bounded `Redirects::record_404()` bot UA regex. Re-ran gates sequentially: `npm test` 80/80, PHPCS 13/13, scoped
  PHPStan 0 new errors (`QueryFilter.php:228` pre-existing), full single-run PHPUnit **1,377 tests / 8,972 assertions /
  0 failures / 0 errors / 1 pre-existing deprecation**, 2-hop HTTP + N=30 codec CPU benchmark (`gz_json` +1.69 ms
  median decode at 2,000 products for -96.5% payload), and desktop/mobile/no-JS browser tests (all pass, 0 console
  errors). Verdict: **GO for staging / NO-GO for direct production** pending live WP + MariaDB + Redis smoke checks.

### 2026-12-30 — Cart links, checkout shipping labels, recommendations and catalog performance

- **CartLink / Stories:** reviewed the new `FillPlan`, cart fill adapter and Stories avatar markup. Two isolated local
  browser profiles confirmed that a quantity-2 link for a stock-1 product adds one, and that a valid link containing
  only an out-of-stock product leaves an existing 3-item cart untouched. A simulated post-preflight add failure now
  restores prior quantities, coupons and custom cart item data. The Stories avatar now has no empty `src`.
- **Checkout:** a local CP 1900 flow selected pickup while a free Flex rate existed; the progress copy incorrectly said
  Flex was already selected. `FreeShippingProgress` now marks free delivery as achieved only when that exact free
  non-pickup rate is chosen. Added a regression case. Isolated local sessions persisted CP 1900 + c6/pickup at
  $620,000 and CP 5000 + cash/Correo Argentino at $558,000 after reload; no order or payment was submitted.
- **Compatibility / product data:** local `RelatedProducts::ids_for(1067)` returned seven in-stock matches before two
  out-of-stock matches. Local product 1067 has a raw name with sizes reversed relative to its structured front/rear
  attributes; the rendered H1 and SEO title follow the structured order. No production product data was changed; the
  actual fitment source for that record remains for the catalog owner to verify.
- **Production read-only measurements:** five new-process `/catalogo/` requests returned 200 with 1.85–3.62 s TTFB;
  three requests on one reused connection measured 0.28, 0.11 and 0.10 s. HTML was 256,615 B with
  `Cache-Control: private, no-store`, `x-cache: MISS` and `cf-cache-status: DYNAMIC`. Five stylesheet responses were
  Cloudflare-cached, gzip-encoded, 127–160 ms TTFB; the two theme CSS files are 292,567 B and 223,114 B uncompressed.
  No `Server-Timing` or origin profiling was available, so the cause of the variable catalog TTFB is not established;
  no production cache or CSS change was made.
- **Checks:** `composer check:module -- CartLink Stories Compatibility Shipping` passed PHPCS, PHPStan and 191 PHPUnit
  tests (1,897 assertions) on PHP 8.4.28.

### 2026-12-29 — Agent context review

- CLAUDE.md:2 imported both full contracts. AGENTS.md:22 cited an obsolete version. Load by scope and consult Api::CONTRACT. Documentation only.

### 2026-12-21 — Global search interaction review

- The dropdown follows the visible viewport and keeps metric tire designations together. Product suggestions use text links. Menu mode, submenus, filters and panel scroll persist through search focus and dismissal.
- Chromium verified the Benelli TRK 502 kit catalog at 1366, 1600, 375 and 390px, including the nine product links, panel dimensions and expanded states. A reduced viewport simulated the keyboard. PHPCS, PHPStan and 1304 PHPUnit tests passed. The two existing JavaScript analytics failures remain.

### 2026-12-21 — Anchored global search (contract 2.17)

- The header uses the existing product ranking, size snapshot, compatibility lookups and garage state. A short-lived shared snapshot covers preview requests without Redis. Query text is excluded from the preview's server-side cache keys.
- Review caught duplicate product sizes, missing construction in radial size links, and a stock-ranked group labeled as search popularity. The preview displays the technical title once, radial selections preserve construction, and the initial state identifies available sizes by availability.
- Chromium exercised the local catalog at 1366, 1920, 375 and 390px. Checked concurrent query replacement, year gap, axle selection, Mi Garage, radial and kit URLs, product navigation, browser Back, keyboard, menu and filters. Emulated reduced mobile viewport height. The local data has no Honda CB 190 and its XTZ 250 ABS records start in 2026.
- PHPCS and PHPStan passed. PHPUnit ran 1304 tests with the existing deprecation. JavaScript has two existing baseline failures in analytics tests. Browser checks captured local search events with external requests blocked.

### 2026-12-21 — Finder, garage, shipping and catalog contract 2.16
- Keep gaps in published motorcycle years. The Argentine ABS launch predates the first local ABS record, but no model-year fitments were inferred. Suggestions distinguish ABS from Sin ABS.
- The filtered catalog owns its badges and heading. Clearing the filter restores the saved garage context. The paired theme consumes the new heading and memoized contact URL.
- Pickup requires an actual quote. Review caught an in-flight quantity change losing the pending postcode. Fixed with a regression test and re-reviewed.
- Local wp-env, both packages active. PHPCS, PHPStan level 8 (one worker on WSL), PHPUnit 1299 tests / 8205 assertions (existing RestCacheTest metadata deprecation), 12 Node test files passed. Chromium at 375 and 1366 px. Guest garage removal, selection, reload, history with a different saved motorcycle, CP 1900 product/cart/checkout, CP 5000, invalid CP and blocked response verified. External scripts blocked. No payment, live account, admin builder or production tests.

### 2026-12-16 — Managed admin experience and best sellers
- Store decision: fix the full current layout in a standalone MU policy. The plugin ZIP stays portable. Preserve
  stored settings and permissions. No editable fields or restore actions while managed, even for administrators.
- `DashboardSales` shares Analytics coverage and scoped cache checks with the product ranking. Verified locally
  that WC 11.3.2 ignores raw `status_is` on the Products REST route; the scoped Analytics query filter works.
  Browser: seven-day empty state and 30-day results with five native edit links, retired URL without fields or Save.
- `motored-review` flagged an update risk in the initial local loader: the release ZIP excludes `bin/`. Installed
  the standalone MU file directly instead and verified byte equality. `composer check`: 1,265 tests, 7,965
  assertions, existing RestCacheTest deprecation. No production install.

### 2026-12-16 — AdminExperience Phase 3 — Motored Dashboard
- Independent preflight found four Phase 2 issues. Fixed `Navigation.php:151–178,287` (preserve upstream ordering
  in Original; ignore Custom overrides in Commercial), `Config.php:183–190` (close side-menu table before custom
  navigation), `AdminExperienceAdmin.php:58–113` (detached form owners so Enter does not reset navigation).
  Browser confirmed legacy Simplified selected, detached reset form and native Save. Phase 1 and paired theme work
  retained. CodeGraph returned SQLITE_BUSY twice; reviewed sources directly.
- Independent `motored-review` approved after `DashboardSales.php:48–58` rejected dates before a known partial
  backfill (GMT), with a dedicated regression test. Missing import-status APIs degrade to unavailable. Fixed
  narrow layout next to the floated WP Screen Options control at 375px.
- WP 7.2 / WC 11.3.2, commercial navigation and HPOS on: temporary localhost dashboard override removed after testing;
  saved option SHA-256 unchanged. Checked valid and invalid custom ranges, empty period, daily SVG/table, six shortcuts,
  completed list and low-stock route. Native dashboard and shop had no overview CSS. Counts at `all_admin_notices`
  priorities 99–101 for 30 days: 88 SQL then 58 for another HTTP request. Separate CLI render: 82 then 17 SQL
  **within one process**, subscriber 0. Local only, not a production budget. Reuse import health per render;
  no persistent customer cache. Compare against realistic load and Redis in staging.
- Disposable isolated database with HPOS off: native WP users, CRUD orders including failed/cancelled, partial refund,
  variation quantities, individual/global thresholds, unmanaged and backordered products. Verified list and edit
  destinations and rendered output via WP-CLI; no browser sign-in as Shop Manager. See #159–#160.
  Local shop storage remained HPOS on, compatibility off, six unsynced orders. No production changes.
- `composer check` passed (PHPCS, PHPStan, 1,261 PHPUnit tests / 7,914 assertions; pre-existing doc-comment
  deprecation in `RestCacheTest::test_if_none_match`), `npm test` 18/18. WP-CLI module POT extraction, incremental
  es_AR merge and MO compilation. Contract remains 2.9. Staging and #156 browser matrix open.

### 2026-12-15 — AdminExperience Phase 1 (authoring record; independent `motored-review` recorded below)
- Analysis: modules plug in through `Plugin::MODULES`; settings through `SectionRegistry` in WooCommerce > Ajustes >
  Motored; one non-autoloaded option per module via `Options`; shared admin CSS already loads on that tab, so the
  module ships no asset. Real slugs read from the running local admin: Posts `edit.php`, Comments `edit-comments.php`,
  Portfolio `edit.php?post_type=featured_item` (registered by the theme in `inc/post-types/post-type-ux-portfolio.php`,
  which also adds its counters to "De un vistazo" and its own UX Builder/`blocks` post type, left untouched), WooCommerce
  `woocommerce`, Products `edit.php?post_type=product` (Reviews = `product-reviews` submenu, kept), Analytics
  `wc-admin&path=/analytics/overview`, Marketing `woocommerce-marketing`.
- Delivered: `src/Modules/AdminExperience/` (`AdminExperienceModule`, `Config`, `Navigation`, `Dashboard`, `AdminBar`,
  `AdminExperienceAdmin`), es_AR strings, unit tests, README, skills, VERIFY #156–#158, staging checklist.
- Contract 2.8 (both packages): the first version hardcoded `featured_item` in the plugin; `ThemeContractTest` caught the
  theme name in a comment and rule 9 forbids theme knowledge anyway. Now the plugin detects third-party content types
  generically and the theme declares its Portfolio through `motored_admin_experience_menu_items` (`default` `yes`);
  `THEME-CONTRACT.md`, the theme's `MOTORED-CONTRACT.md` and `Api::CONTRACT` updated together.
- Local runtime check (wp-env, real data copy, `localdev` administrator + a temporary shop manager deleted afterwards):
  off = menu, toolbar and dashboard identical to before; on = Posts/Comments/Portfolio gone, every other menu kept
  (incl. UX Blocks, Pagos, Historias, Mercado Pago); hidden screens still answer 200; WooCommerce hidden → link under
  Escritorio; storefront toolbar unchanged; no Motored asset on the storefront; WooCommerce form save stores the option
  with autoload `off`; restore needs nonce (403 otherwise) and confirmation, deletes only `motored_admin_experience`; a
  shop manager sees no field and gets 403 on restore; no PHP notice in `debug.log`.
- Known: denied-section notice from `SettingsTab::denied_message()` still says "ajustes avanzados" for every gated
  section (pre-existing, shared with Google sign-in/Backups); no browser console check of WooCommerce React pages with
  the WooCommerce menu hidden (VERIFY #156). Theme changed only to declare its Portfolio (contract 2.8 above).

### 2026-12-15 — AdminExperience Phase 2 — Commercial Navigation
- Independent `motored-review` found no source-level blocker in Phase 1 security, capability, nonce, restoration,
  review isolation, or frontend isolation. It confirmed the exact React-with-WooCommerce-menu-hidden scenario was not
  exercised; neither reviewer nor author changed the saved `motored_admin_experience` option.
- Browser check with the existing local state and HPOS enabled: native Orders route `admin.php?page=wc-orders` returned
  200 and marked Pedidos active; WooCommerce Analytics React route returned 200 and marked its native section active;
  Analytics had no captured console errors. Products, Reviews, Customers, Coupons, Marketing and Settings also returned
  200 with native active items. On later Customers/Marketing loads, console capture found
  `Permissions policy violation: unload is not allowed in this document.` and `Store "wc/marketing" is already
  registered.`; attribution is unconfirmed. WooCommerce top-level menu was visible during this initial route check; the
  hidden-menu test is recorded below.
- Then tested #156 with a temporary local `option_motored_admin_experience` filter that hid WooCommerce without
  changing the saved option; removed the temporary MU-plugin after the browser run and confirmed the option remained
  unchanged. Orders list/detail/new returned 200; Analytics overview and Products in-app navigation worked and retained
  the Analytics active menu; the Dashboard fallback was present. Orders has no active menu entry when its parent is
  hidden (expected), but remains directly accessible. No console errors were captured on those landing/navigation
  checks. WooCommerce's `customer-effort-score` script still emitted an unload Permissions Policy console violation on
  Orders edit/new; the Marketing duplicate-store error was observed with that menu visible. Neither error is attributed
  to AdminExperience.
- Added `menu_mode` with `original` as the default (including older Phase 1 options), plus explicit `commercial` and
  `custom` modes. Official `custom_menu_order` / `menu_order` filters permute only catalogued items and existing native
  separator slots, placing separators at group boundaries without creating entries; unknown plugin menus stay in place
  with their relative order preserved, and ties are deterministic. Custom values are bounded/validated; custom titles
  affect only native labels.
- Added optional `priority` metadata (bounded `0..9999`) to existing `motored_admin_experience_menu_items` declarations
  for extension-provided default ordering; old 2.8 filter arrays still work, so `Api::CONTRACT` and both contract docs
  advance additively to 2.9. Theme behavior itself is unchanged.
- No custom Orders route/shortcut was added. The local Orders screen is WooCommerce's native HPOS-aware `wc-orders`;
  its submenus and product-review, Analytics, Marketing, customers, coupons, settings and active-menu behavior stay
  native. No HPOS toggle or settings were changed.
- Tests/docs cover modes, backwards-compatible configuration, invalid values, unknown menus and safe native title
  updates. Quality gates and full suite are recorded in the final Phase 2 report.

### 2026-12-14 — Smarter search: motorcycles in free text, riding style synonyms, richer search analytics
- Problem: "cubierta royal enfield interceptor" in the finder answered "No encontramos esa moto" (every word had to be in
  the model; "cubierta" was also cached as a dead query, so every longer text was answered locally), and the store
  search for "… con tacos" found nothing ("tacos" is in no motorcycle, so the motorcycle path was dropped).
- `Support\SearchIntent` (pure, shared by `ProductSearch`, `/finder/bikes`, `SearchBikeSuggest` and, through
  `cfg.intent`, the finder script): riding style synonyms (dual: mixtas, doble propósito, doble terreno, on/off; knobby:
  tacos, taqueras) and tube phrases become intents; tire nouns and filler are ignored when matching a motorcycle.
  `ProductSearch` narrows to the matching `pa_uso` / `pa_tubo` only when some result has it (index v5 stores both).
- Fixed: "sin cámara" / "con cámara" listed every tire (only "camara" was kept and both kinds contain it).
- `SearchBikeSuggest` (contract 2.7): `section.motored-search-bikes` on store searches that name a motorcycle and found
  nothing or answered through it; links to the motorcycle page. Zero cost elsewhere (search pages only, inlined CSS).
- Analytics: `search_intent`, `usage`, `moto`, `bike_suggestions` on search events; finder `search` and `search_abandon`.
  The Umami "Search events" setting must be on for any of them to be sent.
- Theme untouched (owner's instruction): the new block uses tokens only; the theme can style it later.
- Tests: `SearchIntentTest`, `SearchIntentSearchTest`, `EventsTest::test_search_context_reads_the_intent_of_the_text`,
  PHP/JS parity `tests/js/search-intent-parity.test.js` on `tests/fixtures/search-intent-cases.json`.

### 2026-12-14 — Technical improvement pass (assets, rewrites, PHP 8.1, gates)
- `Support\Assets::version()` (file mtime, memoized) versions every plugin asset; it replaced hand-written suffixes and six private copies of the same helper. `compat-tab.js`, `checkout-capture.js` and `review-photos.js` only carried `MOTORED_CORE_VERSION` (0.1.0) and never busted caches. `AssetsTest` blocks a return to hand-written versions.
- `Support\RewriteFlush`: Mi Garage, motorcycle pages, size pages and merchant feed request one soft flush, run last on `admin_init` (it was up to four flushes on the first admin load after activation).
- `strict_types` in `TireTitleParser`, `MatchEngine`, `KitSpec`, `TireSpecs`, `SearchText`; `Stories\OverlayPosition` backed enum behind `StoryRepository::sanitize_pos()`.
- PHPStan level 8 with `phpstan-baseline.neon` (236 existing errors, to shrink); `package.json` pins esbuild 0.28.2 (the release zip shipped unminified JS because esbuild was not installed) and runs `npm test`; CI workflow and `bin/pre-commit` hook. No theme change, no contract change.
- Checked, no change: storefront scripts only listen to WooCommerce jQuery events when jQuery exists (no dependency). Open: four modules read `REMOTE_ADDR` directly (BikePages notify, Recovery capture and link, ReviewPhotos) while `RateLimiter` trusts proxy headers; unify once the proxy setup in front of the VPS is confirmed.
### 2026-12-12 — Validated pair registered (owner decision, local only)
- Validated pair (local commits, not pushed, no tag): motored-core $mc, flatsome $fl.
  WooCommerce 11.3.2, Mercado Pago Checkout Pro 8.11.1 (CheckoutPro::VALIDATED_VERSION), PHP 8.4.28 (web and CLI, sodium), WordPress 7.2, MariaDB 12.3.4, Api::CONTRACT 2.6.
- Suite in wp-env: 1163 tests, 7211 assertions, 1 skip, 1 deprecation, no failures. Owner decisions: orders without a plan keep their current behaviour; a guest cart is cookie-only and is never adopted by a typed e-mail.
- External blocker: Mercado Pago sandbox (live preference, IPN, refunds, Checkout Pro callbacks) was not exercised. VERIFY rows 77 and 80–86 keep their partial status until it runs.
- Still open: staging checklist, LCP on a production-like server (the wp-env TTFB dominated LCP), and a real Store API request for the http_request_args filter.
### 2026-12-12 — Local hardening and runtime review (not staging sign-off)
- [Reproduction, 158-ID matrix, checks, performance and restore](LOCAL-VERIFY-2026-12.md).
  Both packages started clean. Docker became unavailable during phase 0; runtime
  results use PHP 8.4.28 (web and CLI) and MariaDB 12.3.4 with fresh synthetic data; PHP 8.5.13 was only a Windows fallback.
- `Stories/StoryRepository.php:145`: on a cold transient cache, cache invalidation
  could replace the newly inserted story ID. Captured it first; failing regression
  reproduced and fixed, two IDs reloaded in MariaDB, expiry and purge verified.
- `Seo/Redirects.php:210`: preview rejected same-path external migrations accepted
  by import. Both now share destination normalization and the same-host loop check.
- `Support/Options.php:130`: autoloaded rewrite registration primed other modules
  before registration finished. Defer priming to non-autoloaded reads. The SQL
  budget still fails without Redis; see the measured call sites before sign-off.
- `bin/build-zip.sh:119`, `Backup/Scope.php:27`: keep CodeGraph databases out of
  the paired theme archive and backup scanner. Shell sources use LF on Windows.
  No contract, compatibility header or validated gateway version changes.

### 2026-12-11 — Standardized product name on cards and product page (contract 2.6)
- New `Api::product_title( $product )`: the name the SEO module already gives `<title>`, JSON-LD and the Merchant feed (`Seo\ProductLabel::label()`): "Kit de cubiertas Metzeler 120/70ZR17 + 160/60ZR17 Roadtec SE 01", "Cubierta Pirelli 110/80-18 58T TT MT60". Front size first (from `Storefront::resolve_full_size_label()`), no "M+S" noise, whatever the ERP name says; the plain name for non-tires. Chosen with the owner over the technical two-line title (hard for a lay customer) and the raw catalog name (rear size first in kits, inconsistent codes). Renaming catalog products was ruled out: the name hardly reaches Google, the SEO module already standardizes it.
- Theme: the card prints it (13px / 700 every screen), the line before the price is gone, and cards are aligned by row (an inline footer script, only on pages with cards, sets the top block's min-height to the tallest in its row, sliders included, then resizes Flickity); spare height of the price block goes above the button. The product page H1 (24 / 20px, sentence case) and the sticky add to cart bar show the same name. The kit two-line title and the "Kit" tag below are superseded.
- Checks: phpcs, phpstan, phpunit 1146 (ThemeContractTest asserts 2.6 + doc). Local render: tires get the label, clothing keeps its name, footer script hooked. motored.ar at 375 / 1280px with the new rules injected (not deployed): prices and buttons level per row in the grid and in the home slider (viewport height = tallest card).

### 2026-12-11 — Kit card title and phone login lightbox (theme only, follow-up to 2.5)
- **Kit title:** measured on motored.ar (95 kits): a card is ~162px on a 375px phone and ~179px on desktop, while a street kit ("120/70ZR17 + 160/60ZR17") needs ~167px at 12.5px and ~198px at 15px. One line only fit by shrinking the type (10.5px on phones, singles cut to 11.5px). Now kits print front and rear size on two lines at the normal size (`.mt-card-title__specs--kit`, front first; the "+" is visually hidden, kept for screen readers and copy, since the stack and the tag already say "pair") and an outlined "Kit" tag (light line, black text) before the model; phone singles are back at 12.5px. Size stays the first line, as on single tires, so the grid scans by size.
- **Login lightbox on phones:** Flatsome's `.mfp-container` already pads 30px and the content subtracted another 32px (46px gap each side, 283px box at 375px). Now 16px gap and 20px padding like the Mi Garage dialog, tabs start below the close X (it covered "¿Ya tenés cuenta?") and stay on one line at 13px.
- Checked on motored.ar at 375px and 1280px with the new CSS/markup injected in the browser only (not deployed).
- **UX Builder product cards:** the card rules were scoped to `.products .product-small`, a class UX Builder "Products" rows (default style, slider) do not have, so those cards lost the price line, the card padding and the bottom-aligned price block. Rescoped to `.row .product-small` (same specificity). New Customizer option "Show Tags" (`product_box_tags`, Product Catalog > Product Box) hides the card tags row everywhere.
- **Mobile spacing:** Codex had tightened only the catalog grid (card text at 14px, 1px off the 15px page edge). The theme now has one phone gutter `--mt-ds-gutter` (12px) for every container, row and column, 20px vertical rhythm (columns, page wrapper, sections) and every product grid or slider aligned to it. Measured on motored.ar (home, shop, search, product, cart, Mi cuenta, Mi Garage, hubs): all content moves from 15px to 12px, cards included.

### 2026-12-11 — Google sign-in module (contract 2.4)
- New module `GoogleLogin`: OAuth 2.0 code + PKCE (S256) + OIDC nonce; state/verifier/nonce/redirect in an encrypted (`Support\Secrets`), single-use, HttpOnly, SameSite=Lax cookie (`__Secure-` when https), no DB writes; public REST routes `motored-core/v1/google/start|callback` (302, `nocache_headers()`); id_token claims validated (iss, aud/azp, exp, nonce, `email_verified === true`) without a signature check because it comes straight from Google's token endpoint over verified TLS (`sslverify` forced, 64 KB limit). Client Secret stored like the WAHA key (encrypted option `motored_google_login_secret`, write-only, Replace/Delete, `manage_options`, wp-config constants win).
- Linking: `motored_google_sub` meta, then verified e-mail (first e-mail link rotates the password of non-paying accounts against pre-registered e-mails), else `wc_create_new_customer()` when WooCommerce registration is open. Accounts with `manage_options`, `manage_woocommerce`, `edit_posts`, `edit_users`, `list_users`, `promote_users` or `unfiltered_html` (filter `motored_google_blocked_caps`) are never signed in by Google.
- Storefront: button at the top of the login and register forms (theme account lightbox, Mi cuenta, checkout login), guest card "Comprá más rápido" at the top of checkout, shortcode `[motored_google_login]`, unlink in Mi cuenta; results via `?motored_google=<code>` (WooCommerce has no session in REST) shown as notices on the landing page; Umami `login` / `sign_up` (method google) only for logged-in landings.
- Decision: the token exchange is a synchronous external HTTP call in a customer request, accepted as the one exception to rule 1 because the customer is waiting for exactly that answer (callback only; no page render does it).
- Reviews: ECC security + PHP reviewers. Applied: pre-registration hijack, broader blocked caps, sslverify/size limit, Secure cookie behind TLS proxy, oversized redirect dropped, double unslash, replay args stripped from the return URL, spoofed login/signup results ignored for guests, secret memo, dead guard, tests. Not applied: rate limiting (callback without the matching cookie returns before any HTTP; start writes nothing); `?error=` cancelling an in-progress flow (nuisance only).
- Checks: phpcs, phpstan, phpunit 1146 (with ext-sodium; without it the sodium tests skip). Buttons checked in a browser harness with the theme CSS at 394 px; the real Google round trip is pending staging (STAGING-CHECKLIST "Google sign-in", VERIFY rows).

### 2026-12-11 — Tire finder audit and fixes (contract 2.3)
- Audit of the finder (CatalogFilters) and its analytics found: a kept motorcycle that no longer exists (404) left the finder on an error every time it opened; `size_search` mixed size/rim/kit without a source; finder misses never reached Umami; the finder depended on another trigger loading the Mi Garage script; "Show tires" could wait on the garage POST; public GETs sent cookies; ETag headers never produced a 304; the dialog CSS was inlined into every page.
- Fixes: 404 forgets the kept search, other failures offer "Try again"; schema `finder_open` (tab), `size_search` + `source`/`kind`/`kit_sizes`, `moto_select` + `position`, `search`/`search_no_results` + `source` (`finder`, `search` home box, `search_page`), `search_no_results` + `moto`; misses reported once they stay 1.2 s on screen (deduped); `SearchFinder::mount()` enqueues `GarageAssets`; navigation waits at most 1.2 s; `credentials: 'omit'` on public GETs (finder, `motored-ui.js`, `compat-garage.js` bike profile); `Support\RestCache` answers `If-None-Match` with a bodyless 304 (CatalogFilters and Compatibility); header field CSS split (`search-trigger.css`), dialog CSS fetched on intent/idle; size-looking text skips `/finder/bikes`, known-empty prefixes answered locally, superseded requests aborted; tire brand suggestions (`brands` in `/filters/sizes`, `.is-brand`); a11y (tab ids, tabpanel label, list focus with `aria-activedescendant`, list name); `SearchText::query_parts()` prepares the finder query once; dead `RestController::register()` removed; `Api::search_finder()` (contract 2.3) so the theme renders the trigger only when the dialog exists; release zip minifies CSS (`bin/minify-css.php`, −17.5%) and JS when esbuild is installed; tests define plugin constants in the bootstrap so each class passes alone.
- Not changed on purpose: `/filters/sizes` stays unversioned (a versioned URL would add a per-page version read and can pin stale data behind a page cache; 5 min + SWR is the trade-off); `finder_model_index` still runs its JOIN per request without Redis (production has Redis; cache is not the source of truth).

### 2026-12-11 — Recovery manual WhatsApp send failed with `no_whatsapp`
- Cause: `ChatResolver` got `numberExists:false` from WAHA check-exists for an Argentine mobile (`+549…`) and cached that answer 24 h, so every retry of "Enviar WhatsApp ahora" failed without asking WAHA again; the notice showed the raw code.
- Fix: resolver retries `54…` (without the mobile 9) when `549…` is unknown and uses WAHA's chat id; `resolve( $phone, true )` skips the cached negative for manual admin actions (Recovery manual send, WAHA test message); the Recovery notice shows the translated reason and points to "Abrir en WhatsApp Web" (new es_AR string). `ChatResolverTest` added. Not verified against the production WAHA (no credentials locally): if WAHA still says the number does not exist in both forms, the number really has no WhatsApp account (or the session engine cannot see it).

### 2026-12-02 — Catalog search and tire auto-fill review

- Reviewed the current plugin working-tree changes, including catalog-search fallback, AJAX catalog interactions, and compatibility tire auto-fill. The independent review's reported empty es_AR translation was already present as `Medida (%d)` in `languages/motored-core-es_AR.po`; no change was needed.
- `node --check` passed for the three changed JavaScript files and `git diff --check` passed. PHPUnit, PHPCS and PHPStan could not run because PHP is unavailable in this environment (Composer is also unavailable); live WooCommerce/Action Scheduler and storefront behavior remain unverified.

### 2026-12-02 — Tire auto-fill audit

- Independent review found and prompted fixes for ambiguous title markers, unsafe kit inheritance, overwriting existing fields, and concurrent or stale batch actions. Suggestions are editable; inferred axle positions require review and existing tire attributes are protected. Cancellation filters the auto-fill hook and group regardless of arguments (VERIFY #138).
- Production displayed a completed batch of 93 and 357 already-filled products, but retained no batch product IDs or before-values. One product was inspected; this is not a full audit of the applied batch. Existing sheets were not changed by this work and need comparison against authoritative specifications.
- PHPCS on the five affected production PHP files, PHP/JavaScript syntax and `git diff --check` passed. Parser examples were exercised in isolation. PHPUnit, PHPStan and live Action Scheduler interaction remain unverified because Composer was unavailable and Studio PHP reported configuration/bootstrap files unreadable. Added regression tests require execution in a working environment.

### 2026-12-02 — Product gallery responsiveness audit

- Independent static review approved the theme thumbnail strip and InstallGallery navigation fixes. The strips now recalculate overflow when their available width changes; the staging checklist covers hidden tabs, filters and both ends of the strip.
- JavaScript syntax, PHP template syntax and `git diff --check` passed. PHPCS passed on 238 files. Composer was unavailable; direct PHPStan and PHPUnit runs could not read their configuration/bootstrap paths with the available Studio PHP runtime. Visual and interaction checks with both packages active remain pending: Studio WP-CLI returned EPERM and the local site did not respond. Production was not modified.

### 2026-12-01 — Joint theme and plugin audit remediation

- Fixed the pending compatibility migration and covered cache behavior. An isolated copy of the Studio database
  upgraded from `2026112407` to `2026112602`; rerunning the migrator applied zero changes.
- Unified filtered catalog indexing, kept restrictive robots directives, adjusted sitemap and WooCommerce aliases,
  paginated the Merchant feed, and accepted complete tire sizes typed with dashes or spaces.
- Flatsome restores failed account submissions, offers plain account links, preserves the country selector when a
  choice exists, and renders an empty-home shop fallback. Mi Garage offers a retry after a failed guest import and
  preserves the local selection until the account import succeeds.
- Verified Studio HTML for clean, filtered, paginated and transactional routes, sitemap and feed, login error focus
  on desktop, and the account registration tab at 375 px. Studio guest checkout stays enabled with its native
  login reminder. PHPCS, PHPStan and PHPUnit were run through PHP 8.3 because Composer was unavailable in PATH.
- Public HTTP checks found four product sitemap URLs on `motored.ar` and dynamic Cloudflare responses for home
  and shop. Catalog changes address demonstrated correctness issues. Production content, DNS/cache, payment and
  e-mail acceptance checks remain in the theme release checklist. Independent reviewer verdict: APPROVE.

Record each review: date, reviewer, scope, findings, fixes, pending items.

### 2026-12-01 — Portable agent workflow (self-review)

- Scope: repository instructions, skill discovery, and team roles for Codex, OpenCode, and Claude Code. The storefront contract was outside this change.
- Checked skill links, YAML and TOML metadata, role parity and the OpenCode command template in both repositories. Codex discovered 20 core skills and 2 theme skills. OpenCode listed the three subagents in both repositories. Interactive invocation and delegation remain unverified.
- `composer check` was blocked because Composer was unavailable. A fallback using Studio PHP reported coding standards findings in existing PHP, PHPStan could not read its configuration, and PHPUnit requires the missing `mbstring` extension.

### 2026-11-17 — Stage 1 authoring (self-review; needs independent review)
Run with PHP 8.5.9 (project targets 8.1–8.3; 8.1/8.3 runs pending).
- PHPCS: reserved-keyword param names (`$namespace`/`$default`) renamed; missing docblocks fixed; `hide_save_button` global covered by scoped `phpcs:ignore` in `SettingsTab::output`.
- PHPStan: `SettingsTab::output()` return type, constants in `tests/phpstan-bootstrap.php`, `@param-out` for `$found`.
- Brain Monkey cannot propagate by-ref `$found`: in-memory fakes in `tests/stubs/object-cache.php`.
- Result: phpcs clean, phpstan level 6 no errors, phpunit 52 tests / 125 assertions OK.
- Pending: every `VERIFY.md` row `unverified`/`partial`; staging checklist; PHP 8.1/8.3 runs; independent `motored-review`.

### 2026-11-17 — Stage 2 Waha authoring (self-review; needs independent review)
Environment had NO `php`/`git`: `composer check`, phpunit, phpcs and phpstan were NOT run; code and tests were written
and reasoned by hand (phone cases were cross-checked with a Python port). `.pot`/`.po`/`.mo` updated (74 entries,
`.mo` read back with Python gettext).
- Known risks to check first: phpcs (camelCase method names carry scoped `phpcs:ignore`), phpstan level 6 on
  `Sender`/`WahaAdmin` (`never` return type), PHPUnit/Brain Monkey expectations in `SenderTest`.
- Pending: VERIFY.md rows 21-28 on a real WordPress + WAHA; independent `motored-review`.

### 2026-11-17 — Stage 3 OrderNotifications authoring (self-review; needs independent review)
Environment had NO `php`/`git`: `composer check`, phpunit, phpcs and phpstan were NOT run; code and tests were written
and verified against `vendor/php-stubs/woocommerce-stubs/` and WPCS sniffs by inspection. `.pot`/`.po`/`.mo` updated
(110 entries, `.mo` compiled and read back with Python `gettext`).
- Known risks to check first: `NotifierTest` Mockery mocks for `WC_Order`/`WC_Order_Item`, PHPStan level 6 on
  `OrderHooks::country_calling_code` / `OrderNotificationsAdmin::save_events` (`wp_unslash`), PHPCS on inline script.
- Pending: VERIFY.md rows 29-34 on a real WordPress + WooCommerce + Mercado Pago Checkout Pro; independent `motored-review`.

### 2026-11-17 — Stage 4 Recovery part A authoring (self-review; needs independent review)
Environment: a PHP 8.5.9 binary was borrowed from another session's scratchpad (project targets 8.1-8.3). Results: phpunit 174 tests OK,
phpstan level 6 0 errors, phpcs clean. Also fixed in passing: stage 2 `SenderTest` (`expectDone` needs `zeroOrMoreTimes()`), stage 2/3
phpstan/phpcs findings (Sender backoff index, `OrderNotifications\Config`, hook-name warning). `.pot`/`.po`/`.mo` updated (187 entries,
`.mo` read back with Python gettext). Reviewer: look first at `CaptureService` (query budget), `RecoveryAdmin::process_request` (nonces), `Repository`.
- Not executable here: browser behavior of `checkout-capture.js`, real DB (`dbDelta`, prepared SQL), WooCommerce hooks, AS scheduling, list table.
- Pending: VERIFY.md rows 35-44 on a real WordPress + WooCommerce; independent `motored-review`.

### 2026-11-18 — Stage 5 Recovery part B authoring (self-review; needs independent review)
Results: phpunit 196 tests passing (100%), PHPStan level 6 clean, PHPCS clean.
Delivered:
- 3-step sequence: Step 1 (WhatsApp, 60m), Step 2 (email, 1440m), Step 3 (off, 4320m); dynamic next_action_gmt and expired status.
- Action Scheduler scanner: `motored_recovery_scan` (every 15 min, LIMIT 50), non-blocking, enqueues `Sender::enqueue('recovery_step', id, step)`.
- Send-time checks: sending window (09:00-21:00 in site timezone), recent order detection (marks converted), stock resolution, suppression, soft limits (1/24h, 3/week).
- Email integration: `AbandonedCartEmail extends WC_Email` registered via `woocommerce_email_classes` (file loaded only inside callback), HTML/plain templates.
- Recovery & Opt-out Links: `?motored_recover` and `?motored_optout` handled in `template_redirect` via strict `isset` check; tokens hashed with SHA-256 (7-day validity); salted hash table `motored_suppressions` (migration `2026111901`).
- Admin: Settings section with steps table, window, coupon, tokens, fallback, limits; list table & detail with manual actions ("Enviar WhatsApp ahora", "Enviar email ahora", "Abrir en WhatsApp Web", "Copiar link") protected by nonces and `manage_woocommerce`.
- i18n & Docs: Full es_AR (voseo) translations compiled, README updated, skill updated (<= 30 lines), VERIFY.md updated (rows 45-48).

### 2026-11-18 — Stage 6 Recovery part C authoring (self-review; needs independent review)
Environment: `php` 8.5.9 available (project targets 8.1-8.3). Results: phpunit 243 tests OK, phpstan level 6 0 errors, phpcs clean (see the final run below). `.pot`/`.po`/`.mo` updated (278 entries, `.mo` read back with Python gettext).
- Delivered: `OrderCase`, `OrderRecovery` (pure rules), `OrderSync`, `OrderStepHandler`, `OrderNote`, `Emails\PendingPaymentEmail` + templates, `Config` order steps, admin (settings, detail, order-aware manual actions), `Repository::find_for_order`, adapter methods in `OrderHooks`.
- Changed behavior of part B: cart rows convert into order rows at creation and are resolved on payment; `Status::derive_row` never marks orders as abandoned; "abandoned" counts and filters are carts only.
- Reviewer: check first `OrderSync::apply` (lookup/convert/paid), `OrderStepHandler::handle` (re-check before send, fallback email), `RecoveryResultHandler::advance_step` (order timing) and the `CaptureService` session guard.
- Not executable here: WooCommerce/Mercado Pago behavior, real DB, AS runs, e-mail rendering, admin screens. Pending: VERIFY rows 49-57 on staging with MP sandbox; independent `motored-review`.

### 2026-11-18 — Stage 7 review (motored-review; reviewer = different agent session; no staging findings provided)
Tools: `composer check` (PHP 8.5.9) green before and after: phpcs clean, phpstan level 6 0 errors, phpunit 247 tests OK. Branch `review/stage-7`,
first commit is a snapshot of the uncommitted stages 2-6, then one commit per fix.

**Performance proof (public GET page view, read from code):** `motored-core.php` only defines constants, registers the autoloader and 4 hooks.
`Plugin::boot()` (plugins_loaded@20): `init` -> `load_textdomain` (reads the .mo file, no query); `Options::register_defaults('general')` is memory only;
modules: `WahaModule::should_load` false (admin/cron/ajax/cli only); `OrderNotificationsModule::should_load` false on GET (true on POST / `wc-api`);
`RecoveryModule::register()` only adds hooks (`woocommerce_email_classes`, `wp_enqueue_scripts`, `template_redirect`, 3 cart-change hooks,
2 order-created hooks, `woocommerce_order_status_changed`) plus `Options::register_defaults` (memory). On a page view: `CheckoutScript::enqueue` returns at
`is_checkout()` (no query) and `RecoveryLinkHandler::handle` returns at `isset()`; the other hooks fire only on cart/order events.
**Option reads during bootstrap: none.** Option reads happen lazily: checkout page `motored_recovery` (1 query without a persistent cache) + the only asset
(`checkout-capture.js`, 1.5 KB, defer); `Logger` reads `motored_general` only when logging; admin `admin_init` reads `motored_schema_version` (migrations) and
two hourly Cache flags. `woocommerce_email_classes` instantiates our two `WC_Email` (their settings options) only when WooCommerce builds its mailer, not on page views.
No HTTP outside Action Scheduler workers and the 2 WAHA admin test buttons / manual send actions.

Findings and fixes (commit):
- FIXED (9f306ba) `RecoveryToken`: raw tokens were stored in Cache (=`wp_options` transients without Redis) and a cache miss rotated the token, breaking links already sent; opt-out on plain GET (mail scanners/WhatsApp previews prefetch) — HMAC tokens, hash-only storage, reuse until expiry, stateless opt-out, POST confirmation.
- FIXED (c170856) `Scanner::run` read-then-clear could enqueue the same row twice on overlapping runs -> atomic `Repository::claim_due()`; `OrderSync::resolve_paid` could log "recovered" twice (IPN + return) -> `Repository::update_if_status()` compare-and-set.
- FIXED (5dd1ed2) jobs left running after deactivation / uninstall without "delete data" -> `Plugin::deactivate()` + uninstall always unschedules; uninstall deletes our WC e-mail settings.
- FIXED (60dcc89) i18n: e-mail classes/templates used Spanish msgids missing from .pot/.po (and "\n" inside msgids) -> English source + es_AR; catalog regenerated (295 entries, `msgfmt --check`); `bin/i18n.sh` now scans `templates/`.
- FIXED (e189116) cart handler marked a cart `recovered` when ANY order (even pending/on-hold) existed in another session -> closes it as `converted`; removed dead code (`CaptureService::convert`, `Repository::mark_converted*`, `*::unschedule`, `Schedule::adjust_to_window`, `EventMap::expected_status`).
- FIXED (this commit) `MessageLimiter` cache keys were md5(phone) (reversible) -> keyed HMAC (`Suppression::hash`).
- OK: every admin action checks `manage_woocommerce` + nonce (`RecoveryAdmin::process_request`, `handle_note`, `save_steps`; `WahaAdmin::guard`; `OrderNotificationsAdmin::save_events`); wc-ajax capture has nonce + session/IP rate limit and reads the cart server-side; every `$wpdb` query is prepared (only fixed table names/whitelisted ORDER BY interpolated); logs mask phones and never carry text/body/API key; Cache is never the source of truth (limits, throttles, breaker, summary, notices are best-effort; migrations idempotent); window uses `wp_timezone()` and GMT storage; `bin/build-zip.sh` ships only motored-core.php, uninstall.php, readme.txt, LICENSE, src/, templates/, assets/, languages/ (README.md stripped).
- PENDING (needs staging/decision): recovery link GET still restores the cart and marks `clicked` when a scanner prefetches it (VERIFY #45); WAHA API key is printed in the password input HTML (prefer the constant); the checkout page reads `motored_recovery` (1 query without Redis) to decide whether to enqueue the script; order meta `_motored_*` is kept on uninstall on purpose; all VERIFY rows remain unconfirmed (risk order at the top of VERIFY.md); PHP 8.1/8.3 runs.

### 2026-11-18 — Theme-agnostic audit (all modules)
New rule 9 in AGENTS.md and a checklist item in `motored-review`. Audit by grep (theme names, `get_header`/`get_footer`, layout ids): no PHP
referenced a theme; findings and fixes:
- FIXED `assets/js/checkout-capture.js` used the layout ids `billing_email/billing_phone/billing_first_name` and `form.checkout` only (broke on Blocks) -> detects by `type` and `autocomplete`, resolves the classic/Blocks root lazily, listens on `document` (no MutationObserver, no jQuery); 2.0 KB.
- FIXED ReviewPhotos depended on the WC review template hooks -> fallbacks: core `comment_form_field_comment` (field), core `comment_text` (thumbnails, only if the template does not fire `woocommerce_review_before_comment_text`), and a JS injection into `#reviews #commentform` as last resort. Never duplicated (per-request flag / per-review map; wrapper class renamed `motored-rp-field`). The JS acts only if the form exists.
- OK: opt-out/recovery pages use `wp_die` (standalone core page, no theme) and redirects; e-mails use `wc_get_template_html` with templates under `templates/emails/` (theme-overridable) and inline CSS only; own assets are the 2 scripts, no stylesheet; no jQuery.
- Unit tests added for ReviewForm/ReviewDisplay fallbacks. New VERIFY rows 68-70; theme matrix in STAGING-CHECKLIST. PENDING: staging on the three themes. No new strings (.pot/.po/.mo unchanged).

### 2026-11-18 — End-to-end flow review (theory, by code reading + scenario tests)
Flows traced: order status -> OrderNotifications -> Sender -> handler -> order note; cart capture -> scanner -> step 1 WhatsApp -> step 2 e-mail -> expiry
and the paid path; pending/failed/on-hold sequence; recovery/opt-out links; ReviewRequests scheduling/skip rules; ReviewPhotos rules; activation/deactivation/uninstall.
Scenario tests: `tests/Unit/Scenarios/FlowsTest.php` (chain + consistency: hooks vs uninstall, kinds vs handlers, default placeholders vs Renderer).
Bugs fixed (one commit each):
- FIXED `WahaModule` registered the `motored_waha_send` callback with 4 accepted args but every job carries 5 (`priority`) -> priority was always lost (`normal`), so the low-priority share of the daily cap never applied to recovery/review messages and retries lost their priority. Constant `Sender::HOOK_ARGS`; regression tests.
- FIXED `RecoveryResultHandler`: the scanner clears `next_action_gmt` when it claims a row; a skipped WhatsApp step (no stock, suppressed/invalid phone without e-mail fallback, limiter, empty text) left the row `active` with no next action forever -> now moved past the step (`release_skipped`); sending-window reschedules and closed rows are untouched.
- FIXED `Renderer::format_items` appended a hard-coded Spanish "y N más" (outside i18n) -> translated `and %d more` (es_AR `y %d más`).
- FIXED `Notifier::short_reason` showed "unexpected error" for `session_down`/`http_error` order notes -> own messages (es_AR added).
- OK (no change): hook/kind/option names agree across modules (3 jobs, 3 kinds, each with one handler and result listener); all default-text placeholders are resolved by the Renderer; migrations 2026111801/2026111901 cover the 3 tables dropped by uninstall; modules that handle jobs register handlers in admin/ajax/cron/cli.
- PENDING / known: a claimed row stays without next action if `Sender::enqueue` fails right after the claim (Action Scheduler missing) — needs staging; Recovery is `enabled=yes` by default (acts as soon as Waha is configured); VERIFY #71 added. `docs/FEATURES.md` (pt-BR) describes the owner-facing behaviour.

### 2026-11-19 — WAHA API key from the panel (secure)
Decision: the API key can be set 100% from WooCommerce > Settings > Motored > WhatsApp. Priority constant `MOTORED_WAHA_API_KEY` > panel. Stored in its own option
`motored_waha_secret` (autoload=false, no `register_setting`, not in REST), encrypted by `Support\Secrets` (libsodium secretbox, random nonce, key = generichash(`wp_salt(auth)` + label), `v1:` + base64);
unreadable = not configured + es_AR warning, never an exception. Write-only field (never rendered, not even encrypted; empty keeps; errors never repopulate), Replace / Delete with own nonce and confirmation.
`manage_options` only for URL and key (render + save + `KeyGuard`). `KeyGuard` (`pre_update_option_motored_waha`): host/port change deletes the key with a warning; `user:pass@` URLs rejected;
https still mandatory. Central redaction in `Logger` (X-Api-Key/api_key/Authorization keys and registered secret values) and `Result`; test proves only `Config` and `WahaClient` touch the key.
Audit (info, user id, no value): saved/replaced/deleted/host change. Status shows only the state. `uninstall.php` deletes `motored_waha_secret` explicitly. A plain legacy key in the settings array is migrated when an admin opens the section.
Audit of Logger, order notes (Notifier/Recovery notes use `Result::code` only), WahaClient, Result, error messages, test buttons, Status, privacy exporters (none read settings) and uninstall: no path printed or logged the key.
Tests: `SecretsTest`, `ApiKeyTest`, `WahaAdminSecretTest`, Logger/Result redaction. Results (PHP 8.3.36 with ext-sodium): phpcs and phpstan clean; phpunit green except 2 pre-existing `Recovery\ScheduleTest` failures (timezone data, unrelated, fail on a clean checkout).
PENDING: VERIFY #88 (libsodium on the VPS, stable salt) and #89 (real save actions) on staging; independent `motored-review`.

### 2026-11-18 — Launch safety: master switch and test mode
Decision: WhatsApp sending is OFF by default (`motored_waha[enabled]=no`); with it on, test mode (default yes) only sends to `test_numbers`
(normalized, one per line); the admin must turn test mode off to reach real customers. Enforced once, in `Sender::handle` (switch before the circuit breaker,
allowed list after the handler built the message, before any WAHA call); discarded jobs finish with `sending_disabled` / `test_mode` (no retry, no e-mail fallback),
logged without PII and noted by OrderNotifications, ReviewRequests and Recovery (order notes / history). Recovery now defaults to disabled; OrderNotifications,
ReviewPhotos and ReviewRequests keep their defaults. Status row + warning notice show the state. Tests: `DeliveryModeTest`; VERIFY #72. PENDING: staging check of the settings fields.


### 2026-11-18 — PaymentPlans part A authoring (self-review; needs independent `motored-review`)
Results (PHP 8.5.9): phpunit 393 tests OK (43 new), phpstan level 6 clean, phpcs clean on the plugin (run with `--ignore='reference/*,vendor/*,build/*'`: the untracked `reference/` copy of the MP plugin is picked up by the default `composer check` and fails phpcs; it is not part of this change). `.pot/.po/.mo` updated (393 entries, `msgfmt --check`).
- Delivered: `PlanCalculator`/`Plan`/`Plans`/`Quote`, `Presenter`, `Storefront` + `PlanDialog` + `assets/js/payment-plans.js` (2.0 KB), `CheckoutPlans`, `PaymentPlansAdmin`, `GatewayCheck`, adapters `Integration/WooCommerce/{PlanHooks,CheckoutState}` and `Integration/MercadoPago/CheckoutPro`.
- Perf check by reading: `register()` reads no option; the cart-fee path tests the session before `Config`; script/dialog only when a link renders; no HTTP; no migrations/tables.
- Reviewer: look first at `CheckoutState::cart_base_cents` (cart totals at the fee hook, VERIFY #76), `CheckoutPlans::on_posted_data` (order of `woocommerce_checkout_posted_data` vs `update_session`) and the `.motored-plan-selector` fragment + `update_totals_on_change` refresh (VERIFY #75).
- Pending: VERIFY #73-#79 on staging (themes matrix, variable products, tax/coupon/shipping totals, HPOS); Blocks checkout and part B (Mercado Pago installments from `_motored_plan_max_installments`).

### 2026-11-18 — PaymentPlans part B authoring (self-review; needs independent `motored-review`)
Results (PHP 8.5.9): phpunit 429 tests OK, phpstan level 6 clean, phpcs clean on the plugin (default `composer check` still scans the untracked `reference/`). `.pot/.po/.mo` updated (`msgfmt --check`). Payment type ids checked against MP docs only (VERIFY #82).
- Delivered: `PreferenceFilter`, `PreferenceRewriter`, `Reconciler`, `CheckoutPro` (version, order id from reference, payment meta), Status row, version notice; `motored_plans_reconcile` added to `Plugin::ACTION_HOOKS` and `uninstall.php`.
- Reviewer: look first at `PreferenceFilter::guard` (every path that returns the original args must be provably "no plan"), the `order not found` policy (blocks only while the module is enabled), and `Reconciler` on-hold side effects (VERIFY #84).
- Pending: sandbox run of the staging checklist (cash/3/9, fail closed, reconciliation), real `/v1/payment_methods` list for AR.


### 2026-11-19 — OrderTracking authoring (self-review; needs independent `motored-review`)
Decision: tracking is its own module (no tables, no carrier API). One entry per order in meta `_motored_tracking`; carriers editable in Motored > Seguimiento and shipped EMPTY (no invented URLs). Idempotency per channel by code hash (`_sent_*`), plus `_carried_*` when a processing/completed WhatsApp or e-mail already carried the code. Manual orders follow the OrderNotifications setting.
- Delivered: `TrackingLink` (pure), `Tracking`, `Config`, `Presenter`, `TrackingNotifier` (kind `order_tracking`, priority high), `TrackingEmail` + templates, `CustomerDisplay`, `OrderTrackingAdmin`; Renderer placeholders `{tracking_*}`; default texts of processing/completed carry `{tracking_block}`.
- Perf: no query on public pages (order meta first, option only with tracking); no HTTP; no assets; no JS.
- Reviewer: look first at the save hook for HPOS/legacy (VERIFY #90), the carried flags written while an e-mail renders (#92) and the delayed dedicated send (default 3 min, AS hook `motored_tracking_email`, WhatsApp via Sender delay) that fixes the one-click duplicate with the completed message; regression tests cover before/same click/after/changed code.
- Pending: VERIFY #90-#92 on staging; independent review.

### 2026-11-19 — Compatibility + Mi Garage authoring (self-review; needs independent `motored-review`)
Results (PHP 8.3.36): `phpcs` clean (152/152 files), `phpstan` level 6 clean (146/146 files), `phpunit` 559 tests / 2137 assertions OK (32 pre-existing skips untouched; 28 new unit tests across 10 suites under `tests/Unit/Modules/Compatibility/`). `.pot`/`.po`/`.mo` updated (687 compiled MO entries, 0 missing Compatibility strings, binary round-trip verified).
- Delivered: `docs/COMPATIBILITY-PHASES.md`, `Config`, `SizeParser`, `TireSpecs`, `AttributeInstaller`, `CompatibilityMigration` (7 tables, `2026112001`), `CompatCache`, `CatalogRepository`, `ProductIndexRepository`, `ProductIndexSync` (hash-guarded + optional Phase 7 auto-fill), `CliCommands`, `JsonImporter`, `JsonExporter`, `ImportRunner`, `MatchEngine`, `GarageRepository`, `GarageEndpoint`, `Privacy`, `RestController`, `Storefront` (selector shortcode, `?moto=`/`&pos=`, `noindex`, 3 tabs), `CompatibilityAdmin`, `CompatibilityModule`, adapters `AttributeHooks` + `CompatibilityHooks`, 4 vanilla `defer` scripts (`compat-selector.js` 2,695 B, `compat-tab.js` 2,454 B, `compat-garage-page.js` 1,409 B, `compat-garage.js` 3,795 B), module README & skill, `uninstall.php` cleanup (preserves `pa_*`).
- Perf check by reading: `CompatibilityModule::register()` executes 0 DB queries and enqueues 0 scripts; `CompatCache` uses `Support\Cache` only when `Cache::is_persistent()` is true; `the_posts` primes loop fits in 1 query; ERP price/stock updates skip writes via `terms_hash`; storefront HTML uses uniform `<span hidden data-motored-fit>` markers (0 REST calls on normal browsing).
- Pending: VERIFY #93-#103 on staging across Storefront, block theme and Flatsome; `bin/i18n.sh` run where GNU gettext exists; independent `motored-review`.

### 2026-11-19 — Compatibility + Mi Garage hardening pass (all 9 external review findings resolved)
Results (PHP 8.3.36): `phpcs` clean (152/152 files), `phpstan` level 6 clean (146/146 files), `phpunit` 562 tests / 2156 assertions OK (32 skipped; +3 new regression tests in `ProductIndexSyncTest` and `JsonImporterTest`). `.pot`/`.po`/`.mo` updated (702 compiled MO entries, 0 missing Compatibility strings).
- Fixed:
  1. Enforced simple-product scope in `AttributeHooks::is_simple_product()`, `ProductIndexSync::on_product_save()`, and `ProductIndexSync::sync_product()` (deletes any non-simple product rows before hash short-circuit).
  2. Added synchronous Action Scheduler failure fallbacks in `ProductIndexSync::flush_dirty()`, `ProductIndexSync::run_reindex_action()`, `CompatibilityAdmin::handle_tool_action()`, and `ImportRunner::start()` / `run_batch()`.
  3. Added async import lifecycle tracking (`ImportRunner::get_last_status()`, `active_job()`, `resume_active()`, `cancel_active()`), concurrency lock, 15-minute stale job cleanup (`STALE_SECONDS = 900`), partial-import completion reporting (`status = 'partial'`), and admin controls (`Last import status` box with resume/cancel actions).
  4. Added write-time year-overlap guard in `JsonImporter::import_chunk()` when inserting new versions (`has_year_overlap()`).
  5. Updated `RestController::public_response()` to emit content-derived `ETag` and `Cache-Control: public, max-age=60, stale-while-revalidate=300`.
  6. Hardened frontend JS (`compat-selector.js` 2,788 B request sequence tokens `bSeq`/`mSeq`; `compat-garage.js` 4,101 B `try/catch` storage wrappers + in-memory fallback + `!r.ok` + post-success `mg_s` sync flag; `compat-garage-page.js` 1,542 B snapshot rollback on API error; all 4 scripts verified with `node --check`).

### 2026-11-19 — CatalogFilters module (Phases 1–5) + Upgraded Compatibility SSR Tab (self-review)
Results (PHP 8.3.36): `phpcs` clean (165/165 files), `phpstan` level 6 clean (159/159 files), `phpunit` 571 tests / 2221 assertions OK (32 pre-existing skips; +9 new unit tests across 5 suites under `tests/Unit/Modules/CatalogFilters/`, including a 3,000-product disjunctive facet benchmark). `.pot`/`.po`/`.mo` updated (755 compiled MO entries, 0 missing strings across Compatibility + CatalogFilters). JS syntax checked with `node --check`.
- Delivered:
  - Migration `2026112101`: `in_stock tinyint(1) unsigned NOT NULL DEFAULT 1` + `idx_stock` on `motored_compat_product_index`, updated exclusively on `woocommerce_product_set_stock_status`.
  - `src/Modules/CatalogFilters/`: `Config`, `CatalogFiltersAdmin`, `FilterState`, `SnapshotInvalidator` (anti-storm 60s cooldown + concurrency lock; price/qty never invalidate), `FacetEngine` (1-SQL parent-product snapshot, O(N) disjunctive counts across 11 facets, imperial no-profile sizes, kits excluded from unit-only facets, live `wc_get_product_ids_on_sale()`), `QueryFilter` (`?oferta=1` post__in intersection + `noindex, follow`), `RestController` (`GET /filters/sizes`, `GET /filters/suggest?q=` with 0 DB LIKE queries), `SearchShortcode` (`[motored_buscador layout="tabs|split"]`), `FilterRenderer` (`[motored_filtros]`), `FilterWidget`, `StorefrontAssets`, `CatalogFiltersModule`, `README.md`, `.claude/skills/motored-module-catalog-filters/SKILL.md`.
  - Upgraded `Storefront::render_compat_tab()` + `[motored_compat_list]` via `CompatListRenderer` (SSR HTML cached by spec, grouped by brand in 2 columns, collapsed to 6 brands, 120-item inline cap with on-demand REST hydration, instant alias search, client-side Mi Garage highlight).
  - Assets: `assets/css/catalog-filters.css` (theme-agnostic `.motored-*` + CSS variables), `assets/js/catalog-search.js`, `assets/js/catalog-filters.js`, updated `assets/js/compat-tab.js`.
- **DIVERGENCE:** Public storefront requests that render `[motored_buscador]`, `[motored_filtros]`, `FilterWidget`, or receive filter URL params (`?oferta=1`, `?filter_*`, `?product_brand=`) read non-autoloaded option `motored_catalog_filters` (and `woocommerce_hide_out_of_stock_items`) lazily inside the callback — never during `CatalogFiltersModule::register()`. Unfiltered public pages without shortcodes/widgets still execute 0 queries, 0 CSS and 0 JS.
- Pending: VERIFY #104–#109 on staging (stock status transitions, native `?product_brand=a,b`, disjunctive counts vs actual shop results, `?moto=` pagination/sorting, mobile off-canvas drawer, page cache + `noindex`).

### 2026-11-20 — Compatibility flow audit & natural admin/storefront UX improvements (self-review)
Results (PHP 8.3.36): `phpcs` clean (165/165 files), `phpstan` level 6 clean (159/159 files), `phpunit` 577 tests / 2629 assertions OK (32 pre-existing skips; +3 regression tests in `JsonImporterTest` covering cross-rim equivalence rejection, `force_draft` import override, and bundled `compat-base-ar.json` validation). `node --check` clean on `compat-selector.js` (2,909 B), `compat-garage.js` (4,107 B), `compat-tab.js` (3,381 B) and `catalog-search.js` (7,393 B). `.pot`/`.po`/`.mo` updated (862 compiled MO entries, 107/107 new Compatibility strings verified, 0 missing).
- Fixed:
  1. `src/Modules/Compatibility/data/compat-base-ar.json`: fixed `"schema_version": 3` -> `1` so `JsonImporter::parse_payload()` accepts the 20-brand / 179-model / 183-version / 366-fitment Argentine base catalog (47 published verified, 136 draft).
  2. `JsonImporter` & `CompatibilityAdmin` (`save_equivalence`): enforced same-rim diameter guard (`$src['rim'] === $dst['rim']`) and added `force_draft` prefill option + accurate published/draft counts + error/busy/queued links on WooCommerce Settings.
  3. `CatalogRepository` & `ProductIndexRepository`: added `summary_counts()`, `find_brand_by_id()`, `update_brand()`, `find_model_by_id()`, `update_model()`, `set_version_status()`, `fitments_for_versions()`, `set_equivalence_approved()`, `count_indexed()`, and alias search (`m.aliases LIKE`) inside `list_versions()`.
  4. `CompatibilityAdmin` + `assets/admin/motored-admin.css`: redesigned `Productos > Compatibilidad` around **Motorcycles** (`versions`) as default tab with overview/setup box, active background-import banner, 1-step **Quick add motorcycle** (`quick_add_moto` with `<datalist>` autocomplete), Brand/Status/Verified filters, batched inline Front/Rear sizes, bulk actions + 1-click Publish/Draft, live **Store matching preview** on version edit, Brand/Model edit forms, 1-click equivalence Approve/Pause, filter-preserving pagination, and read-only compatibility index status on WooCommerce simple product edit screens.
  5. Storefront JS: auto-selected single-range years in `compat-selector.js` and `catalog-search.js`, reset garage selector after save in `mode="garage"`, exposed `ev` in `compat-garage.js` and eliminated false-negative Mi Garage badges in `compat-tab.js` when products match > 120 bikes.
- Pending: VERIFY #93–#109 on staging; independent `motored-review`.

### 2026-11-20 — Product General field/filter clarification & initial catalog prefill reliability fix (self-review)
Results (PHP 8.3.36): `phpstan` level 6 clean (159/159 files), `phpunit` 578 tests / 2636 assertions OK (32 skipped; added `ImportRunner` sync test in `JsonImporterTest` and `notes` DDL assertion in `CompatibilityMigrationTest`, updated `PluginTest` schema version). `.pot`/`.po`/`.mo` updated (869 compiled MO entries, 341 Compatibility strings, 0 missing).
- Fixed:
  1. `CompatibilityMigration` & `Plugin`: registered migration `2026112201` changing `compat_versions.notes` from `varchar(255)` to `text DEFAULT NULL` (35 verified versions in `compat-base-ar.json` had notes of 262–379 chars) and added UTF-8 safe `CatalogRepository::truncate()` guards across brand/model/version/fitment/equivalence writes.
  2. `ImportRunner::start()` & `CompatibilityAdmin`: added `'sync' => true` option used by prefill confirmation so importing the 183-version base catalog executes immediately instead of stalling in Action Scheduler queues; removed transient dependency from prefill preview/confirm by running `JsonImporter::dry_run()` directly on `load_base_json()`; added `formnovalidate` to tool buttons in WooCommerce Settings and supported prefill execution from the Compatibility `Import/Export` tab (`return_to=import`).
  3. `CompatibilityAdmin::render_product_meta_field()`: clarified `_motored_full_size` as an optional display override for the Technical Information tab (not a filter taxonomy), pointing explicitly to the Attributes tab (`pa_posicion`, `pa_medida-delantera`, `pa_medida-trasera`) and adding a live **Catalog filters (`pa_ancho`/`pa_perfil`/`pa_rodado`)** readiness indicator alongside the compatibility index readout.
- Pending: VERIFY #93–#109 on staging; independent `motored-review`.

### Compatibility simplification (2026-11-20)
- Settings button "Prefill base catalog" used a two-step preview/confirm flow that was easy to miss; replaced by a direct import (same handler as Productos > Compatibilidad). Admin tabs reduced to Motorcycles / Import-Export / Advanced. Version edit form now sets OEM front/rear sizes directly.
- Base JSON: 4 fitments with `fit_type: compatible` (BMW S1000RR 2010-2014) were being imported as OEM; now alternatives. 136 of 183 versions are drafts by design (legacy data pending verification) and stay hidden in the store until published.
- Not verified in a browser/WordPress runtime: composer check parts run (phpunit, phpcs, phpstan) only.

### Compatibility: OEM designation (2026-11-20)
- Size key = width/profile/rim only; ZR/R/B is construction, not part of the size. Added per-fitment `designation` + derived `req_construction`. Remaining published JSON rows keep canonical sizes until each manual is checked: re-enter them as printed (e.g. `120/70ZR17`) in the edit form or the JSON and re-run the base import (idempotent).

### Review: Compatibility + Mi Garage + CatalogFilters (2026-11-20)
- Fixed: CatalogFilters smart-search labels diverged from Compatibility labels; guest prompt linked to the shop (no selector there); "Active" translated as plural. Added per-request memo for matching ids. Open: guests have no place to see/switch their saved bikes outside the selector flow (Mi Garage is My Account only); `auto_fill_dimensions` defaults to `no`, so the size search needs Ancho/Perfil/Rodado filled on products (CatalogFilters readiness status shows it); products indexed before the construction rule need a reindex; not browser-tested.

### Compatibility: product tire meta box (2026-11-20)
- Owner request: tire technical data must come pre-listed, outside "Datos de producto". Added `ProductTireAdmin` (meta box `motored-tire`, hook `add_meta_boxes_product`, save on `woocommerce_admin_process_product_object`) + `TireAttributePlan` (pure planner). Removed the general-tab fields and `AttributeHooks::register_product_meta_hooks()` (replaced by `register_product_box_hooks()`). Existing products read back from their attribute terms; old-style products (Width/Profile/Rim only) are rebuilt for display. Not browser-tested; `add_meta_boxes_product` and `WC_Admin_Meta_Boxes::add_error` listed in VERIFY #104.

### 2026-11-20 — Compatibility + Mi Garage UX, REST cascade & Technical Info overhaul
- Fixed & improved across product edit, storefront inline checker, Mi Garage, and Technical information tab:
  1. **Product edit meta box (`ProductTireAdmin`, `motored-admin.css`, `motored-tire-box.js`):** Positioned `#motored-tire-pos` inline right next to the postbox title (`motored-box--postbox`) with drag/toggle propagation stopped and full untruncated labels; aligned all inputs/selects to 32px height in a balanced 2-row grid with dynamic size label (`Medida` vs `Medida delantera`), km/h hints in speed ratings, collapsible `_motored_full_size` override, storefront summary preview, 2-column compatible moto list, `visible=false` on `pa_ancho`/`pa_perfil`/`pa_rodado` & single-tire `pa_medida-*` (preserving taxonomy terms for `CatalogFilters`), and clean attribute cleanup when switching back to `No es una cubierta`.
  2. **Product-page compatibility checker (`Storefront.php`, `compat-garage.js`, `compat-selector.js`, `Config.php`):** Replaced the home-page redirect on `[¿Sirve para tu moto? Elegí tu moto]` with a lazy inline `.motored-compat-banner__picker` (`mode="check"`, 0 REST calls until opened) showing saved-bike quick chips + brand/model/year/version selector + OEM sizes on incompatible badges (`show_incompatible_badge` default `yes`).
  3. **Mi Garage & REST cascade (`RestController.php`, `GarageEndpoint.php`, `compat-garage-page.js`, `catalog-search.js`, `catalog-filters.css`):** Added path-based REST routes (`/compat/brands/{id}/models`, `/compat/models/{id}/years`) and `?`/`&`-safe query URL helpers so cascades never break after Brands on Plain `?rest_route=` permalinks; added `oem` factory sizes to bike profiles; enqueued `catalog-filters.css` in `GarageEndpoint`, `Storefront::shortcode_selector()`, `render_active_bike_bar()`, and `render_single_fit_banner()`; styled Mi Garage cards, active badge pill, OEM sizes, and empty state.
  4. **Technical information tab (`TireSpecs.php`, `AttributeHooks.php`, `AttributeInstaller.php`, `Storefront.php`):** Added verified ETRTO `LOAD_KG` table + `TireSpecs::format_load_speed()` (`69H (hasta 325 kg · 210 km/h)`), renamed `pa_linea` to `Modelo` (with automatic `wc_update_attribute()` migration on Step 1), enforced fixed row order (`Marca -> Modelo -> Medida completa -> [Medida delantera/trasera for kits] -> Posición -> Índice -> Uso con cámara -> Construcción -> Tipo de uso -> extras`), and hid redundant `Ancho`, `Perfil`, `Rodado`, and separate load/speed rows.
- Checks run after final code/test edits (PHP 8.3.36, Windows):
  - `phpcs src/Modules/Compatibility src/Integration/WooCommerce/AttributeHooks.php`: 25/25 files clean (0 errors, 0 warnings). Full-repo `phpcs` reported 0 errors/warnings in all touched files and 1 pre-existing unrelated error in `src/Modules/ReviewPhotos/ReviewUploads.php:59` (`WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound`).
  - `phpstan analyse --memory-limit=1G`: 161/161 files `[OK] No errors`.
  - `phpunit`: 589 tests, 2742 assertions, 0 errors, 0 failures (32 pre-existing unrelated skips); `phpunit tests/Unit/Admin tests/Unit/Modules/Compatibility`: 66 tests, 966 assertions, 0 skipped, 0 failures.
  - `node --check` clean on `assets/admin/motored-tire-box.js`, `assets/js/compat-selector.js`, `assets/js/compat-garage.js`, `assets/js/compat-garage-page.js`, `assets/js/catalog-search.js`.
  - `.pot`/`.po`/`.mo` updated (`languages/motored-core-es_AR.mo`: 941 compiled entries verified from binary).
- Pending: Live WordPress/WooCommerce staging verification of VERIFY #93–#110 (both Pretty and Plain permalinks, Flatsome/Storefront/block themes).

### 2026-11-20 — `[motored_buscador]` REST cascade & `split` layout/CSS fixes
- Fixed & improved `[motored_buscador]` (`CatalogFilters`):
  1. **Path-based REST & resilient cascade (`CatalogFilters\RestController`, `StorefrontAssets`, `catalog-search.js`):** Added `/motored/v1/filters/sizes/{ver}` alongside `/filters/sizes`, reset cached promises on failure (`szP = null`, `brP = null`), added `Loading...`, `No models available`, `No tire sizes available yet.`, and inline error feedback (`[data-role="size-msg"]`, `[data-role="moto-msg"]`), and switched motorcycle cascade to `/compat/brands/{id}/models` and `/compat/models/{id}/years` so brand/model/year cascades work on both Pretty and Plain (`?rest_route=`) permalinks.
  2. **Responsive `split` & `tabs` layout (`SearchShortcode`, `assets/css/catalog-filters.css`):** Converted `.motored-search` to container queries (`@container (min-width: 780px)` with `@supports not` `@media` fallback), prevented 2+1 orphan wrapping with 3-column field grids (`2x2` via `[data-has-variant="1"]` when multi-variant years appear; 1-col under `520px`), added `min-width: 0` + `text-overflow: ellipsis` + normalized `0.9rem` / `2.5rem` controls and explicit `.motored-search__btn` styling so both `Buscar` buttons align cleanly at the bottom of split cards.
- Checks run after final code/test edits (PHP 8.3.36, Windows):
  - `phpcs src/Modules/CatalogFilters src/Modules/Compatibility src/Integration/WooCommerce/AttributeHooks.php`: 37/37 files clean (0 errors, 0 warnings).
  - `phpstan analyse --memory-limit=1G`: 161/161 files `[OK] No errors`.
  - `phpunit`: 590 tests, 2745 assertions, 0 errors, 0 failures (32 pre-existing skips in unrelated modules); `phpunit tests/Unit/Admin tests/Unit/Modules/Compatibility tests/Unit/Modules/CatalogFilters`: 78 tests, 1041 assertions, 0 skips, 0 failures (includes new route test in `SuggestAndModuleTest`).
  - `node --check assets/js/catalog-search.js`: exit 0.
  - `.pot`/`.po`/`.mo` updated (`languages/motored-core-es_AR.mo`: 942 compiled entries).

### 2026-11-20 — InstallGallery module (second product gallery, phase 1; self-review, needs independent `motored-review`)
- Decision: ONE extra gallery "Customer and installation photos" = installation photos picked by the owner (`_motored_install_photos`, native `wp.media` box on the product screen, caption = motorcycle) + photos of approved reviews (ReviewPhotos comment meta). The review screen is unchanged. No tables, no lightbox library, no jQuery.
- Performance: the product page reads two product meta keys already primed with the product (0 queries); `_motored_review_gallery` is DERIVED and rebuilt only on moderation events (`GallerySync`), never on a page view. Product without photos: no option read, no script. With photos: 1 option read, 1 attachment priming query, 1 script (< 2 KB, `defer`); the strip prints `thumbnail` images only (rest are plain links, "+N" chip); the native `<dialog>` loads `large`, never the original.
- ReviewPhotos change: new review photos only generate the `thumbnail`, `medium` and `large` sub-sizes (`FileRules::KEEP_SIZES`, filter `intermediate_image_sizes_advanced`) instead of every registered size.
- Not done (by design): compressing/WebP-converting photos the owner picks and a store-wide compressor = phase 2 module `ImageOptimizer` (shared `Support\ImageProcessor` extracted from `PhotoProcessor` first). Review re-encoding stays synchronous in `comment_post`; measure on staging before moving it to Action Scheduler.
- Admin classes: `.motored-box__thumbs` / `.motored-box__rm` added to the shared stylesheet (`SharedAdminUiTest` only allows the existing prefixes). VERIFY #112-#114. Tests: `tests/Unit/Modules/InstallGallery`, `FileRulesTest::test_keep_sizes_*`. i18n: 17 strings in `.pot`/`.po`/`.mo`.

### 2026-11-20 — Storefront review fixes — Compatibility + Mi Garage + CatalogFilters (all phases of `docs/REVIEW-FRONTEND-COMPAT.md`)
- Findings A1–A5, M1–M12, B1–B9 and improvements 1–8 implemented; see the module READMEs (Compatibility 0.6.0, CatalogFilters changelog) and `STAGING-CHECKLIST.md` "Storefront review fixes (2026-11-20)".
- Root causes worth remembering: WooCommerce does not fire `woocommerce_before_shop_loop` on empty results; the accent color was shadowed by a component-level `--motored-accent: currentColor`; loop badges had no CSS on plain shop pages; kit label came from the axle count instead of the product position.
- Decisions: product page always honest about the active bike (setting now catalog-only); best-fit ordering only when the shopper did not choose a sorting; no auto-reload in the sidebar; JS kept readable (no hand minification), ~4.5 KB gzip for `compat-garage.js`.
- New: `Support\SearchText`, `assets/js/motored-ui.js`, `assets/css/compat.css`, settings `garage_cta`/`oem_first_sort`/`analytics_events`, VERIFY #115 (block themes) and #116 (no-products hook), parity fixture + node test.
- Not verified: no real WordPress/browser run in this session (unit tests, phpstan, phpcs and node only). Theme independence kept: only WordPress/WooCommerce core hooks and block names; no theme selectors (the old `li.product` CSS selector was replaced by our own `--loop` class).

### 2026-11-20 — InstallGallery repair & upgrade + Shared ImageProcessor + ImageOptimizer (`motored-review` audit)
- **Scope audited:** `src/Support/ImageProcessor.php`, `src/Modules/InstallGallery/`, `src/Modules/ImageOptimizer/`, `src/Modules/ReviewPhotos/` (`FileRules`, `PhotoProcessor`, `ReviewUploads`, `ReviewPhotosModule`), `src/Integration/WooCommerce/ProductPageHooks.php`, `src/Plugin.php`, `uninstall.php`, `assets/admin/{motored-admin.css,motored-install-gallery.js}`, `assets/css/install-gallery.css`, `assets/js/install-gallery.js`, `languages/*`, and module docs/skills.
- **Verification (PHP 8.3.36, Windows):**
  - `phpcs` (full repo): **184/184 files clean** (0 errors, 0 warnings; fixed pre-existing `ReviewUploads.php:59` array spacing and `CompatListRenderer.php:181` `@param` type).
  - `phpstan analyse --memory-limit=1G` (level 6): **178/178 files `[OK] No errors`**.
  - `phpunit`: **658 tests, 3079 assertions, 0 errors, 0 failures** (`33 skipped`: 32 `libsodium` unavailable in local PHP, 1 `node` unavailable in PHPUnit subshell). Targeted run (`ImageProcessorTest`, `InstallGallery`, `ImageOptimizer`, `Admin`, `PluginTest`, `FlowsTest`): **88 tests, 540 assertions, 0 skipped, 0 failures**.
  - `node --check`: `assets/js/install-gallery.js` (**3,049 B**, `< 3 KiB`, `defer`, 0 syntax errors) and `assets/admin/motored-install-gallery.js` (**3,313 B**, 0 syntax errors).
  - `i18n`: `.pot`/`.po`/`.mo` compiled cleanly (`1,052` MO entries, **0 missing** translatable strings across `src/`, `templates/`, `motored-core.php`).
- **Audit findings & fixes:**
  1. **InstallGallery root causes fixed:** Added missing `media-views` dependency & `post` context to `wp_enqueue_media()` without `defer` (resolved `wp.media` race on product edit), added quick-edit `present` guard, added caption display & reorder arrows (`←`/`→`), replaced prohibited admin CSS rules in `motored-admin.css` with shared `Admin\Ui` classes, added `placement` options (`before_tabs` default, `after_tabs`, `tab`, `shortcode` via `ProductPageHooks`), fixed `<dialog>` top-layer centering (moved `position: relative` off `<dialog>`), isolated clicks in capture phase + `.no-lightbox` against theme lightboxes, created `assets/css/install-gallery.css`, added filter pills & star ratings, and added `motored_ig_sync_reviews` backfill + migration `2026112401`.
  2. **ImageOptimizer + ImageProcessor:** Extracted `Support\ImageProcessor` (`ReviewPhotos` uploads + `ImageOptimizer` bulk runs share GD/Imagick/WebP/EXIF-strip pipeline); `ImageOptimizerModule::should_load()` skips `$context->is_frontend()` (0 public overhead); native upload filters (`big_image_size_threshold`, `wp_editor_set_quality`, `image_editor_output_format`, `intermediate_image_sizes_advanced`, `image_strip_meta`, `wp_generate_attachment_metadata`); cursor-batched Action Scheduler worker (`motored_image_opt_batch`) with dry-run scan and ERP-safe in-place defaults (`bulk_webp_subsizes` OFF); `uninstall.php` unschedules `motored_image_opt_batch` and cleans `_motored_install_photos`, `_motored_review_gallery`, `_motored_img_opt`.
  3. **No blocking violations found** in new/modified files (pre-existing frontend inline `style=` on `ReviewDisplay.php:119` and `ReviewForm.php:92` left untouched; admin files pass `SharedAdminUiTest` + `AdminAssetsTest` 100%).
- **Pending:** Live WordPress/WooCommerce staging verification of `VERIFY.md` #112–#114, #117–#120 (Flatsome, Storefront, block themes, real GD/Imagick upload + WebP sub-sizes, Action Scheduler batching).

### 2026-11-20 — InstallGallery + ImageOptimizer review (fixes and improvements)
- **Critical (ImageOptimizer):** with "JPEG → WebP" on, the in-place bulk optimizer saved through WordPress' `image_editor_output_format` mapping and could rename WebP bytes to the original `.jpg` URL (wrong `Content-Type`, broken for some clients/feeds). Fixed in `Support\ImageProcessor` (forced MIME + discard on mismatch) with a regression test.
- ImageOptimizer: 3% minimum gain, `bulk_resize` opt-in (default off), cancel race fixed with an uncached DB read, 20 s batch time budget, translated job status.
- InstallGallery: block-theme placement (`woocommerce/product-details`), cheap `deleted_comment`, no-op rebuilds skip writes, cache purge on change, uncapped one-query backfill, native alt text + product-name fallback, retina `sizes`, accessible and readable lightbox JS, accent/focus/reduced-motion CSS.
- i18n: removed 24 duplicate msgids in `.pot`/`.po` (both tools had added the same Compatibility strings; the first translation was kept), 8 new strings, `.mo` recompiled (1060 messages, round-trip checked with Python gettext).
- New VERIFY rows #121 (page-cache purge on `clean_post_cache`) and #122 (Product Details block). Not verified on a real WordPress.

### 2026-11-24 — Core and repository skills audit

- Scope: bootstrap, module contract and registration, shared settings and assets, options, cache, migrations, queue integration, uninstall, development workflow, and repository skills. Reviewed the existing working tree. No runtime or test code was changed.
- Preserve the single plugin and explicit module registry, native WooCommerce settings and logging, WordPress options and image APIs, and the Action Scheduler adapter. The ZIP build already selects runtime files independently of the development dependencies.
- High priority: `src/Plugin.php:175` attaches migrations on AJAX and admin-post requests as well as admin screens. `src/Support/Migrations.php:81` relies on a best-effort cache lock and `src/Support/Migrations.php:104` counts an unchecked version write. `src/Modules/Compatibility/CompatibilityMigration.php:28` and the Recovery schema migrations assume successful DDL. Verify migration outcomes before advancing the version, protect against parallel runs, and keep the gallery backfill (`src/Modules/InstallGallery/GalleryStore.php:119`) out of the interactive upgrade request.
- High priority: `motored-core.php:34` declares Blocks compatibility for the whole plugin, while PaymentPlans documents classic-only checkout support and uses classic checkout hooks (`src/Modules/PaymentPlans/PaymentPlansModule.php:68`). Confirm supported configurations with a real checkout. HPOS and Blocks require separate verification.
- Medium priority: defer REST-specific initialization to `rest_api_init` instead of using request URI guesses as the route registration gate (`src/Support/Context.php:50`). Measure frontend overhead with warm and cold caches. Document explicit feature allowances and keep the base budget for pages where no feature runs. Keep module-specific admin hooks near their modules.
- Medium priority: use the dedicated Action Scheduler group for cancellation (`src/Plugin.php:129`, `uninstall.php:13`), verify scheduler readiness and make recurring scheduling idempotent (`src/Integration/ActionScheduler.php:22`). Publish the complete uninstall retention policy and use native option deletion to invalidate option caches (`uninstall.php:32`).
- Medium priority: define the supported WooCommerce range. The dev lock requires PHP 8.2 or later for PHPUnit 11 (`composer.lock:1300`), while the plugin runtime declares PHP 8.1. Keep PHP 8.1 runtime verification separate or make the development dependency lock installable on 8.1. Verify site and user locales separately and check WordPress's current autoload values in the database.
- Skills: all 14 skill folders have matching names and descriptions, with one skill and README per registered module. They live under `.claude/skills`. Expose one maintained copy through Codex's `.agents/skills` discovery path if both clients are used. Update Stage 1 claims in the overview, correct the add-module migration registration example, and align the review checklist with real performance budgets, feature declarations, and native integrations. Resolve the InstallGallery media dependency mismatch against actual WordPress behavior before updating its skill or test.
- Checks on Windows with PHP 8.3.36 and existing dev dependencies: PHPCS passed for 184 files, PHPStan passed, and all 13 Node parity cases passed. PHPUnit ran 663 tests with 3,111 assertions, one InstallGallery dependency expectation error, and 33 skips. Composer was not on PATH, so its checks were invoked directly.
- Verified a temporary Windows directory junction to this checkout, including the plugin entry point, admin stylesheet and es_AR MO file. Pending runtime verification: link the checkout under WordPress Studio's `wp-content/plugins/motored-core` and smoke-test activation, settings, assets, locale and checkout. Verify migrations, queue behavior and persistent caching on a production-like environment.

### 2026-11-24 — Core audit remediation

- Implemented admin-screen maintenance gates, a database-backed migration lock, checked version writes and schema verification. Added migration `2026112402` to verify schema on sites that already recorded the previous upgrades. The independent review identified lock contention, backfill write failure and SQLite SQL portability issues, which were addressed in the patch.
- InstallGallery queues the upgrade backfill in 50-product batches and retains a pending marker for recovery. Action Scheduler uses the group to cancel pending jobs and uses unique recurring actions. Uninstall deletes options through the native Options API.
- Motored Core declares Cart and Checkout Blocks incompatible while PaymentPlans uses classic checkout hooks. HPOS remains a separate declaration to verify in staging. REST controllers initialize on `rest_api_init`. Compatibility owns its product edit script, and shared CSS stays in the core admin loader.
- Updated affected repository skills, the PHP development requirement, data retention policy and the no-ZIP WordPress Studio setup in README. Codex skill discovery under the protected `.agents` path and real WordPress acceptance checks remain pending.
- Verification on PHP 8.3.36: PHPCS passed for 184 files, PHPStan passed, and PHPUnit with Sodium enabled reported 665 tests and 3,567 assertions, with 2 skipped and no errors or failures. The 13 Node parity cases passed separately. Composer was unavailable on PATH, so the individual tools were invoked directly.

### 2026-11-24 — CatalogFilters module audit

- Reviewed the storefront PHP, REST routes, browser scripts, snapshot invalidation and Compatibility/Mi Garage boundaries. CatalogFilters PHPUnit suite passed (12 tests, 75 assertions). No runtime files were changed during this audit.
- Correctness findings: smart suggestions build a second query delimiter with plain REST permalinks; filter links strip the query from their base; PHP and JS force OR even when WooCommerce interprets an existing attribute filter as AND. The headline count is reconstructed independently from the grid, with a different visibility model on search. Smart Enter can navigate to a partial match, and stale asynchronous results can replace suggestions after input changes.
- Data freshness and performance findings: the client sizes list has no expiration, the no-Redis version falls back to a fixed token, and an invalidation written during a rebuild can be cleared by the rebuilding request. Snapshot reads conflate a failed query with an empty catalog. Autocomplete builds and sorts size combinations before determining whether the query is for a size.
- Recommended scope: retain CatalogFilters, use the WooCommerce query as the grid authority, preserve existing URLs and features, and remove the dependency on Compatibility storefront internals. Compatibility should own the motorcycle catalog and its lookup. Assess moving account, privacy and garage state out of Compatibility during the next module audit. Verify archive and Product Collection parity in a real WooCommerce installation.

### 2026-11-24 — CatalogFilters fixes and Compatibility review

- CatalogFilters now uses complete REST URLs and HTTP caching for sizes, preserves routing parameters and native attribute operators, takes the headline total from the WooCommerce query where available, and respects existing robots directives. Snapshot failures preserve cached data and concurrent catalog changes stay pending for another rebuild.
- The suggestion lookup skips size computation for non-size queries, uses Compatibility's motorcycle catalog lookup, and only routes Enter to an unambiguous exact match. Independent review caught exact aliases, stale submit responses and older cached HTML configuration. These cases were addressed. Tests added for plain archive routing and concurrent invalidation. Full PHPCS and PHPStan passed. PHPUnit reported 667 tests with 2 skipped and no failures. All 13 Node parity cases passed.
- Compatibility and Mi Garage review: prioritize truthful REST mutation responses and safe guest/account synchronization, then bound import and reindex work, preserve existing job progress when scheduling fails, and scope index hooks to relevant product queries and changes. Existing simple-product and one-hop equivalence rules are worth retaining. Split Mi Garage account state, REST callbacks and privacy from the compatibility engine inside the same plugin, retaining current route paths and user meta.
- Pending WordPress verification: Classic and inherited Product Collection archives, plain and pretty permalinks, real cache behavior after stock changes, Garage login/logout on shared devices, and import/reindex retry and cancellation.

### 2026-11-24 — Mi Garage separation and focused Compatibility audit

- Mi Garage is a registered module with account endpoint, authenticated REST controller, repository, browser assets and privacy callbacks. Existing browser-facing paths and server user meta are retained. Guest drafts and account session caches are distinct, and the old ambiguous shared storage is not merged into accounts. CatalogFilters and Compatibility share core storefront assets.
- Garage mutations are serialized per account and failures are returned to the client. Import starts, batches and cancellation are serialized, batch checkpoints survive a scheduling failure, and the admin resume action processes only one batch. Reindex scheduling failures save a resume cursor instead of repeating batches synchronously. Index priming is scoped to the main query and the existing Product Collection integration.
- Focused Compatibility findings for a subsequent fix: index storage failures can still look like successful updates or a finished SQL scan (`ProductIndexSync.php:226`, `:259`); equivalent sizes reached from multiple OEM sizes can use whichever row is visited first (`MatchEngine.php:303`); public product compatibility responses trust an index row without checking current product visibility (`RestController.php:200`); the block query filter can affect secondary product grids (`Storefront.php:281`). Separate the remaining storefront integration responsibilities before considering deeper changes to the matcher.
- Pending live verification: Studio database locking and WooCommerce route/collection behavior, classic/block parity, logged-in page-cache exclusion and guest/account synchronization on real devices.
- Validation using the Studio PHP 8.3.36 runtime: PHPCS passed for 188 files, PHPStan passed, PHPUnit reported 668 tests with one skipped and no failures, and all 13 direct Node matching parity cases passed.

### 2026-11-24 — Compatibility follow-up fixes

- Reindexing distinguishes SQL failure, failed writes and completion. Deferred cursor markers preserve earlier outstanding work, failed removals are retried, and full reindexing includes orphaned or unpublished index rows. The admin action keeps reindex work in the queue and CLI reports an interrupted batch.
- Forward and reverse matching choose direct fitments first and resolve equivalent routes by exactness, then canonical OEM size, before checking that route's requirements. Server cache keys and the compact browser profile schema were updated so the earlier result is not reused.
- The public product-motos endpoint checks the current WooCommerce product and disables HTTP storage of the response. Only the main catalog and inherited Product Collection queries receive the motorcycle filter. The selector has an independent public configuration and Mi Garage attaches its optional save integration using a WordPress action.
- Independent review checked the Product Collection context in the installed WooCommerce source and flagged obsolete browser profiles and failed index removals. Both were handled in this patch. Runtime verification of queue recovery, SQLite query compatibility and Classic/Block storefront behavior remains pending.

### 2026-11-24 — Compatibility: kit per-axle technical sheet (+ CatalogFilters kits-by-size)

- Scope: a kit (front + rear tire sold as one simple product) now has one technical sheet per tire. `KitSpec` (pure) stores `_motored_tire_spec`; the product box shows Front tire / Rear tire sections (size as printed, model, load, speed, construction, tube) with a "copy from front" button; `62H` typed after a size fills load/speed (also for single tires). Index columns `front_construction` / `rear_construction` (migration `2026112403`); `MatchEngine` and `ev()` check each axle with its own construction (`fc`/`rc` marker keys, fallback `c`), reverse cache key `pm3_`. Technical information shows one row per tire for kits with a sheet. Advanced > Product Index lists kits without a sheet.
- Interference review (CatalogFilters / Mi Garage): kits get NO load/speed/width/profile/rim terms (facets exclude kits there, a native `filter_indice-carga` would otherwise list kits the counts ignore); construction/tube terms only when both axles agree. Kits-by-size is a separate `?kit_medida=` view (QueryFilter `post__in` intersection preserving `?moto=`/`?oferta=`, facet `kit_ids` context, chip, `data-kit` kept by `catalog-filters.js`, `noindex`). Mi Garage storage and the bike profile schema are unchanged; cached HTML without `fc`/`rc` still evaluates through the `c` fallback. The index ignores a sheet whose sizes no longer equal the attributes (ERP rewrite safety); products without a sheet keep their previous `terms_hash`.
- Self-review findings fixed during the change: a Brain Monkey stub of `wp_strip_all_tags` in the new test leaked into later suites that probe `function_exists()` (removed the dependency: the line is sanitized on save and escaped on output); kit technical-tab test mock needed the new meta read.
- Validation with the Studio PHP 8.3.36 binary (Composer not on PATH, tools invoked directly): PHPCS clean, PHPStan no errors, PHPUnit 683 tests / 3,698 assertions, 1 skipped (Node parity via shell), 0 failures; `node tests/js/compat-parity.test.js` 17/17 (4 new kit cases). `.pot` regenerated with `wp i18n make-pot` (WP-CLI ordering, hence the large diff), es_AR `.po` merged and filled, `.mo` compiled with `wp i18n make-mo`.
- Bug found while verifying in the browser (pre-existing): `CatalogRepository::ensure_size()` read `$wpdb->insert_id` after `AttributeInstaller::sync_size_term()` had inserted the size terms, so the first product saved with a NEW size got a term ID as `front_size_id`/`rear_size_id` (the product was indexed but had no size; matching and labels silently failed until the size already existed). Fixed (ID read before the term sync) with `EnsureSizeTest`; migration `2026112404` clears every index `terms_hash` and queues a full reindex, because a re-sync alone would see an unchanged hash and keep the wrong IDs. Production sites should let the queued reindex finish after updating.
- Browser verification (Studio site, Classic admin): Kit position shows the Front tire / Rear tire sections, the copy button copies model/construction/tube, `100/80-17 52S` + `130/70-17 62H` saved as load/speed per axle in the sheet and the index, the box summary reads `100/80-17 + 130/70-17 · Kit · Front 52S · Rear 62H`, migrations `2026112403`/`2026112404` applied on `admin_init`, `kit_ids_with_size('130/70-17')` returned the kit and the filter hint linked to `?kit_medida=130/70-17`. The test product was deleted afterwards. The storefront technical rows were checked by unit test only (Compatibility is disabled in this site's settings and was left disabled).
- Pending: storefront check with Compatibility enabled (Technical information rows per tire, `?kit_medida=` grid in Classic and block archives), filling the sheets of existing kits. Still open from the evaluation (phase 2): Quick add replaces the axle OEM and stores no min load/speed; deleting a motorcycle that customers saved in Mi Garage leaves a silent orphan.

### 2026-11-24 — Compatibility admin usability (motorcycle sizes, product box, 2017+)

- Motorcycle edit: data and sizes are separate forms. The data form no longer replaces the OEM sizes on every save (this silently wiped their min load/speed). Sizes are an editable table (`save_fitments`, `FitmentRow`): change position, size, type, limits or note in place, tick Remove, or fill one of the two empty rows; a changed position/size replaces the row because it is part of the unique key. Rows of other motorcycles are ignored. Quick add and the table read `120/70ZR17 58W` as minimum load 58 / speed W. Open ranges are labelled `2017+` (`MatchEngine::format_years()`), "Year to" may be left empty.
- Product box: per-position intro, one bordered panel per tire plus a "Whole product" panel (`.motored-box__panel*`, `.motored-box__grid--wide/--ratings`, `.motored-field__hint` in the shared admin CSS), live load index → kg hint (table passed once as a data attribute), kit preview with kg and km/h per tire, inline warning when Compatibility is disabled.
- Storefront report from the owner ("Additional information" with raw rows): on this site Compatibility is enabled and the tab renders correctly now; the raw rows matched the `ensure_size()` insert_id bug fixed earlier today (the product's index row had no size, so the label was empty and the rows were left untouched). Verified on the Twenty Twenty-Five block theme: single tire (Full size, Index 69H with kg/km/h) and a temporary kit (Front tire / Rear tire rows, matched Benelli TRK 502 2017+ and CFMoto 700MT); the test kit was deleted.
- Browser checks of the sizes table on Benelli TRK 502: add (`120/80ZR17 58W` as Alternative), edit (size and min load) and remove all worked; the data ended as before the test.
- Validation: PHPCS clean, PHPStan no errors, PHPUnit 688 tests (1 skipped: Node via shell), Node parity 17/17; es_AR complete (0 untranslated), `.mo` recompiled.

### 2026-11-24 — Compatibility full audit & Blocks 1–3 remediation

- **Block 1 (critical admin & matching fixes):**
  - Fixed fitments table column clipping on Motorcycle Edit (`Ui::table_open( false, true )` + `.motored-table--wide { min-width: 1040px }` in `assets/admin/motored-admin.css`, `Type`/`Construction` widened to `md`, `Position` to `sm`, `Note` has >= 200 px before horizontal scroll).
  - Unified motorcycle data + tire sizes into ONE `<form>` (`op=save_version`, `has_fitments=1`, `Save motorcycle` + `Save & publish`), preventing silent loss of edits across boxes and blocking publishing motorcycles with 0 tire sizes (`no_sizes` warning).
  - Made `CompatibilityAdmin::save_fitment_rows()` two-phase (deletes before upserts) so swapping sizes/positions across rows in one save never deletes a newly written row.
  - Extracted `MatchEngine::build_axes_from_fitments()` and wired `CompatibilityAdmin::compute_store_match_preview()` to it (fixed stale `'l'`/`'s'`/`'c'` keys that previously ignored load/speed/construction and OEM equivalence inheritance).
  - Fixed `Storefront::resolve_full_size_label()` for kits with a valid `KitSpec` so it preserves saved axle designations (e.g. `120/70R17 + 160/60R17`) instead of rewriting `R` to `ZR`.
- **Block 2 (product screen WP/WooCommerce integration & safety):**
  - Moved `ProductTireAdmin` meta box priority from `high` to `default` (below WooCommerce `Product data`), replaced nested bordered panels inside `.motored-box--flush` with clean hairline dividers, normalized controls to `30px`, replaced the 3-line Load index help text with a 1-line dynamic hint, added live `blur` size-suffix extraction in `assets/admin/motored-tire-box.js`, made compatible motorcycles clickable admin links (via `version_id` in `MatchEngine`), guarded non-simple products on render & save, and validated `TireAttributePlan` before mutating `_motored_full_size` or attributes.
- **Block 3 (robustness, cleanup, i18n, storefront polish):**
  - Applied `CatalogRepository::clean_variant()` before `has_year_overlap()` in `quick_add_moto` and `save_version`; preserved existing model `cc`/`aliases` in `CatalogRepository::upsert_model()` when omitted on partial JSON imports; added delete confirmation dialogs; pruned deleted/draft bikes in `GarageRestController::hydrate_garage_profiles()` and guest 404 revalidation in `compat-garage.js`; removed dead `selector_url` setting/accessor, `FitmentRow::display()`, and legacy CRUD/tool ops; replaced flat pagination loop with `paginate_links()`; translated dry-run summaries, `JsonImporter` dry-run diagnostics and import status labels; guarded `Compatibility\RestController::register_routes()` with `Config::enabled()`; updated `compat.css` tokens for dark-theme safety and added `restUrl()` to `motored-ui.js`.
- **Tests & i18n:** Added regression tests in `StorefrontTabsTest`, `MatchEngineTest`, `JsonImporterTest`, `SharedAdminUiTest`, and updated `FitmentRowTest`. Updated `.pot`, `es_AR.po`, and compiled `motored-core-es_AR.mo` (1,032 entries, 0 missing `es_AR` strings, binary round-trip verified).
- **Checks run:** `node --check` passed on all 4 modified JS files; `node tests/js/compat-parity.test.js` passed **17/17**; static `SharedAdminUiTest` check passed. **Pending:** `composer check` (`phpcs`, `phpstan`, `phpunit`) could not be executed here because `php`/`composer` were unavailable in PATH/sandbox; run `composer check` and verify the visual changes in WordPress Studio.

### 2026-11-24 — Mi Garage 404 endpoint fix

- **Root causes:** `GarageEndpoint` only called `add_rewrite_endpoint( 'mi-garage', ... )` at `init@10` without registering `mi-garage` in `woocommerce_get_query_vars` or `query_vars`; `MiGarageModule` skipped CLI/cron/REST/AJAX contexts so any rewrite flush outside frontend/admin erased `mi-garage` from `wp_options.rewrite_rules`; `maybe_flush_rewrite_rules()` only checked `motored_compat_rewrite_ver === '1'` and never self-healed missing rules; `Plugin::activate()` did not reset `motored_compat_rewrite_ver`.
- **Fixed:**
  - `src/Modules/MiGarage/GarageEndpoint.php`: added `register_rewrite_hooks()` (`init@0` `add_endpoint`, `query_vars@0` `add_query_vars`, `woocommerce_get_query_vars` `add_wc_query_vars`), hooked `woocommerce_endpoint_mi-garage_title`, bumped `REWRITE_VERSION` to `'2'`, added `is_missing_from_rewrite_rules()` self-heal (with 5-minute `motored_garage_rewrite_heal` lock transient, skipping AJAX and Plain permalinks).
  - `src/Modules/MiGarage/MiGarageModule.php`: loads in all contexts and registers the zero-cost rewrite/query-var hooks even in CLI/cron/REST/AJAX so flushes never wipe `mi-garage` (cron/CLI return immediately afterwards with 0 queries/assets).
  - `src/Plugin.php`: `activate()` deletes `GarageEndpoint::REWRITE_OPT` so plugin reactivation always flushes on the next `admin_init`.
  - Added unit tests in `tests/Unit/Modules/MiGarage/GarageEndpointTest.php` and updated `docs/VERIFY.md` #100 and module READMEs.

### 2026-11-24 — Compatibility, Mi Garage, CatalogFilters, BikePages & Seo implementation (study remediation)

- **Phase 0 (critical fixes, perf, copy, scorecard):**
  - Fixed S0-2 (`Storefront::robots_noindex()` gated with `is_catalog_request()`), S1-4 (`GarageEndpoint::robots_noindex()` on `mi-garage`), P1-2 & P1-3 (`Storefront::maybe_enqueue_catalog_assets()` loads `compat.css` in `<head>` and gates JS/CSS to catalog views, indexed products, `mi-garage`, or logout cookie), P1-1 & B7 (`FacetEngine::snapshot( bool $search )` cached/memoized with isolated `SnapshotInvalidator` search tracking; deterministic `size_combinations()` sort), Decision 5 (`LayeredNavHooks` + `replace_native_layered_nav`), P2-3 (`MatchEngine::bike_profile_many()` + `CatalogRepository` batch helpers in `<= 3` queries), B1 & §5 copy (`TireSpecs::position_label()` single source of truth, `RestController::bike_counts()`, disabled zero-count tabs with counts, no dead-end pair links on product banners, notify triggers), and B4 (`ReadinessReport` scorecard in `Productos > Compatibilidad > Readiness`).
- **Phase 1 (`Modules\Seo`):** Added lightweight core SEO module (`Config`, `SeoContext`, `HeadRenderer`, `SitemapFilters`, `SeoMigration` `2026112405`, `Redirects` 404-only, `SeoAdmin`, `SeoModule`).
- **Phases 2–5 (`Modules\BikePages` + Guest Garage):**
  - Emitted `motored_compat_catalog_changed` across all 12 write methods of `CatalogRepository` (with pre-delete/pre-update context), `motored_compat_product_index_changed` in `ProductIndexRepository`, and `motored_compat_import_chunk_done` in `ImportRunner`.
  - Added `PostType` (`motored_bike`, `motored_bike_brand`), `Signature` (per-model OEM size signature grouping & year merging), `BikePageSync` (batched Action Scheduler sync preserving manual edits, 301 redirects via `Seo\Redirects`, `_motored_indexable`), `HubLinks` (single-query cached URL map powering clickable per-motorcycle links in `CompatListRenderer` + `compat-tab.js` and brand/archive hubs), `BikeRenderer` (`[motored_moto]` conversion anatomy, "Complete the set" pair block, FAQPage/ItemList/BreadcrumbList/Motorcycle JSON-LD, zero `<h1>`, zero `Product` schema), `DemandMigration` (`2026112406`), `BikeDemandHooks`, `DemandStore`, `DemandRestController` (`POST /compat/notify`), `DemandPrivacy`, `BikePagesAdmin`, `SizePages` (Stage 6 `/medidas/` opt-in), and `[motored_mi_garage]` guest garage management (`GarageEndpoint` + `compat-garage-page.js`).
- **Docs, Skills & i18n:** Added `Modules\Seo` and `Modules\BikePages` READMEs and skills, updated `docs/VERIFY.md` (#123–#129), `docs/ARCHITECTURE.md`, and synced `.pot`/`.po`/`.mo` (`1,191` entries, `1,167` scanned `motored-core` strings, 0 missing/untranslated, binary `.mo` round-trip verified).
- **Review & Verification (PHP 8.4.27 via Studio bundled binary with `mbstring` + `sodium`, Composer not on PATH):**
  - Fixed static-analysis and coding-standards issues surfaced by `composer check` tooling: void Action Scheduler wrappers (`BikePageSync::sync_model_action()`, `BikePagesModule`), `term_exists()` return handling (`BikePageSync::ensure_brand_term()`), `DAY_IN_SECONDS` constant guard (`DemandStore::schedule_purge()`), PHPDoc type/alignment fixes (`SeoContext`, `BikeRenderer`, `Signature`), bounded brand directory query (`posts_per_page => 100`, `no_found_rows => true` in `HubLinks`), Yoda condition (`PostType`), removed forbidden `background`/`font-size` properties from `.motored-box__preview`/`.motored-box__panel-title` in `assets/admin/motored-admin.css`, and test isolation fixes (`BikePagesModuleTest`, `GarageEndpointTest`).
  - Audited `Modules\Seo`, `Modules\BikePages`, and `src/Integration/` for `style=`, theme names/hooks (`get_header`, `get_footer`), `admin-ajax`, and PII masking: clean.
  - `phpcs`: **214/214 files passed** (0 errors, 0 warnings).
  - `phpstan analyse --memory-limit=1G` (level 6): **208/208 files passed** (0 errors).
  - `phpunit`: **707 tests, 3,899 assertions, 0 errors, 0 failures, 2 skipped**.
  - `node --check` (`compat-garage.js`, `compat-garage-page.js`, `compat-tab.js`, `compat-selector.js`) passed; `node --test tests/js/compat-parity.test.js` passed **17/17**.
  - Pending live staging checks in WordPress Studio per `docs/STAGING-CHECKLIST.md` and `docs/VERIFY.md` (#123–#129).

### 2026-11-24 — BikePages/Compatibility visual review: Phase 1 fixes

Found by visual testing + code review of the study implementation (see review in chat / `STUDY-COMPAT-GARAGE-FILTERS.md`).
- **`(%d)` shown literally** on the product banner: `compat-garage.js` `fmt()` replaced only `%s`. Now `%[sd]`; covered by
  `tests/js/compat-parity.test.js` (`fmt` exposed on `motoredGarageApi`).
- **"Delanteras (1)" with no front tire:** `MatchEngine::matching_product_counts()` added kits to front AND rear, while the
  `?pos=` filter excludes kits. Extracted pure `count_by_position()` (kits count only as kits), cache key `mcnt2_`;
  regression test in `MatchEngineTest`. Also removes the dead-end "Completá el juego: delanteras" link.
- **Banner/garage/tab links went to `?moto=` instead of the bike page:** `HubLinks` filter was frontend-only, but those
  payloads come from REST. Now `register_url_filter()` in REST; test in `BikePagesModuleTest`.
- **Masculine tire labels** ("Trasero", "Delantero 120/70ZR17"): `TireSpecs::position_label()` uses
  `_x( …, 'tire position' )` → Delantera / Trasera / Delantera / Trasera. Admin/attribute "Front"/"Rear" unchanged.
- **English H1 "Tires for …":** sync builds titles in the site locale; `SYNC_VERSION = 2` queues one rebuild on the next
  plugin admin screen (edited titles preserved by `_motored_synced_title`).
- **"Written by in" on bike pages (block themes):** plugin `single-motored_bike` block template (VERIFY #130).
- **Unstyled chip/buttons:** `.motored-bike-page`/`-hub`/`.motored-notify-form` now share the token block (`--motored-ok`,
  `--motored-focus`…); bar tabs and bike-page jump links are theme-independent chips (`.is-active`, `.is-disabled`);
  primary CTAs add core `wp-element-button`. Asset versions bumped (`-compat2`, `-garage4`).
- i18n: 4 entries added to `.pot`/`.po`; `.mo` recompiled with the Python writer, previous catalog unchanged (diffed).
- Checks (PHP 8.4.27 Studio): phpcs OK, phpstan L6 0 errors, phpunit 709 tests OK (2 skipped), node parity + fmt OK.
- Next (Phase 2): slug without year (sticky, 301), shorter `<title>`, single "indexable" rule (in stock), 410, SEO-plugin guard.

### 2026-11-24 — BikePages/Seo: Phase 2 (URLs, title, indexability, 410, SEO-plugin coexistence)

- **Slug without the year:** `/cubiertas-para/benelli-trk-502/` instead of `…-2017/`. The page covers a year range
  ("2017+"), riders search "<marca> <modelo>", and `year_from` in the URL changed whenever an older year was added.
  Year stays in H1/`<title>`. `Signature::assign_post_slugs()`: one page per model owns the clean slug (sticky —
  never handed to a newer generation); other signatures use `-{year_from}[-variant]` (year_to never in the URL).
  `SYNC_VERSION = 3` rebuilds once; every rename leaves a 301 through the existing `Seo\Redirects` path.
- **`<title>`:** `BikeRenderer::seo_title()` → "Cubiertas Benelli TRK 502 (2017+): medidas y precios | Sitio", dropping
  the site name, then the topic, to stay <= 60 chars. Obsolete "Tires for … · Sizes and prices" string removed.
- **Indexability = one rule:** new `BikePages\Availability` (published + visible + in stock/backorder) used by the
  sync flag, the sitemap flag and the hero "N cubiertas en stock". Before, the flag counted out-of-stock tires.
  **Bug fixed:** the flag was only recomputed when the product INDEX row changed; stock flips and product
  publish/unpublish never triggered it. Now `woocommerce_product_set_stock_status` + `transition_post_status`
  (indexed tires only, all contexts, queue-only) schedule the debounced sweep (VERIFY #133).
- **410 Gone:** `BikePages\GoneHandler` (template_redirect@20, 404-only, 1 query) for trashed bike pages without a
  301 target (VERIFY #132).
- **SEO-plugin coexistence:** `HeadRenderer::external_seo_plugin()` (lazy constant check + filter
  `motored_seo_external_plugin`): title/description/canonical/OG and `WebPage`/`BreadcrumbList` are left to
  Yoast/Rank Math/AIOSEO/SEOPress/TSF; we keep robots + `ItemList`/`FAQPage` (VERIFY #131).
- Tests: slug assignment (fresh/migration/sticky), title widths, 410 path parser, external-plugin head output.

### 2026-11-24 — BikePages/Compatibility: Phase 3 (performance)

Measured on the local site (no object cache, TT5) with a temporary query-count mu-plugin (removed afterwards).
| Page | Before | After | Baseline (plain page) |
|---|---|---|---|
| `/cubiertas-para/` hub | 263 queries, 171 KB | 93 queries, 106 KB | 88 |
| `/cubiertas-para/marca/benelli/` | 141 | 94 | 88 |
| `/cubiertas-para/benelli-trk-502/` | 114 | 111 | 88 |
| `/shop/?moto=…` | 109 | 108 | — |
- **Hub bug:** the theme archive loop printed every bike post's content, so `[motored_moto]` rendered 10 FULL bike pages
  (10 product grids) on `/cubiertas-para/`, and the brands directory never showed (TT5 has no archive-description
  block; `core/term-description` skips our filter). Fix: outside its singular page the shortcode prints a 0-query
  card (`_motored_oem_sizes` meta, sync v4); block themes get plugin hub templates (`archive-motored_bike`,
  `taxonomy-motored_bike_brand`) with H1 + `[motored_bike_hub]` (brands + every bike page, 2 queries).
- **One partition per bike:** `MatchEngine::matching_ids_by_position()` replaces 4–5 candidate queries (ids per
  position + counts) with one; counts and grids now come from the same lists, and a dual tire is listed only on the
  axles it actually fits. Bar fallback counting removed.
- **Mi Garage strings:** 11 page-only strings moved to `GarageAssets::page_i18n()` (inline only with
  `compat-garage-page.js`); unused `frontPlural`/`rearPlural` dropped.
- **Meta description:** `BikeRenderer::seo_description()` keeps it <= 160 chars (Benelli was 166).
- **Data found while testing (not code):** BMW S1000RR (2010–2011 and 2012–2014) have no OEM fitments; Bajaj Dominar
  D400 lists `150/90-15` as a second OEM front and `100/80-17` as a second OEM rear. Fix in Compatibility > Motos.

### 2026-11-24 — Review (motored-review): Compatibility, Mi Garage, CatalogFilters, BikePages, Seo after Phases 1–3

Scope: the study implementation + Phases 1–3. Tools: phpcs OK, phpstan L6 0 errors, phpunit 714 tests OK (2 skipped),
node parity + fmt OK, i18n script: 1,159 code strings, 0 missing in `.pot`/`.po`, 0 untranslated.
Measured on the local site (TT5, no object cache) with a temporary localhost-only mu-plugin (plugin on vs off via
`option_active_plugins` filter, query count + SAVEQUERIES trace); the mu-plugin was removed afterwards.

Findings — fixed:
- **N+1 on every product page:** `HubLinks::version_slug_url_map()` called `get_permalink()` per bike page = 46 queries
  without Redis. Now selects `p.*` and primes `update_post_cache()` in the same query (cache key `bike_page_urls_v2`).
  Product page 178 -> 134 queries (plugin off: 118).
- **Rule 1 (0 queries on pages without Motored features):** option reads moved behind cheap context checks:
  `Compatibility\Storefront::maybe_enqueue_catalog_assets()` (context first), `Seo\Redirects::maybe_redirect()`
  (`is_404()` first), `Seo\HeadRenderer` title/canonical/robots/head (no context and no search/paged -> return before
  the option), CatalogFilters native layered nav (frontend: `widget_display_callback` only when such a widget renders;
  admin keeps `widgets_init` unregister). Home/page/checkout: +4 -> +1 query.
- **Copy:** kit products said "Esta cubierta sirve…" -> new `compatWithKit` "Este kit sirve para tu %s".
  Factory sizes in the product banner / Mi Garage now "Delantera 120/70ZR17" (no colon), same as bar and bike page.

Verified OK: one `<h1>`, one canonical, JSON-LD `BreadcrumbList/WebPage/ItemList/FAQPage` (no `Product`) on bike pages;
`noindex,follow` on `?moto=`, `?pos=`, search, non-indexable bike pages, Mi Garage; sitemap lists only the 6 indexable
bike pages; banner/tab links point to bike pages (rear, kit); Mi Garage page strings load only there; notify REST
rejects invalid contact / missing consent (422, es_AR); admin handlers check `manage_woocommerce` + nonce; CSV export
formula-safe; demand logs masked; no theme names/selectors, no inline `style=`; new options autoload=false.

Pending / decisions:
- **+1 query on every page** (`motored_bike_pages`): the CPT/taxonomy rewrite slugs are configurable, so
  `register_post_type()` needs the option on every request. Options: make that one option autoload=yes (small, ~1 KB),
  or fix the slugs (no setting). Owner decision; rule 4 says autoload=false.
- Cart page +2 queries: Compatibility primes fits for the cross-sells Product Collection block (feature-adjacent).
- Product page still +16 over plugin-off (index lookups, compatible-motorcycles list, attribute row, payment plans,
  review photos) — feature page, within expectations; not profiled further.
- Not run here: Redis on/off cold+warm, Classic vs Blocks checkout, HPOS, another block theme and a classic theme
  (STAGING-CHECKLIST + VERIFY #124–#134), notify insert + privacy export/erase (avoided writing PII on the local DB).
- Catalog data: BMW S1000RR (2010–2011, 2012–2014) without OEM fitments; Bajaj Dominar D400 with suspicious extra
  OEM sizes (150/90-15 front, 100/80-17 rear).

### 2026-11-24 — Decision: `motored_bike_pages` is autoloaded (rule 4 exception)

- Owner decision after the review: the BikePages option is read on every request by `register_post_type()`
  (configurable `/cubiertas-para/` and brand slugs), which cost +1 query on every page. It is now autoloaded.
- Implemented as an explicit allow-list, not a per-call flag: `Support\Options::AUTOLOAD_MODULES = array( 'bike_pages' )`;
  `Options::update()`/`ensure()` and the WooCommerce settings fields (`BikePagesAdmin`, `'autoload' =>
  Options::autoload(...)`) use it; `Options::sync_autoload()` flips existing installs on `admin_init` using the in-memory
  alloptions (no query when already right). AGENTS.md rule 4 and the review skill name the exception.
- Found while verifying: on this install the option had never been saved (defaults only), and a MISSING option is
  also 1 query per request (`notoptions` is not persistent without an object cache). `sync_autoload()` therefore also
  creates it EMPTY + autoloaded (defaults stay in code, so later default changes still apply).
- Result (local, plugin on vs off): home 86/86, page 84/84, checkout 60/60 — **0 added queries** (was +4 before the
  review, +1 after it). Cart +1 (cross-sells Product Collection, feature-adjacent).
- Test: `OptionsTest::test_only_bike_pages_is_autoloaded_and_sync_flips_it_once`.

### 2026-11-24 — Stock alerts and integrated storefront remediation

- Product decision: one Avisame CTA. Logged-in customers use saved WC_Customer billing phone + account email without a channel selector. Guests use an accessible native dialog with one contact, explicit consent and optional native WooCommerce registration/login. Existing accounts are never linked without authentication. My Account registration is enabled on the local site; there is no custom auto-registration API or automatic login.
- WooCommerce core provides customer CRUD, registration, stock hooks, email transport/templates and Action Scheduler, but the installed core does not provide this customer-facing motorcycle/axle compatibility waitlist. No new plugin was installed.
- `OrderNotifications\\BikeDemandNotifier` consumes BikePages events; WAHA remains transport-only. Migration `2026112407` extends demand state without storing contacts/text in AS arguments. Claims are atomic, send-time availability is checked, WAHA has first priority, and email is a terminal fallback (or the only supplied contact). OFF/test modes must never be bypassed through real email. Signed cancellation works without login. Email acceptance is not a read/delivery receipt; process-crash recovery of ambiguous `sending` rows remains an operator decision.
- Captured contacts remain the consented snapshot; changing an account later does not silently rewrite existing subscriptions. Guest optional signup uses the native form and is not an inline quick-account conversion experiment.
- Commercial BikePages counts/grids/recommendations/summaries now share published + visible + purchasable + stock availability. Summaries no longer stop at 24; longer grids link to the native paginated filtered shop. Missing technical data is explicitly qualified. Signatures include approved alternatives (OEM-only hashes preserved); sync version 5 queues reconciliation.
- Scoped CSS fixes classic WC card grids in block themes and contains the technical table in a keyboard-scrollable mobile region. CatalogFilters preloads styles in head for explicit shortcode pages/configured shop widgets, but remains disabled on the local site; the no-Redis full-snapshot scaling strategy was not changed without representative data.
- Public guest garage: local page `/mi-garage/` (ID 118, validated core paragraph + shortcode); non-autoloaded `motored_mi_garage_page_id` selects its guest link. Utility page is noindex and omitted from the core sitemap. Account garage endpoint is unchanged.
- Landing sitemap requires a positive stored indexability flag and respects explicit noindex. A manual index cannot override live availability noindex. Stored sitemap metadata still reconciles asynchronously and external HTML cache purge remains provider/plugin-specific.
- Verification: 726 PHPUnit tests / 3986 assertions, one skipped; PHPStan clean; 17 JS parity cases + formatter cases; local REST/queue/mail integration passed with HTTP blocked and mail intercepted. Browser checks at 1040/390px covered modal focus/Escape, guest submit (mock response), account direct request (simulated UI configuration), public guest garage and no JS errors. Server-side account ownership was tested with a temporary native customer; fixtures were deleted.
- Operational block: local WAHA is OFF with no endpoint configured. No real WhatsApp or email was sent; enabling production delivery requires endpoint/session/key setup, a controlled-recipient test and healthy cron/AS. Redis cold/down, thousands of products, external cache purge and additional themes remain staging checks.
- Existing unrelated working-tree edits were preserved; no bulk reset or commit was performed.

### 2026-11-25 — Report remediation: remaining gaps closed

- Verified against the technical report: Avisame (single CTA, account contacts, guest dialog, WAHA-first `BikeDemandNotifier`, email fallback, signed cancel), spec qualification, shared commercial availability, untruncated summaries, OEM+alternatives signature, mobile table, block-theme grids, "Entendé los tipos de compatibilidad" link, sitemap/robots policy, public guest garage, atomic rate limit and specific 503 storage errors were already in place (entry of 2026-11-24).
- **Paged archives (report §4.5):** `motored_seo[noindex_paged]` default is now `no`; `HeadRenderer::clean_current_url()` keeps `/page/N/` (or `?paged=N` without pretty permalinks) instead of canonicalizing page N to page 1. Sites that saved the option keep their stored value. Opt-in noindex still covered by `SeoModuleTest`.
- **Mi Garage orphan bikes (report §6):** `GarageRestController::hydrate_garage_profiles()` returns `unavailable` labels; `compat-garage.js` emits `motored:garage-unavailable` and the garage page shows an es_AR notice. Not persisted (a version may be republished).
- **Analytics dependency (report §6):** `GarageAssets::enqueue()` loads `motored-ui` as a dependency only when `analytics_events` is on (0 extra assets otherwise).
- i18n: 2 strings added/changed; two duplicate msgids appended to the `.po` by the previous stage were removed (first translation kept, matches the shipped `.mo`); `.mo` recompiled with the Python writer and round-trip checked.
- Still open (unchanged): FacetEngine full snapshot without Redis needs a representative catalog to measure; CatalogFilters disabled locally; real WAHA/email delivery needs endpoint/session configuration and a controlled-recipient test; catalog data (images, OEM data, specific content) is editorial work.

### 2026-11-25 — Review (motored-review): Avisame, availability, Seo, Mi Garage after the report remediation

Scope: BikePages demand capture/cancel, `OrderNotifications\BikeDemandNotifier`, `Waha\Sender` contract, `Availability`, `BikeRenderer` data path, `Seo\SitemapFilters`, garage JS. Tools (Studio PHP 8.3.36; `composer` not on PATH, binaries run directly): phpcs clean, PHPStan L6 0 errors, PHPUnit 729 tests OK (1 pre-existing skip), node parity 17 cases OK. Local site probes: guest POST without nonce reaches validation, invalid phone -> 422 es_AR, GET on the old unsubscribe route -> 404, cancel page renders in es_AR.

Findings — fixed:
- **Undeliverable phones accepted** (`DemandStore::parse_contacts()`): any 7+ digits were stored and only failed later in WAHA (customer told "saved", never notified when no e-mail). Now `Waha\Phone::normalize()` at capture; "011 15…" and "+54 9 11…" dedupe to one E.164.
- **Accounts without a phone silently got e-mail only** (`DemandRestController`): the button now opens the dialog asking for WhatsApp (empty = e-mail); the typed number is used for this alert only (account is not modified).
- **Generic success/error copy**: success now states the real channel; errors are specific (consent, contact, unknown bike, storage).
- **Guest nonce vs page cache**: guests no longer need `X-Motored-Nonce` (a cached nonce > 24 h returned 403 "session expired"). Accounts keep `wp_rest` + the custom nonce. Guest abuse control = honeypot + atomic rate limit.
- **Cancel link deleted on GET and answered raw JSON**: mail scanners/link previews would cancel alerts. New `DemandCancelHandler` (frontend, isset-only on other requests): GET = confirmation, POST = delete; REST route is POST-only.
- **N+1 in availability** (`Availability::ids()/count()`): `wc_get_product()` per product without Redis (~3 queries each). Now `_prime_post_caches()` (verified in wordpress-stubs) in one batch / chunks of 20.
- **Repeated availability checks in the sweep** (`BikeDemandNotifier::scan()`): evaluated per row; now once per bike+axle per batch.

Reviewed OK: atomic CAS state machine (`transition()`), no contacts in AS args, WAHA OFF/test/auth/not_configured never fall back to e-mail, send-time availability recheck, terminal-only email fallback with 3 bounded attempts, stock flips trigger a scan via `motored_compat_product_index_changed`, sitemap requires flag=1 and respects the (constrained) robots override, masked logs.

Pending / suggestions (not changed):
- Rows stuck in `sending` after a worker crash need an operator action (no automatic recovery: re-sending could duplicate a WhatsApp).
- An `all`-position alert fires when ANY axle has stock; the message says "delantera y trasera". Consider per-axle wording.
- E-mail uses `wc_mail()` + WC header/footer; a registered `WC_Email` subclass would give the owner WooCommerce > Settings > Emails control (enable, subject, heading, preview) and inlined styles — the more native option.
- No confirmation message at subscription time (a WhatsApp "te vamos a avisar" would validate the number on the spot; costs a message and WAHA rate).
- "View all" link goes to the shop `?moto=&pos=`: the shop may list out-of-stock items the bike page excluded (counts can differ). FacetEngine snapshot without Redis still unmeasured at scale.
- Not run: real WAHA delivery, real e-mail, Redis cold/down, other themes, browser check of the new account dialog (site JS verified with `node --check` only).

### 2026-11-25 — Avisame e-mail moved to a native WC_Email

- Owner decision (follow-up of the review): the stock-alert e-mail is now `OrderNotifications\Emails\StockAlertEmail extends WC_Email`, registered via `woocommerce_email_classes` and fetched from `WC()->mailer()->get_emails()` so the owner's saved settings apply. Replaces the hand-built `wc_mail()` + header/footer body.
- Owner controls: enable/disable, subject (`{site_title}`, `{bike}`), heading, additional content, HTML/plain; theme-overridable templates. WhatsApp-first order and all safety switches unchanged.
- Disabled e-mail: e-mail-only alerts are held as `paused/email_disabled` (re-enabled -> next sweep sends); WhatsApp terminal failure no longer queues a disabled e-mail (row `failed`).
- Verified: PHPUnit (3 new notifier tests), phpcs, PHPStan; on the local site (WordPress bootstrapped in admin context, nothing sent) the e-mail is listed and enabled, subject/plain/HTML render in es_AR with the store's WooCommerce e-mail styles. Not verified: a real delivery.

### 2026-11-25 — Mi Garage storefront drawer

- The desktop and mobile header now open one native dialog. The original page remains a direct entry point, including checkout. The panel prioritizes the active motorcycle and reuses the cards, compatible tire links, and selector of the full page.
- Independent review caught the late mobile-sidebar render and the competing focus trap. The drawer mounts before footer assets print (`GarageEndpoint.php:231`), and the theme closes its menu overlay before opening the drawer (block "Release the mobile menu's focus trap" in the theme's `assets/js/flatsome.js`). An existing desktop-only header configuration now gets a mobile shortcut.
- The list responds to matching browser storage events (`compat-garage.js:793`). The drawer fetches current account data on open (`compat-garage-page.js:219`). Reviewed existing REST permissions and es_AR translations used by the drawer.
- Studio Chromium checks passed at 320, 390 and 1440 px for opening, lazy picker loading, closing and focus restoration. Verified the complete guest selector and save, tire link, updates between open tabs, shared list rendering, delayed removal and undo, authenticated reads, and the direct header link with JavaScript disabled. Live checkout, cold Redis and other themes remain staging checks.
- PHPUnit reported 732 tests and one skip. The changed plugin PHP files passed PHPCS and the theme files passed PHP lint. Global checks found existing CRLF line endings and unrelated findings in the in-progress `CatalogFilters/RestController.php` changes.

### 2026-11-25 — Catalog and selector control spacing

- Scoped control margins to the catalog accordion, filter footer and search (assets/css/catalog-filters.css:342), and to the shared compatibility selector actions (assets/css/compat.css:181). The existing wrapper gaps and padding supply spacing. Updated both stylesheet versions.
- Independent review found no cascade or scope regressions. Studio Chromium showed zero bottom margin on all eight shop accordion buttons and the apply button, working accordion toggles, and zero margin on the selector actions in Mi Garage. A button outside the components retained its theme margin.
- Follow-up: scoped the left-margin reset to direct facet list items (assets/css/catalog-filters.css:368), preserving the grid gap. Independent review verified selector specificity. In Studio Chromium, all nine shop facet items measured 0 px inside a Flatsome content wrapper and an ordinary list item kept its 20.8 px margin. Bumped only the catalog stylesheet version.
- Follow-up: kept the localized result count together in the catalog header (assets/css/catalog-filters.css:300). Studio Chromium confirmed singular and plural counters fit on one line in a 235 px filter. Independent review checked the scope and stylesheet version. Targeted PHPCS passed and PHPUnit reported one skip. The existing PHPStan findings in the catalog REST controller remain.
- Accordion follow-up: removed the saved expansion map. Native details open on initial render only for active facets (src/Modules/CatalogFilters/FilterRenderer.php:154). Independent review identified the need to preserve access without JavaScript. Studio Chromium verified application and removal with and without JavaScript. Targeted PHPCS and PHPUnit passed with one skip.

### 2026-11-25 — Shared motorcycle position and Spanish facet labels

- The compatibility bar and sidebar share the motorcycle position, including kit selection, while retaining native taxonomy positions without a motorcycle. Legacy single-position URLs normalize at template redirect (src/Modules/Compatibility/Storefront.php:1015). Explicit compatibility position takes priority on conflicting URLs. Legacy multi-position and combined-axle URLs retain their taxonomy behavior until a position is selected in the bar.
- Independent review verified the bike position active state, AJAX response URL handling, and scoped sidebar counts. Bar totals retain their motorcycle-wide meaning. With the local Benelli fixture, Chromium verified switching from rear to kit, returning to all, handling both legacy URL forms, mobile Apply, and no-JavaScript links.
- Position options and active chips now use the existing es_AR tire-position translations for known taxonomy slugs. Studio Chromium confirmed the same labels with and without a motorcycle and the localized active chip on the unchanged native `filter_posicion=trasero` URL. Targeted PHPCS and PHPUnit passed with one skip. PHPStan still reports the two prior findings in CatalogFilters/RestController.php.
- Composer was unavailable. Ran its checks directly with Studio PHP. The changed PHP files passed PHPCS and PHPUnit reported 732 tests with one skip. Global PHPCS and PHPStan still reported pre-existing findings outside these edits, including CRLF and issues in CatalogFilters/RestController.php.

### 2026-11-27 — Engine/skin contract between motored-core and the store theme

- New `docs/THEME-CONTRACT.md` (contract 1.0) and `Motored\Core\Api` (`CONTRACT`, `supports()`, `garage_url()`), autoloaded only when the theme calls it. AGENTS.md rule 9, ARCHITECTURE.md, `motored-review`, the CatalogFilters and MiGarage READMEs/skills and the theme AGENTS.md now state the split.
- `compat.css`, `catalog-filters.css`, `install-gallery.css`: every brand value became a public input token (`--motored-*-color` / `--motored-*-size`) with neutral fallbacks; `install-gallery.css` no longer reads the theme's `--mt-*`; the 13 `!important` of the garage card/badge were replaced by specificity; the garage CTA keeps WooCommerce `.button.alt` colors (the theme paints it red). The smart-search panel structure (`.motored-suggest__*`, `.motored-trending__*`), which existed only in the theme, moved to `catalog-filters.css`. Versions: compat10, filters7, garage11.
- The accent setting now prints `:where(:root){--motored-accent-color}` (zero specificity) so a theme value wins regardless of load order.
- `catalog-filters.js` no longer calls `Flatsome.attach` or clicks Magnific's close button; it adds `detail.root` to `motored:filters-updated` and the theme does both. `compat-garage.js` exposes the read-only `window.Motored.garage` (`version`, `active()`, `bikes()`).
- Theme: tokens on `:root` of the Motored block in `flatsome.css`; the per-component radius reset and every `!important` on `.motored-*` selectors removed (153 → 26 in the block, the rest on Flatsome's own elements); header search rules are contextual only; `flatsome.js` reads `window.Motored.garage` (no localStorage/private globals) and handles `motored:filters-updated`; `flatsome_motored_garage_url()` uses `Api::garage_url()` instead of `get_option()`.
- Guard: `tests/Unit/Support/ThemeContractTest.php` (6 tests: no `!important`, no theme tokens/selectors, literals only as token fallbacks, no theme calls in JS, no theme names in PHP, documented contract version).
- Checks (Studio PHP 8.4, composer unavailable): PHPUnit 747 tests; the 4 errors + 2 failures + 1 risky are identical on a clean HEAD worktree (pre-existing: GalleryAdmin, GalleryDisplay, Seo ×2, AdminAssets CSS rule, SnapshotInvalidator). PHPCS clean on the changed files; PHPStan 24 pre-existing findings, none in changed files. `compat-parity.test.js` passes. Studio Chromium on home and a product page: tokens resolve to the previous look (square, black accent, #f5f5f5 bands, white drawer, no shadows); header search geometry unchanged at the same viewport; `Motored.garage` present; garage link = `/mi-garage/`.
- Not verified: the red garage-card CTA with a saved motorcycle (pane closed before that check; selector 0,3,0 vs Flatsome `.button.alt`), AJAX filter swap + off-canvas close on mobile, checkout header (shows the empty garage state by design: the garage script does not load there). Gallery thumbnail borders are a little darker (`--mt-line-strong` instead of `#e2e2e2`).
- Paired-package awareness: the theme has its side of the contract (`themes/flatsome/docs/MOTORED-CONTRACT.md`, "Implements contract version: **1**"); `ThemeContractTest::test_paired_theme_implements_the_same_contract_major` fails when the theme major and `Api::CONTRACT` disagree (skipped when the theme is not next to the plugin). Both `AGENTS.md` have a "Paired package" section, both `CLAUDE.md` import their own rules plus both contract files, the overview/add-module/theme-edit skills point across, and the site root `AGENTS.md` (Studio, not versioned) has a project map.
- Pending (planned in the contract): theme-overridable storefront templates (`locate_template( 'motored/…' )`).

### 2026-11-27 — Post-contract storefront & asset audit (button alignment + paired-package fixes)

- Fixed button alignment/reset bugs under Flatsome's base `.button`/`button` rules (`min-height: 2.5em; padding: 0 1.2em; line-height: 2.4em; margin-right: 1em; text-transform: uppercase`):
  - `assets/css/compat.css`: `.motored-compat-badge .motored-compat-badge__btn` now uses `display: inline-flex; align-items: center; justify-content: center; padding-block: 0.5em` so `line-height: 1.2` vertically centers "Elegí tu moto" / incompatible CTA text cleanly on single and multi-line labels.
  - `assets/css/compat.css`: reset `min-height: 0; text-transform: none; letter-spacing: 0` on `.motored-compat-badge__link, button.motored-compat-badge__link` ("Deshacer", "Intentar de nuevo", fallback trigger) and `.motored-compat-banner__chip` (plus `display: inline-flex; align-items: center; margin: 0`); fixed `.motored-notify-dialog__close` right margin (`margin: 0 0 0.5rem auto`); removed duplicate `.motored-garage-card__actions` rule. Bumped `compat10` → `compat11`.
  - `assets/css/catalog-filters.css`: reset `min-height: 0; line-height: 1.25; text-transform: none; letter-spacing: 0` + `inline-flex` on `.motored-search .motored-search__tab`; raised `.motored-search__btn` specificity to `.motored-search .motored-search__btn`. Bumped `filters7` → `filters8`.
- Fixed undefined `MOTORED_CORE_DIR` → `MOTORED_CORE_PATH` in `src/Admin/AdminAssets.php`, `src/Modules/InstallGallery/GalleryAdmin.php`, `src/Modules/InstallGallery/GalleryDisplay.php`, and `src/Modules/Seo/SeoAdmin.php` (assets previously always fell back to `0.1.0` instead of `filemtime()`).
- Cleaned empty `<ul class="motored-garage-guest__perks"></ul>` in `src/Modules/MiGarage/GarageEndpoint.php`.
- Moved `PaymentPlans\PlanDialog` off inline `style=` onto contract BEM classes (`.motored-plans-dialog`, `__title`, `__table`, `__actions`, `__close` in `assets/css/compat.css`, enqueued by `PlanDialog::request()`); added `.motored-plans` / `.motored-plans-dialog` to `docs/THEME-CONTRACT.md`, bumped `Api::CONTRACT` to `1.1` (major `1` unchanged for the theme), and updated `StorefrontTest`.
- Replaced Spanish PHP source strings with English msgids in `GarageEndpoint.php`, `CatalogFilters/StorefrontAssets.php`, and `SeoAdmin.php` (plus English fallbacks in `assets/js/catalog-search.js`); updated `languages/motored-core.pot`, `languages/motored-core-es_AR.po`, and recompiled `languages/motored-core-es_AR.mo` (1,341 entries, binary round-trip verified).
- Paired theme fix (`themes/flatsome/assets/css/flatsome.css`): restored `padding: 16px` on mobile (`<= 849px`) `.motored-search__suggest--mega` (was overridden to `0` by the `(0,3,0)` base rule) and included `#search-lightbox` in the mobile full-width rule.
- Checks: `node --check assets/js/catalog-search.js` clean; `node tests/js/compat-parity.test.js` (17 parity + fmt cases pass); all `ThemeContractTest` invariants (CSS/JS/PHP/contract version + paired theme major) verified cleanly; `.mo` binary round-trip verified (1,341 entries, 0 lost). PHP / Composer / Studio CLI were not available in this shell PATH, so `composer check` (`phpcs`/`phpstan`/`phpunit`) and browser verification remain to run locally.

### 2026-11-27 — Contract 1.2: `motored:filters-loading`

- `assets/js/catalog-filters.js` dispatches `motored:filters-loading` (`detail.url`) when an AJAX catalog swap starts, so the theme can show its top progress bar during catalog updates (it already gets `motored:filters-updated` at the end). Additive → `Api::CONTRACT` 1.1 → 1.2; `docs/THEME-CONTRACT.md`, the module README/skill and the theme's `docs/MOTORED-CONTRACT.md` updated together.

### 2026-11-27 — Contract 1.3: centered garage dialog (`motored-garage-modal`)

- `GarageEndpoint::modal_layout()` reads `current_theme_supports( 'motored-garage-modal' )`. With it the garage dialog is centered (`.motored-garage-drawer--modal`): title "Add your motorcycle" with an empty `__icon` span for the theme, a lead line, the active motorcycle (`.motored-garage-current`: choose another / remove, name, factory sizes, "View tires"), the other saved motorcycles (`.motored-garage-others`, "Use this motorcycle"), the cascade picker (`.motored-garage-pick`, shown when the garage is empty or after "Choose another", with Cancel) and an inline login hint for guests. Without the support the side drawer is unchanged (theme-agnostic). Structural CSS in `compat.css` (tokens only); `compat-garage-page.js` draws the new state and the backdrop click now checks both axes. New es_AR strings (Agregá tu moto, Encontrá las cubiertas que le van a tu moto, Elegir otra moto, Quitar moto, Tus otras motos, Iniciar sesión); `.mo` recompiled with the Python writer (old entries verified identical). Additive → `Api::CONTRACT` 1.3. The store theme declares the support and styles it like motocard.com.


### 2026-11-27 — Decision: garage "Ver cubiertas" opens the filtered catalog
The Mi Garage CTA (centered dialog and `/mi-garage/` cards) went to the bike landing page (`pf.pageUrl`,
`/cubiertas-para/{slug}/`) since the BikePages phase. It now always opens `shop?moto={slug}`, as before and as
`STUDY-COMPAT-GARAGE-FILTERS.md` S1-2 already said (garage = user-initiated in-store filter). Reasons: the shopper
lands on the full catalog with the motorcycle chip, facets, sort and pagination instead of a fixed editorial grid;
it matches the product-page badge, the search suggestion and the loop CTA (all `?moto=`); and the garage is
per-visitor JS state, so crawlers never followed that link (no SEO loss — landing pages keep their links from the
compatibility tab, hubs and sitemap). `pageUrl` stays in the REST profile; the garage no longer reads it.

### 2026-11-27 — Contract 1.4: catalog quick bar, `?stock=1`, `data-motored-swap`, `Api::active_filter_labels()`

- Catalog redesign (store theme, motocard.com): the theme shows "Tenemos N artículos con estas características:" with the active filter values, an "En stock" box and quick filters left of the sort, and a motocard-style sidebar.
- `FilterState` gains `?stock=1` (in_stock); `QueryFilter` keeps `_stock_status != outofstock` (missing = in stock, same source as the facet snapshot so grid and counts agree; demo data had an out-of-stock product without the `outofstock` visibility term); facet counts use `only_in_stock` when it is on; chip "In stock".
- `FilterRenderer::context()` memoizes the facet computation per request for the sidebar, the new `render_quick()` (`[motored_filtros layout="quick"]`, `.motored-quick*`) and `active_labels()`; chips carry a plain `value`. Sidebar head: count badge + "Clear all" link (the foot keeps only the Apply button).
- `catalog-filters.js`: quick links apply at once by AJAX; after every swap, `[data-motored-swap]` regions are replaced from the new page; the Apply URL keeps `stock=1`; "Clear all" applies by AJAX.
- `Api::active_filter_labels()`; `Api::CONTRACT` 1.3 → 1.4; es_AR: Eliminar todos, Filtros rápidos (.mo recompiled, old entries identical). `composer check` could not run here (no PHP CLI on this machine); ThemeContractTest rules checked by hand (no `!important`, no color literals, contract version documented).

### 2026-11-27 — Contract 1.5: `Api::tire_card()` and the payment block on product cards

- `Compatibility\TireCard::for_product()` (exposed as `Api::tire_card()`): full size from the compatibility index (`Storefront::resolve_full_size_label`, batch-primed in loops; R / ZR / B / imperial rules of `SizeParser::format_full_size`) + load/speed code ("69H", no kg/km/h text) + tube code from the tube attribute ("Sin cámara (TL)" -> TL) + the line attribute as `model`; kits keep "front + rear". The store theme shows it as the card title; the product name is untouched (SEO).
- PaymentPlans: `ProductView` adds `c` (best active cash plan with a discount: total + percent); in loops `Storefront::html_for()` prints `.motored-plans--loop` with the list line, the cash price ("$540.000 10% OFF con transferencia o dinero en cuenta") and the "Ver medios de pago" button for the existing dialog. Structural CSS in `compat.css`. es_AR strings added, .mo recompiled (old entries identical).
- Noticed, not changed: the default plan names "9 cuotas sin interés" / "12 cuotas sin interés" carry +10% / +20%; they are editable data in Motored > Planes de pago.

### 2026-11-27 — Contract 1.6: compact compatibility icon on product cards

- `compat-garage.js` `drawLoopBadge()`: when the loop product (`.product`) has a `[data-motored-fit-slot]`, the badge is drawn there as `.motored-compat-badge--icon` (bike icon + `__tip` tooltip, `aria-label` with the same text: "Compatible con tu X · Trasera" / "No coincide con tu X"); otherwise the text badge stays. Tap toggles `.is-open` (touch has no hover); tap elsewhere or Escape closes. Structural CSS in `compat.css` (tokens only). The store theme puts the slot right of the technical card title and shows its own Mi moto icon coloured by the state.

### 2026-11-27 — Payment plans: installment amount stressed on product cards

- `ProductView::build()` also returns `n` (list plan name) and `a` (amount of each installment) when the list plan has 2+ installments; `Storefront` prints the loop line as "6 cuotas sin interés de <strong class="motored-plans-line__amount">$X</strong>" (new string `%1$s of %2$s`, es_AR "%1$s de %2$s"). The theme styles `.motored-plans-line__amount`.

### 2026-11-28 — Contract 1.7: catalog motorcycle bar for themes

- `Api::active_bike_bar()` returns `Storefront::active_bike_bar_html()` (bar with `?moto=`, CTA mount otherwise). It is printed once per request, so a theme that prints it above the catalog moves it there; other themes keep it above the grid (`woocommerce_before_shop_loop`).
- The bar opens with `.motored-compat-bar__actions`: "Elegir otra moto" (`__change`, `[data-motored-garage-open]`, link to Mi Garage) / "Quitar moto" (`__clear`), then the title and the count. "Clear filter" stays only for the "motorcycle not found" notice.

### 2026-11-28 — Contract 1.8: product page payment block like the cards

- `Storefront::html_for()` builds the stressed installment line (`.motored-plans-line__amount`) and the transfer / account money price (`.motored-plans-cash`) for the product page too; `payment-plans.js` updates the cash price of the chosen variation (hidden when it has no discount) and restores both on reset (`-plans2`). `compat.css` hides `.motored-plans-cash[hidden]` (`-compat18`).

### 2026-11-28 — Contract 1.9: load and speed indexes in Api::tire_card()

- `TireCard::indexes()` turns the load index and speed rating attributes into `{code, kg}` / `{code, kmh}` (ETRTO tables in `TireSpecs`); `for_product()` returns them as `load` / `speed` for single tires. The store theme shows them as black code badges with "Índice de carga: 325 kg" / "Índice de velocidad: 210 km/h" on the product page. Test in `TireCardTest`.

### 2026-11-28 — New module ProductBanner (contract 1.10)

- Promo banner at the top of the product summary (motocard.com style): an image or animated GIF, optional link, optional end date with a live countdown ("Termina en 01d : 10h : 41m : 15s") that hides the banner at zero.
- One general banner (WooCommerce > Settings > Motored > Banners, option `motored_product_banner`) and, per product, the side box "Banner del producto" (meta `_motored_banner`): use the general one, use its own, or none. Rules in `BannerResolver` (pure, `BannerResolverTest`).
- Assets only when a banner prints: `product-banner.css` (structural) and, with a countdown, `product-banner.js` (< 1 KB, defer). Admin picker `assets/admin/motored-product-banner.js` (native `wp.media`) on the product screen and the Banners section only. Shared admin classes `.motored-box__picker`, `__picker-preview`, `__preview`.
- New `ProductPageHooks::register_summary_top()` (priority 3 of `woocommerce_single_product_summary`).

### 2026-11-28 — Contract 1.11: the active bike's sizes on the product page

- `compat-garage.js` `sizeLinks()`: the product page badge (fits and does not fit) lists the factory sizes of the active Mi Garage bike, each linking to the catalog filtered by bike + axis with its count (`pf.oem`, `pf.counts` of the cached profile). Replaces the plain "Tu moto usa: …" text of the no-fit state (`oemText()` removed). Structural CSS in `compat.css` (`-compat19`), script `-garage13`.

### 2026-11-28 — Contract 1.12: payment plans in the cart and as checkout cards

- Cart: `Storefront::render_cart()` on `woocommerce_proceed_to_checkout` (5) prints `.motored-plans--cart` for the cart base (`CheckoutState::cart_base_cents()`, the same base the checkout fee uses). `html_for()` and the cart share `markup()`.
- Checkout: the selector prints one card per plan from `Presenter::option()` (name, main amount, detail, "X% OFF" badge; surcharges still never show a percentage); no inline styles; `checkout-plans.css` (structural, tokens) only on the checkout (`CheckoutPlans::enqueue_styles()`).
- Default plan names: the +10% / +20% plans are "9 cuotas fijas" / "12 cuotas fijas" (they are not interest-free). Stores that already saved the plans keep their names: rename them in Motored > Planes de pago.

### 2026-11-30 — New module WhatsappButton (contract 1.13)

- Floating WhatsApp button: a plain `https://wa.me/<digits>?text=` link printed on `wp_footer` (no script, no external request). General message, and on product pages a message with `{product}` / `{url}`. Off by default; WooCommerce > Settings > Motored > WhatsApp button (number, messages, label, position, hide on cart/checkout). Structural CSS `assets/css/whatsapp-button.css` only where the button prints. Rules in `Config` (`phone_digits()`, `message()`, `link()`, `WhatsappButtonConfigTest`).

### 2026-11-30 — Checkout summary plans (contract 1.14)

- New theme action `motored_checkout_summary_plans`: PaymentPlans prints the cart plans block (`.motored-plans--cart`) where the theme fires it inside the checkout order review (motocard-style "o N cuotas" band under the total). `PlanHooks::CHECKOUT_SUMMARY_ACTION`.

### 2026-11-30 — Payment methods dialog rows (contract 1.15)

- `Presenter::row()` returns `[name, main, detail, kind, short name, tag]` (kind `cash|free|fixed`); every installment row reads "N cuotas de $X" / "Total $Y" (the 3-cuotas discount row no longer leads with the total) and the one-payment row puts "X% OFF" in the detail. `payment-plans.js` builds `tr.__row--{kind}`, `th.__name` + `span.__tag`, `td.__amount` > `span.__main` + `small.__detail`; `PlanDialog` adds a corner close `form.__dismiss` > `button.__x`. Structural CSS in `compat.css` (tokens only, `overflow-x:hidden` on the dialog), `-compat20` / `-plans3` cache bust. es_AR: "%d cuota(s)", "Sin interés", "Cuotas fijas", "%1$s · %2$s" (.mo recompiled). `composer check` could not run here (no PHP CLI); rows checked with `studio wp eval` and in the browser (desktop + 375px).


### 2026-12-01 — Home search without smart search by default (contract 1.16)

- `[motored_buscador]` gains `smart="no|yes"` (default `no`): the `tabs` / `split` layouts show only "Por moto" (brand > model > year) and "Por medida" (width > aspect ratio > rim); `smart="yes"` brings back the smart search tab / panel. `layout="smart"` (the header search) is unchanged. No new strings; `catalog-search.js` already skips a missing smart form. Theme: UX Builder "Smart search" option and the motocard.com look ("Tire search" block of `flatsome.css`). Checked with the Studio PHP: phpunit 771 OK, phpcs and phpstan clean on the changed files; storefront tested on desktop and 375px.

### 2026-12-01 — Home search: one filter alone (contract 1.17)

- `[motored_buscador]` gains `show="both|moto|size"` (default `both`, unchanged). `moto` or `size` renders only that search, without the tab list, `role="tabpanel"` or smart search, so each can sit in its own place on a page; `moto` falls back to `size` while Compatibility is off. `catalog-search.js` already skips missing tabs and forms. Theme: UX Builder "Filter" option (Both / Motorcycle / Tire size). Checked: phpunit 771 OK, phpcs and phpstan clean; storefront tested with both, moto-only and size-only.

### 2026-12-02 — Catalog AJAX bike bar / tag tiles (contract 1.18), Smart Search size fallback & 2-pass Tire Auto-fill

- **CatalogFilters AJAX (contract 1.18):** motorcycle bar tabs (`TODAS`/`DELANTERAS`/`TRASERAS`/`KITS`), `QUITAR MOTO`, `VER CUBIERTAS`, Mi Garage modal navigation, and `[data-motored-ajax]` theme links (`.mt-tag-tiles` / `data-motored-swap="catalog-tag-tiles"`) now update the catalog via AJAX with the Motored M loader (`catalog-filters.js` `-filters10`, `catalog-filters.css` `-quick2`).
- **Smart Search title-based size & kit fallback:** `ProductSearch` (`product_search_index_v2`) and `RestController` (`motored_search_prods4_`) extract normalized tire sizes and kit pairs (`120/80-18`, `120/80-18 + 90/90-21`) directly from product titles so products without technical attributes filled in yet still match smart search queries.
- **Compatibility 2-pass Tire Auto-fill:** added `TireTitleParser` (pure parser supporting metric/imperial/alpha unit tires and `A + B` kits with fitment + width/rim axle ordering and non-tire exclusion), `TireAutofillService` (2-pass Action Scheduler batch runner: unit tires first, then kits inherit load/speed/construction/tube from matching units without touching already filled products, prices, stock, titles, slugs or SEO meta), `TireAutofillAdmin` (Compatibility > Auto-fill sheets tab with preview buckets & selective apply), 1-click "Fill from product title" button in `ProductTireAdmin` (`assets/admin/motored-tire-box.js`), and `wp motored compat autofill`.
- **Verification (Studio PHP 8.4.27 + Node):** full repo `phpcs` **238/238 clean** (0 errors, 0 warnings); `phpstan analyse` level 6 **`[OK] No errors`**; `phpunit` **777 tests / 4,273 assertions** (0 failures, 33 skipped); `node tests/js/compat-parity.test.js` **17/17 + fmt pass**. Translations updated (`languages/motored-core.pot`, `languages/motored-core-es_AR.po`, compiled `languages/motored-core-es_AR.mo` with 1,444 entries, 0 missing strings, verified via `GNUTranslations`). Runtime zip built via `bin/build-zip.sh`: `build/motored-core.zip` (267 files, 823.5 KB, 0 dev/forbidden entries).

### 2026-12-02 — New module Shipping (contract 1.19)

- **Decision:** shipping runs on WooCommerce's native zones and methods (no carrier API, no plugin zone table). The store's setup maps to: zone "CABA" (postcodes `1000...1499`), zone "AMBA / La Plata" (postcode list/ranges), zone "Provincia de Buenos Aires" (state `AR:B`, cities by postcode when needed), each with "Retiro en local" and a flat rate. The module adds three fields to each method modal: "Plazo de entrega", "Beneficio" and, on flat rate, "Gratis desde" (one method = "$X, gratis desde $150.000").
- Product page: `[data-motored-ship]` box below Add to cart (province + postcode, `?wc-ajax=motored_shipping_quote`, remembered in `localStorage`, `motored:shipping` event); result per method with "Gratis"/cost, delivery time, benefit and "Gratis comprando desde". Amount = product × qty + cart. Full CPA → 4 digits + province; 1000-1499 = CABA; a stale CABA select falls back to the preselected province.
- Cart/checkout: CPA normalized in the packages, "Gratis desde" and "hide paid when free" on the real rates, `Entrega` meta on the order line, `.motored-ship-rate` details in the label (no plugin CSS there). Settings: Motored > Envíos with a read-only summary of every zone.
- Theme: "Shipping box" block in `flatsome-shop.css` (services-box look), cart/checkout rate details, UX Builder "Shipping estimate" element; `MOTORED-CONTRACT.md`, `AGENTS.md`, `DESIGN-SYSTEM.md` updated.
- es_AR: 49 strings (.pot/.po appended, .mo compiled with `wp i18n make-mo`). VERIFY #139, STAGING-CHECKLIST "Shipping".
- Checks (Studio PHP 8.4.27, composer not on PATH): phpcs 249/249 clean; phpstan level 6 no errors; phpunit 798 tests, 13 new pass, 5 errors pre-existing and identical on clean HEAD (Action Scheduler mocks in TireAutofillSafety, BulkRunner, MismatchPause); `node --check shipping.js`. Local Studio site with the three zones seeded: 1425 → CABA, B1900ABC → AMBA, 7600 → Provincia, 5000 → no zone; free from $150.000 on product page and cart; cart pre-filled with the quoted postcode; es_AR strings; 375px without horizontal scroll. Bug found and fixed in the browser: CABA left in the select made 7600 quote as CABA. `motored-review` by a second agent still pending.

### 2026-12-03 — Whole store rounded; one dialog close

- **Owner review:** standardize the whole design and drop the Flatsome square look, header dropdowns with the design-system shadow, payment methods dialog with only the X, Mi Garage close like the others.
- **Plugin:** `StorefrontAssets::CLOSE_ICON` (one thin X svg) in every storefront close (plans dialog, location dialog, shipping perk, share cart dialog, Mi Garage drawer); the plans dialog loses its footer "Cerrar" (`__actions` / `__close` markup and CSS). Asset versions bumped (`-compat21`, `-cl3`). Contract stays 1.20 (unreleased), noted in the 1.15 bullet.
- **Theme:** four radius tokens (`--mt-ds-radius-control` 6px, `-box` 8px, `-dialog` 12px, `-tag` 4px), applied to buttons, fields (global field rule default; `--mt-field-radius` for joined fields), Select2, quantity, cards, tag tiles, boxes, notices, dialogs, header panels (now shadow, no line), segmented tracks (home search, catalog bike tabs, install gallery filters), pagination, slider arrows (circle), badges and thumbnails. `--motored-radius-size` / `--motored-pill-radius-size` now map to box / tag. Flatsome's `mix-blend-mode:difference` on the login close is neutralized. Browser check at 1440 and 375 on home, catalog, product (plans, Mi Garage, location dialogs), cart, checkout, account, login, 404 and search: no square boxed element left except full-bleed bands and photos.

### 2026-12-03 — Product page: no load/speed badges; compatibility box rounded (theme only)

- **Owner review:** the product summary drops the load / speed index badges (`flatsome_product_tire_indexes`, `.mt-product__indexes`): the technical specs repeat them; `Api::tire_card()` `load` / `speed` stay (contract unchanged).
- **Shapes:** the all-square look came from Flatsome; the theme adds `--mt-ds-radius-box` (8px) and `--mt-ds-radius-control` (6px). "¿Sirve para tu moto?" is now a borderless soft band (ok tint when it fits) with a rounded outline "Elegí tu moto"; the "Compatibilidad" active-bike line and search field and the catalog bike tabs (rounded segmented control) follow. No new information, no plugin change. Other square components are pending migration (theme `docs/DESIGN-SYSTEM.md` "Shapes").

### 2026-12-03 — Shipping design-system pass + CartLink (share a cart)

- **Shipping, owner review:** the product page drops the "Envío gratis / Te llega …" tag under the price (cards keep it) and keeps only the shipping button (`[motored_envio]`), tinted ok green when the delivery is free (`.is-free`), with the shop pickup fixed under it ("Retiro en local · GRATIS · Retiralo hoy" + benefit; `ZoneSummary::store_pickup()` cached by WooCommerce's shipping version, then the quoted zone's pickup). Button sub no longer repeats the pickup.
- **Design system:** the location/product dialog now matches the payment methods dialog (480px, 22px / 900 sentence-case title, light backdrop, black square close, red "Usar" as the search action, black "Listo"); green bands use an ok tint instead of a literal; header "Enviar a" uses the header label rhythm (8px kicker, 22px pin) with a divider and 16px air before the search.
- **Cart/checkout rates:** label markup `motored-ship-rate__head` (`__name` + `__price` / "Gratis") + `small.motored-ship-rate` (`__eta` pill + `__detail`), styled like the dialog rows. Cart button reads "Cambiar código postal" whenever the package has a postcode (it said "Ingresá…" with a destination set).
- **CartLink (new module, no admin):** anyone (owner decision: public, not only shop managers) shares the cart from a "Compartir este carrito" link below "Finalizar compra" that opens a dialog like the shipping one: `?carrito=ID-QTY…&cupon=…&firma=…` (copy or WhatsApp); the link (signed with `wp_hash`) replaces the visitor's cart and redirects to it. Decision: replace, not merge — the link is the cart the shop prepared. VERIFY #141, checklist "Share this cart".
- Contract stays 1.20 (unreleased). es_AR: 10 new CartLink strings.

### 2026-12-03 — Shipping 0.2: customer location, arrival by cut-off, free shipping tags (contract 1.20)

- **Bug fixed:** the rate chosen in the cart was lost at checkout and again back in the cart. Cause: the quote saved only the session's *shipping* location; classic checkout ships to *billing* (unless "ship to a different address") and its refresh copies billing over shipping, so a guest's empty/US billing moved the cart to another zone. `QuoteEndpoint::remember()` now also sets billing country/state/postcode while billing is empty or still the one we set (a customer's own billing address is never overwritten). Verified: cart Flex → checkout Flex selected with AR/B/1900 → cart Flex still selected.
- **Decision (calculator):** WooCommerce's "Enable the shipping calculator on the cart page" can stay **off**. The theme's `cart-shipping.php` prints "Cambiar código postal" (opens the Motored dialog, the cart reloads with the new zone) whenever the native calculator is not shown; turning the calculator on also works (its postcode is adopted by the location store).
- **Location:** no province field anymore (`Postcode::province()` range table; CPA letter exact). `[motored_ubicacion]` + `motored_location_trigger`, native `<dialog>` with "Usar mi ubicación actual" (browser geolocation → OpenStreetMap Nominatim from the browser, only on click, setting `geolocate`), `?wc-ajax=motored_shipping_zone` → `ZoneSummary`, `localStorage.motored_ship_v2`, `window.Motored.shipping`, `motored:location`.
- **Placement (UX decision):** desktop next to the logo (first place a shopper looks; marketplaces put "Enviar a" there), mobile a thin full-width row under the search (always visible without opening the menu), plus the foot of the side menu as asked. Theme defaults v25.
- **Arrival:** method fields "Días de entrega" + "Hora de corte" → "Te llega hoy / mañana / el lunes", "Retiralo hoy" (`Arrival`, store timezone, Mon–Fri, no holidays); product box, cart/checkout labels, dialog and tags use it.
- **Tags + benefit:** `.motored-ship-tag` below the price on cards (home, catalog) and the product page ("Envío gratis" + arrival, green); `.motored-ship-perk` floating benefit with a configurable page link, dismissed per postcode.
- es_AR: 43 new strings (.pot regenerated with `wp i18n make-pot`, .po appended, .mo compiled). VERIFY #140, STAGING-CHECKLIST "Shipping" extended.
- Checks (Studio PHP 8.4.27): phpcs src clean; phpstan level 6 no errors; phpunit 801 tests, 16 Shipping pass, the same 5 pre-existing errors (Action Scheduler not mocked). Browser: desktop + 375px (header, side menu, dialog, tags, benefit, product box, cart change, cart → checkout → cart).
- **Product page redesign (same day, mockup approved by the owner):** the inline form + list was too heavy. The product page now prints one button like the header "Enviar a" (`.motored-ship__trigger`: "Calculá el envío / Ingresá tu código postal"; with a postcode the best option "Envío gratis · Te llega hoy" + "CP 1425 · CABA · Retiro en local gratis" + "Ver opciones"). It opens the location dialog in product mode ("Envío y retiro") with one clear row per option: icon, name, GRATIS/price, a green arrival pill (5px padding, 5px radius, white text), the cut-off note "Comprando antes de las 13 h", the zone benefit in a band and "Listo". `[motored_envio]` renders the same button. The quote endpoint returns `trigger` {label, sub, when}. Contract stays 1.20 (unreleased); new token `--motored-on-ok-color`. phpunit 18 Shipping tests (cut-off note, button text).


### 2026-12-04 — PageSpeed pass, phases 1–3 (plugin + theme, contract unchanged)

- **Diagnosis (mobile 68, LCP 11.4 s):** the hero is a 1.8 MB **lossless** WebP that the ImageOptimizer never touched: new uploads at or under `max_side` were marked `upload` without being re-encoded, and WordPress keeps lossless WebP lossless at any quality. The theme printed background images without srcset, gave `fetchpriority="high"` to the logo, loaded every theme script blocking, kept an icon font for three social icons and loaded the variation script on every Quick View.
- **Plugin:** ImageOptimizer 0.3.0 (marker `scaled` only when core re-encoded, `motored_image_opt_single` background job otherwise, legacy `upload` markers reprocessed by bulk, lossless WebP → lossy through a temporary PNG). Storefront CSS declares `path` (`StorefrontAssets::inline_when_small()`), so core inlines the small files instead of one render-blocking request each; Mi Garage page/dialog styles split into `assets/css/compat-garage.css` (enqueued only with the garage), `compat.css` 33 → 23 KB. File split and handles are private: contract stays 1.20.
- **Theme (Flatsome files edited in place):** background images (`[ux_banner]`, sections) use `wp_get_attachment_image()` with `flatsome_bg_image_attributes()` (srcset + `sizes` computed for `object-fit: cover` from the banner heights per breakpoint; the first one of the page gets `fetchpriority="high"` and no lazy, the rest `low`); logo without `fetchpriority`; theme footer scripts `defer` (`flatsome_defer_theme_scripts()`); product cards `sizes="auto, (max-width: 549px) 50vw, (max-width: 849px) 34vw, 320px"`; Quick View enqueues `wc-add-to-cart-variation` only for variable products; social icons are inline SVG (fl-icons kept with `font-display: swap`); announcement highlight contrast on dark bars.
- **Skipped on purpose:** hero `<link rel=preload>` (the image is already in the HTML, a preload risks a srcset mismatch); minifying/pruning `flatsome.css` (≈1–2 KB brotli, high risk); splitting BikePages / plans-dialog CSS (used on listings).
- **Owner actions:** re-export the hero as lossy WebP (≤ 200 KB) and remove the duplicate slide; turn off Flatsome "Preload pages" (the theme already prints core speculation rules); confirm ImageOptimizer `enabled = yes` in production and run a bulk "only unoptimized" after deploy; re-run PageSpeed.
- Checks: see the session wrap-up (phpunit same 5 pre-existing Action Scheduler errors). Browser (Studio): deferred scripts, inlined CSS, garage dialog styled, SVG icons, card sizes, Quick View variations, banner priorities, no console errors.

### 2026-12-04 — Backup module (authoring + independent `auditor` review)

- **Scope:** new `src/Modules/Backup` (full and "my content" `.tar.gz` + `database.sql`, Action Scheduler batches, protected folder, authenticated download, retention), `uninstall.php` cleanup, tests, docs, skills, 51 es_AR strings. Section capability `manage_options` (an archive holds every user hash and `wp-config.php`).
- **Auditor verdict FIX, findings and status:**
  1. Cancel did not stop a running batch; it could still finalize, store, prune and fire `motored_backup_completed` (`BackupRunner.php` loop) — **fixed**: `still_current()` before every step.
  2. Job read before taking the lock (`BackupRunner::run_batch`) — **fixed**: lock first, then an uncached read.
  3. A redone last dump batch appended the extras to `files.txt` twice (duplicate tar members) — **fixed**: `list_size` committed at the end of the scan, list truncated before the append; test added.
  4. 500-row slices could exhaust memory on big rows — **fixed (bounded)**: 200 rows, shrinking to a quarter when a slice passes 4 MB; README no longer claims flat memory.
  5. Default folder under `wp-content` is reachable by URL on nginx / PHP built-in server (only random names protect it) — **pending, owner decision**: define `MOTORED_BACKUP_DIR` outside the web root on production (README, STAGING-CHECKLIST).
  6. A batch could recreate work files after a cancel (`open_append` `c+b`) — **fixed**: `work_missing` when the folder is gone; test added.
  7. Name / work regex `$` accepted a trailing newline (`LocalDestination.php`) — **fixed** (`\z`); test added.
  8. `(string) deflate_add()` hid a deflate error (`TarWriter.php`) — **fixed**: throws `archive_deflate`.
  9. Folder names with tab/newline corrupted `files.txt` (`FileScanner.php`) — **fixed**: skipped and counted.
  10. `kind()` hex-encoded ENUM/SET values containing "binary"/"blob" (`SqlDumper.php`) — **fixed**: anchored to the base type; test added.
  11. Generated columns / views not importable — **pending (documented)**: WordPress/WooCommerce have none; only prefixed base tables are dumped.
  12. OFFSET paging on tables without an integer key under writes — **pending (documented)**: run when the store is quiet.
  13. Retention ordered by mtime — **fixed**: by the timestamp in the name; test added.
- **Checks:** phpcs clean; phpstan level 6 no errors; phpunit 833 tests (23 Backup), only the 5 pre-existing Action Scheduler errors (TireAutofillSafety ×2, BulkRunner ×2, MismatchPause ×1). Studio (SQLite): "mine" 197 MB / 34,287 files and "full" 229 MB / 37,631 files + `database.sql`, manifest, `RESTORE.txt` via the admin button and real Action Scheduler; GNU tar, Windows tar and Python read them; files byte-identical; SQL imported with 0 errors through the SQLite driver's MySQL parser; download SHA-256 matches; bad nonce / traversal 403. Not verified: import on a real MySQL 8 / MariaDB server, restore on XAMPP / EasyPanel (VERIFY #143).

### 2026-12-04 — SEO: Tiendanube → WooCommerce 301 map, redirect CSV import, one breadcrumb trail
- **Why:** the old store (Tiendanube, `motored.com.ar`) already forwards every path to `motored.ar` at EasyPanel; the old
  `/productos/<slug>/` URLs then hit a 404 on WooCommerce.
- **Map:** `docs/seo/tiendanube-redirects.csv` (413 rules): 398 products matched by SKU (394 direct, 4 by name with a
  hand-checked SKU), plus listing/category/account paths. Targets are `sku:` / `cat:` / `page:` references, resolved on
  the importing site, so the same file works on staging and production.
- **Code:** `Redirects::resolve_target()`, `import_csv()` (dry run), `count_rules()`; SEO admin "Importar CSV";
  `wp motored seo import-redirects`. Targets must be a path or an http(s) URL now (a header word or `javascript:` is refused).
  Lookups still run only on 404s (0 queries on 200 pages).
- **SEO check (Studio):** title, description, canonical, OG, robots (search `noindex, follow`), sitemap with `<lastmod>`
  and robots.txt OK. Found and fixed: product and shop pages printed two `BreadcrumbList` (ours + WooCommerce's footer
  one); WooCommerce's is dropped when ours prints (VERIFY #144). Skill text corrected: `paged > 1` noindex is opt-in.
- **Checks:** phpcs clean; phpstan level 6 no errors; phpunit: SEO 19 tests green; full suite keeps only the 5
  pre-existing order-dependent Action Scheduler errors (pass in isolation, unchanged without this work).

### 2026-12-04 — Analytics (Umami) verification and completion
- **Found and fixed:**
  1. `TransactionData::payload()` returned `null` for `purchase` and `purchase_item`: a purchase settled without
     `woocommerce_payment_complete` (manual/admin status change) and every `purchase_item` line event were never sent
     — **fixed**: both events are built there (line found by its ID, never by item name/meta).
  2. The live purchase path wrote a `purchase_payload_hash` checkpoint and then compared the journal with the stale
     state, so it always aborted before sending — **fixed**: the unused hash write is gone.
  3. With a frozen confirmation, line events were queued *before* the purchase was acknowledged and their worker
     could not rebuild them (lost on any purchase retry) — **fixed**: lines are queued only after the purchase ACK
     (from the snapshot's line IDs when present) and each `purchase_item` is rebuilt from the snapshot.
  4. `order_value` was sent with revenue collection off — **fixed**: it is a monetary field, sent only with revenue on.
  5. A leftover debug `fwrite( STDERR )` in `TransactionsTest` failed the suite (`beStrictAboutOutputDuringTests`) — **removed**.
  6. Nine admin strings of `Analytics\Settings` were missing from `.pot` / es_AR `.po` / `.mo` — **added** (voseo).
  7. README promised a bounded retry "after an explicit 429"; the transport treats every 429 as ambiguous (no
     resend) — **README corrected**.
- **Tests:** new `test_frozen_confirmation_drives_purchase_and_items_after_later_edits`; Analytics + Umami 35 tests green.
- **Checks:** phpcs clean; phpstan level 6 no errors on the module (single-process run; the parallel worker hit the
  Windows page-file limit); full phpunit keeps only the 5 pre-existing order-dependent Action Scheduler errors;
  `node --test tests/js/*.test.js` green. Not verified: a live Umami server and staging gateways (VERIFY #145–#147).

### 2026-12-04 — Test suite: the 5 order-dependent Action Scheduler errors fixed
- **Cause:** global functions outlive the test that defined them. Brain Monkey's `as_schedule_single_action()` stub
  stays defined, so `Integration\ActionScheduler::available()` is true in later tests and calls a dead stub
  (`BulkRunnerTest` ×2, `MismatchPauseTest` ×1); `tests/stubs/object-cache.php` defines a real `wp_cache_delete()`
  that Patchwork cannot redefine (`TireAutofillSafetyTest` ×2).
- **Fix (tests only):** those 5 tests run with `#[RunInSeparateProcess]`, the pattern already used in
  `TireAutofillSafetyTest`. No production change.
- **Checks:** full phpunit 871 tests, 0 errors, 0 failures (1 skipped).

### 2026-12-04 — Shop search precision ("trail 3")
- **Report:** `/?post_type=product&s=trail+3` listed Scorpion Trail 3 first, then Trailmax, Tourance, Karoo, MT60… and
  the other Scorpion Trail 3 tires near the end (9 pages).
- **Cause:** `ProductSearch` matched tokens with `str_contains`: `3` hit any SKU digit (140 points, more than a title
  hit) and `trail` hit `Trailmax` and the `Tipo de uso: Trail` term, so almost the whole catalog matched.
- **Fix:** word-boundary matching (letters border letters, digits border digits; prefixes score less; short words
  whole-word only, never in descriptions); precision tiers (model phrase > all words exact > partial), keeping only
  the best tier in the grid and the facet counts; motorcycle lookup only for words no product explains, with the
  leftover words required on the fitting tires; `QueryFilter` keeps relevance order when `?moto=` is active. Index
  cache key `product_search_index_v3`. No contract change.
- **Checks:** phpcs clean on the changed files (2 pre-existing warnings in `BikeRenderer.php`, not part of this
  change); phpstan no errors (single process); full phpunit 879 tests OK (1 skipped); new `ProductSearchPrecisionTest`.
  Not verified on the live catalog: products without a `Modelo` (`pa_linea`) attribute get no phrase tier.

### 2026-12-04 — Motorcycle pages: editable UX Builder layout (contract 1.22)
- **Report:** `/cubiertas-para/honda-xr300l-tornado/` could not be edited in UX Builder: the whole page was one
  "Motorcycle page" element and no editable UX Block existed.
- **Cause:** (1) `[motored_moto]` rendered the whole page as one block; (2) in the UX Builder iframe the content is
  replaced by the builder's own element, so `ensure_singular_rendered` appended a fixed copy of the whole page
  below it; (3) the theme only offered an empty Customizer select for a global block.
- **Fix (plugin):** `[motored_moto part="…" title="…"]` renders one section (hero, sizes, versions, front, rear,
  kits, pair, legend, trust, faq, links) in its own `.motored-bike-page--part` root; `motored_bike_page_fallback`
  filter; `motored_bike_page_resolved` once per bike. Whole-page output unchanged. `Api::CONTRACT` 1.22.
- **Fix (theme):** "Motorcycle page" element gets "Section" and "Title"; fallback off in the builder; default UX
  Block "Página de moto" (sections/rows/cols, one element per section) created once on `admin_init` and selected in
  Customizer > Pages (an old block holding only `[motored_moto]` is rebuilt once, revisions keep the old one);
  admin bar "Edit motorcycle template with UX Builder" previews the block with the bike's real data; clean
  motocard.com-style CSS (title band with kicker, summary strip, ruled sizes table, FAQ accordion band).
- **Checks:** phpcs clean on changed plugin files; phpstan no errors; phpunit 880 OK (1 skipped), new part test.
  Not verified: UX Builder editing and the new look on the live/staging site (needs a logged-in admin).
- **Follow-up (same day):** opening Blocks > "Página de moto" directly showed grey placeholders and square,
  unstyled boxes. Plugin: `motored_bike_page_preview` filter + `preview_post_id()` (latest indexable bike) so each part
  previews real data. Theme: preview on while the builder edits a `blocks` post, `mt-bike-page` body class there so the
  page CSS applies; design-system radii (`--mt-ds-radius-box/control/tag`), 40px tap targets, sizes next to the
  legend (stacked under 850px), pair in its own full-width row, sizes table scrolls inside its card. Checked at
  1280/768/375 px with no horizontal scroll, and in UX Builder with the block opened directly.
- **Follow-up 2 (theme only):** the tire sliders showed 4 cards on desktop across the full 1540px site width. Now the
  page (title, bands, whole-page fallback) uses the product page content width (1280px) and the sliders use the
  product page related-products columns (5 desktop / 3 tablet / 2 phone, Customizer). Measured: 254px cards at
  1920px (same as related products), 5/3/2 per row at 1280/768/375px, no horizontal scroll.


### 2026-12-05 — New module Stories / Reels + Security/Perf Review (contracts 1.23–1.26)

- **Module (`src/Modules/Stories/`):** 24-hour Instagram-style Stories / Reels with isolated disk storage (`wp-content/uploads/motored-stories/YYYY/MM/`), automatic complete deletion via Action Scheduler (`Purger`, every 15 min), background FFmpeg video transcoding (`MediaProcessor`), moderated logged-in customer uploads (`CustomerUpload` via `wc-ajax=motored_story_upload`), WP sidebar menu **Stories / Reels** (`StoriesAdmin`), and technical settings in WooCommerce > Settings > Motored > Stories (`Config`, `autoload=false`).
- **Storefront & Theme (`flatsome`):**
  - Dual placement: draggable floating bubble (`.motored-stories-fab`) + mobile Instagram strip (`.motored-stories-strip`), plus Customizer > Header Builder element (`stories`) and UX Builder elements (`[motored_stories]`, `[motored_story_music]`).
  - Smart visibility (`IntersectionObserver`): floating bubble hides whenever any stories strip is visible in the viewport (header or page) and appears automatically on scroll or when no strip is visible.
  - Live 9:16 UX Builder canvas (`single-blocks.php`): clicking **UX Builder** on a story opens Flatsome's UX Builder directly over the story's live photo/video with configurable vertical alignment (`bottom` default, `center`, `top`), empty-block guard on storefront, and automatic cleanup on `motored_story_deleted`.
  - Native Media Library audio library (`AudioLibrary`) + admin-only CC0 Freesound API v2 search/import (`Integration\FreesoundClient`, HTTPS allowlist) + visual start-second trimmer with 5s preview (`motored-stories-admin.js`) and UX Builder slider (`[motored_story_music]`), synced strictly to slide duration.
- **Review & hardening completed:**
  - PHP hardening (safe delete order, single-query admin counts, pixel-bomb guard, FFmpeg `-nostdin -protocol_whitelist file`, global pending cap, void Action Scheduler job callback).
  - Storefront JS hardening (`assets/js/stories.js`): client-side expiration filter for full-page-cached HTML with ring/FAB index remapping, visitor-clock relative time (`published` Unix timestamp), image timer started on `load` (skip on `error`), next-image preload, video error skip, center click-to-pause / backdrop click-to-close, `Escape`/`cancel` handling, and auto-pause on `visibilitychange`.
- **Verification (Studio PHP 8.3.37 + Node):**
  - `phpcs`: **16/16 clean** (0 errors, 0 warnings) across all Stories, FreesoundClient, Api, Plugin, AdminAssets, and uninstall files.
  - `phpstan analyse --memory-limit=1G` (level 6): **`[OK] No errors`** (14/14 files).
  - `phpunit`: **21/21 tests, 537 assertions OK** (`StoriesModuleTest`, `ThemeContractTest`, `SharedAdminUiTest`).
  - `node --check` clean on `stories.js` and `motored-stories-admin.js`; `motored-core-es_AR.mo` compiled (1,835 entries); `studio wp eval` confirmed migrations `2026120501`–`2026120503` and contract `1.26`.

### 2026-12-07 — Stories / Reels performance, compression, mobile viewer controls & bubble layout (contract 1.27)

- **Compression & ImageOptimizer audit:** `ImageOptimizer` covers Media Library image attachments only (never videos or `uploads/motored-stories/`). Upgraded `Support\ImageProcessor::process_upload()` to support center-cropped square thumbnails (`crop => true`) and lossless WebP conversion to lossy WebP; upgraded `Stories\MediaProcessor` to generate crisp 200×200 square WebP bubble posters and tuned background FFmpeg transcoding (`ffmpeg_transcode_args()`: `-threads 2 -profile:v main -level 4.0 -preset faster -crf 28 -maxrate 1800k -bufsize 3600k -g 60 +faststart`); re-schedules FFmpeg audio strip when `mute_video` is toggled on in admin edit.
- **Performance:** `Storefront::render_dialogs()` primes linked product/overlay post caches (`_prime_post_caches()`) to prevent N+1 queries; first 6 above-the-fold story bubbles load `eager` (rest `lazy`); `stories.js` animates progress bars via GPU `transform: scaleX()` (60fps rAF for both images and videos), preloads active opened videos (`preload='auto'`), avoids unnecessary `localStorage` writes on navigation, and rAF-throttles `window.resize` handlers.
- **Responsive viewer buttons:** Fixed Flatsome base `button { min-height: 2.5em; line-height: 2.4em }` vertically stretching `.motored-stories-viewer__btn`, `.motored-stories-viewer__nav`, `.motored-stories-viewer__pause-zone`, and `.motored-stories-upload__x`; added safe-area insets, top gradient scrim, crisp 36px/38px circular controls with dynamic Pause/Play and Mute/Unmute SVG icons + `aria-label` sync.
- **Bubble labels & mobile size (contract 1.27):** Added `labels="no|yes"` (default `no`) to `[motored_stories]` + UX Builder option ("Bubble labels" Hide/Show) and `.motored-stories-strip--no-labels`; replaced text `+` with centered SVG plus; enlarged mobile bubbles (`64px` in header `.mt-stories-item`, `68px` in `.mt-stories-bar-slot`, `72px` default).
- **Verification:** `phpcs` (5/5 clean), `phpstan` level 6 (`[OK] No errors`), `phpunit` (`StoriesModuleTest`, `ThemeContractTest`, `ImageProcessorTest`: 24 tests / 486 assertions OK; `SharedAdminUiTest`: 5 tests / 112 assertions OK), `node --check stories.js`, `php -l flatsome/inc/builder/shortcodes/motored.php`, `studio wp eval` boot OK.

### 2026-12-07 — Stories / Reels: Reorder, Pin, Permanent option & Native `motored_story` UX Builder Editor (contract 1.28)

- **Schema & Repository (`StoriesMigration`, `StoryRepository`, migration `2026120701`):** Added `is_pinned`, `sort_order`, and `never_expires` columns (`idx_pin_order` index). Storefront and admin order prioritize `is_pinned DESC`, then `sort_order ASC`, then `published_at DESC`. Added `StoryRepository::set_pinned()` and `StoryRepository::reorder()`. Stories with `never_expires = 1` stay active with `expires_at = NULL` and are excluded from `find_due_for_purge()`.
- **Native WP Story CPT (`StoryPostType` — zero UX Blocks):** Registered private internal CPT `motored_story` (`public => false`, `publicly_queryable => true` guarded to `edit_pages`/`manage_woocommerce`, excluded from XML sitemaps, no rewrite rules). Replaced legacy `blocks` creation with `Api::story_ensure_canvas_post()` + `Api::story_update_from_builder()`, `single-motored_story.php`, `add_ux_builder_post_type( 'motored_story' )`, and full Story sidebar settings (`ux_builder_meta_options` + `save_post_motored_story`) inside UX Builder.
- **Complete expiration cleanup (`StoryRepository::delete()`, `Purger::run()`, `uninstall.php`):** Timed expired stories delete their DB row, media/poster files, owned `motored_story` post (including revisions & all postmeta, bypassing Trash), and sweep orphaned canvas posts (`StoryPostType::purge_orphans()`).
- **Admin & Storefront UI:** Upgraded `StoriesAdmin` with drag-and-drop & arrow reordering, 1-click Pin/Unpin, visual-editor-first creation flow ("Create & edit in visual editor"), and permanent/no-expiration controls; added pinned corner badge (`.motored-stories-strip__pin`) and viewer header badge (`.motored-stories-viewer__pin`); hid relative age on permanent stories.
- **i18n & Verification:** Added 31 es_AR strings to `.pot`/`.po` and compiled `.mo` (1,872 entries); `phpcs` (10/10 clean), `phpstan` level 6 (`[OK] No errors`), `phpunit` (30 tests, 605 assertions OK), `php -l` on Flatsome files, `node --check`, and live Studio E2E check verified CPT, UX Builder, zero UX Blocks created, pinning, reordering, permanent exclusion from purge, and zero post/postmeta leftovers on delete.

### 2026-12-07 — Stories / Reels: security, flow and feature review (no contract change)

Audit of the whole module (PHP, storefront/admin JS, CSS, theme integration). Fixed:

- **FFmpeg never detected on PHP 8.1/8.2 (`MediaProcessor::run_process()`):** the success check used `proc_close()`, which returns -1 once `proc_get_status()` has seen the process exit (PHP < 8.3). `ffmpeg -version` therefore always "failed": no video was ever transcoded or got a server poster. Now the exit code comes from `proc_get_status()` (`exit_ok()`, unit tested). Transcodes get 300 s (`TRANSCODE_TIMEOUT`) and `wc_set_time_limit()` so WP-Cron over HTTP does not kill them at 30 s. Removed the `finfo_close()` call (deprecated in PHP 8.5, no-op since 8.1).
- **Moderation bypass from the page builder (`StoryRepository::target_status()`):** the theme's UX Builder save sends `draft` for any story that is not published, so opening a customer's pending story in the visual editor turned it into a store draft (out of the queue, never purged). An edit can now only switch published ↔ draft; pending/rejected change only through Approve / Save & Publish.
- **Broken accented text:** `substr()` on captions/author/button labels could cut a UTF-8 character (and make the insert fail in strict SQL modes). Now `mb_substr()` (`StoryRepository::clip()`); a link URL longer than its column is dropped instead of cut into another address (`link()`).
- **Orphan canvas sweep:** `StoryPostType::purge_orphans()` only looked at the newest 50 `motored_story` posts; it is now one `LEFT JOIN` query that finds every canvas without a live story row.
- **Customer upload errors:** a file above `post_max_size` arrives with empty `$_POST`, so customers saw "session expired"; now 413 "too large". `upload_max_filesize` errors map to the same message, and the browser limit is `min(setting, wp_max_upload_size())`.
- **Freesound import:** the downloaded preview had no size cap; now limited to 5 MB like direct uploads.
- **Admin:** permanent delete (story and audio clip) asks for confirmation; row actions report failures and stale (already purged) stories; specific error messages for folder permissions, DB insert, audio and Freesound errors; "Active (24h)" label no longer hard-codes the TTL; TTL-aware customer texts.

Added:

- **View counter:** `views_count` existed but was never written. `ViewTracker` (`wc-ajax=motored_story_views`) receives one `sendBeacon` per viewer session with the stories seen for the first time in that browser (one UPDATE, published rows only, max 50 IDs, no nonce by design for page-cache compatibility). Shown in the admin list.
- **Pending notification:** `PendingNotifier` e-mails the store (setting on by default, optional address) through one unique Action Scheduler job a minute after a customer upload, so bursts become one mail and the customer request sends nothing.
- **Viewer:** hold-to-pause (release resumes without skipping), 12 s watchdog for videos that never start, real upload progress (XHR) with auto-close, preview object URL released on close, `prefers-reduced-motion`.
- **Test suite repairs (pre-existing failures from the Stories commit):** `PluginTest` module list now includes `StoriesModule`; `CompatibilityMigrationTest` runs only its own migration window; `.motored-table__badge` lost its `font-size` (forbidden by `AdminAssetsTest`).
- **Verification:** `phpcs` clean, `phpstan` level 6 OK, `phpunit` 896 tests / 5051 assertions OK (33 skipped as before), `node --check` on both scripts, 23 new es_AR strings (`.mo` 1,895 entries).
- **Not verified live:** no Studio/browser run in this pass (FFmpeg path, beacon and e-mail need a staging check: upload a video as a customer, confirm the transcode job, the pending e-mail and the view count).

### 2026-12-07 — Stories / Reels: Umami events and admin views column

- **Umami (`Analytics\Events`, `stories.js`):** new browser events in the Modules group: `story_open` (source bar/shortcode/fab, stories_count), `story_view` (story_id, media_type, author_type, position, pinned, first_view), `story_close` (viewed_count, completed), `story_cta_click` (link_type, product_id) and `story_upload` (media_type, success). Sent through the existing `motored-analytics` bridge, so they follow the Analytics settings, eligibility and opt-outs; no captions, names or URLs. The storefront payload gained `productId` / `linkCustom` (private JSON).
- **Admin:** views moved to their own "Views" column; the status box shows the total views of active stories (`StoryRepository::counts()['views']`).
- **Verification:** `phpcs`, `phpstan`, `phpunit` (see below), `node --check`; 3 es_AR strings added, obsolete "%s view" plural removed (`.mo` 1,897 entries). Not checked live against the Umami server.


### 2026-12-07 — Recovery: flow review and WooCommerce native cart recovery check (no contract change)

- **WooCommerce core "Checkout recovery":** shipped as a default-off experimental flag (`abandoned_cart_recovery`) in 11.0–11.1 and removed in 11.2.0 (`wc_update_1120_remove_abandoned_cart_recovery`, verified in the installed 11.3.1). It worked on `pending` / `checkout-draft` orders with its own e-mail and did not change statuses or create orders, so it never conflicted with our hooks. Nothing to integrate or disable today; if WooCommerce brings it back, check for double e-mails to the same pending order.
- **Recovery link adopts the visitor session (`RecoveryLinkHandler::adopt`):** the restored cart lived in a new session, so the checkout capture created a second active row (two sequences, duplicate reminders) and the order was attributed to the new row as "converted", never "recovered". The row now takes the session (`Repository::release_session` drops the duplicate active capture), the click counts as activity and the next step waits its full delay.
- **Links of unpaid orders open the payment page:** for an active `type=order` row that can still be paid the link redirects to the order's pay URL (order-received for on-hold, or already paid), instead of rebuilding the cart and creating a duplicate order. A cancelled order's link restores the cart and turns the row into the session's cart row.
- **Finished rows are history:** a new capture on a session whose row is recovered/converted/expired starts a new row instead of reopening it (reopening erased the recovered metric and the timeline).
- **Paid elsewhere:** before an order reminder, a newer paid order of the same customer (e-mail/user, `CartHooks::find_order_after` with paid statuses, excluding the unpaid one) closes the row: recovered when a message came first (`recovered_order_id`, order meta), converted otherwise.
- **Variations:** order line snapshots keep the variation attributes (including "any" values from the line meta), so recovery links put variable products back in the cart.
- **Performance:** index `KEY email (email)` (migration `2026120702`) for the order-status lookup that runs in customer requests; the scanner schedules a one-off `motored_recovery_scan_more` in 60 s while a batch comes back full.
- **Verification:** `phpcs`, `phpstan`, `phpunit` (904 tests, 33 skipped); new `RecoveryFlowTest`. No new strings. Not exercised on staging (VERIFY #45, #49).

### 2026-12-07 — BikePages + Compatibility: size pages never generated from the settings, plus review fixes (no contract change)

- **Reported bug (size pages):** saving "Enable tire-size landing pages (/medidas/)" in WooCommerce > Settings > Motored > Motorcycle pages scheduled nothing: `SizePages::schedule_sync()` only ran from the "Regenerate all pages" button, never on save or on catalog changes, and the admin gave no feedback. Now `BikePagesAdmin::after_save()` (on `woocommerce_update_options_motored_bike_pages` @20) drops the stale `Support\Options` memo (new `Options::forget()`) and calls `SizePages::on_settings_saved()`: on, it refreshes the rewrite rules and queues the sync; off, it unregisters the CPT and flushes rules once. `SizePages::register_listeners()` debounces a resync 120 s after `motored_compat_catalog_changed` / `motored_compat_product_index_changed`. Sizes that leave the catalog unpublish their page (draft + `_motored_size_orphaned`, republished only when the size comes back, so manual drafts stay drafts). Products > Compatibilidad > Motorcycle pages has a "Tire size pages" box (published pages, sizes, queued state, "Generate size pages" button, `sizes_queued` notice). The size page grid now uses `BikeRenderer::render_product_grid()` (one `WP_Query`, theme filter `motored_bike_product_grid_html`).
- **BikePages (ECC php-reviewer):** a signature change trashes orphan pages BEFORE the upsert, so the clean `{brand}-{model}` slug is reused instead of getting `-2`, and the old URLs 301 to the model's kept page. Hand edits, trashes, restores and deletes of `motored_bike` / `motored_tire_size` posts bump the catalog cache (stale slug => URL maps pointed at 404/410). A repeated alert request for a live subscription no longer re-fires `BikeDemandHooks::created()`; only a renewed one does. The rewrite self-heal matches `^{base}/` instead of any rule containing the slug.
- **Compatibility (ECC php-reviewer):** `SizeParser` accepts a rim glued to a suffix (`120/70-17TL`, `120/70ZR17M/C`, `MT90-16TT`); unknown bike slugs are negatively cached for 60 s only and short-circuit the match query (no 6 h cache growth from crawlers); a reindex with an unchanged terms hash still repairs a drifted `in_stock` flag (guarded `UPDATE ... WHERE in_stock != %d`); an import batch that finds the lock busy reschedules itself in 30 s instead of being dropped.
- **Not done (follow-ups):** demand endpoint relay limits and a durable rate limit, hub limits 500/100, brand term renames, N+1 index lookups outside the main query, public REST throttling/ETag 304, automatic retry of `defer_reindex`. The concurrency and performance items are in the next entry.
- **Verification:** `phpcs`, `phpstan`, `phpunit` (910 tests, 33 environment skips); new `SizePagesSettingsTest`, SizeParser suffix test, updated `ProductIndexSyncTest`. 9 new es_AR strings (`.pot`/`.po`/`.mo`). Local check: `run_sync_batch` creates all 49 size pages (undone afterwards). Not exercised on staging.

### 2026-12-07 — BikePages: concurrency and performance follow-ups (no contract change)

- **Per-model sync lock:** `BikePageSync::sync_model()` holds `motored_bike_sync_lock_{model}` (new `Support\Db::acquire_expiring_lock()`: the row stores its creation time, a lock older than `LOCK_TTL` = 300 s is taken over with a compare-and-delete). A catalog-event job and a full-rebuild batch on the same model no longer both insert the same signature page; the busy one is rescheduled in 30 s.
- **Deterministic extra slugs:** `Signature::assign_post_slugs()` resolves collisions itself (two extra signatures with the same `year_from` and variant, or no year so the year slug equals the base slug): a page already on its year slug keeps it, the other gets `-{6 chars of sig_hash}`. WordPress no longer hands out `-2` in creation order, so URLs do not flip between syncs.
- **Demand insert race:** when the unique key `(contact_hash, signature, position)` rejects the insert (double click, two tabs), `DemandStore::record()` re-reads the row and answers as a duplicate (200, no second `created` hook) instead of `insert_failed` (503).
- **"Other motorcycles using these tire sizes" fixed and cached:** it looked the size up by the printed designation (`120/70ZR17`) in a table keyed by canonical (`120/70-17`), so the section was empty on most pages; it also used only the first rear size and sorted by brand name (always the same A-brands). It now uses every OEM canonical size of both axles, ranks models sharing more sizes first, then newer ones, never repeats the page's own model, and is cached in `CompatCache` `BUCKET_CATALOG` (bumped by catalog edits and manual page changes). Local check: 4 pages filled in 31–77 ms uncached; the R3 lists the MT-03 first.
- **Bike page view:** `summarize_products()` no longer re-evaluates the availability rule per product (its input is already `Availability::ids()`, primed in the same request).
- **Indexability sweep:** debounced 300 s (`BikePageSync::INDEXABILITY_DELAY`, was 10 s) so a burst of orders or an ERP stock import runs one sweep; it writes `_motored_indexable` and purges the post cache only when the value changed. Page robots read stock live; only the sitemap flag waits.
- **Verification:** `phpcs`, `phpstan`, `phpunit`; new `BikePagesConcurrencyTest` (lock states, busy model rescheduled, slug collisions and stickiness, insert race). The sweep's write-only-on-change path has no unit test. No new strings. Not exercised on staging.

### 2026-12-09 — Recovery: cart capture fixes, compared with Tyche "Abandoned Cart Lite" and CartBay (no contract change)

- **References (read, not ported):** Tyche keeps the abandoned-cart id in the WooCommerce session and updates it on every cart change (`woocommerce_add_to_cart`, `_cart_item_removed`, `_cart_item_restored`, `_after_cart_item_quantity_update`), starting a new row after the cut-off; guests are captured from the checkout e-mail field. CartBay captures only with consent at checkout, always reads the server cart, binds updates to a per-session ownership token, schedules one exact abandonment check per session and guards against buyers. Ideas taken: session-bound tracking of the captured row, refresh on every cart change, restore hook. Kept ours: server-side snapshot, wc-ajax + nonce endpoint, scanner, no consent checkbox (PROJECT decision).
- **Locally the module was off** (`motored_recovery[enabled]` never saved, default `no`): nothing could be captured. The Abandoned carts screen now explains it (see health notices).
- **Captured guests did not follow their cart:** after typing an e-mail at checkout, going back to the cart and adding/removing products left the row with the old items and total (wrong reminder, wrong recovery link), and an emptied cart still got reminders. `CaptureService::remember()` keeps `{id, hash}` in the WooCommerce session (`motored_recovery`, server side); `CartChangeCapture` refreshes that row on cart changes (`CaptureService::refresh`, never inserts). Untracked guests still cost nothing.
- **Logged-in changes were dropped:** the 5-minute `Cache::add` throttle captured only the first change; later items never reached the row. Now every change is written at shutdown, only when the cart hash differs.
- **Duplicate sequences across sessions:** a guest who logged in at checkout (WooCommerce switches the session key to the user id) or the same customer on another device got a second active row and a second set of reminders. A new session now adopts the shopper's active cart (`Repository::find_adoptable_cart`: the row tracked in the session, then, for logged-in customers only, a guest or own row with the account e-mail within 14 days). Guests never adopt by e-mail (anyone can type any e-mail, auditor finding) nor a customer's row, so two browsers cannot ping-pong a row. Two guest browsers of the same person keep two rows; the per-number limits (1/24 h) still avoid a double WhatsApp.
- **Emptied cart:** deleted before the first step, expired afterwards with its timeline and counters (`Repository::close_active_by_session`); it used to be deleted even after messages.
- **Totals:** right after an add to cart WooCommerce has not calculated totals yet, so the stored total was 0 or stale; `CartHooks::lines_total()` sums the lines then.
- **Checkout script:** sent half-typed phones after a 1.5 s pause and never retried a failed post. It now sends on field exit / autofill (0.6 s) or after a 4 s typing pause, beacons on `visibilitychange` hidden (mobile) and `pagehide`, and resends after a failure. 2.7 KB.
- **Admin health:** the Abandoned carts screen warns when capture is off, the scanner is not scheduled, WhatsApp sending is off (WhatsApp steps are discarded without the e-mail fallback) or in test mode, and shows when the last row was recorded (any type: a captured cart becomes the order row at checkout, so counting only `type=cart` said "no cart captured" on production while one had been).
- **Review:** auditor (FIX, no blockers): e-mail adoption restricted as above; the checkout script resets its in-flight flag if `fetch` throws. Open: confirm on staging that a guest cart change through the Store API (Blocks) persists the session value (`WC_Cart_Session::should_skip_session_updates`).
- **Verification:** `phpcs`, `phpstan`, `phpunit` (930 tests, 33 environment skips); new `CaptureFlowTest` (in-memory table, separate processes), `CaptureRulesTest`, `tests/js/checkout-capture.test.js`. 6 new es_AR strings + 1 changed (`.pot`/`.po`/`.mo`). Not exercised on a running site (local Studio was stopped) nor on staging (VERIFY #36, #38, #39).
- **Not done:** capturing guests before checkout (Tyche Pro's add-to-cart e-mail popup) — needs a consent/UX decision; restoring applied coupons and custom cart item data in the recovery link.

### 2026-12-09 — Frontend audit follow-up: tire titles, SEO names, Stories bubble, global styles
- **Tire card (`TireCard::single_values()`):** load index, speed rating and tube type fall back to what the product name prints ("(66S)", "51P TL") when the attributes miss them; "ZR"/"VR" in the speed attribute are dropped (they printed "110/70ZR17 ZR"). Products that are not in the compatibility index still show their raw name (data: index them in Compatibility).
- **SEO (`Seo\ProductLabel`, `Config::brand_name()`):** titles end in the short brand ("… | Motored", the organization name up to its first " - "), the home keeps the full name when there is no tagline; product titles and the empty-description fallback use the technical tire name ("Cubierta Dunlop 150/70-14 66S Scooter Scootsmart"); Product JSON-LD always gets a description. 2 new es_AR strings.
- **Stories bubble:** on phones it tucks away while scrolling down (it covered card prices) and returns on scroll up; the theme lifts it above the sticky add-to-cart bar.
- **Theme (paired):** product H1 drops the "Modelo:" label; `global-styles` (~12 KB inline presets) is dropped on pages that load no block stylesheet (WP 6.9 enqueues it at `wp_footer` 1 and hoists it, so the theme dequeues it at `wp_footer` 2).
- **Verification:** `phpcs`, `phpstan`, `phpunit` (936 tests, 33 environment skips). Local browser (localhost:8881): tire and kit titles, meta, og:title and Product JSON-LD description; H1 without "Modelo:"; product page without `global-styles` and unchanged layout (home keeps it: it loads block styles); Stories bubble tucks on scroll down and returns on scroll up at 375 px. The sticky add-to-cart offset was not reached on the local sample product.

### 2026-12-09 — Cart shipping: no rates without a postcode, postcode prompt always reachable (contract 1.29)
- **Bug (production):** a cart without a postcode listed "Retiro en local" and "Correo Argentino": WooCommerce fills new visitors with the shop's country and province, and the zones match by province. A customer who typed a postcode the browser already remembered saw no change (the cart only reloaded when the postcode differed from localStorage, not from the WooCommerce session), and the theme hid "Cambiar código postal" whenever WooCommerce's own calculator was on.
- **Engine:** `CartRates::rates()` returns no rates while the package destination has no postcode (cart and checkout); `CartRates::notice()` replaces WooCommerce's empty-rates texts with `span.motored-ship-ask` while the customer has no postcode; packages carry `motored_rules` (part of WooCommerce's package hash) so rates cached in sessions under the old rules are recalculated. `shipping.js` reloads the cart after a postcode is set whenever the session's postcode differs (asset version `-ship5`).
- **Theme (paired):** `cart/cart-shipping.php` always prints the location trigger on the cart and never WooCommerce's calculator; without a postcode it is the full-width `.mt-cart-ship-change--ask` button. Contract 1.29 in both docs.
- **Verification:** `phpcs`, `phpstan`, `phpunit` (938 tests, 33 environment skips; two new `ShippingRulesTest` cases). Local browser (localhost:8881): fresh cart shows the prompt and button (desktop and 375 px), CP 1766 reloads with its rates and "Cambiar código postal"; with the browser remembering 1766 and the session cleared, typing 1766 again reloads with the rates; checkout without a postcode shows the prompt instead of rates.
- **Open:** confirm on production after deploy (theme and plugin together); production's WooCommerce "default customer location" (shop base) explains the province-based rates.

### 2026-12-09 — Invoicing module: DNI / CUIT and "Necesito factura A" (contract 1.30)
- **Why:** the store needs the customer's DNI or CUIT for every invoice and the business name + CUIT for an A invoice. WooCommerce has nothing native for this on the classic checkout (its additional fields API is Blocks only).
- **Engine (`Modules\Invoicing`):** native `billing_*` checkout fields (`billing_motored_tax_id`, `billing_motored_invoice_a`, `billing_motored_business_name`) so WooCommerce saves them as order meta (HPOS) and customer meta (prefill). `TaxId` validates DNI (7-8 digits) and CUIT (prefix + modulo 11 check digit); stored as digits, shown as "30.123.456" / "20-12345678-6". Factura A requires a valid CUIT and the business name. Shown and editable in the order screen, in customer and store e-mails and on the order page; erased by the WooCommerce privacy eraser. Settings: Motored > Facturación (ask, required, offer factura A; all on). Business name row hidden with CSS `:has()` (no script on checkout).
- **Decision:** one "DNI o CUIT" field instead of a second CUIT field for factura A: ticking the box requires that field to be a CUIT. Not sent to Mercado Pago yet (the preference is already rewritten by PaymentPlans and the MP plugin is not installed locally to verify; VERIFY #148 note).
- **Theme (paired):** no CSS needed; `flatsome_checkout_fields()` gives the text fields `mt-field` and floating labels. MOTORED-CONTRACT.md row added.
- **Verification:** `phpcs`, `phpstan`, `phpunit` (945 tests, 33 environment skips; new `InvoicingTest`). Local browser checkout: fields in place, business name hidden until the box is ticked, the three validation errors appear and clear with valid data. A placed order was not tested locally (no payment method enabled): see STAGING-CHECKLIST "Invoicing".

### 2026-12-09 — Cart/checkout postcode follow-up (contract 1.31)
- **Bug:** choosing a shipping option in the cart made "Cambiar código postal" disappear until reload. WooCommerce redraws the totals by wc-ajax, where `[motored_ubicacion]` was not registered, so the theme's `shortcode_exists()` check failed. The shortcode and `motored_location_trigger` are now registered in AJAX too (markup only: `Location::enqueue()` returns under `wp_doing_ajax()`).
- **Checkout without postcode:** the summary only said "Ingresá tu código postal". It now starts with a `label` for `billing_postcode` that focuses the form field; and since WooCommerce recalculates only once the whole address is filled, the theme triggers `update_checkout` as soon as 4 postcode digits are typed (inline on `wc-checkout`, no plugin script on checkout).
- **Theme look:** the oversized black "Ingresá tu código postal" button became `button.mt-cart-ship-ask`, a thin-line row matching the product page shipping button (pin, "Calculá el envío", muted reason, chevron), with the shipping table stacked under "Envío".
- **Verification:** `phpcs`, `phpstan`, `phpunit`. Local browser: cart without postcode shows the new row; after setting 1900 and switching Retiro en local → Envío Flex, "Cambiar código postal" stays and opens the dialog; checkout without postcode: the label focuses the field, typing 1900 (city and province empty) lists the rates.

### 2026-12-09 — Analytics: the team is not measured while logged out either
- **Finding:** excluded roles (administrator, shop manager…) were skipped only while logged in. The same person browsing logged out (expired session, phone, checking the store "as a customer") was measured as a visitor, including test orders.
- **Change:** `Analytics\StaffBrowser` sets the existing manual opt-out cookie `motored_analytics_privacy=off` (1 year, host-only, readable by the bridge) on `wp_login` and on `admin_init` for an excluded role. Server eligibility and the bridge on cached pages already honored it. Registered even with analytics off; no option read once marked; nothing on storefront requests. Settings privacy help explains it (es_AR translated).
- **Verification:** `phpcs`, `phpstan`, `phpunit` (new FoundationTest case).

### 2026-12-09 — Production CPU at 100%: faceted catalog crawl trap
- **Evidence:** every PHP request took 12-23 s while static files took 0.2 s; php-fpm workers busy continuously. Traefik logs (5 min): ~1,800 catalog requests (`/categoria-producto/neumaticos`, `/tienda`, `/marca/pirelli|metzeler`, `/`), while each catalog page links ~120 filter combinations (WooCommerce layered nav `filter_*&query_type_*`, brand, tag, stock, sort). robots.txt allowed them and they are uncached, `noindex,follow` pages, so crawlers walked the combinations.
- **Change:** `SitemapFilters::ROBOTS_RULES` disallows URLs with 2+ parameters (`/*?*&`), `filter_`, `query_type_`, `orderby`, price and rating filters, inserted inside the `User-agent: *` group with the sitemap kept last and no duplicate lines. Single clean filters stay crawlable (their noindex is read). Supersedes the earlier "faceted pages remain crawlable" decision for combinations.
- **Pending:** confirm the crawler identity with user agents (Traefik access log has none) and watch CPU after deploy; well-behaved crawlers re-read robots.txt within about a day; aggressive ones may need a Cloudflare rule.

### 2026-12-09 — External audit (Antigravity `audit_report.md`) verification and fixes (plugin + theme, no contract change)
Each finding was checked against the code; only confirmed ones were changed.
- **Storefront:** `compat-garage.js` threw `ReferenceError` (`banner`) in `drawLoopBadge()` (stray analytics block); `payment-plans.js` overwrote the whole line on variation change (now only `__amount`); `shipping.js` repaints after `motored:filters-updated` and `updated_cart_totals`; Stories image timer no longer resumes a finished slide; InstallGallery dialog drops its opener before closing; JSON-LD and Stories inline JSON use `JSON_HEX_TAG|JSON_HEX_AMP`.
- **Recovery:** with WhatsApp off the scanner ran each step through the Waha queue and lost it; it now runs `motored_recovery_step_direct` (e-mail fallback) and gives the row back if queueing fails. `MessageLimiter::hit()` moved from handlers to the successful result (a failed send no longer burns the 24 h slot; same for ReviewRequests). E-mails come from `WC()->mailer()` (settings honored), `{cart_total}` is formatted with the cart currency, plain e-mails use `esc_url_raw`, conversions forget the session capture, an emptied cart also closes the tracked row.
- **ReviewRequests:** automatic sends skip orders with a plan mismatch or an already sent request; opt-out writes one note.
- **PaymentPlans:** duplicated admin table header; Reconciler runs at status-change priority 5; module loads in REST requests; `prepaid_card` excluded from cash.
- **Shipping / CartLink / Banner:** postcode-only destinations derive the province; `free_from` never negative; CartLink loads in wc-ajax and sets the session cookie before redirecting; banner end dates accept seconds.
- **Infra:** `ActionScheduler::unschedule_all( $hook )` with a hook now cancels every job of the hook (was only argument-less ones); Logger redacts `Bearer` tokens and secret/password keys; `Secrets::store()` reports success when the value did not change; MerchantFeed flushes rewrites once per version (admin, never in AJAX).
- **Data / privacy:** Invoicing fields join WooCommerce's exporters/erasers (order + customer) and the CUIT field allows formatted input (20 chars); ReviewPhotos eraser covers any comment status and fires `motored_review_photos_deleted` (InstallGallery drops the photos); OrderTracking saves before notifications (priority 30), marks the code shown in both e-mails and never re-sends "delivered" on WhatsApp.
- **Catalog / SEO:** usage words map to existing filter terms (pista, cross, calle); equivalence changes notify BikePages, which re-sweeps indexability and clears the sitemap cache when it changes; bike-page installments read PaymentPlans config.
- **Backup / Images:** SQL dump skips views (`SHOW FULL TABLES`); a vanished file is padded in chunks; WebP regeneration keeps `original_image`; both admin screens offer "Resume" when Action Scheduler is unavailable.
- **Stories API:** `Api::story_ensure_canvas_post()`, `story_update_from_builder()` and `story_set_overlay()` require `manage_woocommerce`.
- **Theme (`themes/flatsome`):** `[button open_garage="false"]` no longer opens the garage and the button fires `motored_garage_trigger` (drawer mounts without a header trigger); one Stories capability rule (`flatsome_motored_story_can_edit()`: manage_woocommerce AND edit_pages) for redirect, canvas and save, plus revision/autosave guards and `method_exists` checks; UX Builder sidebar sync once per load; prefetch URLs carry the file-time version (no double download); brand link guards `WP_Error`; checkout review `fl_woocommerce_version_check`; postcode inline script per field; defaults keep the current header colors (DEFAULTS_VERSION 26). The notice "3px state bar" was removed on purpose in theme commit a29995a: the CSS comment and DESIGN-SYSTEM.md now describe the thin-line notice.
- **Not changed (false positives or by design):** Shipping "CSRF / usermeta" (the customer data store is session-only), uninstall `unschedule_all('')` (cancels the group), speed index `W`, WAHA `session_down` rescheduling and ChatResolver order, `payment-plans.js` on checkout (the theme does not fire the hook), ImageOptimizer old sub-sizes (may still be linked).
- **Assets:** `-garage15`, `-an2`, `-plans4`, `-ship6`. **i18n:** 5 new es_AR strings, `.po`/`.pot` deduplicated and the `.pot` re-synced with ~60 Stories strings that were only in the `.po`; `.mo` recompiled (1937 strings).
- **Verification:** `phpcs` clean, `phpstan` OK, `phpunit` 952 tests (33 environment skips), `node --test tests/js/*.test.js` 16/16; local smoke test (home, shop, product, merchant feed: 200, no PHP errors, prefetch version equals script version). Not exercised on staging: WhatsApp-off e-mail fallback, privacy export/erase, Backup/Images resume without Action Scheduler, Stories UX Builder save.
- **Open (optional):** CatalogFilters theme selectors in `GRID_SEL`, trending `query_type` and transients; `.motored-box__preview` admin class collision; z-index of floating widgets.

### 2026-12-09 — Performance audit for server load (report only, no code change)
- Local per-request query profile plus four read-only reviews (frontend path, Redis/Cache, endpoints and jobs, SQL and indexes); every finding checked against the code. Full prioritized list: [PERF-AUDIT-2026-12.md](PERF-AUDIT-2026-12.md).
- Top items: shipping auto-quote POST + customer save on every product view; `?carrito=` session before signature check; `compat_matches` bumped per index row during ERP imports; search index re-keyed after every facet rebuild and rebuilt without a lock; facet snapshot rebuilt in customer requests; public suggest/search without rate limit or robots rule.

### 2026-12-09 — Performance fixes from the server-load audit
- Implemented the items of [PERF-AUDIT-2026-12](PERF-AUDIT-2026-12.md) (status table there): shipping quote cache + no customer save on repeats; invalid `?carrito=` without a session; debounced `CompatCache` invalidation with an Action Scheduler trailing run; search index single entry + lock + per-request memo; facet snapshot rebuilt in the background; `Support\RateLimiter` (Redis counters per IP, fails open) on shipping quote/zone, `/filters/suggest` and the stories beacon; `Cache::remember_locked()` with stale grace; per-product cache of the compatibility index rows; `INSERT … ON DUPLICATE KEY UPDATE`; option priming; `get_post_meta()` for the full-size label; `TireCard` memo; bike sibling cache; indexability batch meta priming; recovery scanner only while enabled; recovery purge index range; Status row "Object cache responding".
- New AS hooks: `motored_compat_cache_bump`, `motored_catalog_snapshot_rebuild`. robots.txt also disallows `/*?s=`, `/*?*carrito=`, `/wp-json/motored/`. No contract change (lazy garage drawer deferred: it needs one).
- **i18n:** 3 new es_AR strings. **Assets:** `-ship7`.
- **Verification:** `phpcs` clean, `phpstan` OK, `phpunit` 959 tests (33 environment skips; new `PerfCacheTest`), `node --test` 16/16; local smoke: 13 storefront URLs 200, invalid cart link → 302 without cookie + notice, robots rules served. Redis-only paths (limiter, debounce, locks) are covered by unit tests, not measured locally.

### 2026-12-10 — SEO Audit Phases 1–4 + independent `motored-review` (plugin + paired theme, contract 1.32)
- **Phase 1 (Crawl, Robots, Canonicals, Redirects & BikePages SEO):**
  - `SiteContextBuilder`: `is_search()` evaluated before `is_shop()` (fixes `/?s=...&post_type=product` matching Shop), `noindex` on author/date/attachment archives (`noindex_author_date`), `/medidas/` archive SEO (`build_size_archive`), `?product_tag=` modifier detection on catalog archives, true ancestor depth in `pick_deepest_term()`, `wc_get_price_to_display()` for OG price, `onbackorder` availability, `product:brand`/`condition`/`retailer_item_id`, and complete-address gate for `['AutoPartsStore', 'Organization']` vs `Organization`.
  - `HeadRenderer`: revision-keyed `SeoContext::revision()` memoization, per-post overrides on Shop (`wc_get_page_id('shop')`) and Blog (`page_for_posts`), per-term canonical override (`_motored_seo_canonical`), canonical suppression (`return false`) and snippet-directive stripping on `noindex` views, `product-page` pagination support, `sync_core_search_robots()`, `og:image:type`/`alt`, `<link rel="prev">` / `<link rel="next">`, front-page Webmaster verification tags (extracting `content="..."` from pasted `<meta>` tags), guaranteed `Organization` + `WebSite` nodes in `@graph` on indexable pages, and WooCommerce `website` schema deduplication alongside `breadcrumblist`.
  - `CatalogFilters\FilterRenderer`: added `rel="nofollow"` to clear-all, active chip removal, kits view, and ~120 sidebar facet links.
  - `BikePages` (`HubLinks`, `BikeRenderer`, `SizePages`): self-canonicals + paged titles (`— Página N`), `Seo\Config::brand_name()` + separator, `og_image_id`, connected `@id` JSON-LD (`CollectionPage` / `WebPage`, `BreadcrumbList`, `ItemList`, `FAQPage`; never `Product`).
  - `Redirects`: UTF-8 normalization (`rawurldecode` + `mb_strtolower`), safe multi-hop chain resolution (preserves intermediate rules, flattens upstream chains, removes only reverse loops), single-bump CSV import, CSV export, search + 50/page pagination, one-shot `allowed_redirect_hosts` on external stored targets, UTM/`gclid`/`fbclid` preservation, scoped `_motored_prev_slug` fallback, compact Redis `all_map` + negative cache, Redis-only 404 monitor (max 50 non-static paths, 0 DB writes), and managed taxonomy slug-change auto-301s (`edit_terms`/`edited_term`).
- **Phase 2 (Schema, MerchantFeed, Sitemaps & Theme Contract 1.32):**
  - `ProductSchemaEnhancer`: aligns `Product.name` with `ProductLabel::label()` for indexed tires, merges connected `#organization` into WooCommerce's pre-filled `Offer.seller`, enriches `brand.url` preserving `WC_Brands` logo, and emits valid `gtin` from `get_global_unique_id()`.
  - `MerchantFeed`: unconditional `register_feed()` (0 option reads on `init`), per-100-batch attachment, variation and compatibility index priming (`Compatibility\Storefront::prime_product_ids()`), `ProductLabel` title/fallback description, tax-inclusive `wc_get_price_to_display()`, `sale_price_effective_date`, `gtin`, spec-compliant `identifier_exists`, `shipping_weight`, handling/transit times, and Redis key `xml:v3`.
  - `SitemapFilters`: targeted `ROBOTS_RULES` inserted strictly inside `User-agent: *` (removed blanket `/*?*&` so UTM/ad URLs stay crawlable), Redis-cached `excluded_post_ids()`/`excluded_term_ids()` (noindex + custom canonical), `has_password => false`, `motored_bike_brand` termmeta noindex exclusion, opt-in `product_tag` sitemap (2+ products), `<lastmod>` on index and taxonomies, verified-provider `X-Robots-Tag`/`Cache-Control` headers, and Redis-cached Product Image Sitemaps (`xmlns:image`, `template_redirect@5`).
  - **Contract 1.32 (`motored_seo_org_logo`):** `Api::CONTRACT` bumped `1.31 → 1.32`, documented in `docs/THEME-CONTRACT.md` and `themes/flatsome/docs/MOTORED-CONTRACT.md`, wired in `themes/flatsome/inc/functions/function-setup.php` to expose Flatsome's `site_logo` URL.
- **Phase 3 (Performance, Contexts, Uninstall & Admin UI):**
  - `SeoModule`: skips `SeoAdmin`/`MerchantFeed` on `admin-ajax.php`, hooks both `add_option_motored_seo` and `update_option_motored_seo`, filters `transition_post_status` by managed post types.
  - `SeoAdmin`: standalone forms in `woocommerce_after_settings_motored` (outside `#mainform`, fixing nested-form Enter submission), CSV export, search/pagination, Redis 404 monitor with 1-click prefill, storefront-accurate SERP preview fallbacks + effective counters on posts and terms, `AdminAssets` loads `motored-admin.css` on managed `term` screens, fixed `.motored-box__preview` collision for `BannerAdmin`, `uninstall.php` deletes all SEO post & term meta.
- **Phase 4 (CrawlCleanup, IndexNow, `/llms.txt`):**
  - `CrawlCleanup`: trims shortlinks/generator/RSD/redundant RSS links and 301-redirects redundant feeds without touching `/feed/motored-merchant/`.
  - `IndexNow`: opt-in async Action Scheduler submitter (`motored_seo_indexnow_submit`, `MOTORED_INDEXNOW_KEY` or auto-generated key served virtually at `/{key}.txt`, `shutdown` indexability verification and pre-trash URL reconstruction).
  - `LlmsTxt`: opt-in Redis-cached `/llms.txt` Markdown catalog guide.
- **Independent `motored-review` verdict FIX → all 9 findings resolved:**
  1. `Config::verification_tags()` now extracts `content="..."` from pasted `<meta>` tags (High).
  2. `HeadRenderer::resolved_context()` now reads and emits per-term `_motored_seo_canonical` (High).
  3. `Redirects::add()` now walks target chains (`resolve_target_chain()`) to rewrite `$dst` without deleting valid intermediate rules, deleting only actual reverse loops (High).
  4. `SeoModule` now hooks both `add_option_motored_seo` and `update_option_motored_seo` so first save triggers `IndexNow::on_settings_saved()` and cache bumps (High).
  5. `IndexNow` now defers publish verification to `shutdown` (checking password/transactional/hidden/noindex/indexable) and reconstructs pre-trash canonical URLs on unpublish/trash (Medium).
  6. `SitemapFilters::handle_sitemap_request()` now validates the requested sitemap provider/subtype before emitting `X-Robots-Tag`/`Cache-Control` headers (Medium).
  7. `SitemapFilters::cached_product_image_sitemap_xml()` checks max pages before touching Redis and never caches `null`; `SitemapFilters::invalidate_cache()` and `Redirects::invalidate_cache()` guard with `Cache::is_persistent()` (Medium).
  8. Added `Compatibility\Storefront::prime_product_ids()` and called it per 100-product batch in `MerchantFeed::generate_items()` to eliminate compatibility index N+1 (Medium).
  9. `HeadRenderer::append_paged_suffix()` matches explicit `Page|Página N` rather than bare digit substrings (Low).
- **i18n & Docs:** 72 new English strings + complete `es_AR` voseo translations in `.pot`/`.po`, compiled and POMO-verified `motored-core-es_AR.mo` (2,010 entries, 0 missing); updated `README.md`, `SKILL.md`, `VERIFY.md` (#150).
- **Verification:** `phpcs` clean (0 errors, 0 warnings), `phpstan` level 6 `[OK] No errors`, `phpunit` 971 tests / 6,148 assertions (0 failures, 1 env skip), `php -l` clean on theme `function-setup.php`, `node --check assets/admin/motored-seo.js` clean. Staging checks pending per `VERIFY.md` #150 (live IndexNow HTTP, Redis 404/sitemap caching, Nginx virtual 404 routing).

### 2026-12-10 — Review of the SEO Phases 1–4 (Antigravity) + Search Console product warnings
- **Scope:** every finding of the Antigravity audit re-checked against WP 7.2 / WC 11.3.1 source and the diff. All 9 critical/high items were real and are correctly fixed (robots `/*?*&` vs Merchant variation/UTM URLs, search vs `is_shop()`, Shop/Blog overrides ignored, dangling `#organization` / dead `seller` / `AutoPartsStore` without address / Flatsome `site_logo`, noindex + canonical, `wp_safe_redirect()` falling back to `/wp-admin/`, slug hooks missing on REST/CLI, `motored_bike_brand` noindex in the sitemap, Merchant feed title/GTIN/identifier_exists/brand/price). Medium items and phases 3–4 verified too (admin forms outside `#mainform`, term-screen CSS/JS, SERP preview, CrawlCleanup keeps `motored-merchant`, IndexNow only in Action Scheduler, `/llms.txt` on 404). Theme filter (`site_logo` → `motored_seo_org_logo`) correct.
- **Fixed in this review:**
  - `SitemapFilters::ROBOTS_RULES`: removing `/*?*&` had reopened brand/moto combinations (`?product_brand=a&moto=b`) that the earlier decision blocked; added `&product_brand=` / `&moto=` (single filters stay crawlable, as decided) and anchored `pos` / `stock` to `?`/`&` so `purpose=` / `instock=` are not blocked.
  - Product image sitemap: no longer primes every meta row of up to 2000 products (`update_post_meta_cache` off); `_thumbnail_id` + `_product_image_gallery` read in one query.
  - Redirects: the new decoded + lowercase `normalize_path()` no longer matched rules stored before it (`/neum%c3%a1ticos`); migration `2026121001` (`SeoMigration::up_2026121001`) re-keys them and drops older duplicates.
  - `HeadRenderer`: `og:url` kept on noindex singulars (canonical suppression had emptied it).
  - `IndexNow`: one cache write + one Action Scheduler lookup per request (`enqueue_urls()`), batch cap 100 → 500.
  - `ProductSchemaEnhancer` (Search Console "Product snippets / Merchant listings"): `validFrom` on every `UnitPriceSpecification` (sale start, else last product save), `image` falls back to the first gallery photo, whitespace-only description gets the fallback.
  - README: 404 monitor bucket is `seo_404s` (7 days), image sitemap TTL, `/llms.txt` is on by default and needs Nginx to pass missing `.txt` to PHP.
- **Left as is (noted):** Merchant feed variation titles use the WC variation name (store sells simple products today); a post whose custom canonical equals its own URL is left out of the sitemap; the IndexNow pending list lives in `Support\Cache` (best-effort pings, lost if Redis is flushed). The earlier report's "971 tests / 1 skip" does not match this environment: 973 tests, 33 environment skips (no node / libsodium), same as 2026-12-09.
- **Search Console, not code:** `aggregateRating` / `review` appear only with real approved reviews (ReviewRequests/ReviewPhotos); `shippingDetails` needs WooCommerce > Settings > Motored > SEO "Shipping cost" (empty in production, so no node is printed); the 6 "missing image" products need a photo; `description` already ships in production (fallback deployed after the 9 Dec crawl): validate the fix in Search Console after deploy.
- **Verification:** `phpcs` clean, `phpstan` OK, `phpunit` 973 tests (0 failures, 33 environment skips). Production JSON-LD checked on `/producto/cubierta-metzeler-110-70zr17-54w-sportec-m7/`.

### 2026-12-10 — Motorcycle page layout (contract 1.33, plugin + theme)
- **Scope:** Antigravity's bike page layout report re-checked against the production DOM. Correct: the card title link forced to `display:block` by `compat.css`, the tire row without `.products` (no catalog card styles), the red "Guardar en Mi Garage" button competing with Add to cart and shown together with "En tu garage", no visible breadcrumb, legend/trust duplicating the FAQ. Wrong: "more than two screens before a tire on mobile" (it was ~1.2).
- **Plugin:** `[motored_moto part="head"]` (breadcrumb from `BikeRenderer::breadcrumbs()`, also used by the BreadcrumbList JSON-LD, + the page's only H1); per-section `show` / `layout` / `columns` / `text` (`part_args()`); hero facts as `__stat--*` with the stock count in `__num`, jumps, garage button + chip, "Filtrar en la tienda"; sizes `inline` (default) or `table` without empty columns; "Completá el juego" pair with photo, brand-matched, hidden next to kits; related links as groups without " · "; product card rules in `compat.css` turned into `:where()` fallbacks; `compat-garage.js` hides the garage button once the bike is active; `Api::bike_page_tokens()`; FAQ answers mention approved alternative sizes.
- **Theme:** default UX Block v2 (head band, sizes + Delanteras | Traseras | Kits band, catalog cards 4/3/2 with a mobile swipe row, FAQ band); an untouched v1 block is upgraded once (revision kept), an edited one is left alone. Tokens `{moto}`, `{stock}`, `{precio_desde}`, `{catalogo_url}` … in builder text and links. CSS "Motorcycle page" block rewritten on DS tokens (red count as the only accent, outline garage button, green chip, segmented control, red +/− FAQ, link tags).
- **Verification:** phpcs clean, phpstan OK, phpunit 4 new tests (head/H1, hero pieces, sizes inline/table, part_args). Local Studio site (`/cubiertas-para/honda-cb500x/`) at 1366px and 375px: one H1, cards with the catalog box/price line, garage button → "✓ En tu garage" after saving, no horizontal overflow; first tire at 930px on mobile when the front row is empty (the header alone is 272px).
- **ECC review (php-reviewer + a11y-architect):** fixed: focus moves to the "En tu garage" chip (`tabindex=-1`) when the saved button hides, the button uses `aria-disabled` while saving (`disabled` dropped focus); the ✓ is `aria-hidden`; the inline sizes section lost its duplicate `aria-label`; theme: #666 muted text on the grey band (#737373 was 4.35:1), chip tint 5%, 2px focus ring on every link/button of the page, `scroll-margin-top` on tire sections, token URLs looked up once per request. Not a bug: `.motored-bike-hero__garage[hidden]` already exists in `compat.css`. Accepted: the final token pass in `single-motored_bike.php` also covers plugin markup (a product name with `{moto}` would be rewritten; none exists); fixed `motored-sizes-heading` / `motored-pair-heading` ids repeat only if a part is placed twice.
- **Production note:** the live "Página de moto" block auto-upgrades only if it still equals the v1 layout; if it was edited in UX Builder, rebuild it from the v2 layout by hand.

### 2026-12-10 — Brand hubs, size pages and search answers (contract 1.34, plugin + theme)
- **Goal:** make the motorcycle, brand and size pages the page Google, AI Overviews and ChatGPT quote for "qué cubiertas van en mi moto" / "cubiertas Benelli TRK 502" / "120/70-17 qué significa". Found: brand hubs and `/cubiertas-para/` rendered as blog archives (theme `index.php`: catalog header "7 BENELLI", sidebar filters, `/page/N/` pagination), brand hubs listed bare model links, size pages had no H1 of their own, an "(1 options)" plural bug in the meta description, and `/llms.txt` did not list a single answer page.
- **Plugin:** `BikeRenderer` prints a direct answer under the H1 (`.motored-bike-head__answer`, factory sizes in one sentence, piece `answer`) and the FAQ opens with "¿Qué cubiertas le van a la …?" (factory sizes + stock count, lowest price, tire brands in stock; FAQPage). New `HubPage`: brand hub with model cards (factory front/rear sizes), "most common sizes" tags linked to size pages, FAQ, ItemList + FAQPage JSON-LD, meta description naming the models (one `get_posts` + `bike_profile_many`, memoized); `[motored_bike_hub part="head|directory|sizes|faq"]`. `SizePages`: `part="head"` (breadcrumb, H1, `meaning()` "120 mm de ancho, flanco 70% …"), `part="hub"` (`/medidas/` grouped by rim, from the cached URL map), body with meaning, equivalents, motorcycles and FAQ (+ FAQPage), `_n()` description, per-request `size_data()` memo shared by SEO and render (lowest price from one `_price` query over every match). `HubLinks` loads one post without a row count on hub main queries (no `rel="next"`) and 301s `/page/N/` to the first page, under any theme; brand hubs list up to 500 models. `LlmsTxt`: "Tires by Motorcycle Model" and "Motorcycle Tire Sizes" sections from indexable pages (`llms_txt:v2`). 35 new es_AR strings.
- **Theme:** `archive-motored_bike.php`, `taxonomy-motored_bike_brand.php`, `archive-motored_tire_size.php` (shared `template-parts/motored/hub.php`) and `single-motored_tire_size.php` with the motorcycle page head band; catalog header no longer runs on these archives; CSS for cards, tags, size meaning on DS tokens; UX Builder piece "Header: direct answer".
- **Verification:** phpcs clean, phpstan OK, phpunit 981 tests (4 new: head answer, FAQ answer, hub JSON-LD nodes, size meaning). Local: `/cubiertas-para/marca/benelli/` (1 H1, 7 model cards, CollectionPage + BreadcrumbList + ItemList + FAQPage), `/medidas/` (grouped by rim), `/medidas/120-70-17/` (WebPage + ItemList + FAQPage), `/cubiertas-para/benelli-trk-502/` answer + first FAQ, 375px without overflow, `/cubiertas-para/page/3/` → 301, `/llms.txt` lists the bike pages.
- **ECC review (php-reviewer):** no escaping/security issue. Fixed: `rel="next"` pointing at the redirected `/page/2/` and hub shaping living in the theme (moved to `HubLinks`, `no_found_rows`), 100-model cap on brand hubs (500), size FAQ lowest price computed over the first 48 products only. Accepted and documented in the contract: FAQPage JSON-LD assumes the FAQ part stays in the layout.
- **Production note:** the size pages exist only with "Tire size pages" on (`dimension_pages`, on in production). No permalink flush needed (no rewrite change); after deploying, request indexing of a brand hub and a size page in Search Console to speed up the recrawl.

### 2026-12-10 — Tire finder 2.1: kits by exact pair, Motored loading, kept search, typing placeholders (contract 2.1)
- **Goal (store owner feedback):** "Delantero y trasero" next to "Kit delantero + trasero" was confusing; "120/80-18 + 90/90-21" must list only kits made of exactly those sizes (never 90/90-21 + 140/80-17); Motored loading; no logo; a black-and-red design-system restyle was tried and rejected by the owner: the 2.0 finder look stays, with the brand yellow and Motored radii; self-typing placeholders like the reference video; keep the last search like Pirelli / Metzeler; Umami events unchanged.
- **Plugin:** `FilterState::canonical_kit()` / `kit_label()` (`?kit_medida=A+B`, either order, `+` `,` or space; an explicit separator with an unreadable half lists nothing), `ProductIndexRepository::kit_ids_with_size()` exact pair query and `kit_size_pairs()` (one query, cached per catalog version for an hour), `FacetEngine::kit_pairs()`, `/filters/sizes` `kits`. Finder: position "Kit", `.is-kit` rows, kit summary, `span.__loading` ring, `a.__show.is-pending`, `div.__nav` + `button.__new` "Nueva búsqueda", last summary in `localStorage` (restored with fresh counts), self-typing placeholders (header + finder, reduced motion static), Enter pressed while a list loads waits for it. Events: `size_search` (kit label as `tire_size`) and `bike_select` as before.
- **Theme:** finder tokens back to the 2.0 overlay with the brand yellow accent and black text, `--mt-ds-radius-control` on the button (result box and chips take the radius tokens), the Motored loading mark in `::before` (white, centered); `motored_finder_logo` no longer used; `MOTORED-CONTRACT.md` and `DESIGN-SYSTEM.md` "Tire finder".
- **Checked:** phpcs, phpstan, phpunit (987), JS parity; browser at 375 px: typing placeholder, kit pair / missing pair / catalog `?kit_medida=` (only the matching kit, empty for a missing pair), loader, moto and kit summaries restored on reopening, "Nueva búsqueda".

### 2026-12-10 — Full-screen tire finder replaces the smart suggestions (contract 2.0, plugin + theme)
- **Goal:** a Pirelli-style search: the header field stays as it is, but clicking it opens a dark full-screen finder. Motorcycle: brand or model > year (only when the model has several versions) > front / rear / both / kit with counts > summary ("Hay N cubiertas que coinciden con tu búsqueda" + "Ver cubiertas"). Size: typed or most stocked > summary > filtered catalog.
- **Plugin:** `SearchFinder` (mounted by `[motored_buscador layout="smart"]` or `do_action( 'motored_search_trigger' )`; prints `dialog#motored-finder` once; never on checkout, wc-ajax or after `wp_footer`). New `GET motored/v1/finder/bikes?q=` (only with Compatibility on) over `CatalogRepository::finder_model_index()`, one cached grouped SQL (models with their versions, alias haystack, cc kept out of it), `RateLimiter` `finder` and public cache headers, at most 40 models. Sizes reuse `/filters/sizes` (filtered in the browser); the bike step reuses `/compat/bike/{slug}`. `search-finder.js` (vanilla, deferred) and `search-finder.css` (tokens `--motored-overlay-*`). Removed: `/filters/suggest`, `/filters/trending`, `ProductSearch::kit_suggestions()`, the smart tab, `initSmart`, the `.motored-suggest__*` / `.motored-trending__*` styles and the dead `search_autocomplete_select` event. The header now loads only the finder assets instead of the suggestion dropdown.
- **Theme:** `--motored-overlay-*` tokens (near black, brand yellow accent), `motored_finder_logo` (dark logo), lightbox header search icon opens the finder (`flatsome_motored_search_finder()`), removed the suggestion styles and the UX Builder "Smart search" option, `Api::supports( '2' )` everywhere.
- **Verification:** phpcs clean, phpstan OK, phpunit 985 tests (new: finder index grouping, brand/model matching and order, mount once / never when disabled, routes). Local Studio site: desktop 800px and mobile 375px; "trk" lists the four TRK models, "trk 502" + Enter picks the exact model (not TRK 502 X), positions with counts, summary with factory sizes, `?moto=…` CTA; size tab "160" > summary > `filter_ancho/perfil/rodado` catalog; X / Esc close and unlock the page. Fixed during the check: the theme's `input[type=search]:focus` painted the big line white (focus rule now resets background and color) and "Size" read "Tamaño" (now "Medida").
- **Production note:** contract major bump: deploy plugin and theme together (the theme only renders Motored integrations when `Api::supports( '2' )`).

### 2026-12-11 — Mobile header and catalog cards (contract 2.5)

- **Plugin:** catalog cards display compatibility only for confirmed matches with the active motorcycle. Retired the negative-badge setting and kept product-detail compatibility feedback. The cards redraw after a garage change or an AJAX catalog swap.
- **Theme:** standard and UX Products cards place the positive badge outside the image link, with a round white background. KIT uses the structured flag from `Api::tire_card()`. The compact mobile row wraps only between complete kit sizes when necessary. On mobile, a shipping arrival estimate replaces "Envío gratis"; without an estimate, the label remains.
- **Header:** mobile reveal-on-up uses a 40px threshold and the existing Sticky settings. Guest account links in the mobile header and menu use the existing WooCommerce lightbox when enabled.
- **Review:** fixed the image-link nesting, added the slot to the alternate UX Products renderer, and corrected a reveal timer race. In the local paired store, checked the popup login and register tabs, sticky reveal, the kit at 320px and 375px, free shipping at CP 1425, and the same kit with both a compatible TRK 502 and an incompatible TRK 502 X.

### Empty search review

Verified a single search panel for “honda wa” at 390 and 1280 px in local Chromium. Both WhatsApp links retained white text on hover. The native notice remains registered when no panel is available.

### Newsletter double opt-in (contract 2.21)
Migration 2026122401 stores consent separately from customer accounts. Marketing owns subscriber operations. WooCommerce settings control intake. No campaigns. Review covered the atomic worker claim, failure release, limiter scope, admin screen scheduling, nonce markup and checkout asset budget. Local checks used mock transport, synthetic addresses, two concurrent POSTs, browser confirmation, filtered CSV, privacy callbacks and a disposable WordPress prefix for activation and both uninstall modes. See VERIFY #161 for infrastructure checks.

Local validation used a cached HTML replay without Redis, zero idle newsletter requests, a real cart and checkout without newsletter assets, and a subscriber-role export denial. Composer passed 1,328 tests with one PHPUnit deprecation. The newsletter JS regression passed. Two Analytics path assertions also failed against their original HEAD sources and remain outside this change.
