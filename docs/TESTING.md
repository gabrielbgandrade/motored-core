# Testing

Run `composer test` (PHPUnit 10/11 + Brain Monkey + Mockery). No WordPress is loaded; WordPress
functions are stubbed per test. `tests/stubs/object-cache.php` provides in-memory `wp_cache_*` with
the real by-reference `$found` signature (Brain Monkey cannot propagate by-ref args).

## Covered
- `Autoloader`: class -> file mapping, foreign namespaces ignored.
- `Options`: option naming, defaults overlay, memoization, `autoload=false` on update/ensure.
- `Cache`: versioned keys, `false` values, `bump()`, wipe/outage behavior, `remember`, `add` lock,
  `incr`/`counter`, transient fallback (TTL never 0).
- `Logger`: phone/e-mail masks, threshold logic, `source` passed to `WC_Logger`.
- `SmtpMailer`: missing/empty `MOTORED_SMTP_PASS` registers no hooks; a present constant configures
  PHPMailer (Hostinger 465/SSL then 587/TLS), forces From `Motored <ventas@motored.com.ar>`, and logs
  send failures with masked addresses and without the password.
- `Context`: each signal, early REST/`wc-ajax` detection, memoization.
- `Migrations`: ordering, idempotence, skip applied, stop on failure/exception, lock release, no I/O when empty.
- `Db`: table naming/validation. `SectionRegistry`: ordering and validation.
- `Plugin`: nothing registered without WooCommerce; only approved modules registered; admin-only hooks;
  idempotent boot; text domain path; activation creates option without autoload.

- `Waha` module: `WahaClient` (success, 401, timeout, invalid JSON, https rule), `Phone` (Argentine formats),
  `Sender` (rate limit, backoff, breaker, null handler, IDs-only args), `WahaModule` contexts.
- `OrderNotifications` module: `Renderer` (placeholders, <=5 items + "y N más", plain `wc_price`, empty text),
  `EventMap` (status -> event, send-time match, admin new order transitions), `Notifier` (idempotency, early exit when
  disabled, skip manual orders/invalid phone/status change, billing country code, private result notes),
  `OrderNotificationsModule` contexts.

- `Recovery`: payload/phone validation, status derivation, snapshot from a cart array, retention window, history cleaning/formatting,
  capture rate limit, `Repository::where()` (filters, LIKE escaping), schema statements, per-context hook registration.

- Recovery part C: status -> case mapping, per-case delays/texts/default sequences, cart -> order conversion without a second row/sequence, paid attribution,
  skip when paid / `needs_payment()` false, cancelled/trashed fallback decisions, e-mail template choice, scanner step numbers for orders, private order note content, `find_for_order` query.

- `Shipping`: `Postcode` (4 digits, CPA, CABA range, stale CABA fallback), `RateRules` (money formats, "free from", native free shipping requirements, hide paid, sort), `CartRates::packages`, module contexts and hooks.
- `Analytics`: PHP tests mock WordPress/WooCommerce or Umami HTTP. The public collection request is checked
  for body shape, destination, redirect handling, acknowledgements and failure classification.
  `node --test tests/js/analytics.test.js` exercises the browser bridge with a fake tracker and tests
  privacy gates, URL transformation, the bounded early-event buffer and an unavailable tracker.

- `AdminExperience`: contexts (admin only, never storefront/REST/AJAX/cron), registration without option reads, defaults
  (off; Posts/Comments/Portfolio once on), real menu slugs, per-item settings, switch-off = no `remove_*` call, Dashboard
  fallback link when WooCommerce is hidden (no new capability), `motored_admin_experience_menu_items` sanitizing and
  protected `index.php`, core dashboard boxes only, toolbar (storefront untouched, essentials kept, "+ New" re-pointed),
  one non-autoloaded option, restore (capability, nonce, confirmation, deletes only its own option), status row,
  Original-mode upgrade compatibility, explicit Commercial/Custom activation, deterministic group/priority ordering,
  unknown-menu slot and relative-order preservation, invalid configuration fallbacks, sanitized native titles, and
  unchanged menu capabilities/routes. Dashboard tests cover legacy resolution, activation/asset gating, leap days,
  DST, custom range limits, refund intervals, exclusions, average and comparison bases, WooCommerce currency output,
  sync failures, cache isolation, per-order capabilities, both list URLs, custom statuses and parent vs variation stock.
  See VERIFY #159–#160 for data comparisons and the separate HPOS-off fixture environment.
  `tests/Unit/Fixtures/AdminBarDouble.php` doubles `WP_Admin_Bar`.

## NOT covered (needs a real WordPress — see `STAGING-CHECKLIST.md`)
- `Admin\SettingsTab` rendering/saving inside WooCommerce (extends `WC_Settings_Page`).
- Query counts, HTTP requests and assets on public pages.
- Real Redis behavior (atomicity, eviction, outage), HPOS on/off, the theme matrix (Storefront, Twenty Twenty-Five, Flatsome) in STAGING-CHECKLIST.
- `uninstall.php`, translations loading in the admin, `.mo` rendering.
- Anything in `docs/VERIFY.md` marked `unverified`/`partial`.

## PHP/JS parity (Compatibility)
`node tests/js/compat-parity.test.js` runs `ev()` from `assets/js/compat-garage.js` over `tests/fixtures/compat-cases.json`; `FrontendFixesTest` runs `MatchEngine::evaluate_product()` over the same fixture (and the node script itself when `node` is installed, otherwise it is skipped). Add a case to the fixture whenever matching rules change.

## Release build minification

`bin/build-zip.sh` minifies the STAGED `assets/**/*.css` with `bin/minify-css.php` (covered by `tests/Unit/Build/MinifyCssTest.php`) and the JS with `esbuild` only when it is already installed; sources in the repo stay readable.
