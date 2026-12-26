<?php
/**
 * Durable job queue with TTL leases, controlled retries, idempotency and
 * resumable cursor tasks. Ambiguous network outcomes are never retried
 * automatically and are surfaced as "unknown".
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Queue
{
    public const ACTIVE_STATUSES = ['pending', 'running'];
    public const TERMINAL_STATUSES = ['success', 'failed', 'unknown', 'needs_review', 'canceled'];
    public const JOB_OPERATIONS = ['publish', 'edit', 'resync', 'unpublish'];
    public const LEASE_SECONDS = 300;
    public const TASK_CHUNK = 10;
    private const LOCK_TIMEOUT = 5;

    public static function registerHooks(): void
    {
        add_action('wctbp_process_job', [self::class, 'processJob'], 10, 1);
        add_action('wctbp_process_task', [self::class, 'processTask'], 10, 1);
        add_action('wctbp_recover', [self::class, 'recover'], 10, 0);
    }

    /**
     * Persists a job and schedules it. Returns 0 when it cannot be stored.
     *
     * @param array<string, mixed> $snapshot
     */
    public static function enqueue(
        int $destinationId,
        int $productId,
        int $variationId,
        string $operation,
        array $snapshot = [],
        int $templateId = 0,
        string $dedupeKey = '',
        bool $force = false
    ): int {
        global $wpdb;
        $operation = $operation === 'delete' ? 'unpublish' : $operation;
        if ($destinationId < 1 || !in_array($operation, self::JOB_OPERATIONS, true)) {
            return 0;
        }
        $table = Plugin::table('jobs');
        $now = Plugin::nowUtc();
        $key = $dedupeKey !== '' ? substr($dedupeKey, 0, 191) : '';

        if ($force) {
            $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'canceled', active_dedupe_key = NULL, result_code = 'superseded', updated_at = %s
                 WHERE destination_id = %d AND product_id = %d AND variation_id = %d AND status = 'pending'",
                $now,
                $destinationId,
                $productId,
                $variationId
            ));
        } elseif ($key !== '') {
            $existingId = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE active_dedupe_key = %s AND status IN ('pending','running') ORDER BY id ASC LIMIT 1",
                $key
            ));
            if ($existingId > 0) {
                $existingStatus = (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$table} WHERE id = %d", $existingId));
                if ($existingStatus === 'pending') {
                    self::scheduleJob($existingId, 1);
                }
                return $existingId;
            }
        }

        $data = [
            'destination_id' => $destinationId,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'operation' => $operation,
            'status' => 'pending',
            'idempotency_key' => 'wctbp_' . str_replace('-', '', wp_generate_uuid4()),
            'attempts' => 0,
            'max_attempts' => 4,
            'next_attempt_at' => $now,
            'lease_owner' => '',
            'lease_expires_at' => null,
            'result_code' => '',
            'external_id' => '',
            'last_error' => null,
            'snapshot_json' => $snapshot ? (string) wp_json_encode($snapshot, JSON_UNESCAPED_UNICODE) : null,
            'template_id' => max(0, $templateId),
            'correlation_id' => 'wctbp_' . str_replace('-', '', wp_generate_uuid4()),
            'operation_id' => 'op_' . str_replace('-', '', wp_generate_uuid4()),
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        $fieldFormats = [
            'destination_id' => '%d',
            'product_id' => '%d',
            'variation_id' => '%d',
            'operation' => '%s',
            'status' => '%s',
            'idempotency_key' => '%s',
            'attempts' => '%d',
            'max_attempts' => '%d',
            'next_attempt_at' => '%s',
            'lease_owner' => '%s',
            'lease_expires_at' => '%s',
            'result_code' => '%s',
            'external_id' => '%s',
            'last_error' => '%s',
            'snapshot_json' => '%s',
            'template_id' => '%d',
            'correlation_id' => '%s',
            'operation_id' => '%s',
            'created_by' => '%d',
            'created_at' => '%s',
            'updated_at' => '%s',
            'active_dedupe_key' => '%s',
        ];
        if ($key !== '') {
            $data['active_dedupe_key'] = $key;
        }
        $formats = [];
        foreach (array_keys($data) as $field) {
            $formats[] = $fieldFormats[$field] ?? '%s';
        }
        $suppress = $wpdb->suppress_errors(true);
        $inserted = $wpdb->insert($table, $data, $formats);
        $wpdb->suppress_errors($suppress);
        if ($inserted) {
            $id = (int) $wpdb->insert_id;
            self::scheduleJob($id, 1);
            return $id;
        }
        if ($key !== '') {
            $raceId = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE active_dedupe_key = %s AND status IN ('pending','running') ORDER BY id ASC LIMIT 1",
                $key
            ));
            if ($raceId > 0) {
                return $raceId;
            }
        }
        return 0;
    }

    public static function scheduleJob(int $id, int $delay = 1): void
    {
        if ($id < 1) {
            return;
        }
        $when = time() + max(1, $delay);
        $args = [$id];
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('wctbp_process_job', $args, WCTBP_AS_GROUP)) {
                as_schedule_single_action($when, 'wctbp_process_job', $args, WCTBP_AS_GROUP);
            }
            return;
        }
        if (!wp_next_scheduled('wctbp_process_job', $args)) {
            wp_schedule_single_event($when, 'wctbp_process_job', $args);
        }
    }

    public static function scheduleTask(int $id, int $delay = 1): void
    {
        if ($id < 1) {
            return;
        }
        $when = time() + max(1, $delay);
        $args = [$id];
        if (function_exists('as_schedule_single_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('wctbp_process_task', $args, WCTBP_AS_GROUP)) {
                as_schedule_single_action($when, 'wctbp_process_task', $args, WCTBP_AS_GROUP);
            }
            return;
        }
        if (!wp_next_scheduled('wctbp_process_task', $args)) {
            wp_schedule_single_event($when, 'wctbp_process_task', $args);
        }
    }

    public static function ensureRecoveryScheduled(): void
    {
        if (function_exists('as_schedule_recurring_action')) {
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('wctbp_recover', [], WCTBP_AS_GROUP)) {
                as_schedule_recurring_action(time() + self::LEASE_SECONDS, self::LEASE_SECONDS, 'wctbp_recover', [], WCTBP_AS_GROUP);
            }
            if (!function_exists('as_has_scheduled_action') || !as_has_scheduled_action('wctbp_reconcile', [], WCTBP_AS_GROUP)) {
                as_schedule_recurring_action(time() + 300, 300, 'wctbp_reconcile', [], WCTBP_AS_GROUP);
            }
            return;
        }
        if (!wp_next_scheduled('wctbp_recover')) {
            wp_schedule_single_event(time() + self::LEASE_SECONDS, 'wctbp_recover');
        }
        if (!wp_next_scheduled('wctbp_reconcile')) {
            wp_schedule_single_event(time() + 300, 'wctbp_reconcile');
        }
    }

    /** @return array{ok:bool, processed:int, failed:int, total:int, status:string} */
    public static function createTask(string $type, array $payload): array
    {
        global $wpdb;
        if ($type !== 'bulk') {
            return ['ok' => false, 'processed' => 0, 'failed' => 0, 'total' => 0, 'status' => 'failed'];
        }
        $pairs = is_array($payload['pairs'] ?? null) ? $payload['pairs'] : [];
        $destinations = is_array($payload['destination_ids'] ?? null) ? $payload['destination_ids'] : [];
        $operation = (string) ($payload['operation'] ?? 'sync');
        if (!$pairs || !$destinations || !in_array($operation, ['sync', 'unpublish', 'resync'], true)) {
            return ['ok' => false, 'processed' => 0, 'failed' => 0, 'total' => 0, 'status' => 'failed'];
        }
        $total = count($pairs) * count($destinations);
        if ($total > 5000) {
            return ['ok' => false, 'processed' => 0, 'failed' => 0, 'total' => $total, 'status' => 'failed'];
        }
        $now = Plugin::nowUtc();
        $inserted = $wpdb->insert(Plugin::table('tasks'), [
            'type' => $type,
            'status' => 'pending',
            'payload_json' => (string) wp_json_encode([
                'pairs' => array_values($pairs),
                'destination_ids' => array_values($destinations),
                'operation' => $operation,
                'template_id' => max(0, (int) ($payload['template_id'] ?? 0)),
            ], JSON_UNESCAPED_UNICODE),
            'cursor' => 0,
            'total' => $total,
            'processed' => 0,
            'failed' => 0,
            'last_error' => null,
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%s', '%s']);
        if (!$inserted) {
            return ['ok' => false, 'processed' => 0, 'failed' => 0, 'total' => $total, 'status' => 'failed'];
        }
        $id = (int) $wpdb->insert_id;
        /* translators: %d: number of operations in the bulk task. */
        Events::log('task_created', 'info', sprintf(__('وظیفه گروهی با %d عملیات ساخته شد.', 'woo-telegram-bale-publisher'), $total), [
            'task_id' => $id,
            'operation' => $operation,
        ]);
        self::scheduleTask($id, 1);
        return ['ok' => true, 'processed' => 0, 'failed' => 0, 'total' => $total, 'status' => 'pending', 'id' => $id];
    }

    public static function processTask(int $id): void
    {
        global $wpdb;
        if ($id < 1) {
            return;
        }
        $table = Plugin::table('tasks');
        $lockName = 'wctbp_task_' . $id;
        if (!self::acquireLock($lockName, 0)) {
            return;
        }
        try {
            $now = Plugin::nowUtc();
            $claimed = $wpdb->query($wpdb->prepare(
                "UPDATE {$table} SET status = 'running', updated_at = %s WHERE id = %d AND status = 'pending'",
                $now,
                $id
            ));
            if ($claimed !== 1) {
                return;
            }
            $task = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
            if (!$task) {
                return;
            }
            $payload = json_decode((string) $task->payload_json, true);
            $payload = is_array($payload) ? $payload : [];
            $pairs = is_array($payload['pairs'] ?? null) ? $payload['pairs'] : [];
            $destinations = array_values(array_filter(array_map('intval', (array) ($payload['destination_ids'] ?? []))));
            $operation = (string) ($payload['operation'] ?? 'sync');
            $templateId = max(0, (int) ($payload['template_id'] ?? 0));
            $destCount = count($destinations);
            $total = (int) $task->total;
            $cursor = (int) $task->cursor;
            $processed = (int) $task->processed;
            $failed = (int) $task->failed;
            $lastError = '';

            if ($destCount < 1 || !$pairs) {
                $wpdb->update($table, [
                    'status' => 'failed',
                    'last_error' => __('داده‌های وظیفه نامعتبر است.', 'woo-telegram-bale-publisher'),
                    'updated_at' => Plugin::nowUtc(),
                ], ['id' => $id], ['%s', '%s', '%s'], ['%d']);
                return;
            }

            $chunk = 0;
            while ($cursor < $total && $chunk < self::TASK_CHUNK) {
                $pairIndex = intdiv($cursor, $destCount);
                $destIndex = $cursor % $destCount;
                $pair = is_array($pairs[$pairIndex] ?? null) ? $pairs[$pairIndex] : [];
                $productId = (int) ($pair['product_id'] ?? 0);
                $variationId = max(0, (int) ($pair['variation_id'] ?? 0));
                $destinationId = (int) ($destinations[$destIndex] ?? 0);
                $ok = false;
                $error = '';
                try {
                    if ($productId > 0 && $destinationId > 0) {
                        $result = match ($operation) {
                            'unpublish' => Publisher::unpublish($productId, $variationId, $destinationId, false, true, 'bulk_task'),
                            'resync' => Publisher::resync($productId, $variationId, $destinationId, $templateId),
                            default => Publisher::sync($productId, $variationId, $destinationId, 'bulk_task', $templateId, true),
                        };
                        $ok = !empty($result['ok']);
                        $error = (string) ($result['error'] ?? '');
                    } else {
                        $error = __('شناسه محصول یا مقصد نامعتبر است.', 'woo-telegram-bale-publisher');
                    }
                } catch (\Throwable $throwable) {
                    $ok = false;
                    $error = Crypto::redact($throwable->getMessage());
                }
                $processed++;
                if (!$ok) {
                    $failed++;
                    $lastError = Crypto::redact($error);
                }
                $cursor++;
                $chunk++;
            }

            $finished = $cursor >= $total;
            $wpdb->update($table, [
                'status' => $finished ? 'completed' : 'pending',
                'cursor' => $cursor,
                'processed' => $processed,
                'failed' => $failed,
                'last_error' => $lastError !== '' ? $lastError : ($finished ? null : $task->last_error),
                'updated_at' => Plugin::nowUtc(),
            ], ['id' => $id], ['%s', '%d', '%d', '%d', '%s', '%s'], ['%d']);
            if ($finished) {
                Events::log('task_completed', $failed > 0 ? 'warning' : 'info', sprintf(
                    /* translators: 1: processed items, 2: failed items, 3: total items. */
                    __('وظیفه گروهی پایان یافت: %1$d پردازش، %2$d ناموفق از %3$d.', 'woo-telegram-bale-publisher'),
                    $processed,
                    $failed,
                    $total
                ), ['task_id' => $id]);
            } else {
                self::scheduleTask($id, 2);
            }
        } finally {
            self::releaseLock($lockName);
        }
    }

    /**
     * Claims and executes exactly one job. A second worker cannot claim it.
     */
    public static function processJob(int $id): void
    {
        global $wpdb;
        if ($id < 1) {
            return;
        }
        $table = Plugin::table('jobs');
        $jobLock = 'wctbp_job_' . $id;
        if (!self::acquireLock($jobLock, self::LOCK_TIMEOUT)) {
            return;
        }
        try {
            $pre = $wpdb->get_row($wpdb->prepare(
                "SELECT id, destination_id, status FROM {$table} WHERE id = %d",
                $id
            ));
            if (!$pre || (string) $pre->status !== 'pending') {
                return;
            }
            $destinationId = (int) $pre->destination_id;
            $destLock = $destinationId > 0 ? 'wctbp_dest_' . $destinationId : '';
            $destLocked = false;
            if ($destLock !== '') {
                $destTimeout = (int) apply_filters('wctbp_destination_lock_timeout', 10, $destinationId);
                if (!self::acquireLock($destLock, max(0, $destTimeout))) {
                    // Destination is busy: leave the job pending (no attempt
                    // consumed) and retry shortly instead of calling the API.
                    self::scheduleJob($id, 3);
                    return;
                }
                $destLocked = true;
            }
            try {
                $now = Plugin::nowUtc();
                $leaseUntil = gmdate('Y-m-d H:i:s', time() + self::LEASE_SECONDS);
                $owner = self::ownerId();
                $claimed = $wpdb->query($wpdb->prepare(
                    "UPDATE {$table}
                     SET status = 'running', attempts = attempts + 1, lease_owner = %s, lease_expires_at = %s, updated_at = %s
                     WHERE id = %d AND status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s)",
                    $owner,
                    $leaseUntil,
                    $now,
                    $id,
                    $now
                ));
                if ($claimed !== 1) {
                    return;
                }
                $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
                if (!$job) {
                    return;
                }
                // Re-read after locks so a just-deleted/deactivated destination
                // is never delivered to.
                $destination = Destinations::get((int) $job->destination_id);
                if (!$destination) {
                    self::applyResult($job, [
                        'ok' => false,
                        'ambiguous' => false,
                        'retryable' => false,
                        'definitive' => true,
                        'result_code' => 'destination_missing',
                        'error' => __('مقصد حذف شده است.', 'woo-telegram-bale-publisher'),
                        'skip_state' => true,
                    ]);
                    return;
                }
                $operation = (string) $job->operation === 'delete' ? 'unpublish' : (string) $job->operation;
                if ($operation !== 'unpublish' && (int) $destination->is_active !== 1) {
                    self::applyResult($job, [
                        'ok' => false,
                        'ambiguous' => false,
                        'retryable' => false,
                        'definitive' => true,
                        'result_code' => 'destination_inactive',
                        'error' => __('مقصد غیرفعال است؛ ارسال انجام نشد.', 'woo-telegram-bale-publisher'),
                        'skip_state' => true,
                    ]);
                    return;
                }
                $delay = self::rateLimitDelay($destination);
                if ($delay > 0) {
                    self::deferJob($job, $delay);
                    return;
                }
                try {
                    $result = Publisher::deliverJob($job);
                } catch (\Throwable $error) {
                    $result = [
                        'ok' => false,
                        'ambiguous' => true,
                        'retryable' => false,
                        'definitive' => false,
                        'result_code' => 'unexpected_exception',
                        'error' => Crypto::redact($error->getMessage()),
                    ];
                }
                self::applyResult($job, $result);
            } finally {
                if ($destLocked) {
                    self::releaseLock($destLock);
                }
            }
        } finally {
            self::releaseLock($jobLock);
        }
    }

    /** @param array<string, mixed> $result */
    private static function applyResult(object $job, array $result): void
    {
        global $wpdb;
        $table = Plugin::table('jobs');
        $now = Plugin::nowUtc();
        $jobId = (int) $job->id;
        $destinationId = (int) $job->destination_id;
        $productId = (int) $job->product_id;
        $variationId = (int) $job->variation_id;
        $resultCode = sanitize_key((string) ($result['result_code'] ?? ''));
        $error = isset($result['error']) ? Crypto::redact((string) $result['error']) : '';
        $eventContext = [
            'destination_id' => $destinationId,
            'job_id' => $jobId,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'result_code' => $resultCode,
            'operation_id' => (string) ($job->operation_id ?? ''),
        ];

        if (!empty($result['ok'])) {
            $wpdb->update(
                $table,
                [
                    'status' => 'success',
                    'result_code' => $resultCode !== '' ? $resultCode : 'ok',
                    'external_id' => substr((string) ($result['external_id'] ?? ''), 0, 190),
                    'last_error' => null,
                    'next_attempt_at' => null,
                    'active_dedupe_key' => null,
                    'lease_owner' => '',
                    'lease_expires_at' => null,
                    'updated_at' => $now,
                ],
                ['id' => $jobId],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
            $patch = isset($result['state_patch']) && is_array($result['state_patch']) ? $result['state_patch'] : [];
            if ($patch && $productId > 0) {
                if (array_key_exists('last_error', $patch) && $patch['last_error'] !== null) {
                    $patch['last_error'] = Crypto::redact((string) $patch['last_error']);
                }
                States::upsert($destinationId, $productId, $variationId, $patch);
            }
            /* translators: %s: human-readable result label returned by the provider. */
            Events::log('job_success', 'info', sprintf(__('کار صف با نتیجه %s انجام شد.', 'woo-telegram-bale-publisher'), Admin::resultCodeLabel($resultCode !== '' ? $resultCode : 'ok')), $eventContext);
            Schedules::syncFromJob($jobId, 'success', $resultCode !== '' ? $resultCode : 'ok', '');

            // If the product changed while the request was in flight, queue one follow-up sync.
            if (
                in_array((string) $job->operation, ['publish', 'edit', 'resync'], true)
                && isset($patch['state'])
                && $patch['state'] === 'published'
                && $productId > 0
            ) {
                $sentFingerprint = (string) ($result['fingerprint'] ?? '');
                if ($sentFingerprint !== '') {
                    $current = Publisher::render($productId, $variationId, $destinationId, (int) $job->template_id);
                    if (!empty($current['ok']) && (string) $current['fingerprint'] !== $sentFingerprint) {
                        $stateNow = States::get($destinationId, $productId, $variationId);
                        if (!$stateNow || (int) $stateNow->paused === 0) {
                            Publisher::sync($productId, $variationId, $destinationId, 'changed_during_send', (int) $job->template_id, false);
                        }
                    }
                }
            }
            return;
        }

        $ambiguous = !empty($result['ambiguous']);
        $attempts = (int) $job->attempts;
        $maxAttempts = max(1, (int) $job->max_attempts);
        if (!$ambiguous && !empty($result['retryable']) && $attempts < $maxAttempts) {
            $backoff = array_values(array_map('intval', (array) apply_filters('wctbp_retry_backoff', [60, 300, 900], $job)));
            if (!$backoff) {
                $backoff = [60];
            }
            $index = min(max(0, $attempts - 1), count($backoff) - 1);
            $retryAfter = (int) ($result['retry_after'] ?? 0);
            $delay = $retryAfter > 0 ? $retryAfter : $backoff[$index];
            $delay = max(1, min(3600, $delay));
            $next = gmdate('Y-m-d H:i:s', time() + $delay);
            $wpdb->update(
                $table,
                [
                    'status' => 'pending',
                    'result_code' => $resultCode !== '' ? $resultCode : 'retry',
                    'last_error' => $error,
                    'next_attempt_at' => $next,
                    'lease_owner' => '',
                    'lease_expires_at' => null,
                    'updated_at' => $now,
                ],
                ['id' => $jobId],
                ['%s', '%s', '%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
            /* translators: 1: retry delay in seconds, 2: error code or message. */
            $retryPatch = isset($result['state_patch']) && is_array($result['state_patch']) ? $result['state_patch'] : [];
            if ($retryPatch && $productId > 0) {
                if (isset($retryPatch['state']) && !in_array((string) $retryPatch['state'], States::STATES, true)) {
                    unset($retryPatch['state']);
                }
                if (array_key_exists('last_error', $retryPatch) && $retryPatch['last_error'] !== null) {
                    $retryPatch['last_error'] = Crypto::redact((string) $retryPatch['last_error']);
                }
                if ($retryPatch) {
                    States::upsert($destinationId, $productId, $variationId, $retryPatch);
                }
            }
            /* translators: 1: retry delay in seconds, 2: sanitized error message. */
            Events::log('job_retry', 'warning', sprintf(__('تلاش مجدد کنترل‌شده پس از %1$d ثانیه: %2$s', 'woo-telegram-bale-publisher'), $delay, $error), $eventContext);
            self::scheduleJob($jobId, $delay);
            return;
        }

        $needsAction = !empty($result['needs_action'])
            || (isset($result['state_patch']['state']) && (string) $result['state_patch']['state'] === 'needs_action');
        $final = $ambiguous ? 'unknown' : ($needsAction ? 'needs_review' : 'failed');
        $wpdb->update(
            $table,
            [
                'status' => $final,
                'result_code' => $resultCode !== '' ? $resultCode : ($needsAction ? 'needs_action' : $final),
                'last_error' => $error,
                'next_attempt_at' => null,
                'active_dedupe_key' => null,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'updated_at' => $now,
            ],
            ['id' => $jobId],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s'],
            ['%d']
        );
        if ($productId > 0 && empty($result['skip_state'])) {
            $patch = isset($result['state_patch']) && is_array($result['state_patch']) ? $result['state_patch'] : [];
            if (!$patch) {
                $patch = ['state' => $needsAction ? 'needs_action' : $final];
            }
            if (!isset($patch['state']) || !in_array((string) $patch['state'], States::STATES, true)) {
                $patch['state'] = $needsAction ? 'needs_action' : $final;
            }
            if (!array_key_exists('last_error', $patch)) {
                $patch['last_error'] = $error;
            } elseif ($patch['last_error'] !== null) {
                $patch['last_error'] = Crypto::redact((string) $patch['last_error']);
            }
            States::upsert($destinationId, $productId, $variationId, $patch);
        }
        $eventName = $needsAction ? 'job_needs_action' : ($ambiguous ? 'job_unknown' : 'job_failed');
        $eventMessage = $needsAction
            ? __('نیازمند اقدام دستی مدیر: پیام قبلی حفظ شد و همگام‌سازی خودکار متوقف است: ', 'woo-telegram-bale-publisher') . $error
            : ($ambiguous
                ? __('نتیجه کار نامشخص است؛ ارسال مجدد خودکار انجام نمی‌شود: ', 'woo-telegram-bale-publisher')
                : __('کار صف ناموفق بود: ', 'woo-telegram-bale-publisher')) . $error;
        Events::log($eventName, 'error', $eventMessage, $eventContext);
        Schedules::syncFromJob($jobId, $final, $resultCode !== '' ? $resultCode : ($needsAction ? 'needs_action' : $final), $error);
        if ($needsAction) {
            do_action('wctbp_needs_action', (int) $job->destination_id, $productId, $variationId, $error, $eventContext);
        }
    }

    private static function deferJob(object $job, int $delay): void
    {
        global $wpdb;
        $delay = max(1, $delay);
        $now = Plugin::nowUtc();
        $wpdb->update(
            Plugin::table('jobs'),
            [
                'status' => 'pending',
                'attempts' => max(0, (int) $job->attempts - 1),
                'result_code' => 'rate_deferred',
                'next_attempt_at' => gmdate('Y-m-d H:i:s', time() + $delay),
                'lease_owner' => '',
                'lease_expires_at' => null,
                'updated_at' => $now,
            ],
            ['id' => (int) $job->id],
            ['%s', '%d', '%s', '%s', '%s', '%s', '%s'],
            ['%d']
        );
        self::scheduleJob((int) $job->id, $delay);
    }

    /**
     * Cancels pending publish/edit/resync jobs for one product/variation and
     * destination. Used when a pair is paused or leaves publish status so a
     * stale queued sync can never deliver after pause/restore.
     */
    public static function cancelPendingSync(int $destinationId, int $productId, int $variationId, string $reason = 'paused'): int
    {
        global $wpdb;
        if ($destinationId < 1 || $productId < 1) {
            return 0;
        }
        $table = Plugin::table('jobs');
        $now = Plugin::nowUtc();
        $updated = $wpdb->query($wpdb->prepare(
            "UPDATE {$table}
             SET status = 'canceled', result_code = %s, active_dedupe_key = NULL,
                 next_attempt_at = NULL, updated_at = %s
             WHERE destination_id = %d AND product_id = %d AND variation_id = %d
               AND status = 'pending' AND operation IN ('publish','edit','resync')",
            substr(sanitize_key($reason), 0, 60),
            $now,
            $destinationId,
            $productId,
            $variationId
        ));
        return (int) $updated;
    }

    /** @return int Seconds to wait before the next send to this destination (0 = allowed). */
    private static function rateLimitDelay(object $destination): int
    {
        global $wpdb;
        $provider = Providers::get((string) $destination->provider);
        $limits = $provider ? $provider->rateLimits() : ['min_interval_ms' => 1000, 'max_per_minute' => 20];
        $limits = (array) apply_filters('wctbp_rate_limits', $limits, (string) $destination->provider, (int) $destination->id);
        $minInterval = max(0, (int) ($limits['min_interval_ms'] ?? 0));
        $maxPerMinute = max(1, (int) ($limits['max_per_minute'] ?? 60));
        $table = Plugin::table('jobs');
        $nowTs = time();
        $delay = 0;

        $last = (string) $wpdb->get_var($wpdb->prepare(
            "SELECT updated_at FROM {$table}
             WHERE destination_id = %d AND status = 'success' AND operation IN ('publish','edit','resync','unpublish')
             ORDER BY updated_at DESC, id DESC LIMIT 1",
            (int) $destination->id
        ));
        if ($last !== '') {
            $lastTs = strtotime($last . ' UTC');
            if ($lastTs) {
                $ageMs = max(0, ($nowTs - $lastTs) * 1000);
                if ($ageMs < $minInterval) {
                    $delay = max($delay, (int) ceil(($minInterval - $ageMs) / 1000));
                }
            }
        }
        $since = gmdate('Y-m-d H:i:s', $nowTs - 60);
        $rows = $wpdb->get_col($wpdb->prepare(
            "SELECT updated_at FROM {$table}
             WHERE destination_id = %d AND status = 'success' AND updated_at >= %s
               AND operation IN ('publish','edit','resync','unpublish')
             ORDER BY updated_at ASC, id ASC",
            (int) $destination->id,
            $since
        ));
        if (is_array($rows) && count($rows) >= $maxPerMinute) {
            $oldestTs = strtotime((string) $rows[0] . ' UTC');
            if ($oldestTs) {
                $wait = 61 - ($nowTs - $oldestTs);
                if ($wait > 0) {
                    $delay = max($delay, (int) $wait);
                }
            }
        }
        return max(0, $delay);
    }

    /**
     * Recovery sweep: expired running leases become unknown (never resent),
     * due pending jobs are re-scheduled, stale running tasks return to pending.
     */
    public static function recover(): void
    {
        global $wpdb;
        $now = Plugin::nowUtc();
        $jobs = Plugin::table('jobs');
        $tasks = Plugin::table('tasks');

        $expired = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$jobs} WHERE status = 'running' AND lease_expires_at IS NOT NULL AND lease_expires_at < %s ORDER BY id ASC LIMIT 50",
            $now
        )) ?: [];
        foreach ($expired as $job) {
            $jobId = (int) $job->id;
            $jobLock = 'wctbp_job_' . $jobId;
            // A live worker holds the job lock for its whole execution. Never
            // classify a still-running worker's job as expired.
            if (!self::acquireLock($jobLock, 0)) {
                continue;
            }
            try {
                $message = __('اجرای کار پیش از پایان مهلت Lease قطع شد؛ نتیجه نامشخص است و ارسال مجدد خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher');
                $updated = $wpdb->update(
                    $jobs,
                    [
                        'status' => 'unknown',
                        'result_code' => 'lease_expired',
                        'last_error' => $message,
                        'next_attempt_at' => null,
                        'active_dedupe_key' => null,
                        'lease_owner' => '',
                        'lease_expires_at' => null,
                        'updated_at' => $now,
                    ],
                    ['id' => $jobId, 'status' => 'running'],
                    ['%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s'],
                    ['%d', '%s']
                );
                if ($updated !== 1) {
                    continue;
                }
                $productId = (int) $job->product_id;
                if ($productId > 0) {
                    $patch = ['state' => 'unknown', 'last_error' => $message];
                    if ((string) $job->operation === 'unpublish') {
                        $patch = ['state' => 'unknown', 'last_error' => $message];
                    }
                    States::upsert((int) $job->destination_id, $productId, (int) $job->variation_id, $patch);
                }
                Events::log('job_lease_expired', 'warning', $message, [
                    'destination_id' => (int) $job->destination_id,
                    'job_id' => $jobId,
                    'product_id' => $productId,
                    'variation_id' => (int) $job->variation_id,
                    'operation_id' => (string) ($job->operation_id ?? ''),
                ]);
                Schedules::syncFromJob($jobId, 'unknown', 'lease_expired', $message);
            } finally {
                self::releaseLock($jobLock);
            }
        }

        $due = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$jobs} WHERE status = 'pending' AND (next_attempt_at IS NULL OR next_attempt_at <= %s) ORDER BY id ASC LIMIT 50",
            $now
        )) ?: [];
        foreach ($due as $dueId) {
            self::scheduleJob((int) $dueId, 1);
        }

        $stale = gmdate('Y-m-d H:i:s', time() - 600);
        $staleTasks = $wpdb->get_col($wpdb->prepare(
            "SELECT id FROM {$tasks} WHERE status = 'running' AND updated_at < %s ORDER BY id ASC LIMIT 20",
            $stale
        )) ?: [];
        foreach ($staleTasks as $taskId) {
            $taskLock = 'wctbp_task_' . (int) $taskId;
            if (!self::acquireLock($taskLock, 0)) {
                continue;
            }
            try {
                $wpdb->update(
                    $tasks,
                    ['status' => 'pending', 'updated_at' => $now],
                    ['id' => (int) $taskId, 'status' => 'running'],
                    ['%s', '%s'],
                    ['%d', '%s']
                );
                self::scheduleTask((int) $taskId, 2);
            } finally {
                self::releaseLock($taskLock);
            }
        }

        if (!function_exists('as_schedule_recurring_action')) {
            if (!wp_next_scheduled('wctbp_recover')) {
                wp_schedule_single_event(time() + self::LEASE_SECONDS, 'wctbp_recover');
            }
            if (!wp_next_scheduled('wctbp_reconcile')) {
                wp_schedule_single_event(time() + 300, 'wctbp_reconcile');
            }
        }

        // Stale schedule workers become failed (never auto-retried).
        Schedules::recoverStale(600);
    }

    public static function acquireLock(string $name, int $timeout = 5): bool
    {
        global $wpdb;
        $name = substr(preg_replace('/[^a-z0-9_]/i', '_', $name) ?? $name, 0, 64);
        $result = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $name, max(0, $timeout)));
        return (string) $result === '1';
    }

    public static function releaseLock(string $name): void
    {
        global $wpdb;
        $name = substr(preg_replace('/[^a-z0-9_]/i', '_', $name) ?? $name, 0, 64);
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
    }

    private static function ownerId(): string
    {
        static $owner = '';
        if ($owner === '') {
            $owner = 'w' . getmypid() . '_' . substr(md5(uniqid('wctbp', true)), 0, 24);
        }
        return $owner;
    }

    /** @return array<string, int> */
    public static function countsByStatus(): array
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT status, COUNT(*) AS total FROM ' . Plugin::table('jobs') . ' GROUP BY status') ?: [];
        $out = [];
        foreach ($rows as $row) {
            $out[(string) $row->status] = (int) $row->total;
        }
        return $out;
    }
}
