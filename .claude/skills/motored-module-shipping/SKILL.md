---
name: motored-module-shipping
description: Rules for the Shipping module of motored-core (customer postcode in header/dialog/localStorage, shipping button + options dialog on the product page, free shipping tags, floating zone benefit, delivery time / days / cut-off / benefit / "free from" fields on native WooCommerce shipping methods, cart and checkout labels). Use when touching src/Modules/Shipping, Integration/WooCommerce/ShippingHooks.php or assets shipping.js / shipping.css.
---

# Shipping module

Read `src/Modules/Shipping/README.md` first.

- Zones, postcodes, provinces, methods and costs are WooCommerce's (Settings > Shipping). Never add a zone table or
  carrier API here; extend the instance fields (`Config::FIELD_*`) instead.
- Pure rules live in `Postcode` (CPA → 4 digits + province, province table for bare codes, 1000-1499 = CABA),
  `RateRules` ("free from", native free shipping requirements, hide paid, sort), `Arrival::compute()` (cut-off +
  business days) and `ZoneSummary::free_from()`. Unit tested in
  `tests/Unit/Modules/Shipping/ShippingRulesTest.php`; add a case for every rule change.
- `Quote` prices a one-product package with each enabled method (`get_rates_for_package`); free shipping is decided
  by `RateRules::free_shipping()` against product × qty + cart, never by WooCommerce's cart-only check.
- `CartRates` applies the same rules to real rates (`woocommerce_package_rates`) and adds `.motored-ship-rate` to
  labels; no plugin CSS loads on cart/checkout.
- The customer's postcode lives in `localStorage.motored_ship_v2` + their WooCommerce session
  (`QuoteEndpoint::remember()`, which also moves an untouched billing location so checkout keeps the cart's rate).
  Pages stay cache-safe: never print the visitor's postcode server-side except on the cart page.
- `Location` owns assets (once, never on checkout), the footer dialog and the floating benefit; `shipping.js` fills
  labels, tags, the benefit and the product button (the dialog opens in product mode with the quote in `__quote`).
- Hook names live only in `Integration\WooCommerce\ShippingHooks` (VERIFY #139, #140).
- Markup, shortcodes `[motored_envio]` / `[motored_ubicacion]`, `motored_location_trigger`, `window.Motored.shipping`
  and events `motored:shipping` / `motored:location` are contract 1.20: change them together with
  `docs/THEME-CONTRACT.md`, `Api::CONTRACT` and the theme (header element "location", "Shipping button", "Location
  dialog" blocks, `woocommerce/cart/cart-shipping.php`).
- After changes: `composer check`, then `motored-review`.
