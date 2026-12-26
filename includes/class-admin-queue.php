<?php
/**
 * Queue and history admin pages: controlled retries, unknown review,
 * recovery sweep, event log and per-destination status reports.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Queue
{
    public const JOB_STATUSES = ['pending', 'running', 'success', 'failed', 'unknown', 'needs_review', 'canceled'];
    public const OPERATIONS = ['publish', 'edit', 'resync', 'unpublish'];

    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_retry_job', [self::class, 'handleRetryJob']);
        add_action('admin_post_wctbp_cancel_job', [self::class, 'handleCancelJob']);
        add_action('admin_post_wctbp_recover_queue', [self::class, 'handleRecover']);
    }

    public static function handleRecover(): void
    {
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_recover_queue');
        Queue::recover();
        Admin::flash('success', __('بازیابی صف اجرا شد: قفل‌های منقضی به «نیازمند بررسی» تبدیل و کارهای سررسیده زمان‌بندی شدند.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-queue');
    }

    public static function handleCancelJob(): void
    {
        global $wpdb;
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_cancel_job');
        $id = max(0, (int) ($_POST['job_id'] ?? 0));
        $table = Plugin::table('jobs');
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$job) {
            Admin::flash('error', __('کار صف پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-queue');
        }
        if ((string) $job->status !== 'pending') {
            Admin::flash('error', __('فقط کار «در انتظار» قابل لغو است.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-queue');
        }
        $updated = $wpdb->update($table, [
            'status' => 'canceled',
            'result_code' => 'manual_cancel',
            'active_dedupe_key' => null,
            'next_attempt_at' => null,
            'updated_at' => Plugin::nowUtc(),
        ], ['id' => $id, 'status' => 'pending'], ['%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
        if ((int) $updated === 1) {
            Schedules::syncFromJob($id, 'canceled', 'manual_cancel', '');
        }
        Events::log('job_canceled', 'info', __('کار در انتظار به‌صورت دستی لغو شد.', 'woo-telegram-bale-publisher'), [
            'destination_id' => (int) $job->destination_id,
            'job_id' => $id,
            'product_id' => (int) $job->product_id,
            'variation_id' => (int) $job->variation_id,
            'operation_id' => (string) ($job->operation_id ?? ''),
        ]);
        Admin::flash($updated === 1 ? 'success' : 'warning', $updated === 1
            ? __('کار در انتظار لغو شد.', 'woo-telegram-bale-publisher')
            : __('وضعیت کار تغییر کرده بود؛ لغو انجام نشد.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-queue');
    }

    public static function handleRetryJob(): void
    {
        global $wpdb;
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_retry_job');
        $id = max(0, (int) ($_POST['job_id'] ?? 0));
        $table = Plugin::table('jobs');
        $job = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));
        if (!$job) {
            Admin::flash('error', __('کار صف پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-queue');
        }
        $status = (string) $job->status;
        $context = [
            'destination_id' => (int) $job->destination_id,
            'job_id' => $id,
            'product_id' => (int) $job->product_id,
            'variation_id' => (int) $job->variation_id,
            'operation_id' => (string) ($job->operation_id ?? ''),
        ];
        if ($status === 'failed') {
            $next = Plugin::nowUtc();
            $updated = $wpdb->update($table, [
                'status' => 'pending',
                'attempts' => 0,
                'next_attempt_at' => $next,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'result_code' => 'manual_retry',
                'last_error' => null,
                'updated_at' => $next,
            ], ['id' => $id, 'status' => 'failed'], ['%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s'], ['%d', '%s']);
            if ($updated === 1) {
                Queue::scheduleJob($id, 1);
                Events::log('job_requeued', 'info', __('کار ناموفق با تلاش کنترل‌شده دستی دوباره در صف قرار گرفت.', 'woo-telegram-bale-publisher'), $context);
                Admin::flash('success', __('کار ناموفق دوباره در صف قرار گرفت (شمارنده تلاش صفر شد).', 'woo-telegram-bale-publisher'));
            } else {
                Admin::flash('warning', __('وضعیت کار تغییر کرده بود؛ دوباره تلاش نکنید.', 'woo-telegram-bale-publisher'));
            }
            Admin::redirect('wctbp-queue');
        }
        if ($status === 'unknown') {
            $confirmed = !empty($_POST['confirm_unknown']);
            if (!$confirmed) {
                Admin::flash('error', __('وضعیت این کار نامشخص است و هرگز به‌صورت خودکار تکرار نمی‌شود. برای اقدام، کادر تأیید آگاهانه را علامت بزنید.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-queue');
            }
            if ((string) $job->operation === 'unpublish') {
                Admin::flash('warning', __('برای کار «توقف/حذف» با وضعیت نامشخص، وضعیت محصول در صفحه محصولات به‌صورت دستی تطبیق داده شود؛ انتشار مجدد خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-queue');
            }
            $result = Publisher::resync((int) $job->product_id, (int) $job->variation_id, (int) $job->destination_id, (int) $job->template_id);
            if (empty($result['ok'])) {
                Admin::flash('error', (string) ($result['error'] ?? __('ساخت کار انتشار مجدد ناموفق بود.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-queue');
            }
            Events::log('job_unknown_resync', 'warning', __('مدیر با تأیید آگاهانه برای کار نامشخص، انتشار مجدد (حذف پیام شناخته‌شده و ارسال تازه) را در صف قرار داد.', 'woo-telegram-bale-publisher'), $context);
            Admin::flash('success', __('انتشار مجدد با تأیید صریح در صف قرار گرفت؛ امکان وجود پیام تکراری در کانال را بررسی کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-queue');
        }
        if ($status === 'needs_review') {
            // needs_action/needs_review jobs preserved the previous remote
            // message. A manual retry must therefore go through sync (in-place
            // edit when possible) and never force a duplicate send.
            if (empty($_POST['confirm_manual_retry'])) {
                Admin::flash('error', __('این کار نیازمند بررسی/اقدام دستی است. برای تلاش مجدد امن، کادر تأیید را علامت بزنید؛ پیام قبلی حفظ می‌شود.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-queue');
            }
            if ((string) $job->operation === 'unpublish') {
                Admin::flash('warning', __('برای کار «توقف/حذف» نیازمند بررسی، کانال را دستی بررسی و وضعیت محصول را در صفحه محصولات تطبیق دهید؛ ارسال خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-queue');
            }
            $result = Publisher::sync(
                (int) $job->product_id,
                (int) $job->variation_id,
                (int) $job->destination_id,
                'manual_review_retry',
                (int) $job->template_id,
                true
            );
            if (empty($result['ok'])) {
                Admin::flash('error', Crypto::redact((string) ($result['error'] ?? __('تلاش مجدد ناموفق بود.', 'woo-telegram-bale-publisher'))));
                Admin::redirect('wctbp-queue');
            }
            if (!empty($result['queued'])) {
                Events::log('job_manual_retry', 'warning', __('مدیر تلاش مجدد دستی امن (حفظ پیام قبلی) را در صف قرار داد.', 'woo-telegram-bale-publisher'), array_merge($context, [
                    'new_job_id' => (int) ($result['job_id'] ?? 0),
                ]));
                Admin::flash('success', sprintf(
                    /* translators: %d: new job ID. */
                    __('تلاش مجدد امن در صف قرار گرفت (کار #%d). پیام قبلی تا موفقیت ویرایش حفظ می‌شود.', 'woo-telegram-bale-publisher'),
                    (int) ($result['job_id'] ?? 0)
                ));
            } else {
                $reason = (string) ($result['reason'] ?? '');
                Admin::flash('warning', $reason !== '' ? Admin::resultCodeLabel($reason) : __('کار جدیدی لازم نبود.', 'woo-telegram-bale-publisher'));
            }
            Admin::redirect('wctbp-queue');
        }
        Admin::flash('error', __('فقط کارهای «ناموفق»، «نیازمند بررسی» و «نامشخص با تأیید» قابل اقدام دستی هستند.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-queue');
    }

    public static function renderQueue(): void
    {
        global $wpdb;
        Admin::requireCap(Admin::CAP_PUBLISH);
        $status = sanitize_key((string) ($_GET['status'] ?? ''));
        $operation = sanitize_key((string) ($_GET['operation'] ?? ''));
        $destinationId = max(0, (int) ($_GET['destination_id'] ?? 0));
        $paged = max(1, (int) ($_GET['paged'] ?? 1));
        $perPage = 25;
        $where = [];
        $args = [];
        if (in_array($status, self::JOB_STATUSES, true)) {
            $where[] = 'status = %s';
            $args[] = $status;
        }
        if (in_array($operation, self::OPERATIONS, true)) {
            $where[] = 'operation = %s';
            $args[] = $operation;
        }
        if ($destinationId > 0) {
            $where[] = 'destination_id = %d';
            $args[] = $destinationId;
        }
        $table = Plugin::table('jobs');
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $countSql = "SELECT COUNT(*) FROM {$table}{$whereSql}";
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare($countSql, ...$args)) : $wpdb->get_var($countSql));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $paged = min($paged, $totalPages);
        $offset = ($paged - 1) * $perPage;
        $listArgs = array_merge($args, [$perPage, $offset]);
        $jobs = $wpdb->get_results($wpdb->prepare(
            "SELECT * FROM {$table}{$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d",
            ...$listArgs
        )) ?: [];
        $destinations = Destinations::all();
        $destinationMap = [];
        foreach ($destinations as $destination) {
            $destinationMap[(int) $destination->id] = $destination;
        }
        $counts = Queue::countsByStatus();
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('صف عملیات', 'woo-telegram-bale-publisher'),
            __('صف با جلوگیری از ارسال تکراری، قفل، مهلت مالکیت و تلاش مجدد کنترل‌شده فقط برای خطاهای موقت کار می‌کند. نتیجه نامشخص هرگز خودکار تکرار نمی‌شود.', 'woo-telegram-bale-publisher')
        );
        if (!function_exists('as_schedule_single_action')) {
            echo '<div class="notice notice-warning wctbp-notice"><p>' . esc_html__('Action Scheduler در دسترس نیست؛ زمان‌بندی روی WP-Cron انجام می‌شود و هیچ پردازش سنگینی در درخواست عادی اجرا نمی‌شود.', 'woo-telegram-bale-publisher') . '</p></div>';
        }
        echo '<div class="wctbp-panel"><div class="wctbp-panel-head"><h2>' . esc_html__('وضعیت صف', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
        echo '<input type="hidden" name="action" value="wctbp_recover_queue">';
        Admin::nonceField('wctbp_recover_queue');
        echo '<button class="button">' . esc_html__('بازیابی صف (آزادسازی قفل‌های منقضی)', 'woo-telegram-bale-publisher') . '</button></form> ';
        echo '<a class="button" href="' . esc_url(Admin::pageUrl('wctbp-schedules')) . '">' . esc_html__('زمان‌بندی انتشار', 'woo-telegram-bale-publisher') . '</a></div>';
        Admin::renderJobCounts($counts);
        echo '<p class="description">' . esc_html__('«در حال ارسال» یعنی کار در صف پردازش است؛ «نیازمند بررسی» یعنی نتیجه نهایی نامشخص است و پیش از هر اقدام باید کانال بررسی شود.', 'woo-telegram-bale-publisher') . '</p></div>';

        echo '<div class="wctbp-panel"><h2>' . esc_html__('فیلتر کارها', 'woo-telegram-bale-publisher') . '</h2><form method="get" class="wctbp-filter-form"><input type="hidden" name="page" value="wctbp-queue">';
        echo '<label>' . esc_html__('وضعیت:', 'woo-telegram-bale-publisher') . ' <select name="status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach (self::JOB_STATUSES as $option) {
            echo '<option value="' . esc_attr($option) . '" ' . selected($status, $option, false) . '>' . esc_html(Admin::jobStatusText($option)) . '</option>';
        }
        echo '</select></label> <label>' . esc_html__('عملیات:', 'woo-telegram-bale-publisher') . ' <select name="operation"><option value="">' . esc_html__('همه عملیات', 'woo-telegram-bale-publisher') . '</option>';
        foreach (self::OPERATIONS as $option) {
            echo '<option value="' . esc_attr($option) . '" ' . selected($operation, $option, false) . '>' . esc_html(Admin::jobOperationLabel($option)) . '</option>';
        }
        echo '</select></label> <label>' . esc_html__('کانال:', 'woo-telegram-bale-publisher') . ' <select name="destination_id"><option value="0">' . esc_html__('همه کانال‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($destinations as $destination) {
            echo '<option value="' . esc_attr((string) $destination->id) . '" ' . selected($destinationId, (int) $destination->id, false) . '>' . esc_html((string) $destination->label) . '</option>';
        }
        echo '</select></label> ';
        submit_button(__('اعمال فیلتر', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        if ($status !== '' || $operation !== '' || $destinationId > 0) {
            echo ' <a class="button" href="' . esc_url(Admin::pageUrl('wctbp-queue')) . '">' . esc_html__('حذف فیلترها', 'woo-telegram-bale-publisher') . '</a>';
        }
        echo '</form></div>';

        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="queue-jobs" open>';
        echo '<summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('فهرست کارهای صف', 'woo-telegram-bale-publisher') . '</span> <span class="wctbp-count">' . esc_html((string) $total) . '</span></summary>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr>';
        echo '<th>#</th><th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('تلاش', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('زمان بعدی / به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('علت / راه‌حل', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('اقدام', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        if (!$jobs) {
            echo '<tr><td colspan="9"><div class="wctbp-empty"><p>' . esc_html__('کاری با این فیلتر پیدا نشد.', 'woo-telegram-bale-publisher') . '</p></div></td></tr>';
        }
        foreach ($jobs as $job) {
            $dest = $destinationMap[(int) $job->destination_id] ?? null;
            $productLink = Admin_Products::productEditUrl((int) $job->product_id, (int) $job->variation_id);
            $resultCode = (string) ($job->result_code ?? '');
            $hint = Admin::errorHint($resultCode);
            $jobStatus = (string) $job->status;
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('#', 'woo-telegram-bale-publisher') . '">' . esc_html((string) $job->id) . '</td>';
            $operationId = (string) ($job->operation_id ?? '');
            echo '<td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url($productLink) . '">' . esc_html(Admin::productLabel((int) $job->product_id, (int) $job->variation_id)) . '</a><br><small class="wctbp-muted" dir="ltr">' . esc_html((string) $job->idempotency_key) . '</small>';
            if ($operationId !== '') {
                echo '<br><small class="wctbp-muted" dir="ltr" title="' . esc_attr__('شناسه عملیات یکتا', 'woo-telegram-bale-publisher') . '">op: ' . esc_html($operationId) . '</small>';
            }
            echo '</td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html($dest ? (string) $dest->label . ' — ' . Plugin::providerLabel((string) $dest->provider) : __('کانال حذف‌شده', 'woo-telegram-bale-publisher')) . '</td>';
            echo '<td data-label="' . esc_attr__('عملیات', 'woo-telegram-bale-publisher') . '">' . esc_html(Admin::jobOperationLabel((string) $job->operation)) . '</td>';
            echo '<td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::jobStatusLabel($jobStatus));
            if ($resultCode !== '') {
                echo '<br><small>' . esc_html(Admin::resultCodeLabel($resultCode)) . '</small>';
            }
            echo '</td>';
            echo '<td data-label="' . esc_attr__('تلاش', 'woo-telegram-bale-publisher') . '" dir="ltr">' . esc_html((string) (int) $job->attempts . ' / ' . (int) $job->max_attempts) . '</td>';
            echo '<td data-label="' . esc_attr__('زمان بعدی / به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '"><small>' . wp_kses_post(Admin::dateTimeHtml(!empty($job->next_attempt_at) ? (string) $job->next_attempt_at : null)) . '<br>' . wp_kses_post(Admin::dateTimeHtml((string) $job->updated_at)) . '</small></td>';
            echo '<td data-label="' . esc_attr__('علت / راه‌حل', 'woo-telegram-bale-publisher') . '">';
            if (!empty($job->last_error)) {
                echo '<small class="wctbp-error-text">' . esc_html((string) $job->last_error) . '</small>';
            }
            if ($hint !== '') {
                echo '<br><small class="wctbp-hint">' . esc_html($hint) . '</small>';
            }
            if (empty($job->last_error) && $hint === '') {
                echo '—';
            }
            echo '</td>';
            echo '<td class="wctbp-actions" data-label="' . esc_attr__('اقدام', 'woo-telegram-bale-publisher') . '">';
            if ($jobStatus === 'failed') {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_retry_job"><input type="hidden" name="job_id" value="' . esc_attr((string) $job->id) . '">';
                Admin::nonceField('wctbp_retry_job');
                echo '<button class="button button-small" data-confirm="' . esc_attr__('تلاش مجدد کنترل‌شده برای این کار ناموفق؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('تلاش مجدد', 'woo-telegram-bale-publisher') . '</button></form>';
            } elseif ($jobStatus === 'pending') {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_cancel_job"><input type="hidden" name="job_id" value="' . esc_attr((string) $job->id) . '">';
                Admin::nonceField('wctbp_cancel_job');
                echo '<button class="button button-small wctbp-danger" data-confirm="' . esc_attr__('این کار در انتظار لغو شود؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('لغو کار', 'woo-telegram-bale-publisher') . '</button></form>';
            } elseif ($jobStatus === 'unknown') {
                echo '<div class="wctbp-guidance">' . esc_html__('نتیجه ارسال نامشخص است؛ پیش از هر اقدامی، کانال را بررسی کنید: اگر پیام ارسال شده، در صفحه محصولات «تأیید منتشرشده» را ثبت کنید؛ در غیر این صورت می‌توانید با تأیید صریح انتشار مجدد را در صف قرار دهید.', 'woo-telegram-bale-publisher') . '</div>';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_retry_job"><input type="hidden" name="job_id" value="' . esc_attr((string) $job->id) . '">';
                Admin::nonceField('wctbp_retry_job');
                if ((string) $job->operation !== 'unpublish') {
                    echo '<label class="wctbp-confirm-line"><input type="checkbox" name="confirm_unknown" value="1" required> ' . esc_html__('می‌دانم ممکن است پیام تکراری ایجاد شود؛ انتشار مجدد با حذف پیام شناخته‌شده', 'woo-telegram-bale-publisher') . '</label> ';
                    echo '<button class="button button-small" data-confirm="' . esc_attr__('کار نامشخص با انتشار مجدد جبران شود؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('انتشار مجدد با تأیید', 'woo-telegram-bale-publisher') . '</button>';
                } else {
                    echo '<span class="wctbp-muted">' . esc_html__('نیازمند تطبیق دستی در صفحه محصول', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url($productLink) . '">' . esc_html__('رفتن به محصول', 'woo-telegram-bale-publisher') . '</a></span>';
                }
                echo '</form>';
            } elseif ($jobStatus === 'needs_review') {
                echo '<div class="wctbp-guidance">' . esc_html__('پیام قبلی حفظ شده و همگام‌سازی خودکار متوقف است. تلاش مجدد دستی امن، پیام قبلی را حفظ و در صورت امکان همان پیام را ویرایش می‌کند.', 'woo-telegram-bale-publisher') . '</div>';
                if ((string) $job->operation !== 'unpublish') {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                    echo '<input type="hidden" name="action" value="wctbp_retry_job"><input type="hidden" name="job_id" value="' . esc_attr((string) $job->id) . '">';
                    Admin::nonceField('wctbp_retry_job');
                    echo '<label class="wctbp-confirm-line"><input type="checkbox" name="confirm_manual_retry" value="1" required> ' . esc_html__('تلاش مجدد امن با حفظ پیام قبلی', 'woo-telegram-bale-publisher') . '</label> ';
                    echo '<button class="button button-small" data-confirm="' . esc_attr__('تلاش مجدد امن انجام شود؟ پیام قبلی حفظ می‌شود.', 'woo-telegram-bale-publisher') . '">' . esc_html__('تلاش مجدد امن', 'woo-telegram-bale-publisher') . '</button></form>';
                } else {
                    echo '<span class="wctbp-muted">' . esc_html__('نیازمند تطبیق دستی در صفحه محصول', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url($productLink) . '">' . esc_html__('رفتن به محصول', 'woo-telegram-bale-publisher') . '</a></span>';
                }
            } else {
                echo '—';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        self::renderPagination($paged, $totalPages, $total, ['page' => 'wctbp-queue', 'status' => $status, 'operation' => $operation, 'destination_id' => $destinationId]);
        echo '</details>';

        $tasks = $wpdb->get_results('SELECT * FROM ' . Plugin::table('tasks') . ' ORDER BY id DESC LIMIT 15') ?: [];
        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="queue-tasks" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('عملیات‌های گروهی', 'woo-telegram-bale-publisher') . '</span> <span class="wctbp-count">' . esc_html((string) count($tasks)) . '</span></summary><div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>#</th><th>' . esc_html__('نوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیشرفت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('ناموفق', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('خطای آخر', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('ایجاد (تهران)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        if (!$tasks) {
            echo '<tr><td colspan="7" class="wctbp-muted">' . esc_html__('عملیات گروهی ثبت نشده است.', 'woo-telegram-bale-publisher') . '</td></tr>';
        }
        foreach ($tasks as $task) {
            $typeLabel = (string) $task->type === 'bulk' ? __('عملیات گروهی', 'woo-telegram-bale-publisher') : (string) $task->type;
            echo '<tr><td data-label="' . esc_attr__('#', 'woo-telegram-bale-publisher') . '">' . esc_html((string) $task->id) . '</td><td data-label="' . esc_attr__('نوع', 'woo-telegram-bale-publisher') . '">' . esc_html($typeLabel) . '</td><td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::jobStatusLabel((string) $task->status)) . '</td><td data-label="' . esc_attr__('پیشرفت', 'woo-telegram-bale-publisher') . '" dir="ltr">' . esc_html((string) (int) $task->cursor . ' / ' . (int) $task->total) . '</td><td data-label="' . esc_attr__('ناموفق', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) $task->failed) . '</td><td data-label="' . esc_attr__('خطای آخر', 'woo-telegram-bale-publisher') . '"><small>' . esc_html((string) ($task->last_error ?? '')) . '</small></td><td data-label="' . esc_attr__('ایجاد (تهران)', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::dateTimeHtml((string) $task->created_at)) . '</td></tr>';
        }
        echo '</tbody></table></div></details></div>';
    }

    public static function renderHistory(): void
    {
        global $wpdb;
        Admin::requireCap(Admin::CAP_PUBLISH);
        $severity = sanitize_key((string) ($_GET['severity'] ?? ''));
        $event = sanitize_key((string) ($_GET['event'] ?? ''));
        $destinationId = max(0, (int) ($_GET['destination_id'] ?? 0));
        $productId = max(0, (int) ($_GET['product_id'] ?? 0));
        $search = trim(sanitize_text_field(wp_unslash((string) ($_GET['q'] ?? ''))));
        if (Str::length($search) > 100) {
            $search = Str::truncate($search, 100);
        }
        $paged = max(1, (int) ($_GET['paged'] ?? 1));
        $perPage = 40;
        $table = Plugin::table('events');
        $where = [];
        $args = [];
        if (in_array($severity, ['info', 'warning', 'error'], true)) {
            $where[] = 'severity = %s';
            $args[] = $severity;
        }
        if ($event !== '') {
            $where[] = 'event = %s';
            $args[] = $event;
        }
        if ($destinationId > 0) {
            $where[] = 'destination_id = %d';
            $args[] = $destinationId;
        }
        if ($productId > 0) {
            $where[] = 'product_id = %d';
            $args[] = $productId;
        }
        if ($search !== '') {
            $where[] = '(message LIKE %s OR context_json LIKE %s)';
            $like = '%' . $wpdb->esc_like($search) . '%';
            $args[] = $like;
            $args[] = $like;
        }
        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';
        $total = (int) ($args ? $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table}{$whereSql}", ...$args)) : $wpdb->get_var("SELECT COUNT(*) FROM {$table}"));
        $totalPages = max(1, (int) ceil($total / $perPage));
        $paged = min($paged, $totalPages);
        $listArgs = array_merge($args, [$perPage, ($paged - 1) * $perPage]);
        $events = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table}{$whereSql} ORDER BY id DESC LIMIT %d OFFSET %d", ...$listArgs)) ?: [];
        $destinations = Destinations::all();
        $destinationMap = [];
        foreach ($destinations as $destination) {
            $destinationMap[(int) $destination->id] = $destination;
        }
        $distinctEvents = $wpdb->get_col("SELECT DISTINCT event FROM {$table} ORDER BY event ASC LIMIT 100") ?: [];
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('تاریخچه و گزارش', 'woo-telegram-bale-publisher'),
            __('گزارش وضعیت هر کانال و تاریخچه رخدادهای پاک‌سازی‌شده از توکن و داده حساس.', 'woo-telegram-bale-publisher')
        );

        // Channel status report.
        $stateTable = Plugin::table('product_state');
        $stateRows = $wpdb->get_results("SELECT destination_id, state, COUNT(*) AS total FROM {$stateTable} GROUP BY destination_id, state") ?: [];
        $matrix = [];
        $allStates = ['pending', 'published', 'unpublished', 'failed', 'unknown', 'needs_review', 'needs_action'];
        foreach ($stateRows as $row) {
            $matrix[(int) $row->destination_id][(string) $row->state] = (int) $row->total;
        }
        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="history-channel-report" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('گزارش وضعیت کانال‌ها', 'woo-telegram-bale-publisher') . '</span></summary><div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th>';
        foreach ($allStates as $st) {
            echo '<th>' . wp_kses_post(Admin::stateLabel($st)) . '</th>';
        }
        echo '</tr></thead><tbody>';
        if (!$destinations) {
            echo '<tr><td colspan="' . esc_attr((string) (count($allStates) + 1)) . '" class="wctbp-muted">' . esc_html__('کانالی ثبت نشده است.', 'woo-telegram-bale-publisher') . '</td></tr>';
        }
        foreach ($destinations as $destination) {
            $did = (int) $destination->id;
            echo '<tr><td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '"><strong>' . esc_html((string) $destination->label) . '</strong><br><small>' . esc_html(Plugin::providerLabel((string) $destination->provider)) . ' · ' . ((int) $destination->is_active === 1 ? esc_html__('فعال', 'woo-telegram-bale-publisher') : esc_html__('غیرفعال', 'woo-telegram-bale-publisher')) . '</small></td>';
            foreach ($allStates as $st) {
                echo '<td data-label="' . esc_attr(Admin::stateStatusLabel($st)) . '">' . esc_html((string) ($matrix[$did][$st] ?? 0)) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div></details>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('فیلتر تاریخچه', 'woo-telegram-bale-publisher') . '</h2><form method="get" class="wctbp-filter-form"><input type="hidden" name="page" value="wctbp-history">';
        echo '<label>' . esc_html__('شدت:', 'woo-telegram-bale-publisher') . ' <select name="severity"><option value="">' . esc_html__('همه شدت‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach (['info', 'warning', 'error'] as $option) {
            echo '<option value="' . esc_attr($option) . '" ' . selected($severity, $option, false) . '>' . esc_html(Admin::severityLabel($option)) . '</option>';
        }
        echo '</select></label> <label>' . esc_html__('رخداد:', 'woo-telegram-bale-publisher') . ' <select name="event"><option value="">' . esc_html__('همه رخدادها', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($distinctEvents as $option) {
            echo '<option value="' . esc_attr((string) $option) . '" ' . selected($event, (string) $option, false) . '>' . esc_html(Admin::eventLabel((string) $option)) . '</option>';
        }
        echo '</select></label> <label>' . esc_html__('کانال:', 'woo-telegram-bale-publisher') . ' <select name="destination_id"><option value="0">' . esc_html__('همه کانال‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($destinations as $destination) {
            echo '<option value="' . esc_attr((string) $destination->id) . '" ' . selected($destinationId, (int) $destination->id, false) . '>' . esc_html((string) $destination->label) . '</option>';
        }
        echo '</select></label> <label>' . esc_html__('شناسه محصول:', 'woo-telegram-bale-publisher') . ' <input type="number" min="0" name="product_id" value="' . esc_attr((string) $productId) . '" class="small-text"></label> ';
        echo '<label>' . esc_html__('جست‌وجو:', 'woo-telegram-bale-publisher') . ' <input type="search" name="q" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('متن پیام…', 'woo-telegram-bale-publisher') . '"></label> ';
        submit_button(__('اعمال فیلتر', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        /* translators: %d: total number of matching events. */
        echo '</form><p class="wctbp-muted">' . esc_html(sprintf(__('مجموع رخدادها: %d', 'woo-telegram-bale-publisher'), $total)) . '</p></section>';

        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="history-events" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('رخدادها', 'woo-telegram-bale-publisher') . '</span> <span class="wctbp-count">' . esc_html((string) $total) . '</span></summary>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('زمان (تهران)', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('شدت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('رخداد', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('مرجع‌ها', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('جزئیات فنی', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        if (!$events) {
            echo '<tr><td colspan="6" class="wctbp-muted">' . esc_html__('رخدادی با این فیلتر پیدا نشد.', 'woo-telegram-bale-publisher') . '</td></tr>';
        }
        $tones = ['info' => 'info', 'warning' => 'warning', 'error' => 'error'];
        foreach ($events as $row) {
            $refs = [];
            if ((int) ($row->destination_id ?? 0) > 0) {
                $dest = $destinationMap[(int) $row->destination_id] ?? null;
                $refs[] = __('کانال:', 'woo-telegram-bale-publisher') . ' ' . ($dest ? (string) $dest->label : '#' . (int) $row->destination_id);
            }
            if ((int) ($row->job_id ?? 0) > 0) {
                $refs[] = __('کار:', 'woo-telegram-bale-publisher') . ' #' . (int) $row->job_id;
            }
            if ((int) ($row->product_id ?? 0) > 0) {
                $refs[] = __('محصول:', 'woo-telegram-bale-publisher') . ' ' . Admin::productLabel((int) $row->product_id, (int) ($row->variation_id ?? 0));
            }
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('زمان (تهران)', 'woo-telegram-bale-publisher') . '"><small>' . wp_kses_post(Admin::dateTimeHtml((string) $row->created_at)) . '</small></td>';
            echo '<td data-label="' . esc_attr__('شدت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::badge(Admin::severityLabel((string) $row->severity), $tones[(string) $row->severity] ?? 'neutral')) . '</td>';
            echo '<td data-label="' . esc_attr__('رخداد', 'woo-telegram-bale-publisher') . '">' . esc_html(Admin::eventLabel((string) $row->event)) . ' <small class="wctbp-muted" dir="ltr">' . esc_html((string) $row->event) . '</small></td>';
            echo '<td data-label="' . esc_attr__('پیام', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($row->message ?? '')) . '</td>';
            echo '<td data-label="' . esc_attr__('مرجع‌ها', 'woo-telegram-bale-publisher') . '">' . esc_html($refs ? implode(' · ', $refs) : '—') . '</td>';
            echo '<td data-label="' . esc_attr__('جزئیات فنی', 'woo-telegram-bale-publisher') . '">' . (!empty($row->context_json) ? '<details><summary>' . esc_html__('نمایش', 'woo-telegram-bale-publisher') . '</summary><code class="wctbp-context" dir="ltr">' . esc_html((string) $row->context_json) . '</code></details>' : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        self::renderPagination($paged, $totalPages, $total, ['page' => 'wctbp-history', 'severity' => $severity, 'event' => $event, 'destination_id' => $destinationId, 'product_id' => $productId, 'q' => $search]);
        echo '</details></div>';
    }

    /** @param array<string, mixed> $args */
    private static function renderPagination(int $paged, int $totalPages, int $total, array $args): void
    {
        if ($totalPages <= 1) {
            return;
        }
        /* translators: %d: total number of items. */
        echo '<div class="tablenav"><div class="tablenav-pages"><span class="displaying-num">' . esc_html(sprintf(__('%d مورد', 'woo-telegram-bale-publisher'), $total)) . '</span> ';
        echo wp_kses_post((string) paginate_links([
            'base' => add_query_arg(array_merge($args, ['paged' => '%#%']), admin_url('admin.php')),
            'format' => '',
            'current' => $paged,
            'total' => $totalPages,
            'prev_text' => '&laquo;',
            'next_text' => '&raquo;',
        ]));
        echo '</div></div>';
    }
}
