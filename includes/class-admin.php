<?php
/**
 * Admin bootstrap, shared guards, nonce/capability helpers and dashboard.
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
    public const PAGES = [
        'wctbp' => ['داشبورد تلگرام و بله', 'wctbp_publish_products'],
        'wctbp-channels' => ['مقصدها', 'wctbp_manage_channels'],
        'wctbp-products' => ['محصولات و انتشار', 'wctbp_publish_products'],
        'wctbp-templates' => ['قالب پیام‌ها', 'wctbp_manage_channels'],
        'wctbp-queue' => ['صف و عملیات', 'wctbp_publish_products'],
        'wctbp-history' => ['تاریخچه و گزارش', 'wctbp_publish_products'],
        'wctbp-settings' => ['تنظیمات و مهاجرت', 'wctbp_manage_channels'],
    ];

    public static function register(): void
    {
        add_action('admin_menu', [self::class, 'menu']);
        add_action('admin_enqueue_scripts', [self::class, 'assets']);
        Admin_Destinations::registerHooks();
        Admin_Templates::registerHooks();
        Admin_Products::registerHooks();
        Admin_Queue::registerHooks();
        Admin_Settings::registerHooks();
    }

    public static function menu(): void
    {
        $main = self::PAGES['wctbp'];
        add_menu_page(
            $main[0],
            __('تلگرام و بله', 'woo-telegram-bale-publisher'),
            $main[1],
            'wctbp',
            [self::class, 'renderDashboard'],
            'dashicons-megaphone',
            56
        );
        foreach (self::PAGES as $slug => [$title, $cap]) {
            if ($slug === 'wctbp') {
                continue;
            }
            add_submenu_page('wctbp', $title, $title, $cap, $slug, self::renderer($slug));
        }
    }

    /** @return callable */
    private static function renderer(string $slug): callable
    {
        return match ($slug) {
            'wctbp-channels' => [Admin_Destinations::class, 'render'],
            'wctbp-products' => [Admin_Products::class, 'render'],
            'wctbp-templates' => [Admin_Templates::class, 'render'],
            'wctbp-queue' => [Admin_Queue::class, 'renderQueue'],
            'wctbp-history' => [Admin_Queue::class, 'renderHistory'],
            'wctbp-settings' => [Admin_Settings::class, 'render'],
            default => [self::class, 'renderDashboard'],
        };
    }

    public static function assets(string $hook): void
    {
        if (!str_contains($hook, 'wctbp')) {
            return;
        }
        wp_enqueue_style('wctbp-admin', WCTBP_URL . 'assets/admin.css', [], WCTBP_VERSION);
        wp_enqueue_script('wctbp-admin', WCTBP_URL . 'assets/admin.js', [], WCTBP_VERSION, true);
        wp_localize_script('wctbp-admin', 'WCTBP_ADMIN', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'searchNonce' => wp_create_nonce('wctbp_product_search'),
            'confirmDelete' => __('این عملیات حذف/توقف را انجام می‌دهد. مطمئن هستید؟', 'woo-telegram-bale-publisher'),
            'searchPlaceholder' => __('شماره یا نام محصول را وارد کنید…', 'woo-telegram-bale-publisher'),
            'noResults' => __('محصولی پیدا نشد.', 'woo-telegram-bale-publisher'),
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
        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html((string) $notice['message']) . '</p></div>';
    }

    /**
     * Prints standard hidden nonce field for admin-post forms.
     */
    public static function nonceField(string $action): void
    {
        wp_nonce_field($action, self::NONCE);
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
            'pending' => [__('در صف', 'woo-telegram-bale-publisher'), 'info'],
            'published' => [__('منتشرشده', 'woo-telegram-bale-publisher'), 'success'],
            'unpublished' => [__('متوقف/حذف‌شده', 'woo-telegram-bale-publisher'), 'muted'],
            'failed' => [__('ناموفق', 'woo-telegram-bale-publisher'), 'error'],
            'unknown' => [__('نامشخص (نیازمند بررسی)', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_review' => [__('نیازمند بازبینی', 'woo-telegram-bale-publisher'), 'warning'],
        ];
        $entry = $map[$state] ?? [__('نامشخص', 'woo-telegram-bale-publisher'), 'neutral'];
        return self::badge($entry[0], $entry[1]);
    }

    public static function jobStatusLabel(string $status): string
    {
        $map = [
            'pending' => [__('در انتظار', 'woo-telegram-bale-publisher'), 'info'],
            'running' => [__('در حال اجرا', 'woo-telegram-bale-publisher'), 'info'],
            'success' => [__('موفق', 'woo-telegram-bale-publisher'), 'success'],
            'failed' => [__('ناموفق', 'woo-telegram-bale-publisher'), 'error'],
            'unknown' => [__('نامشخص', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_review' => [__('نیازمند بازبینی', 'woo-telegram-bale-publisher'), 'warning'],
            'canceled' => [__('لغوشده', 'woo-telegram-bale-publisher'), 'muted'],
        ];
        $entry = $map[$status] ?? [$status, 'neutral'];
        return self::badge($entry[0], $entry[1]);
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
        echo '<div class="wctbp-header"><h1>' . esc_html($title) . '</h1>';
        if ($description !== '') {
            echo '<p class="wctbp-sub">' . esc_html($description) . '</p>';
        }
        echo '</div>';
    }

    public static function renderDashboard(): void
    {
        self::requireCap(self::CAP_PUBLISH);
        $destinations = Destinations::all();
        $active = 0;
        $verified = 0;
        $reconnect = 0;
        foreach ($destinations as $destination) {
            if ((int) $destination->is_active === 1) {
                $active++;
            }
            $status = Destinations::connectionStatus($destination);
            if ($status === 'verified') {
                $verified++;
            } elseif ($status === 'needs_reconnect') {
                $reconnect++;
            }
        }
        $states = States::countByState();
        $jobs = Queue::countsByStatus();
        $recent = Events::recent(10);
        echo '<div class="wrap wctbp-wrap">';
        self::renderNotices();
        self::pageHeader(
            __('داشبورد انتشار تلگرام و بله', 'woo-telegram-bale-publisher'),
            __('منبع قیمت، محصول و موجودی فقط ووکامرس است؛ این افزونه پیام‌ها را در چند کانال مستقل منتشر و همگام می‌کند.', 'woo-telegram-bale-publisher')
        );
        if ($reconnect > 0) {
            echo '<div class="notice notice-error"><p>'
                . esc_html(sprintf(
                    /* translators: %d: number of destinations whose stored token cannot be decrypted. */
                    __('توکن ذخیره‌شده در %d مقصد قابل رمزگشایی نیست (مثلاً پس از تغییر AUTH_KEY). تا ورود مجدد توکن، ارسالی انجام نمی‌شود.', 'woo-telegram-bale-publisher'),
                    $reconnect
                ))
                . ' <a class="button" href="' . esc_url(admin_url('admin.php?page=wctbp-channels')) . '">' . esc_html__('مقصدها', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }
        echo '<div class="wctbp-cards">';
        self::statCard(
            __('مقصدهای فعال', 'woo-telegram-bale-publisher'),
            $active . ' / ' . count($destinations),
            __('تأییدشده: ', 'woo-telegram-bale-publisher') . $verified
                . ($reconnect > 0 ? ' · ' . __('نیازمند ورود مجدد توکن: ', 'woo-telegram-bale-publisher') . $reconnect : '')
        );
        self::statCard(__('منتشرشده', 'woo-telegram-bale-publisher'), (string) ($states['published'] ?? 0), __('در همه مقصدها', 'woo-telegram-bale-publisher'));
        self::statCard(__('نیازمند بررسی', 'woo-telegram-bale-publisher'), (string) (($states['unknown'] ?? 0) + ($states['needs_review'] ?? 0)), __('نامشخص یا بازبینی', 'woo-telegram-bale-publisher'));
        self::statCard(__('صف در انتظار/جاری', 'woo-telegram-bale-publisher'), (string) (($jobs['pending'] ?? 0) + ($jobs['running'] ?? 0)), __('ناموفق: ', 'woo-telegram-bale-publisher') . (int) ($jobs['failed'] ?? 0));
        echo '</div>';

        if (!$destinations) {
            echo '<div class="notice notice-warning"><p>'
                . esc_html__('هنوز مقصدی ثبت نشده است. از صفحه «مقصدها» یک ربات تلگرام یا بله اضافه کنید و اتصال را تست کنید.', 'woo-telegram-bale-publisher')
                . ' <a class="button button-primary" href="' . esc_url(admin_url('admin.php?page=wctbp-channels')) . '">' . esc_html__('افزودن مقصد', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }

        echo '<div class="wctbp-grid-2">';
        echo '<section class="wctbp-panel"><h2>' . esc_html__('گام‌های شروع', 'woo-telegram-bale-publisher') . '</h2><ol class="wctbp-steps">';
        echo '<li>' . esc_html__('در صفحه «مقصدها» ربات و کانال را ثبت و با دکمه تست، اتصال را تأیید کنید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('در «قالب پیام‌ها» متن را تنظیم کنید؛ قالب پیش‌فرض و شخصی‌سازی هر محصول اختیاری است.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('در «محصولات» جست‌وجو کنید، پیش‌نمایش بگیرید و در مقصد دلخواه منتشر کنید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('تغییرات بعدی قیمت/موجودی/محتوا به‌صورت خودکار با صف امن ویرایش می‌شوند؛ نتیجه نامشخص هرگز خودکار تکرار نمی‌شود.', 'woo-telegram-bale-publisher') . '</li>';
        echo '</ol></section>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('وضعیت صف', 'woo-telegram-bale-publisher') . '</h2>';
        self::renderJobCounts($jobs);
        echo '<p><a class="button" href="' . esc_url(admin_url('admin.php?page=wctbp-queue')) . '">' . esc_html__('مدیریت صف', 'woo-telegram-bale-publisher') . '</a></p></section>';
        echo '</div>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('آخرین رخدادها', 'woo-telegram-bale-publisher') . '</h2>';
        self::renderEventTable($recent);
        echo '</section>';
        echo '<p class="wctbp-muted">' . esc_html__('توجه: همه تست‌های این نسخه با سرویس شبیه‌سازی‌شده HTTP انجام شده است و تست زنده API تلگرام/بله نیازمند توکن و کانال آزمایشی است.', 'woo-telegram-bale-publisher') . '</p>';
        echo '</div>';
    }

    private static function statCard(string $label, string $value, string $hint = ''): void
    {
        echo '<div class="wctbp-card"><span class="wctbp-card-label">' . esc_html($label) . '</span><strong class="wctbp-card-value">' . esc_html($value) . '</strong>';
        if ($hint !== '') {
            echo '<span class="wctbp-card-hint">' . esc_html($hint) . '</span>';
        }
        echo '</div>';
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
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr>';
        echo '<th>' . esc_html__('زمان (UTC)', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('شدت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('رخداد', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('مقصد/کار/محصول', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        $severityTone = ['info' => 'info', 'warning' => 'warning', 'error' => 'error'];
        foreach ($events as $event) {
            $refs = [];
            if ((int) ($event->destination_id ?? 0) > 0) {
                $refs[] = __('مقصد', 'woo-telegram-bale-publisher') . ' #' . (int) $event->destination_id;
            }
            if ((int) ($event->job_id ?? 0) > 0) {
                $refs[] = __('کار', 'woo-telegram-bale-publisher') . ' #' . (int) $event->job_id;
            }
            if ((int) ($event->product_id ?? 0) > 0) {
                $refs[] = __('محصول', 'woo-telegram-bale-publisher') . ' #' . (int) $event->product_id;
            }
            echo '<tr>';
            echo '<td dir="ltr">' . esc_html((string) $event->created_at) . '</td>';
            echo '<td>' . wp_kses_post(self::badge((string) $event->severity, $severityTone[(string) $event->severity] ?? 'neutral')) . '</td>';
            echo '<td><code>' . esc_html((string) $event->event) . '</code></td>';
            echo '<td>' . esc_html((string) ($event->message ?? '')) . '</td>';
            echo '<td>' . esc_html($refs ? implode(' · ', $refs) : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div>';
    }
}
