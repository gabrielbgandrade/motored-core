# Module: Analytics

## Purpose

Use the official self-hosted Umami collector to measure storefront activity and confirmed WooCommerce
transactions. The module is optional; WooCommerce remains the source of truth for every order and refund.

## Public contracts

Within Motored Core, publish an approved browser event with `Events::publish( $name, $properties )` in
PHP or a `document` `CustomEvent( 'motored-analytics', { detail: { name, data } } )` in a storefront
module after its action succeeds. PHP and the browser reject unknown events and properties. WordPress
integrations may return `false` from `motored_analytics_consent` to opt a request out. This hook cannot
override other exclusions. The theme has no new analytics dependency.

## Data model

- `motored_analytics`: non-autoloaded settings option. No analytics database table, pageviews or click
  history in WordPress.
- A bounded short-lived WooCommerce session buffer can hand successful cart events to the browser;
  Analytics does not start a new WooCommerce session to observe non-commerce visitors.
- `motored_analytics_transaction` belongs to the existing `motored-core` Action Scheduler group and
  carries internal order/line/refund IDs and counters only. Order grants and delivery state use WooCommerce
  metadata CRUD with `_motored_analytics_` keys. No keys, emails, contacts, session hashes, gateway
  responses or cookie values are copied into this state.
- The options table supplies an atomic attempt claim independent of Redis. Operational errors use a single
  short-lived categorical status; it does not contain the raw HTTP response.

## Configuration keys

See `Settings::DEFAULTS` for runtime defaults and [operations](../../../docs/ANALYTICS.md).
`enabled` is off by default; `base_url`, `website_id`, `script_url` and `domains` are public tracker
settings. `pageviews`, `custom_events`, `ecommerce`, `revenue`, `search`, `filters`, `contact`,
`performance` and `modules` select the signals to collect. `excluded_roles`, `nonproduction`,
`respect_dnt`, `respect_gpc` and `preserve_utm` control scope/privacy. `diagnostics` enables the manual
check and exposes safely categorized results. The settings section requires an administrator.

**Staff browsers (`StaffBrowser`):** a login (wp-login.php or My Account) or a wp-admin visit by an
`excluded_roles` user sets the manual opt-out cookie `motored_analytics_privacy=off` for a year, so that
browser stays out of pageviews, events, checkout and transactions also while logged out (excluded roles are
only known with a session). It runs even with analytics off, reads no option once the browser is marked and
never touches storefront requests. To measure that browser again, delete the cookie and `umami.disabled`.

**Google sign-in events:** `login` and `sign_up` (`method` = `google`, group `modules`, browser transport) are queued with
`Events::publish()` by `GoogleLogin\ResultNotice` on `template_redirect` when the landing URL carries the module's result
code, and reach the page through the normal bridge drain. They only travel on private documents (the customer is
logged in), never carry identity data.

## Main flows

- HTML: WordPress decides which requests can load the bridge. Its official tracker is initialized
  asynchronously, with bounded preparation of early browser events, one native-format pageview,
  and the official before-send transformation. There is no background polling.
- Browser signals are observations: an attempted WhatsApp click does not imply a conversation, and
  neither a cart click nor an order-confirmation page implies a payment.
- Checkout captures an eligibility grant only for commerce-origin orders. The worker validates the
  settings, destination fingerprint and eligibility again. Browser scripts never post purchases to
  a public WordPress endpoint.
- A paid checkout order that reaches `order-received` emits one **non-monetary** browser `purchase`
  via `woocommerce_thankyou` (masked URL `/checkout/order-received`, deduplicated with
  `_motored_analytics_browser_purchase`) inside the buyer's session so Umami funnels can link
  `view_item` → `add_to_cart` → `begin_checkout` → `purchase`. Revenue and monetary fields are
  stripped from the browser schema and from `Events::publish()`; `purchase_item`, `refund`,
  `order_created` and `order_cancelled` remain server-only.
- A paid order emits one order-level server `purchase` on `/analytics/transactions` (with real
  revenue and `attribution=unattributed`, covering late settlements outside `order-received` too).
  Each distinct WooCommerce line is eligible for a separate `purchase_item`. Use `transaction_ref`
  to associate browser/server purchases, lines and refunds with the order without exporting an order
  number. Line events are queued only after the server purchase is acknowledged and are rebuilt from
  the snapshot frozen at `woocommerce_payment_complete` (live order data when an order was settled by
  a manual status change). Any non-2xx answer other than a 4xx rejection, including every 429, is
  ambiguous and never resent: the API has no documented idempotency key.
- Because both browser and server use the `purchase` event name, raw `purchase` counts in Umami Events
  can appear twice per order. Read funnels from the browser event (`/checkout/order-received`) and
  revenue from the server event (`/analytics/transactions`).

## Revenue and refunds

`revenue` is WooCommerce's order total as recognized at delivery, including fees, shipping and taxes,
after discounts, before later refunds. `order_value` has the same amount and, like every amount, is sent
only while revenue collection is on; `shipping_value`,
`discount_value`, and `tax_value` use native WooCommerce subtotals. Line `item_value` is the post-discount
line total before tax, and `unit_price` divides that line total by quantity. Item events never have
`revenue`. `refund_value` is the positive size of an individual refund, deduplicated by refund ID
internally. Umami's native gross Revenue is not adjusted after a refund.

## Hooks and filters used

See `AnalyticsModule::register`, `WooCommerce::register`, `Modules::register` and
`Transactions::register` for the exact callbacks, priorities and hook argument counts. WordPress
observes the queried document in `wp`, the tracker uses `wp_enqueue_scripts` and
`wp_print_footer_scripts`, and the manual status is rendered through the WooCommerce settings API.
Read [verification status](../../../docs/VERIFY.md) before claiming live coverage.

## Performance and security notes

No sync external HTTP in customer requests, no script or collection when off, no loop SQL for individual
impressions, no browser request to authorize every pageview, and no pageview cron. Caches must bypass
logged-in and commerce-session pages and be purged on settings changes. See the [cache contract](../../../docs/ANALYTICS.md#cache-and-privacy).
The script and collector follow an administrator-configured HTTPS origin; the manual diagnostic
requires a capability and nonce. WordPress safe HTTP does not follow redirects. Never store or report
unredacted errors or full query strings. This public collection API is not cryptographic proof of revenue.

## How to test

Run `composer check` and `node --test tests/js/analytics.test.js`. HTTP fixtures must not use a production
Website ID. See [staging checklist](../../../docs/STAGING-CHECKLIST.md#analytics--umami) for coverage
outside the unit harness, including gateway status changes, caching, WooCommerce storage modes and
the installed Umami server.

## Known limitations

No durable buyer-session binding on the supported public Umami API: delayed server transactions are
unattributed and do not join the browser funnel unless the buyer visits `order-received` after payment.
A valid acknowledgement confirms collection, not external financial truth. Transport and gateway state
are intentionally fail-closed. Signals blocked at the browser are lost. The existing Core-wide Cart
and Checkout Blocks compatibility declaration is unchanged.

## Changelog

- 2026-12-28 — Emit a one-time non-monetary browser `purchase` on `order-received` (`/checkout/order-received`,
  deduplicated with `_motored_analytics_browser_purchase`) so Umami funnels connect to buyer sessions while
  keeping revenue exclusively on server `/analytics/transactions` events. Replace the bot-flagged server
  User-Agent in `Integration\Umami` with a standard browser User-Agent while keeping `{"beep":"boop"}`
  classified as `rejected` without automatic resends.
- Unreleased — Add opt-in Umami integration. Fix: `purchase` without a payment snapshot and every
  `purchase_item` were never delivered; `order_value` is now monetary-only.
- Unreleased — Wire missing browser bridge listeners (`select_item`, `compatibility_product_select`,
  `bike_page_product_select`, `select_variation`, `whatsapp_click`, `phone_click`, and immediate AJAX
  `add_to_cart` fragments), add bounded `sessionStorage` navigation handoff, emit dynamic `Vary` headers
  for better full-page cache hit ratio, clean up option locks on write failure, pass validated grant host
  to Umami, and enrich Mi Garage, Shipping, CatalogFilters, and header tire finder instrumentation.
- Unreleased — Stories / Reels events (`story_open`, `story_view`, `story_close`, `story_cta_click`, `story_upload`, group Modules) emitted by `stories.js` through the browser bridge; no free text.
- 2026-12-14 — What shoppers look for: `search` and `search_no_results` gain `search_intent` (`moto|size|kit|brand|usage|text`),
  `usage` (`dual` = mixtas / doble propósito, `knobby` = con tacos), `moto` (the version slug the text named),
  `bike_suggestions` (motorcycles offered on the search page) and `tab`; the finder now sends `search` once a list stayed
  on screen 1.2 s (with `results_count`), and the new `search_abandon` when it closes with typed text and nothing chosen;
  `search_suggestion_select` gains `usage` (type `usage` for the riding style row).
- Unreleased — Search events can be told apart: `size_search` gains `source`, `kind` (`size|rim|kit`) and `kit_sizes`;
  `moto_select` gains `position`; `search`/`search_no_results` gain `source` (`search_page`), `search_no_results` also `moto`;
  new `finder_open` (`tab`); `search_suggestion_select` `type` also `garage` and `brand`.
