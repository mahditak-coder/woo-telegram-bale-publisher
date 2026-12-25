# Security Policy & Controls — WooCommerce Telegram & Bale Publisher

## Capabilities

* `wctbp_manage_channels` — Administrator only. Destinations, templates, settings, migration, uninstall policy.
* `wctbp_publish_products` — Administrator and Shop Manager. Dashboard, products, queue, history/reconciliation.
* Capabilities are added on activation and removed on uninstall. No custom roles are created; capabilities are granted to existing roles only if the role exists.

## Request guards

* All POST actions call `Admin::guardPost($cap, $action)` which checks `current_user_can($cap)` and `check_admin_referer($action, Admin::NONCE)`.
* Preview uses nonce action `wctbp_preview`, capability chosen from context (`template` → `wctbp_manage_channels`, `product` → `wctbp_publish_products`; default product).
* AJAX product search uses nonce `wctbp_product_search` (`nonce` field) and `wctbp_publish_products`.
* Redirects use `wp_safe_redirect` and `exit`. In test mode (`WCTBP_TESTING`) a `RuntimeException` replaces redirect/exit for testability; production never enables it.
* Destructive destination deletion requires typed exact destination label; unreachable/unfinished work checks prevent orphaning in-flight jobs.

## Input and output

* All superglobal reads are `wp_unslash` + sanitize (e.g. `sanitize_text_field`, `sanitize_key`, `absint`, `sanitize_textarea_field`, `wp_kses_post` where allowed). IDs cast to int. Providers restricted to known allowlist.
* SQL uses `$wpdb->prepare` or `insert/update/delete` with explicit formats. Table names come from internal `Plugin::table()` only.
* Output escaped by context (`esc_html`, `esc_attr`, `esc_url`, `esc_textarea`, `wp_kses_post` for trusted badge/label markup). No raw token ever rendered; token inputs are always empty with masked placeholder and "leave blank to keep".
* Errors from providers are redacted (`Crypto::redact`) before persistence/display so bot tokens cannot leak via API error messages or request URLs.

## Secrets & cryptography

* Tokens encrypted using libsodium `sodium_crypto_secretbox` with a 32-byte key derived via SHA-256 from `AUTH_KEY` (and prefix `wctbp|`), stored as `wctbp-enc:v1:` + base64(nonce || ciphertext).
* Sodium is checked at runtime; encryption failure refuses to save token rather than storing plaintext.
* No token is stored in logs/events/reports/HTML/URLs; tests assert absence of token/ciphertext leakage across all seven admin pages.
* Nonce and capability denials return generic messages; the AJAX endpoint returns JSON success:false with translatable message.

## Network

* Only Telegram (`https://api.telegram.org/bot<token>/<method>`) and Bale (`https://tapi.bale.ai/bot<token>/<method>`) API hosts are reachable; tests assert rejection of arbitrary URLs and providers.
* `wp_remote_post` is used with explicit timeout; TLS verification remains WordPress default; response size/shape validated; unreadable/odd responses classified as ambiguous/Unknown rather than retried.
* No automatic retry for timeouts/5xx/unreadable responses; retry only for 429/temporary transient outcomes, bounded attempts with backoff.

## Legacy data & uninstall

* Migration only reads legacy `osh_*`; refuses while legacy plugin active; no scheduling of legacy jobs/tasks; chunked/resumable/idempotent.
* Uninstall keep mode: removes capabilities only. Delete mode: removes own `wctbp_*` tables/options/transients/meta/schedules; never touches `osh_*`.

## Testing security coverage

* Integration suite verifies unauthenticated/Subscriber/incapable role denial, wrong/missing nonce denial on every POST handler and AJAX endpoint, XSS escaping of stored payloads, token/ciphertext non-disclosure in all seven admin pages, unsafe URL filtering, preview capability mapping, open-redirect protection.
* Stateful suite verifies uninstall keep/delete isolation and migration read-only/idempotency/no-schedule guarantees.
* See `docs/TESTING.md` for executed results and limitations.

## Reporting

This is a private/independent plugin maintained by `mahditak-coder`. Report security issues privately to the repository owner rather than opening a public issue with exploit details.
