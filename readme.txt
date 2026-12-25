=== WooCommerce Telegram & Bale Publisher ===
Contributors: mahditak-coder
Tags: woocommerce, telegram, bale, publisher, product sync
Requires at least: 7.2
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish, edit and manage WooCommerce products in independent Telegram and Bale channels with a durable queue, safe retries, visual previews, Persian RTL admin and full history.

== Description ==

WooCommerce Telegram & Bale Publisher is a standalone plugin for sending WooCommerce product updates to multiple Telegram and Bale destinations. WooCommerce remains the single source of truth for prices, products and stock.

Key features (v1.2.0):

* **Persian RTL admin (Jahan design):** 4-section main navigation (خانه، محصولات، کانال‌ها، تنظیمات) plus advanced tools (قالب‌ها، صف عملیات، تاریخچه، مهاجرت و عیب‌یابی). All legacy page slugs are preserved. Layout is mobile-friendly, accessible with keyboard/focus states, and every workflow works without JavaScript as a fallback.
* **Dashboard cards:** channel connection status, published count, pending operations, errors needing review, recent activity and next steps.
* **Products working center:** search by product name, SKU, numeric product/variation ID, variation name, variation SKU and variation attribute values; filter by category, status and type; see product image, price, stock and per-channel status; select simple products and variations for bulk operations; see the total operation count before execution; require explicit confirmation for destructive operations; preview a Telegram/Bale-style message bubble built by the exact server renderer.
* **Single primary purchase path:** when the provider supports inline buttons and the template/caption does not explicitly contain `{link}` or a product URL, only the «مشاهده محصول و ثبت سفارش» button is used (no duplicate text link). When a custom template/caption contains `{link}` or a product URL, exactly one short clickable text link is kept and no redundant button is added. If the provider definitively rejects the button, the plugin safely retries with the same content plus one short text link and no `reply_markup`.
* **Concise default templates** (`standard`, `sale`, `short`) using `{price_block}` and no `{link}`. The sale template shows old price/current price/discount only when a real discount exists. Untouched v1.1.0 system templates upgrade automatically once; edited system and custom templates are preserved.
* **Variation consistency:** preview, personalization and publishing preserve `variation_id` and use the variation's own title, price, SKU, attributes and image; variable parents cannot be published silently.
* **Inactive channels** are clearly labeled, blocked from publishing/resync (single and bulk), and warned in preview, while remaining distinct from `needs_reconnect`, `failed` and `unverified` states.
* **Stepwise channel setup:** choose messenger → channel name → channel ID → bot token → save → real connection test → result/status. Stored tokens are never shown again.
* **Templates page:** clickable variable chips, live preview using the exact publishing renderer, separated shared CTA text, and restore-defaults that preserves custom templates.
* **Persian queue & history:** در انتظار، در حال ارسال، موفق، ناموفق، نیازمند بررسی; humanized result codes with cause/remedy hints; unknown results show reconciliation guidance and require explicit acknowledgement before any resend; safe manual retry only for failed jobs.
* Short clickable product links instead of long raw URLs: Telegram messages use `parse_mode=HTML` (`<a href="...">مشاهده محصول</a>` plus the «مشاهده محصول و ثبت سفارش» inline button); Bale receives its documented Markdown link form (`[مشاهده محصول](url)`) without unsupported parameters.
* Real photo upload: product images from the Media Library are validated (JPG/PNG/WebP, max 10 MB, width+height ≤ 10000, aspect ratio ≤ 20:1) and uploaded as multipart/form-data bytes to the Bot API; invalid local files are rejected with a recorded warning instead of being bypassed by URL.
* Public-URL safety warning in preview/render/delivery when the site or product permalink is local-only (for example localhost or a private IP); publishing stays possible and the canonical URL keeps its UTM parameters.
* Independent Telegram and Bale destinations per store, each with its own encrypted bot token, chat/channel ID and connection test.
* Safe publishing queue with idempotency keys, atomic leases, controlled retry only for rate-limit/temporary transient failures, and an explicit Unknown state for timeouts, ambiguous responses and unreadable responses — never automatically resent.
* Automatic edit of a previously published product message when price, stock or rendered content changes; unavailable products follow the configured label/delete/keep policy.
* Pause/resume, republish after removing the old message, permanent unpublish, and per-product/per-destination state tracking.
* Read-only, copy-based, chunked, idempotent migration wizard for legacy `osh_*` data. Legacy data is never modified and unfinished legacy jobs/tasks are never resumed automatically.
* Dedicated capability and nonce checks on every action, encrypted credentials at rest, and no secrets in HTML, logs, URLs or reports.

== Installation ==

1. Upload the plugin archive to `/wp-content/plugins/` and activate it, or install the ZIP from the WordPress Plugins screen.
2. Make sure WooCommerce is active and HPOS is enabled if your store uses HPOS.
3. Go to **تلگرام و بله → کانال‌ها** (Channels), add a Telegram or Bale channel with its bot token and chat/channel ID, save, then run the connection test until it shows **متصل و تأییدشده**.
4. Review or customize message templates in **تلگرام و بله → قالب‌ها** (Templates). The live preview shows the exact rendered message for a selected product and channel.
5. Go to **تلگرام و بله → محصولات** (Products), search by name/SKU/ID or variation, select a channel, preview the message and publish. Subsequent price, stock and content changes are synced automatically through the queue.

== Frequently Asked Questions ==

= Does the plugin work without a Telegram or Bale bot? =

The plugin activates and manages settings/previews without external calls. Real delivery requires a valid bot token and a channel where the bot has permission to send messages. Automated tests use an explicitly labelled HTTP mock; live Telegram/Bale API delivery was not executed in the v1.2.0 verification environment because no authorized private test destination/credentials were provided.

= What happens if the API call times out or the response cannot be read? =

The job is moved to an `unknown` state and is **not** retried automatically. The Queue page shows the Persian label «نیازمند بررسی» and reconciliation guidance. An administrator must check the destination channel first, then either record the remote message ID from the Products page («تأیید منتشرشده»), confirm that no message exists («تأیید حذف/عدم انتشار»), or explicitly acknowledge and request a republish.

= Why is a channel's button not shown in the message? =

If the template or custom caption contains `{link}` or a product URL, the plugin keeps exactly that one short clickable text link and does not add a redundant button. The default templates omit `{link}` so button-capable providers (Telegram and Bale) use only the inline button. If the provider definitively rejects the button, the message is resent with a text link instead.

= What happens to my existing templates after upgrading to 1.2.0? =

Custom templates and edited system templates are preserved. Only untouched v1.1.0 built-in system templates (`standard`, `sale`, `short`) are upgraded once to the new single-purchase-path defaults. The database schema is unchanged.

= How is legacy data handled? =

The legacy `osh_*` tables/options/post meta are read-only inputs for the migration wizard at **تلگرام و بله → مهاجرت و عیب‌یابی**. Migration refuses to start while the legacy plugin is active. Legacy pending/running/unknown jobs, tasks and campaigns are imported as `needs_review` without a schedule and are never resumed automatically. Migration is chunked, resumable and idempotent.

= What does uninstall remove? =

By default (Uninstall setting = keep data) uninstalling removes only this plugin's capabilities/roles additions and keeps its data. If the administrator explicitly selects "delete data" in **تنظیمات پیشرفته** before deleting the plugin, uninstall drops only this plugin's own tables, options, transients, post meta (`_wctbp_*`) and scheduled hooks (`wctbp_*`). Legacy `osh_*` tables/options/meta are never touched by this plugin's uninstaller.

== Screenshots ==

1. Dashboard («خانه») with connection status, published count, pending operations, errors needing review, next steps and recent activity.
2. Channels («کانال‌ها») with stepwise setup, connection test and distinct active/inactive/needs-reconnect statuses.
3. Products («محصولات») with fast search, filters, per-channel status, variation selection, bulk operation bar and Telegram/Bale-style preview bubble.
4. Templates («قالب‌ها») with clickable variable chips and live preview.
5. Queue («صف عملیات») and History («تاریخچه») with Persian statuses, causes/remedies and reconciliation guidance.
6. Advanced settings and Migration/Troubleshooting pages.

== Changelog ==

= 1.2.0 =
* Complete Persian RTL admin redesign: 4-section main menu (خانه، محصولات، کانال‌ها، تنظیمات) + advanced tools (قالب‌ها، صف عملیات، تاریخچه، مهاجرت و عیب‌یابی); legacy slugs preserved.
* Dashboard cards, products working center with fast search (name/SKU/numeric ID/variation name/SKU/attribute), filters, images, per-channel status, variable-product bulk selection, live operation count and explicit destructive confirmation.
* Visual Telegram/Bale preview bubble using the exact publishing renderer, including photo, text, price, stock, SKU, CTA, single purchase path and warnings.
* Single primary purchase path across default/custom templates and captions; provider button-rejection fallback keeps a short text link without `reply_markup`.
* New concise default templates (`standard`, `sale`, `short`) based on `{price_block}` without `{link}`; automatic one-time upgrade of untouched v1.1.0 system templates with preservation of edited/custom templates; DB version `1.1.0` (schema unchanged).
* Consistent variation handling in preview, personalization and publishing; inactive channels labeled and blocked from publishing/resync; stepwise channels page; template variable chips and live preview; Persian queue/history labels and humanized guidance; settings split into advanced settings and migration/troubleshooting.
* New unit and integration regression/security tests, documentation, and POT regeneration.

= 1.1.0 =
* Telegram product links now use official HTML `<a href="...">` links with `parse_mode=HTML` and keep the «مشاهده محصول و ثبت سفارش» inline keyboard button; long raw URLs are never shown in the message body.
* Bale product links use Bale's documented Markdown link syntax `[مشاهده محصول](url)` and never receive `parse_mode`, `disable_web_page_preview` or `supports_streaming`.
* Template text and product values are escaped per provider; literal product URLs in titles, descriptions or custom captions are replaced by the short link, and custom captions without a link get one appended.
* Media Library photos are validated and uploaded as multipart bytes (`sendPhoto`) instead of relying on the provider fetching a URL; invalid/oversized/corrupt local files are rejected with a warning and fall back to text.
* Visible-length counting (after markup parsing) is used for 1024/4096 limits; preview shows the visible text plus the technical markup, and job snapshots/events store visible text, warnings and render warnings.
* Non-blocking public-URL warning in preview/render/delivery when the site or product link is localhost/private/reserved.
* New unit/integration coverage for link presentation, escaping, visible limits, multipart upload, invalid media handling, localhost warnings and variable products.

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

= 1.2.0 =
Major UX and publishing update. Existing channels, tokens, states, history and custom templates are preserved. Untouched v1.1.0 default templates are upgraded once to the new single-purchase-path defaults; take a backup before upgrading and review your previews. No database schema changes.

= 1.1.0 =
Link and media delivery update: Telegram/Bale product posts show a short clickable link instead of the raw URL, and photos are uploaded from the Media Library as real image bytes. Check your preview (including any localhost public-URL warning) before publishing.

= 1.0.1 =
Hardening release: destination locking, recovery safety, reconnect policy and resync idempotency improvements. If AUTH_KEY changed, re-enter bot tokens and retest destination connections.

= 1.0.0 =
First independent release. See docs/MIGRATION.md for moving legacy data safely.
