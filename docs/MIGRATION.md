# Migrating Legacy `osh_*` Data

The plugin includes a manual, read-only migration wizard at **تلگرام و بله → مهاجرت و عیب‌یابی** (slug `wctbp-migration`; the legacy `wctbp-settings` page remains for advanced settings). It is designed to copy useful legacy data safely without coupling the new plugin to the legacy schema at runtime.

## Guarantees

1. **Read-only legacy side**: no INSERT/UPDATE/DELETE is ever issued against `osh_*` tables, `osh_*` options or `_osh_*` post meta. The legacy plugin code is never loaded by the migration.
2. **Refuses while legacy plugin is active**: `Migration::begin()` checks `active_plugins` for the legacy plugin basename and aborts with an error. Deactivate the legacy plugin first; disabling in cutover is a manual administrator decision.
3. **Chunked & resumable**: steps are `templates`, `channels`, `options`, `states`, `meta`, `jobs`, `tasks`; each run processes a bounded batch and stores progress/cursors in `wctbp_migration_legacy_v1`. Post meta uses a composite cursor `(post_id, meta_key, meta_id)` so batches larger than 100 rows are not skipped.
4. **Idempotent**: imported rows are mapped from legacy IDs in `state['maps']`; rerunning a step skips already-imported rows and does not duplicate destinations/templates/states/jobs/tasks. Running the full migration twice yields the same counts.
5. **Serialized batches**: only one migration batch runs at a time via the non-blocking advisory lock `wctbp_migration_run`; a concurrent request receives a clear “already running” error and leaves state untouched.
6. **Safe token handling**: legacy encrypted tokens that can be decrypted with the legacy key are re-encrypted with the new `wctbp-enc:v1:` envelope. Undecryptable tokens are never copied; the destination is imported inactive with `needs_reconnect` status and an explanatory note.
7. **No automatic continuation of legacy work**:
   * Legacy `pending`/`running`/`unknown` jobs and tasks are imported as `needs_review`, with no schedule, no lease and no next attempt time.
   * Legacy pending states without a trustworthy remote ID become `needs_review`; legacy `published` states keep their remote message ID/kind when valid.
   * Preflight counts unfinished legacy jobs and active legacy campaigns and warns the administrator; nothing is automatically resumed after cutover.
8. **Sanitization**: legacy templates containing unsupported/unknown placeholders are skipped with notes; supported placeholders and legacy CTA values are sanitized; legacy snapshots are not blindly trusted as current WooCommerce data.

## Wizard steps

1. **Preflight** — counts legacy tables/rows, templates/channels/states/jobs/tasks/campaigns, reports unfinished legacy jobs and active campaigns.
2. **Start / chunk run** — each click advances one bounded chunk (or finishes the current step), stores progress and reports transferred/skipped/failed counts.
3. **Review notes** — skipped rows, invalid destinations, token reconnects and needs-review imports are listed without exposing secrets.
4. **Finish** — completion is recorded; legacy data remains untouched (and can be backed up/removed later by the administrator outside this plugin).

## Uninstall policy

* Default (`wctbp_delete_data_on_uninstall = no`): removing the plugin removes only capabilities; data is retained for reinstall.
* Delete mode (`yes`): uninstall drops only this plugin's tables (`wctbp_*`), options/transients (`wctbp_*`), post meta (`_wctbp_*`), Action Scheduler group `wctbp` and `wctbp_*` cron events. Legacy `osh_*` tables/options/meta and unrelated options are never touched.
