<?php
/**
 * Admin page for independent Telegram/Bale publication schedules.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Schedules
{
    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_schedule_action', [self::class, 'handleAction']);
    }

    public static function handleAction(): void
    {
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_schedule_action');
        $do = sanitize_key((string) ($_POST['do'] ?? 'create'));
        $scheduleId = max(0, (int) ($_POST['schedule_id'] ?? 0));

        if ($do === 'create') {
            $input = [
                'pairs' => isset($_POST['pairs']) && is_array($_POST['pairs']) ? array_map('strval', (array) $_POST['pairs']) : [],
                'destination_ids' => isset($_POST['destination_ids']) && is_array($_POST['destination_ids']) ? array_map('intval', (array) $_POST['destination_ids']) : [],
                'date' => sanitize_text_field(wp_unslash((string) ($_POST['schedule_date'] ?? ''))),
                'time' => sanitize_text_field(wp_unslash((string) ($_POST['schedule_time'] ?? ''))),
                'template_id' => max(0, (int) ($_POST['template_id'] ?? 0)),
            ];
            $result = Schedules::create($input);
            $errors = array_map('strval', (array) ($result['errors'] ?? []));
            $message = '';
            if (!empty($result['ok'])) {
                /* translators: %d: number of created schedules. */
                $message = sprintf(__('%d زمان‌بندی انتشار با موفقیت ثبت شد.', 'woo-telegram-bale-publisher'), (int) $result['created']);
            }
            if ($errors) {
                $message .= ($message !== '' ? ' ' : '') . __('موارد ثبت‌نشده: ', 'woo-telegram-bale-publisher') . implode(' | ', array_slice($errors, 0, 6));
            }
            if (empty($result['ok'])) {
                Admin::flash('error', $message !== '' ? $message : __('ثبت زمان‌بندی ناموفق بود.', 'woo-telegram-bale-publisher'));
            } elseif ($errors) {
                Admin::flash('warning', $message);
            } else {
                Admin::flash('success', $message);
            }
            Admin::redirect('wctbp-schedules');
        }

        if ($do === 'update') {
            $result = Schedules::update($scheduleId, [
                'date' => sanitize_text_field(wp_unslash((string) ($_POST['schedule_date'] ?? ''))),
                'time' => sanitize_text_field(wp_unslash((string) ($_POST['schedule_time'] ?? ''))),
                'template_id' => max(0, (int) ($_POST['template_id'] ?? 0)),
            ]);
            if (!empty($result['ok'])) {
                Admin::flash('success', __('زمان‌بندی ویرایش شد و زمان اجرای جدید ثبت گردید.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-schedules');
            }
            Admin::flash('error', (string) ($result['error'] ?? __('ویرایش زمان‌بندی ناموفق بود.', 'woo-telegram-bale-publisher')));
            Admin::redirect('wctbp-schedules', $scheduleId > 0 ? ['edit' => $scheduleId] : []);
        }

        if ($do === 'cancel') {
            $result = Schedules::cancel($scheduleId);
            Admin::flash(
                !empty($result['ok']) ? 'success' : 'error',
                !empty($result['ok'])
                    ? __('زمان‌بندی لغو شد و کار در انتظار آن (در صورت وجود) لغو گردید.', 'woo-telegram-bale-publisher')
                    : (string) ($result['error'] ?? __('لغو زمان‌بندی ناموفق بود.', 'woo-telegram-bale-publisher'))
            );
            Admin::redirect('wctbp-schedules');
        }

        if ($do === 'publish_now') {
            $result = Schedules::publishNow($scheduleId);
            if (!empty($result['ok'])) {
                Admin::flash(
                    'success',
                    !empty($result['queued'])
                        ? sprintf(
                            /* translators: %d: job ID. */
                            __('زمان‌بندی لغو و انتشار فوری آن در صف قرار گرفت (کار #%d).', 'woo-telegram-bale-publisher'),
                            (int) ($result['job_id'] ?? 0)
                        )
                        : __('زمان‌بندی لغو شد؛ پیام از قبل همگام بود و کار تازه‌ای لازم نبود.', 'woo-telegram-bale-publisher')
                );
            } else {
                Admin::flash('error', (string) ($result['error'] ?? __('تبدیل به انتشار فوری ناموفق بود.', 'woo-telegram-bale-publisher')));
            }
            Admin::redirect('wctbp-schedules');
        }

        Admin::flash('error', __('عملیات درخواستی زمان‌بندی معتبر نیست.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-schedules');
    }

    /**
     * @return array<int, array{value:string, label:string, meta:string, search:string}>
     */
    public static function productOptions(): array
    {
        if (!function_exists('wc_get_products')) {
            return [];
        }
        $options = [];
        $products = wc_get_products([
            'limit' => 150,
            'status' => ['publish'],
            'orderby' => 'date',
            'order' => 'DESC',
        ]);
        foreach ((array) $products as $product) {
            if (!$product instanceof \WC_Product) {
                continue;
            }
            if ($product->is_type('variable')) {
                foreach (array_slice((array) $product->get_children(), 0, 20) as $childId) {
                    $child = wc_get_product((int) $childId);
                    if (!$child instanceof \WC_Product || !$child->is_type('variation')) {
                        continue;
                    }
                    $price = is_numeric($child->get_price()) ? wp_strip_all_tags(wc_price((float) $child->get_price())) : '—';
                    $options[] = [
                        'value' => (int) $product->get_id() . ':' . (int) $child->get_id(),
                        'label' => (string) $child->get_name() . ' (#' . (int) $child->get_id() . ')',
                        'meta' => $price . ' · ' . ($child->is_in_stock() ? __('موجود', 'woo-telegram-bale-publisher') : __('ناموجود', 'woo-telegram-bale-publisher')),
                        'search' => (string) $product->get_name() . ' ' . (string) $child->get_name() . ' ' . (string) $child->get_sku() . ' ' . (int) $child->get_id(),
                    ];
                    if (count($options) >= 300) {
                        return $options;
                    }
                }
            } elseif (!$product->is_type('grouped')) {
                $price = is_numeric($product->get_price()) ? wp_strip_all_tags(wc_price((float) $product->get_price())) : '—';
                $options[] = [
                    'value' => (int) $product->get_id() . ':0',
                    'label' => (string) $product->get_name() . ' (#' . (int) $product->get_id() . ')',
                    'meta' => $price . ' · ' . ($product->is_in_stock() ? __('موجود', 'woo-telegram-bale-publisher') : __('ناموجود', 'woo-telegram-bale-publisher')),
                    'search' => (string) $product->get_name() . ' ' . (string) $product->get_sku() . ' ' . (int) $product->get_id(),
                ];
                if (count($options) >= 300) {
                    break;
                }
            }
        }
        return $options;
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PUBLISH);
        Schedules::refreshFromJobs();
        $editId = max(0, (int) ($_GET['edit'] ?? 0));
        $editing = $editId > 0 ? Schedules::get($editId) : null;
        $upcoming = Schedules::upcoming(100);
        $recent = Schedules::recent(50);
        $activeDestinations = Destinations::all(true);
        $productOptions = self::productOptions();
        $templates = Templates::all(true);

        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('زمان‌بندی انتشار', 'woo-telegram-bale-publisher'),
            __('انتشار هر محصول/تنوع را در تلگرام و بله به‌صورت مستقل برای زمان دلخواه به وقت تهران برنامه‌ریزی کنید. زمان‌بندی روی همان صف و زمان‌بند Action Scheduler یا WP-Cron افزونه اجرا می‌شود.', 'woo-telegram-bale-publisher')
        );

        if ($editId > 0 && !$editing) {
            echo '<div class="notice notice-error wctbp-notice"><p>' . esc_html__('زمان‌بندی موردنظر برای ویرایش پیدا نشد.', 'woo-telegram-bale-publisher') . '</p></div>';
            $editId = 0;
        }
        $canEdit = $editing && Schedules::isEditable($editing);
        if ($editing && !$canEdit) {
            echo '<div class="notice notice-warning wctbp-notice"><p>' . esc_html__('این زمان‌بندی در وضعیت فعلی قابل ویرایش نیست؛ فقط زمان‌بندی‌های در انتظار، در صف با کار در انتظار، یا ناموفق/ردشده قابل ویرایش‌اند.', 'woo-telegram-bale-publisher') . '</p></div>';
        }

        if ($canEdit && $editing) {
            self::renderEditForm($editing, $templates);
        } else {
            self::renderCreateForm($activeDestinations, $productOptions, $templates);
        }

        self::renderScheduleList(__('زمان‌بندی‌های آینده', 'woo-telegram-bale-publisher'), 'schedules-upcoming', $upcoming, true);
        self::renderScheduleList(__('زمان‌بندی‌های پایان‌یافته و اخیر', 'woo-telegram-bale-publisher'), 'schedules-recent', $recent, true);
        echo '</div>';
    }

    /**
     * @param object[] $destinations
     * @param array<int, array{value:string, label:string, meta:string, search:string}> $productOptions
     * @param object[] $templates
     */
    private static function renderCreateForm(array $destinations, array $productOptions, array $templates): void
    {
        $prefill = [];
        if (isset($_GET['product_id'])) {
            $prefill[] = max(0, (int) $_GET['product_id']) . ':' . max(0, (int) ($_GET['variation_id'] ?? $_GET['var_id'] ?? 0));
        }
        $defaults = Dates::localInputFromTimestamp(time() + 3600);
        $telegram = array_values(array_filter($destinations, static fn ($d): bool => (string) $d->provider === 'telegram'));
        $bale = array_values(array_filter($destinations, static fn ($d): bool => (string) $d->provider === 'bale'));

        echo '<details class="wctbp-panel wctbp-section" id="wctbp-schedule-form" data-wctbp-section="schedule-create-form" open>';
        echo '<summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('زمان‌بندی انتشار جدید', 'woo-telegram-bale-publisher') . '</span></summary>';
        echo '<p class="description">' . esc_html__('همه تاریخ‌ها و ساعت‌ها به وقت تهران (Asia/Tehran) و با تقویم شمسی وارد و نمایش داده می‌شوند. در زمان اجرا، محصول و کانال دوباره بررسی و پیام از آخرین داده ووکامرس از نو ساخته می‌شود. اگر کانال غیرفعال باشد یا محصول در وضعیت «منتشرشده» نباشد، زمان‌بندی با علت مشخص اجرا نمی‌شود و چیزی ارسال نمی‌گردد.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form" data-wctbp-schedule-form>';
        echo '<input type="hidden" name="action" value="wctbp_schedule_action">';
        echo '<input type="hidden" name="do" value="create">';
        Admin::nonceField('wctbp_schedule_action');

        echo '<fieldset class="wctbp-form-step"><legend>' . esc_html__('۱) کانال‌های مقصد (تلگرام و بله مستقل)', 'woo-telegram-bale-publisher') . '</legend>';
        echo '<div class="wctbp-schedule-destination-groups">';
        echo '<div class="wctbp-subpanel wctbp-provider-telegram"><span class="wctbp-group-title">' . esc_html__('تلگرام', 'woo-telegram-bale-publisher') . '</span>';
        if (!$telegram) {
            echo '<p class="wctbp-muted">' . esc_html__('هیچ کانال تلگرام فعالی وجود ندارد.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            echo '<fieldset class="wctbp-checkboxes">';
            foreach ($telegram as $destination) {
                echo '<label><input type="checkbox" name="destination_ids[]" value="' . esc_attr((string) (int) $destination->id) . '"> ' . esc_html((string) $destination->label) . '</label>';
            }
            echo '</fieldset>';
        }
        echo '</div>';
        echo '<div class="wctbp-subpanel wctbp-provider-bale"><span class="wctbp-group-title">' . esc_html__('بله', 'woo-telegram-bale-publisher') . '</span>';
        if (!$bale) {
            echo '<p class="wctbp-muted">' . esc_html__('هیچ کانال بله فعالی وجود ندارد.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            echo '<fieldset class="wctbp-checkboxes">';
            foreach ($bale as $destination) {
                echo '<label><input type="checkbox" name="destination_ids[]" value="' . esc_attr((string) (int) $destination->id) . '"> ' . esc_html((string) $destination->label) . '</label>';
            }
            echo '</fieldset>';
        }
        echo '</div></div></fieldset>';

        echo '<fieldset class="wctbp-form-step"><legend>' . esc_html__('۲) محصولات/تنوع‌ها (انتخاب چندتایی)', 'woo-telegram-bale-publisher') . '</legend>';
        if (!$productOptions) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('هیچ محصول منتشرشده‌ای در ووکامرس پیدا نشد.', 'woo-telegram-bale-publisher') . '</p></div>';
        } else {
            echo '<p><label for="wctbp-schedule-product-filter">' . esc_html__('فیلتر سریع محصولات:', 'woo-telegram-bale-publisher') . '</label> ';
            echo '<input id="wctbp-schedule-product-filter" type="search" class="regular-text" data-wctbp-schedule-filter placeholder="' . esc_attr__('نام، SKU یا شناسه محصول…', 'woo-telegram-bale-publisher') . '"></p>';
            echo '<div class="wctbp-schedule-product-list" data-wctbp-schedule-products>';
            foreach ($productOptions as $option) {
                $checked = in_array($option['value'], $prefill, true);
                echo '<label class="wctbp-schedule-product-item" data-wctbp-schedule-search="' . esc_attr($option['search']) . '">';
                echo '<input type="checkbox" name="pairs[]" value="' . esc_attr($option['value']) . '" ' . checked($checked, true, false) . '> ';
                echo '<span class="wctbp-schedule-product-label">' . esc_html($option['label']) . '</span>';
                echo ' <small class="wctbp-muted">' . esc_html($option['meta']) . '</small>';
                echo '</label>';
            }
            echo '</div>';
            echo '<p class="description">' . esc_html__('هر محصول/تنوع انتخاب‌شده برای هر کانال انتخاب‌شده یک زمان‌بندی مستقل می‌سازد. محصول متغیر خودش منتشر نمی‌شود؛ تنوع‌ها را جدا انتخاب کنید.', 'woo-telegram-bale-publisher') . '</p>';
        }
        echo '</fieldset>';

        echo '<fieldset class="wctbp-form-step"><legend>' . esc_html__('۳) زمان اجرا و قالب', 'woo-telegram-bale-publisher') . '</legend>';
        echo '<div class="wctbp-schedule-datetime">';
        echo '<p><label for="wctbp-schedule-date">' . esc_html__('تاریخ اجرا (شمسی، به وقت تهران)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-schedule-date" type="text" class="regular-text" dir="ltr" name="schedule_date" data-wctbp-schedule-date required value="' . esc_attr($defaults['date']) . '" placeholder="۱۴۰۵/۱۰/۰۵" autocomplete="off"></p>';
        echo '<p><label for="wctbp-schedule-time">' . esc_html__('ساعت اجرا (به وقت تهران)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-schedule-time" type="text" class="regular-text" dir="ltr" name="schedule_time" data-wctbp-schedule-time required value="' . esc_attr($defaults['time']) . '" placeholder="۲۰:۳۰" autocomplete="off"></p>';
        echo '</div>';
        echo '<p class="wctbp-schedule-preview" data-wctbp-schedule-preview aria-live="polite"></p>';
        echo '<p><label for="wctbp-schedule-template">' . esc_html__('قالب (اختیاری):', 'woo-telegram-bale-publisher') . '</label> <select id="wctbp-schedule-template" name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            $scope = (string) $template->provider === '' ? __('عمومی', 'woo-telegram-bale-publisher') : Plugin::providerLabel((string) $template->provider);
            echo '<option value="' . esc_attr((string) (int) $template->id) . '">' . esc_html((string) $template->name . ' (' . $scope . ')') . '</option>';
        }
        echo '</select></p>';
        echo '<p class="description">' . esc_html__('سقف ثبت در هر بار ۵۰۰ زمان‌بندی است. اعداد و تاریخ شمسی با ارقام فارسی یا لاتین پذیرفته می‌شوند و نمایش همیشه فارسی و به وقت تهران است.', 'woo-telegram-bale-publisher') . '</p>';
        echo '</fieldset>';

        echo '<p class="wctbp-button-row"><button type="submit" class="button button-primary">' . esc_html__('ثبت زمان‌بندی انتشار', 'woo-telegram-bale-publisher') . '</button></p>';
        echo '</form></details>';
    }

    /**
     * @param object[] $templates
     */
    private static function renderEditForm(object $schedule, array $templates): void
    {
        $input = Dates::localInputFromUtc((string) $schedule->run_at);
        $destination = Destinations::get((int) $schedule->destination_id);
        $destLabel = $destination
            ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider)
            : __('کانال حذف‌شده', 'woo-telegram-bale-publisher');
        echo '<details class="wctbp-panel wctbp-section" id="wctbp-schedule-form" data-wctbp-section="schedule-edit-form" open>';
        echo '<summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html(sprintf(
            /* translators: %d: schedule row ID. */
            __('ویرایش زمان‌بندی #%d', 'woo-telegram-bale-publisher'),
            (int) $schedule->id
        )) . '</span> <span class="wctbp-count" dir="ltr">' . esc_html((string) $schedule->schedule_key) . '</span></summary>';
        echo '<p class="description">' . esc_html__('در صورت تغییر زمان یا قالب، کار در انتظار زمان‌بندی قبلی لغو می‌شود تا پس از ویرایش اجرا نشود.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form" data-wctbp-schedule-form>';
        echo '<input type="hidden" name="action" value="wctbp_schedule_action">';
        echo '<input type="hidden" name="do" value="update">';
        echo '<input type="hidden" name="schedule_id" value="' . esc_attr((string) (int) $schedule->id) . '">';
        Admin::nonceField('wctbp_schedule_action');
        echo '<fieldset class="wctbp-form-step"><legend>' . esc_html__('مشخصات زمان‌بندی', 'woo-telegram-bale-publisher') . '</legend>';
        echo '<p><strong>' . esc_html__('محصول / تنوع:', 'woo-telegram-bale-publisher') . '</strong> ' . esc_html(Admin::productLabel((int) $schedule->product_id, (int) $schedule->variation_id)) . '</p>';
        echo '<p><strong>' . esc_html__('کانال:', 'woo-telegram-bale-publisher') . '</strong> ' . esc_html($destLabel) . '</p>';
        echo '<div class="wctbp-schedule-datetime">';
        echo '<p><label for="wctbp-schedule-date">' . esc_html__('تاریخ اجرا (شمسی، به وقت تهران)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-schedule-date" type="text" class="regular-text" dir="ltr" name="schedule_date" data-wctbp-schedule-date required value="' . esc_attr($input['date']) . '" placeholder="۱۴۰۵/۱۰/۰۵" autocomplete="off"></p>';
        echo '<p><label for="wctbp-schedule-time">' . esc_html__('ساعت اجرا (به وقت تهران)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-schedule-time" type="text" class="regular-text" dir="ltr" name="schedule_time" data-wctbp-schedule-time required value="' . esc_attr($input['time']) . '" placeholder="۲۰:۳۰" autocomplete="off"></p>';
        echo '</div>';
        echo '<p class="wctbp-schedule-preview" data-wctbp-schedule-preview aria-live="polite"></p>';
        echo '<p><label for="wctbp-schedule-template">' . esc_html__('قالب (اختیاری):', 'woo-telegram-bale-publisher') . '</label> <select id="wctbp-schedule-template" name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            if (!in_array((string) $template->provider, ['', (string) $schedule->provider], true)) {
                continue;
            }
            $scope = (string) $template->provider === '' ? __('عمومی', 'woo-telegram-bale-publisher') : Plugin::providerLabel((string) $template->provider);
            echo '<option value="' . esc_attr((string) (int) $template->id) . '" ' . selected((int) $schedule->template_id, (int) $template->id, false) . '>' . esc_html((string) $template->name . ' (' . $scope . ')') . '</option>';
        }
        echo '</select></p></fieldset>';
        echo '<p class="wctbp-button-row"><button type="submit" class="button button-primary">' . esc_html__('ذخیره تغییرات زمان‌بندی', 'woo-telegram-bale-publisher') . '</button> ';
        echo '<a class="button" href="' . esc_url(Admin::pageUrl('wctbp-schedules')) . '">' . esc_html__('انصراف از ویرایش', 'woo-telegram-bale-publisher') . '</a></p>';
        echo '</form></details>';
    }

    /**
     * @param object[] $rows
     */
    private static function renderScheduleList(string $title, string $sectionId, array $rows, bool $open = false): void
    {
        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="' . esc_attr($sectionId) . '" id="' . esc_attr($sectionId) . '"' . ($open ? ' open' : '') . '>';
        echo '<summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html($title) . '</span> <span class="wctbp-count">' . esc_html((string) count($rows)) . '</span></summary>';
        if (!$rows) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('موردی در این بخش وجود ندارد.', 'woo-telegram-bale-publisher') . '</p></div></details>';
            return;
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr>';
        echo '<th>' . esc_html__('زمان اجرا (تهران)', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('قالب', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('شناسه / کار', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('نتیجه / خطا', 'woo-telegram-bale-publisher') . '</th>';
        echo '<th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $destination = Destinations::get((int) $row->destination_id);
            $destLabel = $destination
                ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider)
                : __('کانال حذف‌شده', 'woo-telegram-bale-publisher');
            $templateName = __('انتخاب خودکار', 'woo-telegram-bale-publisher');
            if ((int) $row->template_id > 0) {
                $template = Templates::get((int) $row->template_id);
                $templateName = $template ? (string) $template->name : sprintf(
                    /* translators: %d: template ID. */
                    __('قالب #%d (حذف‌شده)', 'woo-telegram-bale-publisher'),
                    (int) $row->template_id
                );
            }
            $status = (string) $row->status;
            $resultCode = (string) ($row->result_code ?? '');
            $error = (string) ($row->last_error ?? '');
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('زمان اجرا (تهران)', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::dateTimeHtml((string) $row->run_at));
            if (!empty($row->last_run_at)) {
                echo '<br><small class="wctbp-muted">' . esc_html__('آخرین اجرا: ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $row->last_run_at)) . '</small>';
            }
            echo '</td>';
            echo '<td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::scheduleStatusLabelHtml($status)) . '</td>';
            echo '<td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url(Admin_Products::productEditUrl((int) $row->product_id, (int) $row->variation_id)) . '">' . esc_html(Admin::productLabel((int) $row->product_id, (int) $row->variation_id)) . '</a></td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html($destLabel) . '</td>';
            echo '<td data-label="' . esc_attr__('قالب', 'woo-telegram-bale-publisher') . '">' . esc_html($templateName) . '</td>';
            echo '<td data-label="' . esc_attr__('شناسه / کار', 'woo-telegram-bale-publisher') . '" dir="ltr"><small>' . esc_html((string) $row->schedule_key) . '</small>';
            if ((int) $row->job_id > 0) {
                echo '<br><small>' . esc_html(sprintf(
                    /* translators: %d: job ID. */
                    __('کار #%d', 'woo-telegram-bale-publisher'),
                    (int) $row->job_id
                )) . '</small>';
            }
            echo '</td>';
            echo '<td data-label="' . esc_attr__('نتیجه / خطا', 'woo-telegram-bale-publisher') . '">';
            if ($resultCode !== '') {
                echo '<small>' . esc_html(Admin::resultCodeLabel($resultCode)) . '</small>';
            }
            if ($error !== '') {
                echo '<br><small class="wctbp-error-text">' . esc_html($error) . '</small>';
            }
            if ($resultCode === '' && $error === '') {
                echo '<span class="wctbp-muted">—</span>';
            }
            echo '</td>';
            echo '<td class="wctbp-actions" data-label="' . esc_attr__('عملیات', 'woo-telegram-bale-publisher') . '">';
            $hasAction = false;
            if (Schedules::isEditable($row)) {
                echo '<a class="button button-small" href="' . esc_url(Admin::pageUrl('wctbp-schedules', ['edit' => (int) $row->id])) . '">' . esc_html__('ویرایش', 'woo-telegram-bale-publisher') . '</a> ';
                $hasAction = true;
            }
            if (Schedules::isCancelable($row)) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_schedule_action"><input type="hidden" name="do" value="cancel"><input type="hidden" name="schedule_id" value="' . esc_attr((string) (int) $row->id) . '">';
                Admin::nonceField('wctbp_schedule_action');
                echo '<button class="button button-small wctbp-danger" data-confirm="' . esc_attr__('این زمان‌بندی لغو شود؟ کار در انتظار آن نیز لغو می‌شود.', 'woo-telegram-bale-publisher') . '">' . esc_html__('لغو', 'woo-telegram-bale-publisher') . '</button></form> ';
                $hasAction = true;
            }
            if (in_array($status, ['scheduled', 'failed', 'skipped'], true)) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_schedule_action"><input type="hidden" name="do" value="publish_now"><input type="hidden" name="schedule_id" value="' . esc_attr((string) (int) $row->id) . '">';
                Admin::nonceField('wctbp_schedule_action');
                echo '<button class="button button-small" data-confirm="' . esc_attr__('این زمان‌بندی لغو و انتشار فوری آن در صف قرار گیرد؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('انتشار فوری', 'woo-telegram-bale-publisher') . '</button></form>';
                $hasAction = true;
            }
            if (!$hasAction) {
                echo '<span class="wctbp-muted">—</span>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div></details>';
    }
}
