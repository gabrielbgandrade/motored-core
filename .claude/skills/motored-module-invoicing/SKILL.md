---
name: motored-module-invoicing
description: Rules for the Invoicing module (DNI/CUIT and "Necesito factura A" with business name on the classic checkout, saved as native billing order/customer meta, shown in the order screen, e-mails and order page). Use when touching src/Modules/Invoicing or assets/css/checkout-invoice.css.
---

# Invoicing module

Read `src/Modules/Invoicing/README.md` first.

- `TaxId` holds the pure rules (DNI 7-8 digits, CUIT 11 digits with prefix and modulo 11 check digit); unit tested.
- Fields are native `billing_*` checkout fields: WooCommerce saves them (`_billing_motored_*` order meta, customer
  meta for prefill). Never add a custom save path or `update_post_meta` (HPOS).
- Validation is server side (`CheckoutFields::errors()`); the business name row is hidden with CSS `:has()`, no script
  (checkout script budget).
- DNI/CUIT is personal data: never log it; keep it in the privacy eraser list.
- Markup, field keys or classes changed = update `docs/THEME-CONTRACT.md`, bump `Api::CONTRACT`, update the theme.
- After changes: `composer check`, then `motored-review`.
