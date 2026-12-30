# Module: PaymentPlans

Classic checkout starts with no gateway selected. `CheckoutPaymentChoice` remembers
the submitted gateway in the WooCommerce session while it remains available.
Emptying the cart clears the choice and its plan, including removal of the final item.
WooCommerce validates the required gateway on submission. Plan cards can select
their corresponding gateway using `data-motored-preview-gateway`. The cash card
remains visible when Checkout API and Checkout Pro are both available.

## Purpose
The ERP price is the list price = 6 interest-free installments. Configurable plans (cash, 3, 6, 9, 12 installments) adjust that price by a
percentage (negative = discount, positive = surcharge). The storefront shows the list-plan line and a dialog with all plans; the classic checkout lets the customer pick a plan when paying with Mercado Pago Checkout Pro (`woo-mercado-pago-basic`, all active plans) or Checkout API (`woo-mercado-pago-custom`, card plans only) and applies it as a native cart fee.
Part B limits both Mercado Pago Checkout Pro preferences and Checkout API / Super Token direct payments to the chosen plan (installments ceiling, cash = no cards, `consumer_credits` / `digital_currency` blocked when enabled), fails closed and reconciles paid orders.

## Public contracts
- `PlanCalculator` (pure, integer cents): `to_cents`, `total`, `split`, `quote( Plan, base ): Quote`.
- Order meta written at checkout: `_motored_plan_type` (cash|card), `_motored_plan_id`, `_motored_plan_max_installments`, `_motored_plan_pct`, `_motored_plan_base`, `_motored_plan_fee`.
- Shortcode `[motored_payment_plans id="123"]` (current product when `id` is omitted).
- Everything else is private.

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `woocommerce_single_product_summary` (11), `woocommerce_after_shop_loop_item_title` (11) | frontend/ajax | line + link | unverified (#73) |
| `woocommerce_available_variation` | frontend/ajax | variation plans in `motored_plans` | unverified (#74) |
| `woocommerce_checkout_update_order_review`, `woocommerce_update_order_review_fragments`, `woocommerce_review_order_before_payment` | frontend/ajax | selector, session | unverified (#75) |
| `woocommerce_proceed_to_checkout` (5), `motored_checkout_summary_plans` (theme action, contract 1.14) | frontend/ajax | cart plans block in the cart and the checkout summary | verified |
| `woocommerce_checkout_posted_data` | ajax (place order) | read the plan on submit | unverified (#76) |
| `woocommerce_cart_calculate_fees`, `woocommerce_checkout_create_order` | frontend/ajax | fee, order meta | unverified (#76) |
| `woocommerce_admin_field_motored_payment_plans_table`, `woocommerce_update_options_motored_payment_plans` | admin | plans table | unverified (#79) |
| `http_request_args` (9999), `pre_http_request` (1) | frontend/ajax/REST | rewrite / block the MP preference POST | partial (#80) |
| `woocommerce_order_status_changed`, `motored_plans_reconcile` (Action Scheduler) | all loaded contexts incl. cron | reconciliation | unverified (#83, #84) |
Names live in `Integration\WooCommerce\PlanHooks`; session/cart reading in `CheckoutState`; MP settings in `Integration\MercadoPago\CheckoutPro` (#77).

## Data model
Option `motored_payment_plans` (autoload=false): `enabled` (`yes`/`no`, default `no`) and `plans` (list of `{id, name, pct, max, type, active, credit}`).
Defaults: `cash` -10% x1, `c3` -5% x3, `c6` 0% x6 (list/default plan), `c9` +10% x9, `c12` +20% x12. Names are data (es_AR, editable).
WC session key `motored_plan` (plan id). No tables, no cache keys.

## Configuration keys
`enabled`, `plans` (edited in Motored > Planes de pago). Percentage clamped to -90..+100; installments 1..24 (cash always 1); ids `[a-z0-9_]{1,20}`.

## Main flows
- Calculation: `total = base + base * pct` (exact integer math, half up); installment = `total / N`, leftover cents on the last one (sum is exact).
- Product cards (loop): `.motored-plans--loop` = list line + the best active cash plan with a discount as "$total X% OFF with transfer or account money" (`.motored-plans-cash*`). Compact cards omit the "See payment methods" button and do not enqueue the dialog on archives (the dialog remains on single product and cart).
- Storefront: base = `wc_get_price_to_display()` (variable: minimum price). The server formats every text (`Presenter::line()` and `ProductView` flag `x` mark rounded installments as approximate consistently across PDP, loops and cart); the link carries it in `data-motored-plans`
  (JSON); the JS only fills the shared `<dialog>` and swaps the data on `found_variation` / `reset_data` while preserving `<strong class="motored-plans-line__amount">`. On the cart page (`Storefront::render_cart()`), installments are explicitly scoped to products (`.motored-plans-line__scope`), and the cash discount block displays `.motored-plans-cash__total` using shared PaymentPlans + WooCommerce rules (with `CheckoutPro::GATEWAY_ID` available and accounting for any active plan fee), falling back to `"Shipping not included yet"` when unresolved. Discounts: "$total (X% OFF)"; surcharges
  never show the percentage. No price / out of stock: nothing.
- Dialog rows (contract 2.2, `Presenter::row()`): `[name, main, detail, kind, short name, tag, optional discount]`. Kind `cash` (one payment: total + "X% OFF"),
  `free` (installments, no surcharge) or `fixed` (surcharge). Installment rows always read "N cuotas de $X" / "Total $Y"; an optional discount is rendered separately before the installment amount in red. Plans are named "N cuotas" + tag "Sin interés" / "Cuotas fijas"; the JS builds `tr.__row--{kind}` > `th.__name` (+ `span.__tag`) + `td.__amount`
  (`span.__main`, `small.__detail`). The dialog has a corner close (`form.__dismiss` > `button.__x`) besides "Cerrar".
- Checkout (classic): `update_order_review` stores the validated plan in the session when the posted gateway is `woo-mercado-pago-basic` (all active plans) or `woo-mercado-pago-custom` (card plans only); other gateways clear it. Missing, invalid and incompatible plans clear the selection and never trigger a default fee. Submission requires an explicit plan whenever the gateway has active plans. `woocommerce_after_checkout_validation` rejects tampered `mercadopago_custom` submissions (installments > max, card on cash, disallowed MP credit). Plan cards label product-only amounts as "Productos" and mark rounded installments as approximate (`Quote::is_installment_approximate()`). A `.motored-plan-selector__note` explains Mercado Pago continuation for cash/transfer discounts, `.motored-plan-selector__scope` clarifies product-only scope when shipping > 0, and `render_total()` (`woocommerce_review_order_before_submit`) prints the authoritative WooCommerce total (`.motored-checkout-total`, "Total con envío" / "Total (retiro en local)") next to `#place_order`. `assets/js/checkout-plans.js` (< 3 KB, vanilla, `defer`) handles the extra plans toggle at every width, the 1-click switch to Checkout Pro for cash discounts, clearing stale cash selections when switching back to Checkout API, loading masks during recalculation, checkout progress live-region announcements, installment `<select>` capping and Super Token row filtering (also on `order-pay` via `window.motoredOrderPlan`). `woocommerce_cart_calculate_fees` adds the untaxed fee (base = product lines after coupons + taxes, no shipping, no fees); the plan is re-validated on every calculation. `woocommerce_checkout_create_order` saves the plan meta (or clears stale meta).
- Admin: notice when Checkout Pro has a discount/commission (when its checkbox is on) or fewer max installments than the longest active plan, or when Checkout API has a discount/commission enabled.

## Mercado Pago limit (part B)
- `Integration\MercadoPago\PreferenceFilter` acts on BOTH:
  - POST `https://api.mercadopago.com/v1/asgard/preferences` (Checkout Pro and Checkout API Wallet Button): `PreferenceRewriter` sets `payment_methods.installments = min(plugin value, plan max)`, clamps `default_installments`, merges `credit_card` / `debit_card` / `prepaid_card` into `excluded_payment_types` for cash plans, and merges `consumer_credits` into `excluded_payment_methods` when `_motored_plan_excl_credit` is not `'0'`.
  - POST `https://api.mercadopago.com/v1/asgard/payments` (Checkout API cards and Super Token / Fast Payments): `PaymentValidator` enforces `transaction_amount` (1-cent tolerance), `installments <= max` (required for token / `credit_card` / `digital_currency`), no cards on cash plans, and no `consumer_credits` / `digital_currency` when excluded.
- Before sending a preference it checks that the sum of `unit_price * quantity` equals the order total (1 cent).
- FAIL CLOSED: plan present but body unreadable/unchangeable, bad plan meta, total mismatch, or invalid payment payload -> the args get a flag and `pre_http_request` returns a `WP_Error` (specific es_AR message for installments/card-on-cash/credit); log without PII + private order note.
  Order not identifiable: blocked while plans are enabled (a saved plan is enforced even if the module is disabled later).
- Version guard: `CheckoutPro::VALIDATED_VERSION` (8.11.1); another active version only warns (Status row + section notice).
- `Reconciler`: on processing/completed and 120 s later, reads plain order meta via `CheckoutPro::payments()` (Checkout Pro `Mercado Pago - Payment <id>` / `Mercado Pago - <id> - installments` AND Checkout API / `WebhookNotification` sibling keys `mp_installments`, `mp_transaction_amount`, `mp_total_paid_amount`, `Payment type`, `Payment method`, `_Mercado_Pago_Payment_IDs`): installments <= plan max (enforced even before webhook populates `Payment type`), no card on cash plans, no Mercado Pago credit payment (`consumer_credits` or `digital_currency`) when excluded, amount and paid ~ order total. Only payments that took money count: entries recorded with `[Paid 0]` (rejected or pending attempts the merchant-order IPN also writes) are ignored. When a paid payment has no `[Payment Type]` (the Checkout Pro IPN line), the order is never marked `ok`: the second look stores `unverified` with a note (an amount divergence still puts it on hold). Divergence: meta `_motored_plan_mismatch` (set first), private note, `on-hold`, e-mail to the admin, state meta `_motored_plan_recon`; never cancels or refunds. The flag pauses customer notices (OrderNotifications) and the Recovery sequence of that order. No data at the second look: note only.

## Performance and security notes
Loads on frontend, ajax and admin only. `register()` reads no options. Public pages read the option only when a product price/cart is processed
(0 queries with the object cache; otherwise one option read); the script (< 3 KB, `defer`) and the dialog exist only on pages with a link; no HTTP.
The cart fee path checks the session first (no option read for most requests). Admin: `manage_woocommerce` + nonce, rows sanitized by `Plan::from_array`.
Posted plan ids are only matched against configured ids. No PII anywhere.

## How to test
`tests/Unit/Modules/PaymentPlans`: calculator (rounding, sums, taxes base), plan sanitizing/selection, fee per plan, order meta, selector, storefront,
gateway warnings, contexts. Manual: `docs/STAGING-CHECKLIST.md` (Payment plans), VERIFY #73-#79.

## Known limitations
- Cart/Checkout Blocks: no selector and no fee (the module does not load in REST). Planned for a later stage.
- ReviewRequests is not paused by the mismatch flag.
- Stores with a currency ratio or a discount/commission inside the MP gateway are blocked by the total check (#85).
- Variable products add about 0.4 KB per variation to the page data.
- The block-theme product template needs the shortcode; the variation script needs jQuery (WooCommerce's own events), otherwise the line keeps the minimum price.

## Changelog
- 0.2.0 — 2026-11-18 — part B: Checkout Pro preference limit (fail closed), version guard, reconciliation, Status row.
- 0.1.0 — 2026-11-18 — part A: plans, calculator, storefront, classic checkout selector and fee, admin warnings.

## Loop line markup
On product cards the list line is `<span class="motored-plans-line">en {plan name} de <strong class="motored-plans-line__amount">{amount}</strong></span>`
(view keys `n` and `a` from `ProductView`); single-payment list plans keep the plain line (`l`).

