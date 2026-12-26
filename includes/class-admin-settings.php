<?php
/**
 * Settings, diagnostics and explicit one-time migration wizard.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Settings
{
    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_save_settings', [self::class, 'handleSaveSettings']);
        add_action('admin_post_wctbp_migration_run', [self::class, 'handleMigrationRun']);
    }

    public static function handleSaveSettings(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_settings');
        $delete = !empty($_POST['delete_data_on_uninstall']) ? 'yes' : 'no';
        if ($delete === 'yes' && empty($_POST['confirm_delete'])) {
            Admin::flash('error', __('برای فعال‌کردن حذف داده در Uninstall باید کادر تأیید صریح را علامت بزنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-settings');
        }
        $previous = (string) get_option(Install::DELETE_OPTION, 'no');
        update_option(Install::DELETE_OPTION, $delete, false);
        Events::log('settings_saved', 'info', $delete === 'yes'
            ? 'گزینه حذف داده این افزونه در Uninstall فعال شد.'
            : 'گزینه حذف داده این افزونه در Uninstall غیرفعال شد.', []);
        if ($previous !== $delete) {
            Admin::flash('success', $delete === 'yes'
                ? __('فعال شد: هنگام حذف افزونه، فقط داده‌های همین افزونه حذف می‌شود. داده osh_* هرگز لمس نمی‌شود.', 'woo-telegram-bale-publisher')
                : __('غیرفعال شد: هنگام حذف افزونه، داده‌های این افزونه حفظ می‌شود.', 'woo-telegram-bale-publisher'));
        } else {
            Admin::flash('info', __('تنظیمات ذخیره شد (بدون تغییر).', 'woo-telegram-bale-publisher'));
        }
        Admin::redirect('wctbp-settings');
    }

    public static function handleMigrationRun(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_migration_run');
        if (empty($_POST['confirm_ready'])) {
            Admin::flash('error', __('تأیید صریح مهاجرت را علامت بزنید: پشتیبان تهیه شده و افزونه قدیمی غیرفعال است.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-migration');
        }
        $result = Migration::run();
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('اجرای مهاجرت ممکن نشد.', 'woo-telegram-bale-publisher')));
            Admin::redirect('wctbp-migration');
        }
        $state = is_array($result['state'] ?? null) ? $result['state'] : Migration::state();
        if (!empty($result['completed'])) {
            $parts = [];
            foreach ((array) ($state['summary'] ?? []) as $step => $summary) {
                $parts[] = sprintf('%s: %d', $step, (int) ($summary['imported'] ?? 0));
            }
            /* translators: %s: comma-separated list of migrated item counts. */
            Admin::flash('success', sprintf(__('مهاجرت یک‌باره کامل شد. موارد منتقل‌شده — %s. داده قدیمی osh_* بدون تغییر است.', 'woo-telegram-bale-publisher'), implode('، ', $parts)));
        } else {
            Admin::flash('info', __('دسته‌ای از مهاجرت اجرا شد و وضعیت ذخیره شد. برای ادامه دکمه اجرای دسته بعدی را بزنید.', 'woo-telegram-bale-publisher'));
        }
        Admin::redirect('wctbp-migration');
    }

    /**
     * @return array<int, array{0:string,1:string,2:string}>
     */
    private static function environmentRows(): array
    {
        $preflight = Migration::preflight();
        $cronOk = function_exists('as_schedule_single_action');
        return [
            [__('نسخه افزونه', 'woo-telegram-bale-publisher'), WCTBP_VERSION, 'ok'],
            [__('نسخه اسکیمای مستقل (بدون وابستگی به اسکیمای قدیمی)', 'woo-telegram-bale-publisher'), (string) get_option(Install::DB_OPTION, '—'), 'ok'],
            [__('نسخه وردپرس', 'woo-telegram-bale-publisher'), get_bloginfo('version'), 'ok'],
            [__('نسخه ووکامرس', 'woo-telegram-bale-publisher'), defined('WC_VERSION') ? (string) WC_VERSION : '—', 'ok'],
            [__('نسخه PHP', 'woo-telegram-bale-publisher'), PHP_VERSION, 'ok'],
            [__('رمزنگاری Sodium برای توکن‌ها', 'woo-telegram-bale-publisher'), Crypto::available() ? __('در دسترس', 'woo-telegram-bale-publisher') : __('در دسترس نیست — ذخیره توکن ناممکن است', 'woo-telegram-bale-publisher'), Crypto::available() ? 'ok' : 'error'],
            [__('Action Scheduler (زمان‌بندی پس‌زمینه)', 'woo-telegram-bale-publisher'), $cronOk ? __('در دسترس (گروه wctbp)', 'woo-telegram-bale-publisher') : __('در دسترس نیست؛ WP-Cron جایگزین می‌شود', 'woo-telegram-bale-publisher'), $cronOk ? 'ok' : 'warning'],
            [__('افزونه قدیمی سازگار (osh_*)', 'woo-telegram-bale-publisher'), !empty($preflight['legacy_plugin_active']) ? __('فعال — پیش از مهاجرت غیرفعال شود', 'woo-telegram-bale-publisher') : __('غیرفعال/نصب‌نشده', 'woo-telegram-bale-publisher'), !empty($preflight['legacy_plugin_active']) ? 'warning' : 'ok'],
        ];
    }

    private static function renderEnvironmentTable(): void
    {
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><tbody>';
        foreach (self::environmentRows() as [$label, $value, $tone]) {
            echo '<tr><th scope="row">' . esc_html($label) . '</th><td>' . wp_kses_post(Admin::badge($value, $tone)) . '</td></tr>';
        }
        echo '</tbody></table></div>';
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_MANAGE);
        $delete = (string) get_option(Install::DELETE_OPTION, 'no');
        $deleteYes = $delete === 'yes';
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('تنظیمات پیشرفته', 'woo-telegram-bale-publisher'),
            __('تنظیمات محدود و امن؛ هیچ قابلیت غیرپشتیبانی‌شده‌ای در این صفحه نمایش داده نمی‌شود.', 'woo-telegram-bale-publisher')
        );

        echo '<div class="wctbp-grid-2">';
        echo '<section class="wctbp-panel"><h2>' . esc_html__('وضعیت محیط و امنیت', 'woo-telegram-bale-publisher') . '</h2>';
        self::renderEnvironmentTable();
        echo '<p class="wctbp-muted">' . esc_html__('توکن ربات‌ها و رمز Worker با کلید مشتق‌شده از AUTH_KEY و کتابخانه Sodium رمزنگاری می‌شوند و در هیچ صفحه، گزارش، لاگ یا URL نمایش داده نمی‌شوند.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<details class="wctbp-section" data-wctbp-section="settings-security-details"><summary>' . esc_html__('توضیح کامل امنیت و دامنه قابلیت‌ها', 'woo-telegram-bale-publisher') . '</summary>';
        echo '<p class="wctbp-muted">' . esc_html__('متن خطاهای API پیش از ذخیره/نمایش پاک‌سازی می‌شوند و گواهی SSL در همه درخواست‌ها (از جمله مسیر Worker و پراکسی وردپرس) همیشه اعتبارسنجی می‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<h3>' . esc_html__('دامنه قابلیت‌های افزونه', 'woo-telegram-bale-publisher') . '</h3><ul class="wctbp-list">';
        foreach ([
            __('منبع قیمت/محصول/موجودی فقط ووکامرس (بدون قیمت کانال یا کمپین)', 'woo-telegram-bale-publisher'),
            __('چند کانال مستقل تلگرام و بله با توکن رمزنگاری‌شده و تست واقعی اتصال', 'woo-telegram-bale-publisher'),
            __('مسیرهای اتصال تلگرام: مستقیم، Cloudflare Worker شخصی مشتری، یا پراکسی HTTP استاندارد وردپرس؛ بله مستقل و همیشه مستقیم', 'woo-telegram-bale-publisher'),
            __('زمان‌بندی مستقل انتشار تلگرام و بله با تاریخ شمسی به وقت تهران روی همان صف Action Scheduler/WP-Cron', 'woo-telegram-bale-publisher'),
            __('صف پایدار با جلوگیری از ارسال تکراری، قفل، مهلت مالکیت، تلاش مجدد کنترل‌شده و توقف روی نتیجه نامشخص', 'woo-telegram-bale-publisher'),
            __('انتشار/ویرایش/توقف/انتشار مجدد، وضعیت هر محصول×کانال، تاریخچه و گزارش‌های پاک‌سازی‌شده', 'woo-telegram-bale-publisher'),
            __('قالب‌ها، شخصی‌سازی، عکس/ویدیو و کپشن، عملیات گروهی دسته‌ای و مهاجرت خواندنی یک‌باره', 'woo-telegram-bale-publisher'),
        ] as $feature) {
            echo '<li>' . esc_html($feature) . '</li>';
        }
        echo '</ul></details></section>';

        echo '<div class="wctbp-stack">';
        echo '<section class="wctbp-panel"><h2>' . esc_html__('حذف داده هنگام حذف افزونه (Uninstall)', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<p class="wctbp-warning">' . esc_html__('هشدار: فقط در صورت انتخاب صریح «بله» و علامت‌زدن تأیید، حذف افزونه همه جدول‌ها و داده‌های این افزونه (از جمله زمان‌بندی‌ها) را برای همیشه پاک می‌کند. پیش‌فرض «خیر» است.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="wctbp_save_settings">';
        Admin::nonceField('wctbp_save_settings');
        echo '<p><label><input type="checkbox" name="delete_data_on_uninstall" value="1" ' . checked($deleteYes, true, false) . '> ' . esc_html__('در صورت حذف افزونه، داده‌های مستقل این افزونه برای همیشه حذف شوند', 'woo-telegram-bale-publisher') . '</label></p>';
        echo '<p><label><input type="checkbox" name="confirm_delete" value="1"> ' . esc_html__('تأیید می‌کنم پیش از Uninstall پشتیبان گرفته‌ام و می‌دانم داده‌های این افزونه حذف می‌شوند (برای فعال‌کردن لازم است)', 'woo-telegram-bale-publisher') . '</label></p>';
        submit_button(__('ذخیره تنظیمات', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form>';
        echo '<p>' . wp_kses_post($deleteYes ? Admin::badge(__('حذف داده در Uninstall فعال است', 'woo-telegram-bale-publisher'), 'warning') : Admin::badge(__('داده‌ها در Uninstall حفظ می‌شوند', 'woo-telegram-bale-publisher'), 'success')) . '</p>';
        echo '<details class="wctbp-section" data-wctbp-section="settings-uninstall-details"><summary>' . esc_html__('توضیح دقیق حذف داده در Uninstall', 'woo-telegram-bale-publisher') . '</summary>';
        echo '<p>' . esc_html__('در حالت «بله»، Uninstall فقط جدول‌ها، Optionها، Transientها، متاها و زمان‌بندی‌های همین افزونه را حذف می‌کند و هیچ‌گاه به داده‌های osh_* یا محصول دیگر دست نمی‌زند.', 'woo-telegram-bale-publisher') . '</p></details>';
        echo '</section>';

        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="settings-backup" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('پشتیبان‌گیری و بازگردانی', 'woo-telegram-bale-publisher') . '</span></summary><ul class="wctbp-list">';
        echo '<li>' . esc_html__('پیش از هر به‌روزرسانی از پایگاه‌داده و پوشه wp-content پشتیبان کامل بگیرید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html(sprintf(
            /* translators: %s: plugin version in Persian digits. */
            __('ارتقای اسکیما در نسخه %s داده‌های موجود را حفظ می‌کند: مقصدها، توکن‌های رمزنگاری‌شده، وضعیت‌ها، صف، تاریخچه، زمان‌بندی‌ها و قالب‌های سفارشی دست‌نخورده می‌مانند و جدول/ستون‌های تازه بدون حذف داده افزوده می‌شوند.', 'woo-telegram-bale-publisher'),
            Dates::toPersianDigits(WCTBP_VERSION)
        )) . '</li>';
        echo '<li>' . esc_html__('جدول جدید زمان‌بندی‌ها (wctbp_schedules) در نسخه ۱.۴.۰ به‌صورت افزایشی ساخته می‌شود؛ هیچ پیام منتشرشده یا رکورد تاریخچه‌ای حذف نمی‌شود.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('برای بازگردانی به نسخه قبلی: افزونه را غیرفعال کنید، فایل‌های افزونه و پایگاه‌داده را از پشتیبان جایگزین کنید و کش را پاک کنید. گزینه داده‌های مستقل wctbp_* در این افزونه با پیشوند جدا ذخیره می‌شود.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('برای مهاجرت از داده‌های قدیمی osh_* یا عیب‌یابی، به صفحه «مهاجرت و عیب‌یابی» بروید.', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url(Admin::pageUrl('wctbp-migration')) . '">' . esc_html__('مهاجرت و عیب‌یابی', 'woo-telegram-bale-publisher') . '</a></li>';
        echo '</ul></details>';

        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="settings-cutover" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('راهنمای کوتاه Cutover', 'woo-telegram-bale-publisher') . '</span></summary><ol class="wctbp-steps">';
        echo '<li>' . esc_html__('از پایگاه‌داده و فایل‌ها پشتیبان کامل بگیرید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('افزونه قدیمی سازگار را غیرفعال کنید (نه حذف) و مطمئن شوید گزینه حذف داده آن خیر است.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('مهاجرت خواندنی یک‌باره این افزونه را اجرا کنید؛ پیش‌نیاز سخت غیرفعال بودن افزونه قدیمی است.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('کانال‌ها را تست اتصال کنید؛ وضعیت Verified قدیمی عمداً منتقل نمی‌شود. برای کانال تلگرام در صورت نیاز مسیر اتصال (مستقیم/Worker/پراکسی وردپرس) را انتخاب و دوباره تست کنید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('صف‌ها/وظیفه‌های قدیمی ناتمام فقط به‌عنوان تاریخچه/نیازمند بررسی منتقل می‌شوند و هرگز ادامه نمی‌یابند.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('در صورت استفاده از زمان‌بندی انتشار، صفحه «زمان‌بندی انتشار» را بررسی کنید؛ زمان‌بندی‌های جدید به وقت تهران ثبت و با همان Action Scheduler/WP-Cron اجرا می‌شوند.', 'woo-telegram-bale-publisher') . '</li>';
        echo '</ol></details>';
        echo '</div></div></div>';
    }

    public static function renderMigration(): void
    {
        Admin::requireCap(Admin::CAP_MANAGE);
        $preflight = Migration::preflight();
        $migration = $preflight['migration'];
        $migrationStatus = (string) ($migration['status'] ?? 'idle');
        $migrationStatusLabels = [
            'idle' => __('شروع‌نشده', 'woo-telegram-bale-publisher'),
            'running' => __('در حال اجرا', 'woo-telegram-bale-publisher'),
            'completed' => __('تکمیل‌شده', 'woo-telegram-bale-publisher'),
            'failed' => __('ناموفق', 'woo-telegram-bale-publisher'),
            'paused' => __('متوقف‌شده', 'woo-telegram-bale-publisher'),
        ];
        $migrationStatusLabel = $migrationStatusLabels[$migrationStatus] ?? $migrationStatus;
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('مهاجرت و عیب‌یابی', 'woo-telegram-bale-publisher'),
            __('ابزارهای تشخیصی و مهاجرت خواندنی یک‌باره از داده‌های قدیمی؛ هیچ ردیفی در جدول‌های قدیمی تغییر یا حذف نمی‌شود.', 'woo-telegram-bale-publisher')
        );

        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="migration-environment" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('تشخیص محیط', 'woo-telegram-bale-publisher') . '</span></summary>';
        self::renderEnvironmentTable();
        echo '<details class="wctbp-section" data-wctbp-section="migration-faq"><summary>' . esc_html__('مشکلات رایج و راه‌حل', 'woo-telegram-bale-publisher') . '</summary><div class="wctbp-troubleshoot"><dl>';
        $faq = [
            [
                __('کانال «نیازمند اتصال مجدد» است', 'woo-telegram-bale-publisher'),
                __('توکن ذخیره‌شده قابل رمزگشایی نیست (مثلاً پس از تغییر AUTH_KEY) یا نامعتبر است. از صفحه «کانال‌ها»، توکن ربات را دوباره وارد و ذخیره کنید و سپس «تست اتصال واقعی» را اجرا کنید.', 'woo-telegram-bale-publisher'),
            ],
            [
                __('کانال غیرفعال است و انتشار انجام نمی‌شود', 'woo-telegram-bale-publisher'),
                __('کانال غیرفعال در صفحه محصولات مشخص است و انتشار/انتشار مجدد در آن مسدود است. از صفحه «کانال‌ها» کانال را فعال کنید. پیش‌نمایش با هشدار همچنان ممکن است.', 'woo-telegram-bale-publisher'),
            ],
            [
                __('کار صف «نیازمند بررسی» یا «نامشخص» است', 'woo-telegram-bale-publisher'),
                __('نتیجه ارسال نامشخص است و هرگز خودکار تکرار نمی‌شود. ابتدا پیام کانال را دستی بررسی کنید؛ اگر پیام هست، در صفحه محصولات «تأیید منتشرشده» را با شناسه پیام ثبت کنید؛ اگر نیست، «تأیید حذف/عدم انتشار» را بزنید یا از صفحه صف با تأیید صریح انتشار مجدد کنید. برای موارد «نیازمند اقدام دستی» پیام قبلی حفظ شده و می‌توانید از صفحه صف «تلاش مجدد امن» را اجرا کنید.', 'woo-telegram-bale-publisher'),
            ],
            [
                __('پیام جدید در کانال منتشر نمی‌شود', 'woo-telegram-bale-publisher'),
                __('مطمئن شوید کانال فعال و اتصال آن تأییدشده است، گزینه «انتشار خودکار محصول جدید» برای محصولات تازه روشن است، و محصول در ووکامرس قیمت معتبر دارد. برای انتشار دستی از صفحه «محصولات» استفاده کنید.', 'woo-telegram-bale-publisher'),
            ],
            [
                __('دکمه شیشه‌ای نمایش داده نمی‌شود', 'woo-telegram-bale-publisher'),
                __('در تلگرام و بله دکمه پشتیبانی می‌شود، اما اگر قالب یا کپشن شخصی شامل {link} یا نشانی محصول باشد، همان یک لینک متنی کوتاه نمایش داده می‌شود تا مسیر خرید تکراری نباشد.', 'woo-telegram-bale-publisher'),
            ],
            [
                __('اتصال تلگرام از طریق Cloudflare Worker یا پراکسی HTTP وردپرس برقرار نمی‌شود', 'woo-telegram-bale-publisher'),
                __('برای حالت Worker، نشانی HTTPS بدون query/fragment، رمز مشترک حداقل ۱۶ کاراکتری و متغیر WCTBP_RELAY_SECRET در خود Worker را بررسی کنید و سپس «تست اتصال واقعی» را بزنید. برای حالت پراکسی وردپرس، ثابت‌های WP_PROXY_HOST و WP_PROXY_PORT را در wp-config.php تنظیم کنید و مطمئن شوید api.telegram.org در WP_PROXY_BYPASS_HOSTS نیست. کانال‌های بله مستقل‌اند و همیشه مستقیم به API بله وصل می‌شوند.', 'woo-telegram-bale-publisher'),
            ],
            [
                __('زمان‌بندی انتشار اجرا نمی‌شود', 'woo-telegram-bale-publisher'),
                __('در صفحه «زمان‌بندی انتشار» وضعیت و علت خطای هر زمان‌بندی را ببینید. کانال باید فعال و اتصال آن سالم باشد، محصول در ووکامرس «منتشرشده» باشد و زمان به وقت تهران در آینده ثبت شده باشد. زمان‌بندی‌ها با همان صف و Action Scheduler/WP-Cron اجرا می‌شوند؛ اگر Action Scheduler در دسترس نبود WP-Cron به‌کار می‌رود. زمان‌بندی‌های لغوشده یا ویرایش‌شده کار قبلی را اجرا نمی‌کنند و نتیجه‌های نامشخص هرگز خودکار تکرار نمی‌شوند.', 'woo-telegram-bale-publisher'),
            ],
        ];
        foreach ($faq as [$question, $answer]) {
            echo '<dt>' . esc_html($question) . '</dt><dd>' . esc_html($answer) . '</dd>';
        }
        echo '</dl></div></details></details>';

        echo '<details class="wctbp-panel wctbp-section" id="wctbp-migration" data-wctbp-section="migration-wizard" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('Wizard مهاجرت یک‌باره از داده قدیمی (فقط خواندنی)', 'woo-telegram-bale-publisher') . '</span></summary>';
        echo '<p>' . esc_html__('مهاجرت فقط SELECT از جدول‌های قدیمی osh_* انجام می‌دهد و هیچ ردیفی را تغییر/حذف نمی‌کند. همه رکوردهای منتقل‌شده legacy_id یکتا دارند؛ اجرای مجدد یا قطع و ادامه، رکورد تکراری نمی‌سازد. رازها در گزارش چاپ نمی‌شوند.', 'woo-telegram-bale-publisher') . '</p>';
        if (!empty($preflight['legacy_plugin_active'])) {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('افزونه قدیمی سازگار فعال است. پیش از مهاجرت آن را غیرفعال کنید (نه حذف) تا دو موتور قیمت/صف هم‌زمان عمل نکنند.', 'woo-telegram-bale-publisher') . '</p></div>';
        }
        if (!empty($preflight['pending_jobs']) || !empty($preflight['active_campaigns'])) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html(sprintf(
                /* translators: 1: unfinished legacy jobs, 2: active legacy campaigns. */
                __('هشدار: %1$d کار ناتمام و %2$d کمپین فعال در داده قدیمی یافت شد. این موارد ادامه پیدا نمی‌کنند و باید دستی بررسی/تصمیم‌گیری شوند.', 'woo-telegram-bale-publisher'),
                (int) $preflight['pending_jobs'],
                (int) $preflight['active_campaigns']
            )) . '</p></div>';
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr><th>' . esc_html__('جدول قدیمی (فقط خواندن)', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وجود', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('تعداد ردیف', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ((array) $preflight['tables'] as $name => $info) {
            echo '<tr><td><code>osh_' . esc_html((string) $name) . '</code></td><td>' . (!empty($info['exists']) ? esc_html__('بله', 'woo-telegram-bale-publisher') : esc_html__('خیر', 'woo-telegram-bale-publisher')) . '</td><td>' . esc_html((string) (int) $info['count']) . '</td></tr>';
        }
        echo '</tbody></table></div>';

        echo '<div class="wctbp-migration-status"><p>' . esc_html__('وضعیت Wizard: ', 'woo-telegram-bale-publisher') . '<strong>' . esc_html($migrationStatusLabel) . '</strong>';
        if (!empty($migration['started_at'])) {
            echo ' · ' . esc_html__('شروع: ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $migration['started_at']));
        }
        if (!empty($migration['finished_at'])) {
            echo ' · ' . esc_html__('پایان: ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $migration['finished_at']));
        }
        echo '</p>';
        $steps = (array) ($migration['steps'] ?? []);
        if ($steps) {
            echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr><th>' . esc_html__('گام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پایان‌یافته', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پردازش', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('منتقل‌شده', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('ردشده', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('ناموفق', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('یادداشت‌ها', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
            foreach ($steps as $step => $data) {
                $stepNotes = (array) ($data['notes'] ?? []);
                echo '<tr><td><code>' . esc_html((string) $step) . '</code></td><td>' . (!empty($data['done']) ? esc_html__('بله', 'woo-telegram-bale-publisher') : esc_html__('در حال انجام', 'woo-telegram-bale-publisher')) . '</td><td>' . esc_html((string) (int) ($data['processed'] ?? 0)) . '</td><td>' . esc_html((string) (int) ($data['imported'] ?? 0)) . '</td><td>' . esc_html((string) (int) ($data['skipped'] ?? 0)) . '</td><td>' . esc_html((string) (int) ($data['failed'] ?? 0)) . '</td><td>' . ($stepNotes ? '<small>' . esc_html(implode(' | ', array_map('strval', $stepNotes))) . '</small>' : '—') . '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        if ($migrationStatus === 'completed') {
            echo '<div class="notice notice-success inline"><p>' . esc_html__('مهاجرت تکمیل شده است. اجرای مجدد چیزی را تکرار نمی‌کند (legacy_id یکتا).', 'woo-telegram-bale-publisher') . '</p></div>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-migration-form">';
            echo '<input type="hidden" name="action" value="wctbp_migration_run">';
            Admin::nonceField('wctbp_migration_run');
            echo '<p><label><input type="checkbox" name="confirm_ready" value="1" required ' . (!empty($preflight['legacy_plugin_active']) ? 'disabled' : '') . '> ' . esc_html__('تأیید می‌کنم پشتیبان کامل گرفته‌ام و افزونه قدیمی غیرفعال است؛ مهاجرت خواندنی/یک‌باره را اجرا یا ادامه بده.', 'woo-telegram-bale-publisher') . '</label></p>';
            echo '<button class="button button-primary" ' . (!empty($preflight['legacy_plugin_active']) ? 'disabled' : '') . '>' . ($migrationStatus === 'running' ? esc_html__('اجرای دسته بعدی مهاجرت', 'woo-telegram-bale-publisher') : esc_html__('شروع / اجرای مهاجرت', 'woo-telegram-bale-publisher')) . '</button>';
            echo '</form>';
        }
        echo '</details></div>';
    }
}
