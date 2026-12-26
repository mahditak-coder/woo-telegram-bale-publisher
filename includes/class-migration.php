<?php
/**
 * Explicit, one-time, read-only migration wizard from the legacy
 * Legacy (`osh_*`) tables. Legacy rows are only SELECTed, never
 * modified or deleted. Every imported row carries a unique legacy_id so the
 * wizard is safe to repeat and safe to run alongside the other product.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Migration
{
    public const OPTION = 'wctbp_migration_legacy_v1';
    private const STEP_ORDER = ['templates', 'channels', 'options', 'states', 'meta', 'jobs', 'tasks'];
    private const TABLES = [
        'channels', 'templates', 'channel_product_state', 'jobs', 'tasks',
        'campaigns', 'campaign_products', 'price_history', 'batches',
    ];
    private const MAX_ITERATIONS = 40;
    private const TIME_BUDGET = 4.0;
    private const PUBLISH_TASK_TYPES = [
        'publish_products', 'bulk_publish', 'publish_product', 'publish_many',
        'sync_products', 'sync_product', 'channel_sync', 'publish',
    ];

    public static function legacyTable(string $name): string
    {
        global $wpdb;
        if (!in_array($name, self::TABLES, true)) {
            return '';
        }
        return $wpdb->prefix . 'osh_' . $name;
    }

    public static function tableExists(string $name): bool
    {
        global $wpdb;
        $table = self::legacyTable($name);
        if ($table === '') {
            return false;
        }
        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        return is_string($found) && strcasecmp($found, $table) === 0;
    }

    public static function legacyPluginActive(): bool
    {
        $active = (array) get_option('active_plugins', []);
        foreach ($active as $plugin) {
            $plugin = (string) $plugin;
            if (str_contains($plugin, 'omniseller-hub/') || str_contains($plugin, 'omni-seller-hub/')) {
                return true;
            }
        }
        if (is_multisite()) {
            $network = (array) get_site_option('active_sitewide_plugins', []);
            foreach (array_keys($network) as $plugin) {
                $plugin = (string) $plugin;
                if (str_contains($plugin, 'omniseller-hub/') || str_contains($plugin, 'omni-seller-hub/')) {
                    return true;
                }
            }
        }
        return class_exists('OSH_Plugin', false);
    }

    /** @return array<string, mixed> */
    public static function state(): array
    {
        $raw = get_option(self::OPTION, '');
        if (!is_string($raw) || $raw === '') {
            return [
                'status' => 'idle',
                'steps' => [],
                'maps' => ['templates' => [], 'channels' => [], 'destinations' => []],
                'started_at' => '',
                'updated_at' => '',
                'finished_at' => '',
                'actor' => 0,
                'summary' => [],
            ];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return ['status' => 'idle', 'steps' => [], 'maps' => ['templates' => [], 'channels' => [], 'destinations' => []], 'started_at' => '', 'updated_at' => '', 'finished_at' => '', 'actor' => 0, 'summary' => []];
        }
        $decoded += ['status' => 'idle', 'steps' => [], 'maps' => [], 'started_at' => '', 'updated_at' => '', 'finished_at' => '', 'actor' => 0, 'summary' => []];
        $decoded['maps'] = is_array($decoded['maps']) ? $decoded['maps'] : [];
        $decoded['maps'] += ['templates' => [], 'channels' => [], 'destinations' => []];
        $decoded['steps'] = is_array($decoded['steps']) ? $decoded['steps'] : [];
        return $decoded;
    }

    /** @param array<string, mixed> $state */
    private static function saveState(array $state): void
    {
        $state['updated_at'] = Plugin::nowUtc();
        update_option(self::OPTION, (string) wp_json_encode($state, JSON_UNESCAPED_UNICODE), false);
    }

    public static function isCompleted(): bool
    {
        $state = self::state();
        return (string) $state['status'] === 'completed';
    }

    /**
     * Read-only preflight report. Never exposes tokens, chat ids or secrets.
     *
     * @return array<string, mixed>
     */
    public static function preflight(): array
    {
        global $wpdb;
        $tables = [];
        foreach (self::TABLES as $name) {
            $exists = self::tableExists($name);
            $count = 0;
            if ($exists) {
                $table = self::legacyTable($name);
                $count = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
            }
            $tables[$name] = ['exists' => $exists, 'count' => $count];
        }
        $pendingJobs = 0;
        $activeCampaigns = 0;
        if ($tables['jobs']['exists']) {
            $pendingJobs = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::legacyTable('jobs') . " WHERE status IN ('pending','running','unknown')");
        }
        if ($tables['campaigns']['exists']) {
            $activeCampaigns = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::legacyTable('campaigns') . " WHERE status IN ('ACTIVE','SCHEDULED','RUNNING','active','scheduled','running')");
        }
        $legacyVersion = (string) get_option('osh_db_version', '');
        $state = self::state();
        return [
            'legacy_plugin_active' => self::legacyPluginActive(),
            'legacy_db_version' => $legacyVersion,
            'tables' => $tables,
            'pending_jobs' => $pendingJobs,
            'active_campaigns' => $activeCampaigns,
            'migration' => $state,
            'can_run' => !self::legacyPluginActive() && ($tables['channels']['exists'] || $tables['templates']['exists'] || $tables['channel_product_state']['exists']),
        ];
    }

    /**
     * Initializes the wizard state. Does not migrate anything by itself.
     *
     * @return array<string, mixed>
     */
    public static function begin(): array
    {
        if (self::legacyPluginActive()) {
            return ['ok' => false, 'error' => __('افزونه قدیمی سازگار فعال است. پیش از مهاجرت آن را غیرفعال کنید (نه حذف) و سپس دوباره تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        $state = self::state();
        if ((string) $state['status'] === 'completed') {
            return ['ok' => true, 'completed' => true, 'state' => $state];
        }
        if ((string) $state['status'] === 'idle' || empty($state['steps'])) {
            $state['status'] = 'running';
            $state['started_at'] = Plugin::nowUtc();
            $state['finished_at'] = '';
            $state['actor'] = get_current_user_id();
            $steps = [];
            foreach (self::STEP_ORDER as $step) {
                $steps[$step] = self::emptyStep();
            }
            $state['steps'] = $steps;
            $state['summary'] = [];
            self::saveState($state);
            Events::log('migration_started', 'info', 'Wizard مهاجرت یک‌باره آغاز شد.', []);
        }
        return ['ok' => true, 'completed' => false, 'state' => $state];
    }

    /** @return array<string, mixed> */
    private static function emptyStep(): array
    {
        return [
            'done' => false,
            'after_id' => 0,
            'after_key' => '',
            'after_meta_id' => 0,
            'processed' => 0,
            'imported' => 0,
            'skipped' => 0,
            'failed' => 0,
            'notes' => [],
        ];
    }

    /**
     * Runs migration chunks within a bounded time budget. Safe to call again.
     *
     * @return array<string, mixed>
     */
    public static function run(): array
    {
        // A migration batch must never run twice concurrently: both requests
        // would read the same cursor and import the same legacy rows.
        if (!Queue::acquireLock('wctbp_migration_run', 0)) {
            return ['ok' => false, 'error' => __('مهاجرت هم‌اکنون در حال اجرا است؛ چند لحظه بعد دوباره تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            return self::runLocked();
        } finally {
            Queue::releaseLock('wctbp_migration_run');
        }
    }

    /** @return array<string, mixed> */
    private static function runLocked(): array
    {
        $started = microtime(true);
        $begin = self::begin();
        if (empty($begin['ok'])) {
            return $begin;
        }
        $state = self::state();
        if ((string) $state['status'] === 'completed') {
            return ['ok' => true, 'completed' => true, 'state' => $state];
        }

        $iterations = 0;
        $more = true;
        while ($more && $iterations < self::MAX_ITERATIONS && (microtime(true) - $started) < self::TIME_BUDGET) {
            $iterations++;
            $more = false;
            $allDone = true;
            foreach (self::STEP_ORDER as $step) {
                if (!empty($state['steps'][$step]['done'])) {
                    continue;
                }
                $allDone = false;
                $result = self::runStep($step, $state);
                $state = $result['state'];
                self::saveState($state);
                if (!empty($result['remaining'])) {
                    $more = true;
                    break;
                }
            }
            if ($allDone) {
                break;
            }
        }

        $allDone = true;
        foreach (self::STEP_ORDER as $step) {
            if (empty($state['steps'][$step]['done'])) {
                $allDone = false;
                break;
            }
        }
        if ($allDone) {
            $state['status'] = 'completed';
            $state['finished_at'] = Plugin::nowUtc();
            $summary = [];
            foreach (self::STEP_ORDER as $step) {
                $summary[$step] = [
                    'imported' => (int) $state['steps'][$step]['imported'],
                    'skipped' => (int) $state['steps'][$step]['skipped'],
                    'failed' => (int) $state['steps'][$step]['failed'],
                    'notes' => array_values(array_slice((array) $state['steps'][$step]['notes'], 0, 20)),
                ];
            }
            $state['summary'] = $summary;
            self::saveState($state);
            Events::log('migration_completed', 'info', 'Wizard مهاجرت یک‌باره پایان یافت.', ['summary' => $summary]);
            return ['ok' => true, 'completed' => true, 'state' => $state];
        }
        self::saveState($state);
        return ['ok' => true, 'completed' => false, 'state' => $state];
    }

    /**
     * @param array<string, mixed> $state
     * @return array{state:array<string,mixed>, remaining:bool}
     */
    private static function runStep(string $step, array &$state): array
    {
        $result = match ($step) {
            'templates' => self::stepTemplates($state),
            'channels' => self::stepChannels($state),
            'options' => self::stepOptions($state),
            'states' => self::stepStates($state),
            'meta' => self::stepMeta($state),
            'jobs' => self::stepJobs($state),
            'tasks' => self::stepTasks($state),
            default => ['remaining' => false],
        };
        if (empty($result['remaining'])) {
            $state['steps'][$step]['done'] = true;
        } else {
            $state['steps'][$step]['done'] = false;
        }
        if (!empty($result['notes'])) {
            foreach ((array) $result['notes'] as $note) {
                $notes = (array) ($state['steps'][$step]['notes'] ?? []);
                if (count($notes) < 30) {
                    $notes[] = Crypto::redact((string) $note, '');
                    $state['steps'][$step]['notes'] = array_values($notes);
                }
            }
        }
        return ['state' => $state, 'remaining' => !empty($result['remaining'])];
    }

    /** @param array<string, mixed> $state */
    private static function stepTemplates(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['templates'];
        if (!self::tableExists('templates')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('templates');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d AND channel_key IN ('','telegram','bale') ORDER BY id ASC LIMIT 30",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyId = 'osh_template:' . $id;
            $existingId = (int) $wpdb->get_var($wpdb->prepare(
                'SELECT id FROM ' . Plugin::table('templates') . ' WHERE legacy_id = %s',
                $legacyId
            ));
            if ($existingId > 0) {
                $state['maps']['templates'][$legacyId] = $existingId;
                $step['skipped']++;
                continue;
            }
            $provider = in_array((string) $row->channel_key, ['telegram', 'bale'], true) ? (string) $row->channel_key : '';
            $name = trim(sanitize_text_field((string) $row->name));
            if ($name === '') {
                /* translators: %d: legacy template ID. */
                $name = sprintf(__('قالب مهاجرت‌شده %d', 'woo-telegram-bale-publisher'), $id);
            }
            $body = Templates::sanitizeBody((string) $row->body);
            $legacyOnly = ['brand', 'price_source', 'campaign_name', 'campaign_end'];
            $changed = false;
            foreach ($legacyOnly as $token) {
                if (str_contains($body, '{' . $token . '}')) {
                    $body = str_replace('{' . $token . '}', '', $body);
                    $changed = true;
                }
            }
            $body = Templates::sanitizeBody($body);
            if ($body === '') {
                $step['skipped']++;
                /* translators: %d: legacy template ID. */
                $notes[] = sprintf(__('قالب قدیمی #%d متن قابل استفاده نداشت و منتقل نشد.', 'woo-telegram-bale-publisher'), $id);
                continue;
            }
            if (Str::length($body) > Templates::MAX_BODY) {
                $body = Str::truncate($body, Templates::MAX_BODY);
                $changed = true;
            }
            $unknown = Templates::unknownTokens($body);
            if ($unknown) {
                $step['skipped']++;
                /* translators: 1: legacy template ID, 2: list of unsupported placeholders. */
                $notes[] = sprintf(__('قالب قدیمی #%1$d متغیر ناشناخته دارد و منتقل نشد: %2$s', 'woo-telegram-bale-publisher'), $id, implode('، ', $unknown));
                continue;
            }
            $slug = sanitize_title((string) $row->slug);
            if ($slug === '' || strlen($slug) > 100) {
                $slug = 'legacy-' . $id;
            }
            $tplTable = Plugin::table('templates');
            $conflict = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$tplTable} WHERE provider = %s AND slug = %s LIMIT 1",
                $provider,
                $slug
            ));
            if ($conflict > 0) {
                $slug = substr('legacy-' . $id . '-' . $slug, 0, 100);
            }
            $now = Plugin::nowUtc();
            $inserted = $wpdb->insert($tplTable, [
                'provider' => $provider,
                'slug' => $slug,
                'name' => Str::truncate($name, 190),
                'body' => $body,
                'is_system' => 0,
                'is_active' => (int) $row->is_active === 1 ? 1 : 0,
                'created_by' => get_current_user_id(),
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ], ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s', '%s']);
            if ($inserted) {
                $newId = (int) $wpdb->insert_id;
                $state['maps']['templates'][$legacyId] = $newId;
                $step['imported']++;
                if ($changed) {
                    /* translators: %d: legacy template ID. */
                    $notes[] = sprintf(__('قالب قدیمی #%d با حذف متغیرهای پشتیبانی‌نشده منتقل شد.', 'woo-telegram-bale-publisher'), $id);
                }
            } else {
                $step['failed']++;
                /* translators: %d: legacy template ID. */
                $notes[] = sprintf(__('درج قالب قدیمی #%d ناموفق بود.', 'woo-telegram-bale-publisher'), $id);
            }
        }
        return ['remaining' => count($rows) >= 30, 'notes' => $notes];
    }

    /** @param array<string, mixed> $state */
    private static function stepChannels(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['channels'];
        if (!self::tableExists('channels')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('channels');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d AND channel_key IN ('telegram','bale') ORDER BY id ASC LIMIT 30",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $destTable = Plugin::table('destinations');
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $provider = (string) $row->channel_key;
            if (!in_array($provider, Plugin::providers(), true)) {
                $step['skipped']++;
                continue;
            }
            $legacyId = 'osh_channel:' . $id;
            $existingId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$destTable} WHERE legacy_id = %s", $legacyId));
            if ($existingId > 0) {
                $state['maps']['channels'][$legacyId] = $existingId;
                $state['maps']['destinations'][$provider] = $existingId;
                $step['skipped']++;
                continue;
            }
            $settings = json_decode((string) ($row->settings ?? ''), true);
            $settings = is_array($settings) ? $settings : [];
            $chatId = trim(sanitize_text_field((string) ($settings['chat_id'] ?? '')));
            if ($chatId === '' || !preg_match('/^@?[A-Za-z0-9_.-]{2,190}$/', $chatId)) {
                $step['skipped']++;
                /* translators: %d: legacy channel ID. */
                $notes[] = sprintf(__('کانال قدیمی #%d شناسه مقصد معتبری نداشت و منتقل نشد.', 'woo-telegram-bale-publisher'), $id);
                continue;
            }
            $existingByChat = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$destTable} WHERE provider = %s AND chat_id = %s LIMIT 1",
                $provider,
                $chatId
            ));
            if ($existingByChat > 0) {
                $wpdb->update($destTable, ['legacy_id' => $legacyId, 'updated_at' => Plugin::nowUtc()], ['id' => $existingByChat, 'legacy_id' => null], ['%s', '%s'], ['%d']);
                $state['maps']['channels'][$legacyId] = $existingByChat;
                $state['maps']['destinations'][$provider] = $existingByChat;
                $step['skipped']++;
                /* translators: %d: legacy channel ID. */
                $notes[] = sprintf(__('کانال قدیمی #%d با مقصد موجود همان شناسه ادغام شد.', 'woo-telegram-bale-publisher'), $id);
                continue;
            }
            $encrypted = '';
            $tokenProblem = true;
            $rawToken = (string) ($settings['token'] ?? '');
            if ($rawToken !== '') {
                $plain = Crypto::decryptLegacy($rawToken);
                if ($plain !== '' && strlen($plain) >= 10 && strlen($plain) <= 512 && preg_match('/^[A-Za-z0-9:_-]+$/', $plain) && Crypto::available()) {
                    $encrypted = Crypto::encrypt($plain);
                    $tokenProblem = $encrypted === '';
                }
                unset($plain);
            }
            $label = trim(sanitize_text_field((string) $row->label));
            if ($label === '') {
                $label = Plugin::providerLabel($provider);
            }
            $stockAction = (string) ($settings['stock_action'] ?? 'update');
            $outAction = $stockAction === 'unpublish' ? 'delete' : 'label';
            if (!in_array($outAction, Destinations::OUT_OF_STOCK, true)) {
                $outAction = 'label';
            }
            $active = !$tokenProblem && (string) $row->status === 'active' ? 1 : 0;
            $now = Plugin::nowUtc();
            $inserted = $wpdb->insert($destTable, [
                'provider' => $provider,
                'label' => Str::truncate($label, 190),
                'chat_id' => $chatId,
                'credentials_enc' => $encrypted,
                'settings_json' => (string) wp_json_encode([
                    'out_of_stock_action' => $outAction,
                    'default_template_id' => 0,
                ], JSON_UNESCAPED_UNICODE),
                'is_active' => $active,
                'auto_publish_new' => 0,
                'verified_at' => null,
                'last_test_status' => $tokenProblem ? 'needs_reconnect' : 'unverified',
                'last_test_message' => $tokenProblem
                    ? __('توکن قدیمی قابل رمزگشایی نبود؛ توکن را دوباره وارد کنید و اتصال را تست کنید.', 'woo-telegram-bale-publisher')
                    : __('مهاجرت‌شده از افزونه قدیمی؛ نیازمند تست مجدد اتصال.', 'woo-telegram-bale-publisher'),
                'last_tested_at' => null,
                'created_by' => get_current_user_id(),
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ], ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s']);
            if ($inserted) {
                $newId = (int) $wpdb->insert_id;
                $state['maps']['channels'][$legacyId] = $newId;
                $state['maps']['destinations'][$provider] = $newId;
                $step['imported']++;
                if ($tokenProblem) {
                    /* translators: %d: new destination ID. */
                    $notes[] = sprintf(__('مقصد مهاجرت‌شده #%d توکن قابل رمزگشایی نداشت و نیازمند ورود مجدد توکن است.', 'woo-telegram-bale-publisher'), $newId);
                }
            } else {
                $step['failed']++;
                /* translators: %d: legacy channel ID. */
                $notes[] = sprintf(__('درج مقصد قدیمی #%d ناموفق بود.', 'woo-telegram-bale-publisher'), $id);
            }
        }
        return ['remaining' => count($rows) >= 30, 'notes' => $notes];
    }

    /** @param array<string, mixed> $state */
    private static function stepOptions(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['options'];
        $notes = [];

        $cta = (string) get_option('osh_template_cta', '');
        if ($cta !== '' && get_option(Templates::CTA_OPTION, null) === null) {
            add_option(Templates::CTA_OPTION, Templates::sanitizeBody($cta), '', false);
            $step['imported']++;
        }

        $destTable = Plugin::table('destinations');
        foreach (Plugin::providers() as $provider) {
            $oldDefault = (int) get_option('osh_template_default_' . $provider, 0);
            $mappedTemplate = $oldDefault > 0 ? (int) ($state['maps']['templates']['osh_template:' . $oldDefault] ?? 0) : 0;
            $oldAuto = (string) get_option('osh_auto_publish_new_' . $provider, 'no') === 'yes' ? 1 : 0;

            $destIds = $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM {$destTable} WHERE provider = %s AND legacy_id LIKE %s",
                $provider,
                $wpdb->esc_like('osh_channel:') . '%'
            )) ?: [];
            foreach ($destIds as $destId) {
                $destId = (int) $destId;
                $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$destTable} WHERE id = %d", $destId));
                if (!$row) {
                    continue;
                }
                $settings = json_decode((string) $row->settings_json, true);
                $settings = is_array($settings) ? $settings : [];
                $settings['out_of_stock_action'] = in_array((string) ($settings['out_of_stock_action'] ?? ''), Destinations::OUT_OF_STOCK, true)
                    ? (string) $settings['out_of_stock_action']
                    : 'label';
                if ($mappedTemplate > 0) {
                    $template = Templates::get($mappedTemplate);
                    if ($template && (int) $template->is_active === 1 && in_array((string) $template->provider, ['', $provider], true)) {
                        $settings['default_template_id'] = $mappedTemplate;
                    }
                }
                $wpdb->update($destTable, [
                    'settings_json' => (string) wp_json_encode($settings, JSON_UNESCAPED_UNICODE),
                    'auto_publish_new' => $oldAuto,
                    'updated_at' => Plugin::nowUtc(),
                ], ['id' => $destId], ['%s', '%d', '%s'], ['%d']);
                $step['imported']++;
            }
            if ($mappedTemplate > 0) {
                /* translators: 1: provider key, 2: mapped template ID. */
                $notes[] = sprintf(__('قالب پیش‌فرض قدیمی پیام‌رسان %1$s به قالب #%2$d نگاشت شد.', 'woo-telegram-bale-publisher'), $provider, $mappedTemplate);
            }
        }
        return ['remaining' => false, 'notes' => $notes];
    }

    /** @param array<string, mixed> $state */
    private static function stepStates(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['states'];
        if (!self::tableExists('channel_product_state')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('channel_product_state');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d AND channel_key IN ('telegram','bale') ORDER BY id ASC LIMIT 50",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $stateTable = Plugin::table('product_state');
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyId = 'osh_state:' . $id;
            $existingId = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$stateTable} WHERE legacy_id = %s", $legacyId));
            if ($existingId > 0) {
                $step['skipped']++;
                continue;
            }
            $provider = (string) $row->channel_key;
            $destinationId = (int) ($state['maps']['destinations'][$provider] ?? 0);
            $productId = (int) $row->product_id;
            $variationId = (int) ($row->variation_id ?? 0);
            if ($destinationId < 1 || $productId < 1) {
                $step['skipped']++;
                /* translators: %d: legacy state row ID. */
                $notes[] = sprintf(__('وضعیت قدیمی #%d مقصد نگاشت‌شده یا محصول معتبر نداشت و منتقل نشد.', 'woo-telegram-bale-publisher'), $id);
                continue;
            }
            $conflict = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$stateTable} WHERE destination_id = %d AND product_id = %d AND variation_id = %d LIMIT 1",
                $destinationId,
                $productId,
                $variationId
            ));
            if ($conflict > 0) {
                $step['skipped']++;
                continue;
            }
            $legacyState = (string) $row->state;
            $remoteId = trim(sanitize_text_field((string) ($row->remote_id ?? '')));
            $remoteKind = (string) ($row->remote_kind ?? '');
            if (!in_array($remoteKind, ['text', 'photo', 'video'], true)) {
                $remoteKind = '';
            }
            $trusted = $legacyState === 'published' && $remoteId !== '' && $remoteKind !== '';
            $newState = $trusted ? 'published' : 'needs_review';
            $mediaIdentity = $trusted && $remoteKind === 'text' ? 'text' : '';
            $lastError = $trusted
                ? null
                /* translators: %s: legacy state label. */
                : sprintf(__('وضعیت قدیمی «%1$s» نیازمند بازبینی است؛ ادامه خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher'), sanitize_key($legacyState));
            $now = Plugin::nowUtc();
            $inserted = $wpdb->insert($stateTable, [
                'destination_id' => $destinationId,
                'product_id' => $productId,
                'variation_id' => $variationId,
                'state' => $newState,
                'remote_message_id' => $trusted ? $remoteId : ($legacyState === 'published' ? '' : $remoteId),
                'remote_kind' => $trusted ? $remoteKind : '',
                'remote_media_identity' => $mediaIdentity,
                'last_fingerprint' => '',
                'last_error' => $lastError,
                'last_synced_at' => $trusted && !empty($row->last_confirmed_at) ? (string) $row->last_confirmed_at : null,
                'paused' => 0,
                'restore_on_stock' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']);
            if ($inserted) {
                $step['imported']++;
            } else {
                $step['failed']++;
            }
        }
        return ['remaining' => count($rows) >= 50, 'notes' => $notes];
    }

    /** @param array<string, mixed> $state */
    private static function stepMeta(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['meta'];
        $notes = [];
        $lastId = (int) $step['after_id'];

        $afterKey = (string) ($step['after_key'] ?? '');
        $afterMetaId = max(0, (int) ($step['after_meta_id'] ?? 0));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_id, post_id, meta_key, meta_value FROM {$wpdb->postmeta}
             WHERE (post_id > %d OR (post_id = %d AND (meta_key > %s OR (meta_key = %s AND meta_id > %d)))) AND (
                meta_key IN ('_osh_video_id','_osh_video_url')
                OR meta_key LIKE %s OR meta_key LIKE %s
             ) ORDER BY post_id ASC, meta_key ASC, meta_id ASC LIMIT 100",
            $lastId,
            $lastId,
            $afterKey,
            $afterKey,
            $afterMetaId,
            $wpdb->esc_like('_osh_caption_') . '%',
            $wpdb->esc_like('_osh_template_') . '%'
        )) ?: [];
        foreach ($rows as $row) {
            $postId = (int) $row->post_id;
            $step['after_id'] = $postId;
            $step['after_key'] = (string) $row->meta_key;
            $step['after_meta_id'] = (int) $row->meta_id;
            $step['processed']++;
            $key = (string) $row->meta_key;
            $value = (string) $row->meta_value;
            $provider = '';
            $target = '';
            if ($key === '_osh_video_id') {
                $target = Media::META_VIDEO_ID;
            } elseif ($key === '_osh_video_url') {
                $target = Media::META_VIDEO_URL;
            } elseif (str_starts_with($key, '_osh_caption_')) {
                $provider = substr($key, strlen('_osh_caption_'));
                if (!in_array($provider, Plugin::providers(), true)) {
                    continue;
                }
                $target = Media::META_CAPTION . '_' . $provider;
            } elseif (str_starts_with($key, '_osh_template_')) {
                $provider = substr($key, strlen('_osh_template_'));
                if (!in_array($provider, Plugin::providers(), true)) {
                    continue;
                }
                $target = '_wctbp_template_' . $provider;
            } else {
                continue;
            }
            $mappedValue = $value;
            if ($target === Media::META_VIDEO_ID) {
                $mappedValue = (string) max(0, (int) $value);
                if ((int) $mappedValue < 1) {
                    continue;
                }
            } elseif ($target === Media::META_VIDEO_URL) {
                $checked = Media::validateVideoUrl($value);
                if (empty($checked['ok'])) {
                    $step['skipped']++;
                    continue;
                }
                $mappedValue = (string) $checked['url'];
            } elseif (str_starts_with($target, Media::META_CAPTION)) {
                $mappedValue = Templates::sanitizeBody($value);
                if ($mappedValue === '' || Str::length($mappedValue) > Templates::TEXT_LIMIT) {
                    $step['skipped']++;
                    continue;
                }
            } else {
                $oldTemplateId = (int) $value;
                $newTemplateId = (int) ($state['maps']['templates']['osh_template:' . $oldTemplateId] ?? 0);
                if ($newTemplateId < 1) {
                    $step['skipped']++;
                    continue;
                }
                $mappedValue = (string) $newTemplateId;
            }
            $exists = get_post_meta($postId, $target, true);
            if ($exists !== '' && $exists !== false) {
                $step['skipped']++;
                continue;
            }
            update_post_meta($postId, $target, $mappedValue);
            $step['imported']++;
        }
        return ['remaining' => count($rows) >= 100, 'notes' => $notes];
    }

    /** @param array<string, mixed> $state */
    private static function stepJobs(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['jobs'];
        if (!self::tableExists('jobs')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('jobs');
        $jobsTable = Plugin::table('jobs');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %d AND channel_key IN ('telegram','bale') ORDER BY id ASC LIMIT 100",
            (int) $step['after_id']
        )) ?: [];
        $notes = [];
        $opMap = [
            'publish_product' => 'publish',
            'sync_product' => 'edit',
            'edit_product' => 'edit',
            'unpublish_product' => 'unpublish',
            'delete_product' => 'unpublish',
        ];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $step['after_id'] = $id;
            $step['processed']++;
            $legacyStatus = (string) $row->status;
            if (!in_array($legacyStatus, ['pending', 'running', 'unknown'], true)) {
                $step['skipped']++;
                continue;
            }
            $legacyId = 'osh_job:' . $id;
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$jobsTable} WHERE legacy_id = %s", $legacyId));
            if ($existing > 0) {
                $step['skipped']++;
                continue;
            }
            $provider = (string) $row->channel_key;
            $destinationId = (int) ($state['maps']['destinations'][$provider] ?? 0);
            $action = (string) $row->action;
            if ($destinationId < 1 || !isset($opMap[$action])) {
                $step['skipped']++;
                continue;
            }
            $payload = json_decode((string) ($row->payload ?? ''), true);
            $payload = is_array($payload) ? $payload : [];
            $productId = (int) ($payload['product_id'] ?? 0);
            if ($productId < 1) {
                $step['skipped']++;
                continue;
            }
            $now = Plugin::nowUtc();
            $inserted = $wpdb->insert($jobsTable, [
                'destination_id' => $destinationId,
                'product_id' => $productId,
                'variation_id' => max(0, (int) ($payload['variation_id'] ?? 0)),
                'operation' => $opMap[$action],
                'operation_id' => 'op_' . substr(hash('sha256', 'legacy_osh_job:' . $id), 0, 32),
                'status' => 'needs_review',
                'idempotency_key' => 'legacy_osh_job_' . $id,
                'active_dedupe_key' => null,
                'attempts' => max(0, (int) ($row->attempts ?? 0)),
                'max_attempts' => 4,
                'next_attempt_at' => null,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'result_code' => 'legacy_' . sanitize_key($legacyStatus),
                'external_id' => '',
                /* translators: %s: legacy job status. */
                'last_error' => sprintf(__('کار قدیمی با وضعیت «%s» هرگز ادامه پیدا نمی‌کند؛ نیازمند بازبینی مدیر است.', 'woo-telegram-bale-publisher'), sanitize_key($legacyStatus)),
                'snapshot_json' => null,
                'template_id' => 0,
                'correlation_id' => 'legacy',
                'created_by' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s']);
            if ($inserted) {
                $step['imported']++;
            } else {
                $step['failed']++;
            }
        }
        if (count($rows) >= 100) {
            $notes[] = __('کارهای ناتمام قدیمی به‌صورت رکورد «نیازمند بازبینی» ثبت شدند و هرگز اجرا نمی‌شوند.', 'woo-telegram-bale-publisher');
        }
        return ['remaining' => count($rows) >= 100, 'notes' => $notes];
    }

    /** @param array<string, mixed> $state */
    private static function stepTasks(array &$state): array
    {
        global $wpdb;
        $step = &$state['steps']['tasks'];
        if (!self::tableExists('tasks')) {
            return ['remaining' => false];
        }
        $table = self::legacyTable('tasks');
        $tasksTable = Plugin::table('tasks');
        $placeholders = implode(',', array_fill(0, count(self::PUBLISH_TASK_TYPES), '%s'));
        $afterKey = (string) ($step['after_key'] ?? '');
        $args = array_merge([$afterKey], self::PUBLISH_TASK_TYPES);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE id > %s AND type IN ({$placeholders}) ORDER BY id ASC LIMIT 50",
            ...$args
        )) ?: [];
        foreach ($rows as $row) {
            $legacyRawId = (string) $row->id;
            $legacyId = 'osh_task:' . sanitize_key($legacyRawId);
            if (strlen($legacyId) > 64) {
                $legacyId = 'osh_task:' . substr(md5($legacyRawId), 0, 32);
            }
            $step['after_key'] = $legacyRawId;
            $step['processed']++;
            $existing = (int) $wpdb->get_var($wpdb->prepare("SELECT id FROM {$tasksTable} WHERE legacy_id = %s", $legacyId));
            if ($existing > 0) {
                $step['skipped']++;
                continue;
            }
            $now = Plugin::nowUtc();
            $inserted = $wpdb->insert($tasksTable, [
                'type' => 'legacy_history',
                'status' => 'needs_review',
                'payload_json' => (string) wp_json_encode([
                    'legacy_type' => sanitize_key((string) $row->type),
                    'legacy_status' => sanitize_key((string) $row->status),
                ], JSON_UNESCAPED_UNICODE),
                'cursor' => 0,
                'total' => max(0, (int) $row->total),
                'processed' => max(0, (int) $row->processed),
                'failed' => max(0, (int) $row->failed),
                'last_error' => __('وظیفه قدیمی هرگز ادامه پیدا نمی‌کند؛ فقط برای تاریخچه منتقل شد.', 'woo-telegram-bale-publisher'),
                'created_by' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => $legacyId,
            ], ['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%s', '%s', '%s']);
            if ($inserted) {
                $step['imported']++;
            } else {
                $step['failed']++;
            }
        }
        return ['remaining' => count($rows) >= 50];
    }
}
