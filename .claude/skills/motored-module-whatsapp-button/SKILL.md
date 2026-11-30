---
name: motored-module-whatsapp-button
description: How the WhatsappButton module of motored-core works (floating wa.me button with product-aware message). Use before changing it.
---

# WhatsappButton module

Read `src/Modules/WhatsappButton/README.md` first.

- Rules (number digits, message placeholders, link) are pure functions in `Config` and unit tested.
- `ButtonDisplay::link()` decides where it shows; `render()` prints `a.motored-wa` on `wp_footer`.
- CSS is structural and token based; the store theme gives it the Motored look.
- Changing markup or classes = update `docs/THEME-CONTRACT.md`, bump `Api::CONTRACT`, update the theme.
- After changes: `composer check`, then `motored-review`.
