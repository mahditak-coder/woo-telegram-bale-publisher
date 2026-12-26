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
        add_action('admin_post_wctbp_apply_template_update', [self::class, 'handleApplyTemplateUpdate']);
        add_action('wp_ajax_wctbp_template_preview', [self::class, 'ajaxTemplatePreview']);
    }

    public static function handleSave(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_template');
        $id = max(0, (int) ($_POST['id'] ?? 0));
        $existing = $id > 0 ? Templates::get($id) : null;
        $newProvider = sanitize_key((string) ($_POST['provider'] ?? ''));
        $newBody = Templates::sanitizeBody((string) wp_unslash((string) ($_POST['body'] ?? '')));
        $newActive = !empty($_POST['is_active']) ? 1 : 0;
        $contentChanged = !$existing
            || (string) $existing->body !== $newBody
            || (string) $existing->provider !== $newProvider
            || (int) $existing->is_active !== $newActive;
        $result = Templates::save([
            'id' => $id,
            'name' => sanitize_text_field(wp_unslash((string) ($_POST['name'] ?? ''))),
            'provider' => $newProvider,
            'body' => (string) wp_unslash((string) ($_POST['body'] ?? '')),
            'is_active' => $newActive === 1,
        ]);
        if (empty($result['ok'])) {
            Admin::flash('error', (string) ($result['error'] ?? __('ذخیره قالب ناموفق بود.', 'woo-telegram-bale-publisher')));
            Admin::redirect('wctbp-templates', $id > 0 ? ['edit' => $id] : []);
        }
        $savedId = max(0, (int) ($result['id'] ?? $id));
        $reviewKey = 'wctbp_template_review_' . get_current_user_id();
        delete_transient($reviewKey);

        // A new template cannot be in use yet; only edits to an existing
        // template that alter its output need an impact review.
        if (!$existing || !$contentChanged || $savedId < 1) {
            Admin::flash('success', __('قالب ذخیره شد.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-templates');
        }

        $impact = self::templateImpact($savedId);
        $needs = (array) ($impact['needs'] ?? []);
        if (!$needs) {
            $message = __('قالب ذخیره شد؛ هیچ پیام منتشرشده‌ای نیازمند به‌روزرسانی نیست.', 'woo-telegram-bale-publisher');
            if ((int) ($impact['failed'] ?? 0) > 0) {
                /* translators: %d: number of published items that could not be rendered. */
                $message .= ' ' . sprintf(__('%d مورد منتشرشده با این قالب قابل رندر نبود و نیازمند بررسی دستی است.', 'woo-telegram-bale-publisher'), (int) $impact['failed']);
                Admin::flash('warning', $message);
            } else {
                Admin::flash('success', $message);
            }
            Admin::redirect('wctbp-templates');
        }

        $token = wp_generate_password(24, false, false);
        set_transient($reviewKey, [
            'token' => $token,
            'template_id' => $savedId,
            'template_name' => (string) (Templates::get($savedId)->name ?? ''),
            'affected' => (int) ($impact['affected'] ?? 0),
            'needs' => $needs,
            'unchanged' => (int) ($impact['unchanged'] ?? 0),
            'inactive' => (int) ($impact['inactive'] ?? 0),
            'failed' => (int) ($impact['failed'] ?? 0),
            'limited' => !empty($impact['limited']),
            'created_at' => time(),
        ], 10 * MINUTE_IN_SECONDS);
        Events::log('template_confirmation_required', 'info', 'تغییر قالب پیام‌های منتشرشده را تحت تأثیر قرار می‌دهد و پیش از به‌روزرسانی گروهی نیازمند تأیید مدیر است.', [
            'template_id' => $savedId,
            'affected' => (int) ($impact['affected'] ?? 0),
            'needs_update' => count($needs),
        ]);
        Admin::flash('warning', sprintf(
            /* translators: 1: number of affected published messages, 2: number needing update. */
            __('قالب ذخیره شد، اما %1$d پیام منتشرشده با این قالب تحت تأثیر قرار گرفته و %2$d مورد نیازمند به‌روزرسانی است. هیچ پیامی خودکار تغییر نکرد؛ برای به‌روزرسانی گروهی تأیید کنید.', 'woo-telegram-bale-publisher'),
            (int) ($impact['affected'] ?? 0),
            count($needs)
        ));
        Admin::redirect('wctbp-templates', ['template_review' => '1']);
    }

    /**
     * Finds already-published messages whose effective template is the saved
     * template and whose rendered fingerprint differs from what is on the
     * channel. Only published destinations are actionable; unpublished
     * products are never included (no mass publish).
     *
     * @return array{affected:int, needs:array<int, array{product_id:int, variation_id:int, destination_id:int}>, unchanged:int, inactive:int, failed:int, limited:bool}
     */
    private static function templateImpact(int $templateId): array
    {
        global $wpdb;
        $stateTable = Plugin::table('product_state');
        $destTable = Plugin::table('destinations');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT s.product_id, s.variation_id, s.destination_id, s.last_fingerprint
             FROM {$stateTable} s INNER JOIN {$destTable} d ON d.id = s.destination_id
             WHERE s.state = %s AND s.remote_message_id <> ''
             ORDER BY s.destination_id ASC, s.product_id ASC, s.variation_id ASC
             LIMIT 5001",
            'published'
        )) ?: [];
        $impact = [
            'affected' => 0,
            'needs' => [],
            'unchanged' => 0,
            'inactive' => 0,
            'failed' => 0,
            'limited' => count($rows) > 5000,
        ];
        foreach (array_slice($rows, 0, 5000) as $row) {
            $destinationId = (int) $row->destination_id;
            $destination = Destinations::get($destinationId);
            if (!$destination) {
                continue;
            }
            $productId = (int) $row->product_id;
            $variationId = max(0, (int) $row->variation_id);
            $resolved = Templates::resolveTemplate($productId, Publisher::destinationContext($destination), 0);
            $effective = $resolved['template'] ?? null;
            if (!$effective || (int) $effective->id !== $templateId) {
                continue;
            }
            if ((int) $destination->is_active !== 1) {
                $impact['inactive']++;
                continue;
            }
            $impact['affected']++;
            $rendered = Publisher::render($productId, $variationId, $destinationId, 0);
            if (empty($rendered['ok'])) {
                $impact['failed']++;
                continue;
            }
            if ((string) $rendered['fingerprint'] !== (string) $row->last_fingerprint) {
                $impact['needs'][] = [
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                    'destination_id' => $destinationId,
                ];
            } else {
                $impact['unchanged']++;
            }
        }
        return $impact;
    }

    public static function handleApplyTemplateUpdate(): void
    {
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_apply_template_update');
        $reviewKey = 'wctbp_template_review_' . get_current_user_id();
        $review = get_transient($reviewKey);
        $token = sanitize_text_field(wp_unslash((string) ($_POST['wctbp_template_token'] ?? '')));
        if (!is_array($review) || $token === '' || !hash_equals((string) ($review['token'] ?? ''), $token)) {
            Admin::flash('error', __('جلسه تأیید به‌روزرسانی قالب منقضی یا نامعتبر است؛ لطفاً دوباره تغییر قالب را ذخیره کنید.', 'woo-telegram-bale-publisher'));
            Admin::redirect('wctbp-templates');
        }
        delete_transient($reviewKey);
        $needs = is_array($review['needs'] ?? null) ? (array) $review['needs'] : [];
        $byDestination = [];
        foreach ($needs as $need) {
            if (!is_array($need)) {
                continue;
            }
            $did = max(0, (int) ($need['destination_id'] ?? 0));
            $pid = max(0, (int) ($need['product_id'] ?? 0));
            if ($did < 1 || $pid < 1) {
                continue;
            }
            $byDestination[$did][] = [
                'product_id' => $pid,
                'variation_id' => max(0, (int) ($need['variation_id'] ?? 0)),
            ];
        }
        $total = 0;
        foreach ($byDestination as $pairs) {
            $total += count($pairs);
        }
        $queued = 0;
        $skipped = 0;
        $failed = 0;
        $results = [];
        $tasks = 0;
        if ($total > 20) {
            foreach ($byDestination as $did => $pairs) {
                $task = Queue::createTask('bulk', [
                    'pairs' => $pairs,
                    'destination_ids' => [$did],
                    'operation' => 'sync',
                    'template_id' => 0,
                ]);
                if (!empty($task['ok'])) {
                    $tasks++;
                    $queued += (int) ($task['total'] ?? count($pairs));
                } else {
                    $failed += count($pairs);
                }
            }
            Events::log('template_bulk_queued', $tasks > 0 ? 'info' : 'error', sprintf(
                /* translators: 1: number of background tasks, 2: number of queued operations, 3: failed count. */
                __('به‌روزرسانی گروهی قالب تأیید شد: %1$d وظیفه پس‌زمینه برای %2$d عملیات ساخته شد؛ %3$d ناموفق.', 'woo-telegram-bale-publisher'),
                $tasks,
                $queued,
                $failed
            ), [
                'template_id' => (int) ($review['template_id'] ?? 0),
                'tasks' => $tasks,
                'queued' => $queued,
                'failed' => $failed,
            ]);
            Admin::flash($failed > 0 ? 'warning' : 'success', sprintf(
                /* translators: 1: number of background tasks, 2: total operations queued. */
                __('به‌روزرسانی گروهی قالب در پس‌زمینه آغاز شد: %1$d وظیفه برای %2$d مورد در صف قرار گرفت.', 'woo-telegram-bale-publisher'),
                $tasks,
                $queued
            ));
            Admin::redirect('wctbp-templates');
        }
        foreach ($byDestination as $did => $pairs) {
            foreach ($pairs as $pair) {
                $pid = (int) $pair['product_id'];
                $vid = (int) $pair['variation_id'];
                $destination = Destinations::get((int) $did);
                $destLabel = $destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : __('کانال حذف‌شده', 'woo-telegram-bale-publisher');
                $result = Publisher::sync($pid, $vid, (int) $did, 'template_bulk', 0, true);
                $status = 'skipped';
                $message = '';
                if (empty($result['ok'])) {
                    $failed++;
                    $status = 'failed';
                    $message = Crypto::redact((string) ($result['error'] ?? __('خطای نامشخص', 'woo-telegram-bale-publisher')));
                } elseif (!empty($result['queued'])) {
                    $queued++;
                    $status = 'queued';
                    $message = isset($result['job_id'])
                        ? sprintf(
                            /* translators: %d: job ID. */
                            __('کار #%d در صف قرار گرفت', 'woo-telegram-bale-publisher'),
                            (int) $result['job_id']
                        )
                        : __('در صف قرار گرفت', 'woo-telegram-bale-publisher');
                } else {
                    $skipped++;
                    $reason = (string) ($result['reason'] ?? '');
                    $message = $reason !== '' ? Admin::resultCodeLabel($reason) : __('بدون تغییر', 'woo-telegram-bale-publisher');
                }
                $results[] = [
                    'product_id' => $pid,
                    'variation_id' => $vid,
                    'product_label' => Admin::productLabel($pid, $vid),
                    'destination_id' => (int) $did,
                    'destination_label' => $destLabel,
                    'status' => $status,
                    'message' => $message,
                ];
            }
        }
        set_transient('wctbp_template_results_' . get_current_user_id(), [
            'template_id' => (int) ($review['template_id'] ?? 0),
            'created_at' => time(),
            'counts' => ['queued' => $queued, 'skipped' => $skipped, 'failed' => $failed],
            'results' => $results,
        ], 5 * MINUTE_IN_SECONDS);
        $message = sprintf(
            /* translators: 1: queued items, 2: unchanged items, 3: failed items. */
            __('به‌روزرسانی گروهی قالب: %1$d در صف، %2$d بدون تغییر، %3$d ناموفق.', 'woo-telegram-bale-publisher'),
            $queued,
            $skipped,
            $failed
        );
        Events::log('template_bulk_queued', $failed > 0 ? 'warning' : 'info', $message, [
            'template_id' => (int) ($review['template_id'] ?? 0),
            'queued' => $queued,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);
        Admin::flash($failed > 0 ? ($queued > 0 ? 'warning' : 'error') : 'success', $message);
        Admin::redirect('wctbp-templates', ['template_results' => '1']);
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

    private static function renderTemplateReview(): void
    {
        $review = get_transient('wctbp_template_review_' . get_current_user_id());
        if (!is_array($review) || empty($review['token']) || empty($review['needs'])) {
            return;
        }
        $needs = (array) $review['needs'];
        echo '<section class="wctbp-panel wctbp-template-review" id="wctbp-template-review" data-wctbp-template-review>';
        echo '<h2>' . esc_html__('تأیید به‌روزرسانی گروهی پیام‌های منتشرشده', 'woo-telegram-bale-publisher') . '</h2>';
        echo '<p>' . esc_html__('این تغییر قالب روی پیام‌های زیر اثر دارد. هیچ پیامی پیش از تأیید شما تغییر نمی‌کند و محصول منتشرنشده‌ای با این عملیات منتشر نمی‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<div class="wctbp-summary-grid">';
        echo '<div><span>' . esc_html__('قالب', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) ($review['template_name'] ?? '')) . '</strong></div>';
        echo '<div><span>' . esc_html__('پیام‌های منتشرشده تحت تأثیر', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($review['affected'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('نیازمند به‌روزرسانی', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) count($needs)) . '</strong></div>';
        echo '<div><span>' . esc_html__('بدون تغییر', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($review['unchanged'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('کانال غیرفعال (به‌روزرسانی نمی‌شود)', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($review['inactive'] ?? 0)) . '</strong></div>';
        echo '<div><span>' . esc_html__('رندر ناموفق (بررسی دستی)', 'woo-telegram-bale-publisher') . '</span><strong>' . esc_html((string) (int) ($review['failed'] ?? 0)) . '</strong></div>';
        echo '</div>';
        if (!empty($review['limited'])) {
            echo '<p class="description">' . esc_html__('فهرست تأثیر برای حداکثر ۵۰۰۰ پیام منتشرشده محاسبه شده است؛ در صورت نیاز این تغییر را برای بخش‌های دیگر جداگانه انجام دهید.', 'woo-telegram-bale-publisher') . '</p>';
        }
        echo '<div class="wctbp-table-wrap"><table class="widefat striped wctbp-table wctbp-table--responsive"><thead><tr><th>' . esc_html__('محصول / تنوع', 'woo-telegram-bale-publisher') . '</th><th>' . esc_html__('کانال', 'woo-telegram-bale-publisher') . '</th></tr></thead><tbody>';
        foreach (array_slice($needs, 0, 50) as $need) {
            if (!is_array($need)) {
                continue;
            }
            $pid = (int) ($need['product_id'] ?? 0);
            $vid = (int) ($need['variation_id'] ?? 0);
            $did = (int) ($need['destination_id'] ?? 0);
            $destination = Destinations::get($did);
            $destLabel = $destination ? (string) $destination->label . ' — ' . Plugin::providerLabel((string) $destination->provider) : __('کانال حذف‌شده', 'woo-telegram-bale-publisher');
            echo '<tr><td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '">' . esc_html(Admin::productLabel($pid, $vid)) . '</td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html($destLabel) . '</td></tr>';
        }
        echo '</tbody></table></div>';
        if (count($needs) > 50) {
            echo '<p class="description">' . esc_html(sprintf(
                /* translators: 1: shown rows, 2: total rows. */
                __('نمایش %1$d مورد از %2$d مورد.', 'woo-telegram-bale-publisher'),
                50,
                count($needs)
            )) . '</p>';
        }
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_apply_template_update">';
        echo '<input type="hidden" name="wctbp_template_token" value="' . esc_attr((string) $review['token']) . '">';
        Admin::nonceField('wctbp_apply_template_update');
        echo '<p><button class="button button-primary" type="submit">' . esc_html__('تأیید و به‌روزرسانی گروهی پیام‌ها', 'woo-telegram-bale-publisher') . '</button> ';
        echo '<a class="button" href="' . esc_url(Admin::pageUrl('wctbp-templates')) . '">' . esc_html__('انصراف (بدون تغییر پیام‌ها)', 'woo-telegram-bale-publisher') . '</a></p>';
        echo '</form></section>';
    }

    private static function renderTemplateResults(): void
    {
        $key = 'wctbp_template_results_' . get_current_user_id();
        $payload = get_transient($key);
        if (!is_array($payload) || empty($payload['results'])) {
            return;
        }
        delete_transient($key);
        $counts = is_array($payload['counts'] ?? null) ? $payload['counts'] : [];
        echo '<section class="wctbp-panel wctbp-bulk-results" id="wctbp-template-results" data-wctbp-template-results>';
        echo '<h2>' . esc_html__('نتیجه به‌روزرسانی گروهی قالب (به تفکیک محصول و کانال)', 'woo-telegram-bale-publisher') . '</h2>';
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
            echo '<tr><td data-label="' . esc_attr__('محصول / تنوع', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($row['product_label'] ?? '')) . '</td>';
            echo '<td data-label="' . esc_attr__('کانال', 'woo-telegram-bale-publisher') . '">' . esc_html((string) ($row['destination_label'] ?? '')) . '</td>';
            echo '<td data-label="' . esc_attr__('نتیجه', 'woo-telegram-bale-publisher') . '">' . wp_kses_post(Admin::badge($statusLabel, $tone)) . '</td>';
            echo '<td data-label="' . esc_attr__('پیام', 'woo-telegram-bale-publisher') . '"><small>' . esc_html((string) ($row['message'] ?? '')) . '</small></td></tr>';
        }
        echo '</tbody></table></div></section>';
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
        if (!empty($_GET['template_review'])) {
            self::renderTemplateReview();
        }
        if (!empty($_GET['template_results'])) {
            self::renderTemplateResults();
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
        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="templates-shared-settings" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('تنظیمات مشترک پیام ({cta})', 'woo-telegram-bale-publisher') . '</span></summary>';
        echo '<p class="wctbp-muted">' . esc_html__('در تلگرام و بله دکمه شیشه‌ای پشتیبانی می‌شود؛ مسیر اصلی خرید فقط دکمه است و لینک متنی تکراری اضافه نمی‌شود. اگر قالب یا کپشن شامل {link} باشد، همان یک لینک متنی کوتاه نمایش داده می‌شود و دکمه اضافه نمی‌شود.', 'woo-telegram-bale-publisher') . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="wctbp-form">';
        echo '<input type="hidden" name="action" value="wctbp_save_template_settings">';
        Admin::nonceField('wctbp_save_template_settings');
        echo '<p><label for="wctbp-cta">' . esc_html__('متن دعوت به خرید:', 'woo-telegram-bale-publisher') . '</label></p>';
        echo '<textarea id="wctbp-cta" name="cta" rows="3" class="large-text" maxlength="500">' . esc_textarea(Templates::ctaText()) . '</textarea>';
        echo '<p class="description">' . esc_html__('اگر خالی بماند، متن پیش‌فرض استفاده می‌شود. حداکثر ۵۰۰ کاراکتر.', 'woo-telegram-bale-publisher') . '</p>';
        submit_button(__('ذخیره متن دعوت', 'woo-telegram-bale-publisher'), 'secondary', 'submit', false);
        echo '</form></details>';
        echo '</div></div>';

        // Registered templates.
        echo '<details class="wctbp-panel wctbp-section" data-wctbp-section="templates-registered" open><summary class="wctbp-section-summary"><span class="wctbp-section-title">' . esc_html__('قالب‌های ثبت‌شده', 'woo-telegram-bale-publisher') . '</span> <span class="wctbp-count">' . esc_html((string) count($templates)) . '</span></summary>';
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
        echo '</details></div>';
    }
}
