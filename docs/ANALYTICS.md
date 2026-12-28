# Analytics with self-hosted Umami

## Set up

1. In EasyPanel, check the exact image tag/version running Umami. The integration uses the public collector
   and the official tracker with `data-before-send` (available from **2.18.0**). Test the exact installed
   version before enabling collection. Native performance metrics require **3.2.0+** for this integration.
2. In Umami, create a website for the storefront; copy its Website ID. Use a separate Umami website for
   staging. Do not reuse the production ID in local automated checks. The public Website ID is not a token
   or credential; no Umami password, API key or `APP_SECRET` belongs in WordPress.
3. In **WooCommerce → Ajustes → Motored → Analítica**, set the HTTPS collection base URL and Website ID.
   If your install serves the tracker at a custom path, set the custom script URL on the same origin.
   Use an HTTPS origin you administer; the official script executes on the storefront. Configure the exact
   storefront domains. Leave non-production collection and performance disabled until you verify their use.
4. Enable the collector and the measurement groups you need. Use the manual diagnostic to check that the
   tracker is served as JavaScript. It does not prove that the Website ID exists, that CORS/proxying allows
   collection, or that the deployed version honors the configuration. Verify these in the separate staging
   website by testing a browser pageview and a completed WooCommerce test transaction.
5. Remove any hardcoded Umami script for the same site from WordPress code snippets, CDN injections or tag
   managers. No network collector for Umami, GA or GTM was found in the versioned store code before
   implementation. Compatibility already had optional `window.dataLayer` instrumentation; it is separate
   from the Umami integration. Check production settings and edge configuration for any other injection.

### Cache and privacy

- Bypass the HTML cache for **all** authenticated WordPress cookies, WC cart/session states and transactional
  pages, as WooCommerce requires. Do not let authenticated responses populate the guest cache. In particular
  verify `wordpress_logged_in_*`, `wp_woocommerce_session_*`, `woocommerce_items_in_cart` and
  `woocommerce_cart_hash`, and exclude Cart, Checkout and My Account, AJAX and Store API from HTML caching.
- Purge storefront page caches/CDN HTML when the tracker configuration, role rules or consent integration
  changes. Do not cache request-specific consent/opt-out HTML as a shared guest response. If the CMP makes
  server-side decisions by cookie, configure that cookie for bypass/variation as appropriate. Do not combine
  or reorder the local bridge and external tracker with JS optimization. The collector is optional; disabling
  it must never change the commercial UI or its business decisions.
- Do not put personal data in public permalink slugs, campaign values, or product/bike catalog fields.
  Only explicitly selected commercial dimensions are collected. Campaign labels should be short public
  identifiers. Never use email addresses, phone numbers or customer IDs as campaign labels.
- Operational server events carry `attribution=unattributed`. They do not submit a buyer IP, user agent, order
  key, cookie, user ID, or persistent distinct ID. Umami still observes the worker connection and may show a
  synthetic server visit; exclude `/analytics/transactions` when analyzing human navigation where possible.
  Browser blockers and privacy controls can also reduce the number of observed events. The absence of a
  client event is not proof that the commercial action did not occur.
- WordPress's safe HTTP API, certificate verification and no redirects protect requests to the configured
  origin. Keep the server-side Umami origin under trusted DNS and deny private-network egress at the
  infrastructure layer. The read-only diagnostic sends a small script request only when explicitly triggered.

## Reports and dashboards

Use **Resumen → Páginas → URL** (and the page title column) to inspect traffic by validated catalog context:
the collector receives canonical paths plus deterministic, allowlisted commercial query parameters only
(`moto`, `pos`, `kit_medida`, `filter_*`, `product_brand`, `oferta`, `stock`, `orderby`, `paged`), e.g.:
- `/tienda/` — `Tienda | Motored`
- `/tienda/?filter_ancho=150&filter_perfil=70&filter_rodado=17` — `Cubiertas 150/70-17 | Motored`
- `/tienda/?kit_medida=150/70-17` — `Kits de cubiertas 150/70-17 | Motored`
- `/tienda/?moto=benelli-302s-2021&pos=kit` — `Kits de cubiertas para Benelli 302S 2021+ | Motored`

Unknown, sensitive (`email`, `phone`, `token`, etc.) and raw free-text search queries are never appended to the URL or title.
`/search` always reports a masked path and generic title.

Use **Eventos → Propiedades** (`Websites → your site → Events → Properties`) to inspect searches and catalog dimensions:
`view_item_list`, `result_count` and `compatibility_search` include `catalog_type` (`shop|category|brand|size|kit|moto|search`),
normalized `tire_size`, validated `moto`, `position` (`front|rear|kit`), `brand`, active `facets`, `page` and real total
`results_count` (not just the cards on the current page). Keep separate views for search intent (`search`, `size_search`,
`search_suggestion_select`) versus final rendered catalog pages (`Resumen → Páginas → URL`, `view_item_list`, `result_count`).
For traffic acquisition use the UTM insight for campaigns that passed the store's privacy policy. Every analysis should use
the same time zone and date range.

| Question | Native starting point |
|---|---|
| Visits and interest | Overview and Sessions for visitors and navigation. Compare `view_item`, `add_to_cart` and `begin_checkout` in Events. |
| Confirmed purchases and gross receipts | In **Revenue**, use server `purchase` events on `/analytics/transactions` (with real `revenue`, segmented by ISO currency such as **ARS**). Do **not** mix browser and server `purchase` counts: when both record the same order, the raw `purchase` event count can show 2 events per order. Compare revenue-bearing server `purchase` events with WooCommerce, allowing for exclusions, queue latency, and delivery failures. |
| Ticket médio | Divide Revenue by the count of revenue-bearing server `purchase` events (on `/analytics/transactions`) for the same currency and period. Exclude zero-value orders and non-monetary browser `purchase` events. Use an export if your UI cannot filter the denominator. |
| Products, stock, brands and measurements | Compare Properties for `view_item`, `view_out_of_stock`, `add_to_cart` and `purchase_item`: product, SKU, brand and `tire_size`. An event count is not a count of units. Sum `quantity` by SKU in an export for units sold. |
| Motorcycles and coverage | Compare Compatibility search/result events (`compatibility_search`, `compatibility_check`, `moto_select`), Mi Garage (`garage_open`, `garage_add`, `garage_switch`, `garage_remove`, `garage_cta`), `stock_notification_request` (with `moto`), and BikePages (`bike_page_view`, `bike_page_product_select`). Browser interactions do not prove conversions. |
| Searches and filtering | Compare `search`, `search_no_results` (both include PII-scrubbed `search_term` and `tire_size` when applicable), `size_search` (with `tire_size`; `kind` `size|rim|kit` and, for kits, `kit_sizes` such as `120/80-18 + 90/90-21`), `finder_open` (`tab` `moto|size`), `search_suggestion_select` (tire finder picks: `source` `finder`, typed `search_term`, `type` includes `garage` and `brand`), `moto_select` (`source`, and `position` `front|rear|kit` from the finder), `search_no_results` (also `source` and, in the finder, `moto`), `search_intent` (`moto`, `size`, `kit`, `brand`, `usage`, `text`: what the text asked for), `usage` (`dual` = mixtas / doble propósito / doble terreno, `knobby` = con tacos), `moto` (version slug the text named) and `bike_suggestions` (motorcycles offered on the search page) on `search` / `search_no_results`; the finder sends `search` once its list stayed on screen 1.2 s (`results_count`, `tab`) and `search_abandon` (`search_term`, `tab`, `results_count`, `search_intent`, `usage`) when it closes with typed text and nothing chosen, which lists what customers looked for and did not follow; and filter events (`filter_apply`, `filter_add`/`filter_remove` with public slug `value`, `catalog_sort`, `catalog_paginate`, `result_count`). Separate the entry points with `source`: `finder` (full-screen tire finder), `search` (home "search by size" box) and `search_page` (server-side `search` / `search_no_results` on the product search results page); separate size, rim and kit searches with `size_search.kind`. |
| Shipping | Compare `shipping_location_set` (`destination_region`, `has_delivery`, `has_free_shipping`, `has_pickup`, `source`), `shipping_location_clear`, quote request/success (`options_count`, `has_free_shipping`, `has_pickup`)/unavailable/error, and `shipping_method_select`. Do not infer conversion by shipping cost without a valid join. |
| Stories / Reels | Compare `story_open` (`source`: `bar`, `shortcode`, `fab`; `stories_count`), `story_view` (`story_id`, `media_type`, `author_type`, `position`, `pinned`, `first_view`), `story_close` (`viewed_count`, `completed` = watched to the last story), `story_cta_click` (`link_type` `product`/`custom`, `product_id`) and `story_upload` (`media_type`, `success`). Group: Modules. Story IDs are internal references (match them in Stories / Reels admin); captions, author names and files are never sent. The admin view counter is separate (one count per browser, stored in WordPress). |
| Account sign-in | Compare `login` and `sign_up` (property `method` = `google`; group Modules). They fire once on the page a customer lands on after "Continue with Google" (My Account or checkout); a reload of that URL can repeat them. Email, Google id and name are never sent. |
| Sales assistance | Compare `whatsapp_click`, `phone_click` and payment-options events by page/product dimensions when present. These are indications of interest. |
| Refunds | Use `refund` and `refund_value`, segmented by currency. Join or aggregate exported data as needed. In the current Umami source the Revenue writer requires a positive amount; refunds do not subtract from native Revenue. |

Inspect the installed UI before relying on an analysis. Counts by property value do not automatically yield
quantity sums, a cross-event join, SKU-level revenue or cohorts. To compute high interest/low conversion by
SKU, net sales by currency, product-level line value or refund reconciliation, use an authorized export/API
workflow, or WooCommerce itself. Do not add whole-order `revenue` and item values together.

### Funnels

Go to **Insights → Funnel → Add funnel**, choose **Triggered event** for each step, set a window such as
60 minutes, and leave strict order off where available. Use the stage names with observed data:

| Funnel | Steps | Interpretation |
|---|---|---|
| Main | `view_item` → `add_to_cart` → `begin_checkout` → `purchase` | Closed in the buyer's browser session by the non-monetary `purchase` emitted once on `/checkout/order-received`. |
| Compatibility | `compatibility_search` → `compatibility_product_select` → `view_item` → `add_to_cart` → `purchase` | Visitor-side funnel closed by the browser `purchase` on `/checkout/order-received`. |
| BikePage | `bike_page_view` → `bike_page_product_select` → `view_item` → `add_to_cart` → `purchase` | Visitor-side funnel closed by the browser `purchase` on `/checkout/order-received`. |
| Contact | `view_item` → `whatsapp_click` | Visit-to-contact-intent rate when both steps are recorded. |
| Shipping | `shipping_quote_request` → `shipping_quote_success` → `shipping_method_select` → `purchase` | Visitor-side funnel closed by the browser `purchase` on `/checkout/order-received`. |

### Separating funnel purchases from revenue purchases

Each paid checkout order can emit two complementary `purchase` events linked by the same opaque `transaction_ref`:

1. **Browser `purchase` (URL `/checkout/order-received`) — for Funnels:** fired once per paid order via `woocommerce_thankyou` (guarded by `_motored_analytics_browser_purchase`) inside the buyer's real browser session. It carries order metadata (`transaction_ref`, `currency`, `items_count`, `total_quantity`, `payment_method`, `shipping_method`) and **no monetary values** (`revenue`, `order_value`, `shipping_value`, `discount_value`, `tax_value` are stripped in both PHP and the browser schema). It never fires for pending orders, `cod` orders still in `processing`, non-checkout orders, test orders, or opted-out visitors.
2. **Server `purchase` (URL `/analytics/transactions`) — for Revenue and late settlements:** sent by Action Scheduler with real monetary fields and `attribution=unattributed`. Orders that are paid later without the buyer returning to `order-received` (for example bank transfers or delayed gateway confirmations) are recorded only here, so they appear in **Events / Revenue** rather than in the browser funnel.

Because both sources use the event name `purchase`, the raw count of `purchase` events in Umami **Events** can appear twice for an order that passes through both the thank-you page and the server worker. Read **funnels** from the browser session event (`/checkout/order-received`) and **revenue / ticket médio** from the server event (`/analytics/transactions`). Never add whole-order `revenue` and `purchase_item` values together. This integration does not call `identify()` or forward session tokens.

## Versioned references

- [Tracker configuration](https://docs.umami.is/docs/tracker-configuration), [tracker functions and limits](https://docs.umami.is/docs/tracker-functions#event-data-limits),
  [track events](https://docs.umami.is/docs/track-events), [event data](https://docs.umami.is/docs/event-data).
- [Sending stats](https://docs.umami.is/docs/api/sending-stats), [server-side events](https://docs.umami.is/docs/guides/send-server-side-events),
  [Umami 2.18.1 collector source](https://github.com/umami-software/umami/blob/v2.18.1/src/app/api/send/route.ts),
  [current collector and validation source](https://github.com/umami-software/umami/tree/master/src/app/api/send).
- [Revenue](https://docs.umami.is/docs/revenue), [current revenue write condition](https://github.com/umami-software/umami/blob/master/src/queries/sql/events/saveEvent.ts),
  [Funnel](https://docs.umami.is/docs/funnel), [Performance](https://docs.umami.is/docs/performance).

## Implementation and validation

The runtime is in [`src/Modules/Analytics`](../src/Modules/Analytics/README.md),
[`src/Integration/Umami.php`](../src/Integration/Umami.php) and
[`assets/js/analytics.js`](../assets/js/analytics.js). `src/Plugin.php` adds the module to the
existing lifecycle. Existing CatalogFilters, Catalog Search, Compatibility, Mi Garage, PaymentPlans,
Shipping and CartLink scripts emit the scoped semantic signals. CartLink's PHP restore hook covers
the successful redirect path. No theme changes or new WordPress analytics tables are required.

Local characterization used WordPress Studio, WooCommerce 11.3.1 and Flatsome with Chromium. A
request-scoped test override isolated configuration and suppressed external calls; all collector
traffic was intercepted. On one comparable run at 1440px:

| Page | SQL before → with tracking | JS requests before → with tracking | TTFB, ms | LCP, ms | CLS |
|---|---:|---:|---:|---:|---:|
| Home | 84 → 84 | 19 → 21 | 608 → 416 | 1,212 → 600 | 0 → 0 |
| Shop | 131 → 131 | 30 → 32 | 706 → 659 | 1,020 → 944 | 0.0003 → 0.0039 |
| Product | 135 → 135 | 29 → 31 | 546 → 784 | 720 → 1,136 | 0.0164 → 0.0164 |

SQL measurements exclude the module option read because the fixture overrides that one option.
On a cold object cache an absent/persisted non-autoloaded module option can add one read; review
warm and cold query traces independently. One request for the local bridge and one for the
external tracker were added; the fixture observed one collection for home and two for shop and product
when the corresponding event group was enabled. These timings are single-run local observations with
intercepted external assets, not a field benchmark or proof of a timing improvement/regression.
No representative INP or production traffic measurements were taken.

Pinned upstream tracker scripts 2.18.1 and 3.2.0 both produced the scrubbed pageview and product
event in Chromium; 3.2.0 also produced a native performance submission without another pageview.
DNT/GPC header exclusions, browser opt-out and early queue behavior were checked independently.
Local integration verified a no-result search, form add to cart, cart and checkout entry, role simulation
and continued storefront rendering with the tracker blocked at 375px. Validate real authenticated cookies,
staged operational flows, cache/CDN, gateways, worker concurrency and HPOS variants before relying on the
deployment. See [staging checklist](STAGING-CHECKLIST.md#analytics--umami).
