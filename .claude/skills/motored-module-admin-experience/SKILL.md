---
name: motored-module-admin-experience
description: "AdminExperience: native menu, toolbar, restore and opt-in commercial dashboard. Use for changes to this module or configurable Motored admin entries."
---

# Module AdminExperience
Read `src/Modules/AdminExperience/README.md` first (keys, defaults, flows, limitations, roadmap in docs/PROJECT.md).

- Loads only on interactive admin requests (`is_admin() && ! is_ajax()`); `register()` reads no option. Every callback
  reads the option itself and returns early when the master switch (`enabled`, default `no`) or its own switch is off.
- Presentation only: native `custom_menu_order` / `menu_order` in explicit Commercial/Custom modes, plus
  `remove_menu_page()`, `remove_submenu_page()`, `remove_meta_box()`, `WP_Admin_Bar::remove_node()`.
  Never unregister post types/taxonomies, change capabilities or roles, block screens, touch REST, rewrites, comment
  support or WooCommerce reviews. No CSS/JS to hide things.
- Dashboard: preserve legacy `simplify_dashboard` when `dashboard_type` is absent. Only explicit `motored` on
  the site dashboard with `manage_woocommerce` may enqueue shared CSS and register the overview. Check section
  permissions before data/cache. Use `DashboardSales` and `DashboardInventory` for in-process Analytics GETs,
  WC CRUD for orders, no PII in cache. Keep historical periods separate from current operational data.
  Verify the module README, internal v1 extension points, and VERIFY #159–#160 before changing metrics.
- Theme-agnostic (rule 9): never name a theme or hardcode a theme's post type. Theme content types are detected from
  the post type registry (`type_<post type>`, visible); a theme declares its own entry and default through the
  `motored_admin_experience_menu_items` filter (THEME-CONTRACT 2.9; backward-compatible with 2.8; the store theme declares its Portfolio).
- New WordPress/WooCommerce item: add it to `Navigation::items()` with a default in `Config::DEFAULTS`; another Motored
  module uses the filter. Verify the real slug in a running admin and add a VERIFY.md row.
- Never make `index.php` hideable; when `woocommerce` is hidden the Dashboard keeps the link to the section.
- `menu_mode` defaults to `original`, including older Phase 1 options. Reorder only catalogued slots; never
  remove/recreate unknown plugin entries. Keep WooCommerce submenus/routes/capabilities native; don't add an Orders
  shortcut without verifying WooCommerce's HPOS-aware screen APIs in both storage modes.
- Store MU policy (`bin/mu-plugins/motored-admin-experience.php`, install as a standalone copy): never expose
  settings or restore actions when locked. Keep product ranking under the same report guards and period.
- Standalone section, fields, restore: `manage_options` (`Config::CAPABILITY`). Restore deletes ONLY `motored_admin_experience`.
- Toolbar changes stay inside the admin (`is_admin()`); the storefront toolbar is never changed.
- Strings: English source + es_AR voseo in `.pot/.po/.mo`. Admin UI through WooCommerce fields / `Admin\Ui` only.
- Tests: `tests/Unit/Modules/AdminExperience/`. After changes: `composer check`, `motored-review`, VERIFY #156–#158,
  STAGING-CHECKLIST "Admin experience", PROJECT.md.
