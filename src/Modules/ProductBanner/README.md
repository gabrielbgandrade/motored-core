# Module: ProductBanner

## Purpose
A promo banner at the top of the product summary, like motocard.com's sale banner: an image or animated GIF,
optional link and optional end date with a live countdown. One general banner for every product plus a per-product
choice (use the general one, use its own, or none).

## Public contracts
- Markup `.motored-promo-banner` (`__link`, `__img`, `__countdown[data-motored-countdown]`, `__ends`, `__unit`,
  `__num[data-u]`, `__lbl`) — `docs/THEME-CONTRACT.md` 1.10. The banner gets `[hidden]` when the countdown ends.
- `BannerResolver::resolve()` / `remaining()` (pure rules).

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `woocommerce_single_product_summary` (3) via `ProductPageHooks::register_summary_top()` | frontend | Print the banner above the title | partial (classic template; same hook as the other product modules) |
| `add_meta_boxes_product`, `woocommerce_admin_process_product_object` via `AttributeHooks::register_product_box_hooks()` | admin | Product box and save (CRUD, HPOS safe) | verified |
| `woocommerce_admin_field_motored_banner_image` | admin | Image picker row of the settings section | verified |
| `admin_enqueue_scripts` | admin | Picker script on the product screen and the Banners section only | verified |

## Data model
- Option `motored_product_banner` (autoload=false): `enabled` yes/no, `design_id`, `designs_migrated` yes/no
  (`image_id`, `link`, `until`, `countdown` are pre-2.11 keys, emptied by `BannerMigration`).
- Product meta `_motored_banner`: `mode` (default|own|none), `design_id` (pre-2.11 `image_id`, `link`, `until`,
  `countdown` are moved into a design and removed). Deleted when the box is left at "general" with no design.
- Design post meta: `_motored_banner_until` (local "Y-m-d H:i"), `_motored_banner_countdown` (yes|no).
- Designed banners (contract 2.11): private CPT `motored_banner` (`BannerPostType`), one per product
  (`post_parent` + `_motored_banner_owner` = product id) and one general (owner 0). Its content is whatever the
  theme's builder writes; `design_id` is written only by the admin-post action `motored_banner_design` (the box form
  keeps it), deleted with "Quitar diseño" or when its product is deleted.

## Configuration keys
WooCommerce > Settings > Motored > Banners (general) and the "Banner del producto" box on each product.

## Main flows
1. Product page renders → `BannerDisplay::render()` → `Config::own()` + `Config::general()` → `BannerResolver`.
2. "none" hides; "own" with a design or an image wins; otherwise the general banner when enabled with a design or an
   image; a design wins over the image of the same banner; past end date hides it. The countdown shows only with an
   end date.
4. "Diseñar banner" → `admin-post.php?action=motored_banner_design&owner=<product|0>&op=edit` (nonce per owner) →
   `BannerPostType::ensure()` (starter content from `motored_product_banner_seed`) → product set to "own" → redirect
   to `motored_product_banner_builder_url` (default: the post editor).
3. Assets enqueue only when a banner prints; the countdown script ticks every second and hides the banner at zero.

## Performance and security notes
0 queries on products without banner beyond the product meta already loaded with the product (one option read,
autoload=false, memoized by `Options`). Admin: nonce + `edit_post` capability, `absint` / `esc_url_raw` /
`sanitize_text_field`, attachments must be images. Output escaped.

## How to test
`tests/Unit/Modules/ProductBanner/BannerResolverTest.php`. Manual: set a general banner with an end date 2 minutes
ahead, open a product, watch the countdown reach zero and the banner disappear; set a product to "none" and to its
own GIF.

## Known limitations
Classic product template only (no block for block themes yet). One banner per product.

## Changelog
- 2026-12-16 — Banners only through the builder (contract 2.11): the product box keeps only general / this product's /
  none + "Diseñar / Editar / Quitar diseño"; Motored > Banners keeps only "Show the general banner" + the same buttons.
  End date and countdown are the design's meta (`_motored_banner_until` / `_motored_banner_countdown`, the theme's
  builder sidebar); the end date reads "dd/mm/aaaa hh:mm" or a date alone (23:59). `BannerMigration` (admin_init,
  batches of 50, flag `designs_migrated`) turns image banners into designs and strips the old keys; the image
  fallback in the display stays only for data not migrated yet. Tests: end date parsing.
- 2026-12-16 — Designed banners (contract 2.11): "Diseñar banner" in the product box and in Motored > Banners creates a
  private `motored_banner` post and opens it through `motored_product_banner_builder_url` (the theme: UX Builder on the
  product page, native Banner effects, Text box, drag to move). A design wins over the image, same rules (mode,
  general switch, end date, countdown); `motored_product_banner_preview` lets the builder show it in place;
  `motored_product_banner_seed` gives its starter content. Markup `.motored-promo-banner--design` > `__design`.
  Tests: `BannerResolverTest` (design rules).
- 0.1.0 — 2026-11-28 — first version (contract 1.10).
