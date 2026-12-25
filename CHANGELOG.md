# Changelog

## 1.2.0 — 2026-12-25

* **Jahan admin redesign (complete RTL):** 4-section main navigation (خانه، محصولات، کانال‌ها، تنظیمات) plus advanced tools (قالب‌ها، صف عملیات، تاریخچه، مهاجرت و عیب‌یابی), preserving all legacy slugs (`wctbp`, `wctbp-products`, `wctbp-channels`, `wctbp-templates`, `wctbp-queue`, `wctbp-history`, `wctbp-settings`) and adding `wctbp-migration`. Responsive/mobile tables, accessible focus states, designed empty/loading/error/success states and full no-JS fallbacks.
* **Dashboard:** connection status, published count, pending operations, errors needing review, recent activity and dynamic next steps.
* **Products working center:** search by name, SKU, numeric product/variation ID, variation name/SKU and attribute value in normal GET and AJAX; category/status/type filters; product image, title, price, stock; per-channel status badges; simple-product and variation multi-select; destination selection; live total operation count before execution; explicit destructive confirmation; per-product preview destination/variation capture; «عملیات بیشتر» section with warnings; visual Telegram/Bale message bubble rendered by the exact server renderer.
* **Single primary purchase path:** default templates and button-supported providers use only the inline button; custom templates/captions with `{link}` or a product URL keep one short text link and no redundant button; definitive button rejection falls back to a server-rendered text-link message without `reply_markup`.
* **Template defaults and upgrade:** concise `standard`/`sale`/`short` defaults based on `{price_block}` without `{link}`; `WCTBP_DB_VERSION` bumped to `1.1.0` so `Install::maybeUpgrade()` calls `Templates::upgradeDefaults()` once, upgrading only untouched legacy system templates and preserving edited system and custom templates. Sale price block shows old/current price/discount only when a valid discount exists.
* **Variation consistency:** preview, personalization and publishing preserve `variation_id`; variation title/price/SKU/attributes/image are rendered explicitly; variable parents are rejected for direct publishing.
* **Inactive channels:** clearly labeled across products/channels/dashboard, blocked from publishing/resync at domain and handler level (single and bulk), and warned in preview; distinct from `needs_reconnect`, `failed` and `unverified`.
* **Stepwise channels page:** messenger → channel details → token → save → real connection test → status/result; token never redisplayed; low-use settings under advanced options; delete isolated under its own confirmation box.
* **Templates page:** clickable variable chips, live preview via guarded AJAX using the exact renderer (with no-JS fallback), separated shared CTA/provider behavior panel, restore defaults that preserves custom templates.
* **Persian queue/history:** statuses در انتظار، در حال ارسال، موفق، ناموفق، نیازمند بررسی; Persian operation/severity/event labels; humanized result codes with cause/remedy hints; explicit unknown-state guidance before any resend; safe retry limited to failed jobs.
* **Settings split:** «تنظیمات پیشرفته» (environment, uninstall policy, backup/restore guidance) and «مهاجرت و عیب‌یابی» (diagnostics, troubleshooting, migration wizard).
* **Server-side confirmation** for destructive single-product and bulk actions in addition to browser confirmation dialogs.
* **Tests:** new unit assertions (`TemplatesTest`) and `Release120Test` integration suite covering upgrade preservation, inactive blocking, search, filters, preview/variation capture, visual bubble escaping, bulk variation/confirmation, template live preview AJAX guards, button-fallback send/edit and end-to-end delivery, sale price validity, navigation/page structure, and queue/history labels.

## 1.1.0 — 2026-12-25

* Product link presentation: added `WCTBP\Message` for provider-specific rendering. Telegram sends `parse_mode=HTML` with `<a href="...">مشاهده محصول</a>`; Bale sends `[مشاهده محصول](url)` with its documented Markdown link form and no `parse_mode`. The inline keyboard button «مشاهده محصول و ثبت سفارش» keeps the canonical tracked URL (UTM preserved). Raw product URLs in templates, titles, descriptions and custom captions are replaced by the short link; custom captions without a link get one appended.
* Escaping and length limits: all template/product text is escaped per provider (`&`, `<`, `>` for Telegram HTML; Markdown delimiters for Bale), raw product URLs can never appear as visible link text, and 1024/4096 limits are checked against the visible text after markup parsing. Provider payload validation uses the same visible-length rule.
* Real photo upload: `Media::photoAttachment()` resolves the local Media Library file, verifies JPG/PNG/WebP content, MIME match, size (1 byte–10 MB), dimensions (sum ≤ 10000, ratio ≤ 20:1) and sends the bytes via `Transport::multipart()` (`multipart/form-data`) on `sendPhoto`. Invalid, corrupt, empty or oversized local files are rejected without URL fallback and produce a warning plus a `render_warning` event; URL fallback is only used when no local file exists and the URL is publicly reachable.
* Public-URL warning: `Message::isPublicUrl()` detects localhost, loopback, private/reserved IPs and local/special-use domains; `Templates::renderForProduct()` adds a non-blocking warning that is shown in preview/admin and stored in the job snapshot and render warning events. Canonical URLs are never replaced with a fake public domain.
* Publisher/queue integration: `photo_file` is passed to providers, job snapshots include `visible_text` and `warnings`, and `deliverJob()` logs `render_warning` events.
* Admin preview shows the visible text plus a collapsible technical markup box.
* New tests: `MessageTest` (5), `MediaTest` (+5), `ProviderTest` (+2), `LinkMediaTest` integration (8 tests covering HTML/Markdown links, escaping, multipart bytes, invalid media fallback, visible length, localhost warning, variable products, invalid permalink rejection).
* Version bumped to `1.1.0` (`WCTBP_DB_VERSION` remains `1.0.0`; schema unchanged).

## 1.0.1 — 2026-12-25

* Destination lifecycle hardening: per-destination locks for save/activate/deactivate/delete, atomic worker job→destination locking with post-lock re-read, pending jobs deferred without consuming attempts on contention, and deletion preserving ambiguous running jobs as `unknown` instead of canceling them.
* Recovery safety: lease expiry and stale-task reset skip jobs/tasks whose live-worker advisory locks are held.
* Credential lifecycle: detect undecryptable tokens (e.g. after AUTH_KEY rotation), block activation/edits without a valid token, ignore stale connection-test results after credential changes, mark destinations `needs_reconnect` on queued `token_unavailable` failures, and show dashboard/UI reconnect warnings.
* Resync correctness: retryable sends after a successful delete now persist cleared remote identity/state; ambiguous sends after delete stay `unknown` with no auto-resend; ambiguous deletes keep the remote id and do not send.
* UTF-8 helper (`WCTBP\Str`) replaces direct `mb_strlen`/`mb_substr` usage and byte-truncation fallback, with UTF-8-safe regex fallback when mbstring is unavailable.
* Provider contract accuracy: separate Telegram-only parameters (`disable_web_page_preview`, `supports_streaming`), Bale `getChatMember` capability with graceful unsupported handling, conservative Bale plugin-side rate limits, and token-redacted connection-test messages.
* Migration batches serialized with a non-blocking advisory lock; release workflow now gates release on integration and stateful tests.
* Expanded unit/integration/stateful coverage (46 unit, 47 integration, 5 stateful tests) and updated documentation, audit report, POT, and version metadata.

## 1.0.0 — 2026-12-25

* Extracted into an independent plugin (`woo-telegram-bale-publisher`, namespace `WCTBP`, prefix `wctbp_`).
* Telegram and Bale providers with strict API host allowlist, encrypted token storage and connection test.
* Durable queue with idempotency keys, active dedupe, leases, bounded retry only for 429/temporary errors, and explicit Unknown state without automatic resend for timeout/5xx/unreadable responses.
* Automatic edit on price/stock/content change via render fingerprint; unavailable policy retention with label/delete/keep handling.
* Pause/resume, resync (delete known old message + send fresh), unpublish and manual reconciliation for Unknown/needs_review.
* Per-provider system/custom templates, placeholders validation, personalization, media handling and caption limits.
* Products, queue, history, destinations, templates and settings pages with capability + nonce guards and token-safe rendering.
* Read-only, chunked, resumable, idempotent legacy migration wizard; legacy unfinished work never resumed.
* Isolated uninstall: keep mode removes only capabilities; delete mode removes only own data and preserves `osh_*`.
* Focused PHPCS ruleset, POT builder, deterministic ZIP builder, GitHub workflows, unit/integration/stateful test suites.
