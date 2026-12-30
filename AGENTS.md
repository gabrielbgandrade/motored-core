# AGENTS.md — Motored Core

Code, comments and agent docs in ENGLISH. User-facing strings: English source + complete `es_AR`
translation (voseo). Details live in `docs/`; this file is the short version.

## Purpose
Base WordPress/WooCommerce plugin for **Motored Neumáticos** (Argentina). Feature modules plug into it; the registry is
`src/Plugin.php`. Keep external
calls out of customer requests. Must NOT depend on the theme (any classic or block theme; classic and Blocks cart/checkout).
Motored is ONE product in two packages: this plugin is the **engine**, `themes/flatsome` ("Motored") is the **skin**;
they meet only at `docs/THEME-CONTRACT.md`. A change to that surface updates both packages and the doc together.
Infra: own VPS, Redis object cache, WAHA, Mercado Pago Checkout Pro. `Requires PHP 8.1`; stay 8.3-compatible.

## Read by scope
Use this file first. Search headings and read applicable sections before editing.
Follow cross-references when needed. Do not paste entire logs, contracts or generated maps into briefs.
For multi-step implementation follow the team workflow in docs/AGENT-REFERENCE.md and docs/AGENT-ROLES.md.
For graph tools see docs/AGENT-REFERENCE.md. No hook installers, remote extraction without owner approval,
or generated graphs in Git or release ZIPs.

See docs/AGENT-REFERENCE.md for decisions, commands, module rules and documentation index.
Use motored-add-module for new or changed modules. Preserve module README and both skill entries.
Before finishing, check the public boundary. For shared changes (markup, BEM, assets, tokens,
shortcodes, API, JS or events) first consult ../../themes/flatsome/AGENTS.md and applicable sections of
docs/THEME-CONTRACT.md and ../../themes/flatsome/docs/MOTORED-CONTRACT.md.
Update both sides together, bump Api::CONTRACT on surface changes and verify both active.
Use src/Api.php for the live contract version. Visual work usually belongs in the theme.
For a change scoped to one module, run `composer check:module -- <Module>` or `composer check:changed`.
Run `npm test` only when JS changed. Reserve full `composer check` for before commit or deploy, and when
shared core code changes (`src/Core`, `src/Api.php`). Then run motored-review and record findings in docs/PROJECT.md.
Never expand the PHPStan baseline. Shrink it when touching listed files.

## Non-negotiable rules
1. **Perf budget:** public pages without Motored features add 0 queries / 0 HTTP / 0 assets. Checkout: max ONE vanilla `defer`
   script < 3 KB. No sync external HTTP in customer requests (Action Scheduler). Admin: nothing outside
   plugin screens and WooCommerce > Settings. Only exception: `AdminExperience` hooks every admin screen (PHP
   only, one primed option read) because the menu, dashboard and toolbar exist there. Only its explicit Motored
   dashboard on the authorized site home loads the shared admin CSS and commercial summaries (VERIFY #159–#160).
2. **Lazy by context:** own PSR-4 autoloader; modules register hooks only in contexts they use.
3. **Cache is never the source of truth** (`Support\Cache` only; works with Redis down/cleared).
4. **Options:** `autoload=false`, one per module (`motored_{module}`). Only exception: modules in
   `Support\Options::AUTOLOAD_MODULES` (today `bike_pages`, needed by `register_post_type()` on every request).
5. **Native first:** Woo Settings API, Action Scheduler, `WC_Logger`, WC CRUD (HPOS), `wc-ajax`. No
   jQuery, libraries, admin-ajax or runtime `vendor/`.
6. **Security:** `manage_woocommerce`, nonces, `$wpdb->prepare`, sanitize in / escape out, secrets as
   constants, logs WITHOUT PII (`Logger::mask_phone()` / `mask_email()`; never log message text).
7. **No schema checks, scheduling or migrations on frontend requests** (activation + `admin_init` only).
8. **Never invent APIs:** verify in `vendor/php-stubs/*`; otherwise isolate in `src/Integration/` and
   add a row to `docs/VERIFY.md`.
9. **Engine, not skin (`docs/THEME-CONTRACT.md`):** the plugin owns data, rules, markup and behavior; the theme
   owns the look. Storefront CSS is structural and reads visual values only through `--motored-*` tokens (literals
   only as `var()` fallbacks, no `!important`); themes talk to us only through the contract (`Motored\Core\Api`,
   shortcodes, BEM classes, `window.Motored`, `motored:*` events). `ThemeContractTest` fails otherwise.
   **Theme-agnostic:** no theme-specific code, selector, CSS class or hook (Flatsome, Storefront, block themes
   alike); only WordPress and WooCommerce core. No `get_header`/`get_footer`; own pages are standalone.
10. **Admin UI:** every new admin table, box or field uses the classes of `assets/admin/motored-admin.css` through
   `Admin\Ui` (`.motored-table`, `.motored-box`, `.motored-field`). Ad hoc per-module CSS, inline `style=` and the
   WC field `css` option are forbidden (`SharedAdminUiTest` fails). Missing class? Add it to the shared file.

## Conventions
Namespace `Motored\Core\`, PSR-4, one class per file; `motored`/`MOTORED` prefix for globals;
`defined( 'ABSPATH' ) || exit;` in every PHP file; WordPress-Extra + Docs style. i18n text domain
`motored-core`; no translation calls before `init`; update `.pot`, es_AR `.po` and `.mo` together.
