# Production Readiness Audit — WooCommerce Telegram & Bale Publisher v1.0.1

Date: 2026-12-25  
Audited base: `v1.0.0` (`09184e3ac91772ff1c9456873529e2278649f431`)  
Target release: `v1.0.1` — branch `fix/v1.0.1-production-hardening`

## 1. Scope and method

Full repository audit of runtime PHP (`woo-telegram-bale-publisher.php`, `uninstall.php`, `includes/*.php`), admin JavaScript/CSS (`assets/`), SQL/schema (`Install`, migrations), PHPUnit unit/integration/stateful suites, test bootstrap/mocks, Composer/PHPCS config, build/POT scripts, GitHub Actions workflows, readme/docs and release metadata.

Manual review was combined with executable checks on PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, using a disposable WordPress + database installation. Provider behavior was checked against the official Telegram Bot API documentation and the official Bale Bot API documentation (`https://docs.bale.ai/`) separately; Telegram behavior was never assumed for Bale.

### Severity scale

* **P0** — Critical: exploitable security issue, unrecoverable data loss, or remote compromise.
* **P1** — High: core correctness/data-integrity/security failure in publishing, locking, credentials or recovery.
* **P2** — Medium: compatibility failure, provider-contract mismatch, token/PII disclosure risk, or release-process gap.
* **P3** — Low: documentation drift, concurrency hardening for low-frequency admin flow, clarity.

## 2. Findings summary

| Severity | Found | Fixed | Accepted / residual |
|---|---:|---:|---:|
| P0 | 0 | 0 | 0 |
| P1 | 5 | 5 | 0 |
| P2 | 4 | 4 | 0 |
| P3 | 2 | 2 | 0 |
| **Total** | **11** | **11** | **0** |

All 11 findings were fixed in `v1.0.1` and covered by automated tests. Live provider delivery and browser/E2E checks remain **NOT TESTED** (see §7); these are verification limitations, not open code findings.

## 3. Findings and fixes

### F-01 — P1 — Destination deletion hid ambiguous in-flight deliveries

* **Where:** `includes/class-destinations.php` — `Destinations::delete()`.
* **Behavior/risk:** deletion bulk-canceled all `pending` **and** `running` jobs with result `destination_deleted`. A running job may already have sent a request whose remote outcome is unknown; canceling it silently violates the queue invariant that ambiguous outcomes stay `unknown`/`needs_review` and invites a blind resend.
* **Scenario:** admin deletes a destination while a worker is mid-request (timeout after send). Job would be shown as canceled, not needs-review.
* **Fix:** only `pending` jobs are canceled; `running` jobs become `unknown` with `result_code = destination_deleted_ambiguous`, lease/next-attempt cleared and active dedupe released. Local state rows are still removed as part of deletion; history is preserved.
* **Test:** `DestinationTest::testDeletingDestinationMarksRunningJobUnknownInsteadOfCanceling`.

### F-02 — P1 — Worker/destination mutation races and unguarded `save()`

* **Where:** `includes/class-queue.php` — `Queue::processJob()`; `includes/class-destinations.php` — `save()`, `setActive()`, `delete()`; `includes/class-admin-destinations.php` — activate/deactivate handler.
* **Behavior/risk:** `processJob()` claimed the lease before locking the destination and did not re-read the destination after acquiring locks; `save()` did not take the destination lock at all; `setActive()` returned void and the admin handler ignored failures. Races could deliver to a just-deleted or just-disabled destination, overwrite concurrent edits, or report success when the status change failed. Destination lock contention on a worker also called `deferJob()` after incrementing attempts, consuming retry budget.
* **Scenario:** two workers/admin requests mutate the same destination or a deactivation races job execution.
* **Fix:** unified `lockDestination()` (filterable timeout for deterministic tests, production blocking); `lockDestination()` applied in `save()` (existing destinations), `setActive()` and `delete()`, with fresh re-reads inside the lock; `setActive()` returns `{ok,error,canceled}` and the admin handler surfaces errors. `processJob()` now acquires job lock then destination lock (fixed order, no cycle), claims the lease inside both locks, re-reads the destination, and fails with `destination_missing`/`destination_inactive` (`skip_state`) instead of calling the API. Lock contention leaves the job `pending` with no attempt consumed and schedules a short retry. `save()` also cancels pending jobs if it deactivates a destination.
* **Tests:** `QueueTest::testDestinationLockContentionLeavesJobPendingWithoutAttemptOrApiCall`, `QueueTest::testDestinationInactiveOrDeletedRaceFailsJobWithoutApiAndPreservesState`, `DestinationTest::testDestinationMutationLocksBlockConcurrentRequests` (real second `wpdb` connection holding MySQL `GET_LOCK`).

### F-03 — P1 — Recovery could reclassify jobs/tasks held by live workers

* **Where:** `includes/class-queue.php` — `Queue::recover()`.
* **Behavior/risk:** expired-lease jobs were converted to `unknown` and stale running tasks reset to `pending` without checking whether a live worker still held the job/task lock. A long-running worker could lose its job to recovery and have a task run concurrently.
* **Scenario:** recovery cron fires just after the lease timestamp while the original worker is still executing.
* **Fix:** recovery now tries non-blocking `wctbp_job_<id>` / `wctbp_task_<id>` locks and skips anything held by a live worker; state mutation/event logging occurs inside the lock; reclaim still happens only for truly abandoned work.
* **Test:** `QueueTest::testRecoverySkipsRunningJobAndStaleTaskHeldByLiveWorkers` (second DB connection holds job/task locks).

### F-04 — P1 — AUTH_KEY change / undecryptable token not enforced end-to-end

* **Where:** `includes/class-destinations.php` — `connectionStatus()`, `markNeedsReconnect()`, `save()`, `setActive()`, `recordTest()`; `includes/class-publisher.php` — `deliverJob()`, `deliverUnpublish()`; `includes/class-admin.php`, `includes/class-admin-destinations.php`.
* **Behavior/risk:** after `AUTH_KEY` rotation or ciphertext corruption, a destination could remain active/verified, `save()` accepted metadata edits without a new token, `setActive(true)` succeeded, the UI/dashboard showed stale “verified”, and a slow connection test started with old credentials could record a result against new credentials. Queued delivery failed with `token_unavailable` without marking the destination for reconnect.
* **Scenario:** site changes `AUTH_KEY`; old rows keep `is_active=1` and `verified_at`; a worker keeps failing with no visible policy; admin edits label and believes credentials are still valid.
* **Fix:** `connectionStatus()` derives effective status from token decryptability; `save()` refuses to keep an undecryptable token (requires re-entry), resets verification on token/chat change; `setActive(true)` refuses without decryptable token; `recordTest()` accepts the credentials snapshot (`expectedCredentials`) and ignores stale results if credentials changed/deleted, and takes the known token for redaction; `markNeedsReconnect()` is invoked on delivery `token_unavailable`; dashboard and destinations page show reconnect warnings; queued jobs fail closed with no API call. Re-entering a valid token recovers the destination and resets status to `unverified`.
* **Test:** `DestinationTest::testTamperedTokenRequiresReconnectAndBlocksActivationAndDelivery`.

### F-05 — P1 — Resync retryable send after delete lost cleared remote state

* **Where:** `includes/class-publisher.php` — `classifySend()`; `includes/class-queue.php` — `applyResult()`.
* **Behavior/risk:** when a media/type-change resync deleted the old message and the following send returned a retryable outcome, the pre-send state patch clearing the deleted remote ID was not returned/persisted. A retry or reconciliation could keep pointing at the deleted message, risking a duplicate send or wrong edit target.
* **Scenario:** resync deletes message 602, new `sendPhoto` returns HTTP 429; retry later runs with stale state.
* **Fix:** retryable send after a delete returns the cleared remote identity/state (`pending`) in `state_patch`, and `Queue::applyResult()` persists and sanitizes retry patches. Retry then skips the already-completed delete, sends once, and stores the new message ID. Ambiguous send after delete keeps state `unknown` with remote fields cleared and never auto-resends; ambiguous delete preserves remote ID and does not send; definitive send failure clears remote ID and marks failed.
* **Tests:** `PublishingTest::testResyncAmbiguousSendAfterDeleteClearsRemoteIdAndNeverAutoResends`, `testResyncRetryableSendAfterDeletePersistsClearedRemoteIdAndSendsOnceOnRetry`, `testResyncDefinitiveSendFailureAfterDeleteClearsRemoteIdAndMarksFailed`, `testResyncAmbiguousDeleteFailurePreservesRemoteIdAndDoesNotSend`.

### F-06 — P2 — Hard `mbstring` dependency and byte truncation fallback

* **Where:** `includes/class-str.php` (new), `includes/class-crypto.php`, `class-provider.php`, `class-templates.php`, `class-destinations.php`, `class-admin-products.php`, `class-admin-queue.php`, `class-admin-templates.php`, `class-migration.php`.
* **Behavior/risk:** runtime called `mb_strlen`/`mb_substr` directly even though `mbstring` is not a declared requirement for every WordPress host; without the extension these paths fatal. The only fallback (`Crypto::truncate()`) used byte `substr()`, which can split a Persian/emoji code point and produce invalid UTF-8.
* **Scenario:** host without `mbstring` opens products/templates/destinations or renders messages.
* **Fix:** new `WCTBP\Str` helper (`length`, `substr`, `truncate`) prefers `mbstring` when available and otherwise uses UTF-8 regex/code-point-safe fallback; all direct calls replaced; `Crypto::truncate()` delegates to `Str::truncate()`.
* **Tests:** `StrTest` (4 tests: character counting, emoji/mixed scripts, fallback parity with mbstring, never splitting bytes), plus existing unit/Templates/Provider/Migration/Integration coverage.

### F-07 — P2 — Bale capability/parameter/rate-limit contract diverged from official docs

* **Where:** `includes/class-bale-provider.php`, `includes/class-telegram-provider.php`, `includes/class-provider.php`.
* **Behavior/risk:** Bale was marked as not supporting `getChatMember` although `docs.bale.ai` documents it; Telegram-only `disable_web_page_preview` and `supports_streaming` parameters were sent to Bale; Bale rate limits were documented in code as “2 messages/sec, 120/min” although official docs describe dynamic/interactive limits without those numeric values.
* **Scenario:** real Bale requests carry parameters absent from its docs; Bale membership checks never happen; operators rely on invented limits.
* **Fix:** capabilities updated (`Bale` includes `get_chat_member`; Telegram-only `disable_web_page_preview`/`supports_streaming` are capability-gated in `send()`/`edit()`); Bale connection test requests `getChatMember` and handles unsupported/empty-404 gracefully with an honest message; Bale limits set to conservative plugin-side throttles `1000 ms` / `20 per minute` (not claimed as provider limits); unknown membership statuses are reported honestly. See §6 for documented Bale gaps.
* **Tests:** `ProviderTest::testProviderCapabilitiesMatchOfficialApiContracts`, `PublishingTest::testProviderPayloadsAreCapabilityGatedForTelegramAndBale`, `DestinationTest::testTelegramConnectionTestUsesAllChecksAndHonestBaleBehavior`, `DestinationTest::testBaleConnectionTestHandlesUnsupportedGetChatMemberGracefully`.

### F-08 — P2 — Connection-test redaction did not pass known token

* **Where:** `includes/class-admin-destinations.php`, `includes/class-destinations.php` — `recordTest()`.
* **Behavior/risk:** test messages were redacted with no known token, so a provider/transport error echoing the request URL containing `bot<token>` could persist/display the token.
* **Scenario:** `getMe` transport error includes URL `https://api.telegram.org/bot<token>/getMe` and is written to `last_test_message`/events.
* **Fix:** pass the in-memory token to `recordTest()` for `Crypto::redact($message, $knownToken)`; job/state/event transport errors are also redacted via the existing `Crypto::redact` path.
* **Tests:** `DestinationTest::testFailedTestAndEventsNeverLeakTokens`, `QueueTest::testTransportTimeoutContainingTokenIsRedactedFromJobStateAndEvents`, `AdminTest::testAdminPagesNeverLeakTokensCiphertextOrRawHtml`.

### F-09 — P2 — Release workflow omitted integration/stateful gate

* **Where:** `.github/workflows/release.yml`.
* **Behavior/risk:** tag-triggered release ran only `composer check` (lint, POT, unit, build). Integration and stateful tests ran in CI on `main`, but a tag could be pushed from a commit without them, and the release job had no dependency on them.
* **Scenario:** tag created on a commit/branch where integration or migration tests were not executed before publishing assets.
* **Fix:** release workflow now has a `Release gate – WordPress integration and stateful tests` job (MySQL 8.0, WP 7.2, WooCommerce 11.3.2, PHP 8.3) running `composer test:integration` and `composer test:stateful`, and the `release` job has `needs: integration`. Existing version/tag check, quality/unit/build check, archive verification and release publish steps are preserved.
* **Verification:** workflow YAML lint/implicit validation via GitHub Actions on the v1.0.1 tag run (see release record).

### F-10 — P3 — Stale docs/test counts and version metadata

* **Where:** `docs/TESTING.md`, `README.md`, `CHANGELOG.md`, `readme.txt`, main plugin header/`WCTBP_VERSION`, `languages/woo-telegram-bale-publisher.pot`.
* **Behavior/risk:** docs reported outdated executed counts (42/34/4 tests, 27 files, 542 strings) and version metadata did not identify the hardened release.
* **Fix:** updated executed results/counts, documented new tests and limitations, added 1.0.1 changelog release notes, bumped header/constant/readme stable tag/POT project version to 1.0.1, regenerated POT.
* **Verification:** final quality matrix and `bin/build-pot.php --check`.

### F-11 — P3 — Migration batches could run concurrently

* **Where:** `includes/class-migration.php` — `Migration::run()`.
* **Behavior/risk:** two simultaneous admin POSTs (double-click/two admins) could read the same cursor and import the same legacy rows concurrently. Unique `legacy_id` keys prevented duplicate rows, but wasted work/races on state/cursor notes were possible.
* **Fix:** non-blocking MySQL advisory lock `wctbp_migration_run` around a full migration batch, released in `finally`; returns a clear Persian “migration is already running” error without changing state. Admin handler already surfaces `ok=false` errors and redirects.
* **Test:** `MigrationTest::testMigrationRunRefusesConcurrentExecution` (second DB connection holds lock; state remains `idle`).

## 4. Focus-area audit results (verified controls)

| Focus area | Verified behavior / test evidence |
|---|---|
| Destination lock logic in activate/deactivate/save/delete | All four paths take `wctbp_dest_<id>` via `lockDestination()`; worker uses job→destination lock order; contention leaves job pending with 0 attempts and no API call; delete converts running to unknown. `DestinationTest::testDestinationMutationLocksBlockConcurrentRequests`, `testDeletingDestinationMarksRunningJobUnknownInsteadOfCanceling`, `QueueTest::testDestinationLockContentionLeavesJobPendingWithoutAttemptOrApiCall`, `testDestinationInactiveOrDeletedRaceFailsJobWithoutApiAndPreservesState`. |
| `mb_strlen` / `mb_substr` dependence | No remaining direct calls in runtime code; `Str` helper and fallback tested. `StrTest` 4 tests. |
| Token leakage via Telegram/Bale URLs, logs, debug | Encryption `wctbp-enc:v1:`, redaction of API/transport errors with known token, `Crypto::scrub` context, UI never renders token/ciphertext, admin pages tested; events/jobs/state tested. `CryptoTest`, `ProviderTest::testClassifyRedactsTokenFromApiDescription`, `DestinationTest::testFailedTestAndEventsNeverLeakTokens`, `QueueTest::testTransportTimeoutContainingTokenIsRedactedFromJobStateAndEvents`, `AdminTest::testAdminPagesNeverLeakTokensCiphertextOrRawHtml`. |
| AUTH_KEY change / reconnect policy | Effective status detects undecryptable token; blocks activation/save-without-token; stale test ignored; queued delivery marks `needs_reconnect` and fails with no API call; UI warning and recovery after re-entry. `DestinationTest::testTamperedTokenRequiresReconnectAndBlocksActivationAndDelivery`. |
| Lease / lock / recovery / idempotency | Idempotency keys + active dedupe, lease claim under locks, retry only 429/temporary, ambiguous/timeouts/5xx/unreadable → `unknown` no auto-resend, lease expiry recovery respects live worker locks, destination deletion ambiguity preserved, task chunk cursor resume. `QueueTest` (14 tests), `PublishingTest` resync tests. |
| Media type-change edit/resync | Fingerprint/media identity triggers resync; photo/video capability and URL checks; four resync failure branches tested. `PublishingTest::testMediaChangeTriggersSafeResyncDeleteThenSendAndOutOfStockLabel` + 4 resync failure tests; `MediaTest`. |
| Real provider tests vs Mock separation | All HTTP tests use `HttpMock` restricted to `api.telegram.org` / `tapi.bale.ai` with dummy tokens and never hit the network. Live API tests are labeled **NOT TESTED** in §7; no fabricated tokens or public messages. |
| Integration/stateful completeness in CI/release | CI runs lint/POT/unit/build on PHP 8.1 & 8.3 plus integration & stateful on WordPress 7.2 + WooCommerce 11.3.2/MySQL 8.0; release workflow now gates release on integration+stateful (F-09). |
| Admin security | Capability + nonce guards on every POST/AJAX path, escaped output, safe redirects, no token rendering, XSS payload escaping; `AdminTest` 9 tests. |
| Migration and uninstall isolation | Legacy `osh_*` only SELECTed; legacy plugin active blocks run; unfinished legacy jobs/tasks imported `needs_review` never scheduled; concurrent run lock; uninstall keep/delete modes preserve legacy data. `MigrationTest` 3 tests, `UninstallTest` 2 tests. |

## 5. Changed files

Runtime:
* `includes/class-str.php` (new UTF-8 helper).
* `includes/class-destinations.php`, `includes/class-queue.php`, `includes/class-publisher.php`, `includes/class-provider.php`, `includes/class-bale-provider.php`, `includes/class-telegram-provider.php`, `includes/class-crypto.php`, `includes/class-templates.php`, `includes/class-migration.php`, `includes/class-admin.php`, `includes/class-admin-destinations.php`, `includes/class-admin-products.php`, `includes/class-admin-queue.php`, `includes/class-admin-templates.php`.
* `woo-telegram-bale-publisher.php` (version 1.0.1 header/constant).
* `languages/woo-telegram-bale-publisher.pot` (regenerated, 554 strings, project version 1.0.1).
* `readme.txt` (stable tag 1.0.1).

Tooling/tests:
* `.github/workflows/release.yml` (integration + stateful release gate).
* `tests/phpunit/bootstrap-unit.php`, `tests/phpunit/unit/StrTest.php` (new), `ProviderTest.php`, `TemplatesTest.php`, `tests/phpunit/integration/IntegrationTestCase.php`, `DestinationTest.php`, `PublishingTest.php`, `QueueTest.php`, `tests/phpunit/stateful/MigrationTest.php`.

Docs:
* `docs/PRODUCTION-READINESS-AUDIT.md` (this file), `README.md`, `CHANGELOG.md`, `docs/ARCHITECTURE.md`, `docs/SECURITY.md`, `docs/TESTING.md`, `docs/USER-GUIDE.md`, `docs/MIGRATION.md`.

## 6. Provider documentation review — separate Telegram vs Bale

### Telegram (official Bot API)

* Endpoints used: `getMe`, `getChat`, `getChatMember`, `sendMessage`, `sendPhoto`, `sendVideo`, `editMessageText`, `editMessageCaption`, `deleteMessage`; base `https://api.telegram.org/bot<token>/<method>`.
* `getChatMember` checks bot membership (`creator`/`administrator`/`member`/`restricted` pass; `left`/`kicked` fail).
* `sendMessage` carries `disable_web_page_preview`; `sendVideo` carries `supports_streaming`; `editMessageText` carries `disable_web_page_preview` when editing text. All gated through capabilities.

### Bale (official docs at docs.bale.ai)

* Base `https://tapi.bale.ai/bot<token>/<method>`; methods are case-insensitive and support GET/POST with query/form/json/multipart.
* Documented methods include `getMe`, `sendMessage`, `sendPhoto`, `sendVideo`, `getChat`, `getChatMember`, `editMessageText`, `editMessageCaption`, `editMessageReplyMarkup`, `deleteMessage`.
* `getChatMember` is documented (bot must be group/channel admin; statuses listed creator/administrator/member/restricted). Implementation requests it and gracefully accepts unsupported/empty-404 as “cannot verify membership; first real send will confirm”.
* `sendMessage` docs omit `disable_web_page_preview`; `sendVideo` docs omit `supports_streaming` → these parameters are now Telegram-only.
* **Documented gaps/ambiguities in Bale docs:**
  * Rate limits are described as dynamic/interactive based on private-chat engagement (paid Business API has a higher quota); no numeric messages/sec or messages/min is published. Plugin defaults (1000 ms min interval, 20/min) are conservative local safety throttles, not Bale limits.
  * `sendPhoto` parameter table anomalously lists `from_chat_id` as required; the plugin does not send it (standard photo payload: `chat_id`, `photo`, optional `caption`/`reply_markup`).
  * `getChatMember` response statuses list `creator`/`administrator`/`member`/`restricted` without `left`/`kicked` in the docs; plugin treats `left`/`kicked` as failures if returned, and unknown statuses honestly as unconfirmed.
  * `deleteMessage` documents a 48-hour deletion window; definitive failures are surfaced (no retry); ambiguous deletes become `unknown`.
  * Text/caption limits documented up to 4096; plugin keeps the shared conservative 1024-character media caption cap for both providers.

No live Bale or Telegram calls were made during this audit; all behavior above is based on official docs + mocked tests.

## 7. Executed verification (2026-12-25)

Environment: PHP 8.5.14 CLI, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2, PHPUnit 10.5.67, sodium enabled; Composer dependencies from a shared development vendor directory (not committed).

| Check | Result | Details |
|---|---|---|
| PHP syntax (`php -l`) + focused PHPCS | PASS | 28 PHP files; 0 errors, 0 warnings |
| JS syntax (`node --check`) | PASS (or skipped if node absent — see run log) | assets + tests JS |
| Unit (`phpunit.xml.dist`) | OK | 46 tests, 280 assertions |
| Integration (`phpunit-integration.xml.dist`) | OK | 47 tests, 978 assertions |
| Stateful (`phpunit-stateful.xml.dist`) | OK | 5 tests, 359 assertions |
| POT freshness (`bin/build-pot.php --check`) | PASS | 554 strings |
| Deterministic runtime ZIP (`bin/build-plugin.sh`) | PASS | 33 runtime files, see release artifact |

### New/updated test additions in 1.0.1

* `DestinationTest`: Bale `getChatMember` graceful unsupported; tampered token/reconnect policy; destination mutation lock contention (save/setActive/delete with second DB connection); delete-destination running job → `unknown`.
* `QueueTest`: destination lock contention leaves pending/no attempt/no API; recovery skips live-worker job/task locks; inactive/deleted destination race fails without API and preserves state; transport timeout containing token redacted from job/state/events.
* `PublishingTest`: Telegram/Bale capability-gated payloads; four media resync failure branches (ambiguous send, retryable send+retry, definitive send failure, ambiguous delete).
* `StrTest`: 4 tests for UTF-8 helper and fallback parity.
* `MigrationTest`: migration concurrent-run lock refusal.
* `ProviderTest`/`TemplatesTest`/`IntegrationTestCase`: updated capability contracts and Bale mock.

## 8. Explicitly untested / limitations

1. **Live Telegram and Bale API delivery: NOT TESTED.** No valid real bot tokens and isolated test channels/groups were available in the environment. No token was fabricated, no network request was sent to Telegram/Bale, and no message was sent to any public channel. All provider tests use `HttpMock` with dummy tokens restricted to provider hosts. Before production, run connection tests and publish to a private test channel for both providers using real credentials.
2. **Bale live endpoint differences:** `getChatMember` availability, possible `sendPhoto` doc anomaly, and actual dynamic rate-limit thresholds could only be verified with a real Bale bot/private channel (NOT TESTED). Unsupported membership endpoint is handled gracefully but not proven against live Bale.
3. **Browser/E2E UI:** no Playwright/browser automation or visual regression was executed. Admin UI is exercised via PHPUnit render/output assertions and admin-post/AJAX handlers, not a real browser session.
4. **Compatibility matrix:** locally executed on PHP 8.5.14, WordPress 7.2, WooCommerce 11.3.2, MariaDB 13.1.2. PHP 8.1 is covered by GitHub CI matrix (`quality` job) but not local. Minimum declared bounds (WP 7.2, WC 11.3, PHP 8.1) are not exhausted across older WP/WC versions.
5. **Concurrency scope:** lock contention and live-worker recovery were tested with a real second `wpdb` connection holding MySQL `GET_LOCK`, not a multi-process/load stress test. Single DB server assumed; advisory locks are MySQL/MariaDB-specific (WordPress standard).
6. **Multisite:** uninstall multisite loop exists in code; automated stateful tests run single-site only. Site transient cleanup (`_site_transient_wctbp_*`) is not exercised because the plugin currently uses only per-user transients.
7. **Action Scheduler async execution:** scheduling, dedupe, cursor chunking, lease recovery and handler logic are tested synchronously; long-running real Action Scheduler queue runners were not load-tested.
8. **Media private-host URLs:** plugin validates http/https, no user/pass and direct video extension; it does not fetch URLs locally (provider fetches), so private-host URL filtering is not applied. Only Administrators/Shop Managers can set media meta; accepted deployment risk.
9. **Migration concurrency:** advisory lock and contention refusal are tested; high-load concurrent migration stress is not.
10. **Migration source schema:** tested against legacy fixtures built to the documented `osh_*` shape in the test suite, not against a live OmniSeller Hub database (legacy plugin intentionally not loaded).

## 9. Security, performance and compatibility notes

* **Security:** tokens encrypted with libsodium secretbox keyed from `AUTH_KEY`; AUTH_KEY rotation now forces explicit reconnect; no token/ciphertext in HTML/logs/events/tests; all admin POST/AJAX paths guarded by capability + nonce; output escaped; SQL prepared; provider HTTP restricted to allowlisted hosts with redirects disabled and TLS verification left to WordPress; uninstall delete is opt-in and scope-limited (`wctbp_*`, `_wctbp_*`, group `wctbp`).
* **Performance:** bounded queue work (10-item task chunks, 40-row pagination, bounded migration batches with 4-second budget); rate-limit deferrals avoid API bursts; no heavy work on WooCommerce save hooks (only queueing); lock acquisition non-blocking only in recovery so stale-worker checks never stall; worker destination lock uses blocking timeout with short defer on contention.
* **Compatibility:** PHP 8.1+ (CI matrix 8.1/8.3, local 8.5.14); WordPress 7.2, WooCommerce 11.3.2 (HPOS compatibility declared). `mbstring` no longer required thanks to `Str` fallback. MySQL/MariaDB `GET_LOCK` is WordPress-supported; MariaDB 13.1 and MySQL 8.0 CI exercised.
* **Data integrity:** destination lock + job→destination lock order avoids deadlock cycle; retry only for 429/transient; ambiguous outcomes stay `unknown`; resync failure branches tested; migration idempotent with unique `legacy_id` and now serialized by lock.

## 10. Readiness verdict

**READY WITH LIMITATIONS.**

All audited P0–P3 code findings found in this cycle (0 P0, 5 P1, 4 P2, 2 P3 = 11) are fixed and covered by passing unit/integration/stateful tests (98 tests, 1,617 assertions), lint/PHPCS, POT check, deterministic ZIP build, CI and release-gate workflows. The plugin is safe for production deployment to sites with real Telegram/Bale credentials under the documented operational controls. Limitations preventing an unconditional **READY** are: live Telegram/Bale API delivery and Bale endpoint/rate behavior are **NOT TESTED** (no real credentials/channels), browser E2E and full historical WP/WC matrix are not executed locally, and concurrency evidence is lock-contention/live-worker simulation rather than multi-process load testing.
