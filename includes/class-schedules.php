<?php
/**
 * Independent Telegram/Bale publication schedules.
 *
 * Schedules are stored in their own table with UTC run times and executed
 * through the existing Action Scheduler / WP-Cron group and the existing job
 * queue (no parallel delivery engine). At run time the product and
 * destination are validated again and the message is rendered fresh from the
 * current WooCommerce data. Ambiguous API outcomes are never auto-retried.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Schedules
{
    public const HOOK = 'wctbp_run_schedule';
    public const ACTIVE_STATUSES = ['scheduled', 'running', 'queued'];
    public const STATUSES = ['scheduled', 'running', 'queued', 'success', 'failed', 'canceled', 'unknown', 'needs_review', 'skipped'];
    public const MAX_BATCH = 500;
    public const LOCK_PREFIX = 'wctbp_schedule_';

    public static function registerHooks(): void
    {
        add_action(self::HOOK, [self::class, 'run'], 10, 1);
    }

    public static function table(): string
    {
        return Plugin::table('schedules');
    }

    public static function get(int $id): ?object
    {
        global $wpdb;
        if ($id < 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    public static function getByKey(string $key): ?object
    {
        global $wpdb;
        $key = trim($key);
        if ($key === '') {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE schedule_key = %s', $key));
        return $row ?: null;
    }

    public static function activeKey(int $destinationId, int $productId, int $variationId): string
    {
        return 'dest:' . $destinationId . ':prod:' . $productId . ':var:' . $variationId;
    }

    /**
     * Upcoming/active schedules ordered by their run time (Tehran input,
     * stored UTC).
     *
     * @return object[]
     */
    public static function upcoming(int $limit = 100): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE status IN ('scheduled','running','queued') ORDER BY run_at ASC, id ASC LIMIT %d",
            max(1, $limit)
        )) ?: [];
    }

    /**
     * Finished schedules (success/failed/canceled/unknown/needs_review/skipped).
     *
     * @return object[]
     */
    public static function recent(int $limit = 50): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . " WHERE status NOT IN ('scheduled','running','queued') ORDER BY updated_at DESC, id DESC LIMIT %d",
            max(1, $limit)
        )) ?: [];
    }

    /**
     * @return object[]
     */
    public static function forDestination(int $destinationId, int $limit = 100): array
    {
        global $wpdb;
        return $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE destination_id = %d ORDER BY run_at ASC, id ASC LIMIT %d',
            $destinationId,
            max(1, $limit)
        )) ?: [];
    }

    public static function countActive(): int
    {
        global $wpdb;
        $table = self::table();
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) {
            return 0;
        }
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table} WHERE status IN ('scheduled','running','queued')");
    }

    /**
     * Creates independent schedules for every selected product/variation ×
     * destination pair.
     *
     * @param array<string, mixed> $input pairs, destination_ids, date, time, template_id
     * @return array{ok:bool, created:int, ids:array<int,int>, errors:array<int,string>}
     */
    public static function create(array $input): array
    {
        $pairs = self::normalizePairs($input['pairs'] ?? []);
        $destinationIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($input['destination_ids'] ?? [])),
            static fn (int $id): bool => $id > 0
        )));
        $templateId = max(0, (int) ($input['template_id'] ?? 0));
        if (!$pairs) {
            return ['ok' => false, 'created' => 0, 'ids' => [], 'errors' => [__('حداقل یک محصول یا تنوع را برای زمان‌بندی انتخاب کنید.', 'woo-telegram-bale-publisher')]];
        }
        if (!$destinationIds) {
            return ['ok' => false, 'created' => 0, 'ids' => [], 'errors' => [__('حداقل یک کانال تلگرام یا بله را برای زمان‌بندی انتخاب کنید.', 'woo-telegram-bale-publisher')]];
        }
        $total = count($pairs) * count($destinationIds);
        if ($total > self::MAX_BATCH) {
            return ['ok' => false, 'created' => 0, 'ids' => [], 'errors' => [sprintf(
                /* translators: %d: maximum schedules per submission. */
                __('حداکثر %d زمان‌بندی در هر بار مجاز است؛ تعداد انتخاب‌ها را کوچک‌تر کنید.', 'woo-telegram-bale-publisher'),
                self::MAX_BATCH
            )]];
        }
        $parsed = Dates::parseLocalToUtc((string) ($input['date'] ?? ''), (string) ($input['time'] ?? ''));
        if (empty($parsed['ok'])) {
            return ['ok' => false, 'created' => 0, 'ids' => [], 'errors' => [(string) ($parsed['error'] ?? __('تاریخ یا ساعت معتبر نیست.', 'woo-telegram-bale-publisher'))]];
        }
        $timestamp = (int) ($parsed['timestamp'] ?? 0);
        $runAtUtc = (string) ($parsed['utc'] ?? '');
        if ($timestamp <= time()) {
            return ['ok' => false, 'created' => 0, 'ids' => [], 'errors' => [__('زمان انتخاب‌شده گذشته است؛ تاریخ و ساعت آینده به وقت تهران وارد کنید.', 'woo-telegram-bale-publisher')]];
        }
        $template = null;
        if ($templateId > 0) {
            $template = Templates::get($templateId);
            if (!$template || (int) $template->is_active !== 1) {
                return ['ok' => false, 'created' => 0, 'ids' => [], 'errors' => [__('قالب انتخاب‌شده برای زمان‌بندی معتبر یا فعال نیست.', 'woo-telegram-bale-publisher')]];
            }
        }
        $created = 0;
        $ids = [];
        $errors = [];
        foreach ($destinationIds as $destinationId) {
            $destination = Destinations::get($destinationId);
            if (!$destination) {
                $errors[] = sprintf(
                    /* translators: %d: destination ID. */
                    __('کانال #%d پیدا نشد.', 'woo-telegram-bale-publisher'),
                    $destinationId
                );
                continue;
            }
            if ((int) $destination->is_active !== 1) {
                $errors[] = sprintf(
                    /* translators: %s: destination label. */
                    __('کانال «%s» غیرفعال است؛ در آن زمان‌بندی ساخته نشد.', 'woo-telegram-bale-publisher'),
                    (string) $destination->label
                );
                continue;
            }
            if ($template && (string) $template->provider !== '' && (string) $template->provider !== (string) $destination->provider) {
                $errors[] = sprintf(
                    /* translators: 1: template name, 2: destination label. */
                    __('قالب «%1$s» برای پیام‌رسان کانال «%2$s» مجاز نیست.', 'woo-telegram-bale-publisher'),
                    (string) $template->name,
                    (string) $destination->label
                );
                continue;
            }
            foreach ($pairs as [$productId, $variationId]) {
                $result = self::createOne($destination, $productId, $variationId, $templateId, $runAtUtc, $timestamp);
                if (!empty($result['ok'])) {
                    $created++;
                    $ids[] = (int) $result['id'];
                } else {
                    $errors[] = (string) ($result['error'] ?? __('ثبت زمان‌بندی ناموفق بود.', 'woo-telegram-bale-publisher'));
                }
            }
        }
        return [
            'ok' => $created > 0,
            'created' => $created,
            'ids' => $ids,
            'errors' => $errors,
        ];
    }

    /**
     * @return array{ok:bool, id?:int, error?:string}
     */
    private static function createOne(object $destination, int $productId, int $variationId, int $templateId, string $runAtUtc, int $timestamp): array
    {
        global $wpdb;
        $table = self::table();
        $activeKey = self::activeKey((int) $destination->id, $productId, $variationId);
        $existing = $wpdb->get_row($wpdb->prepare("SELECT id FROM {$table} WHERE active_key = %s LIMIT 1", $activeKey));
        if ($existing) {
            return ['ok' => false, 'error' => sprintf(
                /* translators: 1: product label, 2: destination label. */
                __('برای «%1$s» در کانال «%2$s» از قبل یک زمان‌بندی فعال وجود دارد؛ ابتدا آن را ویرایش یا لغو کنید.', 'woo-telegram-bale-publisher'),
                Admin::productLabel($productId, $variationId),
                (string) $destination->label
            )];
        }
        $key = 'sch_' . str_replace('-', '', wp_generate_uuid4());
        $now = Plugin::nowUtc();
        $suppress = $wpdb->suppress_errors(true);
        $inserted = $wpdb->insert($table, [
            'schedule_key' => $key,
            'destination_id' => (int) $destination->id,
            'provider' => (string) $destination->provider,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'template_id' => $templateId,
            'run_at' => $runAtUtc,
            'status' => 'scheduled',
            'active_key' => $activeKey,
            'job_id' => 0,
            'result_code' => '',
            'last_error' => null,
            'last_run_at' => null,
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s']);
        $wpdb->suppress_errors($suppress);
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ثبت زمان‌بندی ناموفق بود؛ ممکن است زمان‌بندی فعالی برای این محصول و کانال وجود داشته باشد.', 'woo-telegram-bale-publisher')];
        }
        $id = (int) $wpdb->insert_id;
        self::scheduleHook($id, $timestamp);
        Events::log('schedule_created', 'info', sprintf(
            /* translators: 1: product label, 2: destination label, 3: Tehran date/time. */
            __('زمان‌بندی انتشار برای «%1$s» در کانال «%2$s» ثبت شد: %3$s (به وقت تهران).', 'woo-telegram-bale-publisher'),
            Admin::productLabel($productId, $variationId),
            (string) $destination->label,
            Dates::formatUtc($runAtUtc)
        ), [
            'schedule_id' => $id,
            'schedule_key' => $key,
            'destination_id' => (int) $destination->id,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'provider' => (string) $destination->provider,
            'run_at' => $runAtUtc,
        ]);
        return ['ok' => true, 'id' => $id];
    }

    /**
     * Updates the run time/template of an editable schedule. Any pending job
     * created by the previous version of the schedule is canceled so it cannot
     * fire after the edit.
     *
     * @param array<string, mixed> $input date, time, template_id
     * @return array{ok:bool, error?:string}
     */
    public static function update(int $id, array $input): array
    {
        global $wpdb;
        $row = self::get($id);
        if (!$row) {
            return ['ok' => false, 'error' => __('زمان‌بندی موردنظر پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if (!self::isEditable($row)) {
            return ['ok' => false, 'error' => __('این زمان‌بندی در وضعیت فعلی قابل ویرایش نیست؛ فقط زمان‌بندی‌های در انتظار، در صف با کار در انتظار، یا ناموفق/ردشده قابل ویرایش‌اند.', 'woo-telegram-bale-publisher')];
        }
        $parsed = Dates::parseLocalToUtc((string) ($input['date'] ?? ''), (string) ($input['time'] ?? ''));
        if (empty($parsed['ok'])) {
            return ['ok' => false, 'error' => (string) ($parsed['error'] ?? __('تاریخ یا ساعت معتبر نیست.', 'woo-telegram-bale-publisher'))];
        }
        $timestamp = (int) ($parsed['timestamp'] ?? 0);
        if ($timestamp <= time()) {
            return ['ok' => false, 'error' => __('زمان انتخاب‌شده گذشته است؛ تاریخ و ساعت آینده به وقت تهران وارد کنید.', 'woo-telegram-bale-publisher')];
        }
        $templateId = array_key_exists('template_id', $input) ? max(0, (int) $input['template_id']) : (int) $row->template_id;
        if ($templateId > 0) {
            $template = Templates::get($templateId);
            if (!$template || (int) $template->is_active !== 1 || !in_array((string) $template->provider, ['', (string) $row->provider], true)) {
                return ['ok' => false, 'error' => __('قالب انتخاب‌شده برای این زمان‌بندی معتبر یا فعال نیست.', 'woo-telegram-bale-publisher')];
            }
        }
        $lock = self::LOCK_PREFIX . $id;
        if (!Queue::acquireLock($lock, 5)) {
            return ['ok' => false, 'error' => __('این زمان‌بندی در حال پردازش است؛ چند لحظه بعد دوباره تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $fresh = self::get($id);
            if (!$fresh || !self::isEditable($fresh)) {
                return ['ok' => false, 'error' => __('وضعیت این زمان‌بندی تغییر کرده و قابل ویرایش نیست.', 'woo-telegram-bale-publisher')];
            }
            if ((int) $fresh->job_id > 0) {
                $job = self::job((int) $fresh->job_id);
                if ($job && (string) $job->status === 'running') {
                    return ['ok' => false, 'error' => __('کار این زمان‌بندی در حال ارسال است و قابل ویرایش نیست.', 'woo-telegram-bale-publisher')];
                }
                if ($job && (string) $job->status === 'pending') {
                    self::cancelJobPending((int) $fresh->job_id, 'schedule_updated');
                }
            }
            self::unscheduleHook($id);
            $activeKey = self::activeKey((int) $fresh->destination_id, (int) $fresh->product_id, (int) $fresh->variation_id);
            $suppress = $wpdb->suppress_errors(true);
            $updated = $wpdb->update(
                self::table(),
                [
                    'run_at' => (string) $parsed['utc'],
                    'template_id' => $templateId,
                    'status' => 'scheduled',
                    'job_id' => 0,
                    'result_code' => '',
                    'last_error' => null,
                    'last_run_at' => null,
                    'active_key' => $activeKey,
                    'updated_at' => Plugin::nowUtc(),
                ],
                ['id' => $id],
                ['%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
            $wpdb->suppress_errors($suppress);
            if ($updated === false) {
                return ['ok' => false, 'error' => __('ذخیره زمان‌بندی ناموفق بود؛ ممکن است زمان‌بندی فعال دیگری برای این محصول و کانال وجود داشته باشد.', 'woo-telegram-bale-publisher')];
            }
            self::scheduleHook($id, $timestamp);
            Events::log('schedule_updated', 'info', sprintf(
                /* translators: %d: schedule ID. */
                __('زمان‌بندی #%d ویرایش شد و زمان اجرای جدید ثبت گردید.', 'woo-telegram-bale-publisher'),
                $id
            ), [
                'schedule_id' => $id,
                'destination_id' => (int) $fresh->destination_id,
                'product_id' => (int) $fresh->product_id,
                'variation_id' => (int) $fresh->variation_id,
                'run_at' => (string) $parsed['utc'],
            ]);
            return ['ok' => true];
        } finally {
            Queue::releaseLock($lock);
        }
    }

    /**
     * Cancels a schedule and its pending job (if any) so it can never fire.
     *
     * @return array{ok:bool, error?:string}
     */
    public static function cancel(int $id): array
    {
        global $wpdb;
        $row = self::get($id);
        if (!$row) {
            return ['ok' => false, 'error' => __('زمان‌بندی موردنظر پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if (!self::isCancelable($row)) {
            return ['ok' => false, 'error' => __('این زمان‌بندی قابل لغو نیست؛ فقط زمان‌بندی‌های در انتظار یا در صف با کار در انتظار قابل لغو هستند.', 'woo-telegram-bale-publisher')];
        }
        $lock = self::LOCK_PREFIX . $id;
        if (!Queue::acquireLock($lock, 5)) {
            return ['ok' => false, 'error' => __('این زمان‌بندی در حال پردازش است؛ چند لحظه بعد دوباره تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $fresh = self::get($id);
            if (!$fresh || !self::isCancelable($fresh)) {
                return ['ok' => false, 'error' => __('وضعیت این زمان‌بندی تغییر کرده و قابل لغو نیست.', 'woo-telegram-bale-publisher')];
            }
            if ((int) $fresh->job_id > 0) {
                $job = self::job((int) $fresh->job_id);
                if ($job && (string) $job->status === 'running') {
                    return ['ok' => false, 'error' => __('کار این زمان‌بندی در حال ارسال است و قابل لغو نیست؛ نتیجه را از صفحه صف عملیات پیگیری کنید.', 'woo-telegram-bale-publisher')];
                }
                if ($job && (string) $job->status === 'pending') {
                    self::cancelJobPending((int) $fresh->job_id, 'schedule_canceled');
                }
            }
            self::unscheduleHook($id);
            $wpdb->update(
                self::table(),
                [
                    'status' => 'canceled',
                    'active_key' => null,
                    'result_code' => 'schedule_canceled',
                    'updated_at' => Plugin::nowUtc(),
                ],
                ['id' => $id],
                ['%s', '%s', '%s', '%s'],
                ['%d']
            );
            Events::log('schedule_canceled', 'info', sprintf(
                /* translators: %d: schedule ID. */
                __('زمان‌بندی #%d لغو شد و کار در انتظار آن (در صورت وجود) لغو گردید.', 'woo-telegram-bale-publisher'),
                $id
            ), [
                'schedule_id' => $id,
                'destination_id' => (int) $fresh->destination_id,
                'product_id' => (int) $fresh->product_id,
                'variation_id' => (int) $fresh->variation_id,
            ]);
            return ['ok' => true];
        } finally {
            Queue::releaseLock($lock);
        }
    }

    /**
     * Converts a pending/failed schedule to an immediate publish through the
     * existing queue.
     *
     * @return array{ok:bool, job_id?:int, queued?:bool, error?:string}
     */
    public static function publishNow(int $id): array
    {
        global $wpdb;
        $row = self::get($id);
        if (!$row) {
            return ['ok' => false, 'error' => __('زمان‌بندی موردنظر پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if (!in_array((string) $row->status, ['scheduled', 'failed', 'skipped'], true)) {
            return ['ok' => false, 'error' => __('فقط زمان‌بندی‌های در انتظار یا ناموفق/ردشده قابل تبدیل به انتشار فوری هستند.', 'woo-telegram-bale-publisher')];
        }
        $lock = self::LOCK_PREFIX . $id;
        if (!Queue::acquireLock($lock, 5)) {
            return ['ok' => false, 'error' => __('این زمان‌بندی در حال پردازش است؛ چند لحظه بعد دوباره تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $fresh = self::get($id);
            if (!$fresh || !in_array((string) $fresh->status, ['scheduled', 'failed', 'skipped'], true)) {
                return ['ok' => false, 'error' => __('وضعیت این زمان‌بندی تغییر کرده است؛ صفحه را دوباره بارگذاری کنید.', 'woo-telegram-bale-publisher')];
            }
            $sync = Publisher::sync(
                (int) $fresh->product_id,
                (int) $fresh->variation_id,
                (int) $fresh->destination_id,
                'schedule_immediate',
                (int) $fresh->template_id,
                true
            );
            if (empty($sync['ok'])) {
                return ['ok' => false, 'error' => (string) ($sync['error'] ?? __('تبدیل به انتشار فوری ناموفق بود.', 'woo-telegram-bale-publisher'))];
            }
            self::unscheduleHook($id);
            $now = Plugin::nowUtc();
            $jobId = (int) ($sync['job_id'] ?? 0);
            if (!empty($sync['queued']) && $jobId > 0) {
                $status = 'queued';
                $resultCode = 'converted_to_immediate';
            } else {
                $status = 'success';
                $resultCode = (string) ($sync['reason'] ?? 'already_synced');
                $resultCode = $resultCode !== '' ? $resultCode : 'already_synced';
            }
            $wpdb->update(
                self::table(),
                [
                    'status' => $status,
                    'job_id' => $jobId,
                    'result_code' => substr(sanitize_key($resultCode), 0, 64),
                    'last_error' => null,
                    'active_key' => null,
                    'last_run_at' => $now,
                    'updated_at' => $now,
                ],
                ['id' => $id],
                ['%s', '%d', '%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
            Events::log('schedule_converted', 'info', sprintf(
                /* translators: 1: schedule ID, 2: job ID or zero. */
                __('زمان‌بندی #%1$d به انتشار فوری تبدیل شد (کار #%2$d).', 'woo-telegram-bale-publisher'),
                $id,
                $jobId
            ), [
                'schedule_id' => $id,
                'job_id' => $jobId,
                'destination_id' => (int) $fresh->destination_id,
                'product_id' => (int) $fresh->product_id,
                'variation_id' => (int) $fresh->variation_id,
            ]);
            return ['ok' => true, 'job_id' => $jobId, 'queued' => !empty($sync['queued'])];
        } finally {
            Queue::releaseLock($lock);
        }
    }

    /**
     * Executes one due schedule. Called by the Action Scheduler/WP-Cron hook
     * `wctbp_run_schedule` with the schedule row ID. Safe against duplicate
     * hook/worker runs through a lock plus a conditional status transition.
     *
     * @param mixed $id
     */
    public static function run($id): void
    {
        global $wpdb;
        $id = max(0, (int) $id);
        if ($id < 1) {
            return;
        }
        $lock = self::LOCK_PREFIX . $id;
        if (!Queue::acquireLock($lock, 0)) {
            // Another worker/hook invocation is already processing this schedule.
            return;
        }
        try {
            $row = self::get($id);
            if (!$row || (string) $row->status !== 'scheduled') {
                // Already canceled/edited/processed by a duplicate hook.
                return;
            }
            $runTimestamp = self::utcTimestamp((string) $row->run_at);
            if ($runTimestamp > time()) {
                // Fired early; keep the schedule pending for its exact time.
                self::scheduleHook($id, $runTimestamp);
                return;
            }
            $now = Plugin::nowUtc();
            $claimed = $wpdb->query($wpdb->prepare(
                'UPDATE ' . self::table() . " SET status = 'running', updated_at = %s WHERE id = %d AND status = 'scheduled' AND run_at = %s",
                $now,
                $id,
                (string) $row->run_at
            ));
            if ($claimed !== 1) {
                return;
            }
            $row = self::get($id);
            if (!$row) {
                return;
            }
            $destination = Destinations::get((int) $row->destination_id);
            if (!$destination) {
                self::fail($row, 'schedule_destination_unavailable', __('کانال زمان‌بندی‌شده حذف شده است؛ زمان‌بندی اجرا نشد و چیزی ارسال نشد.', 'woo-telegram-bale-publisher'));
                return;
            }
            if ((string) $row->provider !== '' && (string) $destination->provider !== (string) $row->provider) {
                self::fail($row, 'schedule_destination_unavailable', __('پیام‌رسان کانال زمان‌بندی‌شده تغییر کرده است؛ زمان‌بندی اجرا نشد.', 'woo-telegram-bale-publisher'));
                return;
            }
            if ((int) $destination->is_active !== 1) {
                self::fail($row, 'schedule_destination_unavailable', sprintf(
                    /* translators: %s: destination label. */
                    __('کانال «%s» غیرفعال است؛ زمان‌بندی اجرا نشد و چیزی ارسال نشد.', 'woo-telegram-bale-publisher'),
                    (string) $destination->label
                ));
                return;
            }
            if (!Destinations::tokenConfigured($destination)) {
                self::fail($row, 'token_unavailable', sprintf(
                    /* translators: %s: destination label. */
                    __('توکن کانال «%s» قابل رمزگشایی نیست؛ زمان‌بندی اجرا نشد و چیزی ارسال نشد.', 'woo-telegram-bale-publisher'),
                    (string) $destination->label
                ));
                return;
            }
            $product = Publisher::loadProduct((int) $row->product_id, (int) $row->variation_id);
            if (!$product) {
                self::fail($row, 'schedule_product_unavailable', __('محصول یا تنوع زمان‌بندی‌شده پیدا نشد یا حذف شده است؛ زمان‌بندی اجرا نشد و چیزی ارسال نشد.', 'woo-telegram-bale-publisher'));
                return;
            }
            if (!Publisher::isPublishableStatus($product)) {
                self::fail($row, 'schedule_product_unavailable', __('محصول در ووکامرس در وضعیت «منتشرشده» نیست؛ زمان‌بندی اجرا نشد و چیزی ارسال نشد.', 'woo-telegram-bale-publisher'));
                return;
            }
            $state = States::get((int) $row->destination_id, (int) $row->product_id, (int) $row->variation_id);
            if ($state && in_array((string) $state->state, ['unknown', 'needs_review', 'needs_action'], true)) {
                self::fail($row, 'schedule_ambiguous_state', __('وضعیت فعلی این محصول در کانال نیازمند بررسی یا اقدام دستی است؛ زمان‌بندی خودکار اجرا یا تکرار نشد.', 'woo-telegram-bale-publisher'));
                return;
            }
            try {
                // manual=false: respects paused/ambiguous states, uses the existing
                // queue dedupe key and never forces/cancels another pending sync
                // (no conflict with auto-publish or the Reconciler). The message
                // is rendered fresh now and again at delivery time.
                $result = Publisher::sync(
                    (int) $row->product_id,
                    (int) $row->variation_id,
                    (int) $row->destination_id,
                    'scheduled',
                    (int) $row->template_id,
                    false
                );
            } catch (\Throwable $throwable) {
                $result = ['ok' => false, 'error' => Crypto::redact($throwable->getMessage())];
            }
            if (empty($result['ok'])) {
                self::fail($row, 'schedule_failed', (string) ($result['error'] ?? __('اجرای زمان‌بندی ناموفق بود.', 'woo-telegram-bale-publisher')));
                return;
            }
            if (!empty($result['queued']) && (int) ($result['job_id'] ?? 0) > 0) {
                $jobId = (int) $result['job_id'];
                $updated = $wpdb->update(
                    self::table(),
                    [
                        'status' => 'queued',
                        'job_id' => $jobId,
                        'result_code' => 'schedule_triggered',
                        'last_error' => null,
                        'active_key' => null,
                        'last_run_at' => $now,
                        'updated_at' => $now,
                    ],
                    ['id' => $id, 'status' => 'running'],
                    ['%s', '%d', '%s', '%s', '%s', '%s', '%s'],
                    ['%d', '%s']
                );
                if ((int) $updated === 0) {
                    $current = self::get($id);
                    if ($current && (string) $current->status === 'canceled') {
                        self::cancelJobPending($jobId, 'schedule_canceled');
                    }
                    return;
                }
                Events::log('schedule_triggered', 'info', sprintf(
                    /* translators: 1: schedule ID, 2: product label, 3: job ID. */
                    __('زمان‌بندی #%1$d برای «%2$s» اجرا شد و کار #%3$d در صف ارسال قرار گرفت.', 'woo-telegram-bale-publisher'),
                    $id,
                    Admin::productLabel((int) $row->product_id, (int) $row->variation_id),
                    $jobId
                ), [
                    'schedule_id' => $id,
                    'job_id' => $jobId,
                    'destination_id' => (int) $row->destination_id,
                    'product_id' => (int) $row->product_id,
                    'variation_id' => (int) $row->variation_id,
                ]);
                return;
            }
            $reason = (string) ($result['reason'] ?? 'already_synced');
            $reason = $reason !== '' ? $reason : 'already_synced';
            if ($reason === 'already_synced') {
                $wpdb->update(
                    self::table(),
                    [
                        'status' => 'success',
                        'result_code' => 'already_synced',
                        'last_error' => null,
                        'active_key' => null,
                        'last_run_at' => $now,
                        'updated_at' => $now,
                    ],
                    ['id' => $id, 'status' => 'running'],
                    ['%s', '%s', '%s', '%s', '%s', '%s'],
                    ['%d', '%s']
                );
                Events::log('schedule_triggered', 'info', sprintf(
                    /* translators: 1: schedule ID, 2: product label. */
                    __('زمان‌بندی #%1$d برای «%2$s» بررسی شد؛ پیام از قبل همگام بود و ارسال تازه‌ای لازم نبود.', 'woo-telegram-bale-publisher'),
                    $id,
                    Admin::productLabel((int) $row->product_id, (int) $row->variation_id)
                ), [
                    'schedule_id' => $id,
                    'destination_id' => (int) $row->destination_id,
                    'product_id' => (int) $row->product_id,
                    'variation_id' => (int) $row->variation_id,
                ]);
                return;
            }
            $message = self::skipReasonMessage($reason);
            $wpdb->update(
                self::table(),
                [
                    'status' => 'skipped',
                    'result_code' => substr(sanitize_key($reason), 0, 64),
                    'last_error' => Crypto::redact($message),
                    'active_key' => null,
                    'last_run_at' => $now,
                    'updated_at' => $now,
                ],
                ['id' => $id, 'status' => 'running'],
                ['%s', '%s', '%s', '%s', '%s', '%s'],
                ['%d', '%s']
            );
            Events::log('schedule_skipped', 'warning', $message, [
                'schedule_id' => $id,
                'destination_id' => (int) $row->destination_id,
                'product_id' => (int) $row->product_id,
                'variation_id' => (int) $row->variation_id,
            ]);
        } finally {
            Queue::releaseLock($lock);
        }
    }

    public static function skipReasonMessage(string $reason): string
    {
        if ($reason === 'paused') {
            return __('همگام‌سازی خودکار این محصول در کانال متوقف (Pause) است؛ زمان‌بندی اجرا نشد و چیزی ارسال نشد.', 'woo-telegram-bale-publisher');
        }
        if (in_array($reason, ['unknown', 'needs_review', 'needs_action'], true)) {
            return __('وضعیت فعلی این محصول در کانال نیازمند بررسی یا اقدام دستی است؛ زمان‌بندی خودکار اجرا یا تکرار نشد.', 'woo-telegram-bale-publisher');
        }
        $label = Admin::resultCodeLabel($reason);
        return sprintf(
            /* translators: %s: readable reason. */
            __('زمان‌بندی اجرا نشد و چیزی ارسال نشد: %s', 'woo-telegram-bale-publisher'),
            $label
        );
    }

    /**
     * Records a terminal/active failure for a claimed schedule.
     */
    private static function fail(object $row, string $code, string $message): void
    {
        global $wpdb;
        $now = Plugin::nowUtc();
        $message = Crypto::redact($message);
        $updated = $wpdb->update(
            self::table(),
            [
                'status' => 'failed',
                'result_code' => substr(sanitize_key($code), 0, 64),
                'last_error' => $message,
                'active_key' => null,
                'last_run_at' => $now,
                'updated_at' => $now,
            ],
            ['id' => (int) $row->id, 'status' => 'running'],
            ['%s', '%s', '%s', '%s', '%s', '%s'],
            ['%d', '%s']
        );
        if ((int) $updated === 1) {
            Events::log('schedule_failed', 'error', sprintf(
                /* translators: 1: schedule ID, 2: readable error. */
                __('زمان‌بندی #%1$d اجرا نشد: %2$s', 'woo-telegram-bale-publisher'),
                (int) $row->id,
                $message
            ), [
                'schedule_id' => (int) $row->id,
                'destination_id' => (int) $row->destination_id,
                'product_id' => (int) $row->product_id,
                'variation_id' => (int) $row->variation_id,
                'result_code' => substr(sanitize_key($code), 0, 64),
            ]);
        }
    }

    /**
     * Keeps a schedule row in sync with the queue job it created. Called by
     * Queue::applyResult() and Queue cancellation handlers.
     */
    public static function syncFromJob(int $jobId, string $jobStatus, string $resultCode = '', string $error = ''): void
    {
        global $wpdb;
        if ($jobId < 1) {
            return;
        }
        $map = [
            'pending' => 'queued',
            'running' => 'running',
            'success' => 'success',
            'failed' => 'failed',
            'unknown' => 'unknown',
            'needs_review' => 'needs_review',
            'canceled' => 'canceled',
        ];
        if (!isset($map[$jobStatus])) {
            return;
        }
        $table = self::table();
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) {
            return;
        }
        $newStatus = $map[$jobStatus];
        $newCode = $resultCode !== '' ? substr(sanitize_key($resultCode), 0, 64) : '';
        $error = $error !== '' ? Crypto::redact($error) : '';
        $set = 'status = %s, updated_at = %s';
        $params = [$newStatus, Plugin::nowUtc()];
        if ($newCode !== '') {
            $set .= ', result_code = %s';
            $params[] = $newCode;
        }
        if ($error !== '') {
            $set .= ', last_error = %s';
            $params[] = $error;
        } else {
            $set .= ', last_error = NULL';
        }
        $params[] = $jobId;
        $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET {$set} WHERE job_id = %d AND status IN ('queued','running')",
            ...$params
        ));
    }

    /**
     * Cancels active schedules for a destination (used when the destination
     * itself is deleted).
     */
    public static function cancelForDestination(int $destinationId, string $reason = 'destination_deleted'): int
    {
        global $wpdb;
        if ($destinationId < 1) {
            return 0;
        }
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE destination_id = %d AND status IN ('scheduled','queued')",
            $destinationId
        )) ?: [];
        $count = 0;
        foreach ($rows as $row) {
            if ((int) $row->job_id > 0) {
                $job = self::job((int) $row->job_id);
                if ($job && (string) $job->status === 'pending') {
                    self::cancelJobPending((int) $row->job_id, $reason);
                }
            }
            self::unscheduleHook((int) $row->id);
            $wpdb->update(
                $table,
                [
                    'status' => 'canceled',
                    'active_key' => null,
                    'result_code' => substr(sanitize_key($reason), 0, 64),
                    'updated_at' => Plugin::nowUtc(),
                ],
                ['id' => (int) $row->id],
                ['%s', '%s', '%s', '%s'],
                ['%d']
            );
            $count++;
        }
        return $count;
    }

    /**
     * Re-creates missing background hooks for pending schedules (called on
     * activation/upgrade after deactivation may have cleared them).
     */
    public static function ensureScheduled(): void
    {
        global $wpdb;
        $table = self::table();
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) {
            return;
        }
        $rows = $wpdb->get_results("SELECT id, run_at FROM {$table} WHERE status = 'scheduled' ORDER BY id ASC LIMIT 500") ?: [];
        foreach ($rows as $row) {
            $timestamp = self::utcTimestamp((string) $row->run_at);
            if ($timestamp > 0) {
                self::scheduleHook((int) $row->id, $timestamp);
            }
        }
    }

    /**
     * Marks stale "running" schedules (worker died mid-execution) as failed
     * without auto-retrying. Called from the existing queue recovery sweep.
     */
    public static function recoverStale(int $seconds = 600): int
    {
        global $wpdb;
        $table = self::table();
        $exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if ($exists !== $table) {
            return 0;
        }
        $threshold = gmdate('Y-m-d H:i:s', time() - max(60, $seconds));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE status = 'running' AND updated_at < %s ORDER BY id ASC LIMIT 50",
            $threshold
        )) ?: [];
        $count = 0;
        foreach ($rows as $row) {
            $message = __('اجرای زمان‌بندی پیش از پایان کامل نشد؛ اجرای مجدد خودکار انجام نمی‌شود و باید صفحه زمان‌بندی را دستی بررسی کنید.', 'woo-telegram-bale-publisher');
            $updated = $wpdb->update(
                $table,
                [
                    'status' => 'failed',
                    'result_code' => 'schedule_interrupted',
                    'last_error' => $message,
                    'active_key' => null,
                    'updated_at' => Plugin::nowUtc(),
                ],
                ['id' => (int) $row->id, 'status' => 'running'],
                ['%s', '%s', '%s', '%s', '%s'],
                ['%d', '%s']
            );
            if ((int) $updated === 1) {
                $count++;
                Events::log('schedule_failed', 'error', sprintf(
                    /* translators: %d: schedule ID. */
                    __('زمان‌بندی #%d به‌دلیل پایان ناگهانی اجرا ناموفق ثبت شد و خودکار تکرار نمی‌شود.', 'woo-telegram-bale-publisher'),
                    (int) $row->id
                ), [
                    'schedule_id' => (int) $row->id,
                    'destination_id' => (int) $row->destination_id,
                    'product_id' => (int) $row->product_id,
                    'variation_id' => (int) $row->variation_id,
                    'result_code' => 'schedule_interrupted',
                ]);
            }
        }
        return $count;
    }

    public static function scheduleHook(int $id, int $timestamp): void
    {
        if ($id < 1 || $timestamp < 1) {
            return;
        }
        $args = [$id];
        if (function_exists('as_schedule_single_action')) {
            if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(self::HOOK, $args, WCTBP_AS_GROUP)) {
                return;
            }
            as_schedule_single_action($timestamp, self::HOOK, $args, WCTBP_AS_GROUP, true);
            return;
        }
        if (!wp_next_scheduled(self::HOOK, $args)) {
            wp_schedule_single_event($timestamp, self::HOOK, $args);
        }
    }

    public static function unscheduleHook(int $id): void
    {
        if ($id < 1) {
            return;
        }
        $args = [$id];
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(self::HOOK, $args, WCTBP_AS_GROUP);
        }
        if (function_exists('wp_clear_scheduled_hook')) {
            wp_clear_scheduled_hook(self::HOOK, $args);
        }
    }

    /**
     * Cancels a pending queue job belonging to a schedule. Running/terminal
     * jobs are never touched.
     */
    private static function cancelJobPending(int $jobId, string $reason): bool
    {
        global $wpdb;
        if ($jobId < 1) {
            return false;
        }
        $table = Plugin::table('jobs');
        $now = Plugin::nowUtc();
        $updated = $wpdb->update(
            $table,
            [
                'status' => 'canceled',
                'result_code' => substr(sanitize_key($reason), 0, 64),
                'active_dedupe_key' => null,
                'next_attempt_at' => null,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'updated_at' => $now,
            ],
            ['id' => $jobId, 'status' => 'pending'],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s'],
            ['%d', '%s']
        );
        return (int) $updated === 1;
    }

    public static function isEditable(object $row): bool
    {
        $status = (string) $row->status;
        if (in_array($status, ['scheduled', 'failed', 'skipped'], true)) {
            return true;
        }
        if ($status === 'queued' && (int) $row->job_id > 0) {
            $job = self::job((int) $row->job_id);
            return $job && (string) $job->status === 'pending';
        }
        return false;
    }

    public static function isCancelable(object $row): bool
    {
        $status = (string) $row->status;
        if ($status === 'scheduled') {
            return true;
        }
        if ($status === 'queued' && (int) $row->job_id > 0) {
            $job = self::job((int) $row->job_id);
            return $job && (string) $job->status === 'pending';
        }
        return false;
    }

    /**
     * Refreshes queued/running schedule rows from their linked jobs so the list
     * stays accurate even after manual queue actions.
     */
    public static function refreshFromJobs(int $limit = 200): void
    {
        global $wpdb;
        $table = self::table();
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table} WHERE job_id > 0 AND status IN ('queued','running') ORDER BY id ASC LIMIT %d",
            max(1, $limit)
        )) ?: [];
        foreach ($rows as $row) {
            $job = self::job((int) $row->job_id);
            if (!$job) {
                continue;
            }
            $jobStatus = (string) $job->status;
            if ($jobStatus !== 'pending' && $jobStatus !== 'running') {
                self::syncFromJob((int) $row->job_id, $jobStatus, (string) $job->result_code, (string) ($job->last_error ?? ''));
            }
        }
    }

    private static function job(int $jobId): ?object
    {
        global $wpdb;
        if ($jobId < 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('jobs') . ' WHERE id = %d', $jobId));
        return $row ?: null;
    }

    /**
     * @param mixed $raw
     * @return array<int, array{0:int,1:int}>
     */
    private static function normalizePairs($raw): array
    {
        $out = [];
        $seen = [];
        foreach ((array) $raw as $item) {
            $productId = 0;
            $variationId = 0;
            if (is_string($item) && preg_match('/^(\d+):(\d+)$/', trim($item), $match)) {
                $productId = (int) $match[1];
                $variationId = (int) $match[2];
            } elseif (is_array($item)) {
                $productId = (int) ($item['product_id'] ?? 0);
                $variationId = (int) ($item['variation_id'] ?? 0);
            }
            if ($productId < 1 || $variationId < 0) {
                continue;
            }
            $key = $productId . ':' . $variationId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = [$productId, $variationId];
        }
        return $out;
    }

    public static function utcTimestamp(string $utc): int
    {
        $utc = trim($utc);
        if ($utc === '' || str_starts_with($utc, '0000-00-00')) {
            return 0;
        }
        $timestamp = strtotime($utc . ' UTC');
        return $timestamp === false ? 0 : (int) $timestamp;
    }
}
