# User Guide — WooCommerce Telegram & Bale Publisher v1.2.0

## Overview

This plugin publishes WooCommerce products to independent Telegram and Bale channels. WooCommerce is the only source of product, price and stock data. Each channel has its own bot token, chat/channel ID, active state, templates and error history.

All admin actions require both a capability and a nonce. Credentials are encrypted at rest and are never printed to HTML, event logs, reports or URLs.

## Navigation

The plugin menu is **تلگرام و بله**. The in-page navigation has four main sections plus an «ابزارهای پیشرفته» (Advanced tools) menu:

| Main section | Slug (preserved) | Purpose |
|---|---|---|
| **خانه** (Dashboard) | `wctbp` | Connection status, published count, pending operations, errors needing review, next steps and recent activity. |
| **محصولات** (Products) | `wctbp-products` | Main working center: search, filters, product/variation selection, preview, publish, bulk operations, personalization and per-channel state. |
| **کانال‌ها** (Channels) | `wctbp-channels` | Add/edit channels, run connection tests, activate/deactivate, delete. |
| **تنظیمات** (Settings) | `wctbp-settings` | Advanced settings: environment/security status, uninstall data policy, backup/restore guidance. |

Advanced tools:

| Tool | Slug | Purpose |
|---|---|---|
| **قالب‌ها** (Templates) | `wctbp-templates` | Template list, editing, variable chips and live preview. |
| **صف عملیات** (Queue) | `wctbp-queue` | Pending/running/failed/unknown jobs, safe retry, cancel, recovery and bulk tasks. |
| **تاریخچه** (History) | `wctbp-history` | Filterable event log and per-channel state report. |
| **مهاجرت و عیب‌یابی** (Migration & troubleshooting) | `wctbp-migration` | Diagnostics, troubleshooting guide and one-time read-only migration from legacy `osh_*` data. |

Requires `wctbp_manage_channels` (Administrator by default) for channels, templates, settings and migration; `wctbp_publish_products` (Administrator and Shop Manager) for dashboard, products, queue and history.

## 1. Dashboard (خانه)

The dashboard shows four cards:

* **وضعیت اتصال کانال‌ها** — number of active channels out of total, with counts of verified, unverified, needs reconnect and inactive channels.
* **منتشرشده** — number of published product states across all channels.
* **عملیات در انتظار** — pending + running jobs.
* **نیازمند بررسی / خطا** — unknown/needs-review states and jobs plus failed jobs.

Below the cards, «گام‌های بعدی» lists the next actions relevant to the current state (add a channel, re-enter a token, test a channel, review the queue, publish products). «فعالیت‌های اخیر» shows the latest events with Persian labels. Internal IDs and technical codes are not shown in the main dashboard.

## 2. Channels (کانال‌ها)

### Stepwise setup

1. Choose the messenger (**تلگرام** or **بله**) in the provider cards.
2. Enter the channel name and channel ID (`chat_id`, e.g. `-1001234567890` or `@channel`).
3. Enter the bot token. The token is encrypted with libsodium using a key derived from WordPress salts (`AUTH_KEY`).
4. Save. The page redirects to the channel edit view and asks you to test the connection.
5. Click **تست اتصال واقعی**. The result is stored and shown immediately:
   * **متصل و تأییدشده** (verified) — `getMe`, `getChat` and (when supported) `getChatMember` passed.
   * **تست‌نشده** (unverified) — not tested yet.
   * **خطا در اتصال** (failed) — the API rejected the test; read the recorded message.
   * **نیازمند اتصال مجدد توکن** (needs reconnect) — the stored token cannot be decrypted (for example after `AUTH_KEY` changed); re-enter the bot token and save.
   * **غیرفعال — انتشار مسدود است** (inactive) — the channel is disabled; previews are allowed with a warning but publishing/resync is blocked.

The token field is always empty when editing; leaving it empty keeps the existing token. The stored token is never shown again.

### Advanced options (collapsed under «گزینه‌های پیشرفته (اختیاری)»)

* Out-of-stock behavior: label «ناموجود» / delete message (restorable when back in stock) / keep unchanged.
* Default channel template.
* «کانال فعال است (انتشار در این کانال مجاز باشد)» — unchecking disables publishing and cancels pending jobs.
* Auto-publish new products.

### Other channel actions

* **Concurrent edits:** save, activate/deactivate and delete take a channel lock; concurrent requests may show a temporary “busy” message.
* **Delete:** under its own «حذف کانال» box; requires typing the exact channel name. History is kept; local states are removed.
* **API limits table** lives in a collapsed «محدودیت‌ها و پشتیبانی API پیام‌رسان‌ها» panel.

## 3. Products (محصولات)

### Search and filters

Search accepts (in both the normal GET form and the AJAX dropdown):

* Product name (or description)
* Partial or exact SKU (product or variation)
* Numeric product ID or variation ID
* Variation name / excerpt
* Variation attribute values (e.g. `large`, `قرمز`)

Filters: category (product category), product status (published/draft/pending/private), product type (simple/variable/grouped/external). All filters work without JavaScript.

The product table shows: selection checkbox, image, product title + `#ID` + type + status + SKU, price, stock badge, per-channel status badges, and «مدیریت و پیش‌نمایش». Variable products expand into a variations list where individual variations can be selected with their own SKU, price and stock. Matched variations from a search are shown as direct links with `var_id` preserved.

### Product management panel

Opening a product (or a variation link) shows:

1. **پیش‌نمایش پیام** — choose the variant target (preselected when opened from a variation link), channel (including inactive channels, labeled «غیرفعال — فقط پیش‌نمایش»), optional template, then «نمایش پیش‌نمایش».
2. **انتشار / همگام‌سازی / توقف** — choose variations, active channels, optional template, then publish/sync, resync or unpublish/delete. Destructive operations require the explicit confirmation checkbox (the browser confirm dialog fills it automatically when JavaScript is enabled).
3. The preview result appears at the top as a Telegram/Bale-style message bubble built from the exact server renderer: channel header, product photo, message body, inline button or short text link, character count/limit, purchase path type and all warnings. The technical markup is available under a collapsible «متن فنی ارسال‌شده به API».
4. If the preview was ok and the channel is active, a one-click «انتشار / همگام‌سازی در این کانال» button uses the exact product/variation/channel selection captured in the preview.
5. **عملیات بیشتر** contains personalization (per-product/per-variation template, Telegram/Bale captions, video attachment/URL) and the per-channel state matrix with pause/resume, publish, resync, unpublish, reconciliation and clear-error actions. Destructive actions are hidden for inactive channels and marked with an explicit warning.

### Single primary purchase path

* If the provider supports inline buttons (Telegram and Bale) and the template/caption does not contain `{link}` or a literal product URL: only the «مشاهده محصول و ثبت سفارش» button is included; no duplicate text link appears in the body.
* If the template/caption explicitly contains `{link}` or a literal product URL: exactly one short clickable text link (`<a href="...">مشاهده محصول</a>` for Telegram, `[مشاهده محصول](...)` for Bale) is kept and no button is added.
* If the provider definitively rejects the button (`reply_markup`/inline keyboard error), delivery retries without `reply_markup` using a server-rendered text-link fallback.

### Bulk operations

The bulk bar above the product table lets you:

1. Choose one or more active channels (inactive channels are listed as unavailable).
2. Choose an optional template.
3. Choose the operation: publish/sync, resync (delete + fresh send) or unpublish/delete.
4. Select simple products and/or variations in the table.
5. See the live total operation count («تعداد کل عملیات: …») before executing.

Rules:

* More than 20 operations are automatically converted to a background bulk task (chunked, lock-safe).
* The hard limit is 5000 operations.
* Resync/unpublish require the explicit confirmation checkbox; the server also enforces this.
* Invalid product/variation pairs and inactive channels are never silently published; they are skipped and reported in the result message.
* Variable parents without an explicit variation are rejected — select at least one variation.

### Per-channel status and reconciliation

The state matrix shows each target × channel with status badges: بدون سابقه، در انتظار، منتشرشده، منتشرنشده/حذف‌شده، ناموفق، نیازمند بررسی (unknown/needs_review), plus «توقف خودکار» when paused.

For **نیازمند بررسی**:

1. Inspect the channel first.
2. If the message exists: enter its remote message ID and kind (متن/عکس/ویدیو), then click «تأیید منتشرشده».
3. If no message exists: click «تأیید حذف/عدم انتشار».
4. Never resend blindly; the plugin never auto-resends unknown outcomes.

## 4. Templates (قالب‌ها)

* Built-in system templates: **معرفی استاندارد محصول** (`standard`), **پیشنهاد تخفیف‌دار** (`sale`) and **پیام کوتاه** (`short`). System templates cannot be deleted but can be edited.
* New templates start with the concise standard body. The `standard` template includes title, short description, `{price_block}`, stock, categories, SKU, CTA and hashtags — no `{link}`.
* `{price_block}` prints the current price, and prints old price + discount percentage only when a valid discount exists (`sale` template uses it).
* Clicking any variable chip inserts it at the cursor of the template textarea. `{attribute:slug}` inserts a product/variation attribute value.
* **پیش‌نمایش زنده** (right panel) renders the current unsaved textarea body with the exact publishing renderer for the selected product/variation and channel. Without JavaScript, press «نمایش پیش‌نمایش» to render the saved template.
* Shared CTA text (`{cta}`) is saved separately from templates.
* Provider behavior note: both Telegram and Bale support inline buttons; when a template contains `{link}` the single text-link path is used instead of a button.
* **بازنشانی قالب‌های سیستمی (حفظ قالب‌های سفارشی)** restores only `standard`/`sale`/`short`; custom templates are never deleted or modified.
* Unknown tokens are rejected on save. The rendered text is sanitized and length-checked (1024 for media captions / 4096 for text).

## 5. Queue (صف عملیات)

Requires `wctbp_publish_products`.

* Persian statuses: **در انتظار** (`pending`), **در حال ارسال** (`running`), **موفق** (`success`), **ناموفق** (`failed`), **نیازمند بررسی** (`unknown`/`needs_review`), **لغوشده** (`canceled`).
* Filter by status, operation, channel; pagination is preserved.
* **در انتظار**: can be canceled.
* **ناموفق**: shows a humanized cause and hints; «تلاش مجدد» resets attempts and requeues a controlled retry.
* **نیازمند بررسی**: never auto-retried. The page shows guidance to inspect the channel before any action. A resend requires ticking the explicit acknowledgement; for unpublish jobs, reconcile from the product page.
* **بازیابی صف (آزادسازی قفل‌های منقضی)** recovers expired leases; live-worker jobs are skipped.
* Bulk tasks are listed in «عملیات‌های گروهی» with progress (`cursor / total`), failed count and last error.

## 6. History (تاریخچه)

Filterable event log (severity: اطلاع/هشدار/خطا; event type; channel; product ID; text search) with pagination. Each row shows the Persian event label, original event code, message, references and technical context JSON. A per-channel state report matrix appears at the top.

All logged errors/messages are redacted (`[REDACTED]`) before storage; bot tokens and ciphertext never appear.

## 7. Advanced settings (تنظیمات)

* Environment/security status: plugin version, DB schema version, WP/WC/PHP versions, Sodium availability, Action Scheduler availability, legacy OmniSeller Hub plugin state.
* Uninstall data policy. Default is **keep data**. Turning on delete mode requires an explicit checkbox and is clearly badged.
* Backup/restore and downgrade guidance.

## 8. Migration & Troubleshooting (مهاجرت و عیب‌یابی)

* Diagnostics table and a «مشکلات رایج و راه‌حل» guide covering reconnect, inactive channels, unknown queue jobs, missing auto-publish and button/link behavior.
* Migration wizard reads legacy `osh_*` tables/options/meta in chunks without modifying them:
  * Refuses to run while the legacy plugin is active in `active_plugins`.
  * Preflight reports legacy templates/channels/states/jobs and unfinished jobs/campaigns.
  * Steps: templates → channels → options → states → meta → jobs → tasks with a stored cursor.
  * Decryptable legacy tokens are re-encrypted; undecryptable tokens mark the channel `needs_reconnect` and inactive.
  * Legacy pending/running/unknown jobs, tasks and campaigns are imported as `needs_review`, unscheduled, and never resumed automatically.
  * Re-running is idempotent (unique `legacy_id`); concurrent batches are refused via advisory lock.

## 9. Upgrading from 1.1.0 to 1.2.0 (backup, restore, downgrade)

* **Backup first:** back up the database and `wp-content` (including the plugin folder).
* **Schema:** no table schema changes. `WCTBP_DB_VERSION` goes from `1.0.0` to `1.1.0` only to trigger a one-time template upgrade.
* **On first load after upgrade:** `Install::maybeUpgrade()` creates/ensures tables/defaults, then `Templates::upgradeDefaults()` upgrades **only untouched** v1.1.0 built-in system templates. Edited system templates and all custom templates remain exactly as they were. Channels, encrypted tokens, product states, jobs, tasks, events, options and product metadata are untouched.
* **Downgrade/restore:** deactivate the plugin, restore the database dump and plugin folder from your backup, then clear caches. Because no schema change occurred, restoring the old files/DB is safe and complete.
* Manual template check: open **قالب‌ها** and verify your templates; «بازنشانی قالب‌های سیستمی» can restore the new system defaults at any time without touching custom templates.

## Uninstall

* Keep mode (default): only plugin capabilities are removed; tables, options, post meta and history remain.
* Delete mode: removes only `wctbp_*` tables/options, `_wctbp_*` post meta and `wctbp` Action Scheduler group / `wctbp_*` cron hooks. Legacy `osh_*` data is never touched.
