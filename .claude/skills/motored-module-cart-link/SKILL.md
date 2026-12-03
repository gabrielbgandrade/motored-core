---
name: motored-module-cart-link
description: How the CartLink module of motored-core works (shop manager builds a cart and shares a signed ?carrito= link that fills the customer's cart; no admin, no storage). Use before changing it.
---

# CartLink module

Read `src/Modules/CartLink/README.md` first.

- The link is the cart: `Link` encodes lines/coupons and signs them with `wp_hash()` (pure, unit tested).
- `Restore` runs on `template_redirect` and returns at once without `?carrito=`; a valid link replaces the cart,
  applies coupons and redirects to the cart without the parameters (never cached).
- `ShareBox` prints the public "Compartir este carrito" link + `.motored-cart-link-dialog` below the checkout button
  (`woocommerce_proceed_to_checkout` 40); its CSS/JS load on the cart page only.
- WooCommerce calls and hook names live in `Integration\WooCommerce\CartLinkHooks` (VERIFY #141).
- Changing markup or classes = update `docs/THEME-CONTRACT.md`, `Api::CONTRACT` and the theme ("Share this cart"
  block in `flatsome-shop.css`).
- After changes: `composer check`, then `motored-review`.
