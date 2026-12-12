# Module: GoogleLogin

## Purpose
"Continuar con Google": customers sign in, or create their store account, with their Google account (OAuth 2.0
Authorization Code + PKCE S256, OpenID Connect `id_token`). The engine here is the backend (REST routes, state, token
validation, account linking, admin settings); the buttons, notices and My Account unlink form live in
`Storefront.php` (storefront part, contract 2.4, see `docs/THEME-CONTRACT.md`).

## Public contracts
- REST (public, `permission_callback => __return_true`, answer `302` with `Location`, no body, `nocache_headers()`):
  - `GET /wp-json/motored-core/v1/google/start?redirect_to=URL`
  - `GET /wp-json/motored-core/v1/google/callback?code&state` (or `?error=access_denied`)
- The callback URL registered in Google Cloud (exact): `https://motored.ar/wp-json/motored-core/v1/google/callback`
  (shown read-only in the settings).
- `Config::start_url( $redirect_to )`, `Config::is_ready()`, `Config::checkout_card()`, `Config::RESULTS` and the
  `RESULT_*` codes: the interface the storefront part reads. The result code travels back in the query argument
  `motored_google` (private: not part of the theme contract).
- User meta `motored_google_sub` (Google `sub`, stable per Google account) links a store user to Google.

## Hooks and filters used
| Hook/filter | Context | Why | Verification status |
|-------------|---------|-----|------|
| `rest_api_init` | REST only | Registers `start` and `callback` | verified (core) |
| `woocommerce_admin_field_motored_google_{secret,callback,client_id_locked}` | admin | Custom rows of the settings section | verified (same pattern as WAHA) |
| `woocommerce_update_options_motored` | admin | Saves the Client Secret typed in the form (own nonce) | verified |
| `admin_post_motored_google_delete_secret` | admin | "Delete secret" button | verified |
| `motored_status_rows` | admin | Status of the module and of the secret (never the secret) | verified |
| `wp_login` (action fired, not hooked) | callback | Other plugins see a normal login | see `docs/VERIFY.md` |

External references and WooCommerce behavior relied on: `docs/VERIFY.md` rows 151-155.

## Data model
Option `motored_google_login` (autoload=false): `enabled` (no), `client_id`, `checkout_card` (yes). Own option
`motored_google_login_secret` (autoload=false, encrypted, not in REST): the Client Secret. User meta
`motored_google_sub`. No tables, no transients, no Action Scheduler job. Uninstall removes the secret, the option and
(with "delete data") the user meta.

## Configuration keys
WooCommerce > Settings > Motored > Google sign-in (administrators only: `manage_options`). Constants
`MOTORED_GOOGLE_CLIENT_ID` and `MOTORED_GOOGLE_CLIENT_SECRET` in `wp-config.php` win over the panel (the fields turn
read-only). The Client Secret follows the WAHA API key decision (`docs/PROJECT.md`, 2026-11-19): encrypted with
`Support\Secrets`, write-only field (never rendered back, not even encrypted), empty keeps, Replace / Delete with an
own nonce and confirmation, unreadable-state warning, audit log without the value. "Ready" needs the switch, the
Client ID and the Client Secret.

## Main flows
1. `start`: not ready -> back with `disabled`. Otherwise random `state`, `nonce` and PKCE verifier are stored in the
   encrypted cookie `__Secure-motored_google_oauth` (`motored_google_oauth` over HTTP) together with the (validated, same-site) return URL, and the customer is
   sent to Google (`prompt=select_account`).
2. `callback`: the cookie is read and expired immediately. `error=access_denied` -> `cancelled`; missing, forged or
   older than 10 minutes cookie, or a different `state` -> `expired`; the code is exchanged at the token endpoint
   (`wp_remote_post`, timeout 10 s, TLS verified, with `code_verifier` and the secret); the `id_token` claims are validated
   (`IdToken`); the account is resolved (`AccountLinker`); the customer is signed in
   (`wc_set_customer_auth_cookie()` + `wp_login`). Every failure maps to a result code; the customer lands on the stored
   URL (so a checkout stays checkout) or My Account, with `?motored_google=<code>`.
3. Linking: user with the `sub` > user with that e-mail (the `sub` is stored; an account already tied to a DIFFERENT
   `sub` is refused with `failed`) > new customer via `wc_create_new_customer()` (names, billing names, WooCommerce's
   own new-account e-mail with the set-password link). If neither "registration on My Account" nor "sign up at
   checkout" is enabled in WooCommerce, nothing is created: `noaccount`.

## Performance and security notes
- Hooks only at boot; routes only in REST requests, settings only in admin. Public pages add 0 queries / 0 HTTP / 0 assets
  for this class (the buttons' own CSS is the storefront part's concern).
- PKCE S256 (RFC 7636) plus `state` and an OIDC `nonce`: a stolen code is useless without the verifier, a forged
  callback fails the state, a replayed token fails the nonce.
- The state cookie is encrypted with `Support\Secrets` (libsodium secretbox: authenticated, so tampering or a forged
  cookie never decrypts), HttpOnly, `Secure` on HTTPS, `SameSite=Lax` (the callback is a top-level GET from Google),
  10 minutes, scoped to the path of the module's REST routes, and SINGLE USE (expired the moment the callback reads
  it). No transient and no database write at `start`.
- No signature check on the `id_token`, on purpose: it is received directly from Google's token endpoint over TLS in
  answer to our own authenticated request (client secret + PKCE verifier), which OpenID Connect Core 3.1.3.7 accepts in
  place of a signature check. The token never passes through the browser. The claims are still validated: issuer,
  audience (`azp` when `aud` is a list), expiry (60 s skew), nonce (`hash_equals`), `email_verified` strictly `true`,
  `sub` and a valid e-mail.
- The token exchange is the ONLY synchronous external HTTP call of the module, and it runs only inside the callback
  the customer just triggered (never on page views, never from the scheduler).
- Privileged accounts are blocked: a user with ANY capability of the filterable list `motored_google_blocked_caps`
  (default `manage_options`, `manage_woocommerce`, `edit_posts`, `edit_users`, `list_users`, `promote_users`,
  `unfiltered_html`; sanitized to non-empty strings) is never signed in by Google, on the `sub` path, the e-mail path or
  `sign_in()` (`blocked`), so a compromised Google account cannot open the admin.
- Pre-registration hijack: WooCommerce never verified the e-mail of an existing account, so an attacker may have
  registered the victim's address earlier with a known password. On the FIRST link by e-mail (no stored `sub`), an
  account that is NOT a paying customer (`WC_Customer::get_is_paying_customer()` false) gets its password rotated
  (`wp_set_password( wp_generate_password( 32, true, true ) )`, which also invalidates every existing auth cookie): only
  the verified Google owner gets in, and sets a new password with "Lost your password?". Paying customers (real money
  paid from that account) keep their password. Logged as "linked by e-mail (password rotated|kept)", user ID only.
- The token request uses `sslverify => true` and `limit_response_size => 65536` (64 KB).
- The state cookie is named `__Secure-motored_google_oauth` and sent `Secure` whenever `is_ssl() || wp_is_using_https()`
  (a TLS proxy that does not forward the scheme still gets a Secure cookie); over plain HTTP it is `motored_google_oauth`.
  Reading uses the same rule. A redirect longer than 1000 characters is dropped (stored as empty), never truncated.
- No rate limit, on purpose: `/callback` without the matching encrypted cookie returns before any HTTP call (nothing to
  amplify), and `/start` writes nothing (the state lives in the cookie, not in the database). Security plugins that block
  unauthenticated REST requests break both routes: allow `/wp-json/motored-core/v1/google/*`.
- `?motored_google=login|signup` only shows a notice and publishes the analytics event for a logged-in visitor (a crafted
  link cannot fake a welcome). The return URL given to the button drops replayable arguments (`add-to-cart`, `quantity`,
  `remove_item`, `undo_item`, `removed_item`, `_wpnonce`, `wc-ajax`, `motored_google`).
- Performance: the buttons print on every guest page, so `Config::client_secret()` is resolved once per request
  (memoized, `Config::reset()` after the secret is saved or deleted) and a disabled module reads nothing else.
- REST requests do not load the WooCommerce session, so the routes never call `wc_add_notice()`; the storefront part
  shows the notice on the next page from `motored_google`. The guest cart is migrated by WooCommerce on that page.
- Logs (`wc_get_logger()`, source `motored-google-login`, honoring the plugin log level): result code and user ID only.
  Never the code, tokens, secret, state, verifier, nonce or the e-mail.
- Needs libsodium (as the WAHA key does): without it `start` goes back with `failed` and the panel asks for constants.

## How to test
`php vendor/bin/phpunit tests/Unit/Modules/GoogleLogin` (libsodium must be loaded; tests that need it skip otherwise,
`php -d extension=sodium ...` on Windows). Staging: `docs/VERIFY.md` rows 151-155.

## Known limitations
- No account picker for an existing account tied to another Google identity (refused with `failed`).
- No unlink from the admin user screen (the customer unlinks in My Account; deleting the user meta does it too).
- Only Google; no Apple / Facebook.

## Changelog
- 2026-12-11: first version (backend; contract 2.4 with the storefront part).
