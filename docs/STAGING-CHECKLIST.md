# Staging checklist (manual, real WordPress)

Environment: staging clone with WooCommerce, Flatsome fork, Mercado Pago (Checkout Pro), Redis, WAHA.
Tick each item; record failures in `PROJECT.md` (Review log).

**Local evidence, 2026-12-12:** [fixture, matrix and restore results](LOCAL-VERIFY-2026-12.md).
Staging boxes remain independent. In WP 7.2, `off` is the non-autoloading value
observed for options saved with `autoload=false`; interpret legacy `no` checks
by semantics, not by an exact string comparison. Recheck the SQL budgets before release.

## Analytics / Umami

Use an isolated Website ID and an online-gateway sandbox. Keep the production ID unset in this environment.

- [ ] Check the installed Umami version, JavaScript content type, endpoint, TLS/CORS, acknowledgement,
  browser before-send behavior and Events/Revenue screens. Exercise unavailable and blocked tracker flows.
- [ ] Check one pageview per navigation; toggle Commerce and Analytics settings independently. Spot-check home,
  brand, category, simple/variable/out-of-stock product, search with/without results, cart and checkout. Verify
  product and BikePage selections, completed AJAX filters, Compatibility, Shipping and available contact.
- [ ] Exercise guest and authenticated customer sessions, every excluded role, DNT, GPC, manual opt-out,
  preview, UX Builder and admin. Repeat with warm shared-cache HTML, disabling and re-enabling the module.
  Check for per-pageview eligibility requests, accidental tracking of excluded users and sensitive payloads.
- [ ] Exercise add, remove, quantity and coupon success/failure. Check traditional, mini-cart and AJAX flows,
  search privacy and the checkout storefront paths actually in use.
- [ ] With HPOS on/off, verify classic checkout and exercise the Store API hooks separately. Create a pending
  order, confirm payment asynchronously, replay the webhook and refresh confirmation. Test transfer, COD,
  manual payment, cancellation, multiple line items, and partial and total refunds.
- [ ] Race workers for the same order and attempt. Simulate explicit 429, timeout, 4xx, invalid acknowledgement,
  and a process kill during send. Verify sales continue, no ambiguous send is repeated and logs contain only
  categorical failures.
- [ ] Measure TTFB, LCP, INP, CLS, SQL, assets, bytes, requests and events/session with Analytics
  on/off under comparable conditions. Check warm/cold cache, CDN bypass, Redis outage and script optimization.

## Activation
- [ ] Activates without notices; `debug.log` clean (WP_DEBUG + WP_DEBUG_LOG on).
- [ ] Deactivate WooCommerce: admin notice appears in es_AR and nothing else initializes.
- [ ] `wp_options`: `motored_general` exists with autoload `no`.

## Performance (Query Monitor)
- [ ] Home, shop, category, product, cart: 0 queries, 0 HTTP calls, 0 scripts/styles from motored-core.
- [ ] Only `motored-core.php`, `Autoloader.php`, `Plugin.php` (+ `Support/Context.php`) are included on public pages.
- [ ] Checkout (classic, Flatsome): at most 1 deferred vanilla script <3 KB (none expected in stage 1).
- [ ] wp-admin outside WC settings: no motored assets/queries beyond `admin_init` migration check (no-op).

## Object cache
- [ ] Redis ON: Status shows "Persistent object cache: Yes"; settings save/load fine.
- [ ] Redis OFF / `wp redis flush` / service stopped: site and settings work identically.
- [ ] No object-cache drop-in: same behavior; Status shows "No".

## HPOS
- [ ] HPOS ON and OFF: no incompatibility warning for Motored Core in WC > Settings > Advanced > Features.
- [ ] Cart/Checkout Blocks compatibility declared (same screen).

## Settings
- [ ] WC > Settings > Motored: sections in order (… Estado, Avanzado last); the default section is the first one.
- [ ] Avanzado as shop manager: hidden in the menu, direct URL shows the error notice, no save; as administrator it works (VERIFY #87).
- [ ] Avanzado: toggle "Delete data on uninstall", change "Log level", save, reload: values persist; `autoload` = `no`.
- [ ] Status: values correct; no Save button.
- [ ] Non-admin (shop manager vs customer) access follows `manage_woocommerce`.

## Locale
- [ ] es_AR: every visible string is translated; voseo in the descriptions.
- [ ] No translation notices ("_load_textdomain_just_in_time") in `debug.log`.

## Uninstall
- [ ] With the option OFF: deleting the plugin leaves data. With ON: `motored_*` options/transients are gone.

## WAHA / WhatsApp (Motored > WhatsApp)
- [ ] Section renders; constants lock the matching fields; saving keeps values (`autoload` = `no`).
- [ ] "Test connection" shows the session status; wrong key shows "API key was rejected"; http URL is refused.
- [ ] "Send test message" delivers to a real number in 3 formats (011 15..., +54 9 11..., 0351 15...).
- [ ] Enqueue from `wp eval`: job in Scheduled Actions (group `motored-core`), jitter 3-15 s, `motored_waha_result` fires.
- [ ] Stop the WAHA session: retries (60 s/300 s), breaker pauses, Status shows "Paused ... until"; logs have no phone/text.
- [ ] API key (VERIFY #88-#89): as administrator save a key (field empty afterwards, "Clave guardada"), replace it, save with the field empty (kept), delete with/without the checkbox; view-source never shows the key; change the URL host -> key deleted + warning; `user:pass@` URL rejected; constant defined -> read-only "definida en wp-config.php"; changed salt -> "Ilegible" + "Volvé a ingresar la clave"; shop manager sees no URL/key rows; WooCommerce > Status > Logs has the audit lines (user id) and never the key.
- [ ] Public pages / checkout: 0 extra queries, requests, assets with the module active.

## OrderNotifications (Motored > Messages)
- [ ] Section "Mensajes" renders the 5 customer events, manual-order toggle, variable lists, and "Restaurar texto predeterminado" buttons; saving persists (`autoload` = `no`).
- [ ] Place checkout order -> `on-hold` / `processing` -> WhatsApp arrives with plain total, <=5 items (+ `y N más`), working guest `order_url`; private note `WhatsApp enviado: ...` appears.
- [ ] Order without valid phone -> single private note, no send; status changed before job runs -> skipped; manual admin order skipped unless enabled.
- [ ] Customer note added -> WhatsApp arrives with `{customer_note}`; private note does not trigger customer WhatsApp.
- [ ] Mercado Pago Checkout Pro (approved, offline ticket, abandoned `pending`) triggers expected events and logs `wc-api`/REST webhook behavior.

## OrderTracking (Motored > Seguimiento)
- [ ] Section lists no carriers by default; add one with `{code}` URL: saved (autoload `no`); a template without `{code}` is dropped.
- [ ] Order edit (HPOS on and off): Tracking box in the side column; save code: reload keeps it; link preview opens; http manual link is rejected.
- [ ] New code: ONE WhatsApp (test mode) and ONE e-mail, private notes without phone/text; save again unchanged: nothing; change the code: both again.
- [ ] Completed order whose message carried the code: no dedicated WhatsApp/e-mail; manual order and order without phone/e-mail: skipped with a note.
- [ ] Customer order page and processing/completed e-mails show carrier, code and button (classic and block theme); switch off "Show to the customer": hidden. VERIFY #90-#92.

## Recovery (stage 4)
- [ ] Activation creates both tables with indexes; Scheduled Actions has `motored_recovery_cleanup` (daily, group `motored-core`).
- [ ] Checkout (classic): one deferred script < 3 KB, nothing else; typing e-mail/phone creates ONE row; cart content equals the server cart.
- [ ] Order-received and every other public page: no script, 0 extra queries/requests from Motored.
- [ ] Capture endpoint: <= 3 queries (Query Monitor); bad nonce 403; > 6 hits/min per session 429.
- [ ] Logged-in customer with phone: add/change/remove item writes once per 5 min; nothing on page views.
- [ ] Placing an order (classic and Blocks) marks the row `converted` and logs `order_created`.
- [ ] WooCommerce > Carritos abandonados: filters, search, sort, pagination, summary (cached 5 min), detail (stock/unavailable), note, delete single/bulk.
- [ ] Tools > Export/Erase personal data works by e-mail. Uninstall with delete option drops tables and the job.

## Recovery part C (unpaid orders)
- [ ] Card/Mercado Pago pending, rejected and abandoned payments, transfer and cash (on-hold): one `type=order` row per order (filter Type = Order); cart row of the same session converted, not duplicated.
- [ ] Pending/failed: WhatsApp ~30 min, e-mail ~24 h; on-hold: WhatsApp ~24 h, no second step. Text differs per case and from the immediate "en espera" notice.
- [ ] Pay before the first step (also with a late IPN): nothing is sent; row `converted`. Pay after a message: row `recovered`, order meta set, event logged.
- [ ] `{pay_url}`: pending/failed open "Pay for order"; on-hold shows payment instructions; open it with a Mercado Pago order.
- [ ] Let an order time out (cancelled): step 2 follows the fallback (restore link / expire); cancel manually: sequence stops; trash: nothing is sent.
- [ ] Each send adds a private order note without phone/text; detail screen shows order link, status, payment method, total and latest notes; manual actions work.
- [ ] WooCommerce > Settings > Emails lists "Pending payment reminder (Motored)"; HTML and plain render with the pay button.
- [ ] Query Monitor: status events and checkout add <= 2 queries from Motored, no HTTP.

## Review fixes (2026-11-18)
- [ ] Opt-out link: GET shows "¿Querés dejar de recibir…" with a button; only the POST suppresses. A link preview/scanner opening it changes nothing.
- [ ] Recovery link from step 1 still works after step 2 is sent and after flushing the object cache.
- [ ] Deactivate the plugin: no pending `motored_*` actions in Scheduled Actions; reactivate: scan/cleanup are back.

## Review photos
- [ ] WooCommerce > Settings > Motored > Reseñas: enable, limits saved (`motored_review_photos`, autoload no).
- [ ] Product page: one deferred script (< 2 KB) and the field "Agregar fotos (opcional)"; other pages: none (Network + Query Monitor).
- [ ] Review with 3 photos as guest and logged in; 4th photo / over 5 MB / SVG / GIF are blocked in the browser and ignored by the server.
- [ ] Stored photos: <= 1600 px, no EXIF/GPS, random names, attached to the product; spam-marked review gets none.
- [ ] Approved review shows thumbnails (new tab); pending review does not; layout OK in every theme of the matrix.
- [ ] Delete the review: photos removed from the Media Library; privacy eraser removes them by e-mail.

## Photo gallery (InstallGallery)
- [ ] Product edit screen: box "Fotos de colocación" in the side column (`media-views` loaded cleanly, no JS console errors on add/upload); add 3 photos, reorder with `←`/`→`, edit captions (motorcycle), remove one, Update: 2 stay in the saved order; Quick Edit price afterwards keeps `_motored_install_photos` intact.
- [ ] Settings > Motored > Reseñas > Galería de fotos: test placements (`before_tabs` default, `after_tabs`, `tab`, `shortcode`), toggle show/include reviews, confirm `motored_install_gallery` `autoload=no`, and click "Sincronizar ahora" to backfill existing approved review photos into `_motored_review_gallery`.
- [ ] Product page with photos: ONE gallery in the configured placement with `install-gallery.css` and `install-gallery.js` (`defer`, ~3 KB); filter pills ("Todas", "Colocaciones", "Reseñas") reveal hidden thumbnails lazily; a product without photos renders nothing with 0 extra queries / 0 assets (Query Monitor + Network).
- [ ] Gallery strip: at desktop and 375 px, test content that fits and overflows; arrows appear only for overflow and disable at each end. Switch filters, reveal a gallery in a previously hidden tab, and resize its container without resizing the window; arrows update and all thumbnails remain reachable.
- [ ] Dialog lightbox & theme isolation: clicking a strip thumbnail or `+N` opens the native `<dialog>` centered over backdrop (never opening Flatsome Magnific Popup or theme lightbox); image loads `large` (never full original), star rating shows for reviews, arrows / Esc / swipe navigate, "Ver reseña" opens/scrolls to `#reviews` tab, and JS-disabled opens the photo directly.
- [ ] Review with photos: approve it, its photos join the gallery (with rating) without page-view rebuilds; unapprove/spam/trash/delete: they leave; pending review: hidden.
- [ ] New review photos: `ImageProcessor::process_upload()` stores stripped WebP (when supported) or JPEG/PNG with only `thumbnail`, `medium`, `large` sub-sizes in uploads.
- [ ] Shortcode `[motored_install_gallery]` inside a block-theme or page-builder product template prints the gallery once.

## Image optimizer (ImageOptimizer)
- [ ] Motored > Imágenes & Motored > Estado show the active server editor (`GD` or `Imagick`), WebP support status, Media Library pending/optimized counts, and cumulative MB saved; `motored_image_optimizer` has `autoload=no`.
- [ ] Public storefront pages add **0** hooks, queries, and assets from `ImageOptimizerModule`.
- [ ] Enable upload optimization and upload a large photo with EXIF metadata: longest side scales to `max_side`, quality drops to configured `quality`, EXIF/GPS strips when enabled, and WebP sub-sizes generate for JPEG (PNG only if `convert_png_webp` enabled).
- [ ] Run **Escanear sin modificar (prueba)** (dry-run scan): finishes through Action Scheduler `motored_image_opt_batch` (or sync resume) with byte stats and 0 modified files.
- [ ] Run **Optimizar imágenes pendientes** with `bulk_webp_subsizes` OFF (ERP-safe default): file sizes decrease on disk while attachment URLs/filenames remain identical; resume and cancel buttons behave cleanly, and re-running skips `_motored_img_opt` items.

## Review requests
- [ ] Settings > Motored > Reseñas: enable, status, days, store URL, max products saved (`motored_review_requests`, autoload no); ReviewPhotos fields still there.
- [ ] Complete an order: one Scheduled Action (`motored_waha_send`, kind `review_request`, low); order meta `_motored_review_req` set; complete again: no second action.
- [ ] Delay 1 day on staging: message arrives inside the window, lists only unreviewed products, links open the reviews section, opt-out works.
- [ ] Refunded/cancelled/trashed before the send, suppressed number, all products reviewed: skipped, no message.
- [ ] Order > "Review request" box: "Send now" queues a message; private notes carry no phone or text.

## VERIFY.md
- [ ] Work through every `unverified`/`partial` row; update statuses.

## Theme matrix (the plugin must not depend on the theme)
Repeat the rows below on each theme; the result must be identical. Storefront = classic (shortcode checkout, PHP
templates); Twenty Twenty-Five = block theme (Blocks checkout, block comments); Flatsome = third-party theme with
its own templates.

| Check | Storefront (classic) | Twenty Twenty-Five (blocks) | Flatsome |
|---|---|---|---|
| Checkout capture: e-mail/phone/name typed, autofilled and prefilled (logged in) produce one capture POST ~1.5 s later; row appears in Abandoned carts; no console errors | [ ] | [ ] (Blocks checkout) | [ ] |
| Review photos: exactly one field in the review form; 3 photos upload; thumbnails once per approved review; nothing on other pages | [ ] | [ ] | [ ] |
| Opt-out and recovery pages: neutral standalone page, POST confirms, invalid link 400; recovery link redirects to checkout with the cart restored | [ ] | [ ] | [ ] |
| E-mails: abandoned-cart and pending-payment HTML + plain render with WooCommerce header/footer; override in `theme/woocommerce/emails/motored-*.php` is picked up | [ ] | [ ] | [ ] |
| Network: public pages load no Motored asset except the checkout script and the product-page review script | [ ] | [ ] | [ ] |

## Launch safety (WhatsApp switch)
- [ ] Fresh install: Status shows "Off"; a status change sends nothing and leaves the note "envío desactivado".
- [ ] Switch on: Status "Test mode (N)"; only a listed number receives messages; others get the note "modo de prueba".
- [ ] Test mode off: real customers receive; Status shows "Real". Recovery is off until enabled.

## Payment plans (Motored > Planes de pago)
- [ ] Default OFF; enable: products show "6 cuotas sin interés de $X" + "Ver todos los medios de pago" (single, shop, category; shortcode on a block theme); out-of-stock / no price: nothing.
- [ ] Dialog: discounts show "$total (X% OFF)", surcharges only installment + total; variable product updates on variation change and resets.
- [ ] Query Monitor: pages without a link load no script/dialog; the one script is < 3 KB `defer`; no HTTP.
- [ ] Classic checkout with Mercado Pago Checkout Pro: selector visible only for that gateway, fee row (negative/positive, untaxed), totals after coupon and tax; place the order: `_motored_plan_*` meta on the order (HPOS on/off).
- [ ] Pay an unpaid order from its link: same plan/fee. Blocks checkout: no selector, no fee (documented).
- [ ] MP settings with discount/commission/low max installments: warning in the section.

## Payment plans x Mercado Pago sandbox (part B)
Prerequisites: MP plugin 8.11.1, sandbox credentials, Checkout Pro enabled, plugin discount/commission = 0, installments >= 12; in the MP account confirm "cuotas sin interés" up to 12 is active; "Cuotas sin Tarjeta" (`consumer_credits`) is off in the account/plugin.
- [ ] Motored > Status: "Integración con Mercado Pago: OK (plugin 8.11.1)".
- [ ] Cash plan: Checkout Pro offers no credit/debit card (account money, transfer, cash only); the order total in MP = order total.
- [ ] "Cuotas sin Tarjeta" is not offered in any plan (VERIFY #86: real id, MP accepts the exclusion?).
- [ ] Plan 3: account money and 1, 2 or 3 installments; NEVER 6 or more.
- [ ] Plan 9: account money and installments up to 9 (1, 2, 3, 6, 9 as MP offers).
- [ ] Preference value: sum of items = order total (coupon + tax + shipping + plan fee); the preference shows no extra discount/commission.
- [ ] Pending order paid later from its link: same plan limit, same total.
- [ ] Fail closed: break the plan meta of a pending order, press pay: error message in es_AR, NO preference in MP, private note, log without personal data.
- [ ] Approved payment: order meta `Mercado Pago - <id> - installments` <= plan max; reconcile leaves state `ok`. Forced mismatch: on-hold, note, admin e-mail, nothing cancelled or refunded.
- [ ] Update the MP plugin: Status shows "Revisar integración"; repeat the cash/3/9 checks.

## Admin spacing (Motored tab)
- [ ] Planes de pago: columns aligned, "Efectivo / transferencia" not cut, checkboxes centered; at ~700 px the table scrolls sideways.
- [ ] Mensajes: a box per event with spacing, full-width textarea, variables list separated from it.
- [ ] Recuperación (steps), WhatsApp (tests), Estado: spacing and alignment consistent; the CSS file is requested only on the Motored tab.

## Compatibility + Mi Garage (Motored > Compatibilidad & Productos > Compatibilidad)

- [ ] Auto-fill: edit each detected field on unit tires and kits, select rows, and confirm the saved sheet matches the edited values. Existing tire attributes and kit sheets must remain untouched, including when a product changes after preview. Check that a running batch cannot be replaced or cancelled during processing and resumes after a retry.

- [ ] With a motorcycle selected, switch between rear and kits from both the compatibility bar and the position facet. Confirm the sidebar opens for the selected position, both controls clear it, and other catalog filters survive. Verify legacy single-position and conflicting links, mobile Apply, browser history, and the native multi-select position filter without a motorcycle.

- [ ] Garage drawer: open from the desktop header and mobile menu, close with Escape or the close button, and verify focus returns to the opener. Expand the picker and check that the first brands request starts on interaction. Verify saved motorcycles, factory sizes, switching, undo, linked tire results, and account refresh. Confirm the original link works with JavaScript disabled and at checkout.
- [ ] Settings > Compatibilidad: enable off by default; buttons 1 (Install global attributes) and 2 (Seed fixed terms) register all 12 attributes (`pa_posicion` has 4 terms including `Delantero / Trasero`, `pa_indice-velocidad` in ETRTO order, `pa_medida-*` sorted by `name`); `product_brand` detected.
- [ ] Productos > Compatibilidad: CRUD Brands, Models (with aliases), Versions (year range + `0` present, overlap blocked, immutable slug), Fitments, Sizes (`4.10-18` keeps zero), Directed equivalences (with "Create inverse too"), Invalid sizes report.
- [ ] JSON Import/Export: Export downloads `schema_version: 1` JSON; Dry-Run reports new/updated/unchanged/rejected/suspicious/overlaps; batches > 50 queue via `motored_compat_import`; imported versions default to `draft` and ignore AI constraints unless checked.
- [ ] ERP-safe sync: saving a tire updates `motored_compat_product_index`; updating price/stock alone writes 0 rows (Query Monitor). Kit products keep `Ancho/Perfil/Rodado` and per-axle load/speed empty; single tires only auto-fill empty dimensions when enabled.
- [ ] Storefront & Tabs (Storefront, Block theme, Flatsome): `[motored_compat_selector]` cascades Brand -> Model -> Year (+ Version only if multiple); `?moto=` + `&pos=` filter shop/archive & Product Collection, set `noindex`, keep clean product URLs; cards & product page render badges with 0 REST calls when browsing; single product shows `Descripción` -> `Información técnica` (with `Medida completa`) -> `Compatibilidad` (lazy-loaded on open, hidden on non-tires); My Account > `Mi Garage` saves/merges/switches/removes bikes and clears `localStorage` on logout. VERIFY #93–#103.

## Catalog Filters & Search (Motored > Filtros)
- [ ] Settings > Filtros: disabled by default at launch; enabling activates `[motored_buscador]`, `[motored_filtros]`, classic widget `Motored: Filtros de catálogo`, `?oferta=1` and `/filters/*` REST endpoints; optional `accent_color` applies `--motored-accent`.
- [ ] Zero overhead on non-filter pages: blog/checkout/institutional pages load 0 queries, 0 `catalog-filters.css`, 0 `catalog-search.js`, 0 `catalog-filters.js` (Query Monitor).
- [ ] `[motored_buscador layout="tabs"]` & `layout="split"`: Moto tab reuses Compatibility endpoints and saves to Mi Garage; Medida tab cascades Ancho/Perfil/Rodado in any order from versioned `localStorage` JSON (0 REST per click), disables Perfil (`— sin perfil`) for imperial widths (`4.10-18`), allows rim-only search (`Rodado 17`).
- [ ] Tire finder (2.0): clicking the header search opens the dark full-screen finder; "trk" lists Benelli TRK models, a model with several versions asks the year, then front / rear / both / kit with counts, and "Ver cubiertas" saves the bike in Mi Garage and opens `?moto=…&pos=…`; the size tab lists sizes for "120" and opens the filtered catalog; Esc / X close it; nothing loads on checkout. 2.1: the size tab with "120/80-18 + 90/90-21" lists only that kit pair (never 90/90-21 + 140/80-17) and opens `?kit_medida=90/90-21+120/80-18` with only those kits; reopening the finder shows the last summary ("Nueva búsqueda" clears it); both placeholders type themselves; the loading mark shows on a slow connection; no yellow anywhere.
- [ ] Sidebar `[motored_filtros]` / `Motored: Filtros de catálogo` widget (desktop + mobile off-canvas drawer): active chips with `×` (including `?moto=`), 11 collapsible sections with exact disjunctive counts (kits excluded from Ancho/Perfil/Rodado/Carga/Velocidad; speed sorted in ETRTO order), real `<a>` links work with JS disabled, desktop batches clicks (~700 ms), mobile (`< 768px`) shows `"Aplicar filtros"`.
- [ ] Upgraded Compatibility product tab & `[motored_compat_list]`: SSR HTML grouped by brand in 2 columns (collapsed to 6 brands), heading `"Motos compatibles con {medida}"`, instant alias search, Mi Garage highlight client-side, cap at 120 items with on-demand REST hydration. VERIFY #104–#109.

## Storefront review fixes (2026-11-20) — Compatibility + Mi Garage + Filtros
Run on a classic theme (Flatsome or a fork) AND a block theme; see `docs/REVIEW-FRONTEND-COMPAT.md`.
- [ ] `?moto=` of a bike without tires: bar with factory sizes, empty message and "Quitar filtro" (VERIFY #116). Position buttons without tires are hidden.
- [ ] Tire that fits front AND rear of a bike (e.g. 2.75-18): Compatibility tab says "Delantero / Trasero", never "Kit completo"; a kit product says "Kit completo".
- [ ] Active bike that does NOT fit: product banner says "No coincide con tu …" with factory sizes (never "Elegí tu moto"); the tab line agrees. Turning `show_incompatible_badge` off hides only the red badges on shop cards.
- [ ] Compatibility tab with > 120 bikes: "Ver todas" keeps the same wording/order, toggles "Ver menos"; with the network offline shows the error + "Reintentar"; searching "cb 500" finds "CB500F".
- [ ] Mi Garage: add 6 bikes with max 5 → "Mi Garage estaba lleno, así que se quitó …"; remove → "… eliminada. Deshacer" restores it; two open tabs stay in sync; logout clears local data.
- [ ] Shop without `?moto=` and an active bike: "Tu moto: … Ver solo las cubiertas que le quedan" (off with `garage_cta = no`); with `?moto=` the bar lists the other saved bikes.
- [ ] `?moto=` results: OEM sizes first unless the shopper picks a sorting (`oem_first_sort`).
- [ ] Block theme: badges under prices, bar above the Product Collection, banner once on the block single product (VERIFY #115).
- [ ] Home search: no REST request until a panel is visible (Network tab); size selects show counts; tabs work with arrow keys; the finder works with ↑/↓/Enter/Esc and a screen reader announces the count; typing "120/70-17" + Enter in the size tab goes straight to the size filter.
- [ ] Sidebar filters: ticking options does not reload; "Aplicar filtros (N)" applies all; counts match the grid on a parent category, a brand archive and a search.
- [ ] Accent color setting changes buttons/borders (was ignored before); keyboard focus is visible on tabs, filters, chips and selector.
- [ ] With `analytics_events = yes` and GTM: `motored_moto_select`, `motored_filter_apply`, `motored_suggest_click`, `motored_size_search`, `motored_garage_cta` reach `dataLayer` without personal data.

## InstallGallery + ImageOptimizer review (2026-11-20)
- [ ] Product with photos on a block theme: placement "above tabs" and "below tabs" print the gallery once (VERIFY #122); Flatsome (or the fork) and Storefront unchanged.
- [ ] Approve a review with a photo while the page cache and Redis are on: the product page shows the photo without a manual purge (VERIFY #121).
- [ ] Empty the spam with hundreds of comments: no slowdown (Query Monitor on the cron/admin request: no `get_comments` per deleted comment).
- [ ] View source of a product with gallery photos: `alt` uses the Media Library alt text, else the caption, else "<producto> — foto de cliente"; thumbnails have `srcset` + `sizes`.
- [ ] Keyboard: Tab to a thumbnail, Enter opens the viewer, arrows navigate, Esc closes and focus returns to the thumbnail; Ctrl/middle click opens the image in a new tab.
- [ ] ImageOptimizer with "Convert new JPEG sub-sizes to WebP" ON: run "Optimize pending images" on JPEGs → every file keeps its `.jpg` URL AND is still a real JPEG (`file` command / response `Content-Type`).
- [ ] Bulk run with `bulk_resize` OFF (default): a 2400 px banner keeps 2400 px; ON: it becomes `max_side`.
- [ ] Cancel a running bulk job: it stays "cancelada" (no new Action Scheduler action appears afterwards).
- [ ] Large originals: each `motored_image_opt_batch` action finishes in < 30 s (Action Scheduler log); the job still completes.

## Motorcycle Pages, Core SEO & Demand Capture (2026-11-24)
- [ ] Single product with `?moto=<slug>`: `<meta name="robots">` stays indexable (`S0-2`); `compat.css` loads in `<head>` and non-tire products skip `compat.css` / `compat-garage.js` (`P1-2` / `P1-3`).
- [ ] Product banner when other axle has 0 stock: shows `"Todavía no tenemos delantera/trasera..."` + `"Avisame cuando llegue"` trigger instead of a dead-end link (`B1`).
- [ ] Compatibility tab on a product page: every compatible motorcycle renders as a clickable link to its `/cubiertas-para/{brand}-{model}-{year}/` page (`S1-3`).
- [ ] CatalogFilters `replace_native_layered_nav` ON: Woo native layered navigation widgets are unregistered and `[motored_filtros]` is the single facet system (`Decision 5`).
- [ ] Motorcycle CPT pages (`/cubiertas-para/` archive, `/cubiertas-para/marca/{brand}/` hub, `/cubiertas-para/{slug}/` single): 1 `<h1>`, conversion sections, `Completá el juego`, FAQ matching `FAQPage` JSON-LD, `index,follow` ONLY when stock >= `index_min_products`, `noindex,follow` when empty, included/excluded accordingly in `/wp-sitemap.xml` (`VERIFY #124–#128`).
- [ ] Publishing/updating/renaming/deleting a motorcycle in `Productos > Compatibilidad` syncs `motored_bike` posts in background via Action Scheduler without wiping manual title/SEO overrides, and registers 301 redirects on slug changes.
- [ ] Guest `[motored_mi_garage]` shortcode: guests can list, switch active and remove bikes from `localStorage` with a login CTA (`B5`).
- [ ] Demand capture (`POST /motored/v1/compat/notify`): guest submission stores row in `motored_bike_demand`, appears in `Productos > Compatibilidad > Demanda`, exports CSV safely, and works with Tools > Export/Erase personal data (`VERIFY #129`).

## Shipping (Motored > Envíos, WooCommerce > Ajustes > Envío)
- [ ] Each zone method modal shows "Plazo de entrega (Motored)", "Beneficio (Motored)" and, on flat rate, "Gratis desde (Motored)"; values persist after saving (VERIFY #139).
- [ ] Product page: the "Calculá el envío" button appears below Agregar al carrito and opens "Envío y retiro"; 1425 → CABA options; B1900ABC → La Plata zone; 7600 → Buenos Aires; 12 → validation error; a postcode without zone → "Todavía no hacemos envíos…". With a postcode the button shows the best option ("Envío gratis · Te llega hoy") and "Cambiar" inside the dialog asks for another postcode. The green arrival pill touches no other text (desktop and mobile).
- [ ] A product under the threshold shows the cost and "Gratis comprando desde $150.000"; over it, "Gratis". Cart + product over the threshold counts too.
- [ ] The postcode is remembered on the next product page and the cart opens with "Enviar a … 1425"; checkout with a full CPA matches the same zone.
- [ ] Cart/checkout labels show the delivery time, benefit and hint; with "Ocultar envíos pagos cuando hay uno gratis" the paid flat rate disappears when free applies; the order shows "Entrega: …" in admin, e-mail and My Account.
- [ ] Page cache/CDN does not cache `?wc-ajax=motored_shipping_quote`; pages without the box load no shipping asset.
- [ ] Header "Enviar a": 1425 in the dialog → header, side menu and product box show "CP 1425 · CABA"; reload keeps it (localStorage); "Quitar código postal" clears it.
- [ ] "Usar mi ubicación actual" (HTTPS only): the browser asks permission, the postcode is filled from OpenStreetMap; denying shows "No pudimos encontrar tu ubicación".
- [ ] Method with "Días de entrega" 0 and "Hora de corte" 13:00: before 13 h "Te llega hoy", after 13 h "Te llega mañana", Friday afternoon "Te llega el lunes" (store timezone).
- [ ] Cards in home, catalog and the product price show "Envío gratis · Te llega …" only when the price reaches the zone's free delivery.
- [ ] A zone with a benefit shows the floating notice with the configured link; closing it keeps it closed for that postcode.
- [ ] Cart: choose Flex, go to checkout → still selected (billing postcode follows the quoted one for guests); back to the cart → still selected; "Cambiar código postal" reloads the cart with the new zone. Logged-in customer with a saved billing address keeps theirs.
- [ ] Checkout loads no shipping asset.

## Share this cart (CartLink)
- [ ] Build a cart (simple + variable product, a coupon), as guest and as shop manager: "Compartir este carrito" shows below "Finalizar compra" and opens the dialog; changing a quantity updates the link; no cart-link asset loads outside the cart page.
- [ ] "Copiar" copies the link (HTTPS, also on iPhone/Android); "Enviar por WhatsApp" opens wa.me with "¡Hola! Te comparto este carrito listo para comprar: …".
- [ ] In a private window the link opens the cart with the same products, quantities, variation and coupon, notice "Tu carrito está listo…", and the URL loses `?carrito=`; reloading does not duplicate lines.
- [ ] Changing a number in the link → "Este link de carrito no es válido…", cart untouched. An out-of-stock product → notice, the rest is added.
- [ ] Page cache/CDN never caches `?carrito=` responses.

## Backups (Motored > Backups)
- [ ] As administrator: the section shows; as shop manager it is not listed and `admin-post.php?action=motored_backup_full` answers 403.
- [ ] "Create full backup": progress moves (listing files → copying the database → compressing) with the page refreshed and with nobody on the admin (WP-Cron / server cron), and ends with the archive in the list. Same for "my content".
- [ ] Download it; `tar -tzf` (or 7-Zip / Windows Explorer) lists `database.sql`, `motored-backup.json`, `RESTORE.txt` (in Spanish) and `wordpress/…` or `wp-content/…`; no `cache/`, `upgrade/`, `object-cache.php`, `uploads/wc-logs/`, backup folder.
- [ ] Import `database.sql` into an empty MySQL 8 / MariaDB database (`mysql -u … < database.sql`): no errors; row counts of `wp_posts`, `wp_postmeta`, `wp_wc_orders`, `wp_options` match production.
- [ ] Restore the full archive on XAMPP and the "my content" archive on a fresh EasyPanel WordPress (README restore guide, including `wp search-replace`): the store opens, products, orders and logins work.
- [ ] Opening `https://<site>/wp-content/motored-backups-<token>/<archive>` directly is refused (403 on Apache). On nginx define `MOTORED_BACKUP_DIR` outside the web root and check the archives land there.
- [ ] Kill PHP during a big backup (or stop the AS runner): after 10 minutes "Resume" continues and the archive still opens; "Cancel" removes `work-*`.
- [ ] Keep = 2: the third backup of a type deletes the oldest of that type only.
- [ ] Storefront with Query Monitor: no `Motored\Core\Modules\Backup` class loaded, 0 extra queries.

## Tiendanube → WooCommerce redirects (2026-12-04)
- [ ] `wp motored seo import-redirects docs/seo/tiendanube-redirects.csv --dry-run` (or WooCommerce > Ajustes > Motored > SEO > Importar CSV): 413 rules, failures only for paths that are already live pages (loops) or categories with another name; fix those lines and import.
- [ ] `curl -sI https://motored.com.ar/productos/<old-slug>/` → 301 to `https://motored.ar/productos/<old-slug>/` (EasyPanel) → 301 to the WooCommerce product; no third hop, no 404.
- [ ] `/productos/`, `/neumatico/`, `/combos/`, `/mi-moto/…`, `/cuenta/` land on shop / category / My Account.
- [ ] Product and shop pages show one `BreadcrumbList` in the Rich Results Test.
- [ ] Search Console: add `motored.ar`, "Change of address" from `motored.com.ar`, submit `https://motored.ar/wp-sitemap.xml`; keep the EasyPanel redirect and the domain for at least a year.

## Invoicing (DNI / CUIT, factura A) (2026-12-09)
- [ ] Checkout shows "DNI o CUIT" under the name (floating label like the other fields), "Necesito factura A" and, only when ticked, "Razón social".
- [ ] Invalid values are rejected: "1234", CUIT with a wrong last digit; factura A with a DNI or without razón social.
- [ ] Place an order with a DNI and one with factura A (CUIT + razón social): the order screen billing column shows DNI/CUIT and "Factura A"; the new-order e-mail and the order received page show them.
- [ ] Logged-in customer: the next checkout comes prefilled.
- [ ] WooCommerce > Settings > Motored > Facturación: turning "Pedir DNI o CUIT" off removes the field; "Obligatorio" off makes it optional.

## Google sign-in (Motored > Ingreso con Google)
- [ ] Setup: in Google Cloud the OAuth client ("Web application") lists exactly `https://motored.ar/wp-json/motored-core/v1/google/callback`; the "URL de callback" row in the settings shows the same URL. Paste the Client ID, then the Client Secret (it is never shown again), tick "Activar".
- [ ] Easypanel/proxy: the site URL is https and `is_ssl()` or `wp_is_using_https()` is true (cookie `__Secure-motored_google_oauth` in DevTools during the flow); a REST-blocking security plugin is not on.
- [ ] New customer: account lightbox "¿Sos nuevo?" > "Registrate con Google": account created (name + billing name filled), WooCommerce welcome e-mail arrives, notice "¡Bienvenido! Tu cuenta se creó con Google.", Umami `sign_up` (method google).
- [ ] Existing customer with the same e-mail: "Continuar con Google" logs into that account and links it ("Cuenta vinculada con Google" in Mi cuenta > Detalles); a customer without paid orders gets the password rotated, a paying customer keeps it; Umami `login`.
- [ ] Admin / shop manager / editor e-mail: blocked with "Esta cuenta tiene que ingresar con su contraseña…", no login.
- [ ] Checkout as a guest with items in the cart: "Comprá más rápido" card > Google > back on checkout, logged in, cart intact, name/e-mail prefilled.
- [ ] Invalid/expired state: open `/wp-json/motored-core/v1/google/callback?state=x&code=y` directly → back to Mi cuenta with "El ingreso con Google tardó demasiado…"; waiting >10 min on Google's screen gives the same.
- [ ] Cancel on Google's account chooser → back to the page you came from with "Cancelaste el ingreso con Google…".
- [ ] Mobile (320–414 px): account lightbox shows the Google button full width above "o con tu email"; checkout card readable; no horizontal scroll.
- [ ] Mi cuenta > Detalles de la cuenta: "Desvincular Google" removes the link (notice), and the next Google login links again.
- [ ] WooCommerce > Status > Logs, source `motored-google-login`: only result codes and user IDs, never code/token/secret/e-mail.

## Admin experience (Motored > Experiencia administrativa)
- [ ] After installing/updating the plugin, the admin looks exactly as before (master switch off by default).
- [ ] The "Menú lateral" list shows "Portfolio" (declared by the theme, ticked) and "UX Blocks" (detected, not ticked);
      with another theme active, Portfolio disappears from the list and nothing breaks.
- [ ] Tick only "Activar experiencia administrativa Motored", save: Entradas, Comentarios and Portfolio leave the menu;
      WooCommerce, Productos, Pagos, Analytics, Marketing, Páginas, Medios, UX Blocks, Historias, Mercado Pago, Apariencia,
      Plugins, Usuarios, Herramientas and Ajustes stay.
- [ ] Hidden screens still open from their URL (`edit.php`, `edit-comments.php`, `edit.php?post_type=featured_item`);
      no post, comment or portfolio item disappeared (compare counts with WP-CLI before/after).
- [ ] Productos > Valoraciones lists, approves, replies and trashes reviews; a new review from the storefront arrives.
- [ ] Orders (HPOS list and edit), products (create, edit, stock), coupons, customers, Analytics and Pagos work normally.
- [ ] `Organización del menú administrativo`: an existing Phase 1 setup stays in `Original` after update; choose
      `Comercial` explicitly and confirm only catalogued items are grouped/reordered, existing native separators move
      to group boundaries without creating new menu entries, and
      unknown plugin menus are still present. In `Personalizada`, change a known item's group/order/title, save, reload,
      and confirm the menu still opens the same native screen with unchanged capability checks.
- [ ] Return to `Original`: native order is restored but each `hide_menu_*` selection remains unchanged. Restore
      organization defaults without using the global restore; then verify Dashboard/toolbar settings still persist.
- [ ] Legacy "Simplificar escritorio" resolves to `Simplificado`; WordPress welcome/news/quick draft/at a glance/activity
      gone, WooCommerce and Site Health stay. `Original` restores those boxes without changing the side menu.
- [ ] With the standalone MU policy installed, verify the fixed current-month dashboard, no settings/restore controls
      even for administrators, and the temporary 30-day best sellers against Analytics > Products. Check the policy
      survives replacing the core ZIP. Run editable settings tests only without the policy on an isolated copy.
- [ ] Select `Motored` explicitly. Save/reload all seven switches and the preset. Check desktop, folded menu, 375px,
      keyboard access, accessible daily table, empty results, refunds, Analytics disabled/backfilling, and invalid
      dates. Change the period and verify current counts remain independent. Compare the same status/date settings in
      Analytics; ticket here includes refunds. Test stock thresholds, independent variations and backorders.
- [ ] In both storage modes verify order status links, individual edit permissions and review links with administrator,
      Shop Manager and a noncommercial account. Confirm no overview CSS or data on unrelated screens. Check cold and
      warm query counts on a representative catalog. Enter in a custom title must save settings, never reset them.
- [ ] "Personalizar barra de administración": in the admin no WordPress logo, comments or "Entrada" under "+ Nuevo"
      ("+ Nuevo" opens a new product); updates, Visitar tienda, profile and Cerrar sesión stay; the storefront toolbar unchanged.
- [ ] Hide WooCommerce: "Experiencia administrativa" appears under Escritorio and opens the section; open Pedidos and
      Analytics by URL and check the browser console and active-menu state (VERIFY #156). Repeat with HPOS both enabled
      and disabled in isolated local/staging copies only; do not toggle production HPOS.
- [ ] Shop manager: no "Experiencia administrativa" section in Motored, direct URL shows the denied notice, restore POST 403.
- [ ] "Restaurar administración original" without the confirmation box: nothing changes; with it: the native admin is
      back and other Motored sections keep their values. Deactivating motored-core also restores everything.
- [ ] Query Monitor on an admin page with the module on: no extra query beyond the primed options, no Motored asset
      outside the Motored screens; the storefront has no new query or asset.

### Newsletter (#161)
- Use an isolated mailbox and blocked external recipients. Verify the sender, es_AR content, preserved fragments, one scheduled delivery and a pending record before explicit POST.
- Exercise duplicate POSTs, expired links, cancellation while disabled, new consent and 30-day cleanup. Test a failed mail transport followed by a controlled resend.
- Verify trusted proxy address restoration and no request-body logging. Compare cached and uncached footer submissions with cold and warm Redis. Bypass all wc-ajax requests and purge HTML after changing the switch.
- Check both checkout types, keyboard navigation, 390px, admin permissions and exports. Test destructive uninstall only in an isolated installation.
