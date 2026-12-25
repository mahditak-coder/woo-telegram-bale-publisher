# Testing Guide & Executed Results

## Test layers

| Layer | Config | What it covers |
|---|---|---|
| Unit | `phpunit.xml.dist` | Crypto, Price, Media, Templates, Provider classification/sanitization/URLs. No WordPress runtime; minimal stubs. |
| Integration | `phpunit-integration.xml.dist` | Full WordPress + WooCommerce + plugin runtime with `WCTBP_TESTING=true`; uses mocked HTTP **only** for external Telegram/Bale endpoints (labelled `HttpMock`). Covers destinations, publishing flows, queue retry/unknown/lease/task/chunk recovery, admin security/UI. |
| Stateful | `phpunit-stateful.xml.dist` | Dedicated disposable DB; DDL, migration read-only/idempotency/no schedules, uninstall keep/delete isolation. No transaction rollback reliance. |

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
| Unit | OK | 42 | 239 |
| Integration (`SmokeTest`, `DestinationTest`, `PublishingTest`, `QueueTest`, `AdminTest`) | OK | 34 | 731 |
| Stateful (`MigrationTest`, `UninstallTest`) | OK | 4 | 354 |
| Focused PHPCS + `php -l` + `node --check` | PASS | 27 files | 0 violations |
| POT check | PASS | 542 strings | up to date |
| Deterministic build | PASS | runtime-only zip | verified |

## Explicit limitations (not falsely claimed as tested)

* **Live Telegram/Bale API: BLOCKED / NOT TESTED.** No real bot token, channel or chat was available. All HTTP tests use `HttpMock` intercepting only `api.telegram.org` and `tapi.bale.ai` requests and asserting classification, headers, redaction and idempotency. No real message was delivered to Telegram or Bale.
* **Compatibility bounds**: executed only on the versions above. Minimum declared bounds (`WordPress 7.2`, `WooCommerce 11.3`, `PHP 8.1`) — WP 7.2 and WC 11.3.2 were exercised; PHP 8.1 itself was not installed in the local environment (only PHP 8.5.14). GitHub CI matrix (PHP 8.1/8.3) runs unit/lint/build when executed on GitHub.
* **Browser/E2E UI**: no browser automation or visual regression suite was executed; admin UI behavior is covered via PHPUnit rendering/output assertions and HTTP responses.
* **Concurrency**: queue lease/idempotency behavior covered in integration tests with simulated overlapping leases; no multi-process stress test was executed.
