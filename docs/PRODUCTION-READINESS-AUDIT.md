# Production Readiness Audit — WooCommerce Telegram & Bale Publisher v1.2.0

Date: 2026-12-25

Audited base: `v1.1.0` (`984969dd69744f3ba508e43b502963e537e7b41e` — merged PR #3)

Target release: `v1.2.0` — branch `feat/v1.2.0-commercial-ux`

Previous audit: `docs/PRODUCTION-READINESS-AUDIT.md` at v1.1.0 (7 findings at the time: 0 P0, 2 P1, 3 P2, 2 P3 — all fixed in 1.1.0).

## 1. Scope and method

Full commercial-readiness audit and upgrade of the repository: runtime PHP (`woo-telegram-bale-publisher.php`, `uninstall.php`, `includes/*.php`), admin JavaScript/CSS (`assets/`), SQL/schema (`Install`, migrations), PHPUnit unit/integration/stateful suites, test bootstrap/mocks, browser E2E script, Composer/PHPCS config, build/POT scripts, GitHub Actions workflows, readme/docs and release metadata.

Manual review was combined with executable checks on PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, Chromium 159.0.8154.107 headless, using disposable WordPress + database installations and a real local WordPress site (`http://127.0.0.1:8098`) with the v1.1.0 production data set upgraded in place to v1.2.0. Provider behavior was checked against the official Telegram Bot API documentation and the official Bale documentation (`https://docs.bale.ai/`) separately; Telegram behavior was never assumed for Bale.

The audit also covered the mission requirements: commercial Persian RTL UX/UI redesign, 4-section main navigation + advanced tools with legacy slugs preserved, products working center (search/filter/variation/preview/publish/bulk), single primary purchase path, variation consistency, inactive-channel blocking, stepwise channel setup, template chips/live preview/restore behavior, Persian queue/history labels, 1.1.0→1.2.0 data-preserving upgrade, comprehensive automated + real-browser tests, documentation and release assets.

### Severity scale

* **P0** — Critical: exploitable security issue, unrecoverable data loss, or remote compromise.
* **P1** — High: core correctness/data-integrity/security failure in publishing, media, links, credentials or recovery.
* **P2** — Medium: compatibility failure, provider-contract mismatch, markup/escaping failure, disclosure risk, release-process or core UX workflow gap.
* **P3** — Low: documentation drift, observability/UX clarity, low-frequency hardening.

## 2. Findings summary

| Severity | Found | Fixed | Accepted / residual |
|---|---:|---:|---:|
| P0 | 0 | 0 | 0 |
| P1 | 2 | 2 | 0 |
| P2 | 5 | 5 | 0 |
| P3 | 2 | 2 | 0 |
| **Total** | **9** | **9** | **0** |

All 9 findings are fixed in `v1.2.0` and covered by automated and/or real-browser verification. Live Telegram/Bale delivery remains **NOT TESTED** in this mission (no authorized private destination/credentials); the public channel was never messaged (see §8).

## 3. Findings and fixes

### F-01 — P1 — Duplicate purchase path: default templates forced `{link}` and captions appended a text link even when a button was sent

* **Where:** `includes/class-templates.php` — `defaults()`, `renderForProduct()`, `success()`; `includes/class-provider.php` — `send()`, `edit()`; `includes/class-publisher.php` — `deliverJob()`.
* **Behavior/risk:** v1.1.0 built-in templates ended with `🔗 {link}` while the inline keyboard button was also attached, producing **two** purchase paths (a body link plus a button). Custom captions without a link always appended `🔗 <a...>` even when the provider could show a button, and there was no safe fallback if a provider rejected `reply_markup`.
* **Scenario:** Publishing any product with the default template showed «مشاهده محصول» link in the body **and** the «مشاهده محصول و ثبت سفارش» button. Users could click two different CTAs; custom captions were even more cluttered.
* **Fix:** `Templates::renderForProduct()` now implements one explicit rule:
  * Provider supports `inline_url` (Telegram and Bale) and template/caption has no `{link}` and no literal product URL → `path=button`, `button_url` set, no anchor in the body.
  * Template/caption explicitly contains `{link}` or a literal product URL → `path=text`, exactly one short anchor, no redundant button.
  * Provider without button support (or forced text fallback) → `path=text`, one short anchor appended if absent.
  * New concise defaults (`standard`, `sale`, `short`) use `{price_block}` and `{cta}` and omit `{link}`.
  * If the provider definitively rejects a button (`reply_markup`/inline keyboard/button error), `Provider::send()` and `edit()` remove `reply_markup` and retry once with the server-rendered placeholder-free `fallback_text` (`Templates::renderForProduct(..., forceTextLink: true)`), preserving a single short text link. Ambiguous/retryable failures never trigger this retry.
* **Tests:** `TemplatesTest::testDefaultTemplatesUseSinglePurchasePathPlaceholders`; `LinkMediaTest` updated single-path assertions; `Release120Test::testButtonRejectedFallsBackToSingleTextLinkOnSendAndEdit`, `testEndToEndPublishRetriesWithoutButtonAfterDefinitiveButtonRejection`, `testPreviewPreservesVariationAndDestinationAndRendersVisualBubble`, `testTemplatePreviewAjaxIsGuardedAndUsesExactRenderer`; browser check that the button path has zero anchors in the message body.

### F-02 — P1 — Variation selection and content could be lost or inconsistent across preview, personalization and publishing

* **Where:** `includes/class-admin.php` — `handlePreview()` redirect; `includes/class-admin-products.php` — preview form, state matrix, bulk validation; `includes/class-templates.php` — `values()`.
* **Behavior/risk:** After previewing a variation, the redirect dropped `var_id`, the preview form did not preselect the requested variation, back links after actions lost the variation, and bulk/action paths did not explicitly reject a variable parent without an explicit variation. Variation attributes arriving as `attribute_<name>` could produce wrong labels, and raw attribute meta was not used as fallback.
* **Scenario:** Open variation #354, preview → page returns to parent without selecting #354; bulk operations could target a variable parent (`pid:0`) and fail later deep in the queue instead of being rejected clearly. Template rendering of variation attributes could be empty/inconsistent.
* **Fix:** Preview redirect now carries `product_id`, `var_id` and `destination_id`; the preview target select is preselected; preprocessing/back links preserve the variation; preview bubble has a one-click publish action for that exact product/variation/channel; bulk pairs are validated (`variable parent:0` rejected, variation must belong to the parent) and invalid entries are counted/reported; `Templates::values()` strips `attribute_` prefixes, falls back to raw variation meta, resolves taxonomy values by slug or ID, and exposes both `attribute:<name>` and `attribute:attribute_<name>` tokens; default templates no longer need `{attributes}` (titles already include variation info) while custom templates remain compatible.
* **Tests:** `LinkMediaTest::testVariableProductVariationInheritsParentImageAndPublishesOwnPrice`; `Release120Test::testPreviewPreservesVariationAndDestinationAndRendersVisualBubble`, `testSearchSupportsNameSkuNumericIdVariationSkuAndVariationAttribute`, `testBulkActionSupportsVariationsRejectsInvalidPairsAndRequiresConfirmationForDestructive`; browser variation selection + preview preservation checks.

### F-03 — P2 — Inactive channels were not clearly distinguished or consistently blocked in admin flows

* **Where:** `includes/class-admin-products.php` — preview/action/bulk/render; `includes/class-admin-destinations.php`; `includes/class-admin.php` — `destinationStatus()`; `includes/class-templates.php` — warnings.
* **Behavior/risk:** `Publisher::sync()` rejected inactive channels, but admin UI/UX did not make this obvious: bulk action silently dropped inactive destination checkboxes, the product state matrix offered sync/resync buttons for inactive channels, preview did not show a distinct inactive warning, and `inactive` was not clearly separated from `needs_reconnect` in the UI.
* **Scenario:** An administrator selects an inactive channel expecting a preview/publish; nothing is published and no clear reason is shown; or a channel whose token cannot be decrypted looks the same as a channel deliberately turned off.
* **Fix:** `Admin::destinationStatus()` returns distinct `inactive` status with label «غیرفعال — انتشار مسدود است» (tone muted) vs `needs_reconnect` (error), `failed`, `unverified`, `verified`. Preview in `Templates::renderForProduct()` adds an inactive warning and a needs-reconnect warning; preview allows inactive channels with an explicit warning and shows no publish button; `handleProductAction` and `handleBulkAction` refuse publish/resync to inactive channels with a clear Persian message; bulk UI lists inactive channels as unavailable; state matrix shows a block note and hides sync/resync for inactive channels while still allowing cleanup/unpublish of existing remote messages; dashboard shows an inactive-channel warning; channel list shows separate active/inactive and connection badges plus a stepwise status box.
* **Tests:** `Release120Test::testInactiveDestinationIsLabeledBlockedFromPublishingButPreviewWarns`, `testBulkActionSupportsVariationsRejectsInvalidPairsAndRequiresConfirmationForDestructive`; `AdminTest` page rendering/security tests; browser channels page check.

### F-04 — P2 — Product search missed SKU, numeric ID, variation SKU/name and attributes; guidance did not match behavior

* **Where:** `includes/class-admin-products.php` — `ajaxProductSearch()`, `renderProductBrowser()`, new `searchProducts()`.
* **Behavior/risk:** The GET search used only `WP_Query 's'` (product title/content), not SKU or numeric IDs, and AJAX only matched name + exact SKU. Variation matches did not deep-link with `var_id`. The UI said «نام یا شناسه محصول» while not truly supporting SKU/ID variations consistently.
* **Scenario:** Searching a variation SKU `JF-0002-1` or variation ID `354` returned nothing in the normal (no-JS) search; variation attribute `large` was not findable.
* **Fix:** New `Admin_Products::searchProducts()` searches in priority order: numeric product/variation ID, SKU exact/partial across products **and** variations, product name/description (`WP_Query`), variation title/excerpt, and variation attribute meta. Both GET (no-JS) search and AJAX use it. GET results show matched variation links with `var_id`; AJAX results include `variation_id`, `variation_title`, `type_label`, `status_label`, `stock_label`, image and deep-link URL. Added category/status/type filters to the browser and AJAX result compatibility. UI placeholder/description now exactly describes supported search fields.
* **Tests:** `Release120Test::testSearchSupportsNameSkuNumericIdVariationSkuAndVariationAttribute`, `testProductBrowserFiltersByTypeAndCategoryWithoutJavascript`; browser AJAX variation-SKU search, numeric GET search, simple SKU search and type filter checks.

### F-05 — P2 — Templates page lacked clickable variables, live preview, single-path defaults, upgrade safety and clear restoration behavior

* **Where:** `includes/class-templates.php`; `includes/class-admin-templates.php`; `includes/class-install.php`; `includes/class-admin-products.php` — `renderPreviewBox()`.
* **Behavior/risk:** Variable tokens were plain `<code>` text (not clickable), preview required manually typing product/variation IDs and only worked for saved templates after a full POST, new templates started empty, sale pricing relied on template text that could show empty/zero old price and discount, and default template upgrades had no preservation strategy.
* **Scenario:** A shop administrator could not easily compose a template, could not see unsaved edits, and a naive default upgrade could have overwritten custom templates.
* **Fix:**
  * Clickable variable chips insert tokens at the textarea caret.
  * New `wp_ajax_wctbp_template_preview` endpoint (nonce `wctbp_template_preview`, capability `wctbp_manage_channels`) renders the current unsaved textarea body through the exact renderer (`Templates::renderForProduct(..., templateBodyOverride)`), returning the escaped Telegram/Bale bubble HTML; debounced JS updates it live. Server-rendered initial preview and a no-JS saved-template preview form remain.
  * `{price_block}` is produced by `Templates::values()` using `Price::forProduct()`; old price/discount lines appear only when a real discount exists.
  * `Templates::upgradeDefaults()` upgrades only untouched v1.1.0 built-in templates; edited system and custom templates are preserved. Triggered once via `WCTBP_DB_VERSION` bump to `1.1.0` (no schema change). «بازنشانی قالب‌های سیستمی» restores only system templates and preserves custom templates.
  * Shared CTA/provider behavior is in its own panel separate from per-template editing.
  * Template list shows system/custom and active/inactive badges; edit form pre-fills the concise standard body for new templates.
* **Tests:** `Release120Test::testUpgradeDefaultsUpgradesOnlyUntouchedSystemTemplatesAndPreservesUserTemplates`, `testRestoreDefaultsPreservesCustomTemplates`, `testTemplatePreviewAjaxIsGuardedAndUsesExactRenderer`, `testSaleTemplateShowsOldPriceAndDiscountOnlyWhenSaleIsValid`; browser live preview, chip insertion and no-save check.

### F-06 — P2 — Queue/history exposed English status codes and jargon without plain-cause guidance for unknown outcomes

* **Where:** `includes/class-admin.php` — `jobStatusLabel`, `stateLabel`, new helpers; `includes/class-admin-queue.php` — `renderQueue()`, `renderHistory()`; `includes/class-publisher.php` / `includes/class-queue.php` event messages.
* **Behavior/risk:** Status filters used raw `pending/running/...`, operations were raw English (`publish`, `edit`), result codes were raw (`unknown_transport`, `destination_disabled`), and unknown jobs lacked an explicit “check channel before resending” explanation in the row.
* **Scenario:** A shop manager sees `unknown`/`unknown_transport` without knowing whether a message exists in the channel or what to do next.
* **Fix:** Full Persian status/operation/severity/event/result-code labels (در انتظار، در حال ارسال، موفق، ناموفق، نیازمند بررسی، لغوشده …), `Admin::errorHint()` plain cause/remedy per failure class, explicit unknown-state guidance block before the confirmation checkbox, Persian filter labels, safe retry only for failed jobs, pending-only cancel, recovery explanation, bulk task type Persian label, and Persian new event messages (sync operation label + result code label). History keeps the raw event code as small technical detail while showing the Persian label.
* **Tests:** `Release120Test::testQueueAndHistoryUsePersianLabelsAndUnknownGuidance`; `AdminTest::testQueueHandlersCancelRetryRecoverAndUnknownRequiresConfirmation`; browser queue/history label checks.

### F-07 — P2 — Products page was not a complete working center: no product image, per-channel status, filters, variation bulk selection, operation count, destructive confirmation or visual message preview

* **Where:** `includes/class-admin-products.php`; `includes/class-admin.php`; `includes/class-admin-destinations.php`; `includes/class-admin-settings.php`; `assets/admin.css`; `assets/admin.js`.
* **Behavior/risk:** v1.1.0 product list had a plain table (no image, no per-destination status, only simple products could be checked, variable products required opening the detail page), bulk operations had no total count or server-side destructive confirmation, the preview was a `<pre>` text block rather than a realistic message, and inactive channels could appear selectable.
* **Scenario:** Publishing many products/variations required many manual steps and gave little confidence about what would be sent or how many jobs would be created; accidental bulk resync/unpublish was only guarded by a browser confirm (bypassable without JS).
* **Fix:**
  * Product browser rebuilt with GET/AJAX search, category/status/type filters, product image, title/ID/type/status/SKU, price/stock, per-channel status badges (simple products and variation aggregates), and per-row «مدیریت و پیش‌نمایش».
  * Variable products expand into per-variation checkboxes (SKU, price, stock); simple products remain directly selectable.
  * Bulk bar shows active channels, template, operation, live total operation count (`selected pairs × channels`), warning when 0, >20 (background task conversion) or >5000 (limit), and requires explicit confirmation for resync/unpublish (server-enforced `confirm_destructive`).
  * Product panel flow product→variation→channel→preview→publish; preview captures selection once, redirect preserves it, bubble renders photo, title/description/price/stock/SKU/CTA/hashtags, single purchase path (button or text link), length/limit, purchase-path type, warnings; one-click publish from preview when channel active.
  * «عملیات بیشتر» section with explicit warning wraps personalization and per-channel state matrix (pause/resume/publish/resync/unpublish/reconcile/clear error), with server-side confirmation for single-product destructive actions.
* **Tests:** `Release120Test::testProductBrowserFiltersByTypeAndCategoryWithoutJavascript`, `testPreviewPreservesVariationAndDestinationAndRendersVisualBubble`, `testBulkActionSupportsVariationsRejectsInvalidPairsAndRequiresConfirmationForDestructive`, `testSingleProductDestructiveActionRequiresServerSideConfirmation`; browser products, bulk UI, variation selection, preview bubble and mobile checks.

### F-08 — P2 — Navigation, dashboard, channels, settings and mobile/RTL/accessibility/no-JS UX were not yet commercial quality

* **Where:** `includes/class-admin.php` — `PAGES`, `menu()`, `renderNav()`, `renderDashboard()`; `includes/class-admin-destinations.php`; `includes/class-admin-settings.php`; `assets/admin.css`; `assets/admin.js`.
* **Behavior/risk:** Menu was a flat list of 7 pages without the requested 4 main sections + advanced tools grouping; dashboard lacked next-step guidance; channels page was a long single screen without a stepwise flow and exposed low-use settings at the same level; settings and migration were mixed on one page; CSS was basic (no mobile table stacking, no accessibility focus states, no live loading/empty states); several JS-only behaviors lacked server/no-JS parity.
* **Scenario:** A Persian store administrator on mobile could not comfortably find the main sections, could not tell what to do next, had to scroll a long channel form, and had no clear status distinction or accessible focus feedback.
* **Fix:**
  * Menu: main 4 sections (خانه، محصولات، کانال‌ها، تنظیمات) plus advanced tools (قالب‌ها، صف عملیات، تاریخچه، مهاجرت و عیب‌یابی); legacy slugs all preserved, new `wctbp-migration` added. In-page nav renders the 4 main links and an «ابزارهای پیشرفته» `<details>` with advanced links and active states.
  * Dashboard: 4 action cards (channel connection status, published count, pending operations, errors needing review), dynamic next steps, recent activity with humanized labels, inactive/reconnect alerts.
  * Channels: stepwise stepper, provider choice cards, separate status box, token never redisplayed, active/inactive/connection badges distinct, advanced options collapsed, delete isolated with exact-name confirmation.
  * Settings split: «تنظیمات پیشرفته» (environment table, uninstall policy, backup/restore/downgrade guidance) and «مهاجرت و عیب‌یابی» (diagnostics, FAQ troubleshooting with concrete remedies, migration wizard).
  * CSS/UX: fully RTL Persian-friendly typography, restrained WP-native palette, designed empty/loading/error/success states, focus-visible outlines, reduced-motion support, responsive tables that stack into cards at ≤782px (no horizontal page overflow measured at 390×844), provider-colored Telegram/Bale message bubbles, clear CTA hierarchy.
  * JS progressive enhancement only: search, live count, live preview, chip insertion, confirmation integration; every form remains functional without JS (server-side validation/confirmation/limits).
* **Tests:** `Release120Test::testAllLegacyNavigationSlugsRemainAndPagesRenderNewStructure`; browser 121 checks including RTL direction on all 8 pages, mobile overflow checks, mobile table stacking, dashboard nav/cards, channels stepwise/edit, settings/migration pages; before/after screenshots.

### F-09 — P3 — Version metadata, POT, docs, DB-version trigger and release evidence were not updated for v1.2.0

* **Where:** `woo-telegram-bale-publisher.php`; `languages/woo-telegram-bale-publisher.pot`; `README.md`; `CHANGELOG.md`; `readme.txt`; `docs/*.md`; `tests/browser/*`; `bin/lint.sh`; `composer.json`.
* **Behavior/risk:** Without a version/DB-version bump the one-time template upgrade would not run; without POT regeneration new Persian strings would be missing; docs would describe 1.1.0 behavior; browser tests would not be linted.
* **Fix:** `Version: 1.2.0`, `WCTBP_VERSION=1.2.0`, `WCTBP_DB_VERSION=1.1.0` (schema unchanged; only one-time template upgrade); POT regenerated (790 strings, project version 1.2.0); all docs updated; browser harness added with `.mjs` syntax checking in `bin/lint.sh` and `composer test:browser`; new `Release120Test` and unit assertions.
* **Verification:** `php bin/build-pot.php --check`, `bash bin/lint.sh`, full PHPUnit suites, deterministic build and browser E2E (see §7).

## 4. Focus-area audit results (verified controls)

| Focus area | Verified behavior / test evidence |
|---|---|
| Single purchase path / CTA | Default templates have no `{link}`; button-capable providers use button only; explicit `{link}`/raw URL keeps one text link and no button; definitive button rejection retries without `reply_markup` using server-rendered text fallback. `TemplatesTest`, `LinkMediaTest`, `Release120Test` (fallback send/edit/end-to-end), browser preview check. |
| Canonical URL + UTM | Link targets keep `utm_source=wctbp_<provider>&utm_medium=channel`; `MessageTest`, `LinkMediaTest`; unchanged by 1.2.0. |
| Variables & template compatibility | `Templates::variables()` retains all legacy tokens; `{price_block}` added; `{attribute:slug}` supported; custom templates preserved; `upgradeDefaults()` only upgrades untouched system templates. `TemplatesTest`, `Release120Test` upgrade/restore preview tests. |
| Variation consistency | Preview redirect/selection preserve `variation_id`; variation title/price/SKU/attributes/image rendered; variable parent rejected for direct publish/bulk pair. `LinkMediaTest`, `Release120Test` preview/search/bulk tests, browser variation flow. |
| Inactive vs needs-reconnect vs failed vs unverified | Distinct labels/tones in `Admin::destinationStatus`, destination list, product state matrix, preview warnings; publish/resync blocked. `Release120Test`, browser channels page. |
| Product search (GET + AJAX) | Name, SKU (exact/partial), numeric product/variation ID, variation name/excerpt, variation SKU, variation attribute values. `Release120Test` search/filter tests, browser AJAX/GET checks. |
| Bulk operations | Simple + variation pairs, invalid pairs reported, variable parent rejected, inactive destinations refused/reported, live count, >20 chunked task, 5000 cap, server-side destructive confirmation, queue locks preserved. `Release120Test`, existing `QueueTest`, browser bulk UI check. |
| Preview fidelity & safety | Exact renderer output in Telegram/Bale bubble; photo, price block, stock, SKU, CTA, hashtags, button/text path, length, warnings; all fields escaped; XSS probes pass. `Release120Test` preview/bubble tests, browser preview. |
| Templates UX | Chips, live AJAX preview with guard/sanitization/length, no DB writes, shared CTA panel, default restoration preserving custom, sale discount validity. `Release120Test` template tests, browser live preview. |
| Queue/history | Persian statuses/filters/labels, humanized result codes/hints, unknown guidance before resend, safe retry only failed, pending cancel, recovery, Persian task labels. `Release120Test`, `AdminTest`, `QueueTest`, browser queue/history. |
| Upgrade & data preservation | `WCTBP_DB_VERSION 1.1.0`, no schema change, template upgrade only; integration test simulates v1.1.0 templates/custom/edited; Jungle upgrade preserved counts (1 dest, 3 templates, 7 states, 7 jobs, 0 tasks, 19 events), token configured/verified, active plugins unchanged. |
| Security | Capability + nonce on every POST handler and both AJAX endpoints; destructive confirmations server-side; inactive blocked server-side; escaping in new bubble/search/nav; token never redisplayed; no token/ciphertext across all 8 pages; preflight/admin pages redacted. `AdminTest`, `Release120Test`; browser token-field emptiness check. |
| RTL / mobile / accessibility | Direction `rtl` on all 8 pages, mobile 390×844 no horizontal overflow, tables stack into cards, focus-visible outlines, reduced-motion, native `<details>`/labels/aria-live. Browser checks + screenshots. |
| Migration / uninstall isolation | Unchanged and re-run: `MigrationTest` (3 stateful), `UninstallTest` (2 stateful). |

## 5. Changed files

Runtime:
* `woo-telegram-bale-publisher.php` — version `1.2.0`, `WCTBP_DB_VERSION` `1.1.0` (trigger one-time template upgrade; schema unchanged).
* `includes/class-templates.php` — new concise defaults without `{link}`, `legacyDefaults()`, `upgradeDefaults()`, `providerSupportsButton()`, single-purchase-path renderer with `path`/`has_button`/`has_text_link`/`button_*` result keys, `templateBodyOverride` for live preview, improved variation values (attributes/taxonomy/raw meta/title/SKU/image/price), inactive/needs-reconnect preview warnings.
* `includes/class-provider.php` — `buttonText()`, `fallback_text` handling in `send()`/`edit()` with definitive button-failure retry without `reply_markup`.
* `includes/class-publisher.php` — `destinationContext()` includes `is_active`/`connection_status`, fingerprint v2 includes button path, `render()` accepts template body override, `deliverJob()` computes placeholder-free fallback text and passes button/fallback; Persian sync_queued message.
* `includes/class-install.php` — `maybeUpgrade()` invokes `Templates::upgradeDefaults()`.
* `includes/class-queue.php` — humanized result label in job_success event message.
* `includes/class-admin.php` — navigation (`MAIN_PAGES`, `ADVANCED_PAGES`, expanded `PAGES` with `wctbp-migration`), nav rendering, dashboard redesign with cards/next steps/alerts, Persian label and humanization helpers (`jobStatusText`, `jobOperationLabel`, `resultCodeLabel`, `errorHint`, `eventLabel`, `severityLabel`, `destinationStatus`, `stateStatusLabel`), updated badges.
* `includes/class-admin-products.php` — `searchProducts()`, GET+AJAX search, filters, images, per-channel status, variation selection in bulk, preview capture/preservation, visual preview bubble (`previewBubbleHtml`), one-click publish from preview, «عملیات بیشتر» section, server-side destructive confirmations, inactive blocking, Persian product type/status labels.
* `includes/class-admin-destinations.php` — stepwise add/edit flow, stepper, status box, distinct active/connection states, advanced options, isolated delete, streamlined 4-column list.
* `includes/class-admin-templates.php` — clickable chips, live AJAX preview endpoint (`wp_ajax_wctbp_template_preview`), server-rendered initial preview, no-JS preview form, separated shared CTA settings, custom-preserving restore explanation.
* `includes/class-admin-queue.php` — Persian status/operation filters and labels, humanized result codes and hints, unknown-state guidance, Persian task labels, Persian history severity/event labels, guidance panel.
* `includes/class-admin-settings.php` — split «تنظیمات پیشرفته» (`render`) and «مهاجرت و عیب‌یابی» (`renderMigration`), environment diagnostics table, troubleshooting FAQ, backup/restore guidance.
* `assets/admin.css` — full RTL redesign, components, preview bubbles, responsive stacked tables, accessibility, reduced motion.
* `assets/admin.js` — progressive enhancement: bulk live count + validation + confirm field, keyboard-accessible AJAX search, template chip insertion, debounced live preview, preserved confirm/submit guards.
* `languages/woo-telegram-bale-publisher.pot` — regenerated (790 strings, project version 1.2.0).
* `readme.txt`, `README.md`, `CHANGELOG.md`, `docs/USER-GUIDE.md`, `docs/ARCHITECTURE.md`, `docs/SECURITY.md`, `docs/MIGRATION.md`, `docs/TESTING.md`, `docs/PRODUCTION-READINESS-AUDIT.md`.

Tooling/tests:
* `tests/phpunit/integration/Release120Test.php` (new, 14 tests).
* `tests/phpunit/unit/TemplatesTest.php` (+1 test).
* `tests/phpunit/integration/SmokeTest.php` and `tests/phpunit/stateful/UninstallTest.php` — use `WCTBP_DB_VERSION` instead of a hardcoded schema version.
* `tests/browser/lib.mjs`, `tests/browser/admin-e2e.mjs`, `tests/browser/capture-pages.mjs` (new; dependency-free Chromium CDP harness).
* `bin/lint.sh` — lint `.mjs` browser tests too.
* `composer.json` — `test:browser` script.

## 6. Provider documentation review — separate Telegram vs Bale

* **Telegram (official Bot API):** endpoints unchanged (`getMe`, `getChat`, `getChatMember`, `sendMessage`, `sendPhoto`, `sendVideo`, `editMessageText`, `editMessageCaption`, `deleteMessage`); HTML `parse_mode` with `<a href>` escaped; inline URL button via `reply_markup` supported; button text «مشاهده محصول و ثبت سفارش»; if `reply_markup` is rejected definitively, retry without it using the text-link fallback. Photo upload remains multipart bytes with 10 MB / 10000 / 20:1 / JPG-PNG-WebP limits.
* **Bale (docs.bale.ai):** base `https://tapi.bale.ai/bot<token>/<method>`; Markdown links `[متن](url)` with no `parse_mode`; `inline_url` inline keyboard is declared supported and used for the primary button; `disable_web_page_preview`/`supports_streaming` remain Telegram-only; `getChatMember` is requested with graceful unsupported handling; conservative local rate throttles 1000 ms / 20 per minute (not claimed as published Bale limits). Live Bale delivery remains **NOT TESTED**.

## 7. Executed verification (2026-12-25)

Environment: PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, sodium enabled, Chromium 159.0.8154.107 headless; Composer dependencies from a shared development vendor directory (not committed).

| Check | Result | Details |
|---|---|---|
| PHP syntax (`php -l`) + focused PHPCS | PASS | 29 PHP files; 0 errors, 0 warnings |
| JS syntax (`node --check`) | PASS | `assets/admin.js`, `tests/browser/*.mjs` |
| Unit (`phpunit.xml.dist`) | OK | 59 tests, 392 assertions |
| Integration (`phpunit-integration.xml.dist`) | OK | 69 tests, 1575 assertions |
| Stateful (`phpunit-stateful.xml.dist`) | OK | 5 tests, 359 assertions |
| POT freshness (`bin/build-pot.php --check`) | PASS | 790 strings, project version 1.2.0 |
| Deterministic runtime ZIP (`bin/build-plugin.sh`) | PASS | 34 runtime files, ZIP integrity + SHA-256 verified |
| Browser E2E (`tests/browser/admin-e2e.mjs`, Chromium CDP) | PASS | 121/121 checks; 18 screenshots; 0 JS console errors; 0 uncaught exceptions; 0 same-origin 4xx/5xx |
| Before/after screenshots (`capture-pages.mjs`) | PASS | 4 pages v1.1.0 before + 18 v1.2.0 after |
| Jungle upgrade v1.1.0→v1.2.0 | PASS | counts preserved (dest 1, templates 3, states 7, jobs 7, tasks 0, events 19); token configured/verified; active plugins unchanged; system templates upgraded once to new defaults |
| Live Telegram/Bale delivery | NOT TESTED | no authorized private destination/credentials; `@motivateknowledge` deliberately untouched |
| Public product link external click-through | NOT VERIFIED | site URL is `http://127.0.0.1:8098` |

## 8. Explicitly untested / limitations

1. **Live Telegram delivery in v1.2.0: NOT TESTED.** No authorized private destination or credentials were provided for this mission; the only channel (`@motivateknowledge`, id 1) is the production channel and was never sent to, edited or deleted. Behavior verified through `HttpMock` integration tests and UI preview.
2. **Live Bale delivery: NOT TESTED.** Same reason; no Bale token/private destination existed. Bale behavior verified against official docs + mocked HTTP tests.
3. **Public product link on the local Jungle site: NOT VERIFIED externally.** `WP_HOME`/`WP_SITEURL` = `http://127.0.0.1:8098`; the plugin correctly emits a non-blocking public-URL warning (visible in screenshots). No domain was faked and the URL was not changed.
4. **Browser publish click against live API: not executed by design** (would message `@motivateknowledge`). Browser tests cover the full admin workflow up to preview/bulk selection/template live preview; publish execution is covered by integration tests with HTTP mocks.
5. **Compatibility matrix:** locally executed on PHP 8.5.14, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2. GitHub CI covers PHP 8.1/8.3; minimum bounds (WP 7.2, WC 11.3, PHP 8.1) are not exhausted across older versions.
6. **Concurrency scope:** lock contention/live-worker recovery tested with a real second `wpdb` connection holding MySQL `GET_LOCK`; not multi-process load stress-tested.
7. **Multisite / Action Scheduler async:** single-site automated suites; queue handlers run synchronously in tests.
8. **Migration source schema:** legacy fixtures matching documented `osh_*` shape, not a live OmniSeller Hub database.
9. **Visual regression:** before/after screenshots are evidence but no pixel-diff baseline exists.
10. **Scheduling:** per-product/channel/time scheduling is not included in v1.2.0 (future proposal; not faked).

## 9. Security, performance and compatibility notes

* **Security:** all existing guards preserved; new AJAX template preview is nonce+capability guarded, sanitizes body, only previews (no DB writes); preview bubble escapes every field; new destructive confirmations are server-side; inactive channel blocking is server-side; tokens are never redisplayed; message/log redaction unchanged; no heavy third-party JS/CSS libraries added.
* **Performance:** search uses indexed WordPress queries plus bounded `LIKE` queries (limit 40–60) and renders 20 products per page; per-channel status uses one batched `IN` query per page; template preview is one bounded render per debounced request; no schema changes or new tables.
* **Compatibility:** PHP 8.1+ (CI 8.1/8.3, local 8.5.14), WordPress 7.2, WooCommerce 11.3.2 (HPOS compatibility declared), MariaDB 13.1 / MySQL 8.0 CI; uses native WordPress admin controls, no build step or external frontend dependency.
* **Data integrity:** schema unchanged; `wctbp_db_version` bumped to `1.1.0` only to run one-time `Templates::upgradeDefaults()`; upgrade/rollback documented in User Guide §9 (file+DB restore). Jungle upgrade preserved all existing data counts and destination integrity.

## 10. Readiness verdict

**READY WITH LIMITATIONS.**

All audited findings (0 P0, 2 P1, 5 P2, 2 P3 = 9) are fixed and verified by passing unit (59/392), integration (69/1575), stateful (5/359) and Chromium browser E2E (121 checks) suites, lint/PHPCS, POT check, deterministic ZIP build, and an in-place v1.1.0→v1.2.0 upgrade on the Jungle site with all data preserved. Limitations preventing an unconditional **READY** are environmental/verification-only: live Telegram/Bale delivery is **NOT TESTED** (no authorized private destination/credentials; public channel intentionally untouched), the local test site's product link cannot be externally verified on `127.0.0.1`, browser tests do not click publish against a real channel, and the historical WP/PHP compatibility matrix is only covered by CI rather than every local version.
