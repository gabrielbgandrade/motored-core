# Module: Shipping

## Purpose
Shipping estimate without a carrier API, on WooCommerce's **native shipping zones**. The customer enters the postcode
once (header "Enviar a", side menu, product box or "Usar mi ubicación actual"); it is remembered in the browser and in
their WooCommerce session. They then see, everywhere: each way to get the product (cost or "Gratis", arrival "Te llega
hoy / mañana" from a cut-off hour, the zone's benefit), "Envío gratis · Te llega mañana" in green on product cards and
under the product price, and a floating notice with the zone's benefit ("Colocación y balanceo sin costo en nuestro
local") linking to a page the owner picks. Cart and checkout show the same details, a flat rate can become free from an
order amount, and the delivery time is saved on the order.

## Decision: native zones, five extra fields
Zones, postcodes, provinces, methods and costs stay in **WooCommerce > Settings > Shipping** (native matching,
order, caching, checkout). The module only adds five fields to each method's own settings modal (saved by
WooCommerce in `woocommerce_{method}_{instance}_settings`):

| Field | Methods | Meaning |
|---|---|---|
| `motored_eta` "Plazo de entrega" | flat rate, free shipping, local pickup | Text shown to the customer and saved on the order line ("Entrega") |
| `motored_benefit` "Beneficio" | same | Optional highlight for customers of that zone |
| `motored_free_from` "Gratis desde" | flat rate | Order amount from which the method costs 0 (one method = "Envío Flex $5.000, gratis desde $150.000") |
| `motored_days` "Días de entrega" | all three | Business days until it arrives / is ready (0 = same day). When set, the text becomes "Te llega hoy / mañana / el lunes" ("Retiralo …" for pickup) |
| `motored_cutoff` "Hora de corte" | all three | "13:00": later orders count from the next business day (store timezone, Monday to Friday, no holidays) |

Native "Free shipping" with a minimum amount also works (its minimum becomes the "Gratis desde" hint); with
"Hide paid shipping when one is free" the paid flat rates of the zone are hidden once a delivery is free.

## Postcodes (Argentina)
Zones use the 4-digit postcode (`1425`, ranges `1000...1499`, lists). A full CPA (`B1900ABC`) typed anywhere or at
checkout is reduced to `1900` and its letter sets the province (CPA letters = WooCommerce `AR` state codes). A bare
4-digit code gets its province from `Postcode::RANGES` (approximate by postal route: a few border towns, e.g. Rufino or
Carmen de Patagones, fall in the neighbor's range; their CPA is exact). 1000–1499 is always CABA. Only province-wide
zones (state `AR:B`) depend on the table; zones by postcode never do.

## Public contracts
- Markup `.motored-ship*` (product button `.motored-ship__trigger` + the options shown in the dialog's `__quote`) and `.motored-ship-rate*` (cart/checkout label), shortcode
  `[motored_envio product="ID"]`, event `motored:shipping` — `docs/THEME-CONTRACT.md` 1.19.
- 1.20: `[motored_ubicacion]`, action `motored_location_trigger`, `[data-motored-location-open|-label]`,
  `.motored-loc*`, `.motored-loc-dialog*`, `.motored-ship-tag*`, `.motored-ship-perk*`, `window.Motored.shipping`
  and event `motored:location`.
- `Postcode`, `RateRules`, `Arrival::compute()`, `ZoneSummary::free_from()` (pure, unit tested).

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `woocommerce_shipping_instance_form_fields_{flat_rate,free_shipping,local_pickup}` | admin, REST | The three fields in each method modal | verified (WC 11.3 source, VERIFY #139) |
| `woocommerce_cart_shipping_packages` (20) | frontend, ajax, REST | CPA → 4 digits + province | verified (#139) |
| `woocommerce_package_rates` (20) | frontend, ajax, REST | No rates while the destination has no postcode (WooCommerce would quote the shop's own province); "Free from", hide paid, `Entrega` meta | verified (#139) |
| `woocommerce_shipping_may_be_available_html`, `woocommerce_shipping_not_enabled_on_cart_html`, `woocommerce_cart_no_shipping_available_html`, `woocommerce_no_shipping_available_html` (20) | frontend, ajax | Without a postcode: `span.motored-ship-ask` "Ingresá tu código postal para ver las opciones de envío y retiro" (contract 1.29) | verified (WC 11.3 `cart/cart-shipping.php`) |
| `woocommerce_cart_shipping_method_full_label` | frontend, ajax | Delivery time / benefit / hint under each rate | verified (#139) |
| `woocommerce_single_product_summary` (35) | frontend | Inline postcode form below Add to cart, replaced by the quoted summary and optional pickup after calculation | verified |
| `woocommerce_after_shop_loop_item_title` (10) | frontend | "Envío gratis" tag below the card price (not on the product page) | verified |
| `motored_location_trigger` (own), `wp_footer` (15) | frontend | Location assets + dialog + floating benefit | own |
| `wc_ajax_motored_shipping_quote`, `wc_ajax_motored_shipping_zone` | ajax | Quote (product) and zone (postcode only) endpoints | verified (#139, #140) |

## Data model
Option `motored_shipping` (autoload=false): `enabled`, `product_widget`, `loop_tags`, `hide_paid`, `geolocate`, `perk`,
`perk_url` (page id), `perk_label`, `help_url`. Per method: the five instance fields above (WooCommerce's option). No
tables. Browser: `localStorage.motored_ship_v2` = `{postcode, input, zone (ZoneSummary), exp, dismissed}` (v1 `{postcode}` is
migrated). Session: both endpoints set the visitor's shipping country/state/postcode in their WooCommerce customer, and
the billing ones too while billing is empty or still the one we set: classic checkout ships to billing unless "ship to a
different address" is ticked, so otherwise it would recalculate for another zone and drop the rate chosen in the cart.

## Configuration keys
WooCommerce > Settings > Motored > Envíos (switches + a read-only table of every zone and what it shows).
Zones and methods: WooCommerce > Settings > Shipping.

## Main flows
Location → header `[motored_ubicacion]` (or a theme link + `motored_location_trigger`) → dialog → `POST
?wc-ajax=motored_shipping_zone` → `ZoneSummary` (the matching zone's methods: `from` = amount from which each delivery
is free, arrival, pickup, benefit; `expires` = next cut-off or midnight) → stored in localStorage → labels, card tags
(price ≥ `from`), floating benefit (suppressed on the cart page where the benefit already lives inside the pickup rate
label) and the product box update; `motored:location`. On the cart page a change reloads
the page so WooCommerce recalculates, also when the browser already had that postcode but the WooCommerce session
did not (expired session, rates calculated without it); packages carry `motored_rules` so old cached rates are dropped; a postcode changed with WooCommerce's own calculator is adopted.
"Usar mi ubicación actual": browser geolocation (asks permission) → OpenStreetMap Nominatim reverse geocoding from the
browser (only on that click, no coordinates reach this site) → `address.postcode` → same flow.

Product page → `ProductWidget` prints the postcode form (no preselected rate) + `shipping.css` + `shipping.js` (defer) → the script shows it
and quotes the remembered postcode → `POST ?wc-ajax=motored_shipping_quote` → `QuoteEndpoint` parses the postcode,
`Quote::build()` asks `WC_Shipping_Zones::get_zone_matching_package()` and evaluates the **real cart** separately from a
**projected addition** (`product × qty + cart`, never subtracting products by ID), returning `mode: 'cart' | 'projected'`,
`cart` (`resolved`, `options`, `cart_url`) and `projected`. When the cart has shippable items, top-level options reflect
the real cart only (or stay empty if unresolved, never promising free shipping). `QuoteRenderer` renders ONE list (no
"En tu carrito" / "Si agregás N más" duplicate): the product quote, or with shippable cart items the projection of this
product and quantity plus the cart; the summary button and pickup line use that same list. Without a projection
(several packages, unresolved rates) it shows "Consultá el costo de envío actual en el carrito." with a cart link. No rate is
preselected. `shipping.js` invalidates cached quotes on `pageshow` (bfcache) and Woo
cart events (`added_to_cart`, `removed_from_cart`, `updated_wc_div`, changed cart hash).
On postcode entry the same response includes the zone summary, preserving the CPA province. Reopening the dialog reuses the current page quote for up to five minutes, keyed by the cart hash, cart epoch, product, variation, quantity and destination and capped by the zone expiry.
Cart/checkout → `CartRates` normalizes the destination, applies the same rules to WooCommerce's rates and adds the
details (including `En tienda` / `A domicilio` kind indicator) to the label. `FreeShippingProgress` renders the single
free-shipping progress bar on cart (`woocommerce_before_cart_totals`), mini-cart (`woocommerce_widget_shopping_cart_before_buttons`),
and a discrete status line on classic checkout (`woocommerce_review_order_after_shipping`, live region on `woocommerce_after_checkout_form`),
reusing WooCommerce zones/rates with zero hardcoded thresholds, ignoring free pickup, failing closed when Woo does not
confirm free delivery, and hiding when multiple packages lack full coverage or a mandatory coupon is missing.

## Performance and security notes
0 assets and 0 queries on pages without a trigger, a tag or the box. Elsewhere: 1 option read, 1 CSS, 1 deferred
script (~10 KB unminified, no dependencies); never on checkout. Pages stay cache-safe: everything that depends on the
postcode is hidden markup the script fills; only the (never cached) cart page prints the session postcode.
The endpoint has no nonce on purpose (cached pages); it is read-only except the visitor's own session postcode;
inputs are capped and sanitized; only published products that need shipping are quoted; output escaped. No
external HTTP. No plugin CSS on cart/checkout: the label uses a plain `<small>`.

## How to test
`tests/Unit/Modules/Shipping/ShippingRulesTest.php`. Manual: STAGING-CHECKLIST "Shipping".

## Known limitations
- No carrier API, no weight/volume or distance pricing (flat rate formulas and shipping classes still work).
- Business days are Monday to Friday; holidays are not known (fill "Plazo de entrega" text instead around them).
- The province of a bare 4-digit code is approximate (see Postcodes).
- Card tags and the dialog read the method settings (cost formulas and shipping classes are not evaluated); the
  product box and checkout are exact.
- "Usar mi ubicación actual" needs HTTPS and depends on OpenStreetMap's public Nominatim (fair-use policy): turn it off
  in the settings if traffic grows, or point `Config::GEO_URL` to another service.
- Blocks cart/checkout: rules apply (rates filter), but the label details are classic-only.
- Uninstall removes `motored_shipping`; the three fields stay inside WooCommerce's method settings (ignored).

## Changelog
- 2026-12-29 — Product box shows one single list of options (product plus cart projection) instead of repeating "En tu carrito" and "Si agregás N más"; `.motored-ship__section*` no longer printed (contract 2.25).
- 2026-12-17 — `PickupCheckout`: with a local pickup chosen (and no A invoice) the classic checkout hides street, apartment and city (`assets/css/checkout-pickup.css`, `:has()`, no script) and does not require them on the server (`woocommerce_checkout_process`); postcode and province stay (they pick the zone). es_AR address labels: "Apellido", "Calle y número", "Piso / Depto.", "Localidad", "Provincia" (also in the AR country locale).
- 0.1.0 — 2026-12-02 — first version (contract 1.19).
- 0.2.0 — 2026-12-03 — customer location (header, side menu, dialog, geolocation), province from the postcode, arrival
  by cut-off, "Envío gratis" tags, floating benefit, cart "Cambiar código postal", checkout keeps the cart's rate
  (contract 1.20).
- 0.2.2 — 2026-12-09 — server load: quotes cached in `sessionStorage` (5 min), the customer is saved only when the postcode or province changes, quote/zone limited to 40/min per IP (429). Asset `-ship7`.
