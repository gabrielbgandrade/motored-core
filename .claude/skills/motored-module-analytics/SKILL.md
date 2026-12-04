---
name: motored-module-analytics
description: Maintain the opt-in Umami Analytics module, privacy and eligibility, WooCommerce and Motored events, and delivery of verified transactions.
---

# Analytics

Read [`src/Modules/Analytics/README.md`](../../../src/Modules/Analytics/README.md) for the
event contract, listeners and delivery policy, and [`docs/ANALYTICS.md`](../../../docs/ANALYTICS.md)
for configuration, upstream references, cache and native reports. Run `composer check` and follow
the staging checklist with a separate Umami Website ID. Mock collection in automatic tests.

- Add new events via the catalog and the internal event entry point. Keep the payload flat, bounded
  and explicitly allowlisted, and use successful semantic actions rather than click guesses.
- Do not send personal data, raw request URLs, tokens, account IDs or submitted form contents.
- Only background WooCommerce order processing can publish revenue, and WooCommerce supplies the
  financial values. Do not retry ambiguous deliveries.
