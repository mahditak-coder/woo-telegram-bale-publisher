<?php
/**
 * Message templates admin page: CRUD, variables, CTA and preview.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Templates
{
    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_save_template', [self::class, 'handleSave']);
        add_action('admin_post_wctbp_delete_template', [self::class, 'handleDelete']);
        add_action('admin_post_wctbp_restore_templates', [self::class, 'handleRestore']);
        add_action('admin_post_wctbp_save_template_settings', [self::class, 'handleSaveSettings']);
    }

    public static function handleSave(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_template');
        $result = Templates::save([
            'id' => max(0, (int) ($_POST['id'] ?? 0)),
            'name' => sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))),
            'provider' => sanitize_key((string) ($_POST['provider'] ?? '')),
            'body' => (string) wp_unslash((string) ($_POST['body'] ?? '')),
            'is_active' => !empty($_POST['is_active']),
        ]);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ذخیره قالب ناموفق بود.', 'woo-telegram-bale-publisher')));
            $id = max(0, (int) ($_POST['id'] ?? 0));
            Admin::redirect('wctbp-templates', $id > 0 ? ['edit' => $id] : []);
        }
        Admin::flash('success', __('قالب ذخیره شد.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-templates');
    }

    public static function handleDelete(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_delete_template');
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $result = Templates::delete($id);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('حذف قالب ناموفق بود.', 'woo-telegram-bale-publisher')));
        } else {
            Admin::flash('success', __('قالب حذف شد.', 'woo-telegram-bale-publisher'));
        }
        Admin::redirect('wctbp-templates');
    }

    public static function handleRestore(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_restore_templates');
        $count = Templates::restoreDefaults();
        Templates::ensureDefaults();
        /* translators: %d: number of system templates restored. */
        Admin::flash('success', sprintf(__('%d قالب پیش‌فرض بازنشانی/بازسازی شد.', 'woo-telegram-bale-publisher'), $count));
        Admin::redirect('wctbp-templates');
    }

    public static function handleSaveSettings(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_template_settings');
        $cta = Templates::sanitizeBody((string) wp_unslash((string) ($_POST['cta'] ?? '')));
        if (Str::length($cta) > 500) {
            Admin::flash('error', __('متن دعوت به خرید نباید بیش از ۵۰۰ کاراکتر باشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-templates');
        }
        update_option(Templates::CTA_OPTION, $cta, false);
        Events::log('template_settings_saved', 'info', 'متن دعوت به خرید ذخیره شد.', []);
        Admin::flash('success', __('متن دعوت به خرید ذخیره شد.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-templates');
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_MANAGE);
        $editId = max(0, (int) ($_GET['edit'] ?? 0));
        $editing = $editId > 0 ? Templates::get($editId) : null;
        if ($editId > 0 && !$editing) {
            Admin::flash('error', __('قالب موردنظر پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-templates');
        }
        $templates = Templates::all();
        $variables = Templates::variables();
        $previewUser = get_transient('wctbp_preview_' . get_current_user_id());
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('قالب پیام‌ها', 'woo-telegram-bale-publisher'),
            __('متن پیام با متغیرهای مجاز سمت سرور رندر می‌شود. متغیر ناشناخته ذخیره نمی‌شود و خروجی همیشه پاک‌سازی می‌شود.', 'woo-telegram-bale-publisher')
        );
        if (is_array($previewUser)) {
            Admin_Products::renderPreviewBox($previewUser);
        }

        echo '<div class="wctbp-grid-2">';
        echo '<section class="wctbp-panel"><h2>' . esc_html($editing ? __('ویرایش قالب', 'woo-telegram-bale-publisher') : __('افزودن قالب جدید', 'woo-telegram-bale-publisher')) . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_save_template">';
        Admin::nonceField('wctbp_save_template');
        if ($editing) {
            echo '<input type="hidden" id="wctbp-template-id" name="id" value="' . esc_attr((string) $editing->id) . '">';
        }
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="wctbp-tpl-name">' . esc_html__('نام قالب', 'woo-telegram-bale-publisher') . '</label></th><td><input id="wctbp-tpl-name" class="regular-text" type="text" name="name" maxlength="190" required value="' . esc_attr($editing ? (string) $editing->name : '') . '"></td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-tpl-provider">' . esc_html__('دامنه پیام‌رسان', 'woo-telegram-bale-publisher') . '</label></th><td><select id="wctbp-tpl-provider" name="provider">';
        echo '<option value="" ' . selected($editing ? (string) $editing->provider : '', '', false) . '>' . esc_html__('عمومی (تلگرام و بله)', 'woo-telegram-bale-publisher') . '</option>';
        foreach (Plugin::providers() as $provider) {
            echo '<option value="' . esc_attr($provider) . '" ' . selected($editing ? (string) $editing->provider : '', $provider, false) . '>' . esc_html(Plugin::providerLabel($provider)) . '</option>';
        }
        echo '</select></td></tr>';
        echo '<tr><th scope="row"><label for="wctbp-tpl-body">' . esc_html__('متن قالب', 'woo-telegram-bale-publisher') . '</label></th><td>';
        echo '<textarea id="wctbp-tpl-body" name="body" rows="14" class="large-text code" maxlength="' . esc_attr((string) Templates::MAX_BODY) . '" required>' . esc_textarea($editing ? (string) $editing->body : '') . '</textarea>';
        echo '<p class="description">' . esc_html__('حداکثر ۴۰۰۰ کاراکتر. متن نهایی برای پیام متنی حداکثر ۴۰۹۶ و برای عکس/ویدیو حداکثر ۱۰۲۴ کاراکتر است؛ در صورت طولانی بودن، قالب کوتاه‌شده به‌صورت خودکار تلاش می‌شود.', 'woo-telegram-bale-publisher') . '</p></td></tr>';
        echo '<tr><th scope="row">' . esc_html__('فعال', 'woo-telegram-bale-publisher') . '</th><td><label><input type="checkbox" name="is_active" value="1" ' . checked($editing ? ((int) $editing->is_active === 1) : true, true, false) . '> ' . esc_html__('این قالب قابل انتخاب باشد', 'woo-telegram-bale-publisher') . '</label></td></tr>';
        echo '</tbody></table>';
        submit_button($editing ? __('ذخیره قالب', 'woo-telegram-bale-publisher') : __('افزودن قالب', 'woo-telegram-bale-publisher'));
        echo '</form>';
        if ($editing) {
            echo '<p><a href="' . esc_url(admin_url('admin.php?page=wctbp-templates')) . '">' . esc_html__('انصراف از ویرایش', 'woo-telegram-bale-publisher') . '</a></p>';
        }
        echo '</section>';

        echo '<div class="wctbp-stack">';
        echo '<section class="wctbp-panel"><h2>' . esc_html__('متغیرهای مجاز', 'woo-telegram-bale-publisher') . '</h2><p class="wctbp-muted">' . esc_html__('این متغیرها از داده معتبر ووکامرس پر می‌شوند. برای ویژگی محصول از قالب {attribute:slug} استفاده کنید (مثلاً {attribute:color}).', 'woo-telegram-bale-publisher') . '</p><div class="wctbp-chips">';
        foreach ($variables as $variable) {
            echo '<code>{' . esc_html($variable) . '}</code>';
        }
        echo '<code>{attribute:slug}</code>';
        echo '</div></section>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('متن دعوت به خرید ({cta})', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="wctbp_save_template_settings">';
        Admin::nonceField('wctbp_save_template_settings');
        echo '<textarea name="cta" rows="3" class="large-text" maxlength="500">' . esc_textarea(Templates::ctaText()) . '</textarea>';
        echo '<p class="description">' . esc_html__('اگر خالی بماند، متن پیش‌فرض استفاده می‌شود. حداکثر ۵۰۰ کاراکتر.', 'woo-telegram-bale-publisher') . '</p>';
        submit_button(__('ذخیره متن دعوت', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></section>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('پیش‌نمایش قالب', 'woo-telegram-bale-publisher') . '</h2>';
        $activeDestinations = Destinations::active();
        if (!$activeDestinations) {
            echo '<p class="wctbp-muted">' . esc_html__('برای پیش‌نمایش ابتدا یک مقصد فعال بسازید.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="wctbp_preview"><input type="hidden" name="context" value="template"><input type="hidden" name="edit_template" value="' . esc_attr((string) $editId) . '">';
            Admin::nonceField('wctbp_preview');
            echo '<p><label>' . esc_html__('شناسه محصول یا تنوع:', 'woo-telegram-bale-publisher') . ' <input type="number" min="1" name="product_id" required class="small-text"></label> ';
            echo '<label>' . esc_html__('شناسه تنوع (اختیاری):', 'woo-telegram-bale-publisher') . ' <input type="number" min="0" name="variation_id" value="0" class="small-text"></label> ';
            echo '<label>' . esc_html__('قالب:', 'woo-telegram-bale-publisher') . ' <select name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
            foreach ($templates as $template) {
                if ((int) $template->is_active !== 1) {
                    continue;
                }
                echo '<option value="' . esc_attr((string) $template->id) . '" ' . selected($editId, (int) $template->id, false) . '>' . esc_html((string) $template->name) . '</option>';
            }
            echo '</select></label> ';
            echo '<label>' . esc_html__('مقصد:', 'woo-telegram-bale-publisher') . ' <select name="destination_id" required>';
            foreach ($activeDestinations as $destination) {
                echo '<option value="' . esc_attr((string) $destination->id) . '">' . esc_html((string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider)) . '</option>';
            }
            echo '</select></label> ';
            submit_button(__('نمایش پیش‌نمایش', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
            echo '</p></form>';
        }
        echo '</section>';
        echo '</div></div>';

        echo '<section class="wctbp-panel"><h2>' . esc_html__('قالب‌های ثبت‌شده', 'woo-telegram-bale-publisher') . ' <span class="wctbp-count">' . esc_html((string) count($templates)) . '</span></h2>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr><th>' . esc_html__('نام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('دامنه', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('نوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('متن', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ($templates as $template) {
            echo '<tr>';
            echo '<td><strong>' . esc_html((string) $template->name) . '</strong><br><code dir="ltr">' . esc_html((string) $template->slug) . '</code></td>';
            echo '<td>' . esc_html((string) $template->provider === '' ? __('عمومی', 'woo-telegram-bale-publisher') : Plugin::providerLabel((string) $template->provider)) . '</td>';
            echo '<td>' . wp_kses_post((int) $template->is_system === 1 ? Admin::badge(__('سیستمی', 'woo-telegram-bale-publisher'), 'info') : Admin::badge(__('سفارشی', 'woo-telegram-bale-publisher'), 'neutral')) . '</td>';
            echo '<td>' . wp_kses_post((int) $template->is_active === 1 ? Admin::badge(__('فعال', 'woo-telegram-bale-publisher'), 'success') : Admin::badge(__('غیرفعال', 'woo-telegram-bale-publisher'), 'muted')) . '</td>';
            $bodyPreview = (string) $template->body;
            echo '<td><small>' . esc_html(Str::truncate($bodyPreview, 120)) . (Str::length($bodyPreview) > 120 ? '…' : '') . '</small></td>';
            echo '<td class="wctbp-actions"><a class="button button-small" href="' . esc_url(admin_url('admin.php?page=wctbp-templates&edit=' . (int) $template->id)) . '">' . esc_html__('ویرایش', 'woo-telegram-bale-publisher') . '</a> ';
            if ((int) $template->is_system !== 1) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form" data-confirm="' . esc_attr__('این قالب حذف شود؟', 'woo-telegram-bale-publisher') . '">';
                echo '<input type="hidden" name="action" value="wctbp_delete_template"><input type="hidden" name="id" value="' . esc_attr((string) $template->id) . '">';
                Admin::nonceField('wctbp_delete_template');
                echo '<button class="button button-small wctbp-danger">' . esc_html__('حذف', 'woo-telegram-bale-publisher') . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form" data-confirm="' . esc_attr__('قالب‌های پیش‌فرض سیستمی به حالت اولیه بازنشانی شوند؟', 'woo-telegram-bale-publisher') . '">';
        echo '<input type="hidden" name="action" value="wctbp_restore_templates">';
        Admin::nonceField('wctbp_restore_templates');
        echo '<button class="button">' . esc_html__('بازنشانی قالب‌های سیستمی', 'woo-telegram-bale-publisher') . '</button></form>';
        echo '</section></div>';
    }
}
