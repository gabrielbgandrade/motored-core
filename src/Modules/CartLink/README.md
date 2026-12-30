# Module: CartLink

## Purpose
Shareable cart, for everyone. A customer asks to buy by WhatsApp; the shop manager builds the cart in the store as
anyone would (catalog, Add to cart, quantities, coupons) and, on the cart page, clicks "Compartir este carrito" below
"Finalizar compra": a dialog shows the link, "Copiar" and "Enviar por WhatsApp". Customers can do the same (send the
cart to whoever pays). Whoever opens the link lands on the cart with those products and coupons, ready to check out.
No admin screen, no settings, no storage: the link is the cart.

## Public contracts
- Link format `?carrito=ID-QTY.ID-QTY&cupon=code1,code2&firma=<16 chars>` (product or variation id; quantity 1–999;
  up to 40 lines). `Link::args()` / `Link::parse()` / `Link::sign()`.
- Markup `.motored-cart-link*` (link below the checkout button) and `.motored-cart-link-dialog*` — `docs/THEME-CONTRACT.md` 1.20.

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `template_redirect` (5) | frontend | Opens a link (returns at once without `?carrito=`) | verified (WordPress core) |
| `woocommerce_proceed_to_checkout` (40) | frontend | "Compartir este carrito" + its dialog below the checkout button (pay buttons 10, button 20, theme secure note 30), inside the cart totals so the AJAX cart update refreshes the link | verified (WC 11.3 `templates/cart/cart-totals.php` + `wc-template-hooks.php`, VERIFY #141) |
| `wp_enqueue_scripts` | frontend | `cart-link.css` + deferred `cart-link.js`, cart page only | verified |

WooCommerce calls (`WC_Cart::empty_cart`, `add_to_cart`, `apply_coupon`, `get_applied_coupons`) live in
`Integration\WooCommerce\CartLinkHooks`.

## Data model
None. No options, tables, meta or cache. The signature is `wp_hash()` (site salts) of the lines and coupons.

## Configuration keys
None. Everyone with a cart sees the link.

## Main flows
1. Anyone: cart page → "Compartir este carrito" (below "Finalizar compra") → dialog → Copiar (Clipboard API, legacy copy as fallback) / Enviar por WhatsApp (`wa.me/?text=…`).
2. Customer: opens the link → `Restore::handle()` checks the signature and checks availability before touching the
   current cart → reduces quantities to WooCommerce's purchasable maximum → replaces the cart if at least one linked
   line can be added. Variations keep their attributes; unavailable lines are skipped with a notice. If every linked
   line is unavailable, the customer's existing cart stays untouched. Coupons are applied after linked products are
   added. A success notice is shown when at least one line is added, then the visitor is redirected without link
   parameters (a reload never fills it twice). Invalid link: error notice, cart untouched.

## Performance and security notes
Storefront only. Regular pages: one `isset( $_GET['carrito'] )`, nothing else. The link page sends `nocache_headers()`
and `DONOTCACHEPAGE`. Assets load only on the cart page. The signature stops crafted links (other
products, quantities or coupons); a valid link can only rebuild the cart the shop made. Prices, stock and coupon rules
are WooCommerce's at the moment the customer opens it. No PII.

## How to test
`tests/Unit/Modules/CartLink/CartLinkTest.php` (round trip, coupons, tampering, caps, hooks by context). Manual:
`docs/STAGING-CHECKLIST.md` "Share this cart".

## Known limitations
- Opening a link replaces the visitor's current cart when at least one linked line can be added (by design: the link is
  the cart the shop prepared); a link whose products are all unavailable leaves the current cart untouched.
- Quantities are reduced to WooCommerce's current purchasable maximum. Product availability and prices are checked when
  the link is opened.
- Links do not expire; changing the site salts invalidates every link.
- Products with "any" attributes need the variation chosen in the shop's cart (the variation id carries them).

## Changelog
- 0.1.0 — 2026-12-03 — first version: public "Compartir este carrito" link + dialog below the checkout button.
- 0.1.1 — 2026-12-09 — an invalid or unsigned link redirects to `?carrito_invalido=1` (error notice there) before any session or cookie is created; robots.txt disallows `?carrito=`.
- 0.1.2 — 2026-12-30 — preflight availability, cap linked quantities to the current purchasable maximum, and preserve the visitor's cart when no linked line can be added.
