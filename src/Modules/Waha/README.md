# Module: Waha

## Purpose
WhatsApp **transport** through WAHA: HTTP client, phone normalization/confirmation, and a safe send queue
(Action Scheduler) other modules use. No business messages, inbound webhooks, media or tables.

## Public contracts
- `Sender::enqueue( string $kind, int $ref_id, ?string $step = null, int $delay = 0, string $priority = Sender::NORMAL ): bool` — schedules a job (IDs only + priority). `Sender::HIGH` = order notices, `NORMAL`, `LOW` = recovery / review requests.
- `Sender::register_handler( string $kind, callable $h )` — `$h( int $ref_id, ?string $step ): ?Message` runs AT SEND
  TIME; returns `new Message( $phone, $text )` or `null` to skip. Register in every job context (admin/cron/ajax/cli).
- Action `motored_waha_result( string $kind, int $ref_id, ?string $step, Result $result )` — job finished (sent, skipped
  or gave up); `Result`: `ok`, `http_status`, `code`, `message`, `retryable`. Codes: `ok`, `skipped`, `no_handler`,
  `handler_error`, `invalid_phone`, `no_whatsapp`, `auth`, `timeout`, `transport`, `server_error`, `invalid_response`...
- Filter `motored_waha_allow_insecure_http` (default false) — allow `http://` URLs in dev.
- Filter `motored_status_rows` (core) — used to add rows to the Status section.
- `Phone::normalize( $raw, $country_code ): ?string` (pure), `Phone::chat_id()`.

## Hooks and filters used
| Hook/filter | Context | Why | Status |
|---|---|---|---|
| `motored_waha_send` (our AS action) | cron/ajax/cli/admin | worker | unverified (VERIFY #21) |
| `admin_post_motored_waha_test_*` | admin | the two test buttons | unverified (#25) |
| `woocommerce_admin_field_motored_waha_tools` | admin | custom row with buttons | unverified (#24) |
| `woocommerce_admin_field_motored_waha_secret`, `woocommerce_update_options_motored`, `admin_post_motored_waha_delete_key` | admin | API key row, save, delete | unverified (#88) |
| `pre_update_option_motored_waha` | admin/cron/cli | `KeyGuard` | ours |
| `motored_status_rows` | admin | Status rows | ours |
| `http_api_curl` (only during a request) | worker/admin | connect timeout 5 s | unverified (#23) |

## Data model
Options `motored_waha` and `motored_waha_secret` (both autoload=false). Cache bucket `waha`: `chat:{md5}` (chat id 30 d / negative 24 h),
`rate:m:*` / `rate:h:*` counters, `next_slot` (global spacing), `day:{Ymd}` (daily counter, site timezone), `session:health` (60 s), `breaker:until`, `breaker:fails`, `notice:{user}` (120 s). No tables.

## Configuration keys
`url`, `session`, `country_code` (54), `rate_per_minute` (6), `rate_per_hour` (100),
`breaker_threshold` (5), `breaker_minutes` (15), `interval_min` (20 s), `interval_max` (60 s), `daily_cap` (150), `low_percent` (60), `typing` (yes). Constants `MOTORED_WAHA_URL`, `MOTORED_WAHA_API_KEY`,
`MOTORED_WAHA_SESSION` override the option; those fields become read-only. Edited in WooCommerce > Settings > Motored > WhatsApp.

## API key (secret)
Stored in its OWN option `motored_waha_secret` (autoload=false, outside the `motored_waha` array, no `register_setting`, not in REST), encrypted by `Support\Secrets` (libsodium secretbox, random nonce, key = generichash of `wp_salt('auth')` + plugin label, format `v1:` + base64). Priority: constant `MOTORED_WAHA_API_KEY` > panel. If it cannot be decrypted (salts changed, corrupted) it counts as not configured and the screen asks to enter it again; nothing throws.
- The field is WRITE-ONLY: the value (plain or encrypted) is never rendered. Saved state shows "Key saved" with "Replace" (password input, `autocomplete=new-password`) and "Delete key" (confirmation + own nonce). An empty field keeps the current key; validation errors never repopulate it.
- Only `manage_options` can see/change the key and the WAHA URL (checked on render and on save; `KeyGuard` also enforces it on the option update). Shop managers keep the rest of the section.
- Anti-exfiltration (`KeyGuard`, `pre_update_option_motored_waha`): changing host or port of the URL deletes the stored key (warning shown); URLs with `user:pass@` are rejected; https stays mandatory (`motored_waha_allow_insecure_http` dev filter).
- Redaction: `Logger` removes `X-Api-Key`/`api_key`/`Authorization` keys and every registered secret value from message and context; `Result` redacts `message` and `data`. Only `Config` and `WahaClient` touch the key (tested). Audit log (info, no value, with user id): saved, replaced, deleted, host change. Status shows only "Configured (panel|constant) / Not configured / Unreadable".
- A plain key left by the old settings field is moved to the encrypted option when an administrator opens the section.

## Main flows
1. `enqueue` -> AS single action (group `motored-core`, args `[kind, ref_id, step, attempt, priority]`) at now+delay+jitter(3-15 s).
2. Worker `Sender::run`: breaker open? rate limit hit? global spacing slot not reached? daily cap reached (low priority: only `low_percent` % of it)? -> reschedule (cap: start of the next day in the site timezone). Then handler -> `Message|null`.
3. Session health (`sessionStatus`, cached 60 s): not `WORKING` -> reschedule 60 s and count a breaker failure. Then `ChatResolver` (`Phone::normalize` candidate -> cache -> `check-exists` -> chat id), typing simulation (`startTyping`, wait 0.5-3 s, `stopTyping`; failures ignored; worker only) and `sendText`. After sending, the next slot is reserved (random `interval_min`-`interval_max`).
4. Retryable failure: retry with backoff 60 s / 300 s, max 3 attempts; consecutive service failures open the breaker.
5. Final outcome -> `motored_waha_result`. Never `sleep()`.

## Text variation
`OrderNotifications\Renderer` accepts `{option a|option b}` in templates (one random option per message; placeholders have no `|`, so they are untouched; values such as the customer note are never expanded). Default es_AR texts of Recovery and OrderNotifications use 1-2 variations.

## Performance and security notes
Loads only in admin, cron, ajax, cli (not public pages, not REST). Sync HTTP only on the two admin buttons
(nonce + `manage_woocommerce`, `admin-post.php`). TLS verified, no redirects, https required. Logs carry masked
phones, kinds and IDs; never text, API key or response bodies. The API key is never printed (write-only field).

## How to test
`vendor/bin/phpunit tests/Unit/Modules/Waha tests/Unit/Integration/Waha`: client (success, 401, timeout, bad JSON,
http), phone (Argentine cases), sender (priority, daily cap, spacing, typing, session health, rate limit, backoff, breaker, null handler), module contexts.
Staging: see the WAHA section of `docs/STAGING-CHECKLIST.md`.

## Known limitations
Argentine normalization is heuristic (confirmed by check-exists). When `549…` is unknown to WhatsApp the resolver also asks `54…` (without the mobile 9) and keeps the chat id WAHA returns. Manual admin actions (test message, Recovery "Send WhatsApp now") call `resolve( $phone, true )`, which ignores a cached "not on WhatsApp" answer. Rate/breaker/daily/spacing counters are best-effort when
Redis is down (the cap and the spacing then simply do not apply; jitter still does). Test buttons use saved settings. Endpoints unverified until checked against the instance Swagger.

## Changelog
- 0.2.0 — 2026-11-17 — initial transport implementation.
- 0.3.0 — 2026-11-18 — anti-block hardening: priority, global spacing, daily cap, typing simulation, session health, text variation.

## Launch safety: master switch and test mode
- `enabled` (default **no**, "Enviar mensajes"): off = `Sender::handle` discards every job before anything else (log without PII,
  result code `sending_disabled`). Modules add a note/event "envío desactivado" and never retry or fall back to e-mail.
- `test_mode` (default **yes**) + `test_numbers` (one per line, normalized with `Phone::normalize`): with the switch on, only listed
  numbers are sent; any other is discarded (`test_mode` code, note "modo de prueba"). Real customers need the admin to turn
  test mode off explicitly. `Config::mode()` = off | test | live; `Config::may_send_to()` is the single check.
- State shown in Status ("WhatsApp delivery mode") and as a warning at the top of the WhatsApp section.
- The admin "Send test message" button goes straight to WAHA (not through the queue), so it works while the switch is off.
