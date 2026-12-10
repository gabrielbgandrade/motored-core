# CatalogFilters Module (`Motored\Core\Modules\CatalogFilters`)

Theme-agnostic motorcycle tire search, faceted sidebar filters and a full-screen tire finder for **Motored Neumáticos**, cleanly integrated with `Motored\Core\Modules\Compatibility`.

## Features
- **Home Search `[motored_buscador layout="tabs|split" show="both|moto|size"]`** (default `tabs`; `show="moto|size"` renders one search alone, without tabs, contract 1.17; the 1.16 `smart` attribute is ignored since 2.0):
  - **By motorcycle:** reuses Compatibility REST endpoints (`/compat/brands`, `/compat/brands/{id}/models`, `/compat/models/{id}/years`, `/compat/bike/{slug}`), shows loading/empty/error states inline, and saves to `Mi Garage`.
  - **By tire size:** any-order `Width` / `Aspect ratio` / `Rim` cascade 100% client-side using `GET /motored/v1/filters/sizes` with HTTP caching and one load per page (the versioned route remains available); imperial widths (`4.10-18`) disable `Aspect ratio` (`— no profile`); rim-only search supported.
  - **Responsive layout:** container-query-driven `split` mode stacks cleanly under `780px`, renders 3-column field rows (`2x2` when a variant selector opens) without clipping or orphan inputs, and aligns styled action buttons.
- **Tire finder (contract 2.0, `SearchFinder`):** `[motored_buscador layout="smart"]` is the header search field. It stays a real `?s=...&post_type=product` form (no-JS and checkout fallback); clicking, Enter or typing in it opens a full-screen dark `<dialog id="motored-finder">` printed once in the footer. Tabs: **Motorcycle** (type a brand or model: `GET /motored/v1/finder/bikes?q=` over one cached grouped index `CatalogRepository::finder_model_index()`, rate-limited, HTTP-cacheable, at most 40 models; then year when the model has several versions, then front / rear / both / kit with counts from `/compat/bike/{slug}`) and **Size** (the `/filters/sizes` combos filtered in the browser, most stocked first when empty, rim-only rows). The summary shows the facts and "There are N tires that match your search" with "Show tires" (the motorcycle goes to Mi Garage and `?moto=…&pos=…`; sizes open the catalog with `filter_ancho/perfil/rodado`). Kits (2.1): `/filters/sizes` also returns `kits` (`{k, f, r, c}`: canonical pair,
front, rear, listed kits; `FacetEngine::kit_pairs()` over `ProductIndexRepository::kit_size_pairs()`, one query cached
per catalog version for at most an hour), so "120/80-18 + 90/90-21" lists only that pair and opens
`?kit_medida=90/90-21+120/80-18`. The last summary is kept in `localStorage` and shown again on reopening ("Nueva
búsqueda" forgets it); the placeholders type themselves (static with reduced motion); `span.__loading` shows while
a step loads. Any `[data-motored-search-open]` element opens it; a theme fires `do_action( 'motored_search_trigger' )` to load it. Assets load only where the trigger is rendered, never on checkout or wc-ajax. The 1.16 smart tab and the `/filters/suggest` and `/filters/trending` dropdowns were removed.
- **Shop search `?s=` (`ProductSearch`):** query words match as whole words or word prefixes, never inside other words or numbers (`3` does not match `130/80` or SKU `DUN-635103`; `trail` matches `Trailmax` only as a prefix). Short words and short numbers (≤2 chars, ≤3 digits) count only as whole words and never in descriptions. Precision tiers: words typed in order inside the tire **model** (`pa_linea`, kit lines) → only that model (`trail 3` → Scorpion Trail 3, `tourance next` → Tourance Next); else every word as a whole word in SKU / model / title / specs; else prefixes and descriptions. The grid and the sidebar counts keep only the best tier. Words no product explains (`klx 300`, `tornado`) are looked up in the motorcycle catalog: the tires that fit it are listed, and the remaining words must still match (`klx300 pirelli`). With `?moto=` the grid keeps the search relevance order.
- **Sidebar Filters `[motored_filtros]` & Classic Widget (`Motored: Catalog Filters`):**
  - 11 disjunctive facets: `Posición`, `Marca`, `Ancho`, `Perfil`, `Rodado`, `Índice de carga`, `Índice de velocidad` (ETRTO order), `Construcción`, `Uso con cámara`, `Tipo de uso`, `Oferta`.
  - Native WooCommerce URLs (`?filter_{slug}=a,b&query_type_{slug}=or`, `?product_brand=a,b`, `?oferta=1`) combined with `?moto=` and `&pos=`.
  - With a motorcycle selected, the compatibility bar and sidebar share one `pos=front|rear|kit` selection. Sidebar position counts use compatible product IDs and respect the other catalog filters. Legacy single-axis links normalize to `pos`; legacy multi-position or combined-axle links keep their taxonomy results until a position is selected in the compatibility bar.
  - Exact kit pair (2.1): `?kit_medida=90/90-21+120/80-18` (also `,`, a space, or the reverse order; `FilterState::canonical_kit()`) lists only the kits whose front and rear are exactly those sizes; an explicit `+` / `,` with an unreadable half lists nothing.
  - Kits by size: when the filters name exactly one size (one width, one rim, at most one profile) and front + rear kits include it, the panel links to `?kit_medida=130/70-17` ("There are also N front + rear kits with 130/70-17"). That view drops the unit-only facets (width, profile, rim, load, speed), keeps brand/sale/motorcycle, intersects `post__in` with `ProductIndexRepository::kit_ids_with_size()` and restricts facet counts the same way (`kit_ids` context). Kits never enter the dimension facets themselves.
  - Head: title ("Your filters"), count badge of active filters, "Clear" link; active filter chips with `×`, result counter, native collapsible accordions, real anchor links (works without JS); with JS, desktop clicks apply immediately via AJAX and mobile batches ticks into `"Apply filters (N)"`.
- **Upgraded Compatibility Product Tab & `[motored_compat_list]`:**
  - Server-side rendered HTML cached by tire specification (`MatchEngine::compatible_motos_for_product()`), grouped by brand in 2 columns, collapsed initially (6 brands), inline cap of 120 items with on-demand REST hydration, instant alias-aware search and client-side `Mi Garage` highlight.

- **Quick bar `[motored_filtros layout="quick"]`:** "In stock" toggle (`?stock=1`, only when WooCommerce shows
  out-of-stock items; grid and counts read `_stock_status` like the snapshot) and up to 6 quick filters from the
  current counts (brand 2, rim 2, width 1, sale 1, active ones always kept). Each link applies at once (AJAX).
  `Api::active_filter_labels()` exposes the chip values for catalog headings.

## Theme contract
- Every `[data-motored-swap="key"]` region outside the grid (theme title, sort form, quick bar) is replaced from the new page after an AJAX swap.
- When an AJAX catalog swap starts the module dispatches `motored:filters-loading` (`detail.url`).
- After an AJAX catalog swap the module dispatches `motored:filters-updated` (`detail.url`, `detail.root`). The theme re-attaches its own behaviors and closes its off-canvas filter panel; the module never calls theme code.
- `catalog-filters.css` owns the structure of the search and the filters, `search-finder.css` the header field and the finder (`.motored-finder*`, dark overlay tokens `--motored-overlay-*`); colors, radii and shadows come from the `--motored-*` tokens set by the theme.

## Option & Defaults
- Option: `motored_catalog_filters` (`autoload=false`), disabled at launch (`enabled = 'no'`).
- `only_in_stock = 'yes'` (always respects WooCommerce's `woocommerce_hide_out_of_stock_items` and catalog visibility).
- `noindex_filtered = 'yes'` (`noindex, follow` via `wp_robots` on filtered URLs).
- `accent_color = ''` (optional hex color feeding `--motored-accent`).

## Performance & ERP Safety
- `CatalogFiltersModule::register()` performs 0 DB queries, 0 option reads and 0 asset enqueues.
- Pages without `[motored_buscador]`, `[motored_filtros]`, `FilterWidget` or `[motored_compat_list]` load 0 CSS and 0 JS.
- `FacetEngine` uses `Support\Cache` ONLY when `Cache::is_persistent()` is true; on miss builds in 1 SQL query over parent products. `on_sale` is resolved live via `wc_get_product_ids_on_sale()`.
- `SnapshotInvalidator` never invalidates on ERP price or stock-quantity updates; uses a dirty flag + 60-second cooldown + concurrency lock.

The sidebar and search set control margins on their own classes. Keep spacing in the accordion padding and the footer, tab, or field gaps so generic theme form rules cannot add another margin.

## Changelog
- 2026-12-10 — Tire finder 2.1: kits by exact size pair (finder + `?kit_medida=A+B`), position "Kit", loading ring (the theme draws its mark), "Ver cubiertas" pending state, kept last search + "Nueva búsqueda", self-typing placeholders, the 2.0 look kept with radius tokens on the result box and button (no logo).
- 2026-12-10 — Tire finder (contract 2.0): the header field opens a full-screen dark finder (motorcycle: brand/model > year > position; size: typed or most stocked) with AJAX steps and a result summary. Removed the smart suggestions dropdown (`/filters/suggest`, `/filters/trending`, `.motored-suggest__*`, `.motored-trending__*`) and the `smart` tab.
- 2026-12-09 — Server load: dirty facet snapshots are served and rebuilt by Action Scheduler (`motored_catalog_snapshot_rebuild`); the search index is one `{ver, docs}` entry rebuilt under a lock (others keep the previous docs), `search()` is memoized per request and queries are capped at 80 chars; `/filters/suggest` limited to 90/min per IP.
- 2026-12-04 — Precise shop search: word-boundary matching, model-phrase / exact / partial tiers (only the best tier is listed), motorcycle lookup only for words the catalog does not explain, relevance order kept with `?moto=`; index key `product_search_index_v3` (new `model_hay`).
- 2026-11-24 — Added cached/memoized search snapshot (`FacetEngine::SNAPSHOT_SEARCH_KEY`, `SnapshotInvalidator` search variant tracking), deterministic `size_combinations()` ordering (B7), and `replace_native_layered_nav` setting via `LayeredNavHooks`.
- 2026-11-20 — Storefront review fixes: lazy REST loading of the search panels (`IntersectionObserver` via `motored-ui.js`), stock counts in the size selects ("120 (14)"), keyboard tabs (arrows/Home/End, roving tabindex), WAI-ARIA combobox for smart search (arrow keys, `aria-activedescendant`, live count), smart Enter (exact size/rim/single motorcycle match goes straight to the filtered shop; otherwise native search), accent/spacing-insensitive suggestions (`Support\SearchText`, cache key `suggest_bikes_v2`), old `motored_sizes_*` localStorage keys cleaned. Sidebar: no reload per click — "Apply filters (N)" sticky button on every width, accordion expansion initialized from active filters; facet counts follow the grid (category archives include child categories, search / brand / tag / attribute archives use the main query base set, out-of-stock follows `woocommerce_hide_out_of_stock_items`); filter links keep the current product taxonomy archive. Styles: `catalog-filters.css` depends on the shared `compat.css` tokens.
