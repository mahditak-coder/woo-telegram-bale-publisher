# Architecture — WooCommerce Telegram & Bale Publisher v1.2.0

## Independence

This plugin is standalone: namespace `WCTBP`, prefix `wctbp_`, text domain `woo-telegram-bale-publisher`, own DB schema/version option (`wctbp_db_version`), own capabilities, own Action Scheduler group (`wctbp`), own hooks. It shares no runtime code, tables, options or hooks with `woo-product-operations` or the legacy `osh_*` plugin.

## Runtime components

All classes live in `includes/` and are loaded by the PSR-4-like autoloader in the main plugin file (`WCTBP\*` → `includes/class-*.php`).

| Class | Responsibility |
|---|---|
| `Plugin` | Bootstrap, constants, HPOS compatibility declaration, table names, cron/Action Scheduler hook registration, provider metadata. |
| `Install` | Activation, schema creation (`dbDelta` in `createTables`), default templates/options, capabilities, recovery schedule, deactivation cleanup (`clearScheduledHooks`), guarded upgrades (`maybeUpgrade`, which runs `Templates::upgradeDefaults()` once when the DB version advances). |
| `Uninstall` | Uninstall data policy (keep vs delete), removes only own tables/options/transients/meta/schedules/capabilities. |
| `Crypto` | libsodium secretbox encryption envelope (`wctbp-enc:v1:`), decryption, key derivation from WP salts, token redaction; truncation delegates to `Str`. |
| `Str` | UTF-8 character length/substring/truncate helper: uses `mbstring` when available, otherwise a code-point-safe regex fallback (no hard mbstring requirement). |
| `Provider` (abstract) + `Telegram_Provider` + `Bale_Provider` + `Providers` | HTTP client with strict host allowlist, endpoint mapping, capability-gated parameters (Telegram-only `parse_mode_html`, `disable_web_page_preview`, `supports_streaming`; both `markdown_links`, `inline_url`), visible-length payload validation, multipart file upload for local photos, response classification (success/retryable/ambiguous/definitive), connection test with honest unsupported-membership handling, `buttonText()`, and single-path button fallback via `fallback_text` on definitive button rejection in `send()` and `edit()`. |
| `Message` | Provider-specific message formatting: short clickable link anchors (Telegram HTML `<a href>`; Bale Markdown `[label](url)`), HTML/Markdown escaping, replacement of literal product URLs with anchors, visible-text extraction/length, public-URL detection and warning text. |
| `Transport` | Bounded `wp_remote_*` transport for JSON/form requests and explicit `multipart/form-data` POST with file revalidation, response decoding and token redaction. |
| `Price` | WooCommerce price/regular/sale/currency formatting and stock/availability helpers; discount is computed only when `0 < price < regular`. |
| `Media` | Resolves product/variation image or video attachment into a sendable media URL/caption mode; validates local Media Library photo files (JPG/PNG/WebP, MIME match, 1 byte–10 MB, width+height ≤ 10000, aspect ratio ≤ 20:1) for multipart upload, requiring a publicly reachable URL when no local file exists. |
| `Templates` | Template validation, placeholder parsing/rendering (`grid` of allowed tokens), sanitization, per-provider defaults (`standard`, `sale`, `short`) and `legacyDefaults()`/`upgradeDefaults()`, `providerSupportsButton()`, `resolveTemplate()`, `values()` (variation title/price/SKU/attributes/image), single-purchase-path renderer (`renderForProduct`, optional unsaved `templateBodyOverride` for live previews), visible-length limits, public-URL/inactive/needs-reconnect warnings, personalization. |
| `Publisher` | Builds renders and fingerprints (v2 includes button path), enqueues publish/edit/unpublish/resync, decides edit vs skip based on fingerprint, computes placeholder-free forced-text fallback for button rejection, passes `photo_file`/warnings/visible text into job snapshots and events, blocks publishing/resync to inactive channels. |
| `Hooks` | WooCommerce lifecycle hooks (`woocommerce_new_product`, `woocommerce_update_product`, `woocommerce_new_product_variation`, `woocommerce_update_product_variation`, `woocommerce_product_set_stock_status`, `woocommerce_variation_set_stock_status`, `wp_trash_post`, `before_delete_post`) that request queue sync/unpublish. |
| `Queue` | Durable job queue: idempotent enqueue, lease claim, execution dispatch, result classification, bounded retry/backoff, task runner (chunked bulk), lease recovery. |
| `States` | Per-destination × product/variation state table access and transitions. |
| `Events` | Append-only event log with redaction and context references. |
| `Destinations` | CRUD, lock-protected save/activation toggle/delete (advisory `wctbp_dest_<id>`), effective reconnect status (`connectionStatus`), token decryptability guards, stale test-result protection and safe deletion with confirmation/lock checks. |
| `Migration` | Read-only, chunked, cursor-based legacy `osh_*` import with preflight, ID maps, and advisory lock serializing migration batches. |
| `Admin` | Admin bootstrap, capability/nonce guards, notices, navigation (`MAIN_PAGES`, `ADVANCED_PAGES`, `PAGES` preserving legacy slugs + `wctbp-migration`), badges, Persian label/humanization helpers (`stateLabel`, `jobStatusLabel`, `jobStatusText`, `jobOperationLabel`, `resultCodeLabel`, `errorHint`, `eventLabel`, `severityLabel`, `destinationStatus`), dashboard rendering. |
| `Admin_Destinations` | Stepwise channel add/edit form, advanced options, connection status box, channel list with distinct statuses, connection test/save/activate/delete handlers. |
| `Admin_Templates` | Template CRUD, variable chips, live preview AJAX (`wp_ajax_wctbp_template_preview`, nonce `wctbp_template_preview`, capability `wctbp_manage_channels`), shared CTA settings, restore system defaults preserving custom templates. |
| `Admin_Products` | Products workspace: `searchProducts()` (name, SKU, numeric product/variation ID, variation name/excerpt, attribute values), GET+AJAX search, filters, per-channel status, simple+variation bulk selection, preview capture/preserving variation+destination, visual Telegram/Bale preview bubble (`previewBubbleHtml`), state matrix, personalization, bulk/action handlers with server-side confirmations. |
| `Admin_Queue` | Persian queue/history pages, controlled retries, unknown review guidance, recovery sweep, event log and per-channel status reports. |
| `Admin_Settings` | Advanced settings (`render`), migration/diagnostics/troubleshooting (`renderMigration`), uninstall policy and migration handlers. |

## Database schema (tables created by `Install::createTables` via `dbDelta`)

* `{$wpdb->prefix}wctbp_destinations` — provider, label, chat_id, credentials_enc (encrypted token), settings_json, is_active, auto_publish_new, verified_at, last_test_status/message/timestamps, created_by/at, updated_at, legacy_id. Unique keys: `(provider, chat_id)`, `legacy_id`.
* `{$wpdb->prefix}wctbp_templates` — provider, slug, name, body, is_system, is_active, created_by/at, updated_at, legacy_id. Unique keys: `(provider, slug)`, `legacy_id`.
* `{$wpdb->prefix}wctbp_product_state` — destination_id, product_id, variation_id, state, remote_message_id, remote_kind, remote_media_identity, last_fingerprint, last_error, last_synced_at, paused, restore_on_stock, created_at, updated_at, legacy_id. Unique key `(destination_id, product_id, variation_id)`.
* `{$wpdb->prefix}wctbp_jobs` — destination_id, product_id, variation_id, operation, status, idempotency_key, active_dedupe_key, attempts, max_attempts, next_attempt_at, lease_owner, lease_expires_at, result_code, external_id, last_error, snapshot_json, template_id, correlation_id, created_by/at, updated_at, legacy_id. Unique keys: `idempotency_key`, `active_dedupe_key`, `legacy_id`.
* `{$wpdb->prefix}wctbp_tasks` — type, status, payload_json, `cursor`, total, processed, failed, last_error, created_by/at, updated_at, legacy_id.
* `{$wpdb->prefix}wctbp_events` — destination_id, job_id, product_id, event, severity, message, context_json, created_at.

Schema version is stored in option `wctbp_db_version`; `Install::maybeUpgrade()` runs schema/default/capability setup only when the stored version differs (and never downgrades). In v1.2.0 `WCTBP_DB_VERSION` is `1.1.0` while the table schema is unchanged from `1.0.0`; the version bump exists solely to run `Templates::upgradeDefaults()` once for untouched v1.1.0 system templates. Edited system templates and custom templates are preserved; rollback is a plain file+DB restore.

## Admin UI architecture (v1.2.0)

* `Admin::menu()` registers the plugin menu and submenus in the order: خانه (`wctbp`), محصولات (`wctbp-products`), کانال‌ها (`wctbp-channels`), تنظیمات (`wctbp-settings`), قالب‌ها (`wctbp-templates`), صف عملیات (`wctbp-queue`), تاریخچه (`wctbp-history`), مهاجرت و عیب‌یابی (`wctbp-migration`).
* `Admin::renderNav()` renders the 4-section main nav plus an «ابزارهای پیشرفته» `<details>` with the advanced tools; every page header calls it.
* All pages use standard WordPress admin markup and native controls; JS (`assets/admin.js`) is progressive enhancement only:
  * AJAX product search (debounced, abortable, keyboard navigation, empty/loading/error states).
  * Bulk operation live total (`selected pairs × selected channels`), >20 task notice, >5000 limit warning, destructive-confirmation requirement.
  * Template variable chip insertion at caret and debounced live preview via `wctbp_template_preview`.
  * Confirm-dialog integration that marks `_wctbp_confirmed` for server-side destructive-action checks.
* No JavaScript: all forms, filters, previews (saved template), bulk selections and confirmations remain usable; the server enforces the same limits and confirmations.
* CSS (`assets/admin.css`) is fully RTL with Persian-friendly typography, responsive/stacked tables under 782px, accessible focus outlines, reduced-motion support, designed empty/loading/error/success states, and provider-colored Telegram/Bale preview bubbles.

## Message rendering and single purchase path

* **Primary path selection (`Templates::renderForProduct`):**
  * Provider supports `inline_url` (Telegram and Bale) and neither template nor caption explicitly contains `{link}` or a literal product URL → `path = button`, `button_url = tracked link`, body has no duplicate anchor.
  * Explicit `{link}` or literal URL → `path = text`, exactly one short anchor in the body, no button.
  * Provider without button support (or forced text-link fallback) → `path = text`, one short anchor appended if absent.
  * Captions (per-product/per-provider `_wctbp_caption_*`) are rendered with the same rule.
* **Button rejection fallback:** `Publisher::deliverJob()` renders a placeholder-free forced-text version (`Templates::renderForProduct(..., forceTextLink: true)`) and passes it as `fallback_text` with `button_url`. If `Provider::send()`/`edit()` receives a definitive non-retryable rejection mentioning `reply_markup`/inline keyboard/button/keyboard, it removes `reply_markup` and retries once with `fallback_text` (within the limit), returning `button_fallback = true`. Ambiguous/retryable failures never trigger this retry.
* **Telegram:** `parse_mode=HTML`; `{link}` and literal product URLs render as `<a href="canonical-tracked-url">مشاهده محصول</a>`; text escaped (`&`, `<`, `>`); inline button «مشاهده محصول و ثبت سفارش» uses the same tracked URL (UTM `utm_source=wctbp_telegram`, `utm_medium=channel`).
* **Bale:** no `parse_mode`; links render as `[مشاهده محصول](canonical-tracked-url)`; Markdown delimiters escaped; button text/URL identical in concept, sent as `reply_markup` (Bale supports `inline_url`).
* **Visible length:** `Message::visibleText()` strips markup/URLs before counting (1024 media caption / 4096 text).
* **Photos:** validated local Media Library files upload via multipart (`photo`); invalid local files are never bypassed via URL; URL-only fallback requires a publicly reachable URL.
* **Warnings:** local/private product URLs produce a non-blocking public-URL warning; inactive channels and `needs_reconnect` produce non-blocking preview warnings; inactive channels are hard-blocked at publish/resync.
* **Variations:** `Templates::values()` resolves variation attributes (including `attribute_` prefixes, taxonomy slugs/IDs, raw meta fallback), composes the variation title, uses the variation's own price/SKU/image, and never substitutes the parent for a required variation. `Publisher::loadProduct()` rejects variable parents; `Admin_Products::handleBulkAction()` rejects `parent:0` pairs for variable products.

## Queue behavior

* `Queue::enqueue()` inserts pending jobs with an `idempotency_key` derived from destination/product/variation/operation plus an `active_dedupe_key`; a second enqueue for the same active slot is coalesced unless `force` supersedes pending jobs.
* Scheduling uses Action Scheduler single actions in group `wctbp` when available, otherwise `wp_schedule_single_event` (`wctbp_process_job`, `wctbp_process_task`, `wctbp_recover`). Recovery is scheduled on activation and periodically via `wctbp_recover` to expire stale leases into `unknown`.
* Locking order: `processJob()` acquires a job advisory lock (`wctbp_job_<id>`) then the destination lock (`wctbp_dest_<id>`), claims the lease inside both locks and re-reads the destination; it never acquires job from destination context (no lock cycle). If the destination lock is busy, the job stays `pending` with no attempt consumed and is rescheduled shortly. Save/activate/deactivate/delete take only the destination lock. Worker flow fails closed if the destination was deleted (`destination_missing`) or deactivated (`destination_inactive`) after enqueue.
* `Queue::claim()` atomically sets status running, lease owner and expiry only if pending and lease-free.
* Results:
  * success → `success`, state updated (message id/kind/fingerprint, last sync).
  * retryable (429/temporary) → returns to `pending` with backoff (`60/300/900` seconds default, bounded by `max_attempts`), no duplicate message send because 429 responses carry no successful delivery; retry state patches (e.g. cleared remote identity after a completed delete) are persisted.
  * ambiguous (timeout, 5xx, unreadable/invalid response) → `unknown` (no retry), flagging manual reconciliation.
  * definitive failure → `failed`, last_error stored.
* Resync safety: type/media change deletes the known old message then sends. Delete success + ambiguous send → state `unknown` with remote fields cleared; delete success + retryable send → state `pending` with remote fields cleared, retry skips the second delete and sends once; ambiguous delete keeps the old remote id and never sends; definitive send failure marks `failed` with remote id cleared.
* Recovery (`recover()`) expires stale leases into `unknown` and resets stale tasks only when it can take the non-blocking live-worker job/task lock; jobs/tasks held by active workers are skipped.
* Destination deletion cancels only `pending` jobs; `running` jobs become `unknown` (`destination_deleted_ambiguous`) so ambiguous deliveries remain visible for review. State rows for the deleted destination are removed; event history is kept.
* `Publisher::sync` skips automatic (non-manual) sync when state/product is paused or `needs_review`; manual sync is allowed via explicit action. Inactive channels are rejected before enqueue.
* Product hooks `woocommerce_update_product`, `woocommerce_update_product_variation`, `woocommerce_product_set_stock`, `woocommerce_variation_set_stock` (and related save/delete hooks) enqueue sync for active destinations without doing heavy work synchronously.
* Scheduling per product/channel/time is intentionally **not** implemented in v1.2.0 (kept as a future proposal rather than shipping an untested scheduler).

## Security model

* Every state-changing admin handler calls `Admin::guardPost($capability, $action)`, verifying capability and `check_admin_referer($action, '_wctbp_nonce')`.
* AJAX endpoints: `wctbp_product_search` (nonce `wctbp_product_search`, capability `wctbp_publish_products`) and `wctbp_template_preview` (nonce `wctbp_template_preview`, capability `wctbp_manage_channels`).
* Output is escaped with `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`; dynamic HTML helper fragments passed through `wp_kses_post`. Inputs are sanitized with `sanitize_text_field`, `sanitize_key`, `absint`, `wp_unslash` etc. SQL uses `$wpdb->prepare`/`insert`/`update`/`delete` formats.
* Tokens are encrypted at rest and masked in UI; `Crypto::redact` strips token material from error strings before storage/display; logs/events never store raw tokens; export/report pages never include secrets. Tokens are never redisplayed in forms.
* Provider HTTP client only contacts allowlisted API hosts (`api.telegram.org`, `tapi.bale.ai` via Provider map) with `wp_remote_post` timeouts and no redirect following.
* Destination tokens are decryptability-checked (`connectionStatus`, `tokenConfigured`); AUTH_KEY rotation/corrupt tokens block activation and token-less saves, mark `needs_reconnect` on queued failures, ignore stale connection-test results, and surface dashboard warnings.
* Destructive actions (bulk resync/unpublish, single-product resync/unpublish) require explicit server-side confirmation in addition to browser confirms. Inactive channels are refused server-side for publishing/resync.
* Migration reads legacy data only; no writes to `osh_*` tables/options/meta; refuses to run while legacy plugin is active; migration batches are serialized with a non-blocking advisory lock.
* Uninstall never drops legacy tables/options/meta; delete mode is opt-in.

## HPOS

`Plugin::declareHposCompatibility()` registers `custom_order_tables` compatibility via `FeaturesUtil::declare_compatibility` on `before_woocommerce_init`. The plugin stores no order data of its own; WooCommerce CRUD APIs (`wc_get_product`) are used for product access.
