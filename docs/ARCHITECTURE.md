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
| `Crypto` | libsodium secretbox encryption envelope (`wctbp-enc:v1:`), decryption, key derivation from WP salts, token redaction. |
| `Provider` (abstract) + `Telegram_Provider` + `Bale_Provider` + `Providers` | HTTP client with strict host allowlist, endpoint mapping, response classification (success/retryable/ambiguous/definitive), connection test. |
| `Price` | WooCommerce price/regular/sale/currency formatting and stock/availability helpers. |
| `Media` | Resolves product/variation image or video attachment into a sendable media URL/caption mode. |
| `Templates` | Template validation, placeholder parsing/rendering, sanitization, per-provider defaults, caption limits, personalization. |
| `Publisher` | Builds renders and fingerprints, enqueues publish/edit/unpublish/resync, decides edit vs skip based on fingerprint. |
| `Hooks` | WooCommerce lifecycle hooks (`woocommerce_new_product`, `woocommerce_update_product`, `woocommerce_new_product_variation`, `woocommerce_update_product_variation`, `woocommerce_product_set_stock_status`, `woocommerce_variation_set_stock_status`, `wp_trash_post`, `before_delete_post`) that request queue sync/unpublish. |
| `Queue` | Durable job queue: idempotent enqueue, lease claim, execution dispatch, result classification, bounded retry/backoff, task runner (chunked bulk), lease recovery. |
| `States` | Per-destination × product/variation state table access and transitions. |
| `Events` | Append-only event log with redaction and context references. |
| `Destinations` | CRUD, lock-protected activation toggle and safe deletion with confirmation/lock checks. |
| `Migration` | Read-only, chunked, cursor-based legacy `osh_*` import with preflight and ID maps. |
| `Admin` + `Admin_Destinations` + `Admin_Templates` + `Admin_Products` + `Admin_Queue` + `Admin_Settings` | Admin pages, POST guards, notices, preview/reconcile endpoints, AJAX product search. |

## Database schema (tables created by `Install::createTables` via `dbDelta`)

* `{$wpdb->prefix}wctbp_destinations` — provider, label, chat_id, credentials_enc (encrypted token), settings_json, is_active, auto_publish_new, verified_at, last_test_status/message/timestamps, created_by/at, updated_at, legacy_id. Unique keys: `(provider, chat_id)`, `legacy_id`.
* `{$wpdb->prefix}wctbp_templates` — provider, slug, name, body, is_system, is_active, created_by/at, updated_at, legacy_id. Unique keys: `(provider, slug)`, `legacy_id`.
* `{$wpdb->prefix}wctbp_product_state` — destination_id, product_id, variation_id, state, remote_message_id, remote_kind, remote_media_identity, last_fingerprint, last_error, last_synced_at, paused, restore_on_stock, created_at, updated_at, legacy_id. Unique key `(destination_id, product_id, variation_id)`.
* `{$wpdb->prefix}wctbp_jobs` — destination_id, product_id, variation_id, operation, status, idempotency_key, active_dedupe_key, attempts, max_attempts, next_attempt_at, lease_owner, lease_expires_at, result_code, external_id, last_error, snapshot_json, template_id, correlation_id, created_by/at, updated_at, legacy_id. Unique keys: `idempotency_key`, `active_dedupe_key`, `legacy_id`.
* `{$wpdb->prefix}wctbp_tasks` — type, status, payload_json, `cursor`, total, processed, failed, last_error, created_by/at, updated_at, legacy_id.
* `{$wpdb->prefix}wctbp_events` — destination_id, job_id, product_id, event, severity, message, context_json, created_at.

Schema version is stored in option `wctbp_db_version`; `Install::maybeUpgrade()` runs schema/default/capability setup only when the stored version differs (and never downgrades).

## Queue behavior

* `Queue::enqueue()` inserts pending jobs with an `idempotency_key` derived from destination/product/variation/operation plus an `active_dedupe_key`; a second enqueue for the same active slot is coalesced unless `force` supersedes pending jobs.
* Scheduling uses Action Scheduler single actions in group `wctbp` when available, otherwise `wp_schedule_single_event` (`wctbp_process_job`, `wctbp_process_task`, `wctbp_recover`). Recovery is scheduled on activation and periodically via `wctbp_recover` to expire stale leases into `unknown`.
* `Queue::claim()` atomically sets status running, lease owner and expiry only if pending and lease-free.
* Results:
  * success → `success`, state updated (message id/kind/fingerprint, last sync).
  * retryable (429/temporary) → returns to `pending` with backoff (`60/300/900` seconds default, bounded by `max_attempts`), no duplicate message send because 429 responses carry no successful delivery.
  * ambiguous (timeout, 5xx, unreadable/invalid response) → `unknown` (no retry), flagging manual reconciliation.
  * definitive failure → `failed`, last_error stored.
* `Publisher::sync` skips automatic (non-manual) sync when state/product is paused or `needs_review`; manual sync is allowed via explicit action.
* Product hooks `woocommerce_update_product`, `woocommerce_update_product_variation`, `woocommerce_product_set_stock`, `woocommerce_variation_set_stock` (and related save/delete hooks) enqueue sync for active destinations without doing heavy work synchronously.

## Security model

* Every state-changing admin handler calls `Admin::guardPost($capability, $action)`, verifying capability and `check_admin_referer($action, '_wctbp_nonce')`. AJAX search verifies capability and `check_ajax_referer('wctbp_product_search', 'nonce')`.
* Output is escaped with `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`; dynamic HTML helper fragments passed through `wp_kses_post`. Inputs are sanitized with `sanitize_text_field`, `sanitize_key`, `absint`, `wp_unslash` etc. SQL uses `$wpdb->prepare`/`insert`/`update`/`delete` formats.
* Tokens are encrypted at rest and masked in UI; `Crypto::redact` strips token material from error strings before storage/display; logs/events never store raw tokens; export/report pages never include secrets.
* Provider HTTP client only contacts allowlisted API hosts (`api.telegram.org`, `tapi.bale.ai` via Provider map) with `wp_remote_post` timeouts and no redirect following.
* Migration reads legacy data only; no writes to `osh_*` tables/options/meta; refuses to run while legacy plugin is active.
* Uninstall never drops legacy tables/options/meta; delete mode is opt-in.

## HPOS

`Plugin::declareHposCompatibility()` registers `custom_order_tables` compatibility via `FeaturesUtil::declare_compatibility` on `before_woocommerce_init`. The plugin stores no order data of its own; WooCommerce CRUD APIs (`wc_get_product`) are used for product access.
