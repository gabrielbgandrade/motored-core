# Theme contract (engine / skin)

Contract version: **1.31** (`Motored\Core\Api::CONTRACT`; guarded by `tests/Unit/Support/ThemeContractTest.php`).

Motored is **one product in two packages**:

| Package | Role | Owns |
|---|---|---|
| `plugins/motored-core` | **Engine** | Data, rules, queries, cache, queues, REST/wc-ajax, emails, semantic markup (BEM classes), behavior JS, *structural* CSS |
| `themes/flatsome` (display name "Motored") | **Skin** | Colors, type, radii, shadows, spacing rhythm, page layout, header/footer, where each engine component is placed, theme-specific JS |

They talk **only** through the surface listed below. Anything not listed here is private to its package and
may change without notice. This is what stops one package from overwriting the other: the plugin never ships
the brand look, so the theme never has to fight it with `!important`.

## Rules

1. **The plugin works under any theme.** Without our theme it renders with neutral fallbacks (inherits font
   and text color, `currentColor` lines). It never names, detects or calls a theme (no `Flatsome`, `.mfp-*`,
   `--mt-*`, `.header` …).
2. **The plugin's storefront CSS is structural.** Layout, states (`[hidden]`, `.is-active`, `.is-loading`),
   positioning and accessibility (focus outlines). Every visual value reads a public token below. Color
   literals appear only as `var(--motored-…, fallback)`. No `!important`: win with specificity.
3. **The theme styles through tokens first.** It sets the input tokens on `:root`. When a token is not
   enough, it styles the public BEM classes with **contextual** selectors (`.header .motored-search--smart …`)
   and normal specificity. It never uses `!important` against plugin classes.
4. **The theme reads no plugin internals.** No `get_option( 'motored_*' )`, no plugin localStorage keys, no
   private JS globals (`motoredGarageApi`, `motoredCompatCfg`…), no plugin classes other than `Motored\Core\Api`.
5. **The theme degrades.** With the plugin off, every integration point checks first
   (`class_exists( '\Motored\Core\Api' )`, `shortcode_exists()`, `window.Motored && Motored.garage`) and falls
   back to plain WordPress/WooCommerce output.
6. **Changes to this surface update both packages in the same piece of work**, and this file. Additions bump
   the minor version; removals or renames bump the major and need a theme change first.

## 1. CSS tokens (theme → plugin)

Input tokens are set by the theme on `:root`. The plugin reads them on its component roots, where it derives
private short names (`--motored-accent`, `--motored-radius`, `--motored-ig-*` …) that themes never set.

| Token | Used for | Plugin fallback |
|---|---|---|
| `--motored-accent-color` | Primary actions, active states, drawer header | `currentColor` |
| `--motored-on-accent-color` | Text/icons on the accent | `#fff` |
| `--motored-surface-color` | Background of inline components (search, filters, bars) | `transparent` |
| `--motored-raised-color` | Drawers, dialogs, dropdowns, cards above the page | `Canvas` |
| `--motored-ink-color` | Text on raised surfaces | `CanvasText` |
| `--motored-muted-color` | Secondary text | 72% of `currentColor` |
| `--motored-line-color` | Borders and separators | 20% of `currentColor` |
| `--motored-soft-color` | Tinted bands, hover rows, notices | 4% of `currentColor` |
| `--motored-link-color` | Text links inside components | `currentColor` |
| `--motored-highlight-color` | Hover/focus on the accent (e.g. drawer close) | on-accent |
| `--motored-rating-color` | Review stars | `currentColor` |
| `--motored-ok-color` / `--motored-danger-color` | Fits / does not fit, success / error | green / red |
| `--motored-on-ok-color` | Text on the ok color (arrival pills, 1.20) | `#fff` |
| `--motored-focus-color` | Keyboard focus outline | accent |
| `--motored-radius-size` | Corner radius of boxes and fields | `8px` |
| `--motored-pill-radius-size` | Chips, tabs, badges | `999px` |
| `--motored-shadow-color` | Color of every elevation shadow (`transparent` = flat) | `rgb(0 0 0 / 14%)` |
| `--motored-backdrop-color` | `::backdrop` of drawers and dialogs | dark translucent |
| `--motored-scrim-color` / `--motored-on-scrim-color` | Labels over photos | dark translucent / `#fff` |
| `--motored-media-color` | Stage behind photos in the lightbox | `#111` |
| `--motored-story-ring-start` / `-mid` / `-end` | Instagram-style gradient ring on unseen stories (1.23) | `#feda75` / `#d62976` / `#962fbf` |
| `--motored-story-seen-color` | Ring color on already-viewed stories (1.23) | 26% of `currentColor` |

The optional plugin setting "accent color" prints `:where(:root){--motored-accent-color:…}` (zero
specificity), so a theme value always wins.

## 2. Markup (plugin → theme)

- **Shortcodes:** `[motored_buscador]` (`layout="smart|split|…"`; 1.16: `smart="yes"` adds the smart search tab / panel to the `tabs` and `split` layouts, which otherwise show only "by motorcycle" (brand > model > year) and "by size" (width > aspect ratio > rim); 1.17: `show="moto"` or `show="size"` renders only that search, without tabs or smart search, so each can be placed on its own), `[motored_filtros]` (`layout="quick"` (1.4): the
  bar above the grid with the "In stock" toggle and the quick filters, `.motored-quick*`),
  `[motored_compat_selector]`, `[motored_compat_list]`, `[motored_mi_garage]`, `[motored_moto]` (1.22: `part="hero|sizes|versions|front|rear|kits|pair|legend|trust|faq|links"` renders one section alone in its own `.motored-bike-page.motored-bike-page--part.motored-bike-page--{part}` root, nothing when the section is empty; `title="…"` overrides the heading of sizes, front, rear, kits, legend and faq, `{count}` = number of tires; no `part` = the whole page as before),
  `[motored_medida]`, `[motored_bike_hub]`, `[motored_payment_plans]`, `[motored_install_gallery]`,
  `[motored_envio]` (1.19, optional `product="ID"`: the shipping box anywhere, printed once per page),
  `[motored_ubicacion]` (1.20, `layout="inline|bar"`: the customer's postcode trigger, see "Customer location"),
  `[motored_stories]` (1.23/1.24/1.27, `layout="strip|fab"`, optional `title="…"`, `labels="no|yes"` default `"no"`): 24-hour Instagram-style stories bar (`.motored-stories-strip--no-labels` when labels are hidden) or floating bubble; `[motored_story_music]` (1.26, `audio_id`, `title`, `artist`, `start`, `style="dark|light"`): Story music/sound sticker synced to slide duration.
  The theme exposes them in UX Builder (`inc/builder/shortcodes/motored.php`).
- **BEM classes are public API.** Block roots: `.motored-search`, `.motored-filters`, `.motored-compat-*`,
  `.motored-garage-*`, `.motored-bike-*`, `.motored-notify-*`, `.motored-plans`, `.motored-plans-dialog`,
  `.motored-install-gallery`, `.motored-ig-*`, `.motored-plans--loop` / `.motored-plans-cash*` (1.5, payment block on
  product cards: list line, transfer price, "See payment methods" button; 1.8: the product page `.motored-plans`
  also prints `.motored-plans-line__amount` and `.motored-plans-cash` after the line, kept in sync on variations), `.motored-suggest__*`, `.motored-trending__*`. Renaming one
  is a breaking change.
- **Payment methods dialog rows (1.15):** `.motored-plans-dialog` starts with `form.__dismiss` > `button.__x`
  (corner close, `aria-label` "Cerrar"; 1.20: the only close, the footer `form.__actions` > `button.__close` was
  removed, and every storefront dialog close (plans, location, share cart, Mi Garage, shipping perk) holds the same
  thin X svg) and each row is `tr.__row.__row--cash|free|fixed` (one payment /
  installments without surcharge / with surcharge) > `th.__name` + `td.__amount` > `span.__main`, `br`,
  `small.__detail`. Installment rows name the plan by its count ("3 cuotas") + `span.__tag` ("Sin interés" /
  "Cuotas fijas") and read the same way: the installment first, "Total $X" (with " · 5% OFF" when it discounts) as
  the detail. The one-payment row shows the plan name, its total and "10% OFF" as the detail.
- **Shipping button (1.19, 1.20):** below Add to cart (priority 35, or `[motored_envio]`) the product page prints
  `.motored-ship[data-motored-ship][data-product]` (starts `[hidden]`, the script shows it; `.is-loading`,
  `.has-result`, `.is-today|is-tomorrow|is-later`) > `button.__trigger[data-motored-ship-open][aria-haspopup=dialog]` >
  `__icon` (pin) + `span.__text` > `__label` ("Calculá el envío", then the best option: "Envío gratis · Te llega hoy")
  + `__sub` ("Ingresá tu código postal", then "CP 1425 · CABA · Retiro en local gratis"), then `span.__more` ("Ver
  opciones", only `.has-result`) and `span.__chevron`. The click opens the location dialog in product mode
  (`.motored-loc-dialog.is-product`, title "Envío y retiro"): without a postcode it asks for one; then its
  `div.__quote` holds `p.motored-ship__where` > `span` ("Para este producto en **CP 1425 · CABA**") +
  `button.__change[data-motored-location-change]` ("Cambiar", shows the postcode form again), `ul.__list` >
  `li.__option` (`.is-free`, `.is-pickup`, `.is-today|is-tomorrow|is-later`) > `__icon` (truck / store) + `span.__body`
  > `span.__head` (`__name` + `__price` "Gratis" or the amount), `span.__eta` (arrival pill "Te llega hoy") and
  `span.__hint` ("Comprando antes de las 13 h · Gratis desde $150.000"); then `p.__perk` > `__icon` + `__body` >
  `strong.__benefit` + optional `a.__perk-link`; `p.__note`, or `p.__empty` / `p.__error`. `__eta` and
  `.motored-ship-tag__when` are pills (ok background, `--motored-on-ok-color` text). With a free delivery the root gets
  `.is-free` (button tinted ok). Under the button, fixed: `p.__pickup[data-motored-ship-pickup]` > `__pickup-icon`
  (store) + `__pickup-text` > `__pickup-head` (`__pickup-name` "Retiro en local", `__pickup-price` "Gratis",
  `span.__eta.__pickup-eta` pill once a postcode is known) + `__pickup-detail` (benefit); the shop's first local pickup
  before a postcode, the zone's pickup after (hidden when the zone has none). Cart and checkout rate labels (1.20) are
  `span.motored-ship-rate__head` > `__name` + `__price` (WooCommerce's amount, or `span.motored-ship-rate__free`
  "Gratis"), then `small.motored-ship-rate` > `span.__eta` (arrival) + `span.__detail` > `__benefit`, `__hint` (joined by
  " · "); no plugin CSS loads there, so the theme styles them. 1.29: rates are listed only once the customer has a postcode (WooCommerce would otherwise quote the shop's own province); until then the rates cell holds `span.motored-ship-ask` ("Ingresá tu código postal para ver las opciones de envío y retiro"), and the theme places its `[data-motored-location-open]` trigger next to it. 1.31: on checkout the prompt starts with `label.motored-ship-ask__field[for="billing_postcode"]` ("Ingresá tu código postal"), which focuses WooCommerce's own postcode field; `[motored_ubicacion]` and `motored_location_trigger` also exist in wc-ajax requests (cart totals redrawn after a shipping method or quantity change), printing markup only. Tokens: line, muted, ok, on-ok,
  danger, link, focus, radius, pill-radius, soft.
- **Customer location (1.20):** `[motored_ubicacion]` (`layout="inline|bar"`) prints
  `button.motored-loc.motored-loc--{layout}[data-motored-location][data-motored-location-open]` > `__icon` (pin,
  currentColor) + `__text` > `__lead` ("Enviar a", hidden until a postcode is set) + `__value[data-motored-location-label]`
  ("CP 1425 · CABA", or its `data-empty` text "Ingresá tu código postal"); the root gets `.is-set`. A theme can instead
  render its own link with `[data-motored-location-open]` (and optional `[data-motored-location]` /
  `[data-motored-location-label][data-empty]`) and fire `do_action( 'motored_location_trigger' )`. Either one loads the
  shipping assets and prints, once, `dialog#motored-loc-dialog.motored-loc-dialog` > `form.__dismiss` > `button.__x`,
  `p.__title`, `p.__lead`, `form.__form` (`__label`, `span.__row` > `input.__postcode` + `button.__submit` "Usar",
  `p.__error`), `button.__geo[data-motored-location-geo]` (`__geo-icon`, `__geo-text` "Usar mi ubicación actual"),
  `a.__help`, `div.__result` (`p.__where`, `ul.__list` > `li.__item.is-free|is-delivery|is-pickup|is-perk` > `__name` +
  `__detail`, `p.__empty`) and `p.__actions` (`button.__done` "Seguir comprando", `button.__clear` "Quitar código
  postal"); and `div.motored-ship-perk[data-motored-ship-perk][hidden]` (floating benefit of the zone, bottom left) >
  `__icon`, `p.__text` > `__title` ("Beneficio en tu zona") + `__body` + optional `a.__link` (link set in the module) and
  `button.__close`. Nothing on checkout. Tokens: raised, ink, muted, line, ok, link, focus, radius, shadow, backdrop, soft.
- **Free shipping tag (1.20):** right below the price of product cards (`woocommerce_after_shop_loop_item_title` 10;
  not on the product page, which shows the shipping button): `p.motored-ship-tag.motored-ship-tag--loop
  [data-motored-ship-tag][data-price][hidden]`; with a known postcode whose zone has a free delivery at that price the
  script fills `span.__free` ("Envío gratis") + `span.__when` ("Te llega hoy" / "Te llega mañana") and adds
  `.is-today|is-tomorrow|is-later`. Token: ok.
- **Share this cart (1.20, everyone):** below "Finalizar compra" (`woocommerce_proceed_to_checkout` 40, inside the cart
  totals) `p.motored-cart-link` > `button.__open[data-motored-cart-link-open][aria-controls]` > `__icon` (share,
  currentColor) + `__text` ("Compartir este carrito"), then `dialog#motored-cart-link-dialog.motored-cart-link-dialog
  [data-motored-cart-link]` > `form.__dismiss` > `button.__x`, `p.__title`, `p.__lead`, `span.__row` >
  `input.__url[readonly]` + `button.__copy[data-motored-cart-link-copy][data-done]` (`.is-done` after copying), and
  `a.__wa` ("Enviar por WhatsApp"). The link `?carrito=ID-QTY.ID-QTY&cupon=…&firma=…` replaces the visitor's cart and
  redirects to the cart. Tokens: raised, ink, line, muted, ok, link, focus, radius, shadow, backdrop.
- **Stories / Reels (1.23/1.28):** `do_action( 'motored_stories_bar' )` prints `.motored-stories-strip` (horizontal scrollable rings: optional `+ Tu historia` item + active story rings `.is-unseen`/`.is-seen`, plus `.is-pinned` with `.motored-stories-strip__pin` corner badge on pinned stories), `wp_footer` prints the draggable floating button `.motored-stories-fab` (`--left`/`--right`) and native `<dialog>` elements `#motored-stories-viewer.motored-stories-viewer` (with `.motored-stories-viewer__pin` badge on pinned slides) and `#motored-stories-upload.motored-stories-upload` (logged-in customers only). Never loads on checkout.
- **WhatsApp button (1.13):** `a.motored-wa` (`--right` / `--left`) fixed at the bottom of every page when enabled
  (not on cart / checkout by default) > `__icon` (WhatsApp glyph, currentColor) + `__label` (hidden under 550px).
  Optional tokens `--motored-wa-color` (background, fallback deep WhatsApp green `#0a7d5a`, AA with white text) and `--motored-on-wa-color` (icon/text).
- **Invoicing data (1.30):** the classic checkout billing group gets the native WooCommerce fields
  `billing_motored_tax_id` ("DNI o CUIT", text, priority 22), `billing_motored_invoice_a` ("Necesito factura A",
  checkbox, 24) and `billing_motored_business_name` ("Razón social", 26), each `p.form-row` with
  `.motored-invoice-field` + `--tax-id|--invoice-a|--business` (the theme lays them out like its other fields). Structural
  CSS `assets/css/checkout-invoice.css` (checkout only, no script) hides the business name row until the box is ticked.
  The order received page and My Account add, after the billing address, `p.motored-invoice.motored-invoice--tax-id`
  ("DNI: 30.123.456" / "CUIT: 20-…") and `p.motored-invoice.motored-invoice--invoice-a` ("Factura A: Razón social").
- **Checkout summary plans (1.14):** the theme may fire `do_action( 'motored_checkout_summary_plans' )` inside its
  classic checkout order review template (so it is refreshed with the review fragment); the plugin prints the same
  `.motored-plans.motored-plans--cart` block there for the cart amount. Nothing prints when the module is off.
- **Cart and checkout payments (1.12):** the classic cart prints `.motored-plans.motored-plans--cart` (same children
  as the product page block: `.motored-plans-line`, `__amount`, `.motored-plans-cash*`, `.motored-plans-link`) above
  "Proceed to checkout" for the cart amount. The checkout plan selector `.motored-plan-selector` has `__title` and
  `__list` > `li.motored-plan-option` (`.is-discount`, `.is-selected`) > `label.__label` > `input.__input` +
  `__text` (`__name`, `__detail`) + `__price` (`__main`, `__badge` "10% OFF"); structural CSS
  `assets/css/checkout-plans.css` (checkout only).
- **Garage sizes on the product page (1.11):** with an active Mi Garage bike, the compatibility badge of the product
  page (`.motored-compat-badge--ok` / `--no`) adds `.motored-compat-badge__sizes`: `__sizes-label` ("Tu moto usa:")
  and one `a.motored-compat-badge__size[data-pos="front|rear"]` per factory size ("Delantera 120/70ZR17 (3)") linking
  to the catalog filtered by the bike and that axis (`?moto=…&pos=…`).
- **Product banner (1.10):** at the top of the product summary (priority 3), `.motored-promo-banner` holds
  `__link` (only with a link) > `__img` (full-size image, animated GIFs keep moving) and, with an end date and the
  countdown on, `__countdown[data-motored-countdown="<ms>"]` > `__ends` ("Termina en") + four `__unit` >
  `__num[data-u="d|h|m|s"]` + `__lbl`. The banner gets `[hidden]` when the countdown reaches zero. Optional
  token: none (the countdown band uses `--motored-soft-color`).
- **Data attributes:** `[data-motored-garage-open]` on any link opens the garage drawer (its `href` is the
  no-JS fallback); `[data-motored-filters]` marks the filter sidebar; `[data-motored-swap="key"]` (1.4) on any
  element outside the grid that depends on the active filters (catalog title, sort form, tag tiles, the quick bar): after an
  AJAX filter change the plugin replaces it with the element of the same key in the new page; `[data-motored-ajax]` (1.18) on a catalog link or container opts same-origin links into the plugin's AJAX catalog swap and loading events (`motored:filters-loading` / `motored:filters-updated`), alongside the motorcycle bar tabs/clear/switch and Mi Garage CTA links.
- **Compatibility slot (1.6):** an element with `[data-motored-fit-slot]` inside a loop product (`.product`) gets
  the compact badge instead of the text line: `.motored-compat-badge--icon` (with `--ok` / `--no`) holding the
  plugin bike icon (`__icon`) and a tooltip (`__tip`) shown on hover, keyboard focus or tap (`.is-open`; tap
  elsewhere or Escape closes it). The text is also the badge's `aria-label`. Without a slot nothing changes.
- **Catalog URLs:** native WooCommerce filters plus `?oferta=1`, `?stock=1` (1.4, only products in stock),
  `?moto=`, `&pos=`, `?kit_medida=`.
- **E-mails** use `wc_get_template_html()`, so the theme can override them in `woocommerce/emails/motored-*.php`.

## 3. PHP (plugin → theme)

| Surface | Meaning |
|---|---|
| `\Motored\Core\Api::CONTRACT`, `Api::supports( '1' )` | Contract version check |
| `\Motored\Core\Api::garage_url()` | Mi Garage URL for the current visitor |
| `\Motored\Core\Api::tire_card( $product )` | Technical card title of a tire (1.5): `size` "160/60R17 69H TL" (kits "120/70ZR17 + 160/60ZR17"), `model` "MT60 RS", `kit`; 1.9: `load` `{code:"69", kg:325}` and `speed` `{code:"H", kmh:210}` (empty arrays for kits or missing data); empty array for non-tires. The product name never changes |
| `\Motored\Core\Api::active_bike_bar()` | Catalog motorcycle bar (1.7): with `?moto=` the `.motored-compat-bar` (`__actions` with `__change` "Elegir otra moto" opening the garage and `__clear` "Quitar moto", `__title`, `__count`, `__sizes`, `__positions` with `__tab`, `__switch`), otherwise the cache-safe `.motored-garage-cta` mount (`__lead`, `__link`); '' when it does not apply. Printed once per request: a theme that prints it above the catalog takes it from its default place above the grid. AJAX filters replace `.motored-compat-bar` wherever it sits, so do not wrap it in `[data-motored-swap]` |
| `\Motored\Core\Api::active_filter_labels()` | Values of the active catalog filters for headings (1.4), e.g. `["Michelin", "Rodado 17", "En stock"]` |
| `do_action( 'motored_location_trigger' )` | The theme fires it where it renders its own `[data-motored-location-open]` link (1.20); the plugin loads the shipping assets and mounts the location dialog once (not on checkout) |
| `do_action( 'motored_garage_trigger' )` | The theme fires it where it renders a garage link; the plugin mounts the drawer once (not on checkout) |
| `do_action( 'motored_stories_bar' )` | The theme fires it where the mobile Instagram stories bar should appear (e.g. above header, below top bar; 1.23) |
| `apply_filters( 'motored_stories_render_overlay' / 'motored_stories_builder_url' )`, `do_action( 'motored_story_deleted' )`, `motored_story` CPT, `Api::story_media()` / `Api::story_ensure_canvas_post()` / `Api::story_update_from_builder()` / `Api::story_set_overlay()` | Plugin ↔ theme (1.24/1.25/1.28): lets a theme's visual page builder edit each story directly as an internal `motored_story` WP post (without creating theme blocks) on a live 9:16 canvas with all story metadata editable in the builder sidebar; `motored_story` posts and all meta/revisions are permanently deleted when the story expires or is deleted |
| `add_theme_support( 'motored-garage-modal' )` | Theme → plugin (1.3): the garage opens as a centered dialog instead of the side drawer. Same `#motored-garage-drawer` dialog with `.motored-garage-drawer--modal`: close button first, `__header` with `h2 > .motored-garage-drawer__icon` (empty span the theme fills) and `.motored-garage-drawer__lead`; `.motored-garage-page--modal` shows `.motored-garage-current` (`__links`, `__link`, `__sep`, `__remove`, `__name`, `__primary`), `.motored-garage-others` (`__title`, `__list`, `__item`, `__name`, `__use`), `.motored-garage-pick` (the selector, `__cancel`) and `.motored-garage-guest--inline` (`__title`, `__login`) |
| `apply_filters( 'motored_bike_product_grid_html', null, $ids, $position )` | Plugin → theme (1.21): lets the theme render the compatible tire list on `motored_bike` pages (e.g. a responsive horizontal slider) from the ordered `$ids` (capped at 24) and `$position` (`front`, `rear`, `kit`). Return `null` to keep the default WooCommerce loop |
| `apply_filters( 'motored_bike_page_fallback', true, $post_id )` | Plugin → theme (1.22): a singular `motored_bike` page whose content lost `[motored_moto]` gets the whole page appended; return `false` while a page builder edits the content so it shows only its own editable elements |
| `apply_filters( 'motored_bike_page_preview', false, $part )` | Plugin → theme (1.22): outside a `motored_bike` page, `[motored_moto part="…"]` renders nothing; return `true` (e.g. while a page builder edits the layout block on its own) and it previews the most recently changed indexable motorcycle instead of an empty element |
| `MOTORED_CORE_VERSION` | Plugin is active |

## 4. JavaScript (both directions)

| Surface | Direction | Meaning |
|---|---|---|
| `window.Motored.garage.version` | plugin → theme | `1` |
| `window.Motored.garage.active()` | plugin → theme | `{ slug, label }` of the active motorcycle, or `null` |
| `window.Motored.garage.bikes()` | plugin → theme | `[{ slug, label }]` |
| `document` event `motored:garage` | plugin → theme | The garage changed; read it again through the API |
| `document` event `motored:filters-loading` | plugin → theme | An AJAX catalog swap started (`detail.url`). `motored:filters-updated` follows, or a full page load to `detail.url` if the request fails. The theme may show a progress indicator (1.2) |
| `document` event `motored:filters-updated` | plugin → theme | The catalog was replaced by AJAX. `detail.url`, `detail.root` (new grid). The theme re-attaches its behaviors on `root` and closes its off-canvas filter panel |
| `window.Motored.shipping` | plugin → theme | 1.20, where the shipping assets load: `version` `1`; `get()` `{ postcode, state, place, zone, freeFrom, perk }` or `null` (`freeFrom`: lowest amount with free delivery, 0 = always, -1 = none); `open()` the location dialog; `set( postcode )` Promise of `get()` |
| `document` event `motored:location` | plugin → theme | The customer's postcode changed (1.20). `detail` = `Motored.shipping.get()` or `null` when removed |
| `document` event `motored:shipping` | plugin → theme | A shipping quote was shown (1.19). `detail`: `{ postcode, state, zone, free, options: [{ name, free, pickup, eta, benefit }] }` (`free` = a delivery, not pickup, is free). The postcode is remembered in this browser and quoted again on the next product page. The theme may show the benefit elsewhere |
| `document` event `motored:stories-open` / `motored:stories-close` | plugin → theme | The fullscreen story viewer opened (`detail.index`) or closed (1.23) |

The garage script loads on every page that fires `motored_garage_trigger`, except checkout (performance
budget). There `window.Motored` is absent and the theme shows its empty state.

## Not part of the contract (private)

Option names, table names, REST routes, localStorage/sessionStorage keys, `window.motoredGarage*`,
`window.motoredCompatCfg`, `window.motoredUi`, private CSS custom properties, PHP classes other than `Api`.

## Planned (not implemented yet)

- Theme-overridable storefront templates (`locate_template( 'motored/<file>.php' )`, as WooCommerce does).
  Today storefront markup is built in PHP renderers; markup changes go through the plugin.
