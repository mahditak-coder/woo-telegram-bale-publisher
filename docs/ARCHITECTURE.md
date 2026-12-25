# Architecture — WooCommerce Telegram & Bale Publisher

## Independence

This plugin is standalone: namespace `WCTBP`, prefix `wctbp_`, text domain `woo-telegram-bale-publisher`, own DB schema/version option (`wctbp_db_version`), own capabilities, own Action Scheduler group (`wctbp`), own hooks. It shares no runtime code, tables, options or hooks with `woo-product-operations` or the legacy `osh_*` plugin.

## Runtime components

All classes live in `includes/` and are loaded by the PSR-4-like autoloader in the main plugin file (`WCTBP\*` → `includes/class-*.php`).

| Class | Responsibility |
|---|---|
| `Plugin` | Bootstrap, constants, HPOS compatibility declaration, table names, cron/Action Scheduler hook registration, provider metadata. |
| `Install` | Activation, schema creation (`dbDelta` in `createTables`), default templates/options, capabilities, recovery schedule, deactivation cleanup (`clearScheduledHooks`), guarded upgrades (`maybeUpgrade`). |
| `Uninstall` | Uninstall data policy (keep vs delete), removes only own tables/options/transients/meta/schedules/capabilities. |
| `Crypto` | libsodium secretbox encryption envelope (`wctbp-enc:v1:`), decryption, key derivation from WP salts, token redaction; truncation delegates to `Str`. |
| `Str` | UTF-8 character length/substring/truncate helper: uses `mbstring` when available, otherwise a code-point-safe regex fallback (no hard mbstring requirement). |
| `Provider` (abstract) + `Telegram_Provider` + `Bale_Provider` + `Providers` | HTTP client with strict host allowlist, endpoint mapping, capability-gated parameters (Telegram-only `parse_mode_html`, `disable_web_page_preview`, `supports_streaming`; both `markdown_links`), visible-length payload validation, multipart file upload for local photos, response classification (success/retryable/ambiguous/definitive), connection test with honest unsupported-membership handling. |
| `Message` | Provider-specific message formatting: short clickable link anchors (Telegram HTML `<a href>`; Bale Markdown `[label](url)`), HTML/Markdown escaping, replacement of literal product URLs with anchors, visible-text extraction/length, public-URL detection and warning text. |
| `Transport` | Bounded `wp_remote_*` transport for JSON/form requests and explicit `multipart/form-data` POST with file revalidation, response decoding and token redaction. |
| `Price` | WooCommerce price/regular/sale/currency formatting and stock/availability helpers. |
| `Media` | Resolves product/variation image or video attachment into a sendable media URL/caption mode; validates local Media Library photo files (JPG/PNG/WebP, MIME match, 1 byte–10 MB, width+height ≤ 10000, aspect ratio ≤ 20:1) for multipart upload, requiring a publicly reachable URL when no local file exists. |
| `Templates` | Template validation, placeholder parsing/rendering, sanitization, per-provider defaults, provider-specific link rendering, visible-length limits, public-URL warnings, personalization. |
| `Publisher` | Builds renders and fingerprints, enqueues publish/edit/unpublish/resync, decides edit vs skip based on fingerprint, passes `photo_file`/warnings/visible text into job snapshots and events. |
| `Hooks` | WooCommerce lifecycle hooks (`woocommerce_new_product`, `woocommerce_update_product`, `woocommerce_new_product_variation`, `woocommerce_update_product_variation`, `woocommerce_product_set_stock_status`, `woocommerce_variation_set_stock_status`, `wp_trash_post`, `before_delete_post`) that request queue sync/unpublish. |
| `Queue` | Durable job queue: idempotent enqueue, lease claim, execution dispatch, result classification, bounded retry/backoff, task runner (chunked bulk), lease recovery. |
| `States` | Per-destination × product/variation state table access and transitions. |
| `Events` | Append-only event log with redaction and context references. |
| `Destinations` | CRUD, lock-protected save/activation toggle/delete (advisory `wctbp_dest_<id>`), effective reconnect status (`connectionStatus`), token decryptability guards, stale test-result protection and safe deletion with confirmation/lock checks. |
| `Migration` | Read-only, chunked, cursor-based legacy `osh_*` import with preflight, ID maps, and advisory lock serializing migration batches. |
| `Admin` + `Admin_Destinations` + `Admin_Templates` + `Admin_Products` + `Admin_Queue` + `Admin_Settings` | Admin pages, POST guards, notices, preview/reconcile endpoints, AJAX product search. |

## Database schema (tables created by `Install::createTables` via `dbDelta`)

* `{$wpdb->prefix}wctbp_destinations` — provider, label, chat_id, credentials_enc (encrypted token), settings_json, is_active, auto_publish_new, verified_at, last_test_status/message/timestamps, created_by/at, updated_at, legacy_id. Unique keys: `(provider, chat_id)`, `legacy_id`.
* `{$wpdb->prefix}wctbp_templates` — provider, slug, name, body, is_system, is_active, created_by/at, updated_at, legacy_id. Unique keys: `(provider, slug)`, `legacy_id`.
* `{$wpdb->prefix}wctbp_product_state` — destination_id, product_id, variation_id, state, remote_message_id, remote_kind, remote_media_identity, last_fingerprint, last_error, last_synced_at, paused, restore_on_stock, created_at, updated_at, legacy_id. Unique key `(destination_id, product_id, variation_id)`.
* `{$wpdb->prefix}wctbp_jobs` — destination_id, product_id, variation_id, operation, status, idempotency_key, active_dedupe_key, attempts, max_attempts, next_attempt_at, lease_owner, lease_expires_at, result_code, external_id, last_error, snapshot_json, template_id, correlation_id, created_by/at, updated_at, legacy_id. Unique keys: `idempotency_key`, `active_dedupe_key`, `legacy_id`.
* `{$wpdb->prefix}wctbp_tasks` — type, status, payload_json, `cursor`, total, processed, failed, last_error, created_by/at, updated_at, legacy_id.
* `{$wpdb->prefix}wctbp_events` — destination_id, job_id, product_id, event, severity, message, context_json, created_at.

Schema version is stored in option `wctbp_db_version`; `Install::maybeUpgrade()` runs schema/default/capability setup only when the stored version differs (and never downgrades). `WCTBP_DB_VERSION` remains `1.0.0` in v1.1.0 because the schema is unchanged; plugin version metadata is `1.1.0`.

## Message rendering and media delivery

* **Telegram:** `Provider::send()` and `Provider::edit()` send `parse_mode=HTML`. `{link}` and any literal product URL (tracked or untracked permalink) render as `<a href="canonical-tracked-url">مشاهده محصول</a>`; text is escaped (`&`, `<`, `>`) so product data can never inject HTML. The inline keyboard button is «مشاهده محصول و ثبت سفارش» with the same canonical tracked URL (UTM `utm_source=wctbp_telegram`, `utm_medium=channel`).
* **Bale:** no `parse_mode` is sent. Links render as `[مشاهده محصول](canonical-tracked-url)` using Bale's documented Markdown link syntax; Markdown delimiters in text are escaped; parentheses in URLs are percent-encoded.
* **Visible length:** `Message::visibleText()` strips markup/URLs before counting, so 1024 (media caption) and 4096 (text) limits match what users see. Template rendering and `Provider` validation share this rule.
* **Photos:** when a Media Library attachment has a readable local file, `Media::photoAttachment()` validates it and `Publisher` passes `photo_file`; `Provider` revalidates and `Transport::multipart()` uploads the bytes as `photo` with `multipart/form-data`. When no local file exists, the attachment URL is used only if it is publicly reachable (`Message::isPublicUrl`); otherwise the photo is rejected with a warning and text mode is used. Corrupt/oversized/invalid local files are never bypassed via URL.
* **Public URL warning:** if the product link or site `home_url` is not publicly reachable (localhost, loopback/private/reserved IP, `.local`/`.internal`/`.test`/`.example` etc.), a non-blocking warning is added to the render result, shown in preview, stored in the job snapshot (`warnings`) and logged as a `render_warning` event on delivery. The canonical URL is preserved unchanged (no fake public domain).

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
* `Publisher::sync` skips automatic (non-manual) sync when state/product is paused or `needs_review`; manual sync is allowed via explicit action.
* Product hooks `woocommerce_update_product`, `woocommerce_update_product_variation`, `woocommerce_product_set_stock`, `woocommerce_variation_set_stock` (and related save/delete hooks) enqueue sync for active destinations without doing heavy work synchronously.

## Security model

* Every state-changing admin handler calls `Admin::guardPost($capability, $action)`, verifying capability and `check_admin_referer($action, '_wctbp_nonce')`. AJAX search verifies capability and `check_ajax_referer('wctbp_product_search', 'nonce')`.
* Output is escaped with `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`; dynamic HTML helper fragments passed through `wp_kses_post`. Inputs are sanitized with `sanitize_text_field`, `sanitize_key`, `absint`, `wp_unslash` etc. SQL uses `$wpdb->prepare`/`insert`/`update`/`delete` formats.
* Tokens are encrypted at rest and masked in UI; `Crypto::redact` strips token material from error strings before storage/display; logs/events never store raw tokens; export/report pages never include secrets.
* Provider HTTP client only contacts allowlisted API hosts (`api.telegram.org`, `tapi.bale.ai` via Provider map) with `wp_remote_post` timeouts and no redirect following.
* Destination tokens are decryptability-checked (`connectionStatus`, `tokenConfigured`); AUTH_KEY rotation/corrupt tokens block activation and token-less saves, mark `needs_reconnect` on queued failures, ignore stale connection-test results, and surface dashboard warnings.
* Migration reads legacy data only; no writes to `osh_*` tables/options/meta; refuses to run while legacy plugin is active; migration batches are serialized with a non-blocking advisory lock.
* Uninstall never drops legacy tables/options/meta; delete mode is opt-in.

## HPOS

`Plugin::declareHposCompatibility()` registers `custom_order_tables` compatibility via `FeaturesUtil::declare_compatibility` on `before_woocommerce_init`. The plugin stores no order data of its own; WooCommerce CRUD APIs (`wc_get_product`) are used for product access.
