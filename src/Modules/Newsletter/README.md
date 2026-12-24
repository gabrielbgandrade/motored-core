# Newsletter

## Purpose
Collect explicit, confirmed subscriptions independently of WordPress accounts and orders. No campaigns, customer imports, tracking, or marketing automation.

## Public contracts
Use `[motored_newsletter]` in any shortcode area. The store footer uses `source="footer"`. Other values map to `shortcode`. A future sender can call `Service::unsubscribe_url($id, $generation)` for the current subscribed record. Refresh links after salt rotation.

## Hooks and filters used
| Hook | Context | Purpose | Verification |
| --- | --- | --- | --- |
| wc_ajax_motored_newsletter | Public | Signup and explicit link POST | Local |
| woocommerce_email_classes | Worker | WooCommerce transactional HTML email | Local mock |
| motored_newsletter_send | Action Scheduler | Deliver a single attempt | Local mock |
| motored_newsletter_cleanup | Daily | Delete abandoned signups and expired rate counters | Verify #161 |
| admin_menu, motored_admin_experience_menu_items | Admin | Marketing submenu | Local |
| wp_privacy_personal_data_exporters, wp_privacy_personal_data_erasers | Admin | Export consent evidence or erase by address | Local callbacks |

## Data model
Migration 2026122401 creates the unique-address `newsletter_subscribers` table via Db. All dates use UTC. The last cancellation survives re-entry. A previous confirmation date is historical evidence only. Status determines export eligibility. First pending attempts without activity for 30 days are deleted. Pending renewals revert to withdrawn after 30 days. Confirmed and withdrawn rows remain until explicit deletion or erasure.

## Configuration keys
WooCommerce → Settings → Motored → Newsletter controls `motored_newsletter[enabled]` (yes by default, not autoloaded). Disable to stop collection and delivery while retaining administration, privacy tools and cancellation. Uninstall removes data only with the general delete-data flag.

## Main flows
A valid POST reserves a pending generation. The worker receives only two integers, claims that generation once, and stores a SHA-256 digest of a random 256-bit secret before sending. A confirmation is valid for 24 hours. Opening a link only loads a standalone form. The fragment is removed from browser history and the secret is submitted in the body on explicit action. Cancellation is idempotent and signed per generation. A failed transport leaves the subscriber pending. Resend through Marketing after cooldown.

## Performance and security notes
No visit-time subscriber lookup. No visitor nonce or session in cached markup. No checkout assets. The worker uses the existing WooCommerce mail transport. The source of network identity is REMOTE_ADDR. Configure trusted proxy restoration upstream. Counters use hourly HMAC keys and non-autoloaded database rows independent of Redis. Limits are 20 attempts per network address, 3 per address and 100 queued messages per hour. Pending resends require 15 minutes. A confirmed owner who cancels may request a fresh opt-in immediately within the hourly limit. Do not log POST bodies. Preserve URL fragments and bypass caches for wc-ajax. Purge cached pages when toggling capture.

## How to test
Run `composer check`, `node --test tests/js/newsletter.test.js`, and on a disposable local install run `wp eval-file wp-content/plugins/motored-core/tests/Integration/Newsletter/local.php`. The last check uses example.invalid and intercepts mail. See VERIFY #161.

## Known limitations
JavaScript is required to transfer a link fragment to the confirmation form. Use same-origin assets for the isolated page. Delivery and cron depend on the store's existing infrastructure. No message is sent on activation.

## Changelog
2.21 introduces the shortcode, double opt-in, self-service withdrawal, privacy callbacks and Marketing screen.
