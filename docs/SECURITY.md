# Security Policy & Controls — WooCommerce Telegram & Bale Publisher v1.2.0

## Capabilities

* `wctbp_manage_channels` — Administrator only. Channels, templates, settings, migration, uninstall policy.
* `wctbp_publish_products` — Administrator and Shop Manager. Dashboard, products, queue, history/reconciliation.
* Capabilities are added on activation and removed on uninstall. No custom roles are created; capabilities are granted to existing roles only if the role exists.

## Request guards

* All POST actions call `Admin::guardPost($cap, $action)` which checks `current_user_can($cap)` and `check_admin_referer($action, Admin::NONCE)`.
* Preview (`wctbp_preview`) uses nonce action `wctbp_preview`, capability chosen from context (`template` → `wctbp_manage_channels`, `product` → `wctbp_publish_products`; default product). In `template` context an optional `template_body` is only previewed through the exact sanitizing renderer and is never stored.
* AJAX product search (`wp_ajax_wctbp_product_search`) uses nonce `wctbp_product_search` (`nonce` field) and `wctbp_publish_products`.
* AJAX live template preview (`wp_ajax_wctbp_template_preview`) uses nonce `wctbp_template_preview` (`nonce` field) and `wctbp_manage_channels`; the submitted `body` is sanitized with `Templates::sanitizeBody()`, rejected above `Templates::MAX_BODY`, rendered with the exact renderer, and never written to the database.
* Redirects use `wp_safe_redirect` and `exit`. In test mode (`WCTBP_TESTING`) a `RuntimeException` replaces redirect/exit for testability; production never enables it.
* Destructive destination deletion requires typed exact destination label; unreachable/unfinished work checks prevent orphaning in-flight jobs.
* Bulk resync/unpublish require `confirm_destructive`; single-product resync/unpublish require `_wctbp_confirmed` or `confirm_destructive`; the browser dialog fills these only after user confirmation. Missing confirmation is refused server-side with a flash message and no job created.
* Publishing/resync to an inactive channel is refused both in `Publisher::sync`/`resync` and in `Admin_Products::handleProductAction`/`handleBulkAction`.

## Input and output

* All superglobal reads are `wp_unslash` + sanitize (e.g. `sanitize_text_field`, `sanitize_key`, `absint`, `sanitize_textarea_field`, `wp_kses_post` where allowed). IDs cast to int. Providers restricted to known allowlist.
* SQL uses `$wpdb->prepare` or `insert/update/delete` with explicit formats. Table names come from internal `Plugin::table()` only.
* Output escaped by context (`esc_html`, `esc_attr`, `esc_url`, `esc_textarea`, `wp_kses_post` for trusted badge/label markup). No raw token is ever rendered; token inputs are always empty with masked placeholder and "leave blank to keep".
* `Admin_Products::previewBubbleHtml()` escapes every rendered field (channel label, provider label, photo URL via `esc_url`, visible text, button text, warnings, error) and is the single path used by both server preview and AJAX live preview. XSS probes for preview text/labels/warnings are covered by `Release120Test`.
* Errors from providers are redacted (`Crypto::redact`) before persistence/display so bot tokens cannot leak via API error messages or request URLs.
- Product search term is sanitized, length-limited to 100 characters, and all generated SQL uses `$wpdb->prepare` with `esc_like`.

## Message markup and media safety

* Telegram HTML: product/template text is escaped (`&`, `<`, `>`), `href` attributes are attribute-escaped, and only `https/http` URLs pass `Media::isHttpUrl`. Product data cannot inject tags or attributes into `parse_mode=HTML` messages.
* Bale Markdown: delimiters (`\`, `*`, `[`, `]`, backtick and boundary `_`) are backslash-escaped and link targets percent-encode spaces/brackets/parentheses. Bale requests never include `parse_mode`; `disable_web_page_preview`/`supports_streaming` remain Telegram-only capabilities.
* Raw URL disclosure: literal product URLs (with or without UTM) in template text, product values or custom captions are replaced with the short anchor, and visible-length checks operate on the rendered visible text — the URL never appears as visible message text.
* Single purchase path: button-only or single text-link only, never both, so users are not sent through duplicate/conflicting purchase links. Button rejection fallback retries only on definitive button-related rejection and never on ambiguous/transport outcomes.
* Local photo files: only Media Library attachments whose declared MIME matches detected JPG/PNG/WebP content, size 1 byte–10 MB, width+height ≤ 10000 and ratio ≤ 20:1 are uploaded. Invalid local files are rejected (no URL bypass); URL-only fallback requires a public `http(s)` host. Filenames are sanitized and the multipart field name is restricted to `[A-Za-z0-9_.-]`.
* Public-URL warning: localhost/loopback/private/reserved hosts are detected and warned about (non-blocking) in preview, snapshots and events; the plugin never fabricates a public domain.

## Secrets & cryptography

* Tokens encrypted using libsodium `sodium_crypto_secretbox` with a 32-byte key derived via SHA-256 from `AUTH_KEY` (and prefix `wctbp|`), stored as `wctbp-enc:v1:` + base64(nonce || ciphertext).
* **AUTH_KEY rotation / corrupt token policy:** effective status is derived from decryptability (`Destinations::connectionStatus()`); undecryptable tokens block activation and metadata-only saves (a new token must be entered), are marked `needs_reconnect` on queued `token_unavailable` failures, and appear as dashboard/UI warnings. Re-entering a valid token resets verification to `unverified` until retested. The token field is always empty when editing and the stored token is never redisplayed.
* Sodium is checked at runtime; encryption failure refuses to save token rather than storing plaintext.
* No token is stored in logs/events/reports/HTML/URLs; tests assert absence of token/ciphertext leakage across all eight admin pages.
* Nonce and capability denials return generic messages; AJAX endpoints return JSON success:false with a translatable message.
* Connection tests snapshot the credentials ciphertext before the network call (`expectedCredentials`); stale results are ignored if credentials changed or the destination was deleted, and messages are redacted with the known token (`recordTest(..., $knownToken)`).
* Migration batches are serialized by the non-blocking advisory lock `wctbp_migration_run` to prevent concurrent batch state/cursor races.
* UTF-8 limits use `WCTBP\Str` (mbstring when available, safe fallback otherwise) so missing mbstring cannot fatal or corrupt truncation.

## Channel lifecycle and inactive enforcement

* `Destinations::connectionStatus()` distinguishes `verified`, `failed`, `unverified` and `needs_reconnect`; `Admin::destinationStatus()` reports `inactive` separately (never conflated with a broken token). UI labels and tones differ for each state.
* Deactivating a channel cancels pending jobs (`destination_disabled`), blocks publishing/resync at domain/handler/UI levels, while preview remains allowed with an explicit warning. Unpublish/cleanup of known remote messages remains possible.

## Network

* Only Telegram (`https://api.telegram.org/bot<token>/<method>`) and Bale (`https://tapi.bale.ai/bot<token>/<method>`) API hosts are reachable; tests assert rejection of arbitrary URLs and providers.
* `wp_remote_post` is used with explicit timeout; TLS verification remains WordPress default; response size/shape validated; unreadable/odd responses classified as ambiguous/Unknown rather than retried.
* No automatic retry for timeouts/5xx/unreadable responses; retry only for 429/temporary transient outcomes, bounded attempts with backoff.
* Telegram-only API parameters (`disable_web_page_preview`, `supports_streaming`) are capability-gated; Bale requests use documented shared fields only.
* Concurrency: channel mutations (`save`, `setActive`, `delete`) and worker delivery serialize on MySQL advisory lock `wctbp_dest_<id>`; worker lock order is job lock → channel lock; recovery uses non-blocking job/task locks so live workers are never reclassified while executing. If a channel is deleted while a job is `running`, the job becomes `unknown` (`destination_deleted_ambiguous`), never silently canceled.

## Legacy data & uninstall

* Migration only reads legacy `osh_*`; refuses while legacy plugin active; no scheduling of legacy jobs/tasks; chunked/resumable/idempotent.
* Uninstall keep mode: removes capabilities only. Delete mode: removes own `wctbp_*` tables/options/transients/meta/schedules; never touches `osh_*`.

## Testing security coverage

* Integration suite verifies unauthenticated/Subscriber/incapable role denial, wrong/missing nonce denial on every POST handler and both AJAX endpoints, XSS escaping of stored payloads and preview bubble content, token/ciphertext non-disclosure in all admin pages, unsafe URL filtering, preview capability mapping, open-redirect protection, token redaction in transport/job/state/events, tampered-token reconnect policy, destination lock contention with a second DB connection, live-worker recovery lock skipping, server-side destructive confirmations, inactive-channel blocking, and template-body sanitization.
* Stateful suite verifies uninstall keep/delete isolation, migration read-only/idempotency/no-schedule guarantees, and migration concurrent-run refusal.
* Browser verification (Chromium against the local WordPress site) covers navigation, search, preview, RTL/mobile rendering and absence of JS console errors; see `docs/TESTING.md` for exact results and limitations.

## Reporting

This is a private/independent plugin maintained by `mahditak-coder`. Report security issues privately to the repository owner rather than opening a public issue with exploit details.
