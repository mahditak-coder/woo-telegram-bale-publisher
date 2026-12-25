<?php
/**
 * Message templates admin page: CRUD, variables, CTA, live preview.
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
        add_action('wp_ajax_wctbp_template_preview', [self::class, 'ajaxTemplatePreview']);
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
        Admin::flash('success', sprintf(__('%d قالب پیش‌فرض سیستمی بازنشانی/بازسازی شد. قالب‌های سفارشی شما حفظ شدند.', 'woo-telegram-bale-publisher'), $count));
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

    public static function ajaxTemplatePreview(): void
    {
        check_ajax_referer('wctbp_template_preview', 'nonce');
        if (!current_user_can(Admin::CAP_MANAGE)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست.', 'woo-telegram-bale-publisher')], 403);
        }
        $productId = max(0, (int) ($_REQUEST['product_id'] ?? 0));
        $variationId = max(0, (int) ($_REQUEST['variation_id'] ?? 0));
        $destinationId = max(0, (int) ($_REQUEST['destination_id'] ?? 0));
        $templateId = max(0, (int) ($_REQUEST['template_id'] ?? 0));
        $body = null;
        if (isset($_REQUEST['body'])) {
            $body = Templates::sanitizeBody((string) wp_unslash((string) $_REQUEST['body']));
        }
        $destination = Destinations::get($destinationId);
        if ($productId < 1 || !$destination) {
            $error = __('محصول یا کانال انتخاب‌شده برای پیش‌نمایش معتبر نیست.', 'woo-telegram-bale-publisher');
            $payload = self::previewPayload(['ok' => false, 'error' => $error], $productId, $variationId, $destinationId);
            wp_send_json_success($payload);
        }
        if ($body !== null && Str::length($body) > Templates::MAX_BODY) {
            $error = sprintf(
                /* translators: %d: maximum template body length. */
                __('متن قالب نباید بیش از %d کاراکتر باشد.', 'woo-telegram-bale-publisher'),
                Templates::MAX_BODY
            );
            $payload = self::previewPayload(['ok' => false, 'error' => $error], $productId, $variationId, $destinationId);
            wp_send_json_success($payload);
        }
        $rendered = Publisher::render($productId, $variationId, $destinationId, $templateId, $body);
        $payload = self::previewPayload($rendered, $productId, $variationId, $destinationId);
        wp_send_json_success($payload);
    }

    /**
     * @param array<string, mixed> $rendered
     * @return array<string, mixed>
     */
    private static function previewPayload(array $rendered, int $productId, int $variationId, int $destinationId): array
    {
        $destination = Destinations::get($destinationId);
        $payload = [
            'ok' => !empty($rendered['ok']),
            'error' => Crypto::redact((string) ($rendered['error'] ?? '')),
            'text' => (string) ($rendered['text'] ?? ''),
            'visible_text' => (string) ($rendered['visible_text'] ?? ''),
            'mode' => (string) ($rendered['mode'] ?? 'text'),
            'length' => (int) ($rendered['length'] ?? 0),
            'limit' => (int) ($rendered['limit'] ?? 0),
            'warnings' => array_map('strval', (array) ($rendered['warnings'] ?? [])),
            'path' => (string) ($rendered['path'] ?? 'none'),
            'has_button' => !empty($rendered['has_button']),
            'button_text' => (string) ($rendered['button_text'] ?? ''),
            'provider' => $destination ? (string) $destination->provider : '',
            'destination_label' => $destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : '',
            'destination_active' => $destination ? ((int) $destination->is_active === 1) : false,
            'destination_status' => $destination ? Destinations::connectionStatus($destination) : 'unverified',
            'photo_url' => (string) ($rendered['media']['photo']['url'] ?? ''),
            'product_id' => $productId,
            'variation_id' => $variationId,
            'destination_id' => $destinationId,
            'product_label' => Admin::productLabel($productId, $variationId),
        ];
        $payload['html'] = Admin_Products::previewBubbleHtml($payload);
        return $payload;
    }

    /**
     * @return array<string, string> key "product_id:variation_id" => label
     */
    private static function previewProductOptions(): array
    {
        if (!function_exists('wc_get_products')) {
            return [];
        }
        $options = [];
        $products = wc_get_products([
            'limit' => 150,
            'status' => Admin_Products::PRODUCT_STATUSES,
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
                    $options[(int) $product->get_id() . ':' . (int) $child->get_id()] = (string) $child->get_name() . ' (#' . (int) $child->get_id() . ') · ' . $price;
                    if (count($options) >= 200) {
                        return $options;
                    }
                }
            } elseif (!$product->is_type('grouped')) {
                $key = (int) $product->get_id() . ':0';
                $price = is_numeric($product->get_price()) ? wp_strip_all_tags(wc_price((float) $product->get_price())) : '—';
                $options[$key] = (string) $product->get_name() . ' (#' . (int) $product->get_id() . ') · ' . $price;
            }
            if (count($options) >= 200) {
                break;
            }
        }
        return $options;
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_MANAGE);
        $editId = isset($_GET['edit']) ? max(0, (int) $_GET['edit']) : 0;
        $editing = $editId > 0 ? Templates::get($editId) : null;
        if ($editId > 0 && !$editing) {
            Admin::flash('error', __('قالب موردنظر پیدا نشد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-templates');
        }
        $templates = Templates::all();
        $variables = Templates::variables();
        $previewUser = get_transient('wctbp_preview_' . get_current_user_id());
        $defaultBody = $editing ? (string) $editing->body : (string) Templates::defaults()['standard']['body'];
        $productOptions = self::previewProductOptions();
        $destinations = Destinations::all();
        $selectedProduct = (string) ($_GET['preview_product'] ?? '');
        if (!isset($productOptions[$selectedProduct])) {
            $selectedProduct = (string) array_key_first($productOptions);
        }
        $selectedDestination = (int) ($_GET['preview_destination'] ?? 0);
        $destinationIds = array_map(static fn ($d): int => (int) $d->id, $destinations);
        if (!in_array($selectedDestination, $destinationIds, true)) {
            $selectedDestination = $destinationIds ? (int) $destinationIds[0] : 0;
        }

        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('قالب پیام‌ها', 'woo-telegram-bale-publisher'),
            __('قالب‌ها با متغیرهای مجاز سمت سرور رندر می‌شوند. پیش‌نمایش زنده کنار فرم، دقیقاً از همان موتور انتشار استفاده می‌کند.', 'woo-telegram-bale-publisher')
        );
        if (is_array($previewUser)) {
            Admin_Products::renderPreviewBox($previewUser);
        }

        echo '<div class="wctbp-grid-2 wctbp-templates-grid">';
        echo '<section class="wctbp-panel"><h2>' . esc_html($editing ? __('ویرایش قالب', 'woo-telegram-bale-publisher') : __('افزودن قالب جدید', 'woo-telegram-bale-publisher')) . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form" data-wctbp-template-form>';
        echo '<input type="hidden" name="action" value="wctbp_save_template">';
        Admin::nonceField('wctbp_save_template');
        if ($editing) {
            echo '<input type="hidden" id="wctbp-template-id" name="id" value="' . esc_attr((string) $editing->id) . '">';
        }
        echo '<p><label for="wctbp-tpl-name">' . esc_html__('نام قالب', 'woo-telegram-bale-publisher') . '</label><br>';
        echo '<input id="wctbp-tpl-name" class="regular-text" type="text" name="name" maxlength="190" required value="' . esc_attr($editing ? (string) $editing->name : '') . '"></p>';
        echo '<p><label for="wctbp-tpl-provider">' . esc_html__('دامنه پیام‌رسان', 'woo-telegram-bale-publisher') . '</label><br><select id="wctbp-tpl-provider" name="provider">';
        echo '<option value="" ' . selected($editing ? (string) $editing->provider : '', '', false) . '>' . esc_html__('عمومی (تلگرام و بله)', 'woo-telegram-bale-publisher') . '</option>';
        foreach (Plugin::providers() as $provider) {
            echo '<option value="' . esc_attr($provider) . '" ' . selected($editing ? (string) $editing->provider : '', $provider, false) . '>' . esc_html(Plugin::providerLabel($provider)) . '</option>';
        }
        echo '</select></p>';
        echo '<p><label for="wctbp-tpl-body">' . esc_html__('متن قالب', 'woo-telegram-bale-publisher') . '</label></p>';
        echo '<textarea id="wctbp-tpl-body" name="body" rows="14" class="large-text code" maxlength="' . esc_attr((string) Templates::MAX_BODY) . '" required data-wctbp-template-body>' . esc_textarea($defaultBody) . '</textarea>';
        echo '<p class="description">' . esc_html__('حداکثر ۴۰۰۰ کاراکتر. متن نهایی برای پیام متنی حداکثر ۴۰۹۶ و برای عکس/ویدیو حداکثر ۱۰۲۴ کاراکتر است؛ در صورت طولانی بودن، قالب کوتاه‌شده به‌صورت خودکار تلاش می‌شود. اگر {link} در قالب باشد، لینک متنی کوتاه نمایش داده می‌شود و دکمه اضافه نمی‌شود.', 'woo-telegram-bale-publisher') . '</p>';

        echo '<div class="wctbp-chips-wrap"><p><strong>' . esc_html__('متغیرهای مجاز (برای درج، کلیک کنید):', 'woo-telegram-bale-publisher') . '</strong></p><div class="wctbp-chips">';
        foreach ($variables as $variable) {
            $token = '{' . $variable . '}';
            echo '<button type="button" class="wctbp-chip" data-wctbp-insert="' . esc_attr($token) . '">' . esc_html($token) . '</button>';
        }
        echo '<button type="button" class="wctbp-chip" data-wctbp-insert="{attribute:slug}">' . esc_html('{attribute:slug}') . '</button>';
        echo '</div><p class="description">' . esc_html__('{attribute:slug} مقدار ویژگی محصول/تنوع را درج می‌کند؛ مثلاً {attribute:color}.', 'woo-telegram-bale-publisher') . '</p></div>';

        echo '<p><label><input type="checkbox" name="is_active" value="1" ' . checked($editing ? ((int) $editing->is_active === 1) : true, true, false) . '> ' . esc_html__('این قالب قابل انتخاب باشد', 'woo-telegram-bale-publisher') . '</label></p>';
        submit_button($editing ? __('ذخیره قالب', 'woo-telegram-bale-publisher') : __('افزودن قالب', 'woo-telegram-bale-publisher'));
        echo '</form>';
        if ($editing) {
            echo '<p><a href="' . esc_url(Admin::pageUrl('wctbp-templates')) . '">' . esc_html__('انصراف از ویرایش و ساخت قالب جدید', 'woo-telegram-bale-publisher') . '</a></p>';
        }
        echo '</section>';

        echo '<div class="wctbp-stack">';
        // Live preview panel.
        echo '<section class="wctbp-panel wctbp-template-preview" data-wctbp-template-preview data-template-id="' . esc_attr((string) $editId) . '">';
        echo '<div class="wctbp-panel-head"><h2>' . esc_html__('پیش‌نمایش زنده', 'woo-telegram-bale-publisher') . '</h2><span class="wctbp-meta" data-wctbp-preview-status aria-live="polite"></span></div>';
        if (!$destinations) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('برای پیش‌نمایش ابتدا یک کانال بسازید.', 'woo-telegram-bale-publisher') . '</p><a class="button button-primary" href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('افزودن کانال', 'woo-telegram-bale-publisher') . '</a></div>';
        } elseif (!$productOptions) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('برای پیش‌نمایش، حداقل یک محصول در ووکامرس لازم است.', 'woo-telegram-bale-publisher') . '</p></div>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form wctbp-preview-form" data-wctbp-preview-form>';
            echo '<input type="hidden" name="action" value="wctbp_preview"><input type="hidden" name="context" value="template"><input type="hidden" name="edit_template" value="' . esc_attr((string) $editId) . '">';
            Admin::nonceField('wctbp_preview');
            echo '<p><label for="wctbp-preview-product">' . esc_html__('محصول / تنوع برای پیش‌نمایش:', 'woo-telegram-bale-publisher') . '</label><br>';
            echo '<select id="wctbp-preview-product" name="preview_target" class="regular-text" data-wctbp-preview-product>';
            foreach ($productOptions as $value => $label) {
                echo '<option value="' . esc_attr((string) $value) . '" ' . selected($selectedProduct, (string) $value, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select></p>';
            echo '<p><label for="wctbp-preview-destination">' . esc_html__('کانال:', 'woo-telegram-bale-publisher') . '</label><br><select id="wctbp-preview-destination" name="destination_id" class="regular-text" data-wctbp-preview-destination>';
            foreach ($destinations as $destination) {
                $isActive = (int) $destination->is_active === 1;
                echo '<option value="' . esc_attr((string) $destination->id) . '" ' . selected($selectedDestination, (int) $destination->id, false) . '>' . esc_html((string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) . ($isActive ? '' : ' (' . __('غیرفعال', 'woo-telegram-bale-publisher') . ')')) . '</option>';
            }
            echo '</select></p>';
            if ($editId > 0) {
                echo '<p><label for="wctbp-preview-template">' . esc_html__('قالب ذخیره‌شده (برای نمایش بدون جاوااسکریپت):', 'woo-telegram-bale-publisher') . '</label><br><select id="wctbp-preview-template" name="template_id">';
                foreach ($templates as $template) {
                    if ((int) $template->is_active !== 1) {
                        continue;
                    }
                    echo '<option value="' . esc_attr((string) $template->id) . '" ' . selected($editId, (int) $template->id, false) . '>' . esc_html((string) $template->name) . '</option>';
                }
                echo '</select></p>';
            } else {
                echo '<input type="hidden" name="template_id" value="0">';
            }
            echo '<p><button class="button" type="submit">' . esc_html__('نمایش پیش‌نمایش', 'woo-telegram-bale-publisher') . '</button> <span class="description">' . esc_html__('با فعال بودن جاوااسکریپت، پیش‌نمایش زنده با تغییر متن و انتخاب‌ها به‌روز می‌شود.', 'woo-telegram-bale-publisher') . '</span></p>';
            echo '</form>';

            echo '<div class="wctbp-live-preview" data-wctbp-template-preview-output aria-live="polite">';
            if ($selectedProduct !== '' && $selectedDestination > 0) {
                $parts = explode(':', $selectedProduct);
                $initRendered = Publisher::render((int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0), $selectedDestination, $editId, $defaultBody);
                $initPayload = self::previewPayload($initRendered, (int) ($parts[0] ?? 0), (int) ($parts[1] ?? 0), $selectedDestination);
                echo wp_kses_post((string) $initPayload['html']);
            }
            echo '</div>';
        }
        echo '</section>';

        // Shared provider settings separated from per-template editing.
        echo '<section class="wctpb-panel"><h2>' . esc_html__('تنظیمات مشترک پیام ({cta})', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<p class="wctbp-muted">' . esc_html__('در تلگرام و بله دکمه شیشه‌ای پشتیبانی می‌شود؛ مسیر اصلی خرید فقط دکمه است و لینک متنی تکراری اضافه نمی‌شود. اگر قالب یا کپشن شامل {link} باشد، همان یک لینک متنی کوتاه نمایش داده می‌شود و دکمه اضافه نمی‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_save_template_settings">';
        Admin::nonceField('wctbp_save_template_settings');
        echo '<p><label for="wctbp-cta">' . esc_html__('متن دعوت به خرید:', 'woo-telegram-bale-publisher') . '</label></p>';
        echo '<textarea id="wctbp-cta" name="cta" rows="3" class="large-text" maxlength="500">' . esc_textarea(Templates::ctaText()) . '</textarea>';
        echo '<p class="description">' . esc_html__('اگر خالی بماند، متن پیش‌فرض استفاده می‌شود. حداکثر ۵۰۰ کاراکتر.', 'woo-telegram-bale-publisher') . '</p>';
        submit_button(__('ذخیره متن دعوت', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></section>';
        echo '</div></div>';

        // Registered templates.
        echo '<section class="wctbp-panel"><div class="wctbp-panel-head"><h2>' . esc_html__('قالب‌های ثبت‌شده', 'woo-telegram-bale-publisher') . '</h2><span class="wctbp-count">' . esc_html((string) count($templates)) . '</span></div>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('نام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('دامنه', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('نوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('متن', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ($templates as $template) {
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('نام', 'woo-telegram-bale-publisher') . '"><strong>' . esc_html((string) $template->name) . '</strong><br><code dir="ltr">' . esc_html((string) $template->slug) . '</code></td>';
            echo '<td data-label="' . esc_attr__('دامنه', 'woo-telegram-bale-publisher') . '">' . esc_html((string) $template->provider === '' ? __('عمومی', 'woo-telegram-bale-publisher') : Plugin::providerLabel((string) $template->provider)) . '</td>';
            echo '<td data-label="' . esc_attr__('نوع', 'woo-telegram-bale-publisher') . '">' . wp_kses_post((int) $template->is_system === 1 ? Admin::badge(__('سیستمی', 'woo-telegram-bale-publisher'), 'info') : Admin::badge(__('سفارشی', 'woo-telegram-bale-publisher'), 'neutral')) . '</td>';
            echo '<td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post((int) $template->is_active === 1 ? Admin::badge(__('فعال', 'woo-telegram-bale-publisher'), 'success') : Admin::badge(__('غیرفعال', 'woo-telegram-bale-publisher'), 'muted')) . '</td>';
            $bodyPreview = (string) $template->body;
            echo '<td data-label="' . esc_attr__('متن', 'woo-telegram-bale-publisher') . '"><small>' . esc_html(Str::truncate($bodyPreview, 120)) . (Str::length($bodyPreview) > 120 ? '…' : '') . '</small></td>';
            echo '<td class="wctbp-actions" data-label="' . esc_attr__('عملیات', 'woo-telegram-bale-publisher') . '"><a class="button button-small" href="' . esc_url(Admin::pageUrl('wctbp-templates', ['edit' => (int) $template->id])) . '">' . esc_html__('ویرایش', 'woo-telegram-bale-publisher') . '</a> ';
            if ((int) $template->is_system !== 1) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form" data-confirm="' . esc_attr__('این قالب حذف شود؟', 'woo-telegram-bale-publisher') . '">';
                echo '<input type="hidden" name="action" value="wctbp_delete_template"><input type="hidden" name="id" value="' . esc_attr((string) $template->id) . '">';
                Admin::nonceField('wctbp_delete_template');
                echo '<button class="button button-small wctbp-danger">' . esc_html__('حذف', 'woo-telegram-bale-publisher') . '</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>';
        echo '<div class="wctbp-button-row">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form" data-confirm="' . esc_attr__('قالب‌های پیش‌فرض سیستمی به حالت اولیه بازنشانی شوند؟ قالب‌های سفارشی حفظ می‌شوند.', 'woo-telegram-bale-publisher') . '">';
        echo '<input type="hidden" name="action" value="wctbp_restore_templates">';
        Admin::nonceField('wctbp_restore_templates');
        echo '<button class="button">' . esc_html__('بازنشانی قالب‌های سیستمی (حفظ قالب‌های سفارشی)', 'woo-telegram-bale-publisher') . '</button></form>';
        echo '</div>';
        echo '<p class="description">' . esc_html__('بازنشانی فقط قالب‌های سیستمی (استاندارد، تخفیف، کوتاه) را به متن پیش‌فرض برمی‌گرداند؛ قالب‌های سفارشی شما بدون تغییر می‌مانند.', 'woo-telegram-bale-publisher') . '</p>';
        echo '</section></div>';
    }
}
