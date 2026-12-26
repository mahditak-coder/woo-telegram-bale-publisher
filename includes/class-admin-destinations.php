<?php
/**
 * Destinations admin page: add/edit multiple channels, real connection tests.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Destinations
{
    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_save_destination', [self::class, 'handleSave']);
        add_action('admin_post_wctbp_destination_action', [self::class, 'handleAction']);
    }

    public static function handleSave(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_destination');
        $input = [
            'id' => max(0, (int) ($_POST['id'] ?? 0)),
            'provider' => sanitize_key((string) ($_POST['provider'] ?? '')),
            'label' => sanitize_text_field(wp_unslash((string) ($_POST['label'] ?? ''))),
            'chat_id' => sanitize_text_field(wp_unslash((string) ($_POST['chat_id'] ?? ''))),
            'token' => trim((string) ($_POST['token'] ?? '')),
            'is_active' => !empty($_POST['is_active']),
            'auto_publish_new' => !empty($_POST['auto_publish_new']),
            'out_of_stock_action' => sanitize_key((string) ($_POST['out_of_stock_action'] ?? 'label')),
            'default_template_id' => max(0, (int) ($_POST['default_template_id'] ?? 0)),
            'republish_on_media_change' => !empty($_POST['republish_on_media_change']),
            'non_publish_action' => sanitize_key((string) ($_POST['non_publish_action'] ?? 'delete')),
            'route_mode' => sanitize_key((string) ($_POST['route_mode'] ?? '')),
            'worker_url' => sanitize_text_field(wp_unslash((string) ($_POST['worker_url'] ?? ''))),
            'worker_secret' => trim((string) ($_POST['worker_secret'] ?? '')),
        ];
        $isNew = $input['id'] === 0;
        if ($input['id'] > 0) {
            $existing = Destinations::get($input['id']);
            if ($existing) {
                $input['provider'] = (string) $existing->provider;
            }
        }
        $result = Destinations::save($input);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ذخیره کانال ناموفق بود.', 'woo-telegram-bale-publisher')));
            Admin::redirect('wctbp-channels', $input['id'] > 0 ? ['edit' => $input['id']] : []);
        }
        if ($isNew) {
            Admin::flash('success', __('کانال ذخیره شد. حالا در کادر زیر «تست اتصال» را بزنید تا اتصال تأیید شود.', 'woo-telegram-bale-publisher'));
        } else {
            Admin::flash('success', __('تغییرات کانال ذخیره شد. در صورت تغییر توکن یا شناسه کانال، دوباره تست اتصال را اجرا کنید.', 'woo-telegram-bale-publisher'));
        }
        Admin::redirect('wctbp-channels', ['edit' => (int) $result['id']]);
    }

    public static function handleAction(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_destination_action');
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $action = sanitize_key((string) ($_POST['do'] ?? ''));
        $destination = Destinations::get($id);
        if (!$destination) {
            Admin::flash('error', __('کانال پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-channels');
        }
        if ($action === 'test') {
            $provider = Providers::get((string) $destination->provider);
            if (!$provider) {
                Admin::flash('error', __('پیام‌رسان کانال پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-channels');
            }
            $expectedCredentials = (string) $destination->credentials_enc;
            $expectedRoute = Destinations::routeFingerprint($destination);
            $token = Destinations::token($id);
            if ($token === '') {
                $message = __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ توکن ربات را دوباره وارد و ذخیره کنید.', 'woo-telegram-bale-publisher');
                Destinations::recordTest($id, false, 'needs_reconnect', $message, '', $expectedCredentials, $expectedRoute);
                Events::log('destination_tested', 'warning', $message, ['destination_id' => $id]);
                Admin::flash('error', $message);
                Admin::redirect('wctbp-channels', ['edit' => $id]);
            }
            $result = $provider->test($destination, $token);
            $message = Crypto::redact((string) ($result['message'] ?? ''), $token);
            Destinations::recordTest($id, !empty($result['ok']), (string) ($result['status'] ?? 'failed'), $message, $token, $expectedCredentials, $expectedRoute);
            Events::log('destination_tested', !empty($result['ok']) ? 'info' : 'warning', $message, ['destination_id' => $id]);
            unset($token);
            Admin::flash(!empty($result['ok']) ? 'success' : 'error', $message);
            Admin::redirect('wctbp-channels', ['edit' => $id]);
        } elseif ($action === 'route_direct') {
            $result = Destinations::setRouteDirect($id);
            if (empty($result['ok'])) {
                Admin::flash('error', (string) ($result['error'] ?? __('تغییر مسیر اتصال ناموفق بود.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-channels', ['edit' => $id]);
            }
            Admin::flash(
                'success',
                !empty($result['changed'])
                    ? __('مسیر اتصال تلگرام به حالت مستقیم برگشت و تنظیمات Worker پاک شد؛ لطفاً «تست اتصال واقعی» را دوباره اجرا کنید.', 'woo-telegram-bale-publisher')
                    : __('مسیر اتصال تلگرام از قبل مستقیم است؛ در صورت نیاز تست اتصال را دوباره اجرا کنید.', 'woo-telegram-bale-publisher')
            );
            Admin::redirect('wctbp-channels', ['edit' => $id]);
        } elseif ($action === 'activate' || $action === 'deactivate') {
            $active = $action === 'activate';
            $result = Destinations::setActive($id, $active);
            if (empty($result['ok'])) {
                Admin::flash('error', (string) ($result['error'] ?? __('تغییر وضعیت کانال ناموفق بود.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-channels', ['edit' => $id]);
            }
            Events::log('destination_status', 'info', $active ? 'کانال فعال شد.' : 'کانال غیرفعال شد.', ['destination_id' => $id]);
            Admin::flash('success', $active ? __('کانال فعال شد.', 'woo-telegram-bale-publisher') : __('کانال غیرفعال شد؛ صف‌های در انتظار آن لغو شدند و انتشار در آن مسدود است.', 'woo-telegram-bale-publisher'));
        } elseif ($action === 'delete') {
            $confirm = sanitize_text_field(wp_unslash((string) ($_POST['confirm_label'] ?? '')));
            if ($confirm !== (string) $destination->label) {
                Admin::flash('error', __('برای حذف، نام کانال را دقیقاً وارد کنید.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-channels', ['edit' => $id]);
            }
            $result = Destinations::delete($id);
            if (empty($result['ok'])) {
                Admin::flash('error', (string) ($result['error'] ?? __('حذف کانال ناموفق بود.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-channels');
            }
            Admin::flash('success', __('کانال و وضعیت‌های محلی آن حذف شد؛ تاریخچه رخدادها حفظ شد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-channels');
        } else {
            Admin::flash('error', __('عملیات درخواستی معتبر نیست.', 'woo-telegram-bale-publisher'));
        }
        Admin::redirect('wctbp-channels');
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_MANAGE);
        $editId = max(0, (int) ($_GET['edit'] ?? 0));
        $editing = $editId > 0 ? Destinations::get($editId) : null;
        if ($editId > 0 && !$editing) {
            Admin::flash('error', __('کانال موردنظر برای ویرایش پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-channels');
        }
        $destinations = Destinations::all();
        $templates = Templates::all(true);
        $providers = Providers::all();
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('کانال‌های تلگرام و بله', 'woo-telegram-bale-publisher'),
            __('چند کانال مستقل برای هر پیام‌رسان بسازید. توکن رمزنگاری‌شده ذخیره می‌شود و هرگز دوباره در صفحه یا گزارش نمایش داده نمی‌شود.', 'woo-telegram-bale-publisher')
        );
        echo '<div class="wctbp-grid-dest">';
        self::renderForm($editing, $templates, $providers);
        self::renderList($destinations);
        echo '</div>';

        echo '<details class="wctbp-panel wctbp-advanced-box wctbp-section" data-wctbp-section="channels-api-support"><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('محدودیت‌ها و پشتیبانی API پیام‌رسان‌ها', 'woo-telegram-bale-publisher') . '</span></summary><div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('پیام‌رسان', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('حالت‌های رسانه', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('بررسی مجوز عضویت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('محدودیت ارسال (پیش‌فرض)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ($providers as $provider) {
            $limits = $provider->rateLimits();
            echo '<tr><td>' . esc_html($provider->label()) . '</td><td dir="ltr">' . esc_html(implode(', ', $provider->mediaModes())) . '</td><td>' . ($provider->supports('get_chat_member') ? esc_html__('پشتیبانی می‌شود', 'woo-telegram-bale-publisher') : esc_html__('در API این پیام‌رسان ارائه نمی‌شود؛ با نخستین ارسال واقعی مشخص می‌شود', 'woo-telegram-bale-publisher')) . '</td><td dir="ltr">' . esc_html(sprintf('%d ms / %d per min', (int) $limits['min_interval_ms'], (int) $limits['max_per_minute'])) . '</td></tr>';
        }
        echo '</tbody></table></div></details>';
        echo '</div>';
    }

    /**
     * @param object|null $editing
     * @param object[] $templates
     * @param Provider[] $providers
     */
    private static function renderForm($editing, array $templates, array $providers): void
    {
        $isEditing = $editing !== null;
        $selectedProvider = $isEditing ? (string) $editing->provider : (string) ($_GET['provider'] ?? 'telegram');
        if (!in_array($selectedProvider, Plugin::providers(), true)) {
            $selectedProvider = 'telegram';
        }
        $settings = $isEditing
            ? Destinations::settings($editing)
            : [
                'out_of_stock_action' => 'label',
                'default_template_id' => 0,
                'republish_on_media_change' => 0,
                'non_publish_action' => 'delete',
                'route_mode' => Transport::ROUTE_DIRECT,
                'worker_url' => '',
                'worker_secret_configured' => false,
            ];
        $connection = $isEditing ? Destinations::connectionStatus($editing) : 'unverified';
        $isActive = $isEditing ? ((int) $editing->is_active === 1) : true;

        echo '<section class="wctbp-panel" id="wctbp-destination-form">';
        echo '<div class="wctbp-panel-head"><h2>' . esc_html($isEditing ? __('ویرایش کانال', 'woo-telegram-bale-publisher') : __('افزودن کانال جدید', 'woo-telegram-bale-publisher')) . '</h2>';
        if ($isEditing) {
            echo '<span class="wctbp-count">#' . esc_html((string) (int) $editing->id) . '</span>';
        }
        echo '</div>';

        // Stepwise progress.
        $currentStep = 1;
        if ($isEditing) {
            $currentStep = $connection === 'verified' && $isActive ? 5 : 3;
        }
        $steps = [
            __('۱. پیام‌رسان و مشخصات کانال', 'woo-telegram-bale-publisher'),
            __('۲. توکن ربات', 'woo-telegram-bale-publisher'),
            __('۳. ذخیره کانال', 'woo-telegram-bale-publisher'),
            __('۴. تست اتصال و تأیید', 'woo-telegram-bale-publisher'),
        ];
        echo '<ol class="wctbp-stepper" aria-label="' . esc_attr__('مراحل افزودن کانال', 'woo-telegram-bale-publisher') . '">';
        foreach ($steps as $index => $stepLabel) {
            $number = $index + 1;
            $class = $number < $currentStep ? 'is-done' : ($number === $currentStep ? 'is-current' : '');
            echo '<li class="' . esc_attr($class) . '"><span class="wctbp-step-num">' . esc_html((string) $number) . '</span> ' . esc_html($stepLabel) . '</li>';
        }
        echo '</ol>';

        if ($isEditing) {
            self::renderConnectionStatusBox($editing);
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_save_destination">';
        Admin::nonceField('wctbp_save_destination');
        if ($isEditing) {
            echo '<input type="hidden" name="id" value="' . esc_attr((string) $editing->id) . '">';
            echo '<input type="hidden" name="provider" value="' . esc_attr((string) $editing->provider) . '">';
        }

        echo '<fieldset class="wctbp-form-step"><legend>' . esc_html__('۱) پیام‌رسان و مشخصات کانال', 'woo-telegram-bale-publisher') . '</legend>';
        if ($isEditing) {
            echo '<p><strong>' . esc_html__('پیام‌رسان:', 'woo-telegram-bale-publisher') . '</strong> ' . esc_html(Plugin::providerLabel((string) $editing->provider)) . ' <span class="wctbp-muted">' . esc_html__('(پیام‌رسان کانال موجود قابل تغییر نیست)', 'woo-telegram-bale-publisher') . '</span></p>';
        } else {
            echo '<div class="wctbp-provider-choice" role="radiogroup" aria-label="' . esc_attr__('انتخاب پیام‌رسان', 'woo-telegram-bale-publisher') . '">';
            foreach ($providers as $provider) {
                $key = $provider->key();
                echo '<label class="wctbp-provider-option wctbp-provider-' . esc_attr($key) . '">';
                echo '<input type="radio" name="provider" value="' . esc_attr($key) . '" ' . checked($selectedProvider, $key, false) . ' required>';
                echo '<span><strong>' . esc_html($provider->label()) . '</strong><small>' . esc_html(sprintf(
                    /* translators: %s: comma-separated media modes. */
                    __('حالت‌های رسانه: %s', 'woo-telegram-bale-publisher'),
                    implode('، ', array_map(static fn (string $mode): string => Media::modeLabel($mode), $provider->mediaModes()))
                )) . '</small></span></label>';
            }
            echo '</div>';
        }
        echo '<p><label for="wctbp-label">' . esc_html__('نام کانال', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-label" type="text" class="regular-text" name="label" maxlength="190" required value="' . esc_attr($isEditing ? (string) $editing->label : '') . '">';
        echo '<br><span class="description">' . esc_html__('مثلاً کانال اصلی تلگرام یا گروه اطلاع‌رسانی بله.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '<p><label for="wctbp-chat">' . esc_html__('شناسه کانال (chat_id / شناسه مقصد)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-chat" type="text" class="regular-text" dir="ltr" name="chat_id" maxlength="190" required value="' . esc_attr($isEditing ? (string) $editing->chat_id : '') . '" placeholder="-1001234567890">';
        echo '<br><span class="description">' . esc_html__('شناسه عددی یا نام کاربری با @. می‌توانید چند کانال با شناسه‌های متفاوت بسازید.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '</fieldset>';

        echo '<fieldset class="wctbp-form-step"><legend>' . esc_html__('۲) توکن ربات', 'woo-telegram-bale-publisher') . '</legend>';
        echo '<p><label for="wctbp-token" class="screen-reader-text">' . esc_html__('توکن ربات', 'woo-telegram-bale-publisher') . '</label>';
        echo '<input id="wctbp-token" type="password" class="regular-text" dir="ltr" name="token" maxlength="512" autocomplete="new-password" ' . ($isEditing ? '' : 'required') . ' value="" placeholder="' . esc_attr($isEditing ? __('برای حفظ توکن فعلی خالی بگذارید', 'woo-telegram-bale-publisher') : __('توکن ربات را وارد کنید', 'woo-telegram-bale-publisher')) . '">';
        if ($isEditing) {
            $hasToken = Destinations::tokenConfigured($editing);
            echo '<br><span class="description">' . ($hasToken
                ? esc_html__('توکن ذخیره و رمزنگاری شده است و دوباره نمایش داده نمی‌شود. برای جایگزینی، توکن جدید وارد کنید (تأییدیه اتصال پس از تعویض ریست می‌شود).', 'woo-telegram-bale-publisher')
                : esc_html__('توکن ذخیره‌شده قابل رمزگشایی نیست یا وجود ندارد؛ توکن جدید وارد، ذخیره و سپس اتصال را تست کنید.', 'woo-telegram-bale-publisher')) . '</span>';
        } else {
            echo '<br><span class="description">' . esc_html__('توکن با کلید امنیتی وردپرس رمزنگاری می‌شود و هرگز در صفحه، گزارش یا لاگ نمایش داده نمی‌شود.', 'woo-telegram-bale-publisher') . '</span>';
        }
        echo '</p></fieldset>';

        if ($isEditing && (string) $editing->provider !== 'telegram') {
            echo '<p class="description wctbp-bale-route-note">' . esc_html__('کانال بله همیشه مستقیماً به API رسمی بله (tapi.bale.ai) متصل می‌شود و تنظیمات مسیر تلگرام هیچ اثری روی آن ندارد.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            self::renderTelegramRouteFields($settings);
        }

        echo '<details class="wctbp-form-advanced" data-wctbp-section="channel-advanced-options"><summary>' . esc_html__('گزینه‌های پیشرفته (اختیاری)', 'woo-telegram-bale-publisher') . '</summary>';
        echo '<p><label for="wctbp-outofstock">' . esc_html__('رفتار محصول ناموجود', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<select id="wctbp-outofstock" name="out_of_stock_action">';
        $actions = [
            'label' => __('ویرایش پیام با برچسب «ناموجود»', 'woo-telegram-bale-publisher'),
            'delete' => __('حذف پیام از کانال (و بازگردانی پس از موجود شدن)', 'woo-telegram-bale-publisher'),
            'keep' => __('نگه‌داشتن پیام بدون تغییر', 'woo-telegram-bale-publisher'),
        ];
        foreach ($actions as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected((string) $settings['out_of_stock_action'], $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label for="wctbp-default-template">' . esc_html__('قالب پیش‌فرض کانال', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<select id="wctbp-default-template" name="default_template_id"><option value="0">' . esc_html__('انتخاب خودکار بر اساس قالب‌های فعال', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            $scope = (string) $template->provider === '' ? __('عمومی', 'woo-telegram-bale-publisher') : Plugin::providerLabel((string) $template->provider);
            echo '<option value="' . esc_attr((string) $template->id) . '" ' . selected((int) $settings['default_template_id'], (int) $template->id, false) . '>' . esc_html((string) $template->name . ' (' . $scope . ')') . '</option>';
        }
        echo '</select></p>';
        echo '<p><label><input type="checkbox" name="is_active" value="1" ' . checked($isActive, true, false) . '> ' . esc_html__('کانال فعال است (انتشار در این کانال مجاز باشد)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<span class="description">' . esc_html__('کانال غیرفعال در صفحه محصولات مشخص شده و انتشار در آن مسدود است؛ اما پیش‌نمایش با هشدار ممکن است.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '<p><label><input type="checkbox" name="auto_publish_new" value="1" ' . checked($isEditing && (int) $editing->auto_publish_new === 1, true, false) . '> ' . esc_html__('محصولات جدید منتشرشده به‌صورت خودکار در این کانال منتشر شوند', 'woo-telegram-bale-publisher') . '</label>';
        echo '<br><span class="description">' . esc_html__('اگر خاموش باشد، انتشار و تغییرات فقط برای محصولاتی انجام می‌شود که قبلاً در این کانال منتشر شده‌اند.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '<p><label for="wctbp-non-publish">' . esc_html__('رفتار محصولات غیرمنتشرشده (پیش‌نویس/خصوصی/سطل زباله/بازیابی‌شده)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<select id="wctbp-non-publish" name="non_publish_action">';
        echo '<option value="delete" ' . selected((string) $settings['non_publish_action'], 'delete', false) . '>' . esc_html__('حذف پیام قبلی از کانال و جلوگیری از انتشار خودکار مجدد (پیش‌فرض)', 'woo-telegram-bale-publisher') . '</option>';
        echo '<option value="keep" ' . selected((string) $settings['non_publish_action'], 'keep', false) . '>' . esc_html__('نگه‌داشتن پیام قبلی بدون تغییر', 'woo-telegram-bale-publisher') . '</option>';
        echo '</select><br><span class="description">' . esc_html__('در حالت پیش‌فرض، با خارج‌شدن محصول از وضعیت «منتشرشده» کار حذف پیام در صف قرار می‌گیرد و بازگشت به انتشار خودکار انجام نمی‌شود؛ انتشار مجدد نیازمند اقدام دستی است.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '<p><label><input type="checkbox" name="republish_on_media_change" value="1" ' . checked((int) $settings['republish_on_media_change'] === 1, true, false) . '> ' . esc_html__('با تغییر تصویر اصلی محصول، پیام تازه ارسال و سپس پیام قبلی حذف شود', 'woo-telegram-bale-publisher') . '</label>';
        echo '<br><span class="description wctbp-warning">' . esc_html__('هشدار: این گزینه پیش‌فرض خاموش است. در صورت روشن‌بودن، ابتدا پیام تازه ارسال می‌شود و فقط پس از موفقیت، پیام قبلی حذف می‌شود؛ اگر حذف ناموفق باشد هر دو شناسه ثبت و به مدیر اطلاع داده می‌شود. در تلگرام تغییر عکس در صورت پشتیبانی بدون ارسال تازه انجام می‌شود؛ در بله ویرایش رسانه پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '</details>';

        submit_button($isEditing ? __('ذخیره تغییرات کانال', 'woo-telegram-bale-publisher') : __('ذخیره کانال و ادامه به تست اتصال', 'woo-telegram-bale-publisher'));
        echo '</form>';

        if ($isEditing) {
            echo '<hr>';
            echo '<div class="wctbp-subpanel"><h3>' . esc_html__('۴) تست اتصال و وضعیت کانال', 'woo-telegram-bale-publisher') . '</h3>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
            echo '<input type="hidden" name="action" value="wctbp_destination_action"><input type="hidden" name="id" value="' . esc_attr((string) $editing->id) . '">';
            Admin::nonceField('wctbp_destination_action');
            echo '<button class="button button-primary" name="do" value="test">' . esc_html__('تست اتصال واقعی', 'woo-telegram-bale-publisher') . '</button> ';
            echo '<button class="button" name="do" value="' . ($isActive ? 'deactivate' : 'activate') . '">' . esc_html($isActive ? __('غیرفعال‌سازی کانال', 'woo-telegram-bale-publisher') : __('فعال‌سازی کانال', 'woo-telegram-bale-publisher')) . '</button>';
            if ((string) $editing->provider === 'telegram' && (string) ($settings['route_mode'] ?? Transport::ROUTE_DIRECT) !== Transport::ROUTE_DIRECT) {
                echo ' <button class="button" name="do" value="route_direct" data-confirm="' . esc_attr__('مسیر اتصال به مستقیم برگردد و تنظیمات Worker پاک شود؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('بازگشت به اتصال مستقیم تلگرام', 'woo-telegram-bale-publisher') . '</button>';
            }
            echo '</form>';
            if ((string) $editing->provider === 'telegram') {
                echo '<p class="wctbp-meta">' . esc_html__('مسیر فعلی تلگرام: ', 'woo-telegram-bale-publisher') . wp_kses_post(self::routeBadge((string) ($settings['route_mode'] ?? Transport::ROUTE_DIRECT))) . '</p>';
            }
            if (!$isActive) {
                echo '<p class="wctbp-warning">' . esc_html__('این کانال غیرفعال است؛ انتشار در آن مسدود است. برای امکان انتشار، آن را فعال کنید.', 'woo-telegram-bale-publisher') . '</p>';
            }
            echo '</div>';

            echo '<p><a href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('انصراف از ویرایش و ساخت کانال جدید', 'woo-telegram-bale-publisher') . '</a></p>';
            echo '<details class="wctbp-danger-box"><summary>' . esc_html__('حذف کانال', 'woo-telegram-bale-publisher') . '</summary>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-danger-form" data-confirm="' . esc_attr__('حذف کانال، وضعیت‌های محلی آن را پاک می‌کند. مطمئن هستید؟', 'woo-telegram-bale-publisher') . '">';
            echo '<input type="hidden" name="action" value="wctbp_destination_action"><input type="hidden" name="id" value="' . esc_attr((string) $editing->id) . '">';
            Admin::nonceField('wctbp_destination_action');
            echo '<p><label for="wctbp-confirm-label">' . esc_html__('برای حذف کانال، نام آن را دقیقاً وارد کنید:', 'woo-telegram-bale-publisher') . '</label><br>';
            echo '<input id="wctbp-confirm-label" type="text" name="confirm_label" autocomplete="off" required> ';
            echo '<button class="button wctbp-danger" name="do" value="delete">' . esc_html__('حذف کانال', 'woo-telegram-bale-publisher') . '</button></p>';
            echo '</form></details>';
        }
        echo '</section>';
    }

    public static function routeLabel(string $mode): string
    {
        $map = [
            Transport::ROUTE_DIRECT => __('مستقیم به Telegram Bot API', 'woo-telegram-bale-publisher'),
            Transport::ROUTE_WORKER => __('Cloudflare Worker شخصی', 'woo-telegram-bale-publisher'),
            Transport::ROUTE_WP_PROXY => __('پراکسی HTTP استاندارد وردپرس', 'woo-telegram-bale-publisher'),
        ];
        return $map[$mode] ?? __('مستقیم به Telegram Bot API', 'woo-telegram-bale-publisher');
    }

    public static function routeBadge(string $mode): string
    {
        $mode = Destinations::sanitizeRouteMode($mode);
        $tone = $mode === Transport::ROUTE_DIRECT ? 'neutral' : 'info';
        return Admin::badge(__('مسیر: ', 'woo-telegram-bale-publisher') . self::routeLabel($mode), $tone);
    }

    /**
     * Telegram-only route selection: direct API, customer-owned Cloudflare
     * Worker or WordPress' standard HTTP proxy. Includes the ready-to-deploy
     * Worker code and the customer installation guide.
     *
     * @param array<string, mixed> $settings
     */
    private static function renderTelegramRouteFields(array $settings): void
    {
        $routeMode = Destinations::sanitizeRouteMode((string) ($settings['route_mode'] ?? Transport::ROUTE_DIRECT));
        $workerUrl = (string) ($settings['worker_url'] ?? '');
        $workerConfigured = !empty($settings['worker_secret_configured']);
        $proxy = Transport::wpProxyStatus();

        echo '<fieldset class="wctbp-form-step wctbp-telegram-route" data-wctbp-provider-fields="telegram">';
        echo '<legend>' . esc_html__('مسیر اتصال تلگرام (اختیاری)', 'woo-telegram-bale-publisher') . '</legend>';
        echo '<p class="description">' . esc_html__('این تنظیم فقط برای کانال‌های تلگرام است. کانال‌های بله مستقل‌اند و همیشه به API رسمی بله متصل می‌شوند. در هر سه حالت گواهی SSL اعتبارسنجی می‌شود (sslverify فعال).', 'woo-telegram-bale-publisher') . '</p>';
        echo '<div class="wctbp-route-options">';
        $options = [
            Transport::ROUTE_DIRECT => __('اتصال مستقیم به Telegram Bot API (پیش‌فرض)', 'woo-telegram-bale-publisher'),
            Transport::ROUTE_WORKER => __('Cloudflare Worker شخصی (اگر دسترسی مستقیم به تلگرام محدود است)', 'woo-telegram-bale-publisher'),
            Transport::ROUTE_WP_PROXY => __('پراکسی HTTP استاندارد وردپرس (WP_PROXY_HOST / WP_PROXY_PORT)', 'woo-telegram-bale-publisher'),
        ];
        foreach ($options as $mode => $label) {
            echo '<label class="wctbp-route-option"><input type="radio" name="route_mode" value="' . esc_attr($mode) . '" ' . checked($routeMode, $mode, false) . ' data-wctbp-route-mode> ' . esc_html($label) . '</label>';
        }
        echo '</div>';

        echo '<div data-wctbp-route-panel="worker">';
        echo '<p><label for="wctbp-worker-url">' . esc_html__('نشانی Cloudflare Worker (HTTPS)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-worker-url" type="url" class="regular-text" dir="ltr" name="worker_url" maxlength="500" value="' . esc_attr($workerUrl) . '" placeholder="https://wctbp-telegram-relay.example.workers.dev">';
        echo '<br><span class="description">' . esc_html__('فقط https و بدون query/fragment. نشانی باید متعلق به Worker شخصی خودتان باشد؛ سرویس واسط مشترک وجود ندارد.', 'woo-telegram-bale-publisher') . '</span></p>';
        echo '<p><label for="wctbp-worker-secret">' . esc_html__('رمز مشترک Worker (WCTBP_RELAY_SECRET)', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-worker-secret" type="password" class="regular-text" dir="ltr" name="worker_secret" maxlength="256" autocomplete="new-password" value="" placeholder="' . esc_attr($workerConfigured ? __('برای حفظ رمز فعلی خالی بگذارید', 'woo-telegram-bale-publisher') : __('حداقل ۱۶ کاراکتر بدون فاصله', 'woo-telegram-bale-publisher')) . '">';
        echo '<br><span class="description">' . ($workerConfigured
            ? esc_html__('رمز مشترک Worker ذخیره و رمزنگاری شده و دوباره نمایش داده نمی‌شود. برای جایگزینی، مقدار جدید وارد کنید.', 'woo-telegram-bale-publisher')
            : esc_html__('رمز مشترک با کلید امنیتی وردپرس رمزنگاری می‌شود و هرگز در صفحه، گزارش یا خطا نمایش داده نمی‌شود.', 'woo-telegram-bale-publisher')) . '</span></p>';
        echo '</div>';

        echo '<p class="wctbp-meta">' . esc_html__('وضعیت پراکسی HTTP وردپرس برای api.telegram.org: ', 'woo-telegram-bale-publisher');
        if (!empty($proxy['enabled'])) {
            echo wp_kses_post(Admin::badge(__('فعال', 'woo-telegram-bale-publisher'), 'success'));
        } elseif (!empty($proxy['bypassed'])) {
            echo wp_kses_post(Admin::badge(__('مستثنا شده (WP_PROXY_BYPASS_HOSTS)', 'woo-telegram-bale-publisher'), 'warning'));
        } else {
            echo wp_kses_post(Admin::badge(__('تنظیم نشده', 'woo-telegram-bale-publisher'), 'muted'));
        }
        echo ' <span class="description">' . esc_html__('برای این حالت ثابت‌های WP_PROXY_HOST و WP_PROXY_PORT در wp-config.php لازم است و api.telegram.org نباید در فهرست استثنا باشد.', 'woo-telegram-bale-publisher') . '</span></p>';

        echo '<details class="wctbp-form-advanced" data-wctbp-section="telegram-worker-guide"><summary>' . esc_html__('راه‌اندازی Cloudflare Worker تلگرام (کد آماده و مراحل)', 'woo-telegram-bale-publisher') . '</summary>';
        echo '<ol class="wctbp-steps">';
        echo '<li>' . esc_html__('در حساب Cloudflare خودتان: Workers & Pages → Create → Create Worker.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('کد زیر را جایگزین کد پیش‌فرض کنید و Deploy کنید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('در Settings → Variables and Secrets یک Secret با نام WCTBP_RELAY_SECRET و یک مقدار تصادفی حداقل ۱۶ کاراکتری بسازید (نمونه: openssl rand -hex 32).', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('نشانی Worker را در کادر بالا وارد و رمز مشترک را ذخیره کنید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('دکمه «تست اتصال واقعی» را بزنید؛ تست با getMe از طریق همان Worker انجام می‌شود و فقط با پاسخ واقعی تأیید می‌شود.', 'woo-telegram-bale-publisher') . '</li>';
        echo '<li>' . esc_html__('برای بازگشت، دکمه «بازگشت به اتصال مستقیم تلگرام» را بزنید، سپس اتصال را دوباره تست کنید.', 'woo-telegram-bale-publisher') . '</li>';
        echo '</ol>';
        echo '<p class="description">' . esc_html__('Worker فقط درخواست‌های /bot... را به api.telegram.org هدایت می‌کند و به‌عنوان پراکسی باز عمل نمی‌کند. آپلود multipart عکس نیز همان‌طور که هست از Worker عبور می‌کند.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<p class="description">' . esc_html__('حالت پراکسی HTTP وردپرس فقط از پراکسی HTTP استاندارد وردپرس (CONNECT/HTTP) استفاده می‌کند؛ SOCKS5 پیاده‌سازی و آزمایش نشده و پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        $workerFile = WCTBP_DIR . 'assets/telegram-worker/wctbp-telegram-worker.js';
        $workerCode = is_readable($workerFile) ? (string) file_get_contents($workerFile) : '';
        if ($workerCode !== '') {
            echo '<details class="wctbp-section" data-wctbp-section="telegram-worker-code"><summary>' . esc_html__('نمایش کد کامل Worker', 'woo-telegram-bale-publisher') . '</summary>';
            echo '<pre class="wctbp-preview-markup" dir="ltr">' . esc_html($workerCode) . '</pre></details>';
        }
        echo '</details>';
        echo '</fieldset>';
    }

    private static function renderConnectionStatusBox(object $destination): void
    {
        $connection = Destinations::connectionStatus($destination);
        $isActive = (int) $destination->is_active === 1;
        $labels = [
            'verified' => [__('متصل و تأییدشده', 'woo-telegram-bale-publisher'), 'success'],
            'failed' => [__('خطا در اتصال', 'woo-telegram-bale-publisher'), 'error'],
            'unverified' => [__('هنوز تست نشده', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_reconnect' => [__('نیازمند اتصال مجدد توکن', 'woo-telegram-bale-publisher'), 'error'],
        ];
        [$connectionLabel, $connectionTone] = $labels[$connection] ?? [$connection, 'neutral'];
        $message = (string) ($destination->last_test_message ?? '');
        if ($connection === 'needs_reconnect' && (string) $destination->last_test_status !== 'needs_reconnect') {
            $message = __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ توکن ربات را دوباره وارد و ذخیره کنید.', 'woo-telegram-bale-publisher');
        }
        echo '<div class="wctbp-status-box wctbp-status-' . esc_attr($isActive ? $connection : 'inactive') . '">';
        echo '<div class="wctbp-status-badges">';
        echo wp_kses_post(Admin::badge($isActive ? __('کانال فعال', 'woo-telegram-bale-publisher') : __('غیرفعال — انتشار مسدود است', 'woo-telegram-bale-publisher'), $isActive ? 'info' : 'muted'));
        echo ' ' . wp_kses_post(Admin::badge(__('آخرین وضعیت اتصال: ', 'woo-telegram-bale-publisher') . $connectionLabel, $connectionTone));
        echo '</div>';
        if (!empty($destination->last_tested_at)) {
            echo '<p class="wctbp-meta">' . esc_html__('آخرین تست (به وقت تهران): ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $destination->last_tested_at)) . '</p>';
        }
        if ((string) $destination->provider === 'telegram') {
            $settings = Destinations::settings($destination);
            echo '<p class="wctbp-meta">' . esc_html__('مسیر اتصال: ', 'woo-telegram-bale-publisher') . wp_kses_post(self::routeBadge((string) $settings['route_mode'])) . '</p>';
        }
        if ($message !== '') {
            echo '<p class="wctbp-status-message">' . esc_html($message) . '</p>';
        }
        if ($connection === 'needs_reconnect') {
            echo '<p class="wctbp-warning">' . esc_html__('ابتدا توکن ربات را در کادر «۲) توکن ربات» دوباره وارد و ذخیره کنید، سپس تست اتصال را اجرا کنید.', 'woo-telegram-bale-publisher') . '</p>';
        } elseif ($connection === 'verified') {
            echo '<p class="wctbp-status-ok">' . esc_html__('اتصال این کانال تأیید شده است.', 'woo-telegram-bale-publisher') . '</p>';
        } elseif ($connection === 'unverified') {
            echo '<p class="wctbp-muted">' . esc_html__('برای تأیید دسترسی ربات به کانال، تست اتصال را اجرا کنید.', 'woo-telegram-bale-publisher') . '</p>';
        }
        echo '</div>';
    }

    /** @param object[] $destinations */
    private static function renderList(array $destinations): void
    {
        echo '<section class="wctbp-panel"><div class="wctbp-panel-head"><h2>' . esc_html__('کانال‌های ثبت‌شده', 'woo-telegram-bale-publisher') . '</h2><span class="wctbp-count">' . esc_html((string) count($destinations)) . '</span></div>';
        if (!$destinations) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('هنوز کانالی ثبت نشده است. از فرم کنار، اولین کانال تلگرام یا بله را بسازید.', 'woo-telegram-bale-publisher') . '</p></div>';
            echo '</section>';
            return;
        }
        $connLabels = [
            'verified' => [__('متصل و تأییدشده', 'woo-telegram-bale-publisher'), 'success'],
            'failed' => [__('خطا در اتصال', 'woo-telegram-bale-publisher'), 'error'],
            'unverified' => [__('تست‌نشده', 'woo-telegram-bale-publisher'), 'warning'],
            'needs_reconnect' => [__('نیازمند اتصال مجدد توکن', 'woo-telegram-bale-publisher'), 'error'],
        ];
        $actionLabels = ['label' => __('برچسب ناموجود', 'woo-telegram-bale-publisher'), 'delete' => __('حذف پیام', 'woo-telegram-bale-publisher'), 'keep' => __('بدون تغییر', 'woo-telegram-bale-publisher')];
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr>';
        echo '<th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت کانال و اتصال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('تنظیمات', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($destinations as $destination) {
            $settings = Destinations::settings($destination);
            $isActive = (int) $destination->is_active === 1;
            $connection = Destinations::connectionStatus($destination);
            [$connLabel, $connTone] = $connLabels[$connection] ?? [$connection, 'neutral'];
            $testMessage = (string) ($destination->last_test_message ?? '');
            if ($connection === 'needs_reconnect' && (string) $destination->last_test_status !== 'needs_reconnect') {
                $testMessage = __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ توکن ربات را دوباره وارد و ذخیره کنید.', 'woo-telegram-bale-publisher');
            }
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '"><strong>' . esc_html((string) $destination->label) . '</strong> ' . wp_kses_post(Admin::badge(Plugin::providerLabel((string) $destination->provider), 'neutral'));
            if ((string) $destination->provider === 'telegram') {
                echo ' ' . wp_kses_post(self::routeBadge((string) ($settings['route_mode'] ?? Transport::ROUTE_DIRECT)));
            }
            echo '<br><code dir="ltr">' . esc_html((string) $destination->chat_id) . '</code></td>';
            echo '<td data-label="' . esc_attr__('وضعیت کانال و اتصال', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::badge($isActive ? __('فعال', 'woo-telegram-bale-publisher') : __('غیرفعال — انتشار مسدود', 'woo-telegram-bale-publisher'), $isActive ? 'success' : 'muted')) . ' ' . wp_kses_post(Admin::badge($connLabel, $connTone));
            if (!empty($destination->last_tested_at)) {
                echo '<br><small>' . esc_html__('آخرین تست: ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $destination->last_tested_at)) . '</small>';
            }
            if ($testMessage !== '') {
                echo '<br><small>' . esc_html($testMessage) . '</small>';
            }
            echo '</td>';
            echo '<td data-label="' . esc_attr__('تنظیمات', 'woo-telegram-bale-publisher') . '"><small>' . esc_html__('ناموجود: ', 'woo-telegram-bale-publisher') . esc_html($actionLabels[(string) $settings['out_of_stock_action']] ?? (string) $settings['out_of_stock_action']) . '<br>' . esc_html__('انتشار خودکار محصول جدید: ', 'woo-telegram-bale-publisher') . esc_html((int) $destination->auto_publish_new === 1 ? __('بله', 'woo-telegram-bale-publisher') : __('خیر', 'woo-telegram-bale-publisher')) . '<br>' . esc_html__('انتشار مجدد با تغییر تصویر: ', 'woo-telegram-bale-publisher') . esc_html((int) ($settings['republish_on_media_change'] ?? 0) === 1 ? __('روشن', 'woo-telegram-bale-publisher') : __('خاموش', 'woo-telegram-bale-publisher')) . '</small></td>';
            echo '<td class="wctbp-actions" data-label="' . esc_attr__('عملیات', 'woo-telegram-bale-publisher') . '">';
            echo '<a class="button button-small" href="' . esc_url(Admin::pageUrl('wctbp-channels', ['edit' => (int) $destination->id])) . '">' . esc_html__('ویرایش و تست', 'woo-telegram-bale-publisher') . '</a> ';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
            echo '<input type="hidden" name="action" value="wctbp_destination_action"><input type="hidden" name="id" value="' . esc_attr((string) $destination->id) . '">';
            Admin::nonceField('wctbp_destination_action');
            echo '<button class="button button-small" name="do" value="test">' . esc_html__('تست اتصال', 'woo-telegram-bale-publisher') . '</button></form>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }
}
