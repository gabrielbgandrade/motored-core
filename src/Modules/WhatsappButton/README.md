# Module: WhatsappButton

## Purpose
A floating "Escribinos por WhatsApp" button on every storefront page that opens a chat with the store. On product
pages the message names the product and its link, so the shop knows what the customer is asking about.

## Public contracts
- Markup `a.motored-wa` (`--right` / `--left`) > `__icon` + `__label` — `docs/THEME-CONTRACT.md` 1.13.
- Tokens `--motored-wa-color`, `--motored-on-wa-color` (optional).
- `Config::phone_digits()`, `Config::message()`, `Config::link()` (pure rules).

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `wp_enqueue_scripts` | frontend | Structural CSS only where the button prints | verified |
| `wp_footer` (20) | frontend | Print the link | verified |

## Data model
Option `motored_whatsapp_button` (autoload=false): `enabled`, `phone`, `message`, `product_message`, `label`,
`position` (right|left), `hide_on_checkout`. No tables, no meta.

## Configuration keys
WooCommerce > Settings > Motored > WhatsApp button. The number is digits only with country and area code
(Argentina mobile: 549 + area + number).

## Main flows
Page renders → `ButtonDisplay::link()` decides (enabled, valid number, not cart/checkout when hidden there) →
`wa.me` link with the general or the product message → printed in the footer.

## Performance and security notes
0 queries beyond the option read; 0 scripts; one small CSS file only when the button shows. Output escaped; the
number is reduced to digits and must be 8-15 long.

## How to test
`tests/Unit/Modules/WhatsappButton/WhatsappButtonConfigTest.php`. Manual: enable with a number, open a product,
check the message names it; open the cart, the button is hidden.

## Known limitations
No opening hours or agent rotation; one number.

## Changelog
- 0.1.0 — 2026-11-30 — first version (contract 1.13).
