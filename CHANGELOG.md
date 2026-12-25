# Changelog

## 1.0.1 — 2026-12-25

* Destination lifecycle hardening: per-destination locks for save/activate/deactivate/delete, atomic worker job→destination locking with post-lock re-read, pending jobs deferred without consuming attempts on contention, and deletion preserving ambiguous running jobs as `unknown` instead of canceling them.
* Recovery safety: lease expiry and stale-task reset skip jobs/tasks whose live-worker advisory locks are held.
* Credential lifecycle: detect undecryptable tokens (e.g. after AUTH_KEY rotation), block activation/edits without a valid token, ignore stale connection-test results after credential changes, mark destinations `needs_reconnect` on queued `token_unavailable` failures, and show dashboard/UI reconnect warnings.
* Resync correctness: retryable sends after a successful delete now persist cleared remote identity/state; ambiguous sends after delete stay `unknown` with no auto-resend; ambiguous deletes keep the remote id and do not send.
* UTF-8 helper (`WCTBP\Str`) replaces direct `mb_strlen`/`mb_substr` usage and byte-truncation fallback, with UTF-8-safe regex fallback when mbstring is unavailable.
* Provider contract accuracy: separate Telegram-only parameters (`disable_web_page_preview`, `supports_streaming`), Bale `getChatMember` capability with graceful unsupported handling, conservative Bale plugin-side rate limits, and token-redacted connection-test messages.
* Migration batches serialized with a non-blocking advisory lock; release workflow now gates release on integration and stateful tests.
* Expanded unit/integration/stateful coverage (46 unit, 47 integration, 5 stateful tests) and updated documentation, audit report, POT, and version metadata.

## 1.0.0 — 2026-12-25

* Extracted into an independent plugin (`woo-telegram-bale-publisher`, namespace `WCTBP`, prefix `wctbp_`).
* Telegram and Bale providers with strict API host allowlist, encrypted token storage and connection test.
* Durable queue with idempotency keys, active dedupe, leases, bounded retry only for 429/temporary errors, and explicit Unknown state without automatic resend for timeout/5xx/unreadable responses.
* Automatic edit on price/stock/content change via render fingerprint; unavailable policy retention with label/delete/keep handling.
* Pause/resume, resync (delete known old message + send fresh), unpublish and manual reconciliation for Unknown/needs_review.
* Per-provider system/custom templates, placeholders validation, personalization, media handling and caption limits.
* Products, queue, history, destinations, templates and settings pages with capability + nonce guards and token-safe rendering.
* Read-only, chunked, resumable, idempotent legacy migration wizard; legacy unfinished work never resumed.
* Isolated uninstall: keep mode removes only capabilities; delete mode removes only own data and preserves `osh_*`.
* Focused PHPCS ruleset, POT builder, deterministic ZIP builder, GitHub workflows, unit/integration/stateful test suites.
