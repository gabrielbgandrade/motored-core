# Module: Invoicing

## Purpose
Collects the invoicing data an Argentine store needs at checkout: the customer's **DNI or CUIT** (validated, CUIT
check digit included) and **"Necesito factura A"**, which asks for the business name and requires a CUIT. The data
is saved on the order and shown to the store and the customer. Invoices are NOT issued here (the ERP / invoicing
system issues them from the order data).

## Public contracts
- Checkout fields `billing_motored_tax_id`, `billing_motored_invoice_a`, `billing_motored_business_name`
  (`p.form-row.motored-invoice-field--tax-id|--invoice-a|--business`) and order page lines
  `p.motored-invoice--tax-id|--invoice-a` — `docs/THEME-CONTRACT.md` 1.30.
- Order meta `_billing_motored_tax_id` (digits only), `_billing_motored_invoice_a` (`'1'` or `''`),
  `_billing_motored_business_name`; same keys without `_` on the customer (prefill). Read with `CheckoutFields::summary()`.
- `TaxId::kind()`, `TaxId::valid()`, `TaxId::format()` (pure rules).

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `woocommerce_checkout_fields` (10) | all | Adds the fields to the billing group before the theme lays them out (20) | verified (WC 11.3 source) |
| `woocommerce_checkout_posted_data` | all | Tax id to digits; no business name without an A invoice | verified |
| `woocommerce_after_checkout_validation` | all | Valid DNI/CUIT; A invoice needs CUIT + business name | verified |
| `woocommerce_email_customer_details_fields` (20) | all | "DNI/CUIT" and "Factura A" in customer and store e-mails | verified |
| `woocommerce_privacy_remove_order_personal_data_meta` | all | Tax id and business name erased with the order's personal data | verified |
| `woocommerce_order_details_after_customer_address` | frontend | Order received page and My Account (WC 8.7+) | verified |
| `wp_enqueue_scripts` | frontend | `assets/css/checkout-invoice.css` on checkout only | verified |
| `woocommerce_admin_billing_fields` (20) | admin | Shown and editable in the order's billing column | verified |

WooCommerce saves `billing_*` checkout fields without a setter as `_billing_*` order meta and `billing_*` customer
meta (`WC_Checkout::create_order()` / `process_customer()`), and reads the customer meta back as the field default.

## Data model
Option `motored_invoicing` (autoload=false): `enabled`, `require_tax_id`, `invoice_a` (yes/no, all yes). No tables.

## Configuration keys
WooCommerce > Settings > Motored > Facturación.

## Main flows
Checkout renders the fields → posted data normalized → validation (WooCommerce reports an empty required field,
the module an invalid one) → WooCommerce saves meta on order + customer → order screen, e-mails and order page read
`summary()`.

## Performance and security notes
Hooks only at boot; the option is read on checkout and in the callbacks. No script; one tiny CSS on checkout
(inlined when small). DNI/CUIT are personal data: never logged, escaped on output, erased by the WooCommerce privacy
eraser. Classic checkout only (project decision).

## How to test
`vendor/bin/phpunit --filter InvoicingTest`; on staging see `docs/STAGING-CHECKLIST.md` "Invoicing".

## Known limitations
- Not sent to Mercado Pago (payer identification): the preference body is already rewritten by PaymentPlans and the
  Mercado Pago plugin is not installed locally to verify it; Checkout Pro asks the document on its own page.
- Does not check the CUIT against ARCA (VAT condition); "Responsable Inscripto" is stated in the label.

## Changelog
- 2026-12-09: first version (contract 1.30).
