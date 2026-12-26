<?php
/**
 * Versioned schema installation and upgrade checks.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Install
{
    public const DB_OPTION = 'wctbp_db_version';
    public const DELETE_OPTION = 'wctbp_delete_data_on_uninstall';

    public static function activate(): void
    {
        self::createTables();
        self::seedDefaults();
        Plugin::addCaps();
        if (get_option(self::DELETE_OPTION, null) === null) {
            add_option(self::DELETE_OPTION, 'no', '', false);
        }
        self::migrateData();
        update_option(self::DB_OPTION, WCTBP_DB_VERSION, false);
        Queue::ensureRecoveryScheduled();
        Schedules::ensureScheduled();
    }

    public static function deactivate(): void
    {
        self::clearScheduledHooks();
    }

    /**
     * Clears every scheduled queue/recovery event belonging to this product,
     * regardless of its hook arguments, in both Action Scheduler and WP-Cron.
     */
    public static function clearScheduledHooks(): void
    {
        $group = defined('WCTBP_AS_GROUP') ? WCTBP_AS_GROUP : 'wctbp';
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], $group);
        }
        $hooks = ['wctbp_process_job', 'wctbp_process_task', 'wctbp_recover', 'wctbp_reconcile', 'wctbp_run_schedule'];
        if (function_exists('_get_cron_array')) {
            $events = [];
            $crons = _get_cron_array();
            if (is_array($crons)) {
                foreach ($crons as $timestamp => $cron) {
                    if (!is_array($cron)) {
                        continue;
                    }
                    foreach ($hooks as $hook) {
                        if (empty($cron[$hook]) || !is_array($cron[$hook])) {
                            continue;
                        }
                        foreach ($cron[$hook] as $event) {
                            $args = isset($event['args']) && is_array($event['args']) ? $event['args'] : [];
                            $events[] = [(int) $timestamp, $hook, $args];
                        }
                    }
                }
            }
            foreach ($events as [$timestamp, $hook, $args]) {
                wp_unschedule_event($timestamp, $hook, $args);
            }
        }
        foreach ($hooks as $hook) {
            wp_clear_scheduled_hook($hook);
        }
    }

    public static function maybeUpgrade(): void
    {
        $installed = (string) get_option(self::DB_OPTION, '');
        if ($installed === WCTBP_DB_VERSION) {
            return;
        }
        if ($installed !== '' && version_compare($installed, WCTBP_DB_VERSION, '>')) {
            return;
        }
        self::createTables();
        self::migrateData();
        self::seedDefaults();
        Templates::upgradeDefaults();
        Plugin::addCaps();
        update_option(self::DB_OPTION, WCTBP_DB_VERSION, false);
        Queue::ensureRecoveryScheduled();
        Schedules::ensureScheduled();
    }

    public static function createTables(): void
    {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $dest = Plugin::table('destinations');
        $tpl = Plugin::table('templates');
        $state = Plugin::table('product_state');
        $jobs = Plugin::table('jobs');
        $tasks = Plugin::table('tasks');
        $events = Plugin::table('events');
        $schedules = Plugin::table('schedules');

        $sql = [];
        $sql[] = "CREATE TABLE {$dest} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider varchar(20) NOT NULL,
            label varchar(190) NOT NULL,
            chat_id varchar(190) NOT NULL,
            credentials_enc text NOT NULL,
            settings_json longtext NULL,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            auto_publish_new tinyint(1) NOT NULL DEFAULT 0,
            verified_at datetime NULL,
            last_test_status varchar(20) NOT NULL DEFAULT 'unverified',
            last_test_message text NULL,
            last_tested_at datetime NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY provider_chat (provider, chat_id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY provider_active (provider, is_active)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$tpl} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            provider varchar(20) NOT NULL DEFAULT '',
            slug varchar(100) NOT NULL,
            name varchar(190) NOT NULL,
            body longtext NOT NULL,
            is_system tinyint(1) NOT NULL DEFAULT 0,
            is_active tinyint(1) NOT NULL DEFAULT 1,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY provider_slug (provider, slug),
            UNIQUE KEY legacy_id (legacy_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$state} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            destination_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            state varchar(20) NOT NULL DEFAULT 'pending',
            remote_message_id varchar(190) NOT NULL DEFAULT '',
            remote_kind varchar(20) NOT NULL DEFAULT '',
            remote_media_identity varchar(191) NOT NULL DEFAULT '',
            last_fingerprint varchar(64) NOT NULL DEFAULT '',
            product_fingerprint varchar(64) NOT NULL DEFAULT '',
            last_error text NULL,
            last_synced_at datetime NULL,
            paused tinyint(1) NOT NULL DEFAULT 0,
            restore_on_stock tinyint(1) NOT NULL DEFAULT 0,
            previous_remote_message_id varchar(190) NOT NULL DEFAULT '',
            previous_operation_id varchar(64) NOT NULL DEFAULT '',
            needs_action_reason varchar(190) NOT NULL DEFAULT '',
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY dest_product (destination_id, product_id, variation_id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY dest_state (destination_id, state),
            KEY product_variation (product_id, variation_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$jobs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            destination_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            operation varchar(30) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            idempotency_key varchar(191) NOT NULL,
            active_dedupe_key varchar(191) NULL DEFAULT NULL,
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            max_attempts tinyint(3) unsigned NOT NULL DEFAULT 4,
            next_attempt_at datetime NULL,
            lease_owner varchar(64) NOT NULL DEFAULT '',
            lease_expires_at datetime NULL,
            result_code varchar(64) NOT NULL DEFAULT '',
            external_id varchar(190) NOT NULL DEFAULT '',
            last_error text NULL,
            snapshot_json longtext NULL,
            template_id bigint(20) unsigned NOT NULL DEFAULT 0,
            correlation_id varchar(64) NOT NULL DEFAULT '',
            operation_id varchar(64) NOT NULL DEFAULT '',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            UNIQUE KEY active_dedupe_key (active_dedupe_key),
            UNIQUE KEY legacy_id (legacy_id),
            KEY dest_product (destination_id, product_id, variation_id),
            KEY status_next (status, next_attempt_at),
            KEY correlation_id (correlation_id)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$tasks} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(40) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            payload_json longtext NULL,
            `cursor` bigint(20) unsigned NOT NULL DEFAULT 0,
            total bigint(20) unsigned NOT NULL DEFAULT 0,
            processed bigint(20) unsigned NOT NULL DEFAULT 0,
            failed bigint(20) unsigned NOT NULL DEFAULT 0,
            last_error text NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY status_updated (status, updated_at),
            KEY type_status (type, status)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$events} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            destination_id bigint(20) unsigned NULL DEFAULT NULL,
            job_id bigint(20) unsigned NULL DEFAULT NULL,
            product_id bigint(20) unsigned NULL DEFAULT NULL,
            event varchar(80) NOT NULL,
            severity varchar(20) NOT NULL DEFAULT 'info',
            message text NULL,
            context_json longtext NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY created_at (created_at),
            KEY dest_created (destination_id, created_at),
            KEY product_created (product_id, created_at)
        ) {$charset};";

        $sql[] = "CREATE TABLE {$schedules} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            schedule_key varchar(64) NOT NULL,
            destination_id bigint(20) unsigned NOT NULL,
            provider varchar(20) NOT NULL DEFAULT '',
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            template_id bigint(20) unsigned NOT NULL DEFAULT 0,
            run_at datetime NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'scheduled',
            active_key varchar(191) NULL DEFAULT NULL,
            job_id bigint(20) unsigned NOT NULL DEFAULT 0,
            result_code varchar(64) NOT NULL DEFAULT '',
            last_error text NULL,
            last_run_at datetime NULL,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY schedule_key (schedule_key),
            UNIQUE KEY active_key (active_key),
            KEY status_run (status, run_at),
            KEY destination_product (destination_id, product_id, variation_id),
            KEY job_id (job_id)
        ) {$charset};";

        foreach ($sql as $statement) {
            dbDelta($statement);
        }
    }

    /**
     * Idempotent, repeatable data migrations for existing installations.
     * Backfills a unique operation_id for jobs that predate v1.3.0 and
     * guarantees the unique index exists even if dbDelta skipped it while
     * legacy rows all shared the empty default.
     */
    public static function migrateData(): void
    {
        global $wpdb;
        $jobs = Plugin::table('jobs');
        $state = Plugin::table('product_state');
        $hasJobs = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $jobs));
        if ($hasJobs === $jobs) {
            $rows = $wpdb->get_results("SELECT id, correlation_id FROM {$jobs} WHERE operation_id = '' OR operation_id IS NULL ORDER BY id ASC LIMIT 5000") ?: [];
            foreach ($rows as $row) {
                $source = trim((string) ($row->correlation_id ?? ''));
                if ($source === '') {
                    $source = 'legacy_job_' . (int) $row->id;
                }
                $op = 'op_' . preg_replace('/[^a-zA-Z0-9_]/', '', substr($source, 0, 48));
                $candidate = substr($op, 0, 64);
                $suffix = 1;
                while ((int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$jobs} WHERE operation_id = %s AND id <> %d", $candidate, (int) $row->id)) > 0) {
                    $candidate = substr($op, 0, 56) . '_' . $suffix++;
                }
                $wpdb->update($jobs, ['operation_id' => $candidate], ['id' => (int) $row->id], ['%s'], ['%d']);
            }
            // The unique index is created here, after legacy rows have been
            // backfilled with distinct operation IDs. Creating it in
            // dbDelta() earlier would fail while every legacy row is still ''
            // and leave a database error behind.
            $index = $wpdb->get_results($wpdb->prepare("SHOW INDEX FROM {$jobs} WHERE Key_name = %s", 'operation_id')) ?: [];
            if (!$index) {
                $suppress = $wpdb->suppress_errors(true);
                $wpdb->query("ALTER TABLE {$jobs} ADD UNIQUE KEY operation_id (operation_id)");
                $wpdb->suppress_errors($suppress);
            }
        }
        $hasState = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $state));
        if ($hasState === $state) {
            // dbDelta adds missing columns idempotently; nothing else required.
            foreach (['previous_remote_message_id', 'previous_operation_id', 'needs_action_reason'] as $column) {
                $exists = $wpdb->get_col($wpdb->prepare("SHOW COLUMNS FROM {$state} LIKE %s", $column)) ?: [];
                if (!$exists) {
                    $wpdb->query("ALTER TABLE {$state} ADD COLUMN {$column} varchar(190) NOT NULL DEFAULT ''");
                }
            }
            $hasProductHash = $wpdb->get_col($wpdb->prepare("SHOW COLUMNS FROM {$state} LIKE %s", 'product_fingerprint')) ?: [];
            if (!$hasProductHash) {
                $wpdb->query("ALTER TABLE {$state} ADD COLUMN product_fingerprint varchar(64) NOT NULL DEFAULT ''");
            }
        }
    }

    public static function seedDefaults(): void
    {
        Templates::ensureDefaults();
    }
}
