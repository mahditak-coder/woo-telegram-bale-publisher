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
    public static function registerHooks(): void
    {
        add_action('admin_post_wctbp_product_action', [self::class, 'handleProductAction']);
        add_action('admin_post_wctbp_bulk_action', [self::class, 'handleBulkAction']);
        add_action('admin_post_wctbp_personalize', [self::class, 'handlePersonalize']);
        add_action('admin_post_wctbp_preview', [self::class, 'handlePreview']);
        add_action('wp_ajax_wctbp_product_search', [self::class, 'ajaxProductSearch']);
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
        $destinationId = max(0, (int) ($_POST['destination_id'] ?? 0));
        $templateId = max(0, (int) ($_POST['template_id'] ?? 0));
        $rendered = Publisher::render($productId, $variationId, $destinationId, $templateId);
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
            'created_at' => Plugin::nowUtc(),
        ];
        set_transient('wctbp_preview_' . get_current_user_id(), $preview, 300);
        if ($context === 'template') {
            $edit = max(0, (int) ($_POST['edit_template'] ?? 0));
            Admin::redirect('wctbp-templates', $edit > 0 ? ['edit' => $edit] : []);
        }
        Admin::redirect('wctbp-products', ['product_id' => $productId]);
    }

    /** @param array<string, mixed> $preview */
    public static function renderPreviewBox(array $preview): void
    {
        delete_transient('wctbp_preview_' . get_current_user_id());
        $ok = !empty($preview['ok']);
        echo '<section class="wctbp-panel wctbp-preview ' . ($ok ? 'is-ok' : 'is-error') . '">';
        echo '<h2>' . esc_html__('پیش‌نمایش پیام (رندر واقعی سمت سرور)', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<p class="wctbp-meta">'
            . esc_html(sprintf(
                /* translators: 1: destination label, 2: product id, 3: variation id */
                __('مقصد: %1$s · محصول #%2$d · تنوع #%3$d', 'woo-telegram-bale-publisher'),
                (string) ($preview['destination_label'] ?? ''),
                (int) ($preview['product_id'] ?? 0),
                (int) ($preview['variation_id'] ?? 0)
            ))
            /* translators: %s: media mode label. */
            . ' · ' . esc_html(sprintf(__('حالت: %s', 'woo-telegram-bale-publisher'), Media::modeLabel((string) ($preview['mode'] ?? 'text'))))
            /* translators: 1: current text length, 2: media character limit. */
            . ' · ' . esc_html(sprintf(__('طول: %1$d از %2$d', 'woo-telegram-bale-publisher'), (int) ($preview['length'] ?? 0), (int) ($preview['limit'] ?? 0)))
            . '</p>';
        if (!$ok) {
            echo '<div class="notice notice-error inline"><p>' . esc_html((string) ($preview['error'] ?? __('رندر ناموفق بود.', 'woo-telegram-bale-publisher'))) . '</p></div>';
        } else {
            $visible = (string) ($preview['visible_text'] ?? '');
            if ($visible === '') {
                $visible = (string) ($preview['text'] ?? '');
            }
            echo '<pre class="wctbp-preview-text" dir="auto">' . esc_html($visible) . '</pre>';
            echo '<details class="wctbp-markup"><summary>' . esc_html__('متن فنی ارسال‌شده به API (HTML/Markdown)', 'woo-telegram-bale-publisher') . '</summary>';
            echo '<pre class="wctbp-preview-markup" dir="ltr">' . esc_html((string) ($preview['text'] ?? '')) . '</pre></details>';
        }
        foreach ((array) ($preview['warnings'] ?? []) as $warning) {
            echo '<p class="wctbp-warning">⚠ ' . esc_html((string) $warning) . '</p>';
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
        $destination = Destinations::get($destinationId);
        if (!$destination || $productId < 1) {
            Admin::flash('error', __('مقصد یا محصول معتبر نیست.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products');
        }
        $back = ['product_id' => $productId];
        switch ($do) {
            case 'pause':
                States::setPaused($destinationId, $productId, $variationId, true);
                Events::log('product_paused', 'info', __('همگام‌سازی خودکار این محصول در مقصد متوقف شد.', 'woo-telegram-bale-publisher'), ['destination_id' => $destinationId, 'product_id' => $productId]);
                Admin::flash('success', __('همگام‌سازی خودکار متوقف شد؛ پیام فعلی کانال بدون تغییر ماند.', 'woo-telegram-bale-publisher'));
                break;
            case 'resume':
                States::setPaused($destinationId, $productId, $variationId, false);
                $state = States::get($destinationId, $productId, $variationId);
                if ($state && in_array((string) $state->state, ['unknown', 'needs_review'], true)) {
                    Admin::flash('warning', __('توقف برداشته شد، اما به‌دلیل وضعیت نامشخص/نیازمند بازبینی، همگام‌سازی خودکار انجام نمی‌شود؛ ابتدا تطبیق دستی یا انتشار مجدد را انجام دهید.', 'woo-telegram-bale-publisher'));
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
                $result = Publisher::resync($productId, $variationId, $destinationId, 0);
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
        $pairs = [];
        $rawPairs = isset($_POST['bulk_pairs']) && is_array($_POST['bulk_pairs']) ? (array) wp_unslash($_POST['bulk_pairs']) : [];
        if ($rawPairs) {
            foreach (array_slice($rawPairs, 0, 500) as $pair) {
                if (!is_string($pair) || !preg_match('/^(\d+):(\d+)$/', $pair, $m)) {
                    continue;
                }
                $pid = (int) $m[1];
                $vid = (int) $m[2];
                if ($pid > 0) {
                    $pairs[] = ['product_id' => $pid, 'variation_id' => $vid];
                }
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
                        $pairs[] = ['product_id' => $productId, 'variation_id' => $vid];
                    }
                }
            } else {
                $pairs[] = ['product_id' => $productId, 'variation_id' => 0];
            }
        }
        $destinationIds = [];
        $rawDest = isset($_POST['destination_ids']) && is_array($_POST['destination_ids']) ? (array) $_POST['destination_ids'] : [];
        foreach ($rawDest as $did) {
            $destination = Destinations::get((int) $did);
            if ($destination && (int) $destination->is_active === 1) {
                $destinationIds[] = (int) $destination->id;
            }
        }
        $destinationIds = array_values(array_unique($destinationIds));
        if (!$pairs || !$destinationIds) {
            Admin::flash('error', __('حداقل یک محصول/تنوع و یک مقصد فعال انتخاب کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $productId > 0 ? ['product_id' => $productId] : []);
        }
        $total = count($pairs) * count($destinationIds);
        if ($total > 5000) {
            Admin::flash('error', __('حجم عملیات بیش از سقف ۵۰۰۰ کار است؛ انتخاب را کوچک‌تر کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-products', $productId > 0 ? ['product_id' => $productId] : []);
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
                /* translators: 1: task ID, 2: number of queued items. */
                Admin::flash('success', sprintf(__('وظیفه گروهی #%1$d با %2$d کار در صف دسته‌ای ساخته شد و در پس‌زمینه ادامه می‌یابد.', 'woo-telegram-bale-publisher'), (int) $task['id'], (int) $task['total']));
            }
            Admin::redirect('wctbp-products', $productId > 0 ? ['product_id' => $productId] : []);
        }
        $queued = 0;
        $skipped = 0;
        $failed = 0;
        $errors = [];
        foreach ($pairs as $pair) {
            $pid = (int) $pair['product_id'];
            $vid = (int) $pair['variation_id'];
            foreach ($destinationIds as $did) {
                $result = match ($operation) {
                    'resync' => Publisher::resync($pid, $vid, $did, $templateId),
                    'unpublish' => Publisher::unpublish($pid, $vid, $did, false, true, 'manual_bulk'),
                    default => Publisher::sync($pid, $vid, $did, 'manual_bulk', $templateId, true),
                };
                if (empty($result['ok'])) {
                    $failed++;
                    if (count($errors) < 4) {
                        $errors[] = Crypto::redact((string) ($result['error'] ?? __('خطای نامشخص', 'woo-telegram-bale-publisher')));
                    }
                } elseif (!empty($result['queued'])) {
                    $queued++;
                } else {
                    $skipped++;
                }
            }
        }
        /* translators: 1: queued items, 2: unchanged items, 3: failed items. */
        $message = sprintf(__('نتیجه عملیات: %1$d در صف، %2$d بدون تغییر، %3$d ناموفق.', 'woo-telegram-bale-publisher'), $queued, $skipped, $failed);
        if ($errors) {
            $message .= ' ' . __('نمونه خطاها: ', 'woo-telegram-bale-publisher') . implode(' | ', $errors);
        }
        Admin::flash($failed > 0 ? ($queued > 0 ? 'warning' : 'error') : 'success', $message);
        Admin::redirect('wctbp-products', $productId > 0 ? ['product_id' => $productId] : []);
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
        $ids = [];
        $query = new \WP_Query([
            'post_type' => 'product',
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            's' => $term,
            'posts_per_page' => 10,
            'fields' => 'ids',
            'no_found_rows' => true,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);
        foreach ((array) $query->posts as $id) {
            $ids[] = (int) $id;
        }
        if (ctype_digit($term)) {
            $direct = function_exists('wc_get_product') ? wc_get_product((int) $term) : null;
            if ($direct instanceof \WC_Product) {
                $pid = $direct->is_type('variation') ? (int) $direct->get_parent_id() : (int) $direct->get_id();
                if ($pid > 0) {
                    array_unshift($ids, $pid);
                }
            }
        }
        if (function_exists('wc_get_product_id_by_sku')) {
            $skuId = (int) wc_get_product_id_by_sku($term);
            if ($skuId > 0) {
                $skuProduct = wc_get_product($skuId);
                if ($skuProduct instanceof \WC_Product) {
                    $pid = $skuProduct->is_type('variation') ? (int) $skuProduct->get_parent_id() : (int) $skuProduct->get_id();
                    if ($pid > 0) {
                        $ids[] = $pid;
                    }
                }
            }
        }
        $ids = array_slice(array_values(array_unique(array_filter($ids))), 0, 10);
        $items = [];
        foreach ($ids as $id) {
            $product = wc_get_product($id);
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $price = $product->get_price();
            $items[] = [
                'id' => $id,
                'title' => $product->get_name(),
                'sku' => (string) $product->get_sku(),
                'type' => $product->get_type(),
                'status' => (string) $product->get_status(),
                'price' => is_numeric($price) ? wp_strip_all_tags(wc_price((float) $price)) : '',
                'url' => admin_url('admin.php?page=wctbp-products&product_id=' . $id),
            ];
        }
        wp_send_json_success(['items' => $items]);
    }

    public static function render(): void
    {
        Admin::requireCap(Admin::CAP_PUBLISH);
        $selectedId = max(0, (int) ($_GET['product_id'] ?? 0));
        $varId = max(0, (int) ($_GET['var_id'] ?? 0));
        $preview = get_transient('wctbp_preview_' . get_current_user_id());
        echo '<div class="wrap wctbp-wrap">';
        Admin::renderNotices();
        Admin::pageHeader(
            __('محصولات و انتشار', 'woo-telegram-bale-publisher'),
            __('جست‌وجو، پیش‌نمایش واقعی، انتشار/ویرایش/توقف در مقصدهای دلخواه و شخصی‌سازی قالب و رسانه. تغییرات بعدی محصول خودکار در صف قرار می‌گیرند.', 'woo-telegram-bale-publisher')
        );
        if (is_array($preview)) {
            self::renderPreviewBox($preview);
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
            echo '<div class="notice notice-error"><p>' . esc_html__('محصول انتخاب‌شده پیدا نشد.', 'woo-telegram-bale-publisher') . '</p></div>';
            return;
        }
        $destinations = Destinations::all(false);
        $templates = Templates::all(true);
        $targets = [];
        if ($product->is_type('variable')) {
            foreach ((array) $product->get_children() as $childId) {
                $child = wc_get_product((int) $childId);
                if ($child instanceof \WC_Product) {
                    $targets[(int) $childId] = (string) $child->get_name() . ' (#' . (int) $childId . ')';
                }
            }
        } else {
            $targets[0] = (string) $product->get_name();
        }
        $metaTargetId = $productId;
        if ($requestedVarId > 0 && isset($targets[$requestedVarId])) {
            $metaTargetId = $requestedVarId;
        }
        $activeDestinations = array_values(array_filter($destinations, static fn ($d) => (int) $d->is_active === 1));
        $editLink = get_edit_post_link($productId, 'raw');
        echo '<section class="wctbp-panel wctbp-product-panel">';
        echo '<h2>' . esc_html__('مدیریت محصول: ', 'woo-telegram-bale-publisher') . esc_html((string) $product->get_name()) . ' <span class="wctbp-count">#' . esc_html((string) $productId) . '</span></h2>';
        echo '<p class="wctbp-meta">' . esc_html(sprintf(
            /* translators: 1: product type, 2: status, 3: price, 4: stock label */
            __('نوع: %1$s · وضعیت: %2$s · قیمت: %3$s · موجودی: %4$s · SKU: %5$s', 'woo-telegram-bale-publisher'),
            $product->get_type(),
            $product->get_status(),
            is_numeric($product->get_price()) ? wp_strip_all_tags(wc_price((float) $product->get_price())) : '—',
            $product->is_in_stock() ? __('موجود', 'woo-telegram-bale-publisher') : __('ناموجود', 'woo-telegram-bale-publisher'),
            (string) $product->get_sku() !== '' ? (string) $product->get_sku() : '—'
        ));
        if ($editLink) {
            echo ' · <a href="' . esc_url($editLink) . '">' . esc_html__('ویرایش در ووکامرس', 'woo-telegram-bale-publisher') . '</a>';
        }
        echo ' · <a href="' . esc_url((string) $product->get_permalink()) . '">' . esc_html__('مشاهده صفحه محصول', 'woo-telegram-bale-publisher') . '</a></p>';
        if ($product->is_type('variable') && !$targets) {
            echo '<div class="notice notice-warning inline"><p>' . esc_html__('این محصول متغیر تنوع فعالی ندارد.', 'woo-telegram-bale-publisher') . '</p></div>';
        }
        if (!$destinations) {
            echo '<p>' . esc_html__('ابتدا یک مقصد بسازید.', 'woo-telegram-bale-publisher') . ' <a class="button" href="' . esc_url(admin_url('admin.php?page=wctbp-channels')) . '">' . esc_html__('مقصدها', 'woo-telegram-bale-publisher') . '</a></p></section>';
            return;
        }

        echo '<div class="wctbp-grid-2">';
        echo '<div class="wctbp-subpanel"><h3>' . esc_html__('پیش‌نمایش', 'woo-telegram-bale-publisher') . '</h3>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="wctbp_preview"><input type="hidden" name="context" value="product"><input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
        Admin::nonceField('wctbp_preview');
        echo '<p><label>' . esc_html__('هدف:', 'woo-telegram-bale-publisher') . ' <select name="variation_id">';
        foreach ($targets as $vid => $label) {
            echo '<option value="' . esc_attr((string) $vid) . '">' . esc_html($label) . '</option>';
        }
        echo '</select></label></p><p><label>' . esc_html__('مقصد:', 'woo-telegram-bale-publisher') . ' <select name="destination_id" required>';
        foreach ($destinations as $destination) {
            echo '<option value="' . esc_attr((string) $destination->id) . '">' . esc_html((string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) . ((int) $destination->is_active === 1 ? '' : ' (' . __('غیرفعال', 'woo-telegram-bale-publisher') . ')')) . '</option>';
        }
        echo '</select></label></p><p><label>' . esc_html__('قالب (اختیاری):', 'woo-telegram-bale-publisher') . ' <select name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            echo '<option value="' . esc_attr((string) $template->id) . '">' . esc_html((string) $template->name) . '</option>';
        }
        echo '</select></label></p>';
        submit_button(__('نمایش پیش‌نمایش', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></div>';

        echo '<div class="wctbp-subpanel"><h3>' . esc_html__('انتشار / همگام‌سازی / توقف', 'woo-telegram-bale-publisher') . '</h3>';
        if (!$activeDestinations) {
            echo '<p class="wctbp-muted">' . esc_html__('هیچ مقصد فعالی وجود ندارد.', 'woo-telegram-bale-publisher') . '</p>';
        } else {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            echo '<input type="hidden" name="action" value="wctbp_bulk_action"><input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
            Admin::nonceField('wctbp_bulk_action');
            echo '<p><label>' . esc_html__('قالب (اختیاری):', 'woo-telegram-bale-publisher') . ' <select name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
            foreach ($templates as $template) {
                echo '<option value="' . esc_attr((string) $template->id) . '">' . esc_html((string) $template->name) . '</option>';
            }
            echo '</select></label></p>';
            echo '<fieldset class="wctbp-checkboxes"><legend>' . esc_html__('هدف‌ها', 'woo-telegram-bale-publisher') . '</legend>';
            if ($product->is_type('variable')) {
                foreach ($targets as $vid => $label) {
                    echo '<label><input type="checkbox" name="variation_ids[]" value="' . esc_attr((string) $vid) . '" checked> ' . esc_html($label) . '</label>';
                }
            } else {
                echo '<input type="hidden" name="variation_ids[]" value="0"><span>' . esc_html((string) $product->get_name()) . '</span>';
            }
            echo '</fieldset><fieldset class="wctbp-checkboxes"><legend>' . esc_html__('مقصدهای فعال', 'woo-telegram-bale-publisher') . '</legend>';
            foreach ($activeDestinations as $destination) {
                echo '<label><input type="checkbox" name="destination_ids[]" value="' . esc_attr((string) $destination->id) . '"> ' . esc_html((string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider)) . '</label>';
            }
            echo '</fieldset>';
            echo '<p class="wctbp-button-row">';
            echo '<button class="button button-primary" name="operation" value="sync">' . esc_html__('انتشار / همگام‌سازی', 'woo-telegram-bale-publisher') . '</button> ';
            echo '<button class="button" name="operation" value="resync" data-confirm="' . esc_attr__('پیام قبلی حذف و پیام تازه ارسال می‌شود. مطمئن هستید؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('انتشار مجدد', 'woo-telegram-bale-publisher') . '</button> ';
            echo '<button class="button wctbp-danger" name="operation" value="unpublish" data-confirm="' . esc_attr__('انتشار متوقف و پیام‌های شناخته‌شده حذف می‌شوند. مطمئن هستید؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('توقف/حذف پیام‌ها', 'woo-telegram-bale-publisher') . '</button>';
            echo '</p><p class="description">' . esc_html__('عملیات بیش از ۲۰ کار به‌صورت خودکار به وظیفه گروهی دسته‌ای تبدیل می‌شود.', 'woo-telegram-bale-publisher') . '</p></form>';
        }
        echo '</div></div>';

        // Personalization.
        $meta = [
            'template_id' => (int) get_post_meta($metaTargetId, '_wctbp_template_id', true),
            'video_id' => (int) get_post_meta($metaTargetId, Media::META_VIDEO_ID, true),
            'video_url' => (string) get_post_meta($metaTargetId, Media::META_VIDEO_URL, true),
        ];
        echo '<div class="wctbp-subpanel"><h3>' . esc_html__('شخصی‌سازی قالب، کپشن و ویدیو', 'woo-telegram-bale-publisher') . '</h3>';
        if ($product->is_type('variable') && count($targets) > 0) {
            echo '<p>' . esc_html__('هدف شخصی‌سازی:', 'woo-telegram-bale-publisher') . ' ';
            echo '<a class="button button-small ' . ($metaTargetId === $productId ? 'button-primary' : '') . '" href="' . esc_url(admin_url('admin.php?page=wctbp-products&product_id=' . $productId)) . '">' . esc_html__('کل محصول', 'woo-telegram-bale-publisher') . '</a> ';
            foreach ($targets as $vid => $label) {
                echo '<a class="button button-small ' . ($metaTargetId === $vid ? 'button-primary' : '') . '" href="' . esc_url(admin_url('admin.php?page=wctbp-products&product_id=' . $productId . '&var_id=' . $vid)) . '">' . esc_html($label) . '</a> ';
            }
            echo '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="wctbp_personalize"><input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '"><input type="hidden" name="variation_id" value="' . esc_attr((string) ($metaTargetId === $productId ? 0 : $metaTargetId)) . '">';
        Admin::nonceField('wctbp_personalize');
        echo '<p><label>' . esc_html__('قالب اختصاصی:', 'woo-telegram-bale-publisher') . ' <select name="template_id"><option value="0">' . esc_html__('استفاده از قالب پیش‌فرض/مقصد', 'woo-telegram-bale-publisher') . '</option>';
        foreach ($templates as $template) {
            echo '<option value="' . esc_attr((string) $template->id) . '" ' . selected($meta['template_id'], (int) $template->id, false) . '>' . esc_html((string) $template->name) . '</option>';
        }
        echo '</select></label></p>';
        echo '<div class="wctbp-grid-2">';
        foreach (Plugin::providers() as $provider) {
            $caption = (string) get_post_meta($metaTargetId, Media::META_CAPTION . '_' . $provider, true);
            /* translators: %s: provider label. */
            echo '<p><label>' . esc_html(sprintf(__('کپشن اختصاصی %s (بدون قالب؛ حداکثر ۱۰۲۴ کاراکتر):', 'woo-telegram-bale-publisher'), Plugin::providerLabel($provider))) . '</label>';
            echo '<textarea name="caption_' . esc_attr($provider) . '" rows="4" maxlength="' . esc_attr((string) Templates::CAPTION_LIMIT) . '" class="large-text">' . esc_textarea($caption) . '</textarea></p>';
        }
        echo '</div>';
        echo '<p><label>' . esc_html__('شناسه پیوست ویدیو:', 'woo-telegram-bale-publisher') . ' <input type="number" min="0" name="video_id" class="small-text" value="' . esc_attr((string) $meta['video_id']) . '"></label> ';
        echo '<label>' . esc_html__('یا نشانی مستقیم ویدیو (mp4/m4v/mov/webm):', 'woo-telegram-bale-publisher') . ' <input type="url" dir="ltr" name="video_url" class="regular-text" value="' . esc_attr($meta['video_url']) . '"></label></p>';
        echo '<p class="description">' . esc_html__('اگر کپشن اختصاصی را خالی ذخیره کنید، قالب عادی استفاده می‌شود. ویدیو بر عکس اولویت دارد و فقط برای پیام‌رسان‌هایی که حالت ویدیو را پشتیبانی کنند ارسال می‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        submit_button(__('ذخیره شخصی‌سازی', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></div>';

        self::renderStateMatrix($productId, array_keys($targets), $destinations);
        echo '</section>';
    }

    /**
     * @param int[] $variationIds
     * @param object[] $destinations
     */
    private static function renderStateMatrix(int $productId, array $variationIds, array $destinations): void
    {
        $targets = array_merge([0], array_map('intval', $variationIds));
        echo '<div class="wctbp-subpanel"><h3>' . esc_html__('وضعیت این محصول در هر مقصد', 'woo-telegram-bale-publisher') . '</h3>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr>';
        echo '<th>' . esc_html__('تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('مقصد', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('پیام راه دور', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('خطای آخر / همگام‌سازی', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('عملیات', 'woo-telegram-bale-publisher') . '</th>';
        echo '</tr></thead><tbody>';
        $any = false;
        foreach ($targets as $vid) {
            foreach ($destinations as $destination) {
                $did = (int) $destination->id;
                $state = States::get($did, $productId, $vid);
                if (!$state && $vid !== 0 && $destinations) {
                    continue;
                }
                if (!$state && (int) $destination->is_active !== 1) {
                    continue;
                }
                $any = true;
                $stateName = $state ? (string) $state->state : 'not_synced';
                echo '<tr>';
                echo '<td>' . esc_html($vid > 0 ? Admin::productLabel($productId, $vid) : __('کل محصول/ساده', 'woo-telegram-bale-publisher')) . '</td>';
                echo '<td>' . esc_html((string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider)) . wp_kses_post((int) $destination->is_active === 1 ? '' : ' ' . Admin::badge(__('غیرفعال', 'woo-telegram-bale-publisher'), 'muted')) . '</td>';
                echo '<td>' . wp_kses_post($state ? Admin::stateLabel($stateName) : Admin::badge(__('بدون سابقه', 'woo-telegram-bale-publisher'), 'muted'));
                if ($state && (int) $state->paused === 1) {
                    echo ' ' . wp_kses_post(Admin::badge(__('توقف خودکار', 'woo-telegram-bale-publisher'), 'muted'));
                }
                echo '</td>';
                echo '<td>' . ($state && (string) $state->remote_message_id !== '' ? '<code dir="ltr">' . esc_html((string) $state->remote_message_id) . '</code><br><small>' . esc_html((string) $state->remote_kind) . '</small>' : '—') . '</td>';
                echo '<td>' . ($state && !empty($state->last_error) ? '<small class="wctbp-error-text">' . esc_html((string) $state->last_error) . '</small><br>' : '') . ($state ? '<small dir="ltr">' . esc_html((string) $state->last_synced_at . ' / ' . (string) $state->updated_at) . '</small>' : '') . '</td>';
                echo '<td class="wctbp-actions">';
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-inline-form">';
                echo '<input type="hidden" name="action" value="wctbp_product_action">';
                echo '<input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
                echo '<input type="hidden" name="variation_id" value="' . esc_attr((string) $vid) . '">';
                echo '<input type="hidden" name="destination_id" value="' . esc_attr((string) $did) . '">';
                Admin::nonceField('wctbp_product_action');
                if ($state && (int) $state->paused === 1) {
                    echo '<button class="button button-small" name="do" value="resume" title="' . esc_attr__('ادامه همگام‌سازی خودکار', 'woo-telegram-bale-publisher') . '">' . esc_html__('ادامه', 'woo-telegram-bale-publisher') . '</button> ';
                } else {
                    echo '<button class="button button-small" name="do" value="pause" title="' . esc_attr__('توقف همگام‌سازی خودکار', 'woo-telegram-bale-publisher') . '">' . esc_html__('توقف', 'woo-telegram-bale-publisher') . '</button> ';
                }
                echo '<button class="button button-small" name="do" value="resync" data-confirm="' . esc_attr__('حذف پیام شناخته‌شده و ارسال پیام تازه؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('انتشار مجدد', 'woo-telegram-bale-publisher') . '</button> ';
                if ($state && (string) $state->remote_message_id !== '' || ($state && (string) $state->state === 'published')) {
                    echo '<button class="button button-small wctbp-danger" name="do" value="unpublish" data-confirm="' . esc_attr__('توقف انتشار و حذف پیام از کانال؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('توقف/حذف', 'woo-telegram-bale-publisher') . '</button> ';
                }
                echo '</form>';
                if ($state && in_array($stateName, ['unknown', 'needs_review'], true)) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-reconcile-form">';
                    echo '<input type="hidden" name="action" value="wctbp_product_action">';
                    echo '<input type="hidden" name="product_id" value="' . esc_attr((string) $productId) . '">';
                    echo '<input type="hidden" name="variation_id" value="' . esc_attr((string) $vid) . '">';
                    echo '<input type="hidden" name="destination_id" value="' . esc_attr((string) $did) . '">';
                    Admin::nonceField('wctbp_product_action');
                    echo '<input type="text" name="remote_message_id" maxlength="190" dir="ltr" placeholder="' . esc_attr__('شناسه پیام در کانال', 'woo-telegram-bale-publisher') . '" required class="small-text"> ';
                    echo '<select name="remote_kind"><option value="text">text</option><option value="photo">photo</option><option value="video">video</option></select> ';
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
        $search = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash((string) $_GET['s']))) : '';
        $paged = max(1, (int) ($_GET['paged'] ?? 1));
        $query = new \WP_Query([
            'post_type' => 'product',
            'post_status' => ['publish', 'draft', 'pending', 'private'],
            's' => $search,
            'posts_per_page' => 20,
            'paged' => $paged,
            'orderby' => 'date',
            'order' => 'DESC',
        ]);
        $destinations = Destinations::all(true);
        $templates = Templates::all(true);
        echo '<section class="wctbp-panel" id="wctbp-products-browser"><h2>' . esc_html__('جست‌وجو و انتخاب محصول', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<form method="get" class="wctbp-search-form"><input type="hidden" name="page" value="wctbp-products">';
        echo '<p><label for="wctbp-product-search">' . esc_html__('نام یا شناسه محصول:', 'woo-telegram-bale-publisher') . '</label> ';
        echo '<input id="wctbp-product-search" type="search" name="s" value="' . esc_attr($search) . '" placeholder="' . esc_attr__('نام، SKU یا شناسه عددی…', 'woo-telegram-bale-publisher') . '" data-wctbp-search>';
        submit_button(__('جست‌وجو', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</p><div class="wctbp-search-results" data-wctbp-search-results hidden></div></form>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="wctbp_bulk_action">';
        Admin::nonceField('wctbp_bulk_action');
        if ($destinations) {
            echo '<fieldset class="wctbp-bulk-bar"><legend>' . esc_html__('عملیات گروهی روی محصولات انتخاب‌شده (فقط محصولات ساده)', 'woo-telegram-bale-publisher') . '</legend>';
            echo '<span>' . esc_html__('مقصدها:', 'woo-telegram-bale-publisher') . ' ';
            foreach ($destinations as $destination) {
                echo '<label><input type="checkbox" name="destination_ids[]" value="' . esc_attr((string) $destination->id) . '"> ' . esc_html((string) $destination->label . ' (' . Plugin::providerLabel((string) $destination->provider) . ')') . '</label> ';
            }
            echo '</span><br><label>' . esc_html__('قالب:', 'woo-telegram-bale-publisher') . ' <select name="template_id"><option value="0">' . esc_html__('انتخاب خودکار', 'woo-telegram-bale-publisher') . '</option>';
            foreach ($templates as $template) {
                echo '<option value="' . esc_attr((string) $template->id) . '">' . esc_html((string) $template->name) . '</option>';
            }
            echo '</select></label> <label>' . esc_html__('عملیات:', 'woo-telegram-bale-publisher') . ' <select name="operation"><option value="sync">' . esc_html__('انتشار/همگام‌سازی', 'woo-telegram-bale-publisher') . '</option><option value="resync">' . esc_html__('انتشار مجدد', 'woo-telegram-bale-publisher') . '</option><option value="unpublish">' . esc_html__('توقف/حذف', 'woo-telegram-bale-publisher') . '</option></select></label> ';
            echo '<button class="button" data-confirm="' . esc_attr__('عملیات گروهی روی موارد انتخاب‌شده اجرا شود؟', 'woo-telegram-bale-publisher') . '">' . esc_html__('اجرای گروهی', 'woo-telegram-bale-publisher') . '</button>';
            echo '</fieldset>';
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr>';
        echo '<th><input type="checkbox" data-wctbp-check-all aria-label="' . esc_attr__('انتخاب همه', 'woo-telegram-bale-publisher') . '"></th><th>' . esc_html__('شناسه', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('محصول', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('نوع/وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('قیمت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('موجودی', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('SKU', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        if (!$query->posts) {
            echo '<tr><td colspan="7" class="wctbp-muted">' . esc_html__('محصولی پیدا نشد.', 'woo-telegram-bale-publisher') . '</td></tr>';
        }
        foreach ($query->posts as $post) {
            $product = wc_get_product((int) $post->ID);
            if (!$product instanceof \WC_Product) {
                continue;
            }
            $type = $product->get_type();
            $bulk = $type !== 'variable' && !$product->is_type('variation');
            echo '<tr>';
            echo '<td>' . ($bulk ? '<input type="checkbox" name="bulk_pairs[]" value="' . esc_attr($product->get_id() . ':0') . '" data-wctbp-row-check aria-label="' . esc_attr__('انتخاب محصول', 'woo-telegram-bale-publisher') . '">' : '<span title="' . esc_attr__('برای محصول متغیر وارد صفحه مدیریت شوید و تنوع‌ها را انتخاب کنید.', 'woo-telegram-bale-publisher') . '">—</span>') . '</td>';
            echo '<td>' . esc_html((string) $product->get_id()) . '</td>';
            echo '<td><a href="' . esc_url(admin_url('admin.php?page=wctbp-products&product_id=' . $product->get_id())) . '"><strong>' . esc_html((string) $product->get_name()) . '</strong></a></td>';
            echo '<td>' . esc_html($type . ' / ' . $product->get_status()) . '</td>';
            echo '<td>' . (is_numeric($product->get_price()) ? wp_kses_post(wc_price((float) $product->get_price())) : '—') . '</td>';
            echo '<td>' . wp_kses_post($product->is_in_stock() ? esc_html__('موجود', 'woo-telegram-bale-publisher') : Admin::badge(__('ناموجود', 'woo-telegram-bale-publisher'), 'warning')) . '</td>';
            echo '<td dir="ltr">' . esc_html((string) $product->get_sku() !== '' ? (string) $product->get_sku() : '—') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></form>';
        $totalPages = (int) $query->max_num_pages;
        if ($totalPages > 1) {
            echo '<div class="tablenav"><div class="tablenav-pages">';
            echo wp_kses_post((string) paginate_links([
                'base' => add_query_arg('paged', '%#%'),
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
        $rows = $wpdb->get_results('SELECT * FROM ' . Plugin::table('product_state') . ' ORDER BY updated_at DESC, id DESC LIMIT 30') ?: [];
        if (!$rows) {
            return;
        }
        echo '<section class="wctbp-panel"><h2>' . esc_html__('آخرین وضعیت‌های ثبت‌شده محصول×مقصد', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table"><thead><tr><th>' . esc_html__('محصول', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('مقصد', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('وضعیت', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('خطای آخر', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('به‌روزرسانی (UTC)', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $destination = Destinations::get((int) $row->destination_id);
            echo '<tr>';
            echo '<td><a href="' . esc_url(admin_url('admin.php?page=wctbp-products&product_id=' . (int) $row->product_id . ((int) $row->variation_id > 0 ? '&var_id=' . (int) $row->variation_id : ''))) . '">' . esc_html(Admin::productLabel((int) $row->product_id, (int) $row->variation_id)) . '</a></td>';
            echo '<td>' . esc_html($destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : __('مقصد حذف‌شده', 'woo-telegram-bale-publisher')) . '</td>';
            echo '<td>' . wp_kses_post(Admin::stateLabel((string) $row->state) . ((int) $row->paused === 1 ? ' ' . Admin::badge(__('توقف', 'woo-telegram-bale-publisher'), 'muted') : '')) . '</td>';
            echo '<td><small>' . esc_html((string) ($row->last_error ?? '')) . '</small></td>';
            echo '<td dir="ltr">' . esc_html((string) $row->updated_at) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></section>';
    }
}
