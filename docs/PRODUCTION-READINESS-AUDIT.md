# Production Readiness Audit — WooCommerce Telegram & Bale Publisher v1.1.0

Date: 2026-12-25  
Audited base: `v1.0.1` (`8c932fb` — merge of `fix/v1.0.1-production-hardening`)  
Target release: `v1.1.0` — branch `fix/v1.1.0-telegram-links-media`  
Previous audit: `docs/PRODUCTION-READINESS-AUDIT.md` at v1.0.1 (11 findings: P0=0, P1=5, P2=4, P3=2 — all fixed in 1.0.1).

## 1. Scope and method

Full re-audit of the repository after implementing the product-link and media-delivery changes: runtime PHP (`woo-telegram-bale-publisher.php`, `uninstall.php`, `includes/*.php`), admin JavaScript/CSS (`assets/`), SQL/schema (`Install`, migrations), PHPUnit unit/integration/stateful suites, test bootstrap/mocks, Composer/PHPCS config, build/POT scripts, GitHub Actions workflows, readme/docs and release metadata.

Manual review was combined with executable checks on PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, using disposable WordPress + database installations. Provider behavior was checked against the official Telegram Bot API documentation and the official Bale documentation (`https://docs.bale.ai/`, `https://docs.bale.ai/markdown-formatting`, `https://docs.bale.ai/links`) separately; Telegram behavior was never assumed for Bale.

The audit also covered the mission requirements: no visible raw long product URL, provider-specific link syntax, real Bot API parameters, canonical product URLs with UTM preserved, inline keyboard button «مشاهده محصول و ثبت سفارش», real image bytes uploaded from the Media Library, size/dimension/MIME checks, error recording, non-blocking public-URL warning for local-only sites, visible caption/text limits, preview/audit snapshots, and complete capability/security regression coverage.

### Severity scale

* **P0** — Critical: exploitable security issue, unrecoverable data loss, or remote compromise.
* **P1** — High: core correctness/data-integrity/security failure in publishing, media, links, credentials or recovery.
* **P2** — Medium: compatibility failure, provider-contract mismatch, markup/escaping failure, disclosure risk, or release-process gap.
* **P3** — Low: documentation drift, observability/UX clarity, low-frequency hardening.

## 2. Findings summary

| Severity | Found | Fixed | Accepted / residual |
|---|---:|---:|---:|
| P0 | 0 | 0 | 0 |
| P1 | 2 | 2 | 0 |
| P2 | 3 | 3 | 0 |
| P3 | 2 | 2 | 0 |
| **Total** | **7** | **7** | **0** |

All 7 findings are fixed in `v1.1.0` and covered by automated tests. Live Bale delivery, external reachability of the local test site's product link and browser E2E checks remain **NOT TESTED** (see §8); these are verification limitations, not open code findings.

## 3. Findings and fixes

### F-01 — P1 — Product links rendered as long raw URLs; visible length measured raw markup

* **Where:** `includes/class-templates.php` — `Templates::values()`, `renderForProduct()`, old `renderBody()`.
* **Behavior/risk:** every template `{link}` was replaced with the full tracked URL, and Telegram/Bale posts showed the long raw product URL in the message body. Custom captions appended `🔗 <raw URL>` when no link was present, and captions containing a raw URL kept it visible. Length checks counted the raw URL/HTML markup rather than visible characters, so the 1024/4096 limits did not match what users see and long URLs could push valid content over the limit.
* **Scenario:** publishing any product produced a message body such as `🔗 http://127.0.0.1:8098/?product=123&utm_source=wctbp_telegram&utm_medium=channel` in Telegram/Bale.
* **Fix:** new `WCTBP\Message` helper renders provider-specific anchors. Telegram sends `parse_mode=HTML` with `<a href="canonical-tracked-url">مشاهده محصول</a>`; Bale sends `[مشاهده محصول](canonical-tracked-url)` with no `parse_mode`. Any literal product URL (tracked and untracked permalink) in template text, product values or custom captions is replaced by the short anchor; custom captions without a link get `\n\n🔗 ` + anchor. Length checks use `Message::visibleLength()` (visible text after markup/URL removal). The inline keyboard button «مشاهده محصول و ثبت سفارش» keeps the same canonical URL (UTM preserved). A product without a valid http(s) permalink fails render with a clear error and is never queued without its link/button.
* **Tests:** `MessageTest` (5 tests), `LinkMediaTest::testTelegramAndBaleRenderShortClickableLinksWithoutVisibleRawUrlOrWarnings`, `testProviderPayloadsUseTelegramHtmlAndBaleMarkdownWithParseModeGates`, `testVisibleLengthLimitUsesRenderedTextNotRawHtml`, `testProductWithoutValidPermalinkFailsRenderWithClearError`, updated `PublishingTest` link assertions.

### F-02 — P1 — Product photos were URL-only; no file validation or multipart upload

* **Where:** `includes/class-media.php` — `Media::photoAttachment()`; `includes/class-provider.php` — `Provider::send()`; `includes/class-transport.php` — new `Transport::multipart()`; `includes/class-publisher.php` — `deliverJob()`/`providerPhotoFile()`.
* **Behavior/risk:** the plugin only sent `photo=<URL>` to the Bot API. A site reachable only on localhost/private network (like the test Jungle site) could never deliver its product image because Telegram/Bale could not fetch the URL, and the local file was never checked for actual image content, MIME mismatch, size or dimensions. Nothing recorded a media error before queueing beyond attachment MIME/URL checks.
* **Scenario:** publishing a product with a Media Library JPG on a localhost site → API fails to download the photo or the message falls back to text without a clear media validation path.
* **Fix:** `Media::photoAttachment()` resolves the local file via `get_attached_file()` (fallback `wp_get_upload_dir()` + `_wp_attached_file`), validates `validatePhotoFile()` (readable, 1 byte–10 MB, real JPG/PNG/WebP via `getimagesize`/`wp_get_image_mime`/finfo, content MIME must match declared attachment MIME, width/height > 0, width+height ≤ 10000, aspect ratio ≤ 20:1) and returns `file`, `size`, `width`, `height`, `mime` plus existing keys. `Publisher` passes `photo_file` in the provider payload. `Provider::send()` revalidates the file and `Transport::multipart()` uploads the bytes as `multipart/form-data` with the `photo` part, caption, parse_mode (Telegram only) and reply_markup. Invalid/oversized/corrupt local files are rejected with no URL bypass; URL-only fallback is allowed only when no local file exists and `Message::isPublicUrl($url)` is true. Media rejections produce a render warning and a `render_warning` event; text fallback preserves publishing.
* **Tests:** `MediaTest` (+5 tests), `ProviderTest::testSendRejectsInvalidLocalPhotoFileBeforeAnyNetworkCall`, `LinkMediaTest::testRealProductPublishesMultipartImageAndFullDetailsToTelegramAndBale`, `testInvalidLocalPhotoIsRejectedWithoutUrlBypassAndFallsBackToTextWithWarning`, `testVariableProductVariationInheritsParentImageAndPublishesOwnPrice`; `HttpMock` parses multipart fields/files and asserts exact uploaded bytes, filename, MIME and headers.

### F-03 — P2 — Bale markup was not provider-separated (`parse_mode`/HTML risk)

* **Where:** `includes/class-provider.php`, `includes/class-telegram-provider.php`, `includes/class-bale-provider.php`.
* **Behavior/risk:** after adding HTML links for Telegram, sharing the same payload with Bale would send `parse_mode=HTML` and/or HTML tags, which are absent from Bale's official API docs. Bale's official documentation says messages are formatted as Markdown and describes `[text](url)` links, `*bold*`, `_italic_`, code fences and no `parse_mode` parameter.
* **Scenario:** Bale receives `parse_mode=HTML` or `<a href>` markup it does not document.
* **Fix:** added `parse_mode_html` capability to `Telegram_Provider` only (plus `markdown_links` on both). `Provider::send()` and `Provider::edit()` add `parse_mode=HTML` only for providers with `parse_mode_html`; Bale keeps Markdown links and never receives `parse_mode`, `disable_web_page_preview` or `supports_streaming`.
* **Tests:** `ProviderTest::testProviderCapabilitiesMatchOfficialApiContracts`, `LinkMediaTest::testProviderPayloadsUseTelegramHtmlAndBaleMarkdownWithParseModeGates`, updated `PublishingTest::testProviderPayloadsAreCapabilityGatedForTelegramAndBale`.

### F-04 — P2 — Unescaped product/template text could break or inject provider markup

* **Where:** `includes/class-message.php` — `escapeText`, `escapeHtmlText`, `escapeHtml`, `escapeMarkdown`, `escapeWithLinks`, `visibleText`.
* **Behavior/risk:** product titles/descriptions could contain `&`, `<`, `>` (breaking Telegram HTML parsing once `parse_mode=HTML` is enabled) or Markdown delimiters (`*`, `_`, `[`, `]`, backticks) that alter Bale formatting or create unintended links. A title/description could also contain the raw product URL.
* **Scenario:** product title `کالای <ویژه> & تست` or `[x](https://evil.example)` would break entities or create formatting/links in the rendered message.
* **Fix:** Telegram text is escaped for `&`, `<`, `>` (text nodes) and attribute-escaped in `href`; Bale Markdown delimiters (`\\`, `` ` ``, `*`, `[`, `]`, and phrase-boundary `_`) are backslash-escaped; link URLs percent-encode spaces/brackets/parentheses. Raw product URLs are replaced by the fixed short anchor. `visibleText()` decodes the provider markup so the visible length and preview match the recipient's view.
* **Tests:** `MessageTest::testMarkupIsEscapedPerProviderSoContentCannotInjectMarkup`, `testRawProductUrlsAreReplacedByAnchorsInBodyText`, `testVisibleLengthIgnoresAnchorHrefAndMarkup`; `LinkMediaTest` uses a product title containing `&`, quotes, brackets and asterisks for both providers.

### F-05 — P2 — Local-only site/product URLs produced no warning

* **Where:** `includes/class-message.php` — `isPublicUrl()`, `publicUrlWarning()`; `includes/class-templates.php` — `publicLinkWarning()`.
* **Behavior/risk:** the plugin allowed publishing when WordPress `home_url` or the product permalink was `localhost`/private IP, without telling the operator that external users could not open the link. Conversely, faking a public domain would violate the requirement that the canonical real product URL is preserved.
* **Scenario:** the Jungle test site has `WP_HOME`/`WP_SITEURL` = `http://127.0.0.1:8098`; a published link is only reachable locally.
* **Fix:** `Message::isPublicUrl()` rejects empty/invalid URLs, non-http(s) schemes, `localhost`, `0.0.0.0`, loopback/private/reserved IPs and `.localhost`/`.local`/`.internal`/`.lan`/`.home`/`.test`/`.invalid`/`.example` hosts. `Templates::renderForProduct()` adds a non-blocking Persian warning when either the product link or site `home_url` is not public. The warning is shown in admin preview, included in `render` results and job snapshots (`warnings`), and logged as a `render_warning` event on delivery. The canonical URL is never replaced with a fake domain.
* **Tests:** `MessageTest::testPublicUrlDetectionRejectsLocalPrivateAndSpecialUseHosts`, `LinkMediaTest::testLocalHostLinkProducesNonBlockingPublicUrlWarningInPreviewRenderAndDelivery`.

### F-06 — P3 — Preview/audit snapshots lacked visible text and warnings

* **Where:** `includes/class-admin-products.php` — `handlePreview()`, `renderPreviewBox()`; `includes/class-publisher.php` — `sync()`, `resync()` snapshots.
* **Behavior/risk:** admin preview only displayed the raw provider markup string, and job snapshots did not record visible text or render warnings, making it hard to audit what was actually shown/delivered.
* **Fix:** render results include `visible_text`; preview stores and shows the visible text plus a collapsible `<details>` block with the technical markup (`dir="ltr"`); `sync()`/`resync()` store `visible_text` and `warnings` in `snapshot_json`; delivery logs `render_warning` events when warnings are present.
* **Tests:** `LinkMediaTest::testLocalHostLinkProducesNonBlockingPublicUrlWarningInPreviewRenderAndDelivery`, `testRealProductPublishesMultipartImageAndFullDetailsToTelegramAndBale` (snapshot assertions), `testInvalidLocalPhotoIsRejectedWithoutUrlBypassAndFallsBackToTextWithWarning` (warning event).

### F-07 — P3 — Version, changelog, docs and POT not updated for the new behavior

* **Where:** `woo-telegram-bale-publisher.php`, `readme.txt`, `README.md`, `CHANGELOG.md`, `docs/*.md`, `languages/woo-telegram-bale-publisher.pot`.
* **Behavior/risk:** version metadata, user documentation and translation catalog would not describe the new link/media behavior; new translatable strings would be missing from the POT file.
* **Fix:** bumped plugin header/`WCTBP_VERSION` to `1.1.0` (`WCTBP_DB_VERSION` stays `1.0.0` — schema unchanged), updated readme/changelog/docs, regenerated POT with `bin/build-pot.php` (572 strings, project version 1.1.0).
* **Verification:** `php bin/build-pot.php --check`, `composer lint`, build script and test suites.

## 4. Focus-area audit results (verified controls)

| Focus area | Verified behavior / test evidence |
|---|---|
| Telegram link presentation | `parse_mode=HTML`; `<a href="canonical URL with UTM">مشاهده محصول</a>`; no visible raw URL (`Message::visibleText`); inline keyboard button «مشاهده محصول و ثبت سفارش» with same URL. `LinkMediaTest::testProviderPayloadsUseTelegramHtmlAndBaleMarkdownWithParseModeGates`, `PublishingTest::testPublishSimpleProductToTelegramAndBaleCreatesStatePerDestination`. |
| Bale link presentation | Markdown `[مشاهده محصول](canonical URL with UTM)`; no `parse_mode`; no `disable_web_page_preview`/`supports_streaming`. Same tests plus `ProviderTest::testProviderCapabilitiesMatchOfficialApiContracts`. |
| No long raw URL / canonical URL + UTM | Literal URLs replaced in template values and custom captions; UTM `utm_source=wctbp_<provider>&utm_medium=channel` preserved in anchor target and button. `MessageTest::testRawProductUrlsAreReplacedByAnchorsInBodyText`, `LinkMediaTest::testTelegramAndBaleRenderShortClickableLinksWithoutVisibleRawUrlOrWarnings`. |
| Escaping / markup injection | `&`, `<`, `>` escaped for Telegram; Markdown delimiters escaped for Bale; `MessageTest::testMarkupIsEscapedPerProviderSoContentCannotInjectMarkup`; XSS payload tests in `AdminTest`. |
| Real image upload + validation | Multipart upload with exact PNG bytes, filename, MIME and header; rejection of corrupt/oversized local file without URL bypass; public-URL-only fallback; 10000 dimension sum and 20:1 ratio rejection; invalid media falls back to text with warning/event. `MediaTest` (+5), `ProviderTest` (+2), `LinkMediaTest` (8 tests). |
| Caption/text limits | Visible length after markup/URL stripping enforced at render and provider layers (1024 media / 4096 text). `LinkMediaTest::testVisibleLengthLimitUsesRenderedTextNotRawHtml`, `ProviderTest::testTelegramSendRejectsVisibleTextOverLimitDespiteShortHtmlMarkup`. |
| Public URL warning | Non-blocking warning in render/preview/snapshot/events for localhost/private/special-use URLs; publishing still succeeds; canonical URL preserved. `LinkMediaTest::testLocalHostLinkProducesNonBlockingPublicUrlWarningInPreviewRenderAndDelivery`, `MessageTest`. |
| Variable products | Variation inherits parent image; own price; multipart upload; caption edit keeps photo. `LinkMediaTest::testVariableProductVariationInheritsParentImageAndPublishesOwnPrice`. |
| Destination lock logic / credentials | Unchanged from v1.0.1 and re-run: `DestinationTest` (9 tests) incl. mutation locks, tampered token reconnect, Bale unsupported `getChatMember`, token redaction. |
| Queue integrity / idempotency / retry | Unchanged from v1.0.1 and re-run: `QueueTest` (14 tests) for 429 retry/backoff, max attempts, timeout/5xx/unreadable → unknown/no auto-retry, lease recovery, dedupe/force, needs_review, rate limit deferral, bulk chunk cursor, destination lock/races, token redaction in transport. |
| Admin security | Capability + nonce guards, preview visible text + warnings, no token leakage: `AdminTest` (9 tests), `LinkMediaTest` preview test. |
| Migration / uninstall isolation | `MigrationTest` (3 stateful tests), `UninstallTest` (2 stateful tests), unchanged and re-run. |
| Mail/HTTP host allowlist | Only `api.telegram.org` and `tapi.bale.ai` in `Provider` subclasses; `HttpMock` blocks all non-provider URLs in tests. |

## 5. Changed files

Runtime:
* `includes/class-message.php` (new) — provider-specific links, escaping, visible text/length, public URL detection.
* `includes/class-media.php` — local photo file resolution/validation and public-URL fallback rule; constants for 10 MB / 10000 / 20:1.
* `includes/class-templates.php` — provider-specific rendering (`renderSource`), raw URL replacement, visible length, public-URL warning, `visible_text` result.
* `includes/class-transport.php` — `multipart()` upload helper; shared response parsing/redaction.
* `includes/class-provider.php` — visible-length validation, Telegram `parse_mode=HTML` gating, multipart photo upload with revalidation, edit parse_mode gating.
* `includes/class-telegram-provider.php` — `parse_mode_html`/`markdown_links` capabilities.
* `includes/class-bale-provider.php` — `markdown_links` capability (no `parse_mode_html`).
* `includes/class-publisher.php` — passes `photo_file`, stores `visible_text`/`warnings` in snapshots, logs `render_warning`.
* `includes/class-admin-products.php` — preview stores/renders visible text + technical markup.
* `woo-telegram-bale-publisher.php` — version `1.1.0`.
* `languages/woo-telegram-bale-publisher.pot` — regenerated (572 strings, project version 1.1.0).
* `readme.txt` — stable tag 1.1.0, feature list, changelog, upgrade notice.

Tooling/tests/docs:
* `tests/phpunit/bootstrap-unit.php` — stubs for `get_attached_file`, `wp_get_upload_dir`, `wp_get_image_mime`, `home_url`; includes `class-message.php`.
* `tests/phpunit/integration/HttpMock.php` — multipart parsing into fields + files (filename, MIME, bytes, size).
* `tests/phpunit/unit/MessageTest.php` (new), `MediaTest.php`, `ProviderTest.php`.
* `tests/phpunit/integration/LinkMediaTest.php` (new), `PublishingTest.php`.
* `README.md`, `CHANGELOG.md`, `docs/ARCHITECTURE.md`, `docs/USER-GUIDE.md`, `docs/SECURITY.md`, `docs/TESTING.md`, `docs/PRODUCTION-READINESS-AUDIT.md`.

## 6. Provider documentation review — separate Telegram vs Bale

### Telegram (official Bot API)

* Endpoints used (unchanged): `getMe`, `getChat`, `getChatMember`, `sendMessage`, `sendPhoto`, `sendVideo`, `editMessageText`, `editMessageCaption`, `deleteMessage`; base `https://api.telegram.org/bot<token>/<method>`.
* HTML formatting: supported tags include `<a href="...">`, and `&`, `<`, `>` must be escaped in text. Plugin escapes text and attributes and passes `parse_mode=HTML` on `sendMessage`, `sendPhoto`, `sendVideo`, `editMessageText` and `editMessageCaption`.
* `disable_web_page_preview` and `supports_streaming` remain Telegram-only capabilities; `reply_markup` JSON inline keyboard is unchanged («مشاهده محصول و ثبت سفارش»).
* Photo upload: `sendPhoto` accepts `multipart/form-data` with a `photo` file part; the plugin uploads local Media Library bytes and keeps URL-only payloads for public-URL fallback. Limits enforced: max 10 MB, width+height ≤ 10000, aspect ratio ≤ 20:1, JPG/PNG/WebP.
* Captions: 0–1024 characters after entities parsing — the plugin counts visible text.

### Bale (official docs at docs.bale.ai)

* Base `https://tapi.bale.ai/bot<token>/<method>`; docs state GET/POST with query, urlencoded, JSON and multipart/form-data.
* Formatting page (`docs.bale.ai/markdown-formatting`): message text is Markdown; bold `*text*`, italic `_text_`, links `[text](url)`, code backticks/fences, short text ```` ```[title]content``` ````; no `parse_mode` parameter is documented. Plugin emits `[مشاهده محصول](url)` and never sends `parse_mode`.
* `sendPhoto` docs list photo as file_id, HTTP URL or multipart upload, `caption` 0–4096; plugin uses the shared conservative 1024-character media caption cap and uploads local files as multipart form-data.
* `sendMessage`/`sendVideo` docs omit `disable_web_page_preview` and `supports_streaming`; those parameters are capability-gated to Telegram only.
* **Documented gaps/ambiguities:** rate limits are dynamic/interactive without numeric values (plugin defaults 1000 ms / 20 per minute are conservative local throttles); `sendPhoto` parameter table anomalously lists `from_chat_id` as required (not sent); `getChatMember` is documented but live availability was not verified without Bale credentials; Bale's Markdown escape behavior is not documented and live Bale rendering is **NOT TESTED**.

## 7. Executed verification (2026-12-25)

Environment: PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, sodium enabled; Composer dependencies from a shared development vendor directory (not committed).

| Check | Result | Details |
|---|---|---|
| PHP syntax (`php -l`) + focused PHPCS | PASS | 29 PHP files; 0 errors, 0 warnings |
| JS syntax (`node --check`) | PASS | assets + tests JS |
| Unit (`phpunit.xml.dist`) | OK | 58 tests, 382 assertions |
| Integration (`phpunit-integration.xml.dist`) | OK | 55 tests, 1304 assertions |
| Stateful (`phpunit-stateful.xml.dist`) | OK | 5 tests, 359 assertions |
| POT freshness (`bin/build-pot.php --check`) | PASS | 572 strings |
| Deterministic runtime ZIP (`bin/build-plugin.sh`) | PASS | 34 runtime files, ZIP integrity + SHA-256 verified |
| Live Telegram test on Jungle | See mission final report | one clearly labeled test product post to the authorized destination; actual result recorded there |
| Live Bale test | NOT TESTED | no valid Bale credentials/private destination available |

## 8. Explicitly untested / limitations

1. **Live Bale delivery: NOT TESTED.** No valid Bale bot token/private destination was available; no token was fabricated. All Bale behavior is verified against official docs + mocked HTTP tests (`HttpMock`). Bale Markdown rendering/escape handling and Bale `sendPhoto` multipart behavior remain unverified live.
2. **Public product link on the local Jungle test site: NOT VERIFIED externally.** Jungle is configured with `WP_HOME`/`WP_SITEURL` = `http://127.0.0.1:8098` (DB values `http://127.0.0.1:8099` are overridden, `permalink_structure` is empty → plain `?product=` URLs). The plugin correctly emits a non-blocking public-URL warning and keeps the canonical URL; clicking the link from outside the machine cannot be verified until a real public domain is configured. No domain was faked.
3. **Live Telegram delivery scope:** the manual live check is a single clearly labeled test product post to the authorized destination; it is not a load test or production content campaign.
4. **Browser/E2E UI:** no Playwright/browser automation or visual regression was executed; admin UI is exercised via PHPUnit render/output assertions and admin-post/AJAX handlers. Preview visible text/warnings are covered by integration output assertions.
5. **Compatibility matrix:** locally executed on PHP 8.5.14, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2. PHP 8.1 is covered by GitHub CI matrix (`quality` job) but not local. Minimum declared bounds (WP 7.2, WC 11.3, PHP 8.1) are not exhausted across older WP/WC versions.
6. **Concurrency scope:** lock contention and live-worker recovery are tested with a real second `wpdb` connection holding MySQL `GET_LOCK`, not a multi-process/load stress test.
7. **Multisite:** uninstall multisite loop exists in code; automated stateful tests run single-site only.
8. **Action Scheduler async execution:** scheduling, dedupe, cursor chunking, lease recovery and handler logic are tested synchronously; long-running real Action Scheduler queue runners were not load-tested.
9. **Migration source schema:** tested against legacy fixtures matching the documented `osh_*` shape, not against a live OmniSeller Hub database.

## 9. Security, performance and compatibility notes

* **Security:** Telegram HTML text/attributes escaped; Bale Markdown delimiters escaped; only http(s) links pass `Media::isHttpUrl`; raw URLs replaced by fixed short anchors; local file validation prevents MIME/size/dimension abuse and URL bypass; multipart field names/filenames sanitized; tokens still encrypted with libsodium secretbox, redacted from transport/API/event errors, never rendered; every admin POST/AJAX path guarded by capability + nonce; SQL prepared; provider hosts allowlisted; redirects disabled; uninstall delete remains opt-in and scope-limited.
* **Performance:** message rendering is linear in text length; local image validation is limited to one attachment per product/variation; multipart upload is bounded by 10 MB; queue work remains bounded (10-item task chunks, 40-row pagination, bounded migration batches).
* **Compatibility:** PHP 8.1+ (CI 8.1/8.3, local 8.5.14), WordPress 7.2, WooCommerce 11.3.2 (HPOS compatibility declared), MariaDB 13.1 / MySQL 8.0 CI. Uses existing WordPress HTTP API (`wp_remote_post`) with explicit multipart body/header; `getimagesize`/finfo are core PHP.
* **Data integrity:** schema unchanged (`WCTBP_DB_VERSION` remains `1.0.0`); existing templates and DB data require no migration; job snapshots remain JSON with added `visible_text`/`warnings` keys; historical jobs are never modified or deleted.

## 10. Readiness verdict

**READY WITH LIMITATIONS.**

All audited P0–P3 code findings in this cycle (0 P0, 2 P1, 3 P2, 2 P3 = 7) are fixed and covered by passing unit/integration/stateful tests (118 tests, 2045 assertions), lint/PHPCS, POT check and deterministic ZIP build. The plugin implements short clickable Telegram/Bale links without visible raw URLs, real multipart image upload with validation, and non-blocking public-URL warnings, while preserving the v1.0.1 queue/idempotency/security guarantees. Limitations preventing an unconditional **READY** are: live Bale delivery is **NOT TESTED** (no credentials); the local test site's product link cannot be externally verified because the site is configured on localhost (no fake domain used); browser E2E and the full historical WP/WC matrix are not executed locally; concurrency evidence is lock-contention/live-worker simulation rather than multi-process load testing.
