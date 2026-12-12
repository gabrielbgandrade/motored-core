---
name: motored-module-google-login
description: Rules for the Google login module ("Continuar con Google": OAuth 2.0 Authorization Code + PKCE with OpenID Connect, REST start/callback routes, encrypted state cookie, account linking, staff blocked, buttons on login, registration, checkout and My Account, shortcode [motored_google_login]). Use when touching src/Modules/GoogleLogin, assets/css/google-login.css or the Google settings in WooCommerce > Settings > Motored.
---

# Google login module

Read `src/Modules/GoogleLogin/README.md` first.

## Purpose
Customers sign in, or create their store account, with their Google account. The backend (REST routes, state cookie,
token validation, account linking, admin settings) is the engine; the buttons, notices and My Account unlink form are
the storefront part (contract 2.4, see `docs/THEME-CONTRACT.md`).

## Files and roles
- `GoogleLoginModule.php`: bootstrap. Registers hooks only; routes in REST requests, settings in admin, storefront in
  frontend requests.
- `Config.php`: option `motored_google_login`, constants, `is_ready()`, `start_url()`, `callback_url()`, the settings
  rows and the `RESULT_*` codes (the interface the storefront part reads).
- `OAuthController.php`: `start` and `callback` REST handlers (PKCE, state, nonce, token exchange, sign-in, 302 back).
- `StateCookie.php`: the encrypted, single-use state cookie (`motored_google_oauth`).
- `IdToken.php`: pure claim validation of the `id_token` (issuer, audience, expiry, nonce, `email_verified`, `sub`).
- `AccountLinker.php`: resolves the store user (by `sub`, then e-mail, then new customer) and signs them in; blocks staff.
- `GoogleAdmin.php`: custom settings rows (secret field, callback URL, locked Client ID), secret save and delete.
- `Storefront.php`: registers the storefront hooks, callbacks read no option until they fire.
- `Buttons.php`: button markup and the `[motored_google_login]` shortcode.
- `ResultNotice.php`: friendly notice from `?motored_google=<code>` and the analytics events.
- `AccountPanel.php`: "Account linked with Google" block and the unlink form in My Account.
- `Assets.php` + `assets/css/google-login.css`: structural CSS, loaded only where a button or the panel prints.

## REST routes (fixed)
- `GET /wp-json/motored-core/v1/google/start?redirect_to=URL`
- `GET /wp-json/motored-core/v1/google/callback?code&state` (or `?error=access_denied`)
- Both are public (`permission_callback => __return_true`), answer `302` with `Location` and no body, and call
  `nocache_headers()`.
- The redirect URI registered in Google Cloud must match `Config::callback_url()` exactly:
  `https://motored.ar/wp-json/motored-core/v1/google/callback`. A change of domain or REST prefix breaks sign-in until
  Google Cloud is updated too.

## Settings
- WooCommerce > Settings > Motored > Google sign-in, administrators only (`manage_options`).
- Option `motored_google_login` (`autoload=false`): `enabled` (no), `client_id`, `checkout_card` (yes).
- Client Secret: own option `motored_google_login_secret` (`autoload=false`, encrypted with `Support\Secrets`, never in
  REST, never rendered back). Write-only field, empty keeps it, Replace / Delete with their own nonce and confirmation.
- Constants `MOTORED_GOOGLE_CLIENT_ID` and `MOTORED_GOOGLE_CLIENT_SECRET` in `wp-config.php` take priority over the
  panel; the fields turn read-only.
- "Ready" needs the switch, the Client ID and the Client Secret. Without libsodium `start` goes back with `failed`.
- Uninstall removes the secret, the option and (with "delete data") the user meta `motored_google_sub`.

## Security rules
- PKCE S256 plus `state` and an OIDC `nonce`. Never weaken one of the three.
- State cookie: encrypted (libsodium secretbox, authenticated), HttpOnly, `Secure` on HTTPS, `SameSite=Lax`, 10 minutes,
  scoped to the module's REST path, and SINGLE USE (expired as soon as the callback reads it). No transient and no
  database write in `start`.
- Token exchange: `wp_remote_post` with timeout 10 s and `redirection => 0`. It is the only synchronous external HTTP
  call and runs only inside the customer's callback, never on page views or from a scheduler.
- `id_token`: no signature check, on purpose (received directly from Google's token endpoint over TLS in answer to our
  own authenticated request). The claims are still validated; `email_verified` must be strictly `true`.
- Staff are never signed in by Google (`manage_options` or `manage_woocommerce`), neither by `sub` nor by e-mail
  (`blocked`).
- An account already tied to a different `sub` is refused with `failed`; no account picker.
- REST requests do not load the WooCommerce session: never call `wc_add_notice()` in these routes. Results travel as
  `?motored_google=<code>` on the landing page (`Config::RESULT_PARAM`). The return URL is validated with
  `wp_validate_redirect()` and must be same-site.
- Logs (`wc_get_logger()`, source `motored-google-login`, honoring the plugin log level): result code and user ID only.
  NEVER log the authorization code, tokens, client secret, state, verifier, nonce or e-mail (`Logger::redact_string()`,
  `Logger::protect()`).
- Secret: write-only in the UI, audit log without the value, unreadable-state warning instead of a silent failure.
- Creating a new customer uses `wc_create_new_customer()`, so WooCommerce sends its own set-password e-mail; never set a
  password from the module.

## Storefront hooks and BEM classes
- Hooks (frontend only): `woocommerce_login_form_start`, `woocommerce_register_form_start`,
  `woocommerce_before_checkout_form` (priority 5, guests only), shortcode `motored_google_login`,
  `template_redirect` (priority 5: `ResultNotice::handle`, `AccountPanel::handle_unlink`),
  `woocommerce_after_edit_account_form` (`AccountPanel::render`).
- Buttons: `div.motored-google-login.motored-google-login--login|register|shortcode` > `a.motored-google.motored-google--login|register|checkout|shortcode[rel=nofollow]` > `span.motored-google__icon` + `span.motored-google__label`; `p.motored-google-login__divider` ("or with your e-mail") on login and register only.
- Checkout card: `div.motored-google-checkout` > `p.motored-google-checkout__title`, `p.motored-google-checkout__text`, the button, `p.motored-google-checkout__trust`.
- My Account: `section.motored-google-account` > `p.motored-google-account__status`, `form.motored-google-account__form` > `button.motored-google-account__unlink`, `p.motored-google-account__note`.
- Shortcode: `[motored_google_login label="" redirect=""]`.
- Nothing prints for logged-in visitors, on order-pay or order-received pages, or when the module is not ready.
- The Google button follows Google's brand guidelines (official multicolor "G" svg): keep its look and label wording.
- Markup, class or shortcode changed = update `docs/THEME-CONTRACT.md` (section 2, "Google sign-in (2.4)"), bump
  `Api::CONTRACT` when the surface changes, and update the theme (`themes/flatsome`) in the same piece of work.

## Analytics
- `login` and `sign_up` events with `method = google` (group `modules`, browser transport), published with
  `Events::publish()` by `ResultNotice` on the page that receives the result. Only the method is sent, never the e-mail
  or the `sub`. Documented in `src/Modules/Analytics/README.md` and `docs/ANALYTICS.md`.

## Tests
- `tests/Unit/Modules/GoogleLogin/` (ConfigTest, StateCookieTest, IdTokenTest, AccountLinkerTest, OAuthControllerTest,
  ButtonsTest, ResultNoticeTest, AccountPanelTest, GoogleAdminSecretTest, GoogleLoginModuleTest).
- Shared doubles: `tests/Unit/Fixtures/GoogleLoginDoubles.php`, `tests/Unit/Modules/GoogleLogin/StorefrontStubs.php`.
- Run `php vendor/bin/phpunit tests/Unit/Modules/GoogleLogin` (libsodium must be loaded; on Windows
  `php -d extension=sodium ...`). Staging checks: `docs/VERIFY.md` rows 151-155.
- Also covered by `tests/Unit/PluginTest.php` (module registration) and `tests/Unit/Support/ThemeContractTest.php`
  (contract surface).

## Checklist
- Touching the routes, the redirect URI or the cookie: re-check the Google Cloud note in the README and `docs/VERIFY.md`.
- After changes: `composer check`, then `motored-review`, and log findings in `docs/PROJECT.md`.
