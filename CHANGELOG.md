# Changelog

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
