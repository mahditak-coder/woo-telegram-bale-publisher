# Testing Guide & Executed Results

## Test layers

| Layer | Config | What it covers |
|---|---|---|
| Unit | `phpunit.xml.dist` | Crypto, Str UTF-8 helper/fallback, Price, Media, Templates, Provider classification/sanitization/URLs/capabilities. No WordPress runtime; minimal stubs. |
| Integration | `phpunit-integration.xml.dist` | Full WordPress + WooCommerce + plugin runtime with `WCTBP_TESTING=true`; uses mocked HTTP **only** for external Telegram/Bale endpoints (labelled `HttpMock`). Covers destinations/reconnect policy/locks, publishing flows/resync failure branches, queue retry/unknown/lease/task/chunk recovery/lock contention, admin security/UI. |
| Stateful | `phpunit-stateful.xml.dist` | Dedicated disposable DB; DDL, migration read-only/idempotency/no schedules/concurrent-run lock, uninstall keep/delete isolation. No transaction rollback reliance. |

## Commands (from plugin root)

```bash
# Unit
composer test:unit

# Integration (WordPress core + WooCommerce + test DB)
WCTBP_TEST_WP_CORE_DIR=/path/to/wordpress \
WCTBP_TEST_DB_NAME=wctbp_phpunit_test \
WCTBP_TEST_DB_USER=root WCTBP_TEST_DB_PASSWORD= \
WCTBP_TEST_DB_HOST=127.0.0.1:3306 \
composer test:integration

# Stateful (separate database name containing test/qa/sandbox/ci)
WCTBP_TEST_WP_CORE_DIR=/path/to/wordpress \
WCTBP_TEST_DB_NAME=wctbp_stateful_test \
WCTBP_TEST_DB_USER=root WCTBP_TEST_DB_PASSWORD= \
WCTBP_TEST_DB_HOST=127.0.0.1:3306 \
composer test:stateful

# Focused WPCS + PHP/JS syntax lint
composer lint

# POT check + deterministic runtime-only ZIP
composer pot:check
composer build
```

The integration/stateful bootstrap refuses any DB name not containing `test`, `qa`, `sandbox` or `ci`, generates a temporary wp-tests config in the system temp dir (never committed), and defines test-only salts.

## Executed results in development environment (2026-12-25)

Environment: PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, sodium extension enabled. WordPress/WooCommerce loaded from a disposable local WordPress installation; Composer dependencies from a shared development vendor directory (not committed).

| Suite | Result | Tests | Assertions |
|---|---|---|---|
| Unit | OK | 46 | 280 |
| Integration (`SmokeTest`, `DestinationTest`, `PublishingTest`, `QueueTest`, `AdminTest`) | OK | 47 | 978 |
| Stateful (`MigrationTest`, `UninstallTest`) | OK | 5 | 359 |
| Focused PHPCS + `php -l` + `node --check` | PASS | 28 PHP files | 0 errors, 0 warnings |
| POT check | PASS | 554 strings | up to date |
| Deterministic build | PASS | 33 runtime files | ZIP integrity + SHA-256 verified |

### Coverage added in 1.0.1

* Upload/credential lifecycle: tampered token blocks activation, token-less save, stale test result, marks `needs_reconnect`, recovers after token re-entry; queued `token_unavailable` fails closed with no API call and marks reconnect.
* Concurrency: destination mutation lock contention for save/setActive/delete and worker delivery using an independent second `wpdb` connection; lock contention leaves job pending with zero attempts and no API call; recovery skips running job/stale task locked by a live worker; destination inactive/deleted race fails without API call.
* Resync failure branches: ambiguous send after delete, retryable send after delete + retry, definitive send failure after delete, ambiguous delete failure.
* Provider contracts: Telegram/Bale capability-gated payload parameters; Bale `getChatMember` request and graceful unsupported endpoint handling.
* Token redaction: transport timeout containing bot token is redacted from job, state and event logs.
* UTF-8 helper: character counting/truncation, emoji/mixed scripts, regex fallback parity and no byte-splitting.
* Migration concurrency: second connection holds `wctbp_migration_run`; `Migration::run()` refuses without changing state.

## Explicit limitations (not falsely claimed as tested)

* **Live Telegram/Bale API: BLOCKED / NOT TESTED.** No real bot token, channel or chat was available. All HTTP tests use `HttpMock` intercepting only `api.telegram.org` and `tapi.bale.ai` requests and asserting classification, headers, redaction and idempotency. No real message was delivered to Telegram or Bale, and no credential was fabricated.
* **Bale documentation gaps:** official Bale docs describe dynamic/interactive rate limits without numeric msg/sec or msg/min (plugin defaults 1000 ms / 20 per minute are conservative local throttles, not provider limits); `sendPhoto` parameter table anomalously lists `from_chat_id` (not sent by this plugin); `sendMessage` omits `disable_web_page_preview` and `sendVideo` omits `supports_streaming` (capability-gated to Telegram only); `getChatMember` is documented and requested but live availability was not verified (graceful unsupported handling tested with mock).
* **Compatibility bounds**: executed only on the versions above. Minimum declared bounds (`WordPress 7.2`, `WooCommerce 11.3`, `PHP 8.1`) — WP 7.2 and WC 11.3.2 were exercised; PHP 8.1 itself was not installed in the local environment (only PHP 8.5.14). GitHub CI matrix (PHP 8.1/8.3) runs lint/unit/build and integration/stateful jobs; release workflow runs integration+stateful before publishing.
* **Browser/E2E UI**: no browser automation or visual regression suite was executed; admin UI behavior is covered via PHPUnit rendering/output assertions and HTTP handlers.
* **Concurrency scope**: lease/idempotency and lock-contention behavior covered with a real second MySQL session holding `GET_LOCK`; no multi-process/load stress test was executed. Recovery live-worker skipping is simulated via held locks.
* **Multisite / Action Scheduler async**: automated suites run single-site and execute queue handlers synchronously; multisite uninstall loop and long-running Action Scheduler runners were not load-tested.
* **Migration source schema**: exercised against legacy fixtures matching documented `osh_*` shape, not a live OmniSeller Hub database.

See `docs/PRODUCTION-READINESS-AUDIT.md` for the full finding-by-finding audit record.
