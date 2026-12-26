<?php
/**
 * Admin bootstrap, shared guards, navigation, labels and dashboard.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin
{
    public const CAP_MANAGE = 'wctbp_manage_channels';
    public const CAP_PUBLISH = 'wctbp_publish_products';
    public const NONCE = '_wctbp_nonce';

    /** Main 4-section navigation (legacy slugs preserved). */
    public const MAIN_PAGES = ['wctbp', 'wctbp-products', 'wctbp-channels', 'wctbp-settings'];

    /** Advanced tools (legacy slugs preserved). */
    public const ADVANCED_PAGES = ['wctbp-templates', 'wctbp-queue', 'wctbp-schedules', 'wctbp-history', 'wctbp-migration'];

    public const PAGES = [
        'wctbp' => ['خانه', 'wctbp_publish_products'],
        'wctbp-products' => ['محصولات', 'wctbp_publish_products'],
        'wctbp-channels' => ['کانال‌ها', 'wctbp_manage_channels'],
        'wctbp-settings' => ['تنظیمات', 'wctbp_manage_channels'],
        'wctbp-templates' => ['قالب‌ها', 'wctbp_manage_channels'],
        'wctbp-queue' => ['صف عملیات', 'wctbp_publish_products'],
        'wctbp-schedules' => ['زمان‌بندی انتشار', 'wctbp_publish_products'],
        'wctbp-history' => ['تاریخچه', 'wctbp_publish_products'],
        'wctbp-migration' => ['مهاجرت و عیب‌یابی', 'wctbp_manage_channels'],
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        Admin_Destinations::registerHooks();
        Admin_Templates::registerHooks();
        Admin_Products::registerHooks();
        Admin_Queue::registerHooks();
        Admin_Schedules::registerHooks();
        Admin_Settings::registerHooks();
    }

    public static function menu(): void
    {
        add_menu_page(
            __('تلگرام و بله', 'woo-telegram-bale-publisher'),
            __('تلگرام و بله', 'woo-telegram-bale-publisher'),
            self::PAGES['wctbp'][1],
            'wctbp',
            [self::class, 'renderDashboard'],
            'none',
            56
        );
        // Register internal pages as hidden top-level pages so direct
        // admin.php?page=... requests route through WordPress's top-level
        // hookname and capability system, then remove them from the menu:
        // the plugin exposes exactly one top-level menu without any
        // submenu items. The callback is attached unconditionally so users
        // without the capability get the renderer's explicit 403 guard.
        foreach (self::PAGES as $slug => [$title, $cap]) {
            if ($slug === 'wctbp') {
                continue;
            }
            $hook = add_menu_page(
                $title,
                $title,
                $cap,
                $slug,
                self::renderer($slug),
                '',
                null
            );
            if (is_string($hook) && $hook !== '') {
                add_action($hook, self::renderer($slug));
            }
            remove_menu_page($slug);
        }
    }

    /** @return callable */
    private static function renderer(string $slug): callable
    {
        return match ($slug) {
            'wctbp-products' => [Admin_Products::class, 'render'],
            'wctbp-channels' => [Admin_Destinations::class, 'render'],
            'wctbp-templates' => [Admin_Templates::class, 'render'],
            'wctbp-queue' => [Admin_Queue::class, 'renderQueue'],
            'wctbp-schedules' => [Admin_Schedules::class, 'render'],
            'wctbp-history' => [Admin_Queue::class, 'renderHistory'],
            'wctbp-settings' => [Admin_Settings::class, 'render'],
            'wctbp-migration' => [Admin_Settings::class, 'renderMigration'],
            default => [self::class, 'renderDashboard'],
        };
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'wctbp')) {
            return;
        }
        wp_enqueue_style('wctbp-admin', WCTBP_URL . 'assets/admin.css', [], WCTBP_VERSION);
        wp_enqueue_script('wctbp-datetime', WCTBP_URL . 'assets/datetime.js', [], WCTBP_VERSION, true);
        wp_enqueue_script('wctbp-admin', WCTBP_URL . 'assets/admin.js', ['wctbp-datetime'], WCTBP_VERSION, true);
        wp_localize_script('wctbp-admin', 'WCTBP_ADMIN', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'searchNonce' => wp_create_nonce('wctbp_product_search'),
            'previewNonce' => wp_create_nonce('wctbp_template_preview'),
            'confirmDelete' => __('این عملیات حذف/توقف را انجام می‌دهد. مطمئن هستید؟', 'woo-telegram-bale-publisher'),
            'openAll' => __('باز کردن همه', 'woo-telegram-bale-publisher'),
            'closeAll' => __('بستن همه', 'woo-telegram-bale-publisher'),
            'schedulePreviewLabel' => __('زمان اجرا به وقت تهران: ', 'woo-telegram-bale-publisher'),
            'schedulePast' => __('زمان انتخاب‌شده گذشته است؛ تاریخ/ساعت آینده به وقت تهران وارد کنید.', 'woo-telegram-bale-publisher'),
            'scheduleInvalid' => __('تاریخ یا ساعت معتبر نیست.', 'woo-telegram-bale-publisher'),
            'dateErrors' => [
                'empty' => __('تاریخ و ساعت را وارد کنید.', 'woo-telegram-bale-publisher'),
                'invalid_date' => __('تاریخ شمسی واردشده معتبر نیست؛ نمونه درست: ۱۴۰۵/۱۰/۰۵', 'woo-telegram-bale-publisher'),
                'invalid_time' => __('ساعت واردشده معتبر نیست؛ ساعت را به شکل ۲۰:۳۰ وارد کنید.', 'woo-telegram-bale-publisher'),
            ],
            'searchPlaceholder' => __('نام، SKU یا شناسه محصول یا تنوع را وارد کنید…', 'woo-telegram-bale-publisher'),
            'noResults' => __('محصولی پیدا نشد.', 'woo-telegram-bale-publisher'),
            'searching' => __('در حال جست‌وجو…', 'woo-telegram-bale-publisher'),
            'searchError' => __('جست‌وجو ناموفق بود؛ متن را وارد کرده و دکمه جست‌وجو را بزنید.', 'woo-telegram-bale-publisher'),
            'bulkCountLabel' => __('تعداد کل عملیات: ', 'woo-telegram-bale-publisher'),
            'bulkEmpty' => __('حداقل یک محصول/تنوع و یک کانال را انتخاب کنید.', 'woo-telegram-bale-publisher'),
            'bulkLarge' => __('بیش از ۲۰ کار به‌صورت خودکار به وظیفه گروهی پس‌زمینه تبدیل می‌شود.', 'woo-telegram-bale-publisher'),
            'bulkLimit' => __('سقف مجاز ۵۰۰۰ کار است؛ انتخاب را کوچک‌تر کنید.', 'woo-telegram-bale-publisher'),
            'bulkConfirmDestructive' => __('برای انتشار مجدد یا توقف/حذف، کادر تأیید را علامت بزنید.', 'woo-telegram-bale-publisher'),
            'previewLoading' => __('در حال ساخت پیش‌نمایش…', 'woo-telegram-bale-publisher'),
            'previewError' => __('ساخت پیش‌نمایش ناموفق بود.', 'woo-telegram-bale-publisher'),
            'variationLabel' => __('تنوع', 'woo-telegram-bale-publisher'),
            'scrollableTableLabel' => __('جدول قابل پیمایش', 'woo-telegram-bale-publisher'),
        ]);
    }

    public static function requireCap(string $capability): void
    {
        if (!current_user_can($capability)) {
            wp_die(
                esc_html__('شما اجازه دسترسی به این بخش را ندارید.', 'woo-telegram-bale-publisher'),
                esc_html__('دسترسی غیرمجاز', 'woo-telegram-bale-publisher'),
                ['response' => 403]
            );
        }
    }

    /**
     * Enforces both dedicated capability and a valid nonce for POST handlers.
     */
    public static function guardPost(string $capability, string $action): void
    {
        self::requireCap($capability);
        check_admin_referer($action, self::NONCE);
    }

    public static function flash(string $type, string $message): void
    {
        $type = in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info';
        set_transient('wctbp_notice_' . get_current_user_id(), [
            'type' => $type,
            'message' => Crypto::redact($message),
        ], 120);
    }

    public static function redirect(string $page, array $args = []): void
    {
        $args = array_merge(['page' => $page], $args);
        $url = add_query_arg($args, admin_url('admin.php'));
        if (defined('WCTBP_TESTING') && WCTBP_TESTING) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test-only control-flow signal; never rendered to clients.
            throw new \RuntimeException('WCTBP_REDIRECT:' . $url);
        }
        wp_safe_redirect($url);
        exit;
    }

    public static function renderNotices(): void
    {
        $key = 'wctbp_notice_' . get_current_user_id();
        $notice = get_transient($key);
        if (!is_array($notice) || empty($notice['message'])) {
            return;
        }
        delete_transient($key);
        $type = in_array((string) ($notice['type'] ?? ''), ['success', 'error', 'warning', 'info'], true) ? (string) $notice['type'] : 'info';
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible wctbp-notice"><p>' . esc_html((string) $notice['message']) . '</p></div>';
    }

    /**
     * Prints standard hidden nonce field for admin-post forms.
     */
    public static function nonceField(string $action): void
    {
        wp_nonce_field($action, self::NONCE);
    }

    public static function pageUrl(string $slug, array $args = []): string
    {
        return add_query_arg(array_merge(['page' => $slug], $args), admin_url('admin.php'));
    }

    public static function currentPage(): string
    {
        $page = sanitize_key((string) ($_GET['page'] ?? 'wctbp'));
        return isset(self::PAGES[$page]) ? $page : 'wctbp';
    }

    public static function renderNav(): void
    {
        $current = self::currentPage();
        echo '<nav class="wctbp-topnav" aria-label="' . esc_attr__('بخش‌های افزونه', 'woo-telegram-bale-publisher') . '">';
        echo '<div class="wctbp-topnav-main">';
        foreach (self::MAIN_PAGES as $slug) {
            [$title] = self::PAGES[$slug];
            $active = $current === $slug;
            echo '<a class="wctbp-topnav-link' . ($active ? ' is-active' : '') . '" href="' . esc_url(self::pageUrl($slug)) . '"' . ($active ? ' aria-current="page"' : '') . '>' . esc_html($title) . '</a>';
        }
        echo '</div>';
        $advancedActive = in_array($current, self::ADVANCED_PAGES, true);
        echo '<details class="wctbp-topnav-more"' . ($advancedActive ? ' open' : '') . '>';
        echo '<summary>' . esc_html__('ابزارهای پیشرفته', 'woo-telegram-bale-publisher') . '</summary>';
        echo '<div class="wctbp-topnav-sub">';
        foreach (self::ADVANCED_PAGES as $slug) {
            [$title] = self::PAGES[$slug];
            $active = $current === $slug;
            echo '<a class="wctbp-topnav-link' . ($active ? ' is-active' : '') . '" href="' . esc_url(self::pageUrl($slug)) . '"' . ($active ? ' aria-current="page"' : '') . '>' . esc_html($title) . '</a>';
        }
        echo '</div></details></nav>';
    }

    public static function badge(string $label, string $tone = 'neutral'): string
    {
        $tones = ['neutral', 'success', 'warning', 'error', 'info', 'muted'];
        $tone = in_array($tone, $tones, true) ? $tone : 'neutral';
        return '<span class="wctbp-badge wctbp-badge-' . esc_attr($tone) . '">' . esc_html($label) . '</span>';
    }

    public static function stateLabel(string $state): string
    {
        $map = [
            'not_synced' => [__('بدون سابقه', 'woo-telegram-bale-publisher'), 'muted'],
            'pending' => [__('در انتظار', 'woo-telegram-bale-publisher'), 'info'],
            'published' => [__('منتشرشده', 'woo-telegram-bale-publisher'), 'success'],
            'unpublished' => [__('منتشرنشده/حذف‌شده', 'woo-telegram-bale-publisher'), 'muted'],
            'failed' => [__('ناموفق', 'woo-telegram-bale-publisher'), 'error'],
            'unknown' => [__('نیازمند بررسی', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_review' => [__('نیازمند بررسی', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_action' => [__('نیازمند اقدام دستی', 'woo-telegram-bale-publisher'), 'error'],
        ];
        $entry = $map[$state] ?? [__('نامشخص', 'woo-telegram-bale-publisher'), 'neutral'];
        return self::badge($entry[0], $entry[1]);
    }

    public static function jobStatusLabel(string $status): string
    {
        $map = [
            'pending' => [__('در انتظار', 'woo-telegram-bale-publisher'), 'info'],
            'running' => [__('در حال ارسال', 'woo-telegram-bale-publisher'), 'info'],
            'success' => [__('موفق', 'woo-telegram-bale-publisher'), 'success'],
            'failed' => [__('ناموفق', 'woo-telegram-bale-publisher'), 'error'],
            'unknown' => [__('نیازمند بررسی', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_review' => [__('نیازمند بررسی', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_action' => [__('نیازمند اقدام دستی', 'woo-telegram-bale-publisher'), 'error'],
            'canceled' => [__('لغوشده', 'woo-telegram-bale-publisher'), 'muted'],
        ];
        $entry = $map[$status] ?? [__('نامشخص', 'woo-telegram-bale-publisher'), 'neutral'];
        return self::badge($entry[0], $entry[1]);
    }

    public static function stateStatusLabel(string $state): string
    {
        $map = [
            'not_synced' => __('بدون سابقه', 'woo-telegram-bale-publisher'),
            'pending' => __('در انتظار', 'woo-telegram-bale-publisher'),
            'published' => __('منتشرشده', 'woo-telegram-bale-publisher'),
            'unpublished' => __('منتشرنشده/حذف‌شده', 'woo-telegram-bale-publisher'),
            'failed' => __('ناموفق', 'woo-telegram-bale-publisher'),
            'unknown' => __('نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'needs_review' => __('نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'needs_action' => __('نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
        ];
        return $map[$state] ?? __('نامشخص', 'woo-telegram-bale-publisher');
    }

    public static function jobStatusText(string $status): string
    {
        $map = [
            'pending' => __('در انتظار', 'woo-telegram-bale-publisher'),
            'running' => __('در حال ارسال', 'woo-telegram-bale-publisher'),
            'success' => __('موفق', 'woo-telegram-bale-publisher'),
            'failed' => __('ناموفق', 'woo-telegram-bale-publisher'),
            'unknown' => __('نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'needs_review' => __('نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'needs_action' => __('نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
            'canceled' => __('لغوشده', 'woo-telegram-bale-publisher'),
        ];
        return $map[$status] ?? $status;
    }

    public static function jobOperationLabel(string $operation): string
    {
        $map = [
            'publish' => __('انتشار', 'woo-telegram-bale-publisher'),
            'edit' => __('ویرایش پیام', 'woo-telegram-bale-publisher'),
            'resync' => __('انتشار مجدد', 'woo-telegram-bale-publisher'),
            'unpublish' => __('توقف/حذف', 'woo-telegram-bale-publisher'),
            'delete' => __('حذف', 'woo-telegram-bale-publisher'),
            'bulk' => __('عملیات گروهی', 'woo-telegram-bale-publisher'),
            'sync' => __('انتشار/همگام‌سازی', 'woo-telegram-bale-publisher'),
        ];
        return $map[$operation] ?? $operation;
    }

    public static function scheduleStatusLabel(string $status): string
    {
        $map = [
            'scheduled' => __('زمان‌بندی‌شده', 'woo-telegram-bale-publisher'),
            'running' => __('در حال اجرا', 'woo-telegram-bale-publisher'),
            'queued' => __('در صف ارسال', 'woo-telegram-bale-publisher'),
            'success' => __('انجام شد', 'woo-telegram-bale-publisher'),
            'failed' => __('ناموفق', 'woo-telegram-bale-publisher'),
            'canceled' => __('لغو‌شده', 'woo-telegram-bale-publisher'),
            'unknown' => __('نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'needs_review' => __('نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'skipped' => __('اجرا نشد', 'woo-telegram-bale-publisher'),
        ];
        return $map[$status] ?? $status;
    }

    public static function scheduleStatusTone(string $status): string
    {
        $map = [
            'scheduled' => 'info',
            'running' => 'info',
            'queued' => 'info',
            'success' => 'success',
            'failed' => 'error',
            'canceled' => 'muted',
            'unknown' => 'warning',
            'needs_review' => 'warning',
            'skipped' => 'warning',
        ];
        return $map[$status] ?? 'neutral';
    }

    public static function scheduleStatusLabelHtml(string $status): string
    {
        return self::badge(self::scheduleStatusLabel($status), self::scheduleStatusTone($status));
    }

    public static function resultCodeLabel(string $code): string
    {
        $map = [
            'ok' => __('انجام شد', 'woo-telegram-bale-publisher'),
            'already_synced' => __('از قبل همگام است', 'woo-telegram-bale-publisher'),
            'kept_out_of_stock' => __('ناموجود؛ پیام قبلی حفظ شد', 'woo-telegram-bale-publisher'),
            'out_of_stock_not_published' => __('ناموجود؛ منتشر نشد', 'woo-telegram-bale-publisher'),
            'edited' => __('ویرایش شد', 'woo-telegram-bale-publisher'),
            'deleted' => __('حذف شد', 'woo-telegram-bale-publisher'),
            'already_deleted' => __('از قبل حذف شده بود', 'woo-telegram-bale-publisher'),
            'removed_out_of_stock' => __('به‌دلیل ناموجودی حذف شد', 'woo-telegram-bale-publisher'),
            'no_remote_message' => __('پیام راه دوری وجود نداشت', 'woo-telegram-bale-publisher'),
            'not_modified' => __('بدون تغییر', 'woo-telegram-bale-publisher'),
            'manual_cancel' => __('لغو دستی', 'woo-telegram-bale-publisher'),
            'manual_retry' => __('تلاش مجدد دستی', 'woo-telegram-bale-publisher'),
            'superseded' => __('جایگزین شد', 'woo-telegram-bale-publisher'),
            'destination_disabled' => __('کانال غیرفعال شد', 'woo-telegram-bale-publisher'),
            'destination_inactive' => __('کانال غیرفعال است', 'woo-telegram-bale-publisher'),
            'destination_missing' => __('کانال حذف شده است', 'woo-telegram-bale-publisher'),
            'destination_deleted' => __('کانال حذف شده است', 'woo-telegram-bale-publisher'),
            'unknown_transport' => __('خطای ارتباطی؛ وضعیت نامشخص', 'woo-telegram-bale-publisher'),
            'ambiguous_api_error' => __('پاسخ نامشخص از سرویس', 'woo-telegram-bale-publisher'),
            'ambiguous_http' => __('پاسخ نامشخص HTTP', 'woo-telegram-bale-publisher'),
            'ambiguous_send' => __('ارسال نامشخص', 'woo-telegram-bale-publisher'),
            'ambiguous_edit' => __('ویرایش نامشخص', 'woo-telegram-bale-publisher'),
            'ambiguous_delete' => __('حذف نامشخص', 'woo-telegram-bale-publisher'),
            'api_rejected' => __('رد توسط سرویس پیام‌رسان', 'woo-telegram-bale-publisher'),
            'invalid_response' => __('پاسخ نامعتبر سرویس', 'woo-telegram-bale-publisher'),
            'rate_limited' => __('محدودیت نرخ ارسال', 'woo-telegram-bale-publisher'),
            'rate_deferred' => __('تعویق به‌دلیل محدودیت نرخ', 'woo-telegram-bale-publisher'),
            'lease_expired' => __('قفل کار منقضی شد', 'woo-telegram-bale-publisher'),
            'unexpected_exception' => __('خطای پیش‌بینی‌نشده', 'woo-telegram-bale-publisher'),
            'edit_failed' => __('خطا در ویرایش', 'woo-telegram-bale-publisher'),
            'delete_rejected' => __('حذف رد شد', 'woo-telegram-bale-publisher'),
            'send_rejected' => __('ارسال رد شد', 'woo-telegram-bale-publisher'),
            'button_fallback' => __('ارسال با لینک متنی جایگزین دکمه', 'woo-telegram-bale-publisher'),
            'retry' => __('نیازمند تلاش مجدد', 'woo-telegram-bale-publisher'),
            'edited_media' => __('رسانه پیام ویرایش شد', 'woo-telegram-bale-publisher'),
            'resent' => __('پیام تازه ارسال و پیام قبلی حذف شد', 'woo-telegram-bale-publisher'),
            'resent_delete_failed' => __('پیام تازه ارسال شد اما حذف پیام قبلی ناموفق بود', 'woo-telegram-bale-publisher'),
            'media_change_unsupported' => __('تغییر رسانه درجا پشتیبانی نمی‌شود؛ نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
            'media_change_requires_republish' => __('نیازمند انتشار مجدد با تأیید', 'woo-telegram-bale-publisher'),
            'needs_action' => __('نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
            'edit_media_unsupported' => __('ویرایش رسانه در این پیام‌رسان پشتیبانی نمی‌شود', 'woo-telegram-bale-publisher'),
            'invalid_media' => __('رسانه نامعتبر است', 'woo-telegram-bale-publisher'),
            'missing_media' => __('رسانه برای ویرایش موجود نیست', 'woo-telegram-bale-publisher'),
            'republish_send_rejected' => __('ارسال پیام تازه رد شد؛ پیام قبلی حفظ شد', 'woo-telegram-bale-publisher'),
            'republish_missing_id' => __('ارسال پیام تازه بدون شناسه؛ نیازمند بررسی', 'woo-telegram-bale-publisher'),
            'media_edit_rejected' => __('ویرایش رسانه توسط API رد شد', 'woo-telegram-bale-publisher'),
            'edit_rejected' => __('ویرایش پیام توسط API رد شد', 'woo-telegram-bale-publisher'),
            'skipped_non_publish' => __('رد شد: محصول در وضعیت انتشار نیست', 'woo-telegram-bale-publisher'),
            'template_update' => __('به‌روزرسانی قالب', 'woo-telegram-bale-publisher'),
            'queued' => __('در صف ارسال', 'woo-telegram-bale-publisher'),
            'schedule_triggered' => __('اجرای زمان‌بندی', 'woo-telegram-bale-publisher'),
            'schedule_canceled' => __('لغو زمان‌بندی', 'woo-telegram-bale-publisher'),
            'schedule_updated' => __('ویرایش زمان‌بندی', 'woo-telegram-bale-publisher'),
            'converted_to_immediate' => __('تبدیل به انتشار فوری', 'woo-telegram-bale-publisher'),
            'paused' => __('توقف همگام‌سازی', 'woo-telegram-bale-publisher'),
            'product_missing' => __('محصول حذف شده است', 'woo-telegram-bale-publisher'),
            'token_unavailable' => __('توکن مقصد در دسترس نیست', 'woo-telegram-bale-publisher'),
            'provider_unknown' => __('پیام‌رسان پشتیبانی نمی‌شود', 'woo-telegram-bale-publisher'),
            'operation_unknown' => __('عملیات ناشناخته', 'woo-telegram-bale-publisher'),
            'render_failed' => __('رندر پیام ناموفق بود', 'woo-telegram-bale-publisher'),
            'schedule_destination_unavailable' => __('کانال زمان‌بندی حذف یا غیرفعال شده است', 'woo-telegram-bale-publisher'),
            'schedule_product_unavailable' => __('محصول زمان‌بندی در وضعیت انتشار نیست', 'woo-telegram-bale-publisher'),
            'schedule_ambiguous_state' => __('وضعیت محصول نیازمند بررسی است', 'woo-telegram-bale-publisher'),
            'schedule_interrupted' => __('اجرای زمان‌بندی نیمه‌کاره ماند', 'woo-telegram-bale-publisher'),
        ];
        if (isset($map[$code])) {
            return $map[$code];
        }
        if (str_starts_with($code, 'http_')) {
            /* translators: %s: HTTP status code. */
            return sprintf(__('خطای HTTP %s', 'woo-telegram-bale-publisher'), substr($code, 5));
        }
        return $code;
    }

    public static function errorHint(string $code): string
    {
        $code = sanitize_key($code);
        if (in_array($code, ['destination_disabled', 'destination_inactive', 'destination_missing'], true)) {
            return __('کانال را از صفحه کانال‌ها فعال و اتصال آن را تست کنید.', 'woo-telegram-bale-publisher');
        }
        if (in_array($code, ['unknown_transport', 'ambiguous_api_error', 'ambiguous_http', 'ambiguous_send', 'ambiguous_edit', 'ambiguous_delete', 'lease_expired'], true)) {
            return __('پیش از هر اقدام، وضعیت پیام در کانال را دستی بررسی کنید؛ ارسال نامشخص هرگز خودکار تکرار نمی‌شود.', 'woo-telegram-bale-publisher');
        }
        if (in_array($code, ['api_rejected', 'send_rejected', 'edit_failed', 'delete_rejected', 'invalid_response'], true)) {
            return __('توکن ربات، عضویت ربات در کانال و شناسه کانال را بررسی کنید و اتصال را دوباره تست کنید.', 'woo-telegram-bale-publisher');
        }
        if (in_array($code, ['rate_limited', 'rate_deferred'], true)) {
            return __('محدودیت ارسال سرویس؛ کمی بعد دوباره تلاش کنید.', 'woo-telegram-bale-publisher');
        }
        if (in_array($code, ['needs_action', 'media_change_unsupported', 'edit_media_unsupported', 'edit_rejected', 'media_edit_rejected', 'invalid_media', 'missing_media'], true)) {
            return __('پیام قبلی در کانال حفظ شده است؛ مشکل را بررسی و از «تلاش مجدد دستی» یا «انتشار مجدد با تأیید» استفاده کنید.', 'woo-telegram-bale-publisher');
        }
        if ($code === 'needs_reconnect') {
            return __('توکن ربات را دوباره وارد، ذخیره و اتصال را تست کنید.', 'woo-telegram-bale-publisher');
        }
        return '';
    }

    public static function eventLabel(string $event): string
    {
        $map = [
            'sync_queued' => __('در صف انتشار', 'woo-telegram-bale-publisher'),
            'resync_queued' => __('در صف انتشار مجدد', 'woo-telegram-bale-publisher'),
            'unpublish_queued' => __('در صف توقف/حذف', 'woo-telegram-bale-publisher'),
            'unpublish_skipped' => __('توقف بدون پیام راه دور', 'woo-telegram-bale-publisher'),
            'unpublish_blocked' => __('توقف مسدود شد', 'woo-telegram-bale-publisher'),
            'sync_blocked' => __('توقف به‌دلیل خطا', 'woo-telegram-bale-publisher'),
            'job_success' => __('کار موفق', 'woo-telegram-bale-publisher'),
            'job_retry' => __('تلاش مجدد خودکار', 'woo-telegram-bale-publisher'),
            'job_failed' => __('کار ناموفق', 'woo-telegram-bale-publisher'),
            'job_unknown' => __('نتیجه نامشخص', 'woo-telegram-bale-publisher'),
            'job_requeued' => __('تلاش مجدد دستی', 'woo-telegram-bale-publisher'),
            'job_canceled' => __('لغو کار', 'woo-telegram-bale-publisher'),
            'job_lease_expired' => __('انقضای قفل کار', 'woo-telegram-bale-publisher'),
            'job_unknown_resync' => __('انتشار مجدد پس از وضعیت نامشخص', 'woo-telegram-bale-publisher'),
            'product_paused' => __('توقف همگام‌سازی محصول', 'woo-telegram-bale-publisher'),
            'product_personalized' => __('ذخیره شخصی‌سازی محصول', 'woo-telegram-bale-publisher'),
            'state_reconciled' => __('تطبیق دستی وضعیت', 'woo-telegram-bale-publisher'),
            'destination_created' => __('ثبت کانال', 'woo-telegram-bale-publisher'),
            'destination_updated' => __('ویرایش کانال', 'woo-telegram-bale-publisher'),
            'destination_deleted' => __('حذف کانال', 'woo-telegram-bale-publisher'),
            'destination_status' => __('تغییر وضعیت کانال', 'woo-telegram-bale-publisher'),
            'destination_tested' => __('تست اتصال کانال', 'woo-telegram-bale-publisher'),
            'template_settings_saved' => __('ذخیره تنظیمات قالب', 'woo-telegram-bale-publisher'),
            'settings_saved' => __('ذخیره تنظیمات', 'woo-telegram-bale-publisher'),
            'migration_started' => __('شروع مهاجرت', 'woo-telegram-bale-publisher'),
            'migration_completed' => __('پایان مهاجرت', 'woo-telegram-bale-publisher'),
            'task_created' => __('ساخت عملیات گروهی', 'woo-telegram-bale-publisher'),
            'task_completed' => __('پایان عملیات گروهی', 'woo-telegram-bale-publisher'),
            'render_warning' => __('هشدار رندر', 'woo-telegram-bale-publisher'),
            'needs_action' => __('نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
            'job_needs_action' => __('کار نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
            'republish_delete_failed' => __('حذف پیام قبلی ناموفق', 'woo-telegram-bale-publisher'),
            'product_status_unpublished' => __('خروج از انتشار با سیاست حذف', 'woo-telegram-bale-publisher'),
            'product_status_kept' => __('خروج از انتشار با سیاست نگه‌داشتن', 'woo-telegram-bale-publisher'),
            'product_restored' => __('بازگشت محصول به انتشار', 'woo-telegram-bale-publisher'),
            'sale_boundary_detected' => __('مرز فروش ویژه شناسایی شد', 'woo-telegram-bale-publisher'),
            'sale_boundary_before' => __('آستانه فروش ویژه', 'woo-telegram-bale-publisher'),
            'reconcile_completed' => __('تطبیق دوره‌ای انجام شد', 'woo-telegram-bale-publisher'),
            'reconcile_warning' => __('هشدار تطبیق دوره‌ای', 'woo-telegram-bale-publisher'),
            'xss_probe' => __('رخداد آزمایشی', 'woo-telegram-bale-publisher'),
            'template_saved' => __('ذخیره قالب', 'woo-telegram-bale-publisher'),
            'template_bulk_queued' => __('به‌روزرسانی گروهی پیام‌ها پس از تغییر قالب', 'woo-telegram-bale-publisher'),
            'template_confirmation_required' => __('نیازمند تأیید تغییر قالب', 'woo-telegram-bale-publisher'),
            'bulk_confirmation_required' => __('نیازمند تأیید عملیات گروهی', 'woo-telegram-bale-publisher'),
            'bulk_completed' => __('اجرای عملیات گروهی', 'woo-telegram-bale-publisher'),
            'schedule_created' => __('ثبت زمان‌بندی انتشار', 'woo-telegram-bale-publisher'),
            'schedule_updated' => __('ویرایش زمان‌بندی انتشار', 'woo-telegram-bale-publisher'),
            'schedule_canceled' => __('لغو زمان‌بندی انتشار', 'woo-telegram-bale-publisher'),
            'schedule_triggered' => __('اجرای زمان‌بندی انتشار', 'woo-telegram-bale-publisher'),
            'schedule_failed' => __('خطای زمان‌بندی انتشار', 'woo-telegram-bale-publisher'),
            'schedule_skipped' => __('رد شدن اجرای زمان‌بندی', 'woo-telegram-bale-publisher'),
            'schedule_converted' => __('تبدیل زمان‌بندی به انتشار فوری', 'woo-telegram-bale-publisher'),
        ];
        return $map[$event] ?? $event;
    }

    public static function severityLabel(string $severity): string
    {
        $map = [
            'info' => __('اطلاع', 'woo-telegram-bale-publisher'),
            'warning' => __('هشدار', 'woo-telegram-bale-publisher'),
            'error' => __('خطا', 'woo-telegram-bale-publisher'),
        ];
        return $map[$severity] ?? $severity;
    }

    /**
     * Combined destination status that distinguishes inactive from a broken
     * connection.
     *
     * @return array{0:string,1:string,2:string}
     */
    public static function destinationStatus(object $destination): array
    {
        if ((int) $destination->is_active !== 1) {
            return [__('غیرفعال — انتشار مسدود است', 'woo-telegram-bale-publisher'), 'muted', 'inactive'];
        }
        $connection = Destinations::connectionStatus($destination);
        $map = [
            'verified' => [__('متصل و تأییدشده', 'woo-telegram-bale-publisher'), 'success'],
            'failed' => [__('خطا در اتصال', 'woo-telegram-bale-publisher'), 'error'],
            'unverified' => [__('تست‌نشده', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_reconnect' => [__('نیازمند اتصال مجدد', 'woo-telegram-bale-publisher'), 'error'],
        ];
        $entry = $map[$connection] ?? [$connection, 'neutral'];
        return [$entry[0], $entry[1], $connection];
    }

    public static function productLabel(int $productId, int $variationId = 0): string
    {
        $product = function_exists('wc_get_product') && $productId > 0
            ? wc_get_product($variationId > 0 ? $variationId : $productId)
            : null;
        if (!$product instanceof \WC_Product) {
            /* translators: %d: product ID. */
            return sprintf(__('محصول #%d', 'woo-telegram-bale-publisher'), $productId);
        }
        $label = $product->get_name();
        if ($variationId > 0 && (int) $product->get_parent_id() !== $productId) {
            /* translators: 1: parent product ID, 2: variation ID. */
            $label = sprintf(__('محصول #%1$d / تنوع #%2$d', 'woo-telegram-bale-publisher'), $productId, $variationId);
        }
        /* translators: %d: product or variation ID. */
        return $label !== '' ? $label : sprintf(__('محصول #%d', 'woo-telegram-bale-publisher'), $variationId > 0 ? $variationId : $productId);
    }

    public static function pageHeader(string $title, string $description = ''): void
    {
        self::renderNav();
        echo '<div class="wctbp-header"><h1>' . esc_html($title) . '</h1>';
        if ($description !== '') {
            echo '<p class="wctbp-sub">' . esc_html($description) . '</p>';
        }
        echo wp_kses_post(self::collapseControls());
        echo '</div>';
    }

    /**
     * Explicit global controls to open/close every collapsible admin section.
     * Section state is persisted client-side by assets/admin.js.
     */
    public static function collapseControls(): string
    {
        return '<div class="wctbp-section-controls" role="group" aria-label="' . esc_attr__('کنترل بخش‌های بازشو', 'woo-telegram-bale-publisher') . '">'
            . '<button type="button" class="button button-small" data-wctbp-open-all>' . esc_html__('باز کردن همه', 'woo-telegram-bale-publisher') . '</button>'
            . '<button type="button" class="button button-small" data-wctbp-close-all>' . esc_html__('بستن همه', 'woo-telegram-bale-publisher') . '</button>'
            . '</div>';
    }

    /**
     * Renders a stored UTC datetime as Persian/Jalali Tehran time, keeping the
     * raw UTC value in a data attribute for the JS twin (assets/datetime.js).
     */
    public static function dateTimeHtml(?string $utc, string $style = Dates::FORMAT_DATETIME): string
    {
        $raw = trim((string) $utc);
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return '<span class="wctbp-muted">—</span>';
        }
        $formatted = Dates::formatUtc($raw, $style);
        if ($formatted === '—') {
            return '<span class="wctbp-muted">—</span>';
        }
        return '<time class="wctbp-datetime" datetime="' . esc_attr($raw) . '" data-wctbp-utc="' . esc_attr($raw) . '" data-wctbp-utc-style="' . esc_attr($style) . '">' . esc_html($formatted) . '</time>';
    }

    public static function renderDashboard(): void
    {
        self::requireCap(self::CAP_PUBLISH);
        $destinations = Destinations::all();
        $active = 0;
        $verified = 0;
        $reconnect = 0;
        $inactive = 0;
        $unverified = 0;
        foreach ($destinations as $destination) {
            $isActive = (int) $destination->is_active === 1;
            if ($isActive) {
                $active++;
            } else {
                $inactive++;
            }
            $status = Destinations::connectionStatus($destination);
            if ($status === 'verified') {
                $verified++;
            } elseif ($status === 'needs_reconnect') {
                $reconnect++;
            } elseif ($status === 'unverified' && $isActive) {
                $unverified++;
            }
        }
        $states = States::countByState();
        $statesSummary = States::summary();
        $providerStats = States::statsByProvider();
        $destinationStats = States::statsByDestination();
        $jobs = Queue::countsByStatus();
        $recent = Events::recent(8);
        $pendingJobs = (int) ($jobs['pending'] ?? 0) + (int) ($jobs['running'] ?? 0);
        $failedJobs = (int) ($jobs['failed'] ?? 0);
        $needsReview = (int) ($states['unknown'] ?? 0) + (int) ($states['needs_review'] ?? 0) + (int) ($states['needs_action'] ?? 0)
            + (int) ($jobs['unknown'] ?? 0) + (int) ($jobs['needs_review'] ?? 0);

        echo '<div class="wrap wctbp-wrap">';
        self::renderNotices();
        self::pageHeader(
            __('داشبورد تلگرام و بله', 'woo-telegram-bale-publisher'),
            __('منبع قیمت، محصول و موجودی فقط ووکامرس است؛ این افزونه پیام‌ها را در چند کانال مستقل منتشر و همگام می‌کند.', 'woo-telegram-bale-publisher')
        );
        if ($reconnect > 0) {
            echo '<div class="notice notice-error wctbp-notice"><p>'
                . esc_html(sprintf(
                    /* translators: %d: number of destinations whose stored token cannot be decrypted. */
                    __('توکن ذخیره‌شده در %d کانال قابل رمزگشایی نیست (مثلاً پس از تغییر AUTH_KEY). تا ورود مجدد توکن، ارسالی انجام نمی‌شود.', 'woo-telegram-bale-publisher'),
                    $reconnect
                ))
                . ' <a class="button" href="' . esc_url(self::pageUrl('wctbp-channels')) . '">' . esc_html__('مدیریت کانال‌ها', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }
        if ($inactive > 0) {
            echo '<div class="notice notice-warning wctbp-notice"><p>'
                . esc_html(sprintf(
                    /* translators: %d: number of inactive destinations. */
                    __('%d کانال غیرفعال است؛ پیش‌نمایش نمایش داده می‌شود اما انتشار در آن مسدود است.', 'woo-telegram-bale-publisher'),
                    $inactive
                ))
                . ' <a class="button" href="' . esc_url(self::pageUrl('wctbp-channels')) . '">' . esc_html__('مشاهده کانال‌ها', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }

        echo '<div class="wctbp-cards">';
        self::statCard(
            __('وضعیت اتصال کانال‌ها', 'woo-telegram-bale-publisher'),
            $active . ' / ' . count($destinations),
            __('تأییدشده: ', 'woo-telegram-bale-publisher') . $verified
                . ' · ' . __('تست‌نشده: ', 'woo-telegram-bale-publisher') . $unverified
                . ' · ' . __('نیازمند اتصال مجدد: ', 'woo-telegram-bale-publisher') . $reconnect
                . ' · ' . __('غیرفعال: ', 'woo-telegram-bale-publisher') . $inactive,
            self::pageUrl('wctbp-channels'),
            $reconnect > 0 ? 'warning' : ($active > 0 ? 'success' : 'neutral')
        );
        self::statCard(
            __('منتشرشده', 'woo-telegram-bale-publisher'),
            (string) (int) ($statesSummary['total_publications'] ?? 0),
            __('کل انتشارهای دارای شناسه پیام راه دور در همه کانال‌ها (یک محصول در دو کانال = دو انتشار)', 'woo-telegram-bale-publisher'),
            self::pageUrl('wctbp-products', ['state' => 'published']),
            'success'
        );
        self::statCard(
            __('عملیات در انتظار', 'woo-telegram-bale-publisher'),
            (string) $pendingJobs,
            __('در انتظار: ', 'woo-telegram-bale-publisher') . (int) ($jobs['pending'] ?? 0)
                . ' · ' . __('در حال ارسال: ', 'woo-telegram-bale-publisher') . (int) ($jobs['running'] ?? 0),
            self::pageUrl('wctbp-queue'),
            'info'
        );
        self::statCard(
            __('نیازمند بررسی / خطا', 'woo-telegram-bale-publisher'),
            (string) ($needsReview + $failedJobs),
            __('نامشخص یا نیازمند بررسی: ', 'woo-telegram-bale-publisher') . $needsReview
                . ' · ' . __('ناموفق: ', 'woo-telegram-bale-publisher') . $failedJobs,
            self::pageUrl('wctbp-queue'),
            ($needsReview + $failedJobs) > 0 ? 'error' : 'neutral'
        );
        echo '</div>';

        echo '<details class="wctbp-panel wctbp-provider-stats wctbp-section" id="wctbp-provider-stats" data-wctbp-section="dashboard-provider-stats" open>';
        echo '<summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('آمار مستقل تلگرام و بله', 'woo-telegram-bale-publisher') . '</span> <span class="wctbp-muted">' . esc_html__('(روی هر کارت برای جزئیات کامل بزنید)', 'woo-telegram-bale-publisher') . '</span></summary>';
        echo '<p class="description">' . esc_html__('هر عدد فقط از ردیف‌های واقعی وضعیت محصول/تنوع همان پیام‌رسان و کانال‌های خودش در پایگاه‌داده و شناسه پیام راه دور محاسبه می‌شود؛ اعداد تلگرام و بله هرگز با هم ترکیب نمی‌شوند. برای دیدن فهرست فیلترشده روی هر عدد کلیک کنید.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<div class="wctbp-grid-2 wctbp-provider-stat-grid">';
        foreach (Plugin::providers() as $provider) {
            $ps = $providerStats[$provider] ?? ['published' => 0, 'unpublished' => 0, 'needs_sync' => 0, 'error' => 0, 'needs_action' => 0, 'total' => 0];
            $providerLabel = Plugin::providerLabel($provider);
            echo '<details class="wctbp-subpanel wctbp-provider-stat" data-provider="' . esc_attr($provider) . '" data-wctbp-section="provider-stat-' . esc_attr($provider) . '">';
            echo '<summary class="wctbp-provider-stat-summary">';
            echo '<span class="wctbp-provider-stat-title">' . esc_html($providerLabel) . '</span>';
            echo '<span class="wctbp-provider-stat-compact">';
            echo '<span class="wctbp-compact-stat wctbp-compact-success">' . esc_html(sprintf(
                /* translators: %d: number of published messages. */
                __('منتشرشده: %d', 'woo-telegram-bale-publisher'),
                (int) $ps['published']
            )) . '</span>';
            echo '<span class="wctbp-compact-stat wctbp-compact-muted">' . esc_html(sprintf(
                /* translators: %d: number of unpublished messages. */
                __('منتشرنشده: %d', 'woo-telegram-bale-publisher'),
                (int) $ps['unpublished']
            )) . '</span>';
            echo '<span class="wctbp-compact-stat wctbp-compact-warning">' . esc_html(sprintf(
                /* translators: %d: number needing sync. */
                __('نیازمند همگام‌سازی: %d', 'woo-telegram-bale-publisher'),
                (int) $ps['needs_sync']
            )) . '</span>';
            echo '<span class="wctbp-compact-stat wctbp-compact-error">' . esc_html(sprintf(
                /* translators: %d: number of errors. */
                __('دارای خطا: %d', 'woo-telegram-bale-publisher'),
                (int) $ps['error']
            )) . '</span>';
            echo '</span></summary>';
            echo '<div class="wctbp-provider-stat-details">';
            echo '<h2 class="wctbp-provider-stat-heading">' . esc_html($providerLabel) . '</h2><div class="wctbp-provider-stat-links">';
            $items = [
                ['published', __('منتشرشده', 'woo-telegram-bale-publisher'), (int) $ps['published'], __('وضعیت منتشرشده با شناسه پیام راه دور معتبر', 'woo-telegram-bale-publisher'), ['provider' => $provider, 'state' => 'published'], 'success'],
                ['unpublished', __('منتشرنشده', 'woo-telegram-bale-publisher'), (int) $ps['unpublished'], __('منتشرنشده یا حذف‌شده از کانال', 'woo-telegram-bale-publisher'), ['provider' => $provider, 'state' => 'unpublished'], 'muted'],
                ['needs_sync', __('نیازمند همگام‌سازی', 'woo-telegram-bale-publisher'), (int) $ps['needs_sync'], __('در انتظار، ناموفق، نامشخص، نیازمند بررسی/اقدام یا دارای خطای ثبت‌شده', 'woo-telegram-bale-publisher'), ['provider' => $provider, 'needs_sync' => '1'], 'warning'],
                ['error', __('دارای خطا', 'woo-telegram-bale-publisher'), (int) $ps['error'], __('دارای متن خطای آخر یا وضعیت ناموفق/نامشخص/نیازمند اقدام', 'woo-telegram-bale-publisher'), ['provider' => $provider, 'error' => '1'], 'error'],
            ];
            foreach ($items as [$key, $label, $value, $hint, $args, $tone]) {
                echo '<a class="wctbp-stat-link wctbp-stat-' . esc_attr($tone) . '" data-stat="' . esc_attr($key) . '" href="' . esc_url(self::pageUrl('wctbp-products', $args)) . '" title="' . esc_attr($hint) . '">';
                echo '<span class="wctbp-stat-label">' . esc_html($label) . '</span><strong class="wctbp-stat-value">' . esc_html((string) $value) . '</strong>';
                echo '<small class="wctbp-stat-hint">' . esc_html($hint) . '</small></a>';
            }
            echo '</div>';
            if ((int) $ps['needs_action'] > 0) {
                echo '<p><a href="' . esc_url(self::pageUrl('wctbp-products', ['provider' => $provider, 'state' => 'needs_action'])) . '">' . esc_html(sprintf(
                    /* translators: 1: provider label, 2: count. */
                    __('%1$s: %2$d مورد نیازمند اقدام دستی', 'woo-telegram-bale-publisher'),
                    $providerLabel,
                    (int) $ps['needs_action']
                )) . '</a></p>';
            }
            // Per-destination breakdown: each channel's numbers come only
            // from that channel's own rows.
            $providerDestinations = Destinations::all(false, $provider);
            echo '<h3>' . esc_html__('تفکیک کانال‌های این پیام‌رسان', 'woo-telegram-bale-publisher') . '</h3>';
            if (!$providerDestinations) {
                echo '<p class="wctbp-muted">' . esc_html__('هنوز کانالی برای این پیام‌رسان ثبت نشده است.', 'woo-telegram-bale-publisher') . '</p>';
            } else {
                echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr>';
                echo '<th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('منتشرشده', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('منتشرنشده', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('نیازمند همگام‌سازی', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('دارای خطا', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
                foreach ($providerDestinations as $destination) {
                    $ds = $destinationStats[(int) $destination->id] ?? ['published' => 0, 'unpublished' => 0, 'needs_sync' => 0, 'error' => 0, 'needs_action' => 0, 'total' => 0];
                    echo '<tr>';
                    echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html((string) $destination->label) . (((int) $destination->is_active === 1) ? '' : ' ' . wp_kses_post(self::badge(__('غیرفعال', 'woo-telegram-bale-publisher'), 'muted'))) . '</td>';
                    echo '<td data-label="' . esc_attr__('منتشرشده', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) $ds['published']) . '</td>';
                    echo '<td data-label="' . esc_attr__('منتشرنشده', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) $ds['unpublished']) . '</td>';
                    echo '<td data-label="' . esc_attr__('نیازمند همگام‌سازی', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) $ds['needs_sync']) . '</td>';
                    echo '<td data-label="' . esc_attr__('دارای خطا', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) $ds['error']) . '</td>';
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '</div></details>';
        }
        echo '</div>';
        echo '<div class="wctbp-global-stats">';
        $globalItems = [
            [__('محصولات/تنوع‌های یکتای مدیریت‌شده', 'woo-telegram-bale-publisher'), (int) ($statesSummary['unique_products'] ?? 0), ['managed' => '1'], __('تعداد جفت‌های یکتای محصول/تنوع دارای حداقل یک ردیف وضعیت در هر کانال (شامل کانال‌های غیرفعال؛ کانال‌های حذف‌شده محاسبه نمی‌شوند)', 'woo-telegram-bale-publisher')],
            [__('کل انتشارها', 'woo-telegram-bale-publisher'), (int) ($statesSummary['total_publications'] ?? 0), ['state' => 'published'], __('تعداد پیام‌های منتشرشده با شناسه راه دور در همه کانال‌ها', 'woo-telegram-bale-publisher')],
            [__('عملیات در انتظار', 'woo-telegram-bale-publisher'), $pendingJobs, [], __('کارهای صف با وضعیت در انتظار یا در حال ارسال', 'woo-telegram-bale-publisher')],
            [__('عملیات نیازمند اقدام', 'woo-telegram-bale-publisher'), (int) ($statesSummary['needs_action'] ?? 0), ['state' => 'needs_action'], __('مواردی که همگام‌سازی خودکار آن‌ها متوقف و نیازمند تصمیم دستی مدیر است', 'woo-telegram-bale-publisher')],
            [__('زمان‌بندی‌های فعال', 'woo-telegram-bale-publisher'), Schedules::countActive(), [], __('زمان‌بندی‌های در انتظار، در صف یا در حال اجرا', 'woo-telegram-bale-publisher')],
        ];
        foreach ($globalItems as [$label, $value, $args, $hint]) {
            $url = $args ? self::pageUrl('wctbp-products', $args) : self::pageUrl('wctbp-queue');
            if ($label === __('زمان‌بندی‌های فعال', 'woo-telegram-bale-publisher')) {
                $url = self::pageUrl('wctbp-schedules');
            }
            echo '<a class="wctbp-global-stat" href="' . esc_url($url) . '" title="' . esc_attr($hint) . '"><span>' . esc_html($label) . '</span><strong>' . esc_html((string) $value) . '</strong><small>' . esc_html($hint) . '</small></a>';
        }
        echo '</div>';
        echo '<details class="wctbp-definitions wctbp-section" data-wctbp-section="dashboard-definitions"><summary>' . esc_html__('تعریف دقیق شاخص‌ها و محدودیت‌ها', 'woo-telegram-bale-publisher') . '</summary><ul>';
        echo '<li>' . esc_html__('محصول ساده یک ردیف وضعیت دارد؛ محصول متغیر خودش مستقل منتشر نمی‌شود و هر تنوع جداگانه شمرده و منتشر می‌شود. متغیر بدون تنوع منتشر نمی‌شود.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('وضعیت «نامشخص» یعنی پاسخ API مبهم بوده و هرگز خودکار تکرار نمی‌شود؛ «نیازمند بررسی» یعنی نتیجه پیش از توقف نیازمند بررسی است؛ «نیازمند اقدام دستی» یعنی ویرایش/رسانه رد شده و پیام قبلی حفظ شده و همگام‌سازی خودکار متوقف است.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('کانال غیرفعال در آمار وضعیت‌ها می‌ماند اما انتشار در آن مسدود است. ردیف‌های مربوط به کانال حذف‌شده در آمار هر پیام‌رسان شمرده نمی‌شوند. محصول حذف‌شده/نامعتبر ممکن است ردیف تاریخی داشته باشد اما در فهرست محصولات قابل انتشار دیده نمی‌شود.', 'woo-telegram-bale-publisher') . '</li>';
        echo '</ul></details>';
        echo '</details>';

        if (!$destinations) {
            echo '<div class="notice notice-warning wctbp-notice"><p>'
                . esc_html__('هنوز کانالی ثبت نشده است. از صفحه «کانال‌ها» یک ربات تلگرام یا بله اضافه کنید و اتصال را تست کنید.', 'woo-telegram-bale-publisher')
                . ' <a class="button button-primary" href="' . esc_url(self::pageUrl('wctbp-channels')) . '">' . esc_html__('افزودن کانال', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }

        echo '<div class="wctbp-grid-2">';
        echo '<section class="wctbp-panel"><h2>' . esc_html__('گام‌های بعدی', 'woo-telegram-bale-publisher') . '</h2><ol class="wctbp-steps">';
        if (!$destinations) {
            echo '<li><a href="' . esc_url(self::pageUrl('wctbp-channels')) . '">' . esc_html__('یک کانال تلگرام یا بله ثبت کنید و توکن ربات را وارد کنید.', 'woo-telegram-bale-publisher') . '</a></li>';
        } else {
            if ($reconnect > 0) {
                echo '<li><a href="' . esc_url(self::pageUrl('wctbp-channels')) . '">' . esc_html__('توکن کانال‌های نیازمند اتصال مجدد را دوباره وارد و ذخیره کنید.', 'woo-telegram-bale-publisher') . '</a></li>';
            }
            if ($unverified > 0) {
                echo '<li><a href="' . esc_url(self::pageUrl('wctbp-channels')) . '">' . esc_html__('اتصال کانال‌های تست‌نشده را با دکمه «تست اتصال» تأیید کنید.', 'woo-telegram-bale-publisher') . '</a></li>';
            }
        }
        echo '<li><a href="' . esc_url(self::pageUrl('wctbp-products')) . '">' . esc_html__('در صفحه «محصولات» جست‌وجو کنید، مقصد را انتخاب کنید، پیش‌نمایش بگیرید و منتشر کنید.', 'woo-telegram-bale-publisher') . '</a></li>';
        if ($pendingJobs > 0 || $needsReview > 0 || $failedJobs > 0) {
            echo '<li><a href="' . esc_url(self::pageUrl('wctbp-queue')) . '">' . esc_html__('صف عملیات و خطاهای نیازمند بررسی را در بخش «صف عملیات» پیگیری کنید.', 'woo-telegram-bale-publisher') . '</a></li>';
        }
        if ($pendingJobs === 0 && $needsReview === 0 && $failedJobs === 0 && $destinations && $unverified === 0 && $reconnect === 0) {
            echo '<li>' . esc_html__('همه‌چیز آماده است؛ محصولی را جست‌وجو کرده و در کانال‌های فعال منتشر کنید.', 'woo-telegram-bale-publisher') . '</li>';
        }
        echo '</ol>';
        echo '<p class="wctbp-button-row"><a class="button button-primary" href="' . esc_url(self::pageUrl('wctbp-products')) . '">' . esc_html__('رفتن به محصولات', 'woo-telegram-bale-publisher') . '</a> '
            . '<a class="button" href="' . esc_url(self::pageUrl('wctbp-schedules')) . '">' . esc_html__('زمان‌بندی انتشار', 'woo-telegram-bale-publisher') . '</a> '
            . '<a class="button" href="' . esc_url(self::pageUrl('wctbp-templates')) . '">' . esc_html__('مدیریت قالب‌ها', 'woo-telegram-bale-publisher') . '</a></p></section>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('وضعیت صف', 'woo-telegram-bale-publisher') . '</h2>';
        self::renderJobCounts($jobs);
        echo '<p><a class="button" href="' . esc_url(self::pageUrl('wctbp-queue')) . '">' . esc_html__('مدیریت صف', 'woo-telegram-bale-publisher') . '</a></p></section>';
        echo '</div>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('فعالیت‌های اخیر', 'woo-telegram-bale-publisher') . '</h2>';
        self::renderEventTable($recent);
        echo '<p><a class="button link" href="' . esc_url(self::pageUrl('wctbp-history')) . '">' . esc_html__('مشاهده همه رخدادها', 'woo-telegram-bale-publisher') . '</a></p></section>';
        echo '</div>';
    }

    private static function statCard(string $label, string $value, string $hint = '', string $url = '', string $tone = 'neutral'): void
    {
        if ($url !== '') {
            echo '<a class="wctbp-card wctbp-card-' . esc_attr($tone) . '" href="' . esc_url($url) . '">';
        } else {
            echo '<div class="wctbp-card wctbp-card-' . esc_attr($tone) . '">';
        }
        echo '<span class="wctbp-card-label">' . esc_html($label) . '</span>';
        echo '<strong class="wctbp-card-value">' . esc_html($value) . '</strong>';
        if ($hint !== '') {
            echo '<span class="wctbp-card-hint">' . esc_html($hint) . '</span>';
        }
        echo $url !== '' ? '</a>' : '</div>';
    }

    /** @param array<string,int> $jobs */
    public static function renderJobCounts(array $jobs): void
    {
        if (!$jobs) {
            echo '<p class="wctbp-muted">' . esc_html__('هنوز کاری در صف ثبت نشده است.', 'woo-telegram-bale-publisher') . '</p>';
            return;
        }
        echo '<ul class="wctbp-inline-list">';
        foreach ($jobs as $status => $count) {
            echo '<li>' . wp_kses_post(self::jobStatusLabel((string) $status)) . ' <strong>' . esc_html((string) $count) . '</strong></li>';
        }
        echo '</ul>';
    }

    /** @param object[] $events */
    public static function renderEventTable(array $events): void
    {
        if (!$events) {
            echo '<p class="wctbp-muted">' . esc_html__('رخدادی ثبت نشده است.', 'woo-telegram-bale-publisher') . '</p>';
            return;
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr>';
        echo '<th>' . esc_html__('زمان (تهران)', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('شدت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('رخداد', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('مرجع', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        $severityTone = ['info' => 'info', 'warning' => 'warning', 'error' => 'error'];
        foreach ($events as $event) {
            $refs = [];
            if ((int) ($event->destination_id ?? 0) > 0) {
                $destination = Destinations::get((int) $event->destination_id);
                /* translators: %d: destination ID when the destination no longer exists. */
                $refs[] = $destination ? (string) $destination->label : sprintf(__('کانال #%d', 'woo-telegram-bale-publisher'), (int) $event->destination_id);
            }
            if ((int) ($event->product_id ?? 0) > 0) {
                $refs[] = self::productLabel((int) $event->product_id, (int) ($event->variation_id ?? 0));
            }
            $severity = (string) $event->severity;
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('زمان (تهران)', 'woo-telegram-bale-publisher') . '" class="wctbp-nowrap">' . wp_kses_post(self::dateTimeHtml((string) $event->created_at)) . '</td>';
            echo '<td data-label="' . esc_attr__('شدت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(self::badge(self::severityLabel($severity), $severityTone[$severity] ?? 'neutral')) . '</td>';
            echo '<td data-label="' . esc_attr__('رخداد', 'woo-telegram-bale-publisher') . '">' . esc_html(self::eventLabel((string) $event->event)) . '</td>';
            echo '<td data-label="' . esc_attr__('پیام', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($event->message ?? '')) . '</td>';
            echo '<td data-label="' . esc_attr__('مرجع', 'woo-telegram-bale-publisher') . '">' . esc_html($refs ? implode(' · ', $refs) : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
