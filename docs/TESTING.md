# Testing Guide & Executed Results

## Test layers

| Layer | Config / entrypoint | What it covers |
|---|---|---|
| Unit | `phpunit.xml.dist` | Crypto, Str UTF-8 helper/fallback, Price, Media (including local-file MIME/size/dimension/ratio validation), Message (provider-specific anchors, escaping, raw-URL replacement, visible length, public URL detection), Templates (defaults, unknown tokens, sanitization, single-purchase-path placeholders), Provider classification/sanitization/URLs/capabilities/visible-length and file validation. No WordPress runtime; minimal stubs. |
| Integration | `phpunit-integration.xml.dist` | Full WordPress + WooCommerce + plugin runtime with `WCTBP_TESTING=true`; uses mocked HTTP **only** for external Telegram/Bale endpoints (labelled `HttpMock`). Covers destinations/reconnect policy/locks, publishing flows/resync failure branches, queue retry/unknown/lease/task/chunk recovery/lock contention, admin security/UI, provider-specific HTML/Markdown links, escaping, multipart photo upload bytes, invalid media fallback, visible caption limits, localhost public-URL warnings, variable products, v1.2.0 upgrade preservation, inactive-channel blocking, search/filters/preview/bulk/template live preview/button fallback, sale price validity, server-side destructive confirmation and Persian queue/history labels. |
| Stateful | `phpunit-stateful.xml.dist` | Dedicated disposable DB; DDL, migration read-only/idempotency/no schedules/concurrent-run lock, uninstall keep/delete isolation. No transaction rollback reliance. |
| Browser (Chromium CDP) | `tests/browser/admin-e2e.mjs` | Real headless Chromium against a running WordPress site: login, all 8 admin pages, RTL direction, main navigation, AJAX + GET search (name/SKU/numeric ID/variation SKU), variation selection flow, preview bubble and publish-offer UI, bulk live count/confirmation UI, template chips + live AJAX preview, channels stepwise/edit form without token redisplay, queue/history/settings/migration pages, mobile viewport (390×844) overflow checks, JS console/uncaught errors, same-origin HTTP failures, screenshots. |

## Commands (from plugin root)

```bash
# Unit
composer test:unit

# Integration (WordPress core + WooCommerce + test DB)
WCTBP_TEST_WP_CORE_DIR=/path/to/wordpress \
WCTBP_TEST_DB_NAME=wctbp_phpunit_test \
WCTBP_TEST_DB_USER=root WCTBP_TEST_DB_PASSWORD= \
WCTBP_TEST_DB_HOST=127.0.0.1:3306 \
composer test:integration

# Stateful (separate database name containing test/qa/sandbox/ci)
WCTBP_TEST_WP_CORE_DIR=/path/to/wordpress \
WCTBP_TEST_DB_NAME=wctbp_stateful_test \
WCTBP_TEST_DB_USER=root WCTBP_TEST_DB_PASSWORD= \
WCTBP_TEST_DB_HOST=127.0.0.1:3306 \
composer test:stateful

# Focused WPCS + PHP/JS syntax lint (includes assets/admin.js and tests/browser/*.mjs)
composer lint

# POT check + deterministic runtime-only ZIP
composer pot:check
composer build

# Real-browser verification (requires a running local WP site + admin credentials file with 2 lines: user, password)
WCTBP_BASE_URL=http://127.0.0.1:8098 \
WCTBP_ADMIN_CREDENTIALS_FILE=/path/to/admin.txt \
WCTBP_SCREENSHOT_DIR=/path/to/screenshots \
WCTBP_BROWSER_REPORT=/path/to/browser-report.json \
node tests/browser/admin-e2e.mjs
```

The integration/stateful bootstrap refuses any DB name not containing `test`, `qa`, `sandbox` or `ci`, generates a temporary wp-tests config in the system temp dir (never committed), and defines test-only salts. The browser script never prints credentials; the screenshot capture script (`tests/browser/capture-pages.mjs`) uses the same env contract.

## Executed results in development environment (2026-12-25)

Environment: PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, sodium extension enabled, Chromium 159.0.8154.107 (headless). WordPress/WooCommerce loaded from a disposable local WordPress installation; Composer dependencies from a shared development vendor directory (not committed).

| Suite | Result | Tests | Assertions |
|---|---|---|---|
| Unit (`phpunit.xml.dist`) | OK | 59 | 392 |
| Integration (`phpunit-integration.xml.dist`, incl. `Release120Test`) | OK | 69 | 1575 |
| Stateful (`phpunit-stateful.xml.dist`) | OK | 5 | 359 |
| Focused PHPCS + `php -l` + `node --check` (`.js` + `.mjs`) | PASS | 29 PHP files + JS/MJS | 0 errors, 0 warnings |
| POT freshness (`bin/build-pot.php --check`) | PASS | 790 strings | project version 1.2.0 |
| Deterministic build (`bin/build-plugin.sh`) | PASS | 34 runtime files | ZIP integrity + SHA-256 verified |
| Browser E2E (`tests/browser/admin-e2e.mjs`, Chromium CDP) | PASS | 121 checks | 18 desktop/mobile screenshots; 0 JS console errors, 0 uncaught exceptions, 0 same-origin 4xx/5xx |
| Before/after screenshots (`capture-pages.mjs`) | PASS | 4 pages | v1.1.0 before + v1.2.0 after |
| Jungle 1.1.0→1.2.0 upgrade verification | PASS | — | destinations 1, templates 3, product_state 7, jobs 7, tasks 0, events 19 (all preserved); destination token still configured/verified; active plugins unchanged |

Browser verification notes:

* The browser run used the installed 1.2.0 package on the local WordPress site (`http://127.0.0.1:8098`).
* It intentionally did **not** click the final publish button: the only configured channel is the real channel `@motivateknowledge`, and sending test messages there is forbidden. The publish flow is covered by integration tests with `HttpMock` (including end-to-end button-rejection fallback).
* Every screenshot path and every individual check is recorded in the JSON report written to `WCTBP_BROWSER_REPORT`.
* No PHP warning/fatal/notice/deprecated lines appeared in the local PHP server log or in page output during the browser run.

### Coverage added in 1.2.0

* `TemplatesTest::testDefaultTemplatesUseSinglePurchasePathPlaceholders`: default templates use `{price_block}` and `{cta}`, never `{link}`, so the single button path is the default.
* `Release120Test` (14 integration tests):
  * `testUpgradeDefaultsUpgradesOnlyUntouchedSystemTemplatesAndPreservesUserTemplates`
  * `testRestoreDefaultsPreservesCustomTemplates`
  * `testInactiveDestinationIsLabeledBlockedFromPublishingButPreviewWarns`
  * `testSearchSupportsNameSkuNumericIdVariationSkuAndVariationAttribute`
  * `testProductBrowserFiltersByTypeAndCategoryWithoutJavascript`
  * `testPreviewPreservesVariationAndDestinationAndRendersVisualBubble`
  * `testBulkActionSupportsVariationsRejectsInvalidPairsAndRequiresConfirmationForDestructive`
  * `testTemplatePreviewAjaxIsGuardedAndUsesExactRenderer`
  * `testButtonRejectedFallsBackToSingleTextLinkOnSendAndEdit`
  * `testEndToEndPublishRetriesWithoutButtonAfterDefinitiveButtonRejection`
  * `testSaleTemplateShowsOldPriceAndDiscountOnlyWhenSaleIsValid`
  * `testSingleProductDestructiveActionRequiresServerSideConfirmation`
  * `testAllLegacyNavigationSlugsRemainAndPagesRenderNewStructure`
  * `testQueueAndHistoryUsePersianLabelsAndUnknownGuidance`
* Updated `LinkMediaTest`/`PublishingTest` single-purchase-path assertions (button path has no body anchor; explicit `{link}`/raw-URL caption has one anchor and no button) and variation attribute rendering.
* Browser checks cover: all pages render with `.wctbp-wrap` in RTL; main nav is exactly خانه/محصولات/کانال‌ها/تنظیمات; dashboard has 4 cards and next steps; AJAX search finds variation by SKU and deep-links with `var_id`; preview redirect preserves product/variation/destination; bubble uses button path with no duplicate text anchor; GET search by variation ID and simple SKU; type filter; variable-product variation selection + bulk live count + destructive confirmation hint; template chips insert at caret and live AJAX preview renders unsaved body; channel list/edit form never redisplays token; Persian queue status labels; history Persian labels; settings/migration pages; mobile 390×844 overflow and RTL checks.

### Coverage from 1.1.0 / 1.0.1 (preserved and re-run)

* `MessageTest` (5 unit tests): Telegram HTML anchor and Bale Markdown anchor with short label and no visible raw URL; provider-specific escaping and no markup injection; raw product URL replacement; visible length ignores href/markup; public URL detection rejects localhost/loopback/private/reserved hosts and warns while accepting public hosts.
* `MediaTest` (+5 unit tests): local file validation for multipart upload; `_wp_attached_file` fallback path; corrupt local photo rejection without URL bypass and text fallback; missing local file requires a public URL; enforced MIME mismatch, 10 MB size, 10000 dimension sum and 20:1 aspect ratio.
* `ProviderTest` (+2 unit tests): visible-length validation rejects over-limit HTML even when markup is short (and blank visible text); invalid local photo file rejected before any network call.
* `LinkMediaTest` (8 integration tests): Telegram/Bale short links + escaping + custom caption link handling; Telegram `parse_mode=HTML` vs Bale no `parse_mode` for send/edit/photo/video and button labels; full real-product publish with multipart PNG bytes, caption details, edit/resync, persisted state and snapshot; invalid/oversized local photo rejection + text fallback + warnings/events; visible caption limit vs raw HTML; localhost public-URL warning in preview/render/delivery; variable product variation inheriting parent image with own price and caption edit; product without valid permalink rejected.
* Upload/credential lifecycle: tampered token blocks activation, token-less save, stale test result, marks `needs_reconnect`, recovers after token re-entry; queued `token_unavailable` fails closed with no API call and marks reconnect.
* Concurrency: destination mutation lock contention for save/setActive/delete and worker delivery using an independent second `wpdb` connection; lock contention leaves job pending with zero attempts and no API call; recovery skips running job/stale task locked by a live worker; destination inactive/deleted race fails without API call.
* Resync failure branches: ambiguous send after delete, retryable send after delete + retry, definitive send failure after delete, ambiguous delete failure.
* Provider contracts: Telegram/Bale capability-gated payload parameters; Bale `getChatMember` request and graceful unsupported endpoint handling.
* Token redaction: transport timeout containing bot token is redacted from job, state and event logs.
* UTF-8 helper: character counting/truncation, emoji/mixed scripts, regex fallback parity and no byte-splitting.
* Migration concurrency: second connection holds `wctbp_migration_run`; `Migration::run()` refuses without changing state.

## Explicit limitations (not falsely claimed as tested)

* **Live Telegram/Bale API in v1.2.0: NOT TESTED.** No authorized private test destination or valid credentials were provided for this mission, and the existing channel `@motivateknowledge` was intentionally never sent to, edited or deleted. All HTTP behavior is verified with `HttpMock` intercepting only `api.telegram.org` and `tapi.bale.ai` requests and asserting classification, headers, multipart bytes, redaction and idempotency.
* **Public product link on the local test site: NOT VERIFIED externally.** The test site is configured with localhost (`http://127.0.0.1:8098`), so the plugin emits a non-blocking public-URL warning (visible in screenshots); a real public domain is required for external link verification.
* **Bale Markdown rendering:** implemented from Bale's official formatting docs (`[label](url)`, `*bold*`, `_italic_`) without a live Bale client check.
* **Bale documentation gaps:** official Bale docs describe dynamic/interactive rate limits without numeric msg/sec or msg/min (plugin defaults 1000 ms / 20 per minute are conservative local throttles, not provider limits); `sendPhoto` parameter table anomalously lists `from_chat_id` (not sent by this plugin); `sendMessage` omits `disable_web_page_preview` and `sendVideo` omits `supports_streaming` (capability-gated to Telegram only); `getChatMember` is documented and requested but live availability was not verified (graceful unsupported handling tested with mock).
* **Compatibility bounds:** executed only on the versions above. Minimum declared bounds (`WordPress 7.2`, `WooCommerce 11.3`, `PHP 8.1`) — WP 7.2 and WC 11.3.2 were exercised; PHP 8.1 itself was not installed in the local environment (only PHP 8.5.14). GitHub CI matrix (PHP 8.1/8.3) runs lint/unit/build and integration/stateful jobs; release workflow runs integration+stateful before publishing.
* **Browser E2E scope:** Chromium CDP headless tests exercise the admin UI, forms, AJAX search, live preview, RTL and mobile viewports. They do not click the final publish button against the real channel (forbidden without an authorized private destination) and are not a pixel-diff visual regression baseline. Before/after screenshots document the redesign.
* **Concurrency scope:** lease/idempotency and lock-contention behavior covered with a real second MySQL session holding `GET_LOCK`; no multi-process/load stress test was executed. Recovery live-worker skipping is simulated via held locks.
* **Multisite / Action Scheduler async:** automated suites run single-site and execute queue handlers synchronously; multisite uninstall loop and long-running Action Scheduler runners were not load-tested.
* **Migration source schema:** exercised against legacy fixtures matching documented `osh_*` shape, not a live OmniSeller Hub database.
* **Scheduling:** per-product/channel/time scheduling is intentionally not included in v1.2.0 (documented as a future proposal).

See `docs/PRODUCTION-READINESS-AUDIT.md` for the full finding-by-finding audit record.
