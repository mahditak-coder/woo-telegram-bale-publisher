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
        ];
        if ($input['id'] > 0) {
            $existing = Destinations::get($input['id']);
            if ($existing) {
                $input['provider'] = (string) $existing->provider;
            }
        }
        $result = Destinations::save($input);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ذخیره مقصد ناموفق بود.', 'woo-telegram-bale-publisher')));
            Admin::redirect('wctbp-channels', $input['id'] > 0 ? ['edit' => $input['id']] : []);
        }
        Admin::flash('success', __('مقصد ذخیره شد. برای اطمینان از دسترسی، تست اتصال را اجرا کنید.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-channels', ['edit' => (int) $result['id']]);
    }

    public static function handleAction(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_destination_action');
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $action = sanitize_key((string) ($_POST['do'] ?? ''));
        $destination = Destinations::get($id);
        if (!$destination) {
            Admin::flash('error', __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-channels');
        }
        if ($action === 'test') {
            $provider = Providers::get((string) $destination->provider);
            if (!$provider) {
                Admin::flash('error', __('پیام‌رسان مقصد پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-channels');
            }
            $expectedCredentials = (string) $destination->credentials_enc;
            $token = Destinations::token($id);
            $result = $provider->test($destination, $token);
            $message = Crypto::redact((string) ($result['message'] ?? ''), $token);
            Destinations::recordTest($id, !empty($result['ok']), (string) ($result['status'] ?? 'failed'), $message, $token, $expectedCredentials);
            Events::log('destination_tested', !empty($result['ok']) ? 'info' : 'warning', $message, ['destination_id' => $id]);
            unset($token);
            Admin::flash(!empty($result['ok']) ? 'success' : 'error', $message);
        } elseif ($action === 'activate' || $action === 'deactivate') {
            $active = $action === 'activate';
            $result = Destinations::setActive($id, $active);
            if (empty($result['ok'])) {
                Admin::flash('error', (string) ($result['error'] ?? __('تغییر وضعیت مقصد ناموفق بود.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-channels', ['edit' => $id]);
            }
            Events::log('destination_status', 'info', $active ? 'مقصد فعال شد.' : 'مقصد غیرفعال شد.', ['destination_id' => $id]);
            Admin::flash('success', $active ? __('مقصد فعال شد.', 'woo-telegram-bale-publisher') : __('مقصد غیرفعال شد؛ صف‌های در انتظار آن لغو شدند.', 'woo-telegram-bale-publisher'));
        } elseif ($action === 'delete') {
            $confirm = sanitize_text_field(wp_unslash((string) ($_POST['confirm_label'] ?? '')));
            if ($confirm !== (string) $destination->label) {
                Admin::flash('error', __('برای حذف، نام مقصد را دقیقاً وارد کنید.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-channels', ['edit' => $id]);
            }
            $result = Destinations::delete($id);
            if (empty($result['ok'])) {
                Admin::flash('error', (string) ($result['error'] ?? __('حذف مقصد ناموفق بود.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-channels');
            }
            Admin::flash('success', __('مقصد و وضعیت‌های محلی آن حذف شد؛ تاریخچه رخدادها حفظ شد.', 'woo-telegram-bale-publisher'));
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
            Admin::flash('error', __('مقصد موردنظر برای ویرایش پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-channels');
        }
        $destinations = Destinations::all();
        $templates = Templates::all(true);
        $providers = Providers::all();
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('مقصدهای تلگرام و بله', 'woo-telegram-bale-publisher'),
            __('چند مقصد مستقل برای هر پیام‌رسان بسازید. توکن رمزنگاری‌شده ذخیره می‌شود و هرگز در صفحه یا گزارش نمایش داده نمی‌شود.', 'woo-telegram-bale-publisher')
        );

        echo '<div class="wctbp-grid-dest">';
        echo '<section class="wctbp-panel"><h2>' . esc_html($editing ? __('ویرایش مقصد', 'woo-telegram-bale-publisher') : __('افزودن مقصد جدید', 'woo-telegram-bale-publisher')) . '</h2>';
        $selectedProvider = $editing ? (string) $editing->provider : (string) ($_GET['provider'] ?? 'telegram');
        if (!in_array($selectedProvider, Plugin::providers(), true)) {
            $selectedProvider = 'telegram';
        }
        $settings = $editing ? Destinations::settings($editing) : ['out_of_stock_action' => 'label', 'default_template_id' => 0];
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_save_destination">';
        Admin::nonceField('wctbp_save_destination');
        if ($editing) {
            echo '<input type="hidden" name="id" value="' . esc_attr((string) $editing->id) . '">';
            echo '<input type="hidden" name="provider" value="' . esc_attr((string) $editing->provider) . '">';
        }
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="wctbp-provider">' . esc_html__('پیام‌رسان', 'woo-telegram-bale-publisher') . '</label></th><td>';
        if ($editing) {
            echo '<strong>' . esc_html(Plugin::providerLabel((string) $editing->provider)) . '</strong><p class="description">' . esc_html__('پیام‌رسان مقصد موجود قابل تغییر نیست.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            echo '<select id="wctbp-provider" name="provider" required>';
            foreach ($providers as $provider) {
                echo '<option value="' . esc_attr($provider->key()) . '" ' . selected($selectedProvider, $provider->key(), false) . '>' . esc_html($provider->label()) . '</option>';
            }
            echo '</select>';
        }
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-label">' . esc_html__('نام مقصد', 'woo-telegram-bale-publisher') . '</label></th><td>';
        echo '<input id="wctbp-label" type="text" class="regular-text" name="label" maxlength="190" required value="' . esc_attr($editing ? (string) $editing->label : '') . '">';
        echo '<p class="description">' . esc_html__('مثلاً کانال اصلی تلگرام یا گروه اطلاع‌رسانی بله.', 'woo-telegram-bale-publisher') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-chat">' . esc_html__('شناسه کانال (chat_id)', 'woo-telegram-bale-publisher') . '</label></th><td>';
        echo '<input id="wctbp-chat" type="text" class="regular-text" dir="ltr" name="chat_id" maxlength="190" required value="' . esc_attr($editing ? (string) $editing->chat_id : '') . '" placeholder="-1001234567890">';
        echo '<p class="description">' . esc_html__('شناسه عددی یا نام کاربری با @. می‌توانید چند مقصد با شناسه‌های متفاوت بسازید.', 'woo-telegram-bale-publisher') . '</p></td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-token">' . esc_html__('توکن ربات', 'woo-telegram-bale-publisher') . '</label></th><td>';
        echo '<input id="wctbp-token" type="password" class="regular-text" dir="ltr" name="token" maxlength="512" autocomplete="new-password" ' . ($editing ? '' : 'required') . ' value="" placeholder="' . esc_attr($editing ? __('برای حفظ توکن فعلی خالی بگذارید', 'woo-telegram-bale-publisher') : '') . '">';
        if ($editing) {
            $hasToken = Destinations::tokenConfigured($editing);
            echo '<p class="description">' . ($hasToken
                ? esc_html__('توکن ذخیره و رمزنگاری شده است؛ مقدار آن نمایش داده نمی‌شود. برای جایگزینی، توکن جدید وارد کنید (تأییدیه اتصال پس از تعویض ریست می‌شود).', 'woo-telegram-bale-publisher')
                : esc_html__('توکن ذخیره‌شده قابل رمزگشایی نیست یا وجود ندارد؛ توکن جدید وارد و سپس اتصال را تست کنید.', 'woo-telegram-bale-publisher')) . '</p>';
        }
        echo '</td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-outofstock">' . esc_html__('رفتار محصول ناموجود', 'woo-telegram-bale-publisher') . '</label></th><td>';
        echo '<select id="wctbp-outofstock" name="out_of_stock_action">';
        $actions = [
            'label' => __('ویرایش پیام با برچسب «ناموجود»', 'woo-telegram-bale-publisher'),
            'delete' => __('حذف پیام از کانال (و بازگردانی پس از موجود شدن)', 'woo-telegram-bale-publisher'),
            'keep' => __('نگه‌داشتن پیام بدون تغییر', 'woo-telegram-bale-publisher'),
        ];
        foreach ($actions as $value => $label) {
            echo '<option value="' . esc_attr($value) . '" ' . selected((string) $settings['out_of_stock_action'], $value, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-default-template">' . esc_html__('قالب پیش‌فرض', 'woo-telegram-bale-publisher') . '</label></th><td>';
        echo '<select id="wctbp-default-template" name="default_template_id"><option value="0">' . esc_html__('— انتخاب خودکار بر اساس قالب‌های فعال —', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            $scope = (string) $template->provider === '' ? __('عمومی', 'woo-telegram-bale-publisher') : Plugin::providerLabel((string) $template->provider);
            echo '<option value="' . esc_attr((string) $template->id) . '" ' . selected((int) $settings['default_template_id'], (int) $template->id, false) . '>' . esc_html((string) $template->name . ' (' . $scope . ')') . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row">' . esc_html__('گزینه‌ها', 'woo-telegram-bale-publisher') . '</th><td>';
        echo '<label><input type="checkbox" name="is_active" value="1" ' . checked($editing ? ((int) $editing->is_active === 1) : true, true, false) . '> ' . esc_html__('مقصد فعال است', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<label><input type="checkbox" name="auto_publish_new" value="1" ' . checked($editing && (int) $editing->auto_publish_new === 1, true, false) . '> ' . esc_html__('محصولات جدید منتشرشده به‌صورت خودکار در این مقصد منتشر شوند', 'woo-telegram-bale-publisher') . '</label>';
        echo '<p class="description">' . esc_html__('اگر خاموش باشد، انتشار و تغییرات فقط برای محصولاتی انجام می‌شود که قبلاً در این مقصد منتشر شده‌اند.', 'woo-telegram-bale-publisher') . '</p>';
        echo '</td></tr>';
        echo '</tbody></table>';
        submit_button($editing ? __('ذخیره تغییرات مقصد', 'woo-telegram-bale-publisher') : __('افزودن مقصد', 'woo-telegram-bale-publisher'));
        echo '</form>';
        if ($editing) {
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=wctbp-channels')) . '">' . esc_html__('انصراف از ویرایش و ساخت مقصد جدید', 'woo-telegram-bale-publisher') . '</a></p>';
            echo '<hr><h3>' . esc_html__('تست اتصال و حذف مقصد', 'woo-telegram-bale-publisher') . '</h3>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
            echo '<input type="hidden" name="action" value="wctbp_destination_action"><input type="hidden" name="id" value="' . esc_attr((string) $editing->id) . '">';
            Admin::nonceField('wctbp_destination_action');
            echo '<button class="button button-primary" name="do" value="test">' . esc_html__('تست واقعی اتصال', 'woo-telegram-bale-publisher') . '</button> ';
            echo '<button class="button" name="do" value="' . ((int) $editing->is_active === 1 ? 'deactivate' : 'activate') . '">' . esc_html((int) $editing->is_active === 1 ? __('غیرفعال‌سازی مقصد', 'woo-telegram-bale-publisher') : __('فعال‌سازی مقصد', 'woo-telegram-bale-publisher')) . '</button>';
            echo '</form>';
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-danger-form" data-confirm="' . esc_attr__('حذف مقصد، وضعیت‌های محلی آن را پاک می‌کند. مطمئن هستید؟', 'woo-telegram-bale-publisher') . '">';
            echo '<input type="hidden" name="action" value="wctbp_destination_action"><input type="hidden" name="id" value="' . esc_attr((string) $editing->id) . '">';
            Admin::nonceField('wctbp_destination_action');
            echo '<p><label for="wctbp-confirm-label">' . esc_html__('برای حذف مقصد، نام آن را دقیقاً وارد کنید:', 'woo-telegram-bale-publisher') . '</label><br>';
            echo '<input id="wctbp-confirm-label" type="text" name="confirm_label" autocomplete="off" required> ';
            echo '<button class="button wctbp-danger" name="do" value="delete">' . esc_html__('حذف مقصد', 'woo-telegram-bale-publisher') . '</button></p>';
            echo '</form>';
        }
        echo '</section>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('مقصدهای ثبت‌شده', 'woo-telegram-bale-publisher') . ' <span class="wctbp-count">' . esc_html((string) count($destinations)) . '</span></h2>';
        if (!$destinations) {
            echo '<p class="wctbp-muted">' . esc_html__('هنوز مقصدی ثبت نشده است.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr>';
            echo '<th>' . esc_html__('مقصد', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام‌رسان', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('تأییدیه اتصال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('رفتار ناموجود', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('انتشار خودکار جدید', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th>';
            echo '</tr></thead><tbody>';
            $testLabels = [
                'verified' => [__('تأییدشده', 'woo-telegram-bale-publisher'), 'success'],
                'failed' => [__('ناموفق', 'woo-telegram-bale-publisher'), 'error'],
                'unverified' => [__('تست‌نشده', 'woo-telegram-bale-publisher'), 'warning'],
                'needs_reconnect' => [__('نیازمند ورود مجدد توکن', 'woo-telegram-bale-publisher'), 'error'],
            ];
            $actionLabels = ['label' => __('برچسب ناموجود', 'woo-telegram-bale-publisher'), 'delete' => __('حذف پیام', 'woo-telegram-bale-publisher'), 'keep' => __('بدون تغییر', 'woo-telegram-bale-publisher')];
            foreach ($destinations as $destination) {
                $settings = Destinations::settings($destination);
                $connection = Destinations::connectionStatus($destination);
                $test = $testLabels[$connection] ?? [$connection, 'neutral'];
                $testMessage = (string) ($destination->last_test_message ?? '');
                if ($connection === 'needs_reconnect' && (string) $destination->last_test_status !== 'needs_reconnect') {
                    $testMessage = __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ توکن ربات را دوباره وارد و ذخیره کنید.', 'woo-telegram-bale-publisher');
                }
                echo '<tr>';
                echo '<td><strong>' . esc_html((string) $destination->label) . '</strong><br><code dir="ltr">' . esc_html((string) $destination->chat_id) . '</code>' . ((int) $destination->auto_publish_new === 1 ? '<br><span class="wctbp-muted">' . esc_html__('انتشار خودکار محصول جدید', 'woo-telegram-bale-publisher') . '</span>' : '') . '</td>';
                echo '<td>' . esc_html(Plugin::providerLabel((string) $destination->provider)) . '</td>';
                echo '<td>' . wp_kses_post(Admin::badge((int) $destination->is_active === 1 ? __('فعال', 'woo-telegram-bale-publisher') : __('غیرفعال', 'woo-telegram-bale-publisher'), (int) $destination->is_active === 1 ? 'success' : 'muted')) . '</td>';
                echo '<td>' . wp_kses_post(Admin::badge($test[0], $test[1]));
                if (!empty($destination->last_tested_at)) {
                    echo '<br><small dir="ltr">' . esc_html((string) $destination->last_tested_at) . '</small>';
                }
                if ($testMessage !== '') {
                    echo '<br><small>' . esc_html($testMessage) . '</small>';
                }
                echo '</td>';
                echo '<td>' . esc_html($actionLabels[(string) $settings['out_of_stock_action']] ?? (string) $settings['out_of_stock_action']) . '</td>';
                echo '<td>' . ((int) $destination->auto_publish_new === 1 ? esc_html__('بله', 'woo-telegram-bale-publisher') : esc_html__('خیر', 'woo-telegram-bale-publisher')) . '</td>';
                echo '<td class="wctbp-actions">';
                echo '<a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wctbp-channels&edit=' . (int) $destination->id)) . '">' . esc_html__('ویرایش', 'woo-telegram-bale-publisher') . '</a> ';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_destination_action"><input type="hidden" name="id" value="' . esc_attr((string) $destination->id) . '">';
                Admin::nonceField('wctbp_destination_action');
                echo '<button class="button button-small" name="do" value="test">' . esc_html__('تست', 'woo-telegram-bale-publisher') . '</button></form>';
                echo '</td></tr>';
            }
            echo '</tbody></table></div>';
        }
        echo '</section>';
        echo '</div>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('محدودیت‌ها و پشتیبانی API', 'woo-telegram-bale-publisher') . '</h2><div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr><th>' . esc_html__('پیام‌رسان', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('حالت‌های رسانه', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('بررسی مجوز عضویت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('محدودیت ارسال (پیش‌فرض)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ($providers as $provider) {
            $limits = $provider->rateLimits();
            echo '<tr><td>' . esc_html($provider->label()) . '</td><td dir="ltr">' . esc_html(implode(', ', $provider->mediaModes())) . '</td><td>' . ($provider->supports('get_chat_member') ? esc_html__('پشتیبانی می‌شود', 'woo-telegram-bale-publisher') : esc_html__('در API این پیام‌رسان ارائه نمی‌شود؛ با نخستین ارسال واقعی مشخص می‌شود', 'woo-telegram-bale-publisher')) . '</td><td dir="ltr">' . esc_html(sprintf('%d ms / %d per min', (int) $limits['min_interval_ms'], (int) $limits['max_per_minute'])) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
        echo '</div>';
    }
}
