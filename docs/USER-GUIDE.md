# User Guide — WooCommerce Telegram & Bale Publisher

## Overview

This plugin publishes WooCommerce products to independent Telegram and Bale destinations. WooCommerce is the only source of product, price and stock data. Each destination has its own bot token, chat/channel ID, active state, templates and error history.

All admin actions require both a capability and a nonce. Credentials are encrypted at rest and are never printed to HTML, event logs, reports or URLs.

## 1. Destinations (`انتشار تلگرام و بله → مقصدها`)

Requires `wctbp_manage_channels` (Administrator by default).

* Add a destination: choose provider (Telegram/Bale), label, bot token, and numeric chat/channel ID.
* The token is stored encrypted with libsodium (`wctbp-enc:v1:` envelope). It is never displayed back; leave the field empty when editing to keep the existing token.
* **تست اتصال** checks `getMe`, the destination chat and (when supported) `getChatMember` using the saved token, then records the result and updates the connection status. Bale's documented `getChatMember` is requested; if the endpoint is unsupported, the message states honestly that membership could not be verified and first real delivery will confirm. Testing an unsaved form uses the submitted token without storing it in logs or responses. A slow test result is discarded if the token/chat changed while it was in flight.
* **AUTH_KEY change / reconnect:** if `AUTH_KEY` changes or the stored token cannot be decrypted, the destination shows `needs_reconnect`, is blocked from activation and metadata-only save, and dashboard shows a warning. Enter the bot token again, save and retest; queued jobs fail with `token_unavailable` and make no API call until reconnected.
* **Concurrent edits:** save, activate/deactivate and delete take a destination lock; concurrent requests may show a temporary “destination is busy” message and can be retried.
* Disabling a destination keeps its configuration and history, stops automatic syncs and cancels its pending jobs.
* Deleting a destination requires typing its exact label and is blocked while unfinished jobs for it exist. Pending jobs are canceled; any job that was already `running` becomes `unknown` (`destination_deleted_ambiguous`) so an ambiguous remote outcome stays visible for manual review rather than being silently hidden. Event history is kept.

## 2. Templates (`قالب پیام‌ها`)

Requires `wctbp_manage_channels`.

Provider-specific behavior: Telegram-only parameters (`disable_web_page_preview`, `supports_streaming`) are sent only to Telegram; Bale requests use documented shared fields. Bale rate limits are conservative plugin-side throttles (minimum 1000 ms interval, 20 per minute) rather than values published by Bale.

* System default templates exist per provider (text and media) and cannot be deleted. Editing a system template is allowed; **بازنشانی پیش‌فرض‌ها** recreates missing defaults.
* Supported placeholders include product title, price, sale price, stock status, link, brand, short description, attributes and provider-specific CTAs. Unknown placeholders are rejected with a clear error.
* **Link presentation:** `{link}` (and any literal product URL in the rendered text) becomes a short clickable link — Telegram sends `parse_mode=HTML` with `<a href="...">مشاهده محصول</a>`; Bale sends `[مشاهده محصول](url)` (Bale's documented Markdown) with no `parse_mode`. The canonical product URL with `utm_source=wctbp_<provider>&utm_medium=channel` is always kept in the link target and in the «مشاهده محصول و ثبت سفارش» inline button. Custom per-product captions without a link get `🔗 مشاهده محصول` appended automatically.
* Text is escaped per provider, and length limits are measured on the visible text (after markup/URL removal): 1024 characters for media captions and 4096 for text messages. If the full template is too long, the renderer progressively omits description/attributes/short description/hashtags before failing.
* Custom templates can be assigned per provider and priority. Template output is sanitized and stripped of unsupported formatting before sending.
* **Public-URL warning:** if the product link or site address is local-only (localhost, private IP, `.local`/`.internal`/`.test` and similar), preview and the render result show a non-blocking warning; the message can still be queued (useful for tests), but external users cannot open the link until a public domain is configured in WordPress/WooCommerce. The canonical URL is never replaced with a made-up domain.
* **Photo upload:** Media Library images (JPG/PNG/WebP) are validated (MIME matches content, 1 byte–10 MB, width+height ≤ 10000, aspect ratio ≤ 20:1) and uploaded as multipart bytes instead of asking Telegram/Bale to download a URL. If the local file is missing/corrupt/oversized/invalid, the photo is skipped with a warning (and a recorded `render_warning` event) and the post falls back to text. If there is no local file, the image URL is used only when it is publicly reachable.

## 3. Products (`محصولات`)

Requires `wctbp_publish_products` (Administrator and Shop Manager by default).

* Search products with the AJAX picker (nonce + capability checked server-side).
* Preview renders the exact message and media mode for a selected destination, template and optional caption override. It shows the visible text the recipient will see, the visible character count, any public-URL/media warnings, and a collapsible box with the technical markup sent to the API (`parse_mode=HTML` for Telegram, Markdown link for Bale).
* Publish now queues jobs for the selected destinations (and variations). Bulk operations create a chunked task that processes a bounded number of items per run.
* Per-destination state is shown for each product/variation: pending, published, unpublished, failed, unknown, needs_review or not synced.
* **توقف** pauses automatic sync for that product/destination; **ادامه** resumes it.
* **انتشار مجدد** removes the known old message (deleteMessage) and queues a fresh send. If deletion of the old message fails definitively, the new send is not issued blindly and the state surfaces the error.
* **توقف/حذف** permanently deletes the published message and marks the state unpublished. A later sync creates a new message. If a media/type-change resync deletes the old message and the following send is ambiguous, the state becomes `unknown` with the deleted remote id cleared and no automatic resend; if the send is rate-limited, the cleared remote id is persisted and a retry sends once without deleting again; if the delete itself is ambiguous, the old remote id is kept and no new send occurs.
* **نامشخص / نیازمند بازبینی**: use **تأیید منتشرشده** with the remote message ID (and kind `text|photo|video`) after verifying the message exists, or **تأیید حذف/عدم انتشار** if it does not. Confirmed removal makes the state eligible for the next sync.
* Failed jobs can be retried manually (`تلاش مجدد`) only after review; automatic retry is limited to rate-limit/temporary transient errors with bounded attempts and backoff.

## 4. Queue (`صف و رخدادها`)

Requires `wctbp_publish_products`.

* Job states: pending, running, success, failed, unknown, needs_review, canceled. Each job has an idempotency key; duplicate enqueue requests are coalesced.
* Running jobs use a lease. A crashed/expired lease is recovered as `unknown` (`lease_expired`) instead of being resent.
* Retryable outcomes: HTTP 429 and clearly temporary transient failures (bounded attempts). Timeouts, 5xx/ambiguous responses and unreadable responses become `unknown` and are never auto-retried.
* `cancel` is available for pending jobs; `retry` only for definitive failures (requires confirmation in UI); `recover` expires stale leases.
* Event log records actions, results, errors (with token redaction), `render_warning` events for public-URL/media warnings, and links to destination/job/product. Job snapshots keep the rendered `text`, `visible_text` and `warnings`.

## 5. History (`تاریخچه`)

Read-only table of recent events with filters, pagination and linked references. Useful for auditing what was sent, when, and why a job stopped.

## 6. Settings & Migration (`تنظیمات`)

Requires `wctbp_manage_channels`.

* Shows uninstall data policy. Default is **keep data**. Turning on delete mode is explicit and clearly badged.
* **Migration wizard** reads legacy `osh_*` tables/options/meta in chunks without modifying them:
  * Refuses to run while the legacy plugin is active in `active_plugins`.
  * Preflight reports legacy templates/channels/states/jobs and any unfinished legacy jobs/tasks/campaigns.
  * Steps: templates → channels → options → states → meta → jobs → tasks, with a stored cursor and composite cursor for post meta.
  * Legacy tokens that can be decrypted are re-encrypted in the new envelope; undecryptable tokens mark the destination `needs_reconnect` and inactive.
  * Legacy pending/running/unknown jobs, tasks and campaigns are imported as `needs_review`, unscheduled, and are never resumed automatically.
  * Running the migration again is idempotent; already-mapped rows are skipped or updated by legacy ID maps. Only one migration batch can run at a time (a concurrent attempt gets a “migration already running” message).

## Uninstall

* Keep mode (default): only plugin capabilities are removed; tables, options, post meta and history remain.
* Delete mode: removes only `wctbp_*` tables/options, `_wctbp_*` post meta and `wctbp` Action Scheduler group / `wctbp_*` cron hooks. Legacy `osh_*` data is never touched.
