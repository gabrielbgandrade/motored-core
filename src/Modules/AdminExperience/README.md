# Module: AdminExperience

## Purpose
Keeps the WordPress admin focused on running the store: organizes known side-menu entries and can hide selected menu
items, WordPress dashboard boxes and toolbar shortcuts, through native WordPress APIs. It changes presentation only,
never data, permissions, post types, taxonomies, REST routes, rewrites or public URLs.
Off by default; everything is applied at runtime, so switching it off, restoring, or deactivating the plugin brings the
original admin back immediately. Settings: WooCommerce > Ajustes > Motored > Experiencia administrativa.

## Public contracts
- Filter `motored_admin_experience_menu_items` (theme contract 2.9, backward-compatible with 2.8,
  `docs/THEME-CONTRACT.md`; `array<string,array{slug,parent?,group,label,default?,priority?}>`): lets the theme or a Motored module declare a configurable
  menu entry. Id `[a-z0-9_]+` (setting key `hide_menu_<id>`), `slug` = menu slug, optional `parent` = submenu of that
  slug, `group` = `commercial` | `storefront` | `motored` | `system` (unknown → `motored`), `label` translated,
  `default` `yes` = hidden once the admin experience is on (anything else = visible), optional `priority` is bounded
  to `0..9999` and supplies the default order. The stable identifier is the array key; custom title and visibility are
  stored in the one module option. Native capability and navigation behavior stay with WordPress/WooCommerce; the
  filter cannot grant access or inject arbitrary URLs. An item with the same slug and
  parent as a detected content type replaces it. Malformed items are dropped; `index.php` is protected. Call `__()` in
  the callback: the filter only runs after `init` (admin_menu / settings screen). The store theme uses it for its
  Portfolio (`themes/flatsome/inc/post-types/post-type-ux-portfolio.php`).
- Detected content types: every post type with `show_ui` and its own top-level menu (`show_in_menu === true`) that is
  not built in, `product`, `shop_*` or `motored_*` is listed by itself as `type_<post type>` with its own menu name,
  visible by default. No theme is named or detected (AGENTS.md rule 9).
- `Navigation::group_labels()` / `Navigation::items()`: one catalog shared by settings, visibility and ordering.
  Existing filter declarations remain compatible; unknown menu entries are never removed or recreated.
- `Dashboard::PRIORITY` (999 on `wp_dashboard_setup`): core box visibility and optional commercial overview.
  Existing WordPress and third-party widgets retain their native registrations and screen options.
- `Config::CAPABILITY` (`manage_options`): who may change the admin experience.

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `admin_menu` @ 9999 | admin | `remove_menu_page()` / `remove_submenu_page()`; Dashboard fallback link when WooCommerce is hidden | verified (local WP 7.2 / WC 11.3.2, VERIFY #156) |
| `wp_dashboard_setup` @ 999 | admin | `remove_meta_box()` of core boxes; `remove_action( 'welcome_panel', 'wp_welcome_panel' )` | verified (local, VERIFY #157) |
| `admin_bar_menu` @ 999 | admin | `WP_Admin_Bar::remove_node()`; "+ New" re-pointed to Product | verified (local, VERIFY #158) |
| `woocommerce_admin_field_motored_admin_experience_restore` | admin | restore row inside the section | verified (same pattern as Google sign-in, local) |
| `admin_post_motored_admin_experience_restore` | admin-post | restore handler | verified (local) |
| `motored_status_rows` | admin | "Experiencia administrativa: Activado/Desactivado" | own |

## Data model
One option `motored_admin_experience` (autoload=false, `Options`). No tables or meta. Short-lived aggregates below.
`uninstall.php` removes it with the other `motored_*` options (only when "Delete data on uninstall" is on).

## Store policy (must-use plugin)

The Motored installation uses a **separate, standalone copy** of `bin/mu-plugins/motored-admin-experience.php`
at `wp-content/mu-plugins/motored-admin-experience.php`. Install the file directly, not a loader pointing into
`bin/` (excluded from the release ZIP). `bin/build-zip.sh` emits it as `build/motored-admin-experience.php`
next to the ZIP: upload it once to `wp-content/mu-plugins/`; later releases only need the ZIP unless the policy changes. Keep Motored Core active: it provides the actual screens and enforces
the `MOTORED_ADMIN_EXPERIENCE_POLICY` array. The MU file defines preferences only.

With this policy, interactive admin reads and proposed updates resolve to the same fixed configuration; the
section, restore handlers and fallback settings link are not registered, even for administrators. Commercial
navigation, Motored dashboard, current-month preset (`month`), all seven sections and simplified toolbar are fixed in code.
The GET period changes the current view only. Change the managed file to revise policy. Removing it restores
the existing database configuration and settings UI. All settings and restore instructions below describe
standalone installations without the policy.

## Configuration keys
Edited in the section above (administrators only). Nothing is secret.

| Key | Default | Effect |
|-----|---------|--------|
| `enabled` | `no` | master switch; off = original admin |
| `customize_menu` | `yes` | apply `hide_menu_*` (needs `enabled`) |
| `menu_mode` | `original` | `original` preserves native order; `commercial` applies catalog group order; `custom` also applies saved group/order/title controls |
| `dashboard_type` | absent | `original` unless legacy `simplify_dashboard=yes`, then `simplified`. Explicit `original` wins; invalid values are Original. `motored` requires explicit selection. |
| `dashboard_period` | `last7` | `today`, `yesterday`, `last7`, `last30`, `month`, `previous`; custom dates apply to one GET only |
| `show_{summary,trend,bestsellers,statuses,inventory,recent,shortcuts}` | `yes` | independent sections, only in Motored mode |
| `customize_admin_bar` | `no` | apply `hide_bar_*` (needs `enabled`) |
| `hide_menu_posts` / `_comments` | `yes` | Posts `edit.php`, general Comments `edit-comments.php` |
| `hide_menu_{pages,media,woocommerce,products,marketing,analytics,appearance,plugins,users,tools,settings}` | `no` | `edit.php?post_type=page`, `upload.php`, `woocommerce`, `edit.php?post_type=product`, `woocommerce-marketing`, `wc-admin&path=/analytics/overview`, `themes.php`, `plugins.php`, `users.php`, `tools.php`, `options-general.php` |
| `hide_menu_<id>` of a declared item | the item's `default` | e.g. `hide_menu_portfolio` (`edit.php?post_type=featured_item`, declared by the store theme with `default` `yes`) |
| `hide_menu_type_<post type>` | `no` | detected content types, e.g. `hide_menu_type_blocks` (UX Blocks) |
| `hide_widget_{welcome,news,quick_draft,at_a_glance,activity}` | `yes` | welcome panel, `dashboard_primary`, `dashboard_quick_press`, `dashboard_right_now`, `dashboard_activity` |
| `hide_bar_{wp_logo,new_post,comments}` | `yes` | toolbar nodes `wp-logo` (with About/WordPress.org/Documentation/Support), `new-post`, `comments` |

So turning on only "Activar experiencia administrativa Motored" hides Posts, general Comments and (with the store
theme) Portfolio; the dashboard and toolbar change only when their own switch is also on. Under another theme the
portfolio entry, if any, is a detected content type and stays visible until ticked.

## Main flows
- **Catalog:** `Navigation::items()` = WordPress/WooCommerce items + detected content types + the contract filter
  (later items with the same slug replace earlier ones) → sanitized. Shared by the menu and the settings screen.
- **Menu order:** `custom_menu_order` / `menu_order` use official WordPress filters only in explicitly selected
  Commercial or Custom mode. Known entries are sorted into `commercial` / `storefront` / `motored` / `system` groups;
  only their existing menu/separator slots are permuted; unknown plugin entries remain in place and retain their relative
  order. Existing native separators are moved to group boundaries; none are created. Ties retain their current order.
  Priorities are clamped to `0..9999`; invalid modes/groups fall back to Original/catalog defaults. Custom titles are
  text-sanitized and applied only to native top-level labels.
  Capabilities, routes, callbacks, submenus, URLs and active-menu data are not rewritten.
- **Menu visibility:** `admin_menu@9999` → master + `customize_menu` on? → `Navigation::hidden( items(), settings )` →
  `remove_menu_page()` (or `remove_submenu_page()` for items with a parent). WordPress then removes duplicated
  separators. When `woocommerce` is hidden, `add_submenu_page( 'index.php', …, 'manage_options',
  'admin.php?page=wc-settings&tab=motored&section=admin_experience' )` keeps a way back to these settings.
- **Upgrade compatibility:** the new `menu_mode` defaults to `original`, including for existing Phase 1 options that
  lack the key. Existing `hide_menu_*` settings are unchanged. Selecting Original restores native order without
  changing visibility. Restore still deletes only the module option.
- **Restore organization:** a separate capability+nonce-protected action deletes only `menu_mode`, `menu_group_*`,
  `menu_order_*` and `menu_title_*` keys from the shared option; all visibility, dashboard and toolbar preferences stay.
- **WooCommerce:** Orders, Products, Customers, Coupons, Reviews, Analytics, Marketing and Settings remain on their
  native WooCommerce screens. No additional sidebar Orders entry is synthesized.
- **Dashboard:** `wp_dashboard_setup@999` (runs before `wp-admin/index.php` checks the welcome panel) → remove the
  ticked core boxes in `normal` and `side`.
- **Toolbar:** `admin_bar_menu@999` (only `is_admin()`) → remove ticked nodes; without `new-post`, "+ New" links to
  `new-product` (or the first remaining entry; empty menu removed).
- **Restore:** "Restaurar administración original" (inside a `<details>`, confirmation checkbox) posts to
  `admin-post.php` → `manage_options` + nonce `motored_admin_experience_restore` → `Options::delete(
  'admin_experience' )` → redirect with `motored_admin_experience_notice=restored`. Nothing else is deleted.
  "Restaurar organización predeterminada" uses its own nonce/action and removes navigation-only keys.

## Commercial dashboard

`WooCommerce > Ajustes > Motored > Experiencia administrativa`: turn on the master switch, choose `Tipo de
escritorio > Motored`, save, then open `Escritorio`. Both Simplified and Motored respect selected core box removals.
The latter requires `manage_woocommerce` or the native dashboard remains intact. Select Original to revert just
the dashboard. The global restore deletes preferences only; derived values expire without being served while off.

- `wp_dashboard_setup` gates `admin_enqueue_scripts` and `all_admin_notices@100` (after notices, before the
  native columns). A normal section there spans the available width without a dismissible welcome panel restricted
  to theme editors or rewriting user layouts. Shared `AdminAssets`/`Ui`, a GET form and static SVG with a daily
  table; no new JS, request endpoint, polling, external HTTP or jobs. Non-authorized sections are omitted.
- `DashboardPeriod` uses WordPress local midnight through 23:59:59 inclusive. Rolling windows include today.
  Comparison uses the same number of preceding calendar days, except previous month vs its preceding full month.
  Today is partial against a full day. Custom dates are strictly validated, ordered, not future and at most 90 days.
  A missing or nonpositive comparison base has no percentage. Change = (current − prior) / prior × 100.
- `DashboardHistory` needs `view_woocommerce_reports` as well. `DashboardSales` dispatches WooCommerce GETs
  in process, retaining REST permissions. `/wc-analytics/reports/orders/stats` uses the store's Analytics date
  setting (default paid), registered statuses minus Analytics exclusions (normally pending, cancelled, failed)
  and always excludes cancelled/failed. Unregistered historic statuses are omitted. `net_revenue` includes discounts
  and native refund adjustments and excludes shipping and tax. `orders_count` counts parents, not refund rows.
  Ticket is net / orders, undefined at zero; native `avg_order_value` omits refund rows from its numerator. Daily
  bars use the same net field, fill missing days with zero and support negatives. Amounts use `wc_price`; no FX.
- Import health (`reports/import/status`, `imports/status`) is shared across both periods. Known backfills,
  failed/overdue imports, inaccessible routes, malformed totals or inconsistent interval sums mean unavailable,
  not zero. No import history cannot prove completeness. Scheduled imports may lag. Older WooCommerce without
  these endpoints keeps operational cards. `Support\Cache` bucket `dashboard_sales`, 90 s for valid numeric results
  only, scoped by site/user, dates, time zone, currency, Analytics date setting, statuses and import snapshot.
  Capabilities and import health are checked before cache reads. TTL bounds immediate-mode changes; no write hooks.
- Best sellers: `/wc-analytics/reports/products`, `items_sold` descending, at most five positive net quantities
  grouped by product, with `net_revenue` for those items. The product report uses creation dates, not necessarily
  the summary's paid date. Returns follow Analytics product attribution. WC 11.3.2 does not expose `status_is` on
  this REST schema: apply `woocommerce_analytics_products_query_args` during dispatch only, removed in `finally`.
  Reuse report permissions, import health and the 90-second cache with a separate key. Resolve titles and edit
  URLs at display time; deleted/unreadable products fall back to the report ID. An empty short period offers a
  temporary 30-day view.
- `DashboardOperations` requires `edit_shop_orders` and `edit_others_shop_orders` for current counts and recent
  orders. `OrderUtil::get_count_for_type` groups native statuses, including extensions. Processing is a status,
  not a fulfillment assumption. `wc_get_orders` loads at most five newest orders; `edit_shop_order` checked per ID
  before outputting name, number, date, status, original total in order currency and `get_edit_order_url()`.
  No PII in module caches. `OrderHooks::order_screen_id()` selects HPOS `status` vs classic `post_status`.
- Inventory requires `edit_products`, `edit_others_products`, `read_private_products`, `view_woocommerce_reports`.
  Three `wc_get_products` ID queries (one row, paginated totals) count published parents, out-of-stock parents
  and on-backorder parents, not quantities. Simple, variable and grouped products follow their own stock status.
  WooCommerce's out-of-stock **list** additionally discovers parents with unavailable variations. The independent
  `DashboardInventory` alert uses `/wc-analytics/reports/stock/stats` lowstock: distinct published/private products
  and variations with tracked quantity, in stock, above the no-stock threshold and at/below individual or global
  threshold. Not additive with parent counts. Unavailable when management is off or the endpoint fails.
  WooCommerce owns stock and status cache invalidation. No direct ERP or order-table queries.
- Quick links honor hidden parent preferences and native capabilities. Internal plugin-only extension points v1:
  `motored_admin_dashboard_links_v1` filters translated label => URL; `motored_admin_dashboard_sections_v1`
  runs after cards. Contributors must check capabilities before data access, escape output and link only to
  registered screens. Native widgets can still use `wp_add_dashboard_widget`. No theme API change (2.9).

## Performance and security notes
- Loads on interactive admin requests only (`is_admin() && ! is_ajax()`): never storefront, REST, AJAX, wc-ajax,
  cron or WP-CLI. Outside the explicit commercial overview, PHP only, one primed option read for admin chrome.
  See VERIFY #159–#160 for measured costs, scope and staging gaps.
- Visibility is not authorization: hidden screens still open from their URL for users whose capabilities allow it,
  and WordPress/WooCommerce keep enforcing their own capabilities. No role or capability is created or changed.
- Section, fields and both restore actions require `manage_options`; the WooCommerce form save is protected by
  `woocommerce-settings` + `SettingsTab::save()`; restore by its own nonce + capability + confirmation. Notice text
  comes from a fixed list (the URL code is never printed). Logs: user ID only.
- Comments: only the `edit-comments.php` menu is hidden. Comment support, product reviews (Productos >
  Valoraciones), moderation, counts and the WooCommerce APIs are untouched.
- Portfolio: only its menu is hidden; the theme's post type, taxonomies, UX Builder elements, templates and rewrite
  rules are untouched. The plugin does not know the post type: the theme declares it (contract 2.8).

## How to test
- Unit: `tests/Unit/Modules/AdminExperience/` — contexts, registration without I/O, defaults, catalog slugs, detected
  content types (visible, WooCommerce/Motored excluded), theme declaration replacing the detected entry and hiding the
  portfolio by default, each setting, switch-off = no change, WooCommerce fallback link, filter sanitizing, dashboard boxes, toolbar (storefront
  untouched, essentials kept, "+ New" re-pointed), fields/autoload, three modes, ordering, separator boundaries,
  unknown/stale menus, invalid and duplicate priorities, capability-preserving title changes, both scoped restore
  actions, status row.
- Manual: `docs/STAGING-CHECKLIST.md` "Admin experience".

## Known limitations
- Hidden screens are still reachable by URL and from links inside other screens (by design: visibility, not
  authorization). Real deactivation of a feature is a separate, future capability.
- One experience for everyone in Phase 1; per-role experiences are Phase 4.
- Group names are ordering categories, not visual menu headings: WordPress has no native API for labeled group headers.
  Only existing separators are repositioned; no empty/fictitious entries are inserted. Orders are not promoted to a
  duplicate top-level menu.
- The "De un vistazo" box also carries the theme's portfolio counters: hiding the box hides them too.
- Hiding the whole WooCommerce menu also hides Orders, Customers and WooCommerce Settings from the menu (the screens
  keep working). In a browser with HPOS enabled, a temporary runtime filter (saved option unchanged) hid the root menu:
  Orders list/detail/new and Analytics routes returned 200; Analytics in-app navigation and active selection worked;
  Orders had no active entry because its parent was hidden. A WooCommerce `customer-effort-score` unload Permissions
  Policy console violation appeared on some order/customer routes; the duplicate Marketing store error was seen only
  with Marketing open. Neither is attributed to AdminExperience; see VERIFY #156.
- Menu slugs of third parties (WooCommerce React pages) can change in future versions; a changed slug simply stops
  being hidden (never an error).
- Content types registered with `show_in_menu` pointing at another menu (submenus) are not detected; their owner can
  declare them with `parent` through the filter.

## Changelog
- 0.3.0 — 2026-12-16 — Motored dashboard, legacy selector, commercial preset isolation and detached restore forms.
- 0.2.0 — 2026-12-15 — Phase 2: Original/Commercial/Custom modes, native menu ordering, custom group/priority/title
  controls, backwards-compatible Original default, tests and docs. Phase 1 visibility remains intact.
- 0.1.0 — 2026-12-15 — Phase 1: module, settings section, menu/dashboard/toolbar visibility, restore, tests. Theme
  content types detected generically; the store theme declares its Portfolio through contract 2.8.
