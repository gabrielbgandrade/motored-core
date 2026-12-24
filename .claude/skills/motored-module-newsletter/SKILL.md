---
name: motored-module-newsletter
description: Maintain newsletter double opt-in, the newsletter shortcode, transactional confirmation, privacy callbacks and Marketing administration.
---

Read src/Modules/Newsletter/README.md and docs/THEME-CONTRACT.md.
Keep signup independent of orders and accounts. Never activate consent from an email open, transport result or administrative action.
Use only subscriber ID and generation in job arguments. Keep secrets out of logs, stored plaintext, query strings and cached pages.
Exercise races, worker claims, expiry, withdrawal, privacy and capability checks with intercepted mail on local WordPress.
Run the checks in the module README and follow the review workflow.
