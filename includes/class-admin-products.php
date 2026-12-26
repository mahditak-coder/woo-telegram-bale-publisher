<?php
/**
 * Products admin page: search, variation selection, preview, per-destination
 * publish/unpause/reconcile, personalization and secure bulk tasks.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Admin_Products
{
    public const PRODUCT_STATUSES = ['publish', 'draft', 'pending', 'private'];
    public const PRODUCT_TYPES = ['simple', 'variable', 'grouped', 'external'];

    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_product_action', [self::class, 'handleProductAction']);
        add_action('admin_post_wctbp_bulk_action', [self::class, 'handleBulkAction']);
        add_action('admin_post_wctbp_personalize', [self::class, 'handlePersonalize']);
        add_action('admin_post_wctbp_preview', [self::class, 'handlePreview']);
        add_action('wp_ajax_wctbp_product_search', [self::class, 'ajaxProductSearch']);
    }

    public static function productEditUrl(int $productId, int $variationId = 0): string
    {
        $args = ['page' => 'wctbp-products', 'product_id' => $productId];
        if ($variationId > 0) {
            $args['var_id'] = $variationId;
        }
        return add_query_arg($args, admin_url('admin.php'));
    }

    public static function productTypeLabel(string $type): string
    {
        $map = [
            'simple' => __('ساده', 'woo-telegram-bale-publisher'),
            'variable' => __('متغیر', 'woo-telegram-bale-publisher'),
            'grouped' => __('گروهی', 'woo-telegram-bale-publisher'),
            'external' => __('بیرونی', 'woo-telegram-bale-publisher'),
            'variation' => __('تنوع', 'woo-telegram-bale-publisher'),
        ];
        return $map[$type] ?? $type;
    }

    public static function productStatusLabel(string $status): string
    {
        $map = [
            'publish' => __('منتشرشده', 'woo-telegram-bale-publisher'),
            'draft' => __('پیش‌نویس', 'woo-telegram-bale-publisher'),
            'pending' => __('در انتظار بررسی', 'woo-telegram-bale-publisher'),
            'private' => __('خصوصی', 'woo-telegram-bale-publisher'),
            'trash' => __('زباله‌دان', 'woo-telegram-bale-publisher'),
        ];
        return $map[$status] ?? $status;
    }

    public static function remoteKindLabel(string $kind): string
    {
        $map = [
            'text' => __('متن', 'woo-telegram-bale-publisher'),
            'photo' => __('عکس', 'woo-telegram-bale-publisher'),
            'video' => __('ویدیو', 'woo-telegram-bale-publisher'),
        ];
        return $map[$kind] ?? ($kind !== '' ? $kind : '—');
    }

    /**
     * Searches products by name, SKU, numeric product/variation ID, variation
     * name and variation attributes. Returns parent product matches and exact
     * variation matches (in priority order, deduplicated).
     *
     * @return array<int, array{product_id:int, variation_id:int, title:string, variation_title:string, sku:string, type:string, source:string, product:\WC_Product, variation:\WC_Product|null}>
     */
    public static function searchProducts(string $term, int $limit = 20): array
    {
        global $wpdb;
        $term = trim(sanitize_text_field($term));
        if ($term === '' || Str::length($term) > 100) {
            return [];
        }
        $limit = max(1, min(300, $limit));
        $matches = [];
        $add = static function (int $productId, int $variationId = 0, string $sku = '', string $source = '') use (&$matches): void {
            if ($productId < 1) {
                return;
            }
            $key = $productId . ':' . $variationId;
            if (isset($matches[$key])) {
                return;
            }
            $matches[$key] = [
                'product_id' => $productId,
                'variation_id' => $variationId,
                'sku' => $sku,
                'source' => $source,
            ];
        };

        // 1) Numeric product or variation ID.
        if (ctype_digit($term)) {
            $direct = function_exists('wc_get_product') ? wc_get_product((int) $term) : null;
            if ($direct instanceof \WC_Product) {
                if ($direct->is_type('variation') && (int) $direct->get_parent_id() > 0) {
                    $add((int) $direct->get_parent_id(), (int) $direct->get_id(), (string) $direct->get_sku(), 'id');
                } else {
                    $add((int) $direct->get_id(), 0, (string) $direct->get_sku(), 'id');
                }
            }
        }

        // 2) SKU (exact match first, then partial) on products and variations.
        $like = '%' . $wpdb->esc_like($term) . '%';
        $skuRows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_type, p.post_parent, pm.meta_value AS sku
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_sku' AND pm.meta_value <> '' AND pm.meta_value LIKE %s
               AND p.post_type IN ('product', 'product_variation')
               AND p.post_status NOT IN ('trash', 'auto-draft')
             ORDER BY (pm.meta_value = %s) DESC, p.ID ASC
             LIMIT 60",
            $like,
            $term
        )) ?: [];
        foreach ($skuRows as $row) {
            $sku = (string) $row->sku;
            if ((string) $row->post_type === 'product_variation') {
                $add((int) $row->post_parent, (int) $row->ID, $sku, 'sku');
            } else {
                $add((int) $row->ID, 0, $sku, 'sku');
            }
        }

        // 3) Product name / description search.
        $query = new \WP_Query([
            'post_type' => 'product',
            'post_status' => self::PRODUCT_STATUSES,
            's' => $term,
            'posts_per_page' => 30,
            'fields' => 'ids',
            'no_found_rows' => true,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);
        foreach ((array) $query->posts as $id) {
            $product = function_exists('wc_get_product') ? wc_get_product((int) $id) : null;
            $add((int) $id, 0, $product instanceof \WC_Product ? (string) $product->get_sku() : '', 'name');
        }

        // 4) Variation title / excerpt search.
        $varRows = $wpdb->get_results($wpdb->prepare(
            "SELECT ID, post_parent
             FROM {$wpdb->posts}
             WHERE post_type = 'product_variation' AND post_parent > 0
               AND post_status NOT IN ('trash', 'auto-draft')
               AND (post_title LIKE %s OR post_excerpt LIKE %s)
             ORDER BY ID ASC
             LIMIT 40",
            $like,
            $like
        )) ?: [];
        foreach ($varRows as $row) {
            $add((int) $row->post_parent, (int) $row->ID, '', 'variation_name');
        }

        // 5) Variation attribute values (e.g. «قرمز», «large»).
        $attrRows = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_parent
             FROM {$wpdb->postmeta} pm
             INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key LIKE %s AND pm.meta_value <> '' AND pm.meta_value LIKE %s
               AND p.post_type = 'product_variation' AND p.post_parent > 0
               AND p.post_status NOT IN ('trash', 'auto-draft')
             ORDER BY p.ID ASC
             LIMIT 40",
            $wpdb->esc_like('attribute') . '%',
            $like
        )) ?: [];
        foreach ($attrRows as $row) {
            $add((int) $row->post_parent, (int) $row->ID, '', 'attribute');
        }

        $items = [];
        foreach ($matches as $match) {
            if (count($items) >= $limit) {
                break;
            }
            $pid = (int) $match['product_id'];
            $vid = (int) $match['variation_id'];
            $product = function_exists('wc_get_product') ? wc_get_product($pid) : null;
            if (!$product instanceof \WC_Product || $product->is_type('variation')) {
                continue;
            }
            $variation = null;
            if ($vid > 0) {
                $variation = wc_get_product($vid);
                if (!$variation instanceof \WC_Product || !$variation->is_type('variation') || (int) $variation->get_parent_id() !== $pid) {
                    continue;
                }
            }
            $sku = (string) $match['sku'];
            if ($sku === '') {
                $sku = $variation ? (string) $variation->get_sku() : (string) $product->get_sku();
            }
            $items[] = [
                'product_id' => $pid,
                'variation_id' => $vid,
                'title' => (string) $product->get_name(),
                'variation_title' => $variation ? (string) $variation->get_name() : '',
                'sku' => $sku,
                'type' => (string) $product->get_type(),
                'source' => (string) $match['source'],
                'product' => $product,
                'variation' => $variation,
            ];
        }
        return $items;
    }

    public static function handlePreview(): void
    {
        check_admin_referer('wctbp_preview', Admin::NONCE);
        $context = sanitize_key((string) ($_POST['context'] ?? 'product'));
        if (!in_array($context, ['product', 'template'], true)) {
            $context = 'product';
        }
        $requiredCap = $context === 'template' ? Admin::CAP_MANAGE : Admin::CAP_PUBLISH;
        if (!current_user_can($requiredCap)) {
            wp_die(
                esc_html__('شما اجازه دسترسی به این بخش را ندارید.', 'woo-telegram-bale-publisher'),
                esc_html__('دسترسی غیرمجاز', 'woo-telegram-bale-publisher'),
                ['response' => 403]
            );
        }
        $productId = max(0, (int) ($_POST['product_id'] ?? 0));
        $variationId = max(0, (int) ($_POST['variation_id'] ?? 0));
        $previewTarget = (string) ($_POST['preview_target'] ?? '');
        if ($previewTarget !== '' && preg_match('/^(\d+):(\d+)$/', $previewTarget, $targetMatch)) {
            $productId = (int) $targetMatch[1];
            $variationId = (int) $targetMatch[2];
        }
        $destinationId = max(0, (int) ($_POST['destination_id'] ?? 0));
        $templateId = max(0, (int) ($_POST['template_id'] ?? 0));
        $bodyOverride = null;
        if ($context === 'template' && isset($_POST['template_body'])) {
            $bodyOverride = (string) wp_unslash((string) $_POST['template_body']);
        }
        $rendered = Publisher::render($productId, $variationId, $destinationId, $templateId, $bodyOverride);
        $destination = Destinations::get($destinationId);
        $preview = [
            'ok' => !empty($rendered['ok']),
            'error' => Crypto::redact((string) ($rendered['error'] ?? '')),
            'text' => (string) ($rendered['text'] ?? ''),
            'visible_text' => (string) ($rendered['visible_text'] ?? ''),
            'mode' => (string) ($rendered['mode'] ?? 'text'),
            'length' => (int) ($rendered['length'] ?? 0),
            'limit' => (int) ($rendered['limit'] ?? 0),
            'warnings' => array_map('strval', (array) ($rendered['warnings'] ?? [])),
            'price' => (float) ($rendered['price'] ?? 0),
            'product_id' => $productId,
            'variation_id' => $variationId,
            'destination_id' => $destinationId,
            'destination_label' => $destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : '',
            'destination_active' => $destination ? ((int) $destination->is_active === 1) : false,
            'destination_status' => $destination ? Destinations::connectionStatus($destination) : 'unverified',
            'provider' => $destination ? (string) $destination->provider : '',
            'photo_url' => (string) ($rendered['media']['photo']['url'] ?? ''),
            'path' => (string) ($rendered['path'] ?? 'none'),
            'has_button' => !empty($rendered['has_button']),
            'button_text' => (string) ($rendered['button_text'] ?? ''),
            'button_url' => (string) ($rendered['button_url'] ?? ''),
            'button_supported' => !empty($rendered['button_supported']),
            'template_id' => (int) ($rendered['template_id'] ?? 0),
            'requested_template_id' => $templateId,
            'product_label' => Admin::productLabel($productId, $variationId),
            'created_at' => Plugin::nowUtc(),
        ];
        set_transient('wctbp_preview_' . get_current_user_id(), $preview, 300);
        if ($context === 'template') {
            $edit = max(0, (int) ($_POST['edit_template'] ?? 0));
            Admin::redirect('wctbp-templates', $edit > 0 ? ['edit' => $edit] : []);
        }
        $back = ['product_id' => $productId];
        if ($variationId > 0) {
            $back['var_id'] = $variationId;
        }
        if ($destinationId > 0) {
            $back['destination_id'] = $destinationId;
        }
        Admin::redirect('wctbp-products', $back);
    }

    /**
     * Builds the Telegram/Bale-like message bubble used by server previews and
     * live template preview AJAX responses. Every field is escaped here.
     *
     * @param array<string, mixed> $preview
     */
    public static function previewBubbleHtml(array $preview): string
    {
        $ok = !empty($preview['ok']);
        $provider = (string) ($preview['provider'] ?? 'telegram');
        if (!in_array($provider, Plugin::providers(), true)) {
            $provider = 'telegram';
        }
        $providerLabel = Plugin::providerLabel($provider);
        $destinationLabel = (string) ($preview['destination_label'] ?? '');
        $html = '<div class="wctbp-msg wctbp-provider-' . esc_attr($provider) . '">';
        $html .= '<div class="wctbp-msg-head">';
        $html .= '<span class="wctbp-msg-avatar" aria-hidden="true">' . esc_html(Str::truncate($providerLabel, 1)) . '</span>';
        $html .= '<div class="wctbp-msg-channel"><strong>' . esc_html($destinationLabel !== '' ? $destinationLabel : __('کانال مقصد', 'woo-telegram-bale-publisher')) . '</strong><span>' . esc_html($providerLabel) . '</span></div>';
        $html .= '</div>';
        if (!$ok) {
            $html .= '<div class="wctbp-msg-error" role="alert">' . esc_html((string) ($preview['error'] ?? __('رندر ناموفق بود.', 'woo-telegram-bale-publisher'))) . '</div>';
        } else {
            $photo = (string) ($preview['photo_url'] ?? '');
            if ($photo !== '' && Media::isHttpUrl($photo)) {
                $html .= '<div class="wctbp-msg-photo"><img src="' . esc_url($photo) . '" alt="' . esc_attr__('تصویر محصول', 'woo-telegram-bale-publisher') . '" loading="lazy"></div>';
            }
            $visible = (string) ($preview['visible_text'] ?? '');
            if ($visible === '') {
                $visible = (string) ($preview['text'] ?? '');
            }
            $html .= '<div class="wctbp-msg-text" dir="auto">' . esc_html($visible) . '</div>';
            if (!empty($preview['has_button']) && (string) ($preview['button_text'] ?? '') !== '') {
                $html .= '<div class="wctbp-msg-button">' . esc_html((string) $preview['button_text']) . '</div>';
            }
            $html .= '<div class="wctbp-msg-meta">';
            $html .= '<span>' . esc_html(sprintf(
                /* translators: 1: current rendered length, 2: character limit. */
                __('طول پیام: %1$d از %2$d', 'woo-telegram-bale-publisher'),
                (int) ($preview['length'] ?? 0),
                (int) ($preview['limit'] ?? 0)
            )) . '</span>';
            $path = (string) ($preview['path'] ?? '');
            if ($path === 'button') {
                $html .= '<span>' . esc_html__('مسیر خرید: دکمه شیشه‌ای (بدون لینک تکراری)', 'woo-telegram-bale-publisher') . '</span>';
            } elseif ($path === 'text') {
                $html .= '<span>' . esc_html__('مسیر خرید: لینک متنی کوتاه', 'woo-telegram-bale-publisher') . '</span>';
            }
            $html .= '</div>';
        }
        $warnings = array_values(array_filter(array_map('strval', (array) ($preview['warnings'] ?? []))));
        if ($warnings) {
            $html .= '<ul class="wctbp-msg-warnings" role="alert">';
            foreach ($warnings as $warning) {
                $html .= '<li>' . esc_html($warning) . '</li>';
            }
            $html .= '</ul>';
        }
        $html .= '</div>';
        return $html;
    }

    /** @param array<string, mixed> $preview */
    public static function renderPreviewBox(array $preview): void
    {
        delete_transient('wctbp_preview_' . get_current_user_id());
        $ok = !empty($preview['ok']);
        echo '<section class="wctbp-panel wctbp-preview ' . ($ok ? 'is-ok' : 'is-error') . '" aria-label="' . esc_attr__('پیش‌نمایش پیام', 'woo-telegram-bale-publisher') . '">';
        echo '<div class="wctbp-panel-head"><h2>' . esc_html__('پیش‌نمایش پیام', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<span class="wctbp-meta">' . esc_html((string) ($preview['product_label'] ?? Admin::productLabel((int) ($preview['product_id'] ?? 0), (int) ($preview['variation_id'] ?? 0)))) . '</span></div>';
        echo '<p class="wctbp-meta">'
            . esc_html(sprintf(
                /* translators: 1: provider label, 2: media mode label */
                __('پیام‌رسان: %1$s · حالت رسانه: %2$s', 'woo-telegram-bale-publisher'),
                Plugin::providerLabel((string) ($preview['provider'] ?? 'telegram')),
                Media::modeLabel((string) ($preview['mode'] ?? 'text'))
            ))
            . '</p>';
        echo wp_kses_post(self::previewBubbleHtml($preview));
        if ($ok) {
            echo '<details class="wctbp-markup"><summary>' . esc_html__('متن فنی ارسال‌شده به API (HTML/Markdown)', 'woo-telegram-bale-publisher') . '</summary>';
            echo '<pre class="wctbp-preview-markup" dir="ltr">' . esc_html((string) ($preview['text'] ?? '')) . '</pre></details>';
        }
        if (!empty($preview['destination_id']) && empty($preview['destination_active'])) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('کانال انتخاب‌شده غیرفعال است؛ پیش‌نمایش نمایش داده می‌شود اما انتشار در آن مسدود است.', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('مدیریت کانال‌ها', 'woo-telegram-bale-publisher') . '</a></p></div>';
        } elseif (($preview['destination_status'] ?? '') === 'needs_reconnect') {
            echo '<div class="notice notice-error inline"><p>' . esc_html__('اتصال این کانال نیازمند ورود مجدد توکن و تست دوباره است.', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url(Admin::pageUrl('wctbp-channels', ['edit' => (int) ($preview['destination_id'] ?? 0)])) . '">' . esc_html__('اصلاح اتصال کانال', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }
        if ($ok && !empty($preview['destination_active']) && Admin::currentPage() === 'wctbp-products') {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form wctbp-preview-publish">';
            echo '<input type="hidden" name="action" value="wctbp_product_action">';
            echo '<input type="hidden" name="do" value="sync">';
            echo '<input type="hidden" name="product_id" value="' . esc_attr((string) (int) ($preview['product_id'] ?? 0)) . '">';
            echo '<input type="hidden" name="variation_id" value="' . esc_attr((string) (int) ($preview['variation_id'] ?? 0)) . '">';
            echo '<input type="hidden" name="destination_id" value="' . esc_attr((string) (int) ($preview['destination_id'] ?? 0)) . '">';
            echo '<input type="hidden" name="template_id" value="' . esc_attr((string) (int) ($preview['requested_template_id'] ?? 0)) . '">';
            Admin::nonceField('wctbp_product_action');
            echo '<button class="button button-primary">' . esc_html__('انتشار / همگام‌سازی در این کانال', 'woo-telegram-bale-publisher') . '</button>';
            echo '</form>';
        }
        echo '</section>';
    }

    public static function handleProductAction(): void
    {
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_product_action');
        $do = sanitize_key((string) ($_POST['do'] ?? ''));
        $destinationId = max(0, (int) ($_POST['destination_id'] ?? 0));
        $productId = max(0, (int) ($_POST['product_id'] ?? 0));
        $variationId = max(0, (int) ($_POST['variation_id'] ?? 0));
        $templateId = max(0, (int) ($_POST['template_id'] ?? 0));
        $destination = Destinations::get($destinationId);
        if (!$destination || $productId < 1) {
            Admin::flash('error', __('کانال یا محصول معتبر نیست.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products');
        }
        $back = ['product_id' => $productId];
        if ($variationId > 0) {
            $back['var_id'] = $variationId;
        }
        if (in_array($do, ['sync', 'resync'], true) && (int) $destination->is_active !== 1) {
            Admin::flash('error', __('این کانال غیرفعال است؛ برای انتشار ابتدا آن را در صفحه کانال‌ها فعال کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $back);
        }
        if (in_array($do, ['resync', 'unpublish'], true) && empty($_POST['_wctbp_confirmed']) && empty($_POST['confirm_destructive'])) {
            Admin::flash('error', __('این عملیات پیام‌های کانال را تغییر می‌دهد؛ ابتدا کادر تأیید عملیات حساس را علامت بزنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $back);
        }
        switch ($do) {
            case 'sync':
                $result = Publisher::sync($productId, $variationId, $destinationId, 'manual', $templateId, true);
                if (empty($result['ok'])) {
                    Admin::flash('error', (string) ($result['error'] ?? __('انتشار ناموفق بود.', 'woo-telegram-bale-publisher')));
                } elseif (!empty($result['queued'])) {
                    Admin::flash('success', __('انتشار/همگام‌سازی در صف قرار گرفت.', 'woo-telegram-bale-publisher'));
                } else {
                    Admin::flash('info', __('پیام از قبل به‌روز است؛ تغییری لازم نبود.', 'woo-telegram-bale-publisher'));
                }
                break;
            case 'pause':
                States::setPaused($destinationId, $productId, $variationId, true);
                Events::log('product_paused', 'info', __('همگام‌سازی خودکار این محصول در کانال متوقف شد.', 'woo-telegram-bale-publisher'), ['destination_id' => $destinationId, 'product_id' => $productId]);
                Admin::flash('success', __('همگام‌سازی خودکار متوقف شد؛ پیام فعلی کانال بدون تغییر ماند.', 'woo-telegram-bale-publisher'));
                break;
            case 'resume':
                States::setPaused($destinationId, $productId, $variationId, false);
                $state = States::get($destinationId, $productId, $variationId);
                if ($state && in_array((string) $state->state, ['unknown', 'needs_review'], true)) {
                    Admin::flash('warning', __('توقف برداشته شد، اما به‌دلیل وضعیت نامشخص/نیازمند بررسی، همگام‌سازی خودکار انجام نمی‌شود؛ ابتدا تطبیق دستی یا انتشار مجدد را انجام دهید.', 'woo-telegram-bale-publisher'));
                } else {
                    $result = Publisher::sync($productId, $variationId, $destinationId, 'manual_resume', 0, true);
                    if (empty($result['ok'])) {
                        Admin::flash('error', (string) ($result['error'] ?? __('همگام‌سازی ناموفق بود.', 'woo-telegram-bale-publisher')));
                    } elseif (!empty($result['queued'])) {
                        Admin::flash('success', __('توقف برداشته شد و همگام‌سازی در صف قرار گرفت.', 'woo-telegram-bale-publisher'));
                    } else {
                        Admin::flash('info', __('توقف برداشته شد؛ پیام از قبل به‌روز است.', 'woo-telegram-bale-publisher'));
                    }
                }
                break;
            case 'resync':
                $result = Publisher::resync($productId, $variationId, $destinationId, $templateId);
                Admin::flash(!empty($result['ok']) ? 'success' : 'error', !empty($result['ok'])
                    ? __('انتشار مجدد (حذف پیام قبلی و ارسال تازه) در صف قرار گرفت.', 'woo-telegram-bale-publisher')
                    : (string) ($result['error'] ?? __('انتشار مجدد ناموفق بود.', 'woo-telegram-bale-publisher')));
                break;
            case 'unpublish':
                $result = Publisher::unpublish($productId, $variationId, $destinationId, false, true, 'manual_unpublish');
                Admin::flash(!empty($result['ok']) ? 'success' : 'error', !empty($result['ok'])
                    ? (!empty($result['skipped']) ? __('پیام راه دوری برای حذف وجود نداشت؛ وضعیت محلی متوقف شد.', 'woo-telegram-bale-publisher') : __('توقف انتشار در صف قرار گرفت.', 'woo-telegram-bale-publisher'))
                    : (string) ($result['error'] ?? __('توقف انتشار ناموفق بود.', 'woo-telegram-bale-publisher')));
                break;
            case 'reconcile_published':
                $remoteId = trim(sanitize_text_field(wp_unslash((string) ($_POST['remote_message_id'] ?? ''))));
                $remoteKind = sanitize_key((string) ($_POST['remote_kind'] ?? 'text'));
                if ($remoteId === '' || !preg_match('/^[A-Za-z0-9_.:=-]{1,190}$/', $remoteId)) {
                    Admin::flash('error', __('شناسه پیام راه دور معتبر نیست.', 'woo-telegram-bale-publisher'));
                    break;
                }
                if (!in_array($remoteKind, ['text', 'photo', 'video'], true)) {
                    $remoteKind = 'text';
                }
                $rendered = Publisher::render($productId, $variationId, $destinationId, 0);
                $identity = !empty($rendered['ok']) && (string) $rendered['mode'] === $remoteKind ? (string) $rendered['media_identity'] : ($remoteKind === 'text' ? 'text' : '');
                States::upsert($destinationId, $productId, $variationId, [
                    'state' => 'published',
                    'remote_message_id' => $remoteId,
                    'remote_kind' => $remoteKind,
                    'remote_media_identity' => $identity,
                    'last_fingerprint' => '',
                    'last_error' => null,
                    'paused' => 0,
                    'restore_on_stock' => 0,
                ]);
                Events::log('state_reconciled', 'info', __('وضعیت به‌صورت دستی «منتشرشده» تأیید شد.', 'woo-telegram-bale-publisher'), ['destination_id' => $destinationId, 'product_id' => $productId, 'job_id' => 0]);
                Admin::flash('success', __('وضعیت با شناسه پیام واردشده به‌صورت «منتشرشده» ثبت شد.', 'woo-telegram-bale-publisher'));
                break;
            case 'reconcile_removed':
                States::upsert($destinationId, $productId, $variationId, [
                    'state' => 'unpublished',
                    'remote_message_id' => '',
                    'remote_kind' => '',
                    'remote_media_identity' => '',
                    'last_fingerprint' => '',
                    'last_error' => null,
                    'paused' => 0,
                    'restore_on_stock' => 0,
                ]);
                Events::log('state_reconciled', 'warning', __('وضعیت به‌صورت دستی «حذف‌شده/منتشرنشده» تأیید شد.', 'woo-telegram-bale-publisher'), ['destination_id' => $destinationId, 'product_id' => $productId, 'job_id' => 0]);
                Admin::flash('success', __('وضعیت محلی «منتشرنشده» ثبت شد؛ برای انتشار مجدد از دکمه همگام‌سازی استفاده کنید.', 'woo-telegram-bale-publisher'));
                break;
            case 'clear_error':
                States::clearErrorField($destinationId, $productId, $variationId);
                Admin::flash('success', __('متن خطای نمایشی پاک شد (وضعیت تغییری نکرد).', 'woo-telegram-bale-publisher'));
                break;
            default:
                Admin::flash('error', __('عملیات درخواستی معتبر نیست.', 'woo-telegram-bale-publisher'));
        }
        Admin::redirect('wctbp-products', $back);
    }

    public static function handlePersonalize(): void
    {
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_personalize');
        $productId = max(0, (int) ($_POST['product_id'] ?? 0));
        $variationId = max(0, (int) ($_POST['variation_id'] ?? 0));
        $product = Publisher::loadProduct($productId, $variationId);
        if (!$product) {
            Admin::flash('error', __('محصول یا تنوع انتخاب‌شده معتبر نیست.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', ['product_id' => $productId]);
        }
        $targetId = $variationId > 0 ? $variationId : $productId;
        $back = ['product_id' => $productId];
        if ($variationId > 0) {
            $back['var_id'] = $variationId;
        }
        $templateId = max(0, (int) ($_POST['template_id'] ?? 0));
        if ($templateId > 0) {
            $template = Templates::get($templateId);
            if (!$template || (int) $template->is_active !== 1) {
                Admin::flash('error', __('قالب انتخابی معتبر یا فعال نیست.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-products', $back);
            }
        }
        $videoId = max(0, (int) ($_POST['video_id'] ?? 0));
        if ($videoId > 0) {
            $checked = Media::videoAttachment($videoId);
            if (empty($checked['ok'])) {
                Admin::flash('error', (string) ($checked['error'] ?? __('پیوست ویدیو معتبر نیست.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-products', $back);
            }
        }
        $videoUrl = trim(esc_url_raw((string) wp_unslash((string) ($_POST['video_url'] ?? '')), ['http', 'https']));
        if ($videoUrl !== '') {
            $checked = Media::validateVideoUrl($videoUrl);
            if (empty($checked['ok'])) {
                Admin::flash('error', (string) ($checked['error'] ?? __('نشانی ویدیو معتبر نیست.', 'woo-telegram-bale-publisher')));
                Admin::redirect('wctbp-products', $back);
            }
            $videoUrl = (string) $checked['url'];
        }
        $captions = [];
        foreach (Plugin::providers() as $provider) {
            $caption = Templates::sanitizeBody((string) wp_unslash((string) ($_POST['caption_' . $provider] ?? '')));
            if (Str::length($caption) > Templates::CAPTION_LIMIT) {
                /* translators: 1: provider label, 2: maximum caption length. */
                Admin::flash('error', sprintf(__('کپشن %1$s نباید بیش از %2$d کاراکتر باشد.', 'woo-telegram-bale-publisher'), Plugin::providerLabel($provider), Templates::CAPTION_LIMIT));
                Admin::redirect('wctbp-products', $back);
            }
            $captions[$provider] = $caption;
        }
        if ($templateId > 0) {
            update_post_meta($targetId, '_wctbp_template_id', $templateId);
        } else {
            delete_post_meta($targetId, '_wctbp_template_id');
        }
        foreach ($captions as $provider => $caption) {
            if ($caption !== '') {
                update_post_meta($targetId, Media::META_CAPTION . '_' . $provider, $caption);
            } else {
                delete_post_meta($targetId, Media::META_CAPTION . '_' . $provider);
            }
        }
        if ($videoId > 0) {
            update_post_meta($targetId, Media::META_VIDEO_ID, $videoId);
        } else {
            delete_post_meta($targetId, Media::META_VIDEO_ID);
        }
        if ($videoUrl !== '') {
            update_post_meta($targetId, Media::META_VIDEO_URL, $videoUrl);
        } else {
            delete_post_meta($targetId, Media::META_VIDEO_URL);
        }
        Events::log('product_personalized', 'info', 'شخصی‌سازی قالب/کپشن/ویدیو ذخیره شد.', ['product_id' => $productId]);
        Admin::flash('success', __('شخصی‌سازی محصول ذخیره شد. برای اعمال، پیش‌نمایش بگیرید و همگام‌سازی/انتشار را اجرا کنید.', 'woo-telegram-bale-publisher'));
        Admin::redirect('wctbp-products', $back);
    }

    public static function handleBulkAction(): void
    {
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_bulk_action');
        $operation = sanitize_key((string) ($_POST['operation'] ?? 'sync'));
        if (!in_array($operation, ['sync', 'resync', 'unpublish'], true)) {
            Admin::flash('error', __('عملیات گروهی معتبر نیست.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products');
        }
        $productId = max(0, (int) ($_POST['product_id'] ?? 0));
        $templateId = max(0, (int) ($_POST['template_id'] ?? 0));
        $back = $productId > 0 ? ['product_id' => $productId] : [];
        $panelVariationId = max(0, (int) ($_POST['var_id'] ?? 0));
        if ($productId > 0 && $panelVariationId > 0) {
            $back['var_id'] = $panelVariationId;
        }
        $reviewKey = 'wctbp_bulk_review_' . get_current_user_id();

        // Step 2: the admin explicitly confirmed a previously computed
        // summary. Only the server-stored review payload is executed so the
        // selection cannot be altered between review and confirmation.
        if (!empty($_POST['wctbp_bulk_confirmed'])) {
            $token = sanitize_text_field(wp_unslash((string) ($_POST['wctbp_bulk_token'] ?? '')));
            $review = get_transient($reviewKey);
            if (!is_array($review) || $token === '' || !hash_equals((string) ($review['token'] ?? ''), $token)) {
                Admin::flash('error', __('جلسه تأیید عملیات گروهی منقضی یا نامعتبر است؛ لطفاً دوباره انتخاب کنید.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-products', $back);
            }
            delete_transient($reviewKey);
            $storedBack = is_array($review['back'] ?? null) ? $review['back'] : $back;
            self::executeBulk(
                (array) ($review['pairs'] ?? []),
                array_map('intval', (array) ($review['destination_ids'] ?? [])),
                (string) ($review['operation'] ?? $operation),
                (int) ($review['template_id'] ?? 0),
                $storedBack
            );
            return;
        }

        $pairs = [];
        $invalid = 0;
        $addPair = static function (int $pid, int $vid) use (&$pairs, &$invalid): void {
            $product = function_exists('wc_get_product') ? wc_get_product($pid) : null;
            if (!$product instanceof \WC_Product || $product->is_type('variation')) {
                $invalid++;
                return;
            }
            if ($vid > 0) {
                $variation = wc_get_product($vid);
                if (!$variation instanceof \WC_Product || !$variation->is_type('variation') || (int) $variation->get_parent_id() !== $pid) {
                    $invalid++;
                    return;
                }
            } elseif ($product->is_type('variable')) {
                // A variable parent is never publishable without an explicit variation.
                $invalid++;
                return;
            }
            $key = $pid . ':' . $vid;
            $pairs[$key] = ['product_id' => $pid, 'variation_id' => $vid];
        };
        $rawPairs = isset($_POST['bulk_pairs']) && is_array($_POST['bulk_pairs']) ? (array) wp_unslash($_POST['bulk_pairs']) : [];
        if ($rawPairs) {
            foreach (array_slice($rawPairs, 0, 500) as $pair) {
                if (!is_string($pair) || !preg_match('/^(\d+):(\d+)$/', $pair, $m)) {
                    $invalid++;
                    continue;
                }
                $addPair((int) $m[1], (int) $m[2]);
            }
        } elseif ($productId > 0) {
            $parent = function_exists('wc_get_product') ? wc_get_product($productId) : null;
            if (!$parent instanceof \WC_Product || $parent->is_type('variation')) {
                Admin::flash('error', __('محصول انتخاب‌شده معتبر نیست.', 'woo-telegram-bale-publisher'));
                Admin::redirect('wctbp-products');
            }
            $variationIds = array_values(array_filter(array_map('intval', (array) ($_POST['variation_ids'] ?? []))));
            if ($parent->is_type('variable')) {
                if (!$variationIds) {
                    Admin::flash('error', __('برای محصول متغیر، حداقل یک تنوع انتخاب کنید.', 'woo-telegram-bale-publisher'));
                    Admin::redirect('wctbp-products', ['product_id' => $productId]);
                }
                foreach (array_slice($variationIds, 0, 200) as $vid) {
                    if ($vid > 0) {
                        $addPair($productId, $vid);
                    }
                }
            } else {
                $addPair($productId, 0);
            }
        }
        $pairs = array_values($pairs);

        if (in_array($operation, ['resync', 'unpublish'], true) && empty($_POST['confirm_destructive'])) {
            Admin::flash('error', __('برای «انتشار مجدد» یا «توقف/حذف» ابتدا کادر تأیید عملیات حساس را علامت بزنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $back);
        }

        $destinationIds = [];
        $inactiveLabels = [];
        $rawDest = isset($_POST['destination_ids']) && is_array($_POST['destination_ids']) ? (array) $_POST['destination_ids'] : [];
        foreach ($rawDest as $did) {
            $destination = Destinations::get((int) $did);
            if (!$destination) {
                continue;
            }
            if ((int) $destination->is_active === 1) {
                $destinationIds[] = (int) $destination->id;
            } elseif ($operation === 'unpublish') {
                // Cleaning up an existing message is allowed even when the channel is inactive.
                $destinationIds[] = (int) $destination->id;
            } else {
                $inactiveLabels[] = (string) $destination->label;
            }
        }
        $destinationIds = array_values(array_unique($destinationIds));
        if (!$pairs || !$destinationIds) {
            if ($inactiveLabels) {
                Admin::flash('error', __('کانال انتخاب‌شده غیرفعال است؛ برای انتشار ابتدا آن را در صفحه کانال‌ها فعال کنید.', 'woo-telegram-bale-publisher'));
            } else {
                Admin::flash('error', __('حداقل یک محصول/تنوع و یک کانال فعال انتخاب کنید.', 'woo-telegram-bale-publisher'));
            }
            Admin::redirect('wctbp-products', $back);
        }
        $total = count($pairs) * count($destinationIds);
        if ($total > 5000) {
            Admin::flash('error', __('حجم عملیات بیش از سقف ۵۰۰۰ کار است؛ انتخاب را کوچک‌تر کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $back);
        }

        // Step 1: compute a read-only per-destination summary and require an
        // explicit confirmation before any job is queued or message changes.
        $summary = self::summarizeBulk($pairs, $destinationIds, $operation);
        $summary['invalid'] = $invalid;
        $summary['inactive_labels'] = $inactiveLabels;
        $token = wp_generate_password(24, false, false);
        set_transient($reviewKey, [
            'token' => $token,
            'pairs' => $pairs,
            'destination_ids' => $destinationIds,
            'operation' => $operation,
            'template_id' => $templateId,
            'summary' => $summary,
            'back' => $back,
            'created_at' => time(),
        ], 10 * MINUTE_IN_SECONDS);
        Events::log('bulk_confirmation_required', 'info', 'خلاصه عملیات گروهی ساخته شد و پیش از اجرا نیازمند تأیید مدیر است.', [
            'operation' => $operation,
            'pairs' => count($pairs),
            'destinations' => count($destinationIds),
        ]);
        Admin::redirect('wctbp-products', array_merge($back, ['bulk_review' => '1']));
    }

    /**
     * @param array<int, array{product_id:int, variation_id:int}> $pairs
     * @param int[] $destinationIds
     * @return array<string, mixed>
     */
    private static function summarizeBulk(array $pairs, array $destinationIds, string $operation): array
    {
        $summary = [
            'total' => count($pairs) * count($destinationIds),
            'pairs' => count($pairs),
            'destination_count' => count($destinationIds),
            'eligible' => 0,
            'eligible_unpublished' => 0,
            'already_published' => 0,
            'blocked' => 0,
            'no_state' => 0,
            'per_destination' => [],
        ];
        foreach ($destinationIds as $did) {
            $destination = Destinations::get($did);
            if (!$destination) {
                continue;
            }
            $summary['per_destination'][$did] = [
                'label' => (string) $destination->label,
                'provider' => (string) $destination->provider,
                'eligible' => 0,
                'eligible_unpublished' => 0,
                'already_published' => 0,
                'blocked' => 0,
                'no_state' => 0,
            ];
        }
        foreach ($pairs as $pair) {
            $pid = (int) $pair['product_id'];
            $vid = (int) $pair['variation_id'];
            $product = function_exists('wc_get_product') ? wc_get_product($pid) : null;
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $statusProduct = $product;
            if ($vid > 0) {
                $variation = wc_get_product($vid);
                if (!$variation instanceof \WC_Product || !$variation->is_type('variation')) {
                    continue;
                }
                $parent = wc_get_product((int) $variation->get_parent_id());
                if ($parent instanceof \WC_Product) {
                    $statusProduct = $parent;
                }
            }
            $isPublishedProduct = (string) $statusProduct->get_status() === 'publish';
            foreach ($destinationIds as $did) {
                $state = States::get($did, $pid, $vid);
                $stateName = $state ? (string) $state->state : '';
                $hasRemote = $state && (string) $state->remote_message_id !== '';
                $isPublished = $hasRemote && $stateName === 'published';
                $blockedState = in_array($stateName, ['needs_action', 'unknown', 'needs_review'], true);

                if ($operation === 'unpublish') {
                    if ($hasRemote) {
                        $summary['eligible']++;
                        $summary['per_destination'][$did]['eligible']++;
                        if ($isPublished) {
                            $summary['already_published']++;
                            $summary['per_destination'][$did]['already_published']++;
                        }
                    } else {
                        $summary['no_state']++;
                        $summary['per_destination'][$did]['no_state']++;
                    }
                    continue;
                }
                if ($operation === 'resync') {
                    if ($hasRemote) {
                        $summary['eligible']++;
                        $summary['per_destination'][$did]['eligible']++;
                        if ($isPublished) {
                            $summary['already_published']++;
                            $summary['per_destination'][$did]['already_published']++;
                        }
                    } else {
                        $summary['no_state']++;
                        $summary['per_destination'][$did]['no_state']++;
                    }
                    continue;
                }
                // sync: never count needs_action/unknown/needs_review or
                // non-publish products as eligible automatic work.
                if (!$isPublishedProduct || $blockedState) {
                    $summary['blocked']++;
                    $summary['per_destination'][$did]['blocked']++;
                    continue;
                }
                $summary['eligible']++;
                $summary['per_destination'][$did]['eligible']++;
                if ($isPublished) {
                    $summary['already_published']++;
                    $summary['per_destination'][$did]['already_published']++;
                } elseif ($hasRemote) {
                    $summary['eligible_unpublished']++;
                    $summary['per_destination'][$did]['eligible_unpublished']++;
                } else {
                    $summary['eligible_unpublished']++;
                    $summary['per_destination'][$did]['eligible_unpublished']++;
                }
            }
        }
        return $summary;
    }

    /**
     * @param array<int, array{product_id:int, variation_id:int}> $pairs
     * @param int[] $destinationIds
     * @param array<string, mixed> $back
     */
    private static function executeBulk(array $pairs, array $destinationIds, string $operation, int $templateId, array $back): void
    {
        if (!$pairs || !$destinationIds || !in_array($operation, ['sync', 'resync', 'unpublish'], true)) {
            Admin::flash('error', __('عملیات گروهی معتبر نیست.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $back);
        }
        $total = count($pairs) * count($destinationIds);
        if ($total > 5000) {
            Admin::flash('error', __('حجم عملیات بیش از سقف ۵۰۰۰ کار است؛ انتخاب را کوچک‌تر کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $back);
        }
        if ($total > 20) {
            $task = Queue::createTask('bulk', [
                'pairs' => $pairs,
                'destination_ids' => $destinationIds,
                'operation' => $operation,
                'template_id' => $templateId,
            ]);
            if (empty($task['ok'])) {
                Admin::flash('error', __('ساخت وظیفه گروهی ناموفق بود.', 'woo-telegram-bale-publisher'));
            } else {
                Events::log('bulk_completed', 'info', 'عملیات گروهی به وظیفه دسته‌ای پس‌زمینه تبدیل شد.', [
                    'task_id' => (int) $task['id'],
                    'total' => (int) $task['total'],
                    'operation' => $operation,
                ]);
                /* translators: 1: task ID, 2: number of queued items. */
                Admin::flash('success', sprintf(__('وظیفه گروهی #%1$d با %2$d کار در صف دسته‌ای ساخته شد و در پس‌زمینه ادامه می‌یابد.', 'woo-telegram-bale-publisher'), (int) $task['id'], (int) $task['total']));
            }
            Admin::redirect('wctbp-products', $back);
        }
        $queued = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];
        $results = [];
        foreach ($pairs as $pair) {
            $pid = (int) $pair['product_id'];
            $vid = (int) $pair['variation_id'];
            foreach ($destinationIds as $did) {
                $destination = Destinations::get($did);
                $destLabel = $destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : __('کانال حذف‌شده', 'woo-telegram-bale-publisher');
                $result = match ($operation) {
                    'resync' => Publisher::resync($pid, $vid, $did, $templateId),
                    'unpublish' => Publisher::unpublish($pid, $vid, $did, false, true, 'manual_bulk'),
                    default => Publisher::sync($pid, $vid, $did, 'manual_bulk', $templateId, true),
                };
                $message = '';
                $status = 'skipped';
                if (empty($result['ok'])) {
                    $failed++;
                    $status = 'failed';
                    $message = Crypto::redact((string) ($result['error'] ?? __('خطای نامشخص', 'woo-telegram-bale-publisher')));
                    if (count($errors) < 4) {
                        $errors[] = $message;
                    }
                } elseif (!empty($result['queued'])) {
                    $queued++;
                    $status = 'queued';
                    $message = isset($result['job_id']) ? sprintf(
                        /* translators: %d: job ID. */
                        __('کار #%d در صف قرار گرفت', 'woo-telegram-bale-publisher'),
                        (int) $result['job_id']
                    ) : __('در صف قرار گرفت', 'woo-telegram-bale-publisher');
                } else {
                    $skipped++;
                    $status = 'skipped';
                    $reason = (string) ($result['reason'] ?? '');
                    $message = $reason !== '' ? Admin::resultCodeLabel($reason) : __('بدون تغییر', 'woo-telegram-bale-publisher');
                }
                $results[] = [
                    'product_id' => $pid,
                    'variation_id' => $vid,
                    'product_label' => Admin::productLabel($pid, $vid),
                    'destination_id' => $did,
                    'destination_label' => $destLabel,
                    'status' => $status,
                    'message' => $message,
                ];
            }
        }
        set_transient('wctbp_bulk_results_' . get_current_user_id(), [
            'operation' => $operation,
            'created_at' => time(),
            'counts' => ['queued' => $queued, 'skipped' => $skipped, 'failed' => $failed],
            'results' => $results,
        ], 5 * MINUTE_IN_SECONDS);
        $message = sprintf(
            /* translators: 1: queued items, 2: unchanged items, 3: failed items. */
            __('نتیجه عملیات: %1$d در صف، %2$d بدون تغییر، %3$d ناموفق.', 'woo-telegram-bale-publisher'),
            $queued,
            $skipped,
            $failed
        );
        if ($errors) {
            $message .= ' ' . __('نمونه خطاها: ', 'woo-telegram-bale-publisher') . implode(' | ', $errors);
        }
        Events::log('bulk_completed', 'info', $message, [
            'operation' => $operation,
            'queued' => $queued,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);
        Admin::flash($failed > 0 ? ($queued > 0 ? 'warning' : 'error') : 'success', $message);
        Admin::redirect('wctbp-products', array_merge($back, ['bulk_results' => '1']));
    }

    private static function renderBulkReview(): void
    {
        $review = get_transient('wctbp_bulk_review_' . get_current_user_id());
        if (!is_array($review) || empty($review['token'])) {
            return;
        }
        $summary = is_array($review['summary'] ?? null) ? $review['summary'] : [];
        $operation = (string) ($review['operation'] ?? 'sync');
        $operationLabels = [
            'sync' => __('انتشار / همگام‌سازی', 'woo-telegram-bale-publisher'),
            'resync' => __('انتشار مجدد (ارسال تازه پیش از حذف قبلی)', 'woo-telegram-bale-publisher'),
            'unpublish' => __('توقف/حذف پیام‌ها', 'woo-telegram-bale-publisher'),
        ];
        $destructive = in_array($operation, ['resync', 'unpublish'], true);
        echo '<section class="wctbp-panel wctbp-bulk-review" id="wctbp-bulk-review" data-wctbp-bulk-review>';
        echo '<h2>' . esc_html__('تأیید عملیات گروهی', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<p>' . esc_html__('هیچ کاری هنوز در صف قرار نگرفته است. خلاصه زیر را بررسی و سپس تأیید کنید.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<div class="wctbp-summary-grid">';
        echo '<div><span>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html($operationLabels[$operation] ?? $operation) . '</strong></div>';
        echo '<div><span>' . esc_html__('تعداد محصول/تنوع', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['pairs'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('تعداد کانال', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['destination_count'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('تعداد کل کارها', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['total'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('آماده انتشار/به‌روزرسانی', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['eligible_unpublished'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('منتشرشده قبلی', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['already_published'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('مسدود (نیازمند اقدام/نامشخص)', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['blocked'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('بدون پیام/بدون وضعیت', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['no_state'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('موارد نامعتبر', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($summary['invalid'] ?? 0)) . '</strong></div>';
        echo '</div>';
        echo '<h3>' . esc_html__('تفکیک هر کانال', 'woo-telegram-bale-publisher') . '</h3>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('آماده انتشار/به‌روزرسانی', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('منتشرشده قبلی', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('مسدود', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('بدون پیام/وضعیت', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ((array) ($summary['per_destination'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            echo '<tr><td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($row['label'] ?? '') . ' — ' . Plugin::providerLabel((string) ($row['provider'] ?? ''))) . '</td>';
            echo '<td data-label="' . esc_attr__('آماده انتشار/به‌روزرسانی', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) ($row['eligible_unpublished'] ?? 0)) . '</td>';
            echo '<td data-label="' . esc_attr__('منتشرشده قبلی', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) ($row['already_published'] ?? 0)) . '</td>';
            echo '<td data-label="' . esc_attr__('مسدود', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) ($row['blocked'] ?? 0)) . '</td>';
            echo '<td data-label="' . esc_attr__('بدون پیام/وضعیت', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) ($row['no_state'] ?? 0)) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        $inactive = (array) ($summary['inactive_labels'] ?? []);
        if ($inactive) {
            echo '<p class="description">' . esc_html(sprintf(
                /* translators: %s: comma-separated inactive destination labels. */
                __('کانال‌های غیرفعال نادیده گرفته شدند: %s', 'woo-telegram-bale-publisher'),
                implode('، ', array_map('strval', $inactive))
            )) . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_bulk_action">';
        echo '<input type="hidden" name="operation" value="' . esc_attr($operation) . '">';
        echo '<input type="hidden" name="wctbp_bulk_confirmed" value="1">';
        echo '<input type="hidden" name="wctbp_bulk_token" value="' . esc_attr((string) $review['token']) . '">';
        if (!empty($review['back']['product_id'])) {
            echo '<input type="hidden" name="product_id" value="' . esc_attr((string) (int) $review['back']['product_id']) . '">';
        }
        if (!empty($review['back']['var_id'])) {
            echo '<input type="hidden" name="var_id" value="' . esc_attr((string) (int) $review['back']['var_id']) . '">';
        }
        if ($destructive) {
            echo '<input type="hidden" name="confirm_destructive" value="1">';
        }
        Admin::nonceField('wctbp_bulk_action');
        if ($destructive) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('این عملیات پیام‌های کانال را تغییر می‌دهد یا حذف می‌کند. تأیید شما قطعی است.', 'woo-telegram-bale-publisher') . '</p></div>';
        }
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('تأیید و اجرای عملیات گروهی', 'woo-telegram-bale-publisher') . '</button> ';
        echo '<a class="button" href="' . esc_url(Admin::pageUrl('wctbp-products', is_array($review['back'] ?? null) ? array_map('intval', $review['back']) : [])) . '">' . esc_html__('انصراف', 'woo-telegram-bale-publisher') . '</a></p>';
        echo '</form></section>';
    }

    private static function renderBulkResults(): void
    {
        $key = 'wctbp_bulk_results_' . get_current_user_id();
        $payload = get_transient($key);
        if (!is_array($payload) || empty($payload['results'])) {
            return;
        }
        delete_transient($key);
        $counts = is_array($payload['counts'] ?? null) ? $payload['counts'] : [];
        echo '<section class="wctbp-panel wctbp-bulk-results" id="wctbp-bulk-results" data-wctbp-bulk-results>';
        echo '<h2>' . esc_html__('نتیجه عملیات گروهی (به تفکیک محصول و کانال)', 'woo-telegram-bale-publisher') . '</h2>';
        if (!empty($payload['created_at'])) {
            echo '<p class="wctbp-meta">' . esc_html__('زمان اجرا (به وقت تهران): ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml(gmdate('Y-m-d H:i:s', (int) $payload['created_at']))) . '</p>';
        }
        echo '<p>' . esc_html(sprintf(
            /* translators: 1: queued, 2: skipped, 3: failed. */
            __('در صف: %1$d · بدون تغییر: %2$d · ناموفق: %3$d', 'woo-telegram-bale-publisher'),
            (int) ($counts['queued'] ?? 0),
            (int) ($counts['skipped'] ?? 0),
            (int) ($counts['failed'] ?? 0)
        )) . '</p>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('نتیجه', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ((array) $payload['results'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $status = (string) ($row['status'] ?? 'skipped');
            $tone = $status === 'queued' ? 'info' : ($status === 'failed' ? 'error' : 'muted');
            $statusLabel = $status === 'queued' ? __('در صف', 'woo-telegram-bale-publisher') : ($status === 'failed' ? __('ناموفق', 'woo-telegram-bale-publisher') : __('بدون تغییر', 'woo-telegram-bale-publisher'));
            echo '<tr><td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url(self::productEditUrl((int) ($row['product_id'] ?? 0), (int) ($row['variation_id'] ?? 0))) . '">' . esc_html((string) ($row['product_label'] ?? '')) . '</a></td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($row['destination_label'] ?? '')) . '</td>';
            echo '<td data-label="' . esc_attr__('نتیجه', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::badge($statusLabel, $tone)) . '</td>';
            echo '<td data-label="' . esc_attr__('پیام', 'woo-telegram-bale-publisher') . '"><small>' . esc_html((string) ($row['message'] ?? '')) . '</small></td></tr>';
        }
        echo '</tbody></table></div></section>';
    }

    /**
     * Renders dashboard drill-down lists for provider/state/error/needs_sync
     * and the unique managed product/variation counter.
     *
     * @param array<string, mixed> $args
     */
    private static function renderDrilldown(array $args): void
    {
        echo '<section class="wctbp-panel wctbp-drilldown" id="wctbp-drilldown" data-wctbp-drilldown>';
        if (!empty($args['managed'])) {
            $pairs = States::managedPairs(200);
            echo '<div class="wctbp-panel-head"><h2>' . esc_html__('فهرست محصولات/تنوع‌های یکتای مدیریت‌شده', 'woo-telegram-bale-publisher') . '</h2><a class="button button-small" href="' . esc_url(Admin::pageUrl('wctbp-products')) . '">' . esc_html__('نمایش همه محصولات', 'woo-telegram-bale-publisher') . '</a></div>';
            echo '<p class="description">' . esc_html__('تعداد جفت‌های یکتای محصول/تنوع دارای حداقل یک ردیف وضعیت در کانال‌های موجود (شامل کانال‌های غیرفعال).', 'woo-telegram-bale-publisher') . '</p>';
            echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('تعداد کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت‌ها', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('آخرین به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
            if (!$pairs) {
                echo '<tr><td colspan="4" class="wctbp-muted">' . esc_html__('موردی ثبت نشده است.', 'woo-telegram-bale-publisher') . '</td></tr>';
            }
            foreach ($pairs as $pair) {
                echo '<tr><td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url(self::productEditUrl((int) $pair['product_id'], (int) $pair['variation_id'])) . '">' . esc_html(Admin::productLabel((int) $pair['product_id'], (int) $pair['variation_id'])) . '</a></td>';
                echo '<td data-label="' . esc_attr__('تعداد کانال', 'woo-telegram-bale-publisher') . '">' . esc_html((string) (int) $pair['destinations']) . '</td><td data-label="' . esc_attr__('وضعیت‌ها', 'woo-telegram-bale-publisher') . '">';
                foreach (array_filter(explode(',', (string) $pair['states'])) as $st) {
                    echo wp_kses_post(Admin::stateLabel(trim($st))) . ' ';
                }
                echo '</td><td data-label="' . esc_attr__('آخرین به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::dateTimeHtml((string) $pair['updated_at'])) . '</td></tr>';
            }
            echo '</tbody></table></div></section>';
            return;
        }
        $rows = States::queryForAdmin($args, 200);
        $labels = [];
        if (!empty($args['provider'])) {
            $labels[] = __('پیام‌رسان: ', 'woo-telegram-bale-publisher') . Plugin::providerLabel((string) $args['provider']);
        }
        if (!empty($args['state'])) {
            $labels[] = __('وضعیت: ', 'woo-telegram-bale-publisher') . Admin::stateStatusLabel((string) $args['state']);
        }
        if (!empty($args['error'])) {
            $labels[] = __('دارای خطا', 'woo-telegram-bale-publisher');
        }
        if (!empty($args['needs_sync'])) {
            $labels[] = __('نیازمند همگام‌سازی', 'woo-telegram-bale-publisher');
        }
        echo '<div class="wctbp-panel-head"><h2>' . esc_html__('فهرست فیلترشده داشبورد', 'woo-telegram-bale-publisher') . '</h2><a class="button button-small" href="' . esc_url(Admin::pageUrl('wctbp-products')) . '">' . esc_html__('نمایش همه محصولات', 'woo-telegram-bale-publisher') . '</a></div>';
        if ($labels) {
            echo '<p class="wctbp-drilldown-filters">' . esc_html(implode(' · ', $labels)) . '</p>';
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('شناسه پیام', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('خطای آخر', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        if (!$rows) {
            echo '<tr><td colspan="6" class="wctbp-muted">' . esc_html__('موردی با این فیلتر پیدا نشد.', 'woo-telegram-bale-publisher') . '</td></tr>';
        }
        foreach ($rows as $row) {
            $pid = (int) $row->product_id;
            $vid = (int) $row->variation_id;
            echo '<tr><td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url(self::productEditUrl($pid, $vid)) . '">' . esc_html(Admin::productLabel($pid, $vid)) . '</a></td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($row->destination_label ?? '') . ' — ' . Plugin::providerLabel((string) ($row->provider ?? ''))) . '</td>';
            echo '<td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::stateLabel((string) $row->state)) . '</td>';
            echo '<td data-label="' . esc_attr__('شناسه پیام', 'woo-telegram-bale-publisher') . '" dir="ltr">' . esc_html((string) $row->remote_message_id !== '' ? (string) $row->remote_message_id : '—') . '</td>';
            echo '<td data-label="' . esc_attr__('خطای آخر', 'woo-telegram-bale-publisher') . '"><small>' . esc_html((string) ($row->last_error ?? '')) . '</small></td>';
            echo '<td data-label="' . esc_attr__('به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::dateTimeHtml((string) $row->updated_at)) . '</td></tr>';
        }
        echo '</tbody></table></div></section>';
    }

    public static function ajaxProductSearch(): void
    {
        check_ajax_referer('wctbp_product_search', 'nonce');
        if (!current_user_can(Admin::CAP_PUBLISH)) {
            wp_send_json_error(['message' => __('دسترسی مجاز نیست.', 'woo-telegram-bale-publisher')], 403);
        }
        $term = trim(sanitize_text_field(wp_unslash((string) ($_REQUEST['term'] ?? ''))));
        if ($term === '' || Str::length($term) > 100) {
            wp_send_json_success(['items' => []]);
        }
        $items = [];
        foreach (self::searchProducts($term, 10) as $match) {
            $product = $match['product'];
            $variation = $match['variation'];
            $price = $variation ? $variation->get_price() : $product->get_price();
            $item = [
                'id' => (int) $match['product_id'],
                'variation_id' => (int) $match['variation_id'],
                'title' => (string) $match['title'],
                'variation_title' => (string) $match['variation_title'],
                'sku' => (string) $match['sku'],
                'type' => (string) $match['type'],
                'type_label' => self::productTypeLabel((string) $match['type']),
                'status' => (string) $product->get_status(),
                'status_label' => self::productStatusLabel((string) $product->get_status()),
                'price' => is_numeric($price) ? wp_strip_all_tags(wc_price((float) $price)) : '',
                'stock' => $variation ? (bool) $variation->is_in_stock() : (bool) $product->is_in_stock(),
                'stock_label' => ($variation ? $variation->is_in_stock() : $product->is_in_stock())
                    ? __('موجود', 'woo-telegram-bale-publisher')
                    : __('ناموجود', 'woo-telegram-bale-publisher'),
                'url' => self::productEditUrl((int) $match['product_id'], (int) $match['variation_id']),
            ];
            $image = get_the_post_thumbnail_url((int) $match['product_id'], 'thumbnail');
            if (is_string($image) && $image !== '') {
                $item['image'] = $image;
            }
            $items[] = $item;
        }
        wp_send_json_success(['items' => $items]);
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PUBLISH);
        $selectedId = isset($_GET['product_id']) ? max(0, (int) $_GET['product_id']) : 0;
        $varId = isset($_GET['var_id']) ? max(0, (int) $_GET['var_id']) : 0;
        $preview = get_transient('wctbp_preview_' . get_current_user_id());
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('محصولات و انتشار', 'woo-telegram-bale-publisher'),
            __('محصول را جست‌وجو کنید (نام، SKU، شناسه عددی یا تنوع)، کانال را انتخاب کنید، پیش‌نمایش بگیرید و منتشر کنید. تغییرات بعدی محصول خودکار در صف قرار می‌گیرند.', 'woo-telegram-bale-publisher')
        );
        if (is_array($preview)) {
            self::renderPreviewBox($preview);
        }
        $drillArgs = [];
        foreach (['provider', 'state'] as $key) {
            if (isset($_GET[$key]) && is_scalar($_GET[$key])) {
                $drillArgs[$key] = sanitize_key((string) wp_unslash((string) $_GET[$key]));
            }
        }
        foreach (['error', 'needs_sync', 'managed'] as $key) {
            if (!empty($_GET[$key])) {
                $drillArgs[$key] = 1;
            }
        }
        if ($drillArgs) {
            self::renderDrilldown($drillArgs);
        }
        if (!empty($_GET['bulk_review'])) {
            self::renderBulkReview();
        }
        if (!empty($_GET['bulk_results'])) {
            self::renderBulkResults();
        }
        if ($selectedId > 0) {
            self::renderProductPanel($selectedId, $varId);
        }
        self::renderProductBrowser();
        self::renderRecentStates();
        echo '</div>';
    }

    private static function renderProductPanel(int $productId, int $requestedVarId): void
    {
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if (!$product instanceof \WC_Product || $product->is_type('variation')) {
            echo '<div class="notice notice-error wctbp-notice"><p>' . esc_html__('محصول انتخاب‌شده پیدا نشد.', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url(Admin::pageUrl('wctbp-products')) . '">' . esc_html__('بازگشت به فهرست محصولات', 'woo-telegram-bale-publisher') . '</a></p></div>';
            return;
        }
        $destinationId = isset($_GET['destination_id']) ? max(0, (int) $_GET['destination_id']) : 0;
        $destinations = Destinations::all(false);
        $templates = Templates::all(true);
        $targets = [];
        if ($product->is_type('variable')) {
            foreach ((array) $product->get_children() as $childId) {
                $child = wc_get_product((int) $childId);
                if ($child instanceof \WC_Product) {
                    $label = (string) $child->get_name();
                    $sku = trim((string) $child->get_sku());
                    $targets[(int) $childId] = $label . ' (#' . (int) $childId . ')' . ($sku !== '' ? ' · ' . $sku : '');
                }
            }
        } else {
            $targets[0] = (string) $product->get_name();
        }
        $selectedVarId = ($requestedVarId > 0 && isset($targets[$requestedVarId])) ? $requestedVarId : 0;
        $metaTargetId = ($selectedVarId > 0) ? $selectedVarId : $productId;
        $activeDestinations = array_values(array_filter($destinations, static fn ($d) => (int) $d->is_active === 1));
        $inactiveDestinations = array_values(array_filter($destinations, static fn ($d) => (int) $d->is_active !== 1));
        $editLink = get_edit_post_link($productId, 'raw');

        echo '<section class="wctbp-panel wctbp-product-panel" id="wctbp-product-panel">';
        echo '<div class="wctbp-product-head">';
        echo '<div class="wctbp-product-thumb">' . wp_kses_post((string) $product->get_image('thumbnail', ['alt' => ''])) . '</div>';
        echo '<div><h2>' . esc_html($product->get_name()) . ' <span class="wctbp-count">#' . esc_html((string) $productId) . '</span></h2>';
        echo '<p class="wctbp-meta">' . esc_html(sprintf(
            /* translators: 1: product type, 2: status, 3: price, 4: stock label, 5: sku */
            __('نوع: %1$s · وضعیت: %2$s · قیمت: %3$s · موجودی: %4$s · SKU: %5$s', 'woo-telegram-bale-publisher'),
            self::productTypeLabel((string) $product->get_type()),
            self::productStatusLabel((string) $product->get_status()),
            is_numeric($product->get_price()) ? wp_strip_all_tags(wc_price((float) $product->get_price())) : '—',
            $product->is_in_stock() ? __('موجود', 'woo-telegram-bale-publisher') : __('ناموجود', 'woo-telegram-bale-publisher'),
            (string) $product->get_sku() !== '' ? (string) $product->get_sku() : '—'
        ));
        if ($editLink) {
            echo ' · <a href="' . esc_url($editLink) . '">' . esc_html__('ویرایش در ووکامرس', 'woo-telegram-bale-publisher') . '</a>';
        }
        echo ' · <a href="' . esc_url((string) $product->get_permalink()) . '">' . esc_html__('مشاهده صفحه محصول', 'woo-telegram-bale-publisher') . '</a>';
        echo ' · <a href="' . esc_url(Admin::pageUrl('wctbp-schedules', $selectedVarId > 0 ? ['product_id' => $productId, 'variation_id' => $selectedVarId] : ['product_id' => $productId])) . '">' . esc_html__('زمان‌بندی انتشار', 'woo-telegram-bale-publisher') . '</a>';
        echo ' · <a href="' . esc_url(Admin::pageUrl('wctbp-products')) . '">' . esc_html__('بستن مدیریت محصول', 'woo-telegram-bale-publisher') . '</a></p></div></div>';

        if ($product->is_type('variable') && !$targets) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('این محصول متغیر هیچ تنوعی ندارد؛ هیچ انتشار مستقلی برای آن ممکن نیست.', 'woo-telegram-bale-publisher') . '</p></div>';
        }
        if (!$destinations) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('برای پیش‌نمایش و انتشار، ابتدا یک کانال تلگرام یا بله بسازید.', 'woo-telegram-bale-publisher') . '</p><a class="button button-primary" href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('افزودن کانال', 'woo-telegram-bale-publisher') . '</a></div></section>';
            return;
        }

        echo '<div class="wctbp-grid-2">';
        // Step 1: preview.
        echo '<div class="wctbp-subpanel"><h3><span class="wctbp-step-num">۱</span> ' . esc_html__('پیش‌نمایش پیام', 'woo-telegram-bale-publisher') . '</h3>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_preview"><input type="hidden" name="context" value="product"><input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
        Admin::nonceField('wctbp_preview');
        echo '<p><label for="wctbp-preview-target">' . esc_html__('محصول/تنوع هدف:', 'woo-telegram-bale-publisher') . '</label> ';
        if ($product->is_type('variable')) {
            echo '<select id="wctbp-preview-target" name="variation_id" required>';
            foreach ($targets as $vid => $label) {
                echo '<option value="' . esc_attr((string) $vid) . '" ' . selected($selectedVarId, (int) $vid, false) . '>' . esc_html($label) . '</option>';
            }
            echo '</select>';
        } else {
            echo '<input type="hidden" name="variation_id" value="0"><strong>' . esc_html((string) $product->get_name()) . '</strong>';
        }
        echo '</p><p><label for="wctbp-preview-dest">' . esc_html__('کانال:', 'woo-telegram-bale-publisher') . '</label> <select id="wctbp-preview-dest" name="destination_id" required>';
        foreach ($destinations as $destination) {
            $isActive = (int) $destination->is_active === 1;
            $label = (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) . ($isActive ? '' : ' (' . __('غیرفعال — فقط پیش‌نمایش', 'woo-telegram-bale-publisher') . ')');
            if (!$isActive && Destinations::connectionStatus($destination) === 'needs_reconnect') {
                $label .= ' (' . __('نیازمند اتصال مجدد', 'woo-telegram-bale-publisher') . ')';
            }
            echo '<option value="' . esc_attr((string) $destination->id) . '" ' . selected($destinationId, (int) $destination->id, false) . '>' . esc_html($label) . '</option>';
        }
        echo '</select></p><p><label for="wctbp-preview-template">' . esc_html__('قالب (اختیاری):', 'woo-telegram-bale-publisher') . '</label> <select id="wctbp-preview-template" name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            echo '<option value="' . esc_attr((string) $template->id) . '">' . esc_html((string) $template->name) . '</option>';
        }
        echo '</select></p>';
        submit_button(__('نمایش پیش‌نمایش', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></div>';

        // Step 2: direct publish.
        echo '<div class="wctbp-subpanel"><h3><span class="wctbp-step-num">۲</span> ' . esc_html__('انتشار / همگام‌سازی / توقف', 'woo-telegram-bale-publisher') . '</h3>';
        if (!$activeDestinations) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('هیچ کانال فعالی وجود ندارد.', 'woo-telegram-bale-publisher') . '</p><a class="button" href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('فعال‌سازی کانال‌ها', 'woo-telegram-bale-publisher') . '</a></div>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
            echo '<input type="hidden" name="action" value="wctbp_bulk_action"><input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '"><input type="hidden" name="var_id" value="' . esc_attr((string) $selectedVarId) . '">';
            Admin::nonceField('wctbp_bulk_action');
            echo '<p><label>' . esc_html__('قالب (اختیاری):', 'woo-telegram-bale-publisher') . '</label> <select name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
            foreach ($templates as $template) {
                echo '<option value="' . esc_attr((string) $template->id) . '">' . esc_html((string) $template->name) . '</option>';
            }
            echo '</select></p>';
            echo '<fieldset class="wctbp-checkboxes"><legend>' . esc_html__('هدف‌ها', 'woo-telegram-bale-publisher') . '</legend>';
            if ($product->is_type('variable')) {
                foreach ($targets as $vid => $label) {
                    $isChecked = $selectedVarId === 0 || $selectedVarId === (int) $vid;
                    echo '<label><input type="checkbox" name="variation_ids[]" value="' . esc_attr((string) $vid) . '" ' . checked($isChecked, true, false) . '> ' . esc_html($label) . '</label>';
                }
            } else {
                echo '<input type="hidden" name="variation_ids[]" value="0"><span>' . esc_html((string) $product->get_name()) . '</span>';
            }
            echo '</fieldset><fieldset class="wctbp-checkboxes"><legend>' . esc_html__('کانال‌های فعال', 'woo-telegram-bale-publisher') . '</legend>';
            foreach ($activeDestinations as $destination) {
                echo '<label><input type="checkbox" name="destination_ids[]" value="' . esc_attr((string) $destination->id) . '"> ' . esc_html((string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider)) . '</label>';
            }
            echo '</fieldset>';
            echo '<p class="wctbp-button-row">';
            echo '<button class="button button-primary" name="operation" value="sync">' . esc_html__('انتشار / همگام‌سازی', 'woo-telegram-bale-publisher') . '</button> ';
            echo '<button class="button" name="operation" value="resync" data-confirm="' . esc_attr__('پیام قبلی حذف و پیام تازه ارسال می‌شود. مطمئن هستید؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('انتشار مجدد', 'woo-telegram-bale-publisher') . '</button> ';
            echo '<button class="button wctbp-danger" name="operation" value="unpublish" data-confirm="' . esc_attr__('انتشار متوقف و پیام‌های شناخته‌شده حذف می‌شوند. مطمئن هستید؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('توقف/حذف پیام‌ها', 'woo-telegram-bale-publisher') . '</button>';
            echo '</p><p><label class="wctbp-confirm-line"><input type="checkbox" name="confirm_destructive" value="1"> ' . esc_html__('برای انتشار مجدد یا توقف/حذف، تأیید می‌کنم پیام‌های کانال تغییر می‌کنند.', 'woo-telegram-bale-publisher') . '</label></p>';
            echo '<p class="description">' . esc_html__('عملیات بیش از ۲۰ کار به‌صورت خودکار به وظیفه گروهی دسته‌ای تبدیل می‌شود. سقف ۵۰۰۰ کار است.', 'woo-telegram-bale-publisher') . '</p></form>';
        }
        if ($inactiveDestinations) {
            echo '<p class="wctbp-muted">' . esc_html(sprintf(
                /* translators: %s: comma-separated inactive destination labels. */
                __('کانال‌های غیرفعال (انتشار مسدود): %s', 'woo-telegram-bale-publisher'),
                implode('، ', array_map(static fn ($d): string => (string) $d->label, $inactiveDestinations))
            )) . ' <a href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('مدیریت کانال‌ها', 'woo-telegram-bale-publisher') . '</a></p>';
        }
        echo '</div></div>';

        echo '<details class="wctbp-panel wctbp-more-actions wctbp-section" id="wctbp-more-actions" data-wctbp-section="product-more-actions" open>';
        echo '<summary>' . esc_html__('عملیات بیشتر', 'woo-telegram-bale-publisher') . ' <span class="wctbp-muted">' . esc_html__('(شخصی‌سازی، انتشار مجدد، توقف/حذف و وضعیت هر کانال)', 'woo-telegram-bale-publisher') . '</span></summary>';
        echo '<div class="notice notice-warning inline"><p>' . esc_html__('عملیات «انتشار مجدد» و «توقف/حذف» پیام‌های کانال را تغییر می‌دهند. پیش از اجرا هدف و کانال را دقیق بررسی کنید.', 'woo-telegram-bale-publisher') . '</p></div>';

        // Personalization.
        $meta = [
            'template_id' => (int) get_post_meta($metaTargetId, '_wctbp_template_id', true),
            'video_id' => (int) get_post_meta($metaTargetId, Media::META_VIDEO_ID, true),
            'video_url' => (string) get_post_meta($metaTargetId, Media::META_VIDEO_URL, true),
        ];
        echo '<div class="wctbp-subpanel"><h3>' . esc_html__('شخصی‌سازی قالب، کپشن و ویدیو', 'woo-telegram-bale-publisher') . '</h3>';
        if ($product->is_type('variable') && $targets) {
            echo '<p class="wctbp-target-tabs">' . esc_html__('هدف شخصی‌سازی:', 'woo-telegram-bale-publisher') . ' ';
            echo '<a class="button button-small ' . ($metaTargetId === $productId ? 'button-primary' : '') . '" href="' . esc_url(Admin::pageUrl('wctbp-products', ['product_id' => $productId])) . '">' . esc_html__('کل محصول', 'woo-telegram-bale-publisher') . '</a> ';
            foreach ($targets as $vid => $label) {
                echo '<a class="button button-small ' . ($metaTargetId === $vid ? 'button-primary' : '') . '" href="' . esc_url(self::productEditUrl($productId, (int) $vid)) . '">' . esc_html($label) . '</a> ';
            }
            echo '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_personalize"><input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '"><input type="hidden" name="variation_id" value="' . esc_attr((string) ($metaTargetId === $productId ? 0 : $metaTargetId)) . '">';
        Admin::nonceField('wctbp_personalize');
        echo '<p><label>' . esc_html__('قالب اختصاصی:', 'woo-telegram-bale-publisher') . '</label> <select name="template_id"><option value="0">' . esc_html__('استفاده از قالب پیش‌فرض/کانال', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            echo '<option value="' . esc_attr((string) $template->id) . '" ' . selected($meta['template_id'], (int) $template->id, false) . '>' . esc_html((string) $template->name) . '</option>';
        }
        echo '</select></p>';
        echo '<div class="wctbp-grid-2">';
        foreach (Plugin::providers() as $provider) {
            $caption = (string) get_post_meta($metaTargetId, Media::META_CAPTION . '_' . $provider, true);
            /* translators: %s: provider label. */
            echo '<p><label>' . esc_html(sprintf(__('کپشن اختصاصی %s (بدون قالب؛ حداکثر ۱۰۲۴ کاراکتر):', 'woo-telegram-bale-publisher'), Plugin::providerLabel($provider))) . '</label>';
            echo '<textarea name="caption_' . esc_attr($provider) . '" rows="4" maxlength="' . esc_attr((string) Templates::CAPTION_LIMIT) . '" class="large-text">' . esc_textarea($caption) . '</textarea></p>';
        }
        echo '</div>';
        echo '<p><label>' . esc_html__('شناسه پیوست ویدیو:', 'woo-telegram-bale-publisher') . '</label> <input type="number" min="0" name="video_id" class="small-text" value="' . esc_attr((string) $meta['video_id']) . '"> ';
        echo '<label>' . esc_html__('یا نشانی مستقیم ویدیو (mp4/m4v/mov/webm):', 'woo-telegram-bale-publisher') . '</label> <input type="url" dir="ltr" name="video_url" class="regular-text" value="' . esc_attr($meta['video_url']) . '"></p>';
        echo '<p class="description">' . esc_html__('اگر کپشن اختصاصی را خالی ذخیره کنید، قالب عادی استفاده می‌شود. ویدیو بر عکس اولویت دارد و فقط برای پیام‌رسان‌هایی که حالت ویدیو را پشتیبانی کنند ارسال می‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        submit_button(__('ذخیره شخصی‌سازی', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></div>';

        self::renderStateMatrix($productId, array_keys($targets), $destinations, (bool) $product->is_type('variable'));
        echo '</details>';
        echo '</section>';
    }

    /**
     * @param int[] $variationIds
     * @param object[] $destinations
     */
    private static function renderStateMatrix(int $productId, array $variationIds, array $destinations, bool $isVariable = false): void
    {
        $targets = $isVariable ? array_map('intval', $variationIds) : [0];
        echo '<div class="wctbp-subpanel"><h3>' . esc_html__('وضعیت این محصول در هر کانال', 'woo-telegram-bale-publisher') . '</h3>';
        if (!$targets) {
            echo '<div class="wctbp-empty"><p>' . esc_html__('تنوعی برای نمایش وضعیت وجود ندارد.', 'woo-telegram-bale-publisher') . '</p></div></div>';
            return;
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr>';
        echo '<th>' . esc_html__('هدف', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام راه دور', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('خطای آخر / زمان', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        $any = false;
        foreach ($targets as $vid) {
            foreach ($destinations as $destination) {
                $did = (int) $destination->id;
                $isActive = (int) $destination->is_active === 1;
                $state = States::get($did, $productId, $vid);
                if (!$state && $vid !== 0 && !$isActive) {
                    continue;
                }
                if (!$state && !$isActive) {
                    continue;
                }
                $any = true;
                $stateName = $state ? (string) $state->state : 'not_synced';
                $needsReview = $state && in_array($stateName, ['unknown', 'needs_review'], true);
                $connection = Destinations::connectionStatus($destination);
                [$destStatusLabel, $destTone] = Admin::destinationStatus($destination);
                echo '<tr>';
                echo '<td data-label="' . esc_attr__('هدف', 'woo-telegram-bale-publisher') . '">' . esc_html($vid > 0 ? Admin::productLabel($productId, $vid) : __('محصول ساده', 'woo-telegram-bale-publisher')) . '</td>';
                echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '"><strong>' . esc_html((string) $destination->label) . '</strong> <span class="wctbp-muted">' . esc_html(Plugin::providerLabel((string) $destination->provider)) . '</span><br>' . wp_kses_post(Admin::badge($destStatusLabel, $destTone)) . '</td>';
                echo '<td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::stateLabel($stateName));
                if ($state && (int) $state->paused === 1) {
                    echo ' ' . wp_kses_post(Admin::badge(__('توقف خودکار', 'woo-telegram-bale-publisher'), 'muted'));
                }
                echo '</td>';
                echo '<td data-label="' . esc_attr__('پیام راه دور', 'woo-telegram-bale-publisher') . '">' . ($state && (string) $state->remote_message_id !== '' ? '<code dir="ltr">' . esc_html((string) $state->remote_message_id) . '</code><br><small>' . esc_html(self::remoteKindLabel((string) $state->remote_kind)) . '</small>' : '—') . '</td>';
                echo '<td data-label="' . esc_attr__('خطای آخر / زمان', 'woo-telegram-bale-publisher') . '">' . ($state && !empty($state->last_error) ? '<small class="wctbp-error-text">' . esc_html((string) $state->last_error) . '</small><br>' : '') . ($state ? '<small>' . esc_html__('آخرین همگام‌سازی: ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $state->last_synced_at)) . '<br>' . esc_html__('آخرین تغییر: ', 'woo-telegram-bale-publisher') . wp_kses_post(Admin::dateTimeHtml((string) $state->updated_at)) . '</small>' : '') . '</td>';
                echo '<td class="wctbp-actions" data-label="' . esc_attr__('عملیات', 'woo-telegram-bale-publisher') . '">';
                if (!$isActive) {
                    echo '<span class="wctbp-muted">' . esc_html__('کانال غیرفعال؛ انتشار مسدود است.', 'woo-telegram-bale-publisher') . '</span> <a href="' . esc_url(Admin::pageUrl('wctbp-channels', ['edit' => $did])) . '">' . esc_html__('فعال‌سازی', 'woo-telegram-bale-publisher') . '</a> ';
                }
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_product_action">';
                echo '<input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
                echo '<input type="hidden" name="variation_id" value="' . esc_attr((string) $vid) . '">';
                echo '<input type="hidden" name="destination_id" value="' . esc_attr((string) $did) . '">';
                Admin::nonceField('wctbp_product_action');
                if ($state && ((!$needsReview) || (string) $state->remote_message_id !== '' || (string) $state->state === 'published')) {
                    echo '<label class="wctbp-confirm-inline"><input type="checkbox" name="_wctbp_confirmed" value="1" data-wctbp-confirm-field> ' . esc_html__('تأیید عملیات حساس', 'woo-telegram-bale-publisher') . '</label> ';
                }
                if ($isActive) {
                    if ((! $state || !$needsReview) && $stateName !== 'published' && $stateName !== 'pending') {
                        echo '<button class="button button-small button-primary" name="do" value="sync">' . esc_html__('انتشار', 'woo-telegram-bale-publisher') . '</button> ';
                    }
                    if ($state && (int) $state->paused === 1) {
                        echo '<button class="button button-small" name="do" value="resume" title="' . esc_attr__('ادامه همگام‌سازی خودکار', 'woo-telegram-bale-publisher') . '">' . esc_html__('ادامه همگام‌سازی', 'woo-telegram-bale-publisher') . '</button> ';
                    } elseif ($state) {
                        echo '<button class="button button-small" name="do" value="pause" title="' . esc_attr__('توقف همگام‌سازی خودکار', 'woo-telegram-bale-publisher') . '">' . esc_html__('توقف همگام‌سازی', 'woo-telegram-bale-publisher') . '</button> ';
                    }
                    if ($state && !$needsReview) {
                        echo '<button class="button button-small" name="do" value="resync" data-confirm="' . esc_attr__('حذف پیام شناخته‌شده و ارسال پیام تازه؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('انتشار مجدد', 'woo-telegram-bale-publisher') . '</button> ';
                    }
                }
                if ($state && ((string) $state->remote_message_id !== '' || (string) $state->state === 'published')) {
                    echo '<button class="button button-small wctbp-danger" name="do" value="unpublish" data-confirm="' . esc_attr__('توقف انتشار و حذف پیام از کانال؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('توقف/حذف', 'woo-telegram-bale-publisher') . '</button> ';
                }
                echo '</form>';
                if ($needsReview) {
                    echo '<div class="wctbp-guidance">' . esc_html__('وضعیت این ارسال نامشخص است. ابتدا پیام کانال را بررسی کنید؛ سپس اگر پیام وجود دارد شناسه آن را ثبت کنید یا اگر مطمئنید پیامی نیست، «تأیید حذف/عدم انتشار» را بزنید. هرگز کورکورانه دوباره ارسال نکنید.', 'woo-telegram-bale-publisher') . '</div>';
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-reconcile-form">';
                    echo '<input type="hidden" name="action" value="wctbp_product_action">';
                    echo '<input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
                    echo '<input type="hidden" name="variation_id" value="' . esc_attr((string) $vid) . '">';
                    echo '<input type="hidden" name="destination_id" value="' . esc_attr((string) $did) . '">';
                    Admin::nonceField('wctbp_product_action');
                    echo '<label>' . esc_html__('شناسه پیام در کانال:', 'woo-telegram-bale-publisher') . ' <input type="text" name="remote_message_id" maxlength="190" dir="ltr" placeholder="12345" required class="small-text"></label> ';
                    echo '<label>' . esc_html__('نوع:', 'woo-telegram-bale-publisher') . ' <select name="remote_kind"><option value="text">' . esc_html__('متن', 'woo-telegram-bale-publisher') . '</option><option value="photo">' . esc_html__('عکس', 'woo-telegram-bale-publisher') . '</option><option value="video">' . esc_html__('ویدیو', 'woo-telegram-bale-publisher') . '</option></select></label> ';
                    echo '<button class="button button-small" name="do" value="reconcile_published">' . esc_html__('تأیید منتشرشده', 'woo-telegram-bale-publisher') . '</button> ';
                    echo '<button class="button button-small wctbp-danger" name="do" value="reconcile_removed" data-confirm="' . esc_attr__('تأیید می‌کنید که پیامی در کانال وجود ندارد/حذف شده است؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('تأیید حذف/عدم انتشار', 'woo-telegram-bale-publisher') . '</button>';
                    echo '</form>';
                } elseif ($state && !empty($state->last_error)) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                    echo '<input type="hidden" name="action" value="wctbp_product_action">';
                    echo '<input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
                    echo '<input type="hidden" name="variation_id" value="' . esc_attr((string) $vid) . '">';
                    echo '<input type="hidden" name="destination_id" value="' . esc_attr((string) $did) . '">';
                    Admin::nonceField('wctbp_product_action');
                    echo '<button class="button button-small" name="do" value="clear_error">' . esc_html__('پاک‌کردن نمایش خطا', 'woo-telegram-bale-publisher') . '</button></form>';
                }
                if ($connection === 'needs_reconnect') {
                    echo '<div class="wctbp-guidance wctbp-guidance-error">' . esc_html__('اتصال این کانال نیازمند ورود مجدد توکن و تست دوباره است.', 'woo-telegram-bale-publisher') . ' <a href="' . esc_url(Admin::pageUrl('wctbp-channels', ['edit' => $did])) . '">' . esc_html__('رفع مشکل اتصال', 'woo-telegram-bale-publisher') . '</a></div>';
                }
                echo '</td></tr>';
            }
        }
        if (!$any) {
            echo '<tr><td colspan="6" class="wctbp-muted">' . esc_html__('هنوز وضعیتی برای این محصول ثبت نشده است؛ از بخش بالا منتشر کنید.', 'woo-telegram-bale-publisher') . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
    }

    private static function renderProductBrowser(): void
    {
        global $wpdb;
        $search = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash((string) $_GET['s']))) : '';
        if (Str::length($search) > 100) {
            $search = Str::truncate($search, 100);
        }
        $categoryId = isset($_GET['cat']) ? max(0, (int) $_GET['cat']) : 0;
        $status = sanitize_key((string) ($_GET['status'] ?? ''));
        $status = in_array($status, self::PRODUCT_STATUSES, true) ? $status : '';
        $type = sanitize_key((string) ($_GET['type'] ?? ''));
        $type = in_array($type, self::PRODUCT_TYPES, true) ? $type : '';
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $matches = $search !== '' ? self::searchProducts($search, 300) : [];
        $matchedIds = [];
        $matchedVariationLinks = [];
        foreach ($matches as $match) {
            $pid = (int) $match['product_id'];
            if (!in_array($pid, $matchedIds, true)) {
                $matchedIds[] = $pid;
            }
            if ((int) $match['variation_id'] > 0) {
                $matchedVariationLinks[$pid][(int) $match['variation_id']] = (string) $match['variation_title'];
            }
        }

        $queryArgs = [
            'post_type' => 'product',
            'post_status' => $status !== '' ? [$status] : self::PRODUCT_STATUSES,
            'posts_per_page' => 20,
            'paged' => $paged,
        ];
        if ($search !== '') {
            $queryArgs['post__in'] = $matchedIds ?: [0];
            $queryArgs['orderby'] = 'post__in';
        } else {
            $queryArgs['orderby'] = 'date';
            $queryArgs['order'] = 'DESC';
        }
        $taxQuery = [];
        if ($categoryId > 0) {
            $taxQuery[] = ['taxonomy' => 'product_cat', 'field' => 'term_id', 'terms' => [$categoryId]];
        }
        if ($type !== '') {
            $taxQuery[] = ['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => [$type]];
        }
        if ($taxQuery) {
            $queryArgs['tax_query'] = $taxQuery;
        }
        $query = new \WP_Query($queryArgs);

        $pageIds = [];
        foreach ((array) $query->posts as $post) {
            $pageIds[] = (int) $post->ID;
        }
        $stateMap = [];
        if ($pageIds) {
            $placeholders = implode(', ', array_fill(0, count($pageIds), '%d'));
            $table = Plugin::table('product_state');
            $stateRows = $wpdb->get_results($wpdb->prepare(
                "SELECT product_id, variation_id, destination_id, state, paused FROM {$table} WHERE product_id IN ({$placeholders})",
                ...$pageIds
            )) ?: [];
            foreach ($stateRows as $row) {
                $stateMap[(int) $row->product_id][(int) $row->destination_id][] = $row;
            }
        }
        $allDestinations = Destinations::all();
        $activeDestinations = array_values(array_filter($allDestinations, static fn ($d) => (int) $d->is_active === 1));
        $inactiveDestinations = array_values(array_filter($allDestinations, static fn ($d) => (int) $d->is_active !== 1));
        $templates = Templates::all(true);
        $categories = function_exists('get_terms') ? get_terms(['taxonomy' => 'product_cat', 'hide_empty' => false, 'number' => 200]) : [];
        $categories = is_array($categories) ? $categories : [];
        $hasFilters = $search !== '' || $categoryId > 0 || $status !== '' || $type !== '';

        echo '<section class="wctbp-panel" id="wctbp-products-browser">';
        echo '<div class="wctbp-panel-head"><h2>' . esc_html__('جست‌وجو و انتخاب محصول', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<span class="wctbp-meta">' . esc_html(sprintf(
            /* translators: %d: total matching products. */
            __('مجموع محصولات مطابق: %d', 'woo-telegram-bale-publisher'),
            (int) $query->found_posts
        )) . '</span></div>';

        // Search & filters.
        echo '<form method="get" class="wctbp-search-form" role="search"><input type="hidden" name="page" value="wctbp-products">';
        echo '<div class="wctbp-search-row">';
        echo '<label class="screen-reader-text" for="wctbp-product-search">' . esc_html__('جست‌وجوی محصول', 'woo-telegram-bale-publisher') . '</label>';
        echo '<input id="wctbp-product-search" type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('نام، SKU، شناسه عددی، نام یا SKU تنوع…', 'woo-telegram-bale-publisher') . '" data-wctbp-search autocomplete="off">';
        echo '<button class="button button-primary" type="submit">' . esc_html__('جست‌وجو', 'woo-telegram-bale-publisher') . '</button>';
        echo '</div>';
        echo '<div class="wctbp-filter-row">';
        echo '<label>' . esc_html__('دسته:', 'woo-telegram-bale-publisher') . ' <select name="cat"><option value="0">' . esc_html__('همه دسته‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($categories as $category) {
            echo '<option value="' . esc_attr((string) $category->term_id) . '" ' . selected($categoryId, (int) $category->term_id, false) . '>' . esc_html((string) $category->name) . '</option>';
        }
        echo '</select></label> ';
        echo '<label>' . esc_html__('وضعیت:', 'woo-telegram-bale-publisher') . ' <select name="status"><option value="">' . esc_html__('همه وضعیت‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach (self::PRODUCT_STATUSES as $option) {
            echo '<option value="' . esc_attr($option) . '" ' . selected($status, $option, false) . '>' . esc_html(self::productStatusLabel($option)) . '</option>';
        }
        echo '</select></label> ';
        echo '<label>' . esc_html__('نوع:', 'woo-telegram-bale-publisher') . ' <select name="type"><option value="">' . esc_html__('همه نوع‌ها', 'woo-telegram-bale-publisher') . '</option>';
        foreach (self::PRODUCT_TYPES as $option) {
            echo '<option value="' . esc_attr($option) . '" ' . selected($type, $option, false) . '>' . esc_html(self::productTypeLabel($option)) . '</option>';
        }
        echo '</select></label> ';
        if ($hasFilters) {
            echo '<a class="button" href="' . esc_url(Admin::pageUrl('wctbp-products')) . '">' . esc_html__('حذف فیلترها', 'woo-telegram-bale-publisher') . '</a>';
        }
        echo '</div>';
        echo '<p class="description">' . esc_html__('جست‌وجو هم در نام و SKU محصول و هم در نام/SKU/ویژگی تنوع‌ها انجام می‌شود. بدون جاوااسکریپت هم با دکمه جست‌وجو کار می‌کند.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<div class="wctbp-search-results" data-wctbp-search-results role="listbox" aria-label="' . esc_attr__('نتیجه جست‌وجوی سریع', 'woo-telegram-bale-publisher') . '" hidden></div>';
        echo '</form>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" id="wctbp-bulk-form" data-wctbp-bulk>';
        echo '<input type="hidden" name="action" value="wctbp_bulk_action">';
        Admin::nonceField('wctbp_bulk_action');

        if ($activeDestinations) {
            echo '<fieldset class="wctbp-bulk-bar">';
            echo '<legend>' . esc_html__('عملیات گروهی روی محصولات/تنوع‌های انتخاب‌شده', 'woo-telegram-bale-publisher') . '</legend>';
            echo '<div class="wctbp-bulk-row"><strong>' . esc_html__('۱) کانال‌ها:', 'woo-telegram-bale-publisher') . '</strong> ';
            foreach ($activeDestinations as $destination) {
                echo '<label class="wctbp-bulk-dest"><input type="checkbox" name="destination_ids[]" value="' . esc_attr((string) $destination->id) . '" data-wctbp-bulk-destination> ' . esc_html((string) $destination->label . ' (' . Plugin::providerLabel((string) $destination->provider) . ')') . '</label> ';
            }
            echo '</div>';
            if ($inactiveDestinations) {
                echo '<p class="wctbp-muted">' . esc_html(sprintf(
                    /* translators: %s: comma-separated inactive destination labels. */
                    __('کانال‌های غیرفعال (انتخاب‌نشدنی): %s', 'woo-telegram-bale-publisher'),
                    implode('، ', array_map(static fn ($d): string => (string) $d->label, $inactiveDestinations))
                )) . '</p>';
            }
            echo '<div class="wctbp-bulk-row">';
            echo '<label>' . esc_html__('۲) قالب:', 'woo-telegram-bale-publisher') . ' <select name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
            foreach ($templates as $template) {
                echo '<option value="' . esc_attr((string) $template->id) . '">' . esc_html((string) $template->name) . '</option>';
            }
            echo '</select></label> ';
            echo '<label>' . esc_html__('۳) عملیات:', 'woo-telegram-bale-publisher') . ' <select name="operation" data-wctbp-bulk-operation>';
            echo '<option value="sync">' . esc_html__('انتشار/همگام‌سازی', 'woo-telegram-bale-publisher') . '</option>';
            echo '<option value="resync">' . esc_html__('انتشار مجدد (حذف و ارسال تازه)', 'woo-telegram-bale-publisher') . '</option>';
            echo '<option value="unpublish">' . esc_html__('توقف/حذف پیام‌ها', 'woo-telegram-bale-publisher') . '</option>';
            echo '</select></label>';
            echo '</div>';
            echo '<div class="wctbp-bulk-row">';
            echo '<label class="wctbp-confirm-line"><input type="checkbox" name="confirm_destructive" value="1" data-wctbp-confirm-destructive> ' . esc_html__('برای انتشار مجدد یا توقف/حذف، تأیید می‌کنم پیام‌های کانال تغییر می‌کنند.', 'woo-telegram-bale-publisher') . '</label>';
            echo '<span class="wctbp-bulk-count" data-wctbp-bulk-count aria-live="polite">' . esc_html__('تعداد کل عملیات: ۰', 'woo-telegram-bale-publisher') . '</span>';
            echo '<button class="button button-primary" type="submit" data-wctbp-bulk-submit data-confirm="' . esc_attr__('عملیات گروهی روی موارد انتخاب‌شده اجرا شود؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('اجرای عملیات گروهی', 'woo-telegram-bale-publisher') . '</button>';
            echo '</div>';
            echo '<p class="wctbp-bulk-hint" data-wctbp-bulk-hint aria-live="polite"></p>';
            echo '<p class="description">' . esc_html__('پیش از اجرا تعداد کل کارها نمایش داده می‌شود. عملیات بیش از ۲۰ کار به‌صورت خودکار به وظیفه گروهی پس‌زمینه تبدیل می‌شود و سقف آن ۵۰۰۰ کار است.', 'woo-telegram-bale-publisher') . '</p>';
            echo '</fieldset>';
        } else {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('برای عملیات گروهی، ابتدا یک کانال فعال بسازید.', 'woo-telegram-bale-publisher') . ' <a class="button" href="' . esc_url(Admin::pageUrl('wctbp-channels')) . '">' . esc_html__('مدیریت کانال‌ها', 'woo-telegram-bale-publisher') . '</a></p></div>';
        }

        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-products-table wctbp-table--responsive"><thead><tr>';
        echo '<th class="wctbp-col-select"><input type="checkbox" data-wctbp-check-all aria-label="' . esc_attr__('انتخاب همه', 'woo-telegram-bale-publisher') . '"></th>';
        echo '<th>' . esc_html__('تصویر', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('محصول', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('قیمت / موجودی', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت در کانال‌ها', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        if (!$query->posts) {
            echo '<tr><td colspan="6"><div class="wctbp-empty"><p>' . esc_html__('محصولی با این فیلترها پیدا نشد.', 'woo-telegram-bale-publisher') . '</p>';
            if ($hasFilters) {
                echo '<a class="button" href="' . esc_url(Admin::pageUrl('wctbp-products')) . '">' . esc_html__('حذف فیلترها', 'woo-telegram-bale-publisher') . '</a>';
            }
            echo '</div></td></tr>';
        }
        foreach ($query->posts as $post) {
            $product = wc_get_product((int) $post->ID);
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $pid = (int) $product->get_id();
            $isVariable = $product->is_type('variable');
            echo '<tr>';
            // Selection cell.
            echo '<td class="wctbp-col-select" data-label="' . esc_attr__('انتخاب', 'woo-telegram-bale-publisher') . '">';
            if ($isVariable) {
                $children = array_values(array_filter(array_map(static function ($id) {
                    $child = wc_get_product((int) $id);
                    return $child instanceof \WC_Product ? $child : null;
                }, (array) $product->get_children())));
                if (!$children) {
                    echo '<span class="wctbp-muted">' . esc_html__('بدون تنوع', 'woo-telegram-bale-publisher') . '</span>';
                } else {
                    echo '<details class="wctbp-var-select"><summary>' . esc_html(sprintf(
                        /* translators: %d: number of variations. */
                        __('انتخاب تنوع‌ها (%d)', 'woo-telegram-bale-publisher'),
                        count($children)
                    )) . '</summary>';
                    echo '<div class="wctbp-var-list">';
                    foreach (array_slice($children, 0, 30) as $child) {
                        $vid = (int) $child->get_id();
                        $childPrice = is_numeric($child->get_price()) ? wp_strip_all_tags(wc_price((float) $child->get_price())) : '—';
                        echo '<label class="wctbp-var-item"><input type="checkbox" name="bulk_pairs[]" value="' . esc_attr($pid . ':' . $vid) . '" data-wctbp-row-check> ';
                        echo '<span>' . esc_html((string) $child->get_name()) . ' <code>#' . esc_html((string) $vid) . '</code>';
                        if ((string) $child->get_sku() !== '') {
                            echo ' <small>' . esc_html((string) $child->get_sku()) . '</small>';
                        }
                        echo ' <small>' . wp_kses_post($childPrice) . '</small>';
                        echo ' <small>' . wp_kses_post($child->is_in_stock() ? Admin::badge(__('موجود', 'woo-telegram-bale-publisher'), 'success') : Admin::badge(__('ناموجود', 'woo-telegram-bale-publisher'), 'warning')) . '</small></span></label>';
                    }
                    if (count($children) > 30) {
                        echo '<p class="wctbp-muted">' . esc_html__('برای انتخاب تنوع‌های بیشتر، صفحه مدیریت محصول را باز کنید.', 'woo-telegram-bale-publisher') . '</p>';
                    }
                    echo '</div></details>';
                }
            } else {
                echo '<label><input type="checkbox" name="bulk_pairs[]" value="' . esc_attr($pid . ':0') . '" data-wctbp-row-check aria-label="' . esc_attr__('انتخاب محصول', 'woo-telegram-bale-publisher') . '"></label>';
            }
            echo '</td>';
            // Image.
            $image = get_the_post_thumbnail($pid, 'thumbnail', ['class' => 'wctbp-thumb', 'alt' => '', 'loading' => 'lazy']);
            echo '<td data-label="' . esc_attr__('تصویر', 'woo-telegram-bale-publisher') . '"><div class="wctbp-product-cell-thumb">' . ($image !== '' ? wp_kses_post((string) $image) : '<span class="wctbp-thumb-placeholder" aria-hidden="true">🛍</span>') . '</div></td>';
            // Product info.
            echo '<td data-label="' . esc_attr__('محصول', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url(self::productEditUrl($pid)) . '"><strong>' . esc_html((string) $product->get_name()) . '</strong></a><br>';
            echo '<small class="wctbp-muted">#' . esc_html((string) $pid) . ' · ' . esc_html(self::productTypeLabel((string) $product->get_type())) . ' · ' . esc_html(self::productStatusLabel((string) $product->get_status())) . (((string) $product->get_sku() !== '') ? ' · SKU: ' . esc_html((string) $product->get_sku()) : '') . '</small>';
            if (!empty($matchedVariationLinks[$pid])) {
                echo '<div class="wctbp-match">' . esc_html__('تنوع مطابق:', 'woo-telegram-bale-publisher') . ' ';
                foreach (array_slice($matchedVariationLinks[$pid], 0, 5, true) as $vid => $vlabel) {
                    echo '<a href="' . esc_url(self::productEditUrl($pid, (int) $vid)) . '">' . esc_html(($vlabel !== '' ? $vlabel : __('تنوع', 'woo-telegram-bale-publisher')) . ' (#' . (int) $vid . ')') . '</a> ';
                }
                echo '</div>';
            }
            echo '</td>';
            // Price/stock.
            echo '<td data-label="' . esc_attr__('قیمت / موجودی', 'woo-telegram-bale-publisher') . '">' . (is_numeric($product->get_price()) ? wp_kses_post(wc_price((float) $product->get_price())) : '—') . '<br>';
            echo wp_kses_post($product->is_in_stock() ? Admin::badge(__('موجود', 'woo-telegram-bale-publisher'), 'success') : Admin::badge(__('ناموجود', 'woo-telegram-bale-publisher'), 'warning')) . '</td>';
            // Per-destination status.
            echo '<td data-label="' . esc_attr__('وضعیت در کانال‌ها', 'woo-telegram-bale-publisher') . '"><div class="wctbp-dest-status-list">';
            if (!$allDestinations) {
                echo '<span class="wctbp-muted">' . esc_html__('کانالی ثبت نشده است.', 'woo-telegram-bale-publisher') . '</span>';
            }
            foreach ($allDestinations as $destination) {
                $did = (int) $destination->id;
                $rows = $stateMap[$pid][$did] ?? [];
                if ($rows) {
                    $rows = array_values(array_filter($rows, static function ($row) use ($isVariable): bool {
                        return $isVariable ? (int) $row->variation_id > 0 : (int) $row->variation_id === 0;
                    }));
                }
                echo '<div class="wctbp-dest-status">';
                echo '<span class="wctbp-dest-name">' . esc_html((string) $destination->label) . ((int) $destination->is_active === 1 ? '' : ' (' . esc_html__('غیرفعال', 'woo-telegram-bale-publisher') . ')') . ':</span> ';
                if (!$rows) {
                    echo wp_kses_post(Admin::badge(__('بدون سابقه', 'woo-telegram-bale-publisher'), 'muted'));
                } else {
                    $counts = [];
                    foreach ($rows as $row) {
                        $st = (string) $row->state;
                        $counts[$st] = ($counts[$st] ?? 0) + 1;
                    }
                    $shown = 0;
                    foreach ($counts as $st => $count) {
                        if ($shown >= 3) {
                            echo wp_kses_post(Admin::badge(__('موارد دیگر', 'woo-telegram-bale-publisher'), 'neutral'));
                            break;
                        }
                        $label = Admin::stateStatusLabel((string) $st);
                        if ($count > 1) {
                            /* translators: 1: state label, 2: number of products/variations. */
                            $label = sprintf(__('%1$s (%2$d)', 'woo-telegram-bale-publisher'), $label, $count);
                        }
                        $tone = in_array((string) $st, ['published'], true) ? 'success' : (in_array((string) $st, ['unknown', 'needs_review'], true) ? 'warning' : (($st === 'failed') ? 'error' : (($st === 'pending') ? 'info' : 'muted')));
                        echo wp_kses_post(Admin::badge($label, $tone)) . ' ';
                        $shown++;
                    }
                }
                echo '</div>';
            }
            echo '</div></td>';
            // Actions.
            echo '<td data-label="' . esc_attr__('عملیات', 'woo-telegram-bale-publisher') . '"><a class="button button-small" href="' . esc_url(self::productEditUrl($pid)) . '">' . esc_html__('مدیریت و پیش‌نمایش', 'woo-telegram-bale-publisher') . '</a></td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></form>';

        $totalPages = (int) $query->max_num_pages;
        if ($totalPages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo wp_kses_post((string) paginate_links([
                'base' => add_query_arg([
                    'page' => 'wctbp-products',
                    's' => $search,
                    'cat' => $categoryId > 0 ? $categoryId : '',
                    'status' => $status,
                    'type' => $type,
                    'paged' => '%#%',
                ], admin_url('admin.php')),
                'format' => '',
                'current' => $paged,
                'total' => $totalPages,
                'prev_text' => '&laquo;',
                'next_text' => '&raquo;',
            ]));
            echo '</div></div>';
        }
        echo '</section>';
    }

    private static function renderRecentStates(): void
    {
        global $wpdb;
        $rows = $wpdb->get_results('SELECT * FROM ' . Plugin::table('product_state') . ' ORDER BY updated_at DESC, id DESC LIMIT 15') ?: [];
        if (!$rows) {
            return;
        }
        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="products-recent-states"><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('آخرین وضعیت‌های ثبت‌شده محصول در کانال‌ها', 'woo-telegram-bale-publisher') . '</span> <span class="wctbp-count">' . esc_html((string) count($rows)) . '</span></summary>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('خطای آخر', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $destination = Destinations::get((int) $row->destination_id);
            echo '<tr>';
            echo '<td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '"><a href="' . esc_url(self::productEditUrl((int) $row->product_id, (int) $row->variation_id)) . '">' . esc_html(Admin::productLabel((int) $row->product_id, (int) $row->variation_id)) . '</a></td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html($destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : __('کانال حذف‌شده', 'woo-telegram-bale-publisher')) . '</td>';
            echo '<td data-label="' . esc_attr__('وضعیت', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::stateLabel((string) $row->state) . ((int) $row->paused === 1 ? ' ' . Admin::badge(__('توقف', 'woo-telegram-bale-publisher'), 'muted') : '')) . '</td>';
            echo '<td data-label="' . esc_attr__('خطای آخر', 'woo-telegram-bale-publisher') . '"><small>' . esc_html((string) ($row->last_error ?? '')) . '</small></td>';
            echo '<td data-label="' . esc_attr__('به‌روزرسانی (تهران)', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::dateTimeHtml((string) $row->updated_at)) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></details>';
    }
}
