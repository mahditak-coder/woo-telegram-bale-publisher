=== WooCommerce Telegram & Bale Publisher ===
Contributors: mahditak-coder
Tags: woocommerce, telegram, bale, publisher, product sync
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.1
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish, edit and manage WooCommerce products in independent Telegram and Bale channels with a durable queue, safe retries, previews and full history.

== Description ==

WooCommerce Telegram & Bale Publisher is a standalone plugin for sending WooCommerce product updates to multiple Telegram and Bale destinations. WooCommerce remains the single source of truth for prices, products and stock.

Key features:

* Independent Telegram and Bale destinations per store, each with its own encrypted bot token, chat/channel ID and connection test.
* Safe publishing queue with idempotency keys, atomic leases, controlled retry only for rate-limit/temporary transient failures, and an explicit Unknown state for timeouts, ambiguous responses and unreadable responses — never automatically resent.
* Automatic edit of a previously published product message when price, stock or rendered content changes; unavailable products follow the configured label/delete/keep policy.
* Pause/resume, republish after removing the old message, permanent unpublish, and per-product/per-destination state tracking.
* Templates per provider with safe placeholders, per-product/per-destination caption personalization, product/variation media (photo/video) and length validation.
* History and report pages with failure details, event log, manual reconciliation for Unknown/needs-review states, and a manual retry action for definitive failures.
* Read-only, copy-based, chunked, idempotent migration wizard for legacy `osh_*` data. Legacy data is never modified and unfinished legacy jobs/tasks are never resumed automatically.
* Dedicated capability and nonce checks on every action, encrypted credentials at rest, and no secrets in HTML, logs, URLs or reports.

== Installation ==

1. Upload the plugin archive to `/wp-content/plugins/` and activate it, or install the ZIP from the WordPress Plugins screen.
2. Make sure WooCommerce is active and HPOS is enabled if your store uses HPOS.
3. Go to **انتشار تلگرام و بله → مقصدها** (Destinations), add a Telegram or Bale destination with its bot token and numeric chat/channel ID, then run the connection test.
4. Review or customize message templates in **قالب پیام‌ها** (Templates).
5. Search for a product in **محصولات** (Products), preview the message and publish it. Subsequent price, stock and content changes are synced automatically through the queue.

== Frequently Asked Questions ==

= Does the plugin work without a Telegram or Bale bot? =

The plugin activates and manages settings/previews without external calls. Real delivery requires a valid bot token and a destination chat/channel where the bot has permission to send messages. Automated tests use an explicitly labelled HTTP mock; live Telegram/Bale API tests were not executed in the development environment.

= What happens if the API call times out or the response cannot be read? =

The job is moved to an `unknown` state and is **not** retried automatically. An administrator can reconcile it manually from the Products/Queue screen after checking the destination channel, choosing either "تأیید منتشرشده" (confirm published) or "تأیید حذف/عدم انتشار" (confirm removed/not published).

= What happens if a product is paused or a template is changed? =

Pausing a product destination stops automatic syncs for it; manual republish remains available. Template changes apply to future renders; use republish (resync) to delete the known message and send a fresh one.

= How is legacy data handled? =

The legacy `osh_*` tables/options/post meta are read-only inputs for the migration wizard at **انتشار تلگرام و بله → تنظیمات**. Migration refuses to start while the legacy plugin is active. Legacy pending/running/unknown jobs, tasks and campaigns are imported as `needs_review` without a schedule and are never resumed automatically. Migration is chunked, resumable and idempotent.

= What does uninstall remove? =

By default (Uninstall setting = keep data) uninstalling removes only this plugin's capabilities/roles additions and keeps its data. If the administrator explicitly selects "delete data" before deleting the plugin, uninstall drops only this plugin's own tables, options, transients, post meta (`_wctbp_*`) and scheduled hooks (`wctbp_*`). Legacy `osh_*` tables/options/meta are never touched by this plugin's uninstaller.

== Screenshots ==

1. Dashboard overview with queue counts and recent events.
2. Destinations management with connection test and masked tokens.
3. Products page with message preview, per-destination state and publish/resync/unpublish actions.
4. Queue page with job states, manual retry and Unknown reconciliation.
5. Settings page with migration wizard and uninstall data policy.

== Changelog ==

= 1.0.1 =
* Destination locks for save/activate/deactivate/delete; worker job→destination locks with safe deferral and race re-checks.
* Recovery skips live-worker jobs/tasks; destination deletion preserves ambiguous running jobs as Unknown.
* AUTH_KEY/undecryptable-token reconnect policy, stale test-result protection, reconnect warnings, and token-safe test messages.
* Safer resync retry/ambiguous state handling; UTF-8-safe helper without required mbstring; Telegram/Bale capability-gated parameters; serialized migration batches; release gate runs integration/stateful tests.

= 1.0.0 =
* Initial independent release as `woo-telegram-bale-publisher`.
* Telegram and Bale providers, encrypted token storage, connection test.
* Durable queue with idempotency, leases, controlled temporary retries and Unknown state.
* Auto edit on price/stock/content changes, unavailable policies, pause/resume/resync/unpublish.
* Per-provider templates, personalization, media, history/report, reconciliation.
* Read-only chunked migration wizard for legacy data.
* Focused PHPCS ruleset, POT generation, deterministic release ZIP.

== Upgrade Notice ==

= 1.0.1 =
Hardening release: destination locking, recovery safety, reconnect policy and resync idempotency improvements. If AUTH_KEY changed, re-enter bot tokens and retest destination connections.

= 1.0.0 =
First independent release. See docs/MIGRATION.md for moving legacy data safely.
