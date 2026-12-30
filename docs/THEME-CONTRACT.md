# Theme contract (engine / skin)

Contract version: **2.26** (`Motored\Core\Api::CONTRACT`; guarded by `tests/Unit/Support/ThemeContractTest.php`).

**2.26** The catalog kit hint adds a structured count. The cache-safe garage CTA can preserve explicit kit intent with data-catalog-position and render one contextual link when the theme declares motored-catalog-compact-actions. Existing label/url and standard CTA markup remain supported. Directional kit headings follow the actual front/rear query.

**2.25** Classic checkout starts without a selected gateway. Plan options can expose
`data-motored-preview-gateway` to select the corresponding Mercado Pago gateway.
Plans require an explicit compatible selection. Six and three installments and cash precede other counts. Cash remains
visible alongside card plans when Checkout Pro is available.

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
| `--motored-story-ring-start` / `-mid` / `-end` | Instagram-style gradient ring on unseen floating story bubble (1.23) | `#feda75` / `#d62976` / `#962fbf` |
| `--motored-story-seen-color` | Ring color on already-viewed floating story bubble (1.23) | 26% of `currentColor` |
| `--motored-story-card-radius` | Corner radius of vertical story carousel cards (2.19) | `8px` |
| `--motored-story-nav-bg` / `--motored-story-nav-hover-bg` | Background and hover background of carousel prev/next arrows (2.19) | `#222222` / `#111111` |
| `--motored-story-nav-color` | Icon color of carousel prev/next arrows (2.19) | `#ffffff` |
| `--motored-story-pin-bg` | Background of pinned corner badge on story cards (2.19) | `--motored-accent-color` |
| `--motored-story-pad-inline` / `--motored-story-pad-inline-sm` | Horizontal padding inside carousel viewport on desktop / mobile (2.19) | `56px` / `16px` |
| `--motored-story-max-width` | Max width of the story carousel viewport (2.19) | `1536px` |
| `--motored-overlay-color` / `--motored-on-overlay-color` | Background and text of the full-screen tire finder (2.0) | dark translucent / `#fff` |
| `--motored-overlay-accent-color` / `--motored-on-overlay-accent-color` | Active tab, chips, counts and "Show tires" on the finder, and the text on it (2.0) | on-overlay / `#111` |

The optional plugin setting "accent color" prints `:where(:root){--motored-accent-color:…}` (zero
specificity), so a theme value always wins.

## 2. Markup (plugin → theme)

- **Shortcodes:** `[motored_buscador]` (`layout="tabs|split"`: "by motorcycle" (brand > model > year) and "by size" (width > aspect ratio > rim) selects; 1.17: `show="moto"` or `show="size"` renders only that search, without tabs, so each can be placed on its own; 2.0: `layout="smart"` is the header field that opens the full-screen tire finder, see "Tire finder (2.0)"; the 1.16 `smart="yes"` tab was removed and the attribute is ignored), `[motored_filtros]` (`layout="quick"` (1.4): the
  bar above the grid with the quick filters (the "In stock" toggle was removed; `?stock=1` still works), `.motored-quick*`),
  `[motored_compat_selector]`, `[motored_compat_list]`, `[motored_mi_garage]`, `[motored_moto]` (1.22: `part="hero|sizes|versions|front|rear|kits|pair|legend|trust|faq|links"` renders one section alone in its own `.motored-bike-page.motored-bike-page--part.motored-bike-page--{part}` root, nothing when the section is empty; `title="…"` overrides the heading of sizes, front, rear, kits, legend and faq, `{count}` = number of tires, 1.33 also `{moto}`; no `part` = the whole page as before. 1.33: `part="head"` (never in the whole page) prints the page's only H1 with its breadcrumb; per-section options `show="…"` (comma list of pieces: head `crumbs`, `title`; hero `stock`, `price`, `installments`, `shipping`, `jumps`, `garage`, `shop`; sizes `hint`; front / rear / kits `more`; pair `kits` = show it next to ready-made kits too), `layout="inline|table"` (sizes, default `inline`) or `"grid|slider"` (tire rows, default `grid`), `columns` / `columns__md` / `columns__sm` (tire rows, 1–6) and `text="…"` (head kicker, tire row empty-state message, trust note); see "Motorcycle page (1.33)" below),
  `[motored_medida]` (1.34: `part="head"` breadcrumb + H1 + what the size means on a size page, or the `/medidas/` header on that archive; `part="hub"` every size page grouped by rim; no `part` = the size page body), `[motored_bike_hub]` (1.34: `part="head|directory|sizes|faq"` on `/cubiertas-para/` and brand hubs; no `part` = the whole hub body), `[motored_payment_plans]`, `[motored_install_gallery]`,
  `[motored_envio]` (1.19, optional `product="ID"`: the shipping box anywhere, printed once per page),
  `[motored_google_login]` (2.4, `label=""`, `redirect=""`: the "Continue with Google" button on its own, see "Google sign-in (2.4)"),
  `[motored_ubicacion]` (1.20, `layout="inline|bar"`: the customer's postcode trigger, see "Customer location"),
  `[motored_stories]` (1.23/1.24/1.27, `layout="strip|fab"`, optional `title="…"`, `labels="no|yes"` default `"no"`): 24-hour Instagram-style stories bar (`.motored-stories-strip--no-labels` when labels are hidden) or floating bubble; `[motored_story_music]` (1.26, `audio_id`, `title`, `artist`, `start`, `style="dark|light"`): Story music/sound sticker synced to slide duration.
  The theme exposes them in UX Builder (`inc/builder/shortcodes/motored.php`).
- **BEM classes are public API.** Block roots: `.motored-search`, `.motored-filters`, `.motored-compat-*`,
  `.motored-garage-*`, `.motored-bike-*`, `.motored-notify-*`, `.motored-plans`, `.motored-plans-dialog`,
  `.motored-install-gallery`, `.motored-ig-*`, `.motored-plans--loop` / `.motored-plans-cash*` (1.5, payment block on
  product cards: list line and transfer price; compact since 2.20, no dialog button on cards; 1.8: the product page `.motored-plans`
  also prints `.motored-plans-line__amount` and `.motored-plans-cash` after the line, kept in sync on variations), `.motored-finder*` (2.0), `.motored-search-bikes` (2.7). 2.12: the filter
  sidebar lists position, brand, riding style, width, aspect ratio, rim and offers first; load index, speed rating,
  construction and tube sit inside one `details.motored-acc.motored-acc--more` ("Más filtros técnicos", open only while
  one of them is active) > `summary.motored-acc__btn` + `div.motored-acc__panel.motored-acc__panel--more` > the usual
  `details.motored-acc` per facet. Renaming one
  is a breaking change. 2.0 removed the smart-search dropdowns `.motored-suggest__*`, `.motored-trending__*`,
  `.motored-search__suggest*`, `.motored-search__option`, `.motored-search__clear` and `.motored-search__panel--smart`.
- **Global search (2.17):** `[motored_buscador layout="global"]` renders an editable WooCommerce search form
  in `.motored-search--global[data-motored-global-search]` with an anchored `.motored-search__dropdown`.
  It shares the finder’s motorcycle model, year, version, position, garage, size and kit selection logic.
  `GET /motored/v1/finder/products?q=…` returns a bounded preview from `ProductSearch` plus catalog-backed
  suggested queries and category archives. A native product search works without JavaScript.
- **Global search clear control (2.18):** `.motored-search__global-field` includes
  `button.motored-search__clear[data-finder-clear]` (hidden while empty) before the submit button so shoppers can
  reset the field cleanly on desktop and mobile. Global search uses the responsive anchored dropdown on all
  viewports (no DOM reparenting or fullscreen sheet).
- **Tire finder (2.0):** `[motored_buscador layout="smart"]` prints `div.motored-search.motored-search--smart[data-motored-search-open]` >
  `form.motored-search__form--smart` (a real `?s=…&post_type=product` search, the no-JS / checkout fallback) >
  `div.__smart-wrap` > `span.__icon` + `input.motored-search__input[aria-haspopup=dialog]` (read-only once the script
  runs). Any element with `[data-motored-search-open]` (optional value `moto` or `size` = tab to open) opens the
  finder; a theme that renders its own one fires `do_action( 'motored_search_trigger' )` and keeps a real `href`.
  Clicking, Enter or typing in the field opens it with the typed text. The plugin prints, once, in the footer
  `dialog#motored-finder.motored-finder[data-tab="moto|size"]` (`.is-loading`) > `div.__inner` > `div.__top`
  (`img.__logo` from `motored_finder_logo`, `p.__title`, `form.__dismiss` > `button.__x`), `div.__tabs[role=tablist]` >
  `button.__tab[data-finder-tab="moto|size"]` (`.is-active`, `svg.__tab-icon`), `form.__form` > `div.__field`
  (`span.__placeholder` for multi-line wrapping prompts + `input.__input`), `div.__body` > `div.__chips` (`__chips--grouped` on the initial screen, holding `div.__chip-group.__chip-group--garage` > `p.__chip-heading` "Mi Garage" + `div.__chip-row` > `span.__chip.__chip--garage[data-bike-style]` (`.is-active` on the active bike) > `button.__chip-pick` (`span.__chip-icon`, `strong.__chip-value`) + `button.__chip-remove`; and `div.__chip-group.__chip-group--recent` > `p.__chip-heading` "Última búsqueda" + `div.__chip-row` > `span.__chip.__chip--recent` > `button.__chip-pick` + `button.__chip-remove`) >
  `button.__chip` (`__chip-name` "Marca:", `strong.__chip-value`, `__chip-x`), `p.__label` (uppercase step title),
  2.1: `span.__loading[aria-hidden]` (a spinning ring shown while `.is-loading`; its `::before` is free for the
  theme's loading mark), `ul.__list[role=listbox][aria-busy]` > `li.__option` (`.is-bike`, 2.1
  `.is-kit` with `span.__main` "Kit" as a tag, `.is-search`, `.is-active`, 2.7 `.is-usage`: "Cubiertas doble propósito
  (mixtas)" / "Cubiertas con tacos (off-road)", the catalog filtered by `filter_uso`; 2.10: only when the text names no
  motorcycle, never in a motorcycle list) > `span.__main` + `span.__rest` +
  `span.__meta`. All finder flows go straight to the catalog without a summary screen: Motorcycle (brand or model > year as `ul.__list.is-grid` of buttons, skipped when only one; version step when several cover that year > front / rear / kit with counts, click saves the bike in Mi Garage and opens `?moto=…&pos=…`; when a bike has no tires in stock, the list shows the no-stock notice and a link row to its motorcycle page) and Size (most stocked sizes when empty, unit sizes, rim-only rows, and exact kit pairs `?kit_medida=…`; clicking any row opens the filtered catalog directly). Typing a size on `moto` switches to `size`, and typing a motorcycle name on `size` switches to `moto`. 2.3: `li.__option.is-brand` (tire brand suggestion: `span.__main` brand label + `span.__meta`
  count) links to the shop filtered by `?product_brand=<slug>`; shown when the typed text matches a tire brand and no
  motorcycle or size; a plain `li.__option` "Try again" (no modifier) shows when the motorcycle data fails to load. 2.3
  lazy styles: the page loads only the small header-field stylesheet; the dialog stylesheet is added by the finder script
  on first intent or idle, so a theme must not depend on the `motored-finder` style handle (its own CSS for
  `.motored-finder*` keeps working). 2.3 accessibility: tabs have ids `motored-finder-tab-moto|size` and the tabpanel is
  `aria-labelledby` the active tab; `ul.__list` has `tabindex="-1"` and takes focus after a motorcycle is chosen (the phone
  keyboard closes) with `aria-activedescendant` on it; the dialog and list draw no focus outline, the `.is-active` row is
  the indicator. 2.3 analytics: the finder emits the `finder_open` event. Never on checkout. Tokens: overlay, on-overlay, overlay-accent, on-overlay-accent, radius
  (result box and button), pill-radius (chips and the kit tag).
- **Search intent (2.7):** the finder and the store search read the riding style in the text ("mixtas", "doble propósito",
  "doble terreno", "on/off" = dual purpose, `pa_uso` trail; "tacos", "taqueras" = knobby, trail / enduro / cross) and the
  tube ("sin cámara" / "con cámara"), and ignore tire nouns and filler ("cubierta", "para", "moto"…) when matching a
  motorcycle, so "cubierta royal enfield interceptor con tacos" finds the Interceptor. A riding style alone lists the
  `li.__option.is-usage` row in the finder. No new token or markup the theme must style.
- **Search page motorcycle suggestions (2.7):** on a product search (`?s=…&post_type=product`) whose text names a
  motorcycle, when it found nothing or answered through that motorcycle, WooCommerce's `woocommerce_before_shop_loop` /
  `woocommerce_no_products_found` (priority 5) print once `section.motored-search-bikes.motored-search-bikes--results|--empty`
  > `p.__title` ("¿Buscás cubiertas para tu moto?" / "Encontramos estas motos"), `p.__lead`, `ul.__list` > `li.__item` >
  `a.__link[data-moto]` (the motorcycle page, or the catalog `?moto=` without one) > `span.__name` > `strong.__brand` +
  model, `span.__years`, `span.__cta` ("Ver cubiertas que le van"); at most 4. Structural CSS `assets/css/search-bikes.css`
  (inlined, search pages with suggestions only). Tokens: line, soft, muted, link, focus, radius.
- **Payment methods dialog rows (1.15, 2.2):** `.motored-plans-dialog` starts with `form.__dismiss` > `button.__x`
  (corner close, `aria-label` "Cerrar"; 1.20: the only close, the footer `form.__actions` > `button.__close` was
  removed, and every storefront dialog close (plans, location, share cart, Mi Garage, shipping perk) holds the same
  thin X svg) and each row is `tr.__row.__row--cash|free|fixed` (one payment /
  installments without surcharge / with surcharge) > `th.__name` + `td.__amount` > `span.__main`, `br`,
  `small.__detail`. Installment rows name the plan by its count ("3 cuotas") + `span.__tag` ("Sin interés" /
  "Cuotas fijas") and show an optional `span.__discount` in red before the installment amount, then "Total $X" as
  the detail. The one-payment row shows the plan name, its total and "10% OFF" as the detail.
- **Shipping calculator (2.16):** below Add to cart (priority 35, or `[motored_envio]`) the product page prints
  `.motored-ship[data-motored-ship][data-product]` (starts `[hidden]`, the script shows it; `.is-loading`,
  `.has-result`, `.is-today|is-tomorrow|is-later`) > `form.__form` (postcode label, `input.__postcode`, `button.__calculate`), `p.__status[role=status]`, then the quoted `button.__trigger[data-motored-ship-open][aria-haspopup=dialog]` >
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
  `.is-free` (button tinted ok). Only when the quote includes delivery and pickup: `p.__pickup[data-motored-ship-pickup]` > `__pickup-icon`
  (store) + `__pickup-text` > `__pickup-head` (`__pickup-name` "Retiro en local", `__pickup-price` "Gratis",
  `span.__eta.__pickup-eta` pill once a postcode is known) + `__pickup-detail` (benefit); hidden before a postcode or without a matching pickup. Cart and checkout rate labels (1.20) are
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
- **Free shipping tag (1.20):** right above the price of product cards (`woocommerce_after_shop_loop_item_title` 9;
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
- **Motorcycle page (1.33):** `[motored_moto part="head"]` prints `header.motored-bike-head` > `nav.motored-bike-crumbs[aria-label]` > `ol.__list` > `li.__item` (links; the last one `span[aria-current=page]`), then `h1.motored-bike-head__title` > `span.__kicker` ("Cubiertas para", or `text`) + the bike name (the page title without its "Cubiertas para" lead); 1.34: then `p.motored-bike-head__answer` ("La Benelli TRK 502 usa de fábrica una cubierta delantera 120/70ZR17 y una trasera 160/60ZR17.", show piece `answer`, nothing without factory sizes). The FAQ opens with "¿Qué cubiertas le van a la …?" (factory sizes + stock, lowest price and tire brands). The hero (`div.motored-bike-hero`) holds `div.__badges` > `span.motored-bike-hero__stat.motored-bike-hero__stat--stock|price|installments|shipping` (the stock count is `strong.motored-bike-hero__num`) and `div.__nav` > `nav.motored-bike-hero__jumps[aria-label]` > `a.__jump` (kits only when there are kits) + `div.__actions` > `button.motored-bike-hero__garage[data-motored-use-bike]` (the garage script hides it, `[hidden]`, once the bike is the active one), `span.motored-bike-hero__chip[data-motored-bike-chip][hidden]` ("En tu garage") and `a.motored-bike-hero__shop` (catalog filtered by the bike, only with stock). Sizes `layout="inline"`: `section.motored-bike-sizes.motored-bike-sizes--inline` > `h2.__label` + `ul.__list` > `li.__item` > `span.__axis`, `strong.__size`, `span.__meta` (construction · index); `layout="table"` keeps the table and leaves out a column no row fills. Tire rows: `p.motored-bike-section__more` ("see all") when there are more than 24 or `show="more"`. Complete the set: `.motored-bike-pair__card` > `a.__media` > `img.motored-bike-pair__img` + `span.__body` (`__pos`, `__title`, `__price`); the front/rear pair prefers one brand. Related links: `p.motored-bike-links__group` > `span.__label` + `a.motored-bike-links__link` (no separators). The plugin's product card rules are zero-specificity fallbacks (`:where()`), so the theme's own catalog cards win without overrides.
- **Hubs and size pages (1.34):** `[motored_bike_hub part="head"]` and `[motored_medida part="head"]` print the same `header.motored-bike-head` (`--hub` / `--size`) > `nav.motored-bike-crumbs` + `h1.motored-bike-head__title` (brand hub: `span.__kicker` "Cubiertas para motos" + brand) + `p.motored-bike-head__answer`. Brand hub body: `div.motored-bike-hub.motored-bike-hub--brand` > `h2.motored-bike-hub__title` + `ul.motored-bike-hub__models.motored-bike-hub__models--cards` > `li.__model` > `a.__link` > `span.__name` + `span.__sizes` > `span.__size` > `span.__axis`; `section.motored-bike-hub__common` > `ul.motored-bike-hub__tags` > `li.__tag` > `a` > `strong.__tag-size` + `span.__tag-meta`; `section.motored-bike-faq` > `details.motored-bike-faq__item`. Size page body: `div.motored-bike-page.motored-size-page` > tire row, `section.motored-size-explain` (`p.__text`, `p.__note`), `section.motored-size-equivs` and `section.motored-size-bikes` (both `ul.motored-bike-hub__tags`), FAQ. `/medidas/` hub: `div.motored-size-hub` > `section.__group` (one per rim) > `h2.motored-bike-hub__title` + `ul.motored-bike-hub__tags`. The plugin prints FAQPage / ItemList JSON-LD for the default layout, so a theme layout that leaves out the FAQ part should not exist (keep `part="faq"` or the size page body). The main query of these hubs loads one post without a row count and `/page/N/` 301s to the first page (the directory is never paginated). No plugin CSS for them: the theme styles them.
- **Stories card carousel (2.19):** `do_action( 'motored_stories_bar' )` and `[motored_stories layout="strip"]` print `.motored-stories-strip` > `.motored-stories-strip__viewport` > `button.motored-stories-strip__nav--prev[data-motored-stories-strip-prev]` + `.motored-stories-strip__track` (horizontal scrollable 9:16 portrait rounded cards `.motored-stories-strip__item` > `.motored-stories-strip__card` with `108×192` `<img>`, hover scale zoom, and top-right `.motored-stories-strip__pin` badge on pinned stories; hidden scrollbars, no pagination dots, no edge-fade mask) + `button.motored-stories-strip__nav--next[data-motored-stories-strip-next]` (`24×44px` sharp rectangles shown only while overflowing). Frontend customer publish UI (`+ Your story`, viewer `+` button, `#motored-stories-upload` dialog) is removed while backend moderation stays available. `wp_footer` prints the draggable floating button `.motored-stories-fab` (`--left`/`--right`) and native `<dialog>` `#motored-stories-viewer.motored-stories-viewer` (with `.motored-stories-viewer__pin` badge on pinned slides). Never loads on checkout.
- **Checkout API payment plans (2.22):** PaymentPlans supports both Mercado Pago Checkout Pro (`woo-mercado-pago-basic`) and Checkout API (`woo-mercado-pago-custom`, card plans only). `.motored-plan-selector` exposes `data-motored-gateway`, `data-motored-plan-id`, `data-motored-plan-max`, `data-motored-plan-type` and `data-motored-plan-excl-credit`; each `.motored-plan-option__input` exposes `data-plan-max`. When Checkout API is chosen, selecting cash switches to Checkout Pro if available. `assets/js/checkout-plans.js` (vanilla, `defer`, < 3 KB) handles the extra plans toggle, the gateway switch, installment `<select>` capping (`#form-checkout__installments` and `select[id^="mp-super-token-installments-select-"]`) and Super Token row hiding (also on `order-pay` via `window.motoredOrderPlan`).
- **Shipping promise, free-shipping progress bar and checkout clarity (2.23):**
  - Product shipping quotes (2.25) show ONE `ul.motored-ship__list`: without shippable cart items, the product quote; with them, the projection of this product and quantity plus the cart (note "Estimado para este producto más lo que tenés en el carrito…"). When that projection cannot be evaluated, `p.motored-ship__empty` with the fallback link `.motored-ship__cart-link` replaces the list. No method is preselected. `.motored-ship__section`, `--cart`, `--projected` and `__section-title` ("En tu carrito" / "Si agregás N más") are no longer printed.
  - Free-shipping progress bar (cart, mini-cart and discrete checkout status line; classic templates only, Store API rates still apply in Blocks): `.motored-ship-progress.motored-ship-progress--{cart|mini|checkout}.is-{no_postcode|progress|achieved}` with `__head`, `__icon`, `__msg`, `__pct`, `__track` (`role="progressbar"`), `__fill` (`--motored-progress`), `__action` (`[data-motored-location-open]`), persistent sr-only `__live` (`role="status" aria-live="polite"`) outside replaced fragments, and checkout table wrapper `tr.motored-ship-progress-row`.
  - Shipping rate kind indicator on classic cart/checkout labels: `span.motored-ship-rate__head--pickup|--delivery` > `span.motored-ship-rate__title` (`span.motored-ship-rate__name` + `span.motored-ship-rate__kind`) + `span.motored-ship-rate__price`.
  - Checkout plan and total clarity: `.motored-plan-selector__scope` (explains that discounts/installments apply to products only when shipping > 0), `.motored-plan-selector__note` (Mercado Pago continuation note for cash/transfer plans), rounded installments marked approximate across PDP, loops and cart (`ProductView` optional `x: true` flag and `Presenter::line()`), plan amounts labelled as "Productos", cart block scope/shipping context elements (`.motored-plans-line__scope` and `.motored-plans-cash__total` computed strictly from shared PaymentPlans and WooCommerce rules, falling back to "Shipping not included yet" when unresolved), and `.motored-checkout-total` (`[data-motored-checkout-total]`, `__plan`, `__row`, `__label`, `__value`, `__updating`) printed right before `#place_order` using WooCommerce's authoritative cart total.
  - Cart floating perk suppression: `.motored-ship-perk` is omitted on the cart page because the zone's pickup benefit is already integrated inside the pickup rate label.
- **Storefront audit fixes (2.20):**
  - Stock is a strict precondition for `.motored-ship-tag`, `[motored_envio]` and the product shipping widget (`is_in_stock()` checked on both server and client).
  - Global search product previews (`GET /motored/v1/finder/products`) sort in-stock items ahead of out-of-stock ones, expose `in_stock`, append `Out of stock` metadata when unavailable, and mark unavailable dropdown options with `.is-out-of-stock`.
  - `Api::catalog_subject()` adds `in_stock` and `out_of_stock` integer totals so themes can disclose availability breakdowns in the catalog H1 without altering breadcrumb headings or SEO.
  - Product compatibility banners support explicit consulted-motorcycle context (`.motored-compat-badge__context`, `.motored-compat-badge__saved.is-ok|.is-no`) without overwriting the customer's saved Mi Garage bike (`window.motoredGarageConsult` for plugin scripts).
  - Kit technical information always prints `motored_kit_contents` (never assuming inner tubes are included) plus one `table.motored-kit-comparison` row (`motored_kit_comparison`: Característica | Delantera | Trasera, with row headers Medida, Modelo, Carga y velocidad, Construcción, Cámara). The combined full size stays on `motored_full_size`. A shared tube value is one cell (`colspan="2"`). A missing load/speed index says it is not specified.
  - Cart payment plans append `.motored-plans-note` explaining that the plan and final total are confirmed at checkout.
  - `.motored-plan-selector.is-loading` provides a structural skeleton state while checkout payment plans synchronize.
  - `.motored-plan-selector.has-extra` marks the checkout plan selector when non-primary plans exist; extra plans carry `.motored-plan-option--extra` and are collapsed when scripting is enabled behind `button.motored-plan-selector__toggle[data-motored-plans-more]` (adding `.is-expanded` when opened). Checked and `.is-selected` rows remain visible even when collapsed.
  - Zero-result product searches render `.motored-search-bikes--empty` with optional `.motored-search-bikes__sizes` (`.motored-search-bikes__sizes-title`, `.motored-search-bikes__size-list`, `.motored-search-bikes__size-item`, `.motored-search-bikes__size-link`) and `.motored-search-bikes__help` > `.motored-search-bikes__wa` WhatsApp link. Empty searches with matching models offer version links only; other nearby stocked sizes are explicitly not equivalent. The global search/finder also suggests similar stocked sizes on unmatched size queries and appends `.motored-finder__option.is-help` (or OEM sizes) when no tires match.
  - Loop product cards (`.motored-plans--loop`) omit `.motored-plans-link` and do not enqueue the payment-methods dialog on archives (keeping cards compact; the dialog remains on single product and cart).
- **Google sign-in (2.4):** when the module is on and configured, guests get `div.motored-google-login.motored-google-login--login|register|shortcode` >
  `a.motored-google.motored-google--login|register|checkout|shortcode[rel=nofollow]` (`span.__icon` = the official multicolor "G" svg,
  `span.__label` "Continue with Google" / "Sign up with Google") + (login and register only) `p.motored-google-login__divider` > `span` ("or with your
  e-mail"). The box is printed by WooCommerce's own `woocommerce_login_form_start` and `woocommerce_register_form_start` hooks, so it appears
  in the theme's account lightbox, My Account and the checkout login form (skipped there while the checkout card shows). On checkout, before the
  form (`woocommerce_before_checkout_form` 5), guests get `p.motored-google-checkout.motored-google-checkout--line`:
  "Already have an account?", a My Account link, and the Google button. My Account > account details (`woocommerce_after_edit_account_form`) prints for a linked customer
  `section.motored-google-account` > `p.__status`, `form.__form` > `button.__unlink`, `p.__note`. The button follows Google's brand
  guidelines (white, grey border, dark label); it is full width inside forms and the card. Tokens: line, muted, surface, radius, focus. Notices
  from the sign-in result use WooCommerce notices on the page the customer lands on. The result query argument, the OAuth routes and the
  cookie are private. Nothing prints for logged-in visitors, on order-pay or order-received. The plugin loads `google-login.css` only where one of these prints.
- **WhatsApp button (1.13):** `a.motored-wa` (`--right` / `--left`) fixed at the bottom of every page when enabled
  (not on cart / checkout by default) > `__icon` (WhatsApp glyph, currentColor) + `__label` (hidden under 550px).
  Optional tokens `--motored-wa-color` (background, fallback deep WhatsApp green `#0a7d5a`, AA with white text) and `--motored-on-wa-color` (icon/text).
- **Invoicing data (1.30):** the classic checkout billing group gets the native WooCommerce fields
  `billing_motored_tax_id` ("DNI o CUIT", text, priority 22), `billing_motored_invoice_a` ("Necesito factura A",
  checkbox, 24, when enabled), each `p.form-row` with `.motored-invoice-field` + `--tax-id|--invoice-a`.
  Requesting an A invoice requires a CUIT. The plugin does not register a business name input.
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
  to the catalog filtered by the bike and that axis (`?moto=…&pos=…`). In `--no` the badge prints `__title`
  ("Esta cubierta no sirve para tu X"), `__sizes`, and in `__actions` an `a.__link` "Ver cubiertas que sirven (N)"
  (left out when N is 0; a `__meta` "Todavía no tenemos cubiertas para tu X." replaces it) + the garage `__link`.
- **Product banner (1.10):** at the top of the product summary (priority 3), `.motored-promo-banner` holds
  `__link` (only with a link) > `__img` (full-size image, animated GIFs keep moving) and, with an end date and the
  countdown on, `__countdown[data-motored-countdown="<ms>"]` > `__ends` ("Termina en") + four `__unit` >
  `__num[data-u="d|h|m|s"]` + `__lbl`. The banner gets `[hidden]` when the countdown reaches zero. Optional
  token: none (the countdown band uses `--motored-soft-color`). 2.11 designed banners: every banner (the product's own
  or the general one) is a private `motored_banner` post edited in the theme's builder; it prints
  `.motored-promo-banner.motored-promo-banner--design` > `div.__design` (the post content: shortcodes / blocks, read
  with `get_post_field( 'post_content' )` so a builder previewing it can swap it for its live editor) + the same
  `__countdown`. The product's "Banner del producto" box only chooses general / this product's / none and has
  "Diseñar banner" / "Editar diseño" / "Quitar diseño"; Motored > Banners only has "Mostrar el banner general" and the
  same buttons. Image, link and effects live in the design; the end date and the countdown band are the design post's
  meta `_motored_banner_until` (local "Y-m-d H:i"; "dd/mm/aaaa hh:mm" and a date alone, ending 23:59, are read too)
  and `_motored_banner_countdown` (`yes` | `no`), registered with sanitizing and meant for the builder's settings
  sidebar. Designing a product's banner also sets it to "Usar el banner de este producto". Image banners made before
  2.11 become designs once, on `admin_init` (image as background, same link, end date and countdown). Hooks for the
  theme's builder: `motored_product_banner_builder_url`, `motored_product_banner_preview`,
  `motored_product_banner_seed` (table below).
- **Data attributes:** `[data-motored-garage-open]` on any link opens the garage drawer (its `href` is the
  no-JS fallback); `[data-motored-filters]` marks the filter sidebar; `[data-motored-swap="key"]` (1.4) on any
  element outside the grid that depends on the active filters (catalog title, sort form, tag tiles, the quick bar): after an
  AJAX filter change the plugin replaces it with the element of the same key in the new page; `[data-motored-ajax]` (1.18) on a catalog link or container opts same-origin links into the plugin's AJAX catalog swap and loading events (`motored:filters-loading` / `motored:filters-updated`), alongside the motorcycle bar tabs/clear/switch and Mi Garage CTA links.
- **Compatibility slot (2.5):** a confirmed match for the active motorcycle fills the theme's
  `[data-motored-fit-slot]` inside a loop product (`.product`) with `.motored-compat-badge--icon.motored-compat-badge--ok`.
  The badge carries `data-bike-style="sport|touring|trail|scooter|custom|motocross"` (style of the active motorcycle, same slugs as the Mi Garage API `style`) so the theme draws the same icon as its header Mi Garage item; it holds a fallback inline bike icon (`__icon`) and a tooltip (`__tip`) shown on hover, keyboard focus or tap
  (`.is-open`; tap elsewhere or Escape closes it). Its text is also the badge's `aria-label`. The slot stays empty
  without a confirmed match. Themes can place the slot over the image, outside the product link.
- **Catalog bars (2.12):** `[motored_filtros layout="positions"]` prints the position bar in the quick bar's markup:
  `div.motored-quick.motored-quick--positions[data-motored-quick][data-motored-swap="motored-positions"]` >
  `div.__popular` > `span.__title` ("Posición") + `ul.__list` > `li` > `a.motored-opt` (`.is-active`, `aria-pressed`) or,
  for the current "Todas", `span.motored-opt.is-active[aria-current]` > `__box` + `__label` + `span.motored-opt__cnt`
  ("(13)", left out for "Todas" while a position is on). With a motorcycle it drives `?pos=` (one at a time), otherwise
  the `pa_posicion` filter; counts follow the other active filters. Theme supports: `motored-position-bar` (the theme
  prints that bar: the sidebar leaves out its "Position" group, and `Api::active_bike_bar()` / the default bar become
  `div.motored-compat-bar.motored-compat-bar--compact`, `[hidden]` while the bike has tires there, otherwise only
  `p.__empty` + the `__notify` mount); `motored-quick-in-sidebar` (the sidebar shortcode/widget prints the quick bar,
  `div.motored-quick[data-motored-quick]`; 2.15: inside `aside.motored-filters`, as its first child, above
  `div.motored-filters__head`; its links apply at once, also in the mobile panel).
- **Riding style bar and quick suggestions (2.12):** `[motored_filtros layout="usage"]` prints the `Api::usage_tiles()`
  values as `div.motored-quick.motored-quick--usage[data-motored-quick][data-motored-swap="motored-usage"]` (same
  children as the position bar, several can be on); the position bar is left out when there is a single position and
  none is on. The quick filters (`.motored-quick__popular` of the quick bar) suggest only values that narrow the current
  results (0 < count < total: with a motorcycle or a size, values every tire shares are left out), ranked by how often
  shoppers use them (persistent object cache counters, 60 days; by product count without one), at most 2 per filter and
  5 in all, active ones first (an active width / aspect ratio / rim is left out: the size is the heading). Usage names
  ("Trail / Adventure", "Sport / Pista"…) come from the plugin, whatever the stored term names say.
- **Filter groups (2.15):** each `details.motored-acc` summary is `span.motored-acc__name` + `span.motored-acc__count`
  (only while values of that filter are on: their number, `aria-label` "N seleccionados") + `span.motored-acc__icon`;
  the active values are listed first in every group. Theme support `motored-filters-expanded`: every main group starts
  open (motocard.com); the technical facets inside "Más filtros técnicos" stay folded unless one is on. The quick bar
  title (`span.motored-quick__title`) reads "Filtros más usados"; with `motored-quick-in-sidebar` it sits inside the panel
  (see "Catalog bars (2.12)").
- **Catalog heading (2.16):** `Api::catalog_subject()` adds `heading` for the resolved motorcycle, motorcycle kit, size or pair. SEO and the theme H1 share it. The catalog bar carries `data-fit-profile` for the validated `data-moto` so loop indicators follow the URL independently of the saved garage.
- **Footer contact (2.16):** `Api::whatsapp_url()` returns the current WhatsApp button link or an empty string when hidden. The button and footer reuse the same memoized result.
- **Riding style tiles (2.12):** `Api::usage_tiles()` (PHP table) gives the "Uso" values of the current results; a
  theme that prints them as tiles declares `add_theme_support( 'motored-usage-tiles' )` and the filter sidebar leaves
  out its own "Uso" group (catalog and product search). A product tag whose name equals an "Uso" value name
  (`/etiqueta-producto/adventure/`, `?product_tag=adventure`) answers 302 (temporary while the mapping settles) to the same catalog with
  `?filter_uso=trail&query_type_uso=or` (keeping `moto` / `pos`); other tags keep their pages.
- **Catalog URLs:** native WooCommerce filters plus `?oferta=1`, `?stock=1` (1.4, only products in stock),
  `?moto=`, `&pos=`, `?kit_medida=` (one size: kits with it on either axle; 2.1: `A+B`, the exact front + rear pair in
  either order, sizes in natural order, e.g. `90/90-21+120/80-18`).
- **E-mails** use `wc_get_template_html()`, so the theme can override them in `woocommerce/emails/motored-*.php`.

## 3. PHP (plugin → theme)

| Surface | Meaning |
|---|---|
| `\Motored\Core\Api::CONTRACT`, `Api::supports( '1' )` | Contract version check |
| `\Motored\Core\Api::garage_url()` | Mi Garage URL for the current visitor |
| `\Motored\Core\Api::tire_card( $product )` | Technical card title of a tire (1.5): `size` "160/60R17 69H TL" (kits "120/70ZR17 + 160/60ZR17"), `model` "MT60 RS", `kit`; 1.9: `load` `{code:"69", kg:325}` and `speed` `{code:"H", kmh:210}` (empty arrays for kits or missing data); empty array for non-tires. The product name never changes |
| `\Motored\Core\Api::product_title( $product )` | Display name of a product (2.6): the standardized name the SEO module also gives search engines, built from the tire attributes, front size first: "Cubierta Pirelli 110/80-18 58T TT MT60", "Kit de cubiertas Metzeler 120/70ZR17 + 160/60ZR17 Roadtec SE 01". Products that are not indexed tires get their plain name. Plain text (the theme escapes it); the product name never changes. The theme prints it on product cards and as the product page title |
| `\Motored\Core\Api::active_bike_bar()` | Catalog motorcycle bar (1.7): with `?moto=` the `.motored-compat-bar` (`__actions` with `__change` "Elegir otra moto" opening the garage and `__clear` "Quitar moto", `__title`, `__count`, `__sizes`, `__positions` with `__tab`, `__switch`), otherwise the cache-safe `.motored-garage-cta` mount (`__lead`, `__link`); '' when it does not apply. Printed once per request: a theme that prints it above the catalog takes it from its default place above the grid. AJAX filters replace `.motored-compat-bar` wherever it sits, so do not wrap it in `[data-motored-swap]` |
| `\Motored\Core\Api::catalog_subject()` | What the catalog shows, for its heading (2.12): `{ moto, size, kit, search, labels, heading }`: motorcycle label, complete size ("110/70-17"), kit pair label, product search text, and the values of the other active filters ("Delantera", "Pirelli"; the motorcycle, kit and size parts are left out). Empty strings / array when nothing applies |
| `\Motored\Core\Api::catalog_kits_hint()` | Contextual link to front + rear kits matching the currently filtered single tire size (`{ label, url, count }` or `null`, structured count in 2.26). Themes rendering it near the catalog title declare `add_theme_support( 'motored-kits-hint-in-header' )` so the filter panel omits `.motored-filters__kits`. High-cardinality facets (`>= 8` options) render an inline `[data-role="facet-search"]` filter input |
| `\Motored\Core\Api::usage_tiles()` | Riding style tiles (2.12): `[{ slug, label, count, active, url }]`, the `pa_uso` values with products in the current catalog or product search results (moto, position, brand… applied; the other styles keep their counts while one is on), plus the active ones; `url` toggles the value (several can be on, `query_type_uso=or`). Empty when the catalog filters are off or elsewhere. Pair with `add_theme_support( 'motored-usage-tiles' )` (the sidebar then drops its "Uso" group) |
| `\Motored\Core\Api::active_filter_labels()` | Values of the active catalog filters for headings (1.4), e.g. `["Michelin", "Rodado 17", "En stock"]` |
| `\Motored\Core\Api::search_finder()` | 2.3: mounts the finder like the action below and returns whether it is available (`false`: module off, checkout, AJAX fragment, after `wp_footer`). A theme renders its `[data-motored-search-open]` trigger (with `aria-haspopup="dialog"`) only on `true`; guard with `method_exists` for older plugins |
| `do_action( 'motored_search_trigger' )` | The theme fires it where it renders its own `[data-motored-search-open]` element (2.0); the plugin loads the finder assets and prints `#motored-finder` once (not on checkout). Still works; it cannot tell the theme whether the plugin mounted, so prefer `Api::search_finder()` |
| `apply_filters( 'motored_finder_logo', '' )` | Plugin → theme (2.0): logo URL shown at the top of the tire finder (it sits on the dark overlay); `''` = the "Encontrá tus cubiertas" title |
| `do_action( 'motored_location_trigger' )` | The theme fires it where it renders its own `[data-motored-location-open]` link (1.20); the plugin loads the shipping assets and mounts the location dialog once (not on checkout) |
| `do_action( 'motored_garage_trigger' )` | The theme fires it where it renders a garage link; the plugin mounts the drawer once (not on checkout) |
| `do_action( 'motored_stories_bar' )` | The theme fires it where the mobile Instagram stories bar should appear (e.g. above header, below top bar; 1.23) |
| `apply_filters( 'motored_product_banner_builder_url', $url, $design_id, $product_id )`, `apply_filters( 'motored_product_banner_preview', 0, $product )`, `apply_filters( 'motored_product_banner_seed', '', $owner, $image_id, $link )`, `motored_banner` CPT + meta `_motored_banner_until` / `_motored_banner_countdown` | Plugin → theme (2.11): designed product banners. `builder_url`: where "Diseñar banner" / "Editar diseño" goes (default the post editor; `$product_id` is the owner or, for the general banner, the newest published product, 0 when none) — a theme returns its builder on that product page. `preview`: return the `motored_banner` id being edited on this product page and the plugin prints it whatever the banner settings say (checked against `edit_post`). `seed`: starter content of a new design (`$owner` product id, 0 = general; `$image_id` / `$link` the old image banner when it is being migrated, else 0 / ''; '' = the plugin's fallback, the image as plain HTML). The theme shows the two meta keys in its builder's settings sidebar. `motored_banner`: private (no URL, search, sitemap or menu), product capabilities, `post_parent` + `_motored_banner_owner` = product id (0 = general); deleted with its product or by "Quitar diseño". The plugin never knows which builder edits it |
| `apply_filters( 'motored_stories_render_overlay' / 'motored_stories_builder_url' )`, `do_action( 'motored_story_deleted' )`, `motored_story` CPT, `Api::story_media()` / `Api::story_ensure_canvas_post()` / `Api::story_update_from_builder()` / `Api::story_set_overlay()` | Plugin ↔ theme (1.24/1.25/1.28): lets a theme's visual page builder edit each story directly as an internal `motored_story` WP post (without creating theme blocks) on a live 9:16 canvas with all story metadata editable in the builder sidebar; `motored_story` posts and all meta/revisions are permanently deleted when the story expires or is deleted |
| `add_theme_support( 'motored-garage-modal' )` | Theme → plugin (1.3): the garage opens as a centered dialog instead of the side drawer. Same `#motored-garage-drawer` dialog with `.motored-garage-drawer--modal`: close button first, `__header` with `h2 > .motored-garage-drawer__icon` (empty span the theme fills) and `.motored-garage-drawer__lead`; `.motored-garage-page--modal` shows `.motored-garage-current` (`__links`, `__link`, `__sep`, `__remove`, `__name`, `__primary`), `.motored-garage-others` (`__title`, `__list`, `__item`, `__name`, `__use`), `.motored-garage-pick` (the selector, `__cancel`) and `.motored-garage-guest--inline` (`__title`, `__login`) |
| `apply_filters( 'motored_bike_product_grid_html', null, $ids, $position, $args )` | Plugin → theme (1.21): lets the theme render the compatible tire list on `motored_bike` pages (e.g. a responsive horizontal slider) from the ordered `$ids` (capped at 24) and `$position` (`front`, `rear`, `kit`). 1.33: `$args` `{ layout: 'grid'\|'slider', columns, columns__md, columns__sm }` from the section options (0 = theme default). Return `null` to keep the default WooCommerce loop |
| `apply_filters( 'motored_bike_page_fallback', true, $post_id )` | Plugin → theme (1.22): a singular `motored_bike` page whose content lost `[motored_moto]` gets the whole page appended; return `false` while a page builder edits the content so it shows only its own editable elements |
| `apply_filters( 'motored_bike_page_preview', false, $part )` | Plugin → theme (1.22): outside a `motored_bike` page, `[motored_moto part="…"]` renders nothing; return `true` (e.g. while a page builder edits the layout block on its own) and it previews the most recently changed indexable motorcycle instead of an empty element |
| `\Motored\Core\Api::bike_page_tokens( $post_id = 0 )` | Plugin → theme (1.33): raw values a page builder may print in its own text on a motorcycle page: `{moto}`, `{marca}`, `{modelo}`, `{anos}`, `{medidas}`, `{stock}`, `{precio_desde}`, `{cuotas}`, `{catalogo_url}`, `{url}` (0 = the queried page, or the preview bike while `motored_bike_page_preview` returns true for `'tokens'`); empty array elsewhere. The caller escapes them |
| `apply_filters( 'motored_seo_org_logo', '' )` | Plugin → theme (1.32): fallback Organization logo URL for JSON-LD and default Open Graph image when the SEO module's own logo setting and WordPress' `custom_logo` theme mod are empty (e.g. a theme that stores its logo in its own option). Return a full image URL or `''` |
| `apply_filters( 'motored_admin_experience_menu_items', $items )` | Theme → plugin, admin only. Admin experience menu items (2.8; additive priority support in 2.9): the theme or a Motored module declares an admin menu entry, so the store owner can configure its visibility and organization in WooCommerce > Ajustes > Motored > Experiencia administrativa. Add `$items['<stable_id>'] = array( 'slug' => '<native-menu-slug>', 'group' => 'storefront', 'label' => <translated>, 'default' => 'yes'\|'no' )`; optional `parent` targets a submenu and optional `priority` (integer `0..9999`) supplies its default order in Commercial/Custom mode. Existing 2.8 declarations remain valid. Only the native menu presentation changes: the screen, route, permissions, post type, items, templates and builder stay. Fired only on admin screens; with the plugin off nothing calls it |
| `MOTORED_CORE_VERSION` | Plugin is active |

## 4. JavaScript (both directions)

| Surface | Direction | Meaning |
|---|---|---|
| `window.Motored.garage.version` | plugin → theme | `1` |
| `window.Motored.garage.active()` | plugin → theme | `{ slug, label, shortLabel, style }` of the active motorcycle, or `null` (2.13: `shortLabel` is the compact, identifiable name for tight slots such as a header icon label — "Brand Model" when short, else "Model", falling back to `label` without its trailing year range; 2.14: `style` is mapped from the model's `pa_uso` riding style or inferred automatically into one of the 6 canonical icon groups `'sport' \| 'touring' \| 'trail' \| 'scooter' \| 'custom' \| 'motocross'`) |
| `window.Motored.garage.bikes()` | plugin → theme | `[{ slug, label, shortLabel, style }]` |
| `document` event `motored:garage` | plugin → theme | The garage changed; read it again through the API |
| `document` event `motored:filters-loading` | plugin → theme | An AJAX catalog swap started (`detail.url`). `motored:filters-updated` follows, or `motored:filters-error` if the request fails. The theme may show a progress indicator (1.2) |
| `document` event `motored:filters-updated` | plugin → theme | The catalog was replaced by AJAX. `detail.url`, `detail.root` (new grid), plus `detail.activeCount` and `detail.total` (2.16 additive, read from `[data-motored-filters]` `data-active-count` / `data-total`). The theme re-attaches its behaviors on `root`, updates filter count badges, and closes its mobile filter panel |
| `document` event `motored:filters-close` | plugin → theme | The shopper tapped the mobile "View N products" button with no pending changes (2.16 additive). The theme closes its filter panel without re-fetching |
| `document` event `motored:filters-error` | plugin → theme | An AJAX catalog swap failed (`detail.url`, `detail.error`, 2.16 additive). The plugin displays an inline `[role="alert"]` message inside `[data-motored-filters]` without forcing a reload loop |
| `window.Motored.shipping` | plugin → theme | 1.20, where the shipping assets load: `version` `1`; `get()` `{ postcode, state, place, zone, freeFrom, perk }` or `null` (`freeFrom`: lowest amount with free delivery, 0 = always, -1 = none); `open()` the location dialog; `set( postcode )` Promise of `get()` |
| `document` event `motored:location` | plugin → theme | The customer's postcode changed (1.20). `detail` = `Motored.shipping.get()` or `null` when removed |
| `document` event `motored:shipping` | plugin → theme | A shipping quote was shown (1.19). `detail`: `{ postcode, state, zone, free, options: [{ name, free, pickup, eta, benefit }] }` (`free` = a delivery, not pickup, is free). The postcode is remembered in this browser and quoted again on the next product page. The theme may show the benefit elsewhere |
| `document` event `motored:finder-open` / `motored:finder-close` | plugin → theme | The full-screen tire finder opened (`detail.tab`: `moto` or `size`) or closed (2.0). The theme may pause its own sticky or floating elements |
| `document` event `motored:global-search-open` / `motored:global-search-close` | plugin → theme | The anchored search panel opened or closed (2.17). The paired theme keeps its navigation and filter panels independent |
| `document` event `motored:global-search-focus` / `motored:global-search-dismiss` | theme → plugin | Focus the visible global search (optional `detail.tab` hint), or close its suggestions (2.17) |
| `document` event `motored:stories-open` / `motored:stories-close` | plugin → theme | The fullscreen story viewer opened (`detail.index`) or closed (1.23) |

The garage script loads on every page that fires `motored_garage_trigger`, except checkout (performance
budget). There `window.Motored` is absent and the theme shows its empty state.

## Not part of the contract (private)

Option names, table names, REST routes, localStorage/sessionStorage keys, `window.motoredGarage*`,
`window.motoredCompatCfg`, `window.motoredUi`, private CSS custom properties, PHP classes other than `Api`.

### Empty product searches

A rendered search panel replaces the native WooCommerce notice for that loop only. The header help link and the search panel use the same green WhatsApp button with a white label on hover and focus.

### Newsletter (2.21)
`[motored_newsletter source="footer"]` renders a self-contained form. Default source is shortcode. The public selectors are `.motored-newsletter`, `.motored-newsletter__row` and `.motored-newsletter__feedback`. Core provides structural styles, --motored-focus-color, live feedback, consent, privacy link and conditional assets. Themes own placement and color. Keep the feedback area reserved. No form on checkout or while disabled. Never cache the wc-ajax endpoint.

## Planned (not implemented yet)

- Theme-overridable storefront templates (`locate_template( 'motored/<file>.php' )`, as WooCommerce does).
  Today storefront markup is built in PHP renderers; markup changes go through the plugin.
