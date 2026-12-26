<?php
/**
 * Product publication orchestration: preview, sync decisions, edit/resync/stop.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Publisher
{
    public const OPERATIONS = ['publish', 'edit', 'resync', 'unpublish', 'delete'];

    /**
     * Resolves the concrete WC_Product (simple product or variation).
     *
     * @return \WC_Product|null
     */
    public static function loadProduct(int $productId, int $variationId = 0)
    {
        if ($productId < 1) {
            return null;
        }
        $id = $variationId > 0 ? $variationId : $productId;
        $product = function_exists('wc_get_product') ? wc_get_product($id) : null;
        if (!$product instanceof \WC_Product) {
            return null;
        }
        if ($variationId > 0 && !$product->is_type('variation')) {
            return null;
        }
        if ($variationId > 0 && (int) $product->get_parent_id() !== $productId) {
            return null;
        }
        if (!$product->is_type('variation') && $product->is_type('variable')) {
            return null;
        }
        return $product;
    }

    /** @return array<string, mixed> */
    public static function destinationContext(object $destination): array
    {
        return [
            'id' => (int) $destination->id,
            'provider' => (string) $destination->provider,
            'label' => (string) $destination->label,
            'chat_id' => (string) $destination->chat_id,
            'is_active' => (int) $destination->is_active,
            'connection_status' => Destinations::connectionStatus($destination),
            'settings' => Destinations::settings($destination),
        ];
    }

    /**
     * Server-side render of the exact message for one destination.
     *
     * @return array<string, mixed>
     */
    public static function render(int $productId, int $variationId, int $destinationId, int $templateId = 0, ?string $templateBodyOverride = null): array
    {
        $destination = Destinations::get($destinationId);
        if (!$destination) {
            return ['ok' => false, 'error' => __('مقصد انتخاب‌شده پیدا نشد.', 'woo-telegram-bale-publisher'), 'text' => '', 'link' => '', 'fingerprint' => '', 'product_fingerprint' => ''];
        }
        $product = self::loadProduct($productId, $variationId);
        if (!$product) {
            return ['ok' => false, 'error' => __('محصول یا تنوع انتخاب‌شده پیدا نشد یا برای انتشار تکی معتبر نیست.', 'woo-telegram-bale-publisher'), 'text' => '', 'link' => '', 'fingerprint' => '', 'product_fingerprint' => ''];
        }
        $rendered = Templates::renderForProduct($product, self::destinationContext($destination), max(0, $templateId), '', false, $templateBodyOverride);
        if (empty($rendered['ok'])) {
            $rendered['fingerprint'] = '';
            if (!isset($rendered['link'])) {
                $rendered['link'] = '';
            }
            return $rendered;
        }
        $settings = Destinations::settings($destination);
        $saleFrom = $product->get_date_on_sale_from('edit');
        $saleTo = $product->get_date_on_sale_to('edit');
        $attributes = $product->is_type('variation') ? (array) $product->get_attributes() : [];
        $productData = [
            'id' => (int) $product->get_id(),
            'parent_id' => (int) $product->get_parent_id(),
            'type' => (string) $product->get_type(),
            'title' => (string) $product->get_name(),
            'short_description' => (string) $product->get_short_description(),
            'description' => (string) $product->get_description(),
            'regular_price' => (string) $product->get_regular_price(),
            'sale_price' => (string) $product->get_sale_price(),
            'price' => (string) $product->get_price(),
            'on_sale' => $product->is_on_sale(),
            'date_on_sale_from' => $saleFrom ? (int) $saleFrom->getTimestamp() : 0,
            'date_on_sale_to' => $saleTo ? (int) $saleTo->getTimestamp() : 0,
            'stock_status' => (string) $product->get_stock_status(),
            'in_stock' => $product->is_in_stock(),
            'stock_quantity' => $product->get_stock_quantity(),
            'status' => (string) $product->get_status(),
            'sku' => (string) $product->get_sku(),
            'permalink' => (string) $product->get_permalink(),
            'attributes' => $attributes,
        ];
        $rendered['fingerprint'] = self::fingerprint(
            (string) $destination->provider,
            (string) $rendered['mode'],
            (string) $rendered['media_identity'],
            (string) $rendered['text'],
            !empty($rendered['has_button']),
            [
                'button_url' => (string) ($rendered['button_url'] ?? ''),
                'button_supported' => !empty($rendered['button_supported']),
                'path' => (string) ($rendered['path'] ?? 'none'),
                'has_text_link' => !empty($rendered['has_text_link']),
                'visible_text' => (string) ($rendered['visible_text'] ?? ''),
                'link' => (string) ($rendered['link'] ?? ''),
                'template_id' => (int) ($rendered['template_id'] ?? 0),
                'template_slug' => (string) ($rendered['template_slug'] ?? ''),
                'template_body_hash' => (string) ($rendered['template_body_hash'] ?? ''),
                'template_source' => (string) ($rendered['template_source'] ?? ''),
                'out_of_stock_action' => (string) ($settings['out_of_stock_action'] ?? 'label'),
                'republish_on_media_change' => (int) ($settings['republish_on_media_change'] ?? 0),
                'non_publish_action' => (string) ($settings['non_publish_action'] ?? 'delete'),
                'product' => $productData,
            ]
        );
        // Product-only hash: changes to templates/destination settings must
        // never bypass the admin template-change confirmation flow through
        // periodic reconciliation.
        $rendered['product_fingerprint'] = hash('sha256', (string) wp_json_encode([
            'v' => 1,
            'mode' => (string) $rendered['mode'],
            'media' => (string) $rendered['media_identity'],
            'product' => $productData,
        ], JSON_UNESCAPED_UNICODE));
        return $rendered;
    }

    /**
     * Deterministic fingerprint including every output-affecting input:
     * product fields, final rendered text, final button URL/state, effective
     * template and effective destination settings. v=3 (sha256 hex, 64 chars).
     *
     * @param array<string, mixed> $extra
     */
    public static function fingerprint(string $provider, string $mode, string $mediaIdentity, string $text, bool $hasButton = false, array $extra = []): string
    {
        $payload = [
            'v' => 3,
            'provider' => $provider,
            'mode' => $mode,
            'media' => $mediaIdentity,
            'text' => $text,
            'visible_text' => (string) ($extra['visible_text'] ?? ''),
            'button' => $hasButton,
            'button_url' => (string) ($extra['button_url'] ?? ''),
            'button_supported' => !empty($extra['button_supported']),
            'path' => (string) ($extra['path'] ?? ''),
            'has_text_link' => !empty($extra['has_text_link']),
            'link' => (string) ($extra['link'] ?? ''),
            'template' => [
                'id' => (int) ($extra['template_id'] ?? 0),
                'slug' => (string) ($extra['template_slug'] ?? ''),
                'body_hash' => (string) ($extra['template_body_hash'] ?? ''),
                'source' => (string) ($extra['template_source'] ?? ''),
            ],
            'settings' => [
                'out_of_stock_action' => (string) ($extra['out_of_stock_action'] ?? ''),
                'republish_on_media_change' => (int) ($extra['republish_on_media_change'] ?? 0),
                'non_publish_action' => (string) ($extra['non_publish_action'] ?? ''),
            ],
            'product' => is_array($extra['product'] ?? null) ? $extra['product'] : [],
        ];
        return hash('sha256', (string) wp_json_encode($payload, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Whether the product (or the variation's parent product) is published in
     * WooCommerce. Non-publish statuses follow the destination status policy
     * and are never published automatically or manually.
     */
    public static function isPublishableStatus($product): bool
    {
        if (!$product instanceof \WC_Product) {
            return false;
        }
        $statusProduct = $product;
        if ($product->is_type('variation')) {
            $parent = function_exists('wc_get_product') ? wc_get_product((int) $product->get_parent_id()) : null;
            if ($parent instanceof \WC_Product) {
                $statusProduct = $parent;
            }
        }
        return (string) $statusProduct->get_status() === 'publish';
    }

    public static function productLink($product, string $provider): string
    {
        if (!$product instanceof \WC_Product) {
            return '';
        }
        $link = (string) $product->get_permalink();
        if ($link === '') {
            return '';
        }
        return (string) add_query_arg(
            ['utm_source' => 'wctbp_' . $provider, 'utm_medium' => 'channel'],
            $link
        );
    }

    /**
     * Synchronizes one product/variation to one destination, choosing publish,
     * edit, resync or skip based on the current remote state and fingerprint.
     *
     * @return array{ok:bool, queued?:bool, skipped?:bool, job_id?:int, operation?:string, reason?:string, error?:string}
     */
    public static function sync(
        int $productId,
        int $variationId,
        int $destinationId,
        string $reason = 'manual',
        int $templateId = 0,
        bool $manual = true
    ): array {
        $destination = Destinations::get($destinationId);
        if (!$destination) {
            return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if ((int) $destination->is_active !== 1) {
            return ['ok' => false, 'error' => __('مقصد غیرفعال است.', 'woo-telegram-bale-publisher')];
        }
        $product = self::loadProduct($productId, $variationId);
        if (!$product) {
            return ['ok' => false, 'error' => __('محصول پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if (!self::isPublishableStatus($product)) {
            return ['ok' => false, 'error' => __('فقط محصول یا تنوع با وضعیت «منتشرشده» قابل انتشار یا همگام‌سازی است؛ ابتدا وضعیت محصول را در ووکامرس منتشر کنید.', 'woo-telegram-bale-publisher')];
        }

        $settings = Destinations::settings($destination);
        $state = States::get($destinationId, $productId, $variationId);
        if ($state && (int) $state->paused === 1 && !$manual) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'paused'];
        }
        if ($state && in_array((string) $state->state, ['unknown', 'needs_review', 'needs_action'], true) && !$manual) {
            return ['ok' => true, 'skipped' => true, 'reason' => (string) $state->state];
        }
        if ($state && (string) $state->state === 'unknown') {
            return ['ok' => false, 'error' => __('وضعیت پیام این محصول نامشخص است؛ برای جلوگیری از ارسال تکراری، همگام‌سازی خودکار متوقف است. ابتدا کانال را بررسی و از «انتشار مجدد» با تأیید یا تطبیق دستی استفاده کنید.', 'woo-telegram-bale-publisher')];
        }

        $inStock = $product->is_in_stock();
        $action = (string) $settings['out_of_stock_action'];
        $hasRemote = $state && (string) $state->remote_message_id !== ''
            && !in_array((string) $state->state, ['unpublished'], true);

        if (!$inStock && $action === 'delete') {
            if ($hasRemote) {
                return self::unpublish($productId, $variationId, $destinationId, true, false, $reason);
            }
            // Nothing on the channel yet: remember nothing was sent.
            if ($state && (string) $state->state !== 'unpublished' && (int) $state->paused === 1) {
                States::upsert($destinationId, $productId, $variationId, [
                    'state' => 'unpublished',
                    'last_error' => null,
                ]);
            }
            return ['ok' => true, 'skipped' => true, 'reason' => 'out_of_stock_not_published'];
        }
        if (!$inStock && $action === 'keep' && $hasRemote && (string) $state->state === 'published') {
            return ['ok' => true, 'skipped' => true, 'reason' => 'kept_out_of_stock'];
        }

        $rendered = self::render($productId, $variationId, $destinationId, $templateId);
        if (empty($rendered['ok'])) {
            $error = (string) ($rendered['error'] ?? __('رندر پیام ناموفق بود.', 'woo-telegram-bale-publisher'));
            if ($state && (string) $state->remote_message_id !== '' && (string) $state->state === 'published') {
                States::upsert($destinationId, $productId, $variationId, [
                    'state' => 'needs_review',
                    'last_error' => Crypto::redact($error),
                ]);
            } else {
                States::upsert($destinationId, $productId, $variationId, [
                    'state' => 'failed',
                    'last_error' => Crypto::redact($error),
                ]);
            }
            Events::log('sync_blocked', 'error', $error, [
                'destination_id' => $destinationId,
                'product_id' => $productId,
                'variation_id' => $variationId,
            ]);
            return ['ok' => false, 'error' => $error];
        }

        $mode = (string) $rendered['mode'];
        $mediaIdentity = (string) $rendered['media_identity'];
        $fingerprint = (string) $rendered['fingerprint'];

        $operation = 'publish';
        if ($hasRemote) {
            $mediaChanged = (string) $state->remote_kind !== $mode
                || (string) $state->remote_media_identity !== $mediaIdentity;
            if ($mediaChanged) {
                // Media-change jobs are handled by deliverJob according to
                // the per-destination republish policy / edit_media support.
                $operation = 'edit';
            } elseif ((string) $state->state === 'published' && (string) $state->last_fingerprint === $fingerprint) {
                return ['ok' => true, 'skipped' => true, 'reason' => 'already_synced'];
            } else {
                $operation = 'edit';
            }
        }

        $dedupeKey = 'dest:' . $destinationId . ':prod:' . $productId . ':var:' . $variationId;
        if ($operation === 'publish' && (!$state || (string) $state->state !== 'published')) {
            States::upsert($destinationId, $productId, $variationId, [
                'state' => 'pending',
                'last_error' => null,
            ]);
        }

        $snapshot = [
            'mode' => $mode,
            'media_identity' => $mediaIdentity,
            'fingerprint' => $fingerprint,
            'price' => (float) $rendered['price'],
            'in_stock' => $inStock,
            'reason' => $reason,
            'text' => (string) $rendered['text'],
            'visible_text' => (string) ($rendered['visible_text'] ?? ''),
            'warnings' => array_values(array_map('strval', (array) ($rendered['warnings'] ?? []))),
            'template_id' => $templateId,
            'restore_on_stock' => false,
        ];
        $jobId = Queue::enqueue(
            $destinationId,
            $productId,
            $variationId,
            $operation,
            $snapshot,
            $templateId,
            $manual ? '' : $dedupeKey,
            $manual
        );
        if ($jobId < 1) {
            return ['ok' => false, 'error' => __('ساخت کار صف ناموفق بود.', 'woo-telegram-bale-publisher')];
        }
        $operationLabel = match ($operation) {
            'publish' => __('انتشار', 'woo-telegram-bale-publisher'),
            'edit' => __('ویرایش پیام', 'woo-telegram-bale-publisher'),
            'resync' => __('انتشار مجدد', 'woo-telegram-bale-publisher'),
            default => $operation,
        };
        /* translators: %s: operation label (publish/edit/resync). */
        Events::log('sync_queued', 'info', sprintf(__('کار «%s» برای محصول در صف قرار گرفت.', 'woo-telegram-bale-publisher'), $operationLabel), [
            'destination_id' => $destinationId,
            'job_id' => $jobId,
            'product_id' => $productId,
            'variation_id' => $variationId,
        ]);
        return ['ok' => true, 'queued' => true, 'job_id' => $jobId, 'operation' => $operation];
    }

    /**
     * Explicit republish: deletes the known remote message and sends a fresh one.
     *
     * @return array{ok:bool, queued?:bool, job_id?:int, error?:string}
     */
    public static function resync(int $productId, int $variationId, int $destinationId, int $templateId = 0): array
    {
        $destination = Destinations::get($destinationId);
        if (!$destination || (int) $destination->is_active !== 1) {
            return ['ok' => false, 'error' => __('مقصد فعال پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        $resyncProduct = self::loadProduct($productId, $variationId);
        if ($resyncProduct && !self::isPublishableStatus($resyncProduct)) {
            return ['ok' => false, 'error' => __('فقط محصول یا تنوع با وضعیت «منتشرشده» قابل انتشار مجدد است؛ ابتدا وضعیت محصول را در ووکامرس منتشر کنید.', 'woo-telegram-bale-publisher')];
        }
        $rendered = self::render($productId, $variationId, $destinationId, $templateId);
        if (empty($rendered['ok'])) {
            return ['ok' => false, 'error' => (string) ($rendered['error'] ?? __('رندر پیام ناموفق بود.', 'woo-telegram-bale-publisher'))];
        }
        $snapshot = [
            'mode' => (string) $rendered['mode'],
            'media_identity' => (string) $rendered['media_identity'],
            'fingerprint' => (string) $rendered['fingerprint'],
            'price' => (float) $rendered['price'],
            'in_stock' => true,
            'reason' => 'manual_resync',
            'text' => (string) $rendered['text'],
            'visible_text' => (string) ($rendered['visible_text'] ?? ''),
            'warnings' => array_values(array_map('strval', (array) ($rendered['warnings'] ?? []))),
            'template_id' => $templateId,
            'restore_on_stock' => false,
        ];
        $jobId = Queue::enqueue($destinationId, $productId, $variationId, 'resync', $snapshot, $templateId, '', true);
        if ($jobId < 1) {
            return ['ok' => false, 'error' => __('ساخت کار صف ناموفق بود.', 'woo-telegram-bale-publisher')];
        }
        Events::log('resync_queued', 'info', 'انتشار مجدد در صف قرار گرفت.', [
            'destination_id' => $destinationId,
            'job_id' => $jobId,
            'product_id' => $productId,
            'variation_id' => $variationId,
        ]);
        return ['ok' => true, 'queued' => true, 'job_id' => $jobId];
    }

    /**
     * Stops publication on one destination. With $pause=false this is used for
     * automatic out-of-stock removal (restores on stock).
     *
     * @return array{ok:bool, queued?:bool, skipped?:bool, job_id?:int, error?:string}
     */
    public static function unpublish(
        int $productId,
        int $variationId,
        int $destinationId,
        bool $restoreOnStock = false,
        bool $pause = true,
        string $reason = 'manual_unpublish'
    ): array {
        $destination = Destinations::get($destinationId);
        if (!$destination) {
            return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        $state = States::get($destinationId, $productId, $variationId);
        if ($pause) {
            States::setPaused($destinationId, $productId, $variationId, true);
        }
        $remoteId = $state ? (string) $state->remote_message_id : '';
        if ($remoteId === '') {
            if ($state && in_array((string) $state->state, ['unknown', 'needs_review', 'needs_action'], true)) {
                $message = __('شناسه پیام راه دور نامشخص است؛ حذف خودکار ممکن نیست. کانال را دستی بررسی کنید.', 'woo-telegram-bale-publisher');
                States::upsert($destinationId, $productId, $variationId, ['last_error' => $message]);
                Events::log('unpublish_blocked', 'warning', $message, [
                    'destination_id' => $destinationId,
                    'product_id' => $productId,
                    'variation_id' => $variationId,
                ]);
                return ['ok' => false, 'error' => $message];
            }
            if ($state) {
                States::upsert($destinationId, $productId, $variationId, [
                    'state' => 'unpublished',
                    'last_error' => null,
                    'restore_on_stock' => $pause ? 0 : 1,
                ]);
            }
            Events::log('unpublish_skipped', 'info', 'پیام راه دوری برای حذف وجود نداشت.', [
                'destination_id' => $destinationId,
                'product_id' => $productId,
                'variation_id' => $variationId,
            ]);
            return ['ok' => true, 'skipped' => true, 'reason' => 'no_remote_message'];
        }
        $existingJobId = self::activeUnpublishJobId($destinationId, $productId, $variationId);
        if ($existingJobId > 0) {
            return ['ok' => true, 'queued' => true, 'job_id' => $existingJobId];
        }
        if ($pause) {
            States::setPaused($destinationId, $productId, $variationId, true);
        }
        $snapshot = [
            'restore_on_stock' => $restoreOnStock,
            'reason' => $reason,
            'remote_message_id' => $remoteId,
        ];
        $jobId = Queue::enqueue($destinationId, $productId, $variationId, 'unpublish', $snapshot, 0, '', true);
        if ($jobId < 1) {
            return ['ok' => false, 'error' => __('ساخت کار صف ناموفق بود.', 'woo-telegram-bale-publisher')];
        }
        Events::log('unpublish_queued', 'info', 'توقف انتشار در صف قرار گرفت.', [
            'destination_id' => $destinationId,
            'job_id' => $jobId,
            'product_id' => $productId,
            'variation_id' => $variationId,
        ]);
        return ['ok' => true, 'queued' => true, 'job_id' => $jobId];
    }

    private static function activeUnpublishJobId(int $destinationId, int $productId, int $variationId): int
    {
        global $wpdb;
        $table = Plugin::table('jobs');
        return (int) $wpdb->get_var($wpdb->prepare(
            "SELECT id FROM {$table}
             WHERE destination_id = %d AND product_id = %d AND variation_id = %d
               AND operation = 'unpublish' AND status IN ('pending','running')
             ORDER BY id ASC LIMIT 1",
            $destinationId,
            $productId,
            $variationId
        ));
    }

    /**
     * Safe WooCommerce product status policy for non-publish statuses
     * (draft/private/pending/trash). Each destination independently either
     * deletes the prior message and pauses automatic sync (default) or keeps
     * the existing message while pausing automatic sync. Restoring a product
     * to publish never auto-republishes; an explicit manual action is needed.
     *
     * @param int[] $children
     */
    public static function handleStatusChange(int $productId, int $variationId, string $status, array $children = []): void
    {
        if ($productId < 1) {
            return;
        }
        $status = sanitize_key($status);
        if ($status === '' || $status === 'publish') {
            return;
        }
        $pairs = [[$productId, $variationId]];
        if ($variationId === 0 && $children) {
            foreach (array_slice(array_map('intval', $children), 0, 200) as $childId) {
                if ($childId > 0) {
                    $pairs[] = [$productId, $childId];
                }
            }
        }
        foreach (Destinations::all(false) as $destination) {
            $destinationId = (int) $destination->id;
            $settings = Destinations::settings($destination);
            $action = (string) ($settings['non_publish_action'] ?? 'delete');
            foreach ($pairs as [$pid, $vid]) {
                $state = States::get($destinationId, $pid, $vid);
                if (!$state) {
                    continue;
                }
                $context = [
                    'destination_id' => $destinationId,
                    'product_id' => $pid,
                    'variation_id' => $vid,
                    'status' => $status,
                    'policy' => $action,
                ];
                if ($action === 'keep') {
                    if ((int) $state->paused !== 1) {
                        States::setPaused($destinationId, $pid, $vid, true);
                        /* translators: 1: product ID, 2: new WooCommerce status. */
                        Events::log('product_status_kept', 'warning', sprintf(__('محصول #%1$d به وضعیت «%2$s» رفت؛ سیاست کانال «نگه‌داشتن پیام» است: پیام قبلی حفظ و همگام‌سازی خودکار متوقف شد.', 'woo-telegram-bale-publisher'), $pid, $status), $context);
                    }
                    continue;
                }
                $hasRemote = (string) $state->remote_message_id !== '';
                if ($hasRemote) {
                    if ((string) $state->state !== 'unpublished' || (int) $state->paused !== 1) {
                        States::setPaused($destinationId, $pid, $vid, true);
                        self::unpublish($pid, $vid, $destinationId, false, true, 'status_' . $status);
                        /* translators: 1: product ID, 2: new WooCommerce status. */
                        Events::log('product_status_unpublished', 'warning', sprintf(__('محصول #%1$d به وضعیت «%2$s» رفت؛ حذف پیام قبلی در صف قرار گرفت و انتشار خودکار متوقف شد.', 'woo-telegram-bale-publisher'), $pid, $status), $context);
                    }
                } else {
                    if ((string) $state->state !== 'unpublished' || (int) $state->paused !== 1) {
                        States::upsert($destinationId, $pid, $vid, [
                            'state' => 'unpublished',
                            'remote_message_id' => '',
                            'remote_kind' => '',
                            'remote_media_identity' => '',
                            'last_fingerprint' => '',
                            'previous_remote_message_id' => '',
                            'previous_operation_id' => '',
                            'needs_action_reason' => '',
                            'last_error' => null,
                            'paused' => 1,
                            'restore_on_stock' => 0,
                            'last_synced_at' => Plugin::nowUtc(),
                        ]);
                        /* translators: 1: product ID, 2: new WooCommerce status. */
                        Events::log('product_status_unpublished', 'info', sprintf(__('محصول #%1$d به وضعیت «%2$s» رفت؛ پیام راه دوری وجود نداشت و همگام‌سازی خودکار متوقف شد.', 'woo-telegram-bale-publisher'), $pid, $status), $context);
                    }
                }
            }
        }
    }

    /**
     * Automatic synchronization for one product/variation across destinations.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function syncProduct(int $productId, int $variationId = 0, bool $isNew = false): array
    {
        $results = [];
        $destinations = Destinations::all(true);
        if (!$destinations) {
            return $results;
        }
        $product = self::loadProduct($productId, $variationId);
        if (!$product) {
            return $results;
        }
        foreach ($destinations as $destination) {
            $destinationId = (int) $destination->id;
            $state = States::get($destinationId, $productId, $variationId);
            if ($state && (int) $state->paused === 1) {
                $destSettings = Destinations::settings($destination);
                if ((int) $state->restore_on_stock === 1 && $product->is_in_stock() && (string) $destSettings['out_of_stock_action'] === 'delete') {
                    States::upsert($destinationId, $productId, $variationId, ['paused' => 0, 'restore_on_stock' => 0]);
                    $state = States::get($destinationId, $productId, $variationId);
                } else {
                    continue;
                }
            }
            $autoNew = (int) $destination->auto_publish_new === 1;
            if (!$state && !($isNew && $autoNew)) {
                continue;
            }
            $results[$destinationId] = self::sync(
                $productId,
                $variationId,
                $destinationId,
                $isNew ? 'new_product' : 'product_change',
                0,
                false
            );
        }
        return $results;
    }

    /**
     * Synchronizes every variation of a variable product that already has state
     * or qualifies for auto-publish of new products.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function syncVariableChildren(int $parentId, bool $isNew = false): array
    {
        $parent = function_exists('wc_get_product') ? wc_get_product($parentId) : null;
        if (!$parent instanceof \WC_Product || !$parent->is_type('variable')) {
            return [];
        }
        $results = [];
        foreach ((array) $parent->get_children() as $childId) {
            $childId = (int) $childId;
            if ($childId > 0) {
                $results[$childId] = self::syncProduct($parentId, $childId, $isNew);
            }
        }
        return $results;
    }

    /**
     * Unpublishes a product/variation from all destinations where a remote
     * message exists (used on trash/delete).
     */
    public static function unpublishProduct(int $productId, int $variationId = 0, bool $pause = true): void
    {
        if ($productId < 1) {
            return;
        }
        foreach (Destinations::all(false) as $destination) {
            $state = States::get((int) $destination->id, $productId, $variationId);
            if (!$state || (string) $state->remote_message_id === '') {
                continue;
            }
            self::unpublish($productId, $variationId, (int) $destination->id, false, $pause, 'product_removed');
        }
    }

    /**
     * Executes a claimed job against the provider API. Called by Queue only.
     * Never throws; returns a normalized result with an optional state patch.
     *
     * @param object $job
     * @return array<string, mixed>
     */
    public static function deliverJob(object $job): array
    {
        $destinationId = (int) $job->destination_id;
        $productId = (int) $job->product_id;
        $variationId = (int) $job->variation_id;
        $operation = (string) $job->operation;
        $snapshot = json_decode((string) ($job->snapshot_json ?? ''), true);
        $snapshot = is_array($snapshot) ? $snapshot : [];

        $destination = Destinations::get($destinationId);
        if (!$destination) {
            return self::failure('destination_missing', __('مقصد حذف شده است.', 'woo-telegram-bale-publisher'), true);
        }
        $providerKey = (string) $destination->provider;
        $provider = Providers::get($providerKey);
        if (!$provider) {
            return self::failure('provider_unknown', __('پیام‌رسان مقصد پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher'), true);
        }
        // Bind the destination's Telegram route (direct / customer Worker /
        // WordPress HTTP proxy) to every request made for this delivery.
        // Bale stays on its direct API.
        $provider = $provider->forDestination($destination);
        if ($operation === 'delete') {
            $operation = 'unpublish';
        }
        if ($operation === 'unpublish') {
            return self::deliverUnpublish($job, $destination, $provider, $snapshot);
        }
        if ((int) $destination->is_active !== 1) {
            return self::failure('destination_inactive', __('مقصد غیرفعال است؛ ارسال انجام نشد.', 'woo-telegram-bale-publisher'), true, true);
        }
        if (!in_array($operation, ['publish', 'edit', 'resync'], true)) {
            return self::failure('operation_unknown', __('عملیات صف ناشناخته است.', 'woo-telegram-bale-publisher'), true);
        }

        $product = self::loadProduct($productId, $variationId);
        if (!$product) {
            return self::failure('product_missing', __('محصول یا تنوع حذف شده است.', 'woo-telegram-bale-publisher'), true);
        }
        $state = States::get($destinationId, $productId, $variationId);

        // Never publish/edit a product (or a variation whose parent) left the
        // publish status while the job was waiting in the queue. Returned
        // success avoids pointless retries; the status-change handler or the
        // reconciler owns any required remote cleanup.
        $statusProduct = $product;
        if ($variationId > 0 && $product->is_type('variation')) {
            $parent = function_exists('wc_get_product') ? wc_get_product((int) $product->get_parent_id()) : null;
            if ($parent instanceof \WC_Product) {
                $statusProduct = $parent;
            }
        }
        if ((string) $statusProduct->get_status() !== 'publish') {
            $patch = [];
            if ($state) {
                $hasRemote = (string) $state->remote_message_id !== '';
                $patch = self::preserveStatePatch($state, $hasRemote ? (string) $state->state : 'unpublished');
                $patch['paused'] = 1;
                if (!$hasRemote) {
                    $patch['previous_remote_message_id'] = '';
                    $patch['previous_operation_id'] = '';
                    $patch['needs_action_reason'] = '';
                    $patch['restore_on_stock'] = 0;
                    $patch['last_error'] = null;
                    $patch['last_synced_at'] = Plugin::nowUtc();
                }
            }
            return [
                'ok' => true,
                'result_code' => 'skipped_non_publish',
                'state_patch' => $patch,
            ];
        }
        $token = Destinations::token($destinationId);
        if ($token === '') {
            $message = __('توکن مقصد در دسترس نیست یا قابل رمزگشایی نیست؛ توکن را دوباره وارد و تست کنید.', 'woo-telegram-bale-publisher');
            Destinations::markNeedsReconnect($destinationId, $message);
            return self::failure(
                'token_unavailable',
                $message,
                true,
                false,
                self::preserveStatePatch($state, 'failed')
            );
        }

        $templateId = (int) $job->template_id;
        $settings = Destinations::settings($destination);
        $inStock = $product->is_in_stock();
        $outAction = (string) $settings['out_of_stock_action'];

        $rendered = self::render($productId, $variationId, $destinationId, $templateId);
        if (empty($rendered['ok'])) {
            $error = Crypto::redact((string) ($rendered['error'] ?? __('رندر پیام ناموفق بود.', 'woo-telegram-bale-publisher')), $token);
            $statePatch = self::preserveStatePatch($state, ($state && (string) $state->remote_message_id !== '') ? 'needs_review' : 'failed');
            $statePatch['last_error'] = $error;
            return self::failure('render_failed', $error, true, false, $statePatch);
        }

        $mode = (string) $rendered['mode'];
        $mediaIdentity = (string) $rendered['media_identity'];
        $fingerprint = (string) $rendered['fingerprint'];
        $productFingerprint = (string) ($rendered['product_fingerprint'] ?? '');
        $text = (string) $rendered['text'];
        $warnings = array_values(array_map('strval', (array) ($rendered['warnings'] ?? [])));
        if ($warnings) {
            Events::log('render_warning', 'warning', implode(' | ', $warnings), [
                'destination_id' => $destinationId,
                'job_id' => (int) ($job->id ?? 0),
                'product_id' => $productId,
                'variation_id' => $variationId,
            ]);
        }
        $buttonUrl = (string) ($rendered['button_url'] ?? '');
        $fallbackText = '';
        if ($buttonUrl !== '') {
            $fallbackRender = Templates::renderForProduct($product, self::destinationContext($destination), $templateId, '', true);
            if (!empty($fallbackRender['ok'])) {
                $fallbackText = (string) $fallbackRender['text'];
            }
        }
        $remoteId = $state ? (string) $state->remote_message_id : '';
        $remoteKind = $state ? (string) $state->remote_kind : '';
        $remoteMedia = $state ? (string) $state->remote_media_identity : '';
        $stateName = $state ? (string) $state->state : '';

        if (!$inStock && $outAction === 'keep' && $remoteId !== '' && $stateName === 'published') {
            return [
                'ok' => true,
                'result_code' => 'kept_out_of_stock',
                'state_patch' => [],
            ];
        }

        // Automatic out-of-stock removal if runtime state changed after queueing.
        if (!$inStock && $outAction === 'delete') {
            if ($remoteId !== '') {
                $deleted = self::deleteRemote($provider, $token, (string) $destination->chat_id, $remoteId, $state, $snapshot, true);
                return $deleted;
            }
            $statePatch = self::baseStatePatch('unpublished', $state);
            $statePatch['restore_on_stock'] = 1;
            $statePatch['paused'] = 0;
            $statePatch['last_error'] = null;
            $statePatch['last_synced_at'] = Plugin::nowUtc();
            return ['ok' => true, 'result_code' => 'out_of_stock_not_published', 'state_patch' => $statePatch];
        }

        $sameMedia = $remoteId !== '' && $remoteKind === $mode && $remoteMedia === $mediaIdentity;
        $policyRepublish = !empty($settings['republish_on_media_change']);
        $mediaChanged = $remoteId !== '' && !$sameMedia;
        $jobId = (int) ($job->id ?? 0);
        $operationId = (string) ($job->operation_id ?? '');

        if ($remoteId !== '') {
            if ($operation === 'resync' || ($mediaChanged && $policyRepublish)) {
                return self::deliverRepublish(
                    $provider,
                    $token,
                    $destination,
                    $job,
                    $state,
                    $rendered,
                    $mode,
                    $mediaIdentity,
                    $fingerprint,
                    $text,
                    $buttonUrl,
                    $fallbackText
                );
            }
            if ($mediaChanged) {
                if ($remoteKind === $mode && in_array($mode, ['photo', 'video'], true) && $provider->supports('edit_media')) {
                    $edit = $provider->editMedia(
                        $token,
                        (string) $destination->chat_id,
                        $remoteId,
                        $mode,
                        $text,
                        $buttonUrl,
                        self::providerPhotoFile(Provider::MEDIA_PHOTO, $mode, $rendered),
                        self::providerMedia(Provider::MEDIA_PHOTO, $mode, $rendered),
                        self::providerMedia(Provider::MEDIA_VIDEO, $mode, $rendered),
                        $fallbackText
                    );
                    return self::handleEditResult(
                        $edit,
                        $state,
                        $token,
                        $mode,
                        $mediaIdentity,
                        $fingerprint,
                        'edit_media',
                        $destinationId,
                        $productId,
                        $variationId,
                        $operationId,
                        $jobId,
                        $productFingerprint
                    );
                }
                $message = $provider->supports('edit_media')
                    ? __('نوع یا حالت رسانه پیام با رسانه فعلی محصول متفاوت است و ویرایش درجا ممکن نیست. پیام قبلی حفظ شد؛ برای ارسال پیام تازه، سیاست «انتشار مجدد با تغییر تصویر» را فعال کنید یا از انتشار مجدد با تأیید استفاده کنید.', 'woo-telegram-bale-publisher')
                    : __('این پیام‌رسان ویرایش رسانه پیام موجود (editMessageMedia) را پشتیبانی نمی‌کند. پیام قبلی حفظ شد؛ برای جایگزینی، سیاست «انتشار مجدد با تغییر تصویر» را فعال کنید یا از انتشار مجدد با تأیید استفاده کنید.', 'woo-telegram-bale-publisher');
                return self::needsActionResult(
                    'media_change_unsupported',
                    $message,
                    $state,
                    $token,
                    $destinationId,
                    $productId,
                    $variationId,
                    $jobId,
                    $operationId,
                    'media_change_requires_republish'
                );
            }
            if ($stateName === 'published' && (string) $state->last_fingerprint === $fingerprint && $operation !== 'resync') {
                return ['ok' => true, 'result_code' => 'already_synced', 'state_patch' => []];
            }
            $edit = $provider->edit(
                $token,
                (string) $destination->chat_id,
                $remoteId,
                $remoteKind,
                $mode,
                $text,
                $buttonUrl,
                $fallbackText
            );
            return self::handleEditResult(
                $edit,
                $state,
                $token,
                $remoteKind,
                $mediaIdentity,
                $fingerprint,
                'edit',
                $destinationId,
                $productId,
                $variationId,
                $operationId,
                $jobId,
                $productFingerprint
            );
        }

        // No known remote message: send a new one.
        $send = $provider->send($token, (string) $destination->chat_id, $mode, [
            'chat_id' => (string) $destination->chat_id,
            'text' => $text,
            'button_url' => $buttonUrl,
            'fallback_text' => $fallbackText,
            'photo_url' => self::providerMedia(Provider::MEDIA_PHOTO, $mode, $rendered),
            'photo_file' => self::providerPhotoFile(Provider::MEDIA_PHOTO, $mode, $rendered),
            'video_url' => self::providerMedia(Provider::MEDIA_VIDEO, $mode, $rendered),
        ]);
        return self::classifySend($send, $state, [], $mode, $mediaIdentity, $fingerprint, $token, 'sent', $productFingerprint);
    }

    /**
     * Handles a definitive/ambiguous/retryable in-place edit or media edit.
     *
     * @param array<string, mixed> $edit
     * @return array<string, mixed>
     */
    private static function handleEditResult(
        array $edit,
        ?object $state,
        string $token,
        string $remoteKind,
        string $mediaIdentity,
        string $fingerprint,
        string $verb,
        int $destinationId,
        int $productId,
        int $variationId,
        string $operationId,
        int $jobId,
        string $productFingerprint = ''
    ): array {
        $remoteId = $state ? (string) $state->remote_message_id : '';
        if (!empty($edit['ok'])) {
            $patch = self::baseStatePatch('published', $state);
            $patch['remote_message_id'] = (string) ($edit['external_id'] ?? $remoteId);
            $patch['remote_kind'] = $remoteKind;
            $patch['remote_media_identity'] = $mediaIdentity;
            $patch['last_fingerprint'] = $fingerprint;
            if ($productFingerprint !== '') {
                $patch['product_fingerprint'] = $productFingerprint;
            }
            $patch['last_error'] = null;
            $patch['last_synced_at'] = Plugin::nowUtc();
            $patch['restore_on_stock'] = 0;
            $patch['needs_action_reason'] = '';
            $code = (string) ($edit['result_code'] ?? '');
            if ($verb === 'edit_media' && ($code === '' || $code === 'ok')) {
                $code = 'edited_media';
            } elseif ($code === '') {
                $code = 'edited';
            }
            if (!empty($edit['button_fallback'])) {
                $code = 'button_fallback';
            }
            return [
                'ok' => true,
                'result_code' => $code,
                'external_id' => (string) ($edit['external_id'] ?? $remoteId),
                'remote_kind' => $remoteKind,
                'media_identity' => $mediaIdentity,
                'fingerprint' => $fingerprint,
                'after_action' => $verb,
                'operation_id' => $operationId,
                'state_patch' => $patch,
            ];
        }
        $error = Crypto::redact((string) ($edit['error'] ?? __('ویرایش پیام توسط API رد شد.', 'woo-telegram-bale-publisher')), $token);
        if (!empty($edit['ambiguous'])) {
            $patch = self::preserveStatePatch($state, 'unknown');
            $patch['last_error'] = $error;
            $patch['needs_action_reason'] = 'edit_ambiguous';
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'result_code' => (string) ($edit['result_code'] ?? 'ambiguous_edit'),
                'error' => $error,
                'operation_id' => $operationId,
                'state_patch' => $patch,
            ];
        }
        if (!empty($edit['retryable'])) {
            return [
                'ok' => false,
                'ambiguous' => false,
                'retryable' => true,
                'definitive' => true,
                'result_code' => (string) ($edit['result_code'] ?? 'rate_limited'),
                'error' => $error,
                'retry_after' => (int) ($edit['retry_after'] ?? 0),
                'operation_id' => $operationId,
                'state_patch' => [],
            ];
        }
        return self::needsActionResult(
            (string) ($edit['result_code'] ?? 'edit_failed'),
            $error,
            $state,
            $token,
            $destinationId,
            $productId,
            $variationId,
            $jobId,
            $operationId,
            $verb === 'edit_media' ? 'media_edit_rejected' : 'edit_rejected'
        );
    }

    /**
     * Records a needs_action state: the old remote message is preserved,
     * no new message is sent/deleted, automatic sync stops, and the admin is
     * notified through the event log/dashboard hook. Manual retry is allowed.
     *
     * @return array<string, mixed>
     */
    private static function needsActionResult(
        string $code,
        string $error,
        ?object $state,
        string $token,
        int $destinationId,
        int $productId,
        int $variationId,
        int $jobId,
        string $operationId,
        string $reason
    ): array {
        $error = Crypto::redact($error, $token);
        $patch = self::preserveStatePatch($state, 'needs_action');
        $patch['last_error'] = $error;
        $patch['needs_action_reason'] = $reason;
        // Queue::applyResult() logs job_needs_action and fires
        // wctbp_needs_action exactly once for this result; firing here too
        // would double-notify admins.
        return [
            'ok' => false,
            'ambiguous' => false,
            'retryable' => false,
            'definitive' => true,
            'needs_action' => true,
            'result_code' => $code,
            'error' => $error,
            'operation_id' => $operationId,
            'state_patch' => $patch,
        ];
    }

    /**
     * Send-new-first-then-delete-old flow for explicit resync and media-change
     * republish policy. Never deletes the old message before the new one is
     * confirmed. If deleting the old message fails, both remote IDs are
     * recorded and the admin is notified; the send is never auto-retried.
     *
     * @param array<string, mixed> $rendered
     * @return array<string, mixed>
     */
    private static function deliverRepublish(
        Provider $provider,
        string $token,
        object $destination,
        object $job,
        ?object $state,
        array $rendered,
        string $mode,
        string $mediaIdentity,
        string $fingerprint,
        string $text,
        string $buttonUrl,
        string $fallbackText
    ): array {
        $destinationId = (int) $destination->id;
        $productId = (int) $job->product_id;
        $variationId = (int) $job->variation_id;
        $jobId = (int) ($job->id ?? 0);
        $operationId = (string) ($job->operation_id ?? '');
        $oldId = $state ? (string) $state->remote_message_id : '';

        $send = $provider->send($token, (string) $destination->chat_id, $mode, [
            'chat_id' => (string) $destination->chat_id,
            'text' => $text,
            'button_url' => $buttonUrl,
            'fallback_text' => $fallbackText,
            'photo_url' => self::providerMedia(Provider::MEDIA_PHOTO, $mode, $rendered),
            'photo_file' => self::providerPhotoFile(Provider::MEDIA_PHOTO, $mode, $rendered),
            'video_url' => self::providerMedia(Provider::MEDIA_VIDEO, $mode, $rendered),
        ]);
        if (empty($send['ok'])) {
            $error = Crypto::redact((string) ($send['error'] ?? __('ارسال پیام تازه ناموفق بود.', 'woo-telegram-bale-publisher')), $token);
            if (!empty($send['ambiguous'])) {
                $patch = self::preserveStatePatch($state, 'unknown');
                $patch['last_error'] = $error;
                $patch['needs_action_reason'] = 'republish_send_ambiguous';
                return [
                    'ok' => false,
                    'ambiguous' => true,
                    'retryable' => false,
                    'definitive' => false,
                    'result_code' => (string) ($send['result_code'] ?? 'ambiguous_send'),
                    'error' => $error,
                    'operation_id' => $operationId,
                    'state_patch' => $patch,
                ];
            }
            if (!empty($send['retryable'])) {
                $patch = self::preserveStatePatch($state, $state ? (string) $state->state : 'pending');
                $patch['last_error'] = $error;
                return [
                    'ok' => false,
                    'ambiguous' => false,
                    'retryable' => true,
                    'definitive' => true,
                    'result_code' => (string) ($send['result_code'] ?? 'rate_limited'),
                    'error' => $error,
                    'retry_after' => (int) ($send['retry_after'] ?? 0),
                    'operation_id' => $operationId,
                    'state_patch' => $patch,
                ];
            }
            return self::needsActionResult(
                (string) ($send['result_code'] ?? 'send_rejected'),
                $error,
                $state,
                $token,
                $destinationId,
                $productId,
                $variationId,
                $jobId,
                $operationId,
                'republish_send_rejected'
            );
        }

        $newId = (string) ($send['external_id'] ?? '');
        if ($newId === '') {
            $error = __('پیام تازه ارسال شد اما شناسه پیام از پاسخ API دریافت نشد؛ برای جلوگیری از ارسال تکراری اقدام خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher');
            $patch = self::preserveStatePatch($state, 'unknown');
            $patch['last_error'] = $error;
            $patch['needs_action_reason'] = 'republish_missing_new_id';
            Events::log('needs_action', 'error', $error, [
                'destination_id' => $destinationId,
                'job_id' => $jobId,
                'product_id' => $productId,
                'variation_id' => $variationId,
                'operation_id' => $operationId,
            ]);
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'result_code' => 'republish_missing_id',
                'error' => $error,
                'operation_id' => $operationId,
                'state_patch' => $patch,
            ];
        }

        $delete = $provider->delete($token, (string) $destination->chat_id, $oldId);
        $deleteOk = !empty($delete['ok']);
        $deleteError = $deleteOk ? '' : Crypto::redact((string) ($delete['error'] ?? __('حذف پیام قبلی ناموفق بود.', 'woo-telegram-bale-publisher')), $token);

        $patch = self::baseStatePatch('published', $state);
        $patch['remote_message_id'] = $newId;
        $patch['remote_kind'] = $mode;
        $patch['remote_media_identity'] = $mediaIdentity;
        $patch['last_fingerprint'] = $fingerprint;
        $patch['product_fingerprint'] = (string) ($rendered['product_fingerprint'] ?? '');
        $patch['last_synced_at'] = Plugin::nowUtc();
        $patch['restore_on_stock'] = 0;

        if ($deleteOk) {
            $patch['last_error'] = null;
            $patch['previous_remote_message_id'] = '';
            $patch['previous_operation_id'] = '';
            $patch['needs_action_reason'] = '';
            return [
                'ok' => true,
                'result_code' => 'resent',
                'external_id' => $newId,
                'remote_kind' => $mode,
                'media_identity' => $mediaIdentity,
                'fingerprint' => $fingerprint,
                'after_action' => 'resend_then_delete',
                'operation_id' => $operationId,
                'state_patch' => $patch,
            ];
        }

        $message = sprintf(
            /* translators: 1: new message ID, 2: old message ID, 3: delete error. */
            __('پیام تازه (#%1$s) ارسال شد اما حذف پیام قبلی (#%2$s) ناموفق بود: %3$s. هر دو شناسه ثبت شد؛ پیام قبلی را دستی از کانال حذف کنید.', 'woo-telegram-bale-publisher'),
            $newId,
            $oldId,
            $deleteError
        );
        $patch['last_error'] = Crypto::redact($message, $token);
        $patch['previous_remote_message_id'] = $oldId;
        $patch['previous_operation_id'] = $operationId;
        $patch['needs_action_reason'] = 'old_message_delete_failed';
        $context = [
            'destination_id' => $destinationId,
            'job_id' => $jobId,
            'product_id' => $productId,
            'variation_id' => $variationId,
            'operation_id' => $operationId,
            'result_code' => 'resent_delete_failed',
            'old_remote_message_id' => $oldId,
            'new_remote_message_id' => $newId,
        ];
        Events::log('republish_delete_failed', 'warning', $patch['last_error'], $context);
        do_action('wctbp_needs_action', $destinationId, $productId, $variationId, $patch['last_error'], $context);
        return [
            'ok' => true,
            'result_code' => 'resent_delete_failed',
            'external_id' => $newId,
            'remote_kind' => $mode,
            'media_identity' => $mediaIdentity,
            'fingerprint' => $fingerprint,
            'after_action' => 'resend_then_delete_failed',
            'delete_error' => $deleteError,
            'operation_id' => $operationId,
            'state_patch' => $patch,
        ];
    }

    private static function providerMedia(string $const, string $mode, array $rendered): string
    {
        $media = is_array($rendered['media'] ?? null) ? $rendered['media'] : [];
        if ($const === Provider::MEDIA_PHOTO && $mode === 'photo') {
            return (string) ($media['photo']['url'] ?? '');
        }
        if ($const === Provider::MEDIA_VIDEO && $mode === 'video') {
            return (string) ($media['video']['url'] ?? '');
        }
        return '';
    }

    /**
     * Returns local photo upload data when the rendered media has a validated
     * Media Library file. Providers upload these bytes via multipart/form-data
     * instead of asking the API to fetch a possibly non-public URL.
     *
     * @param array<string, mixed> $rendered
     * @return array<string, mixed>
     */
    private static function providerPhotoFile(string $const, string $mode, array $rendered): array
    {
        $media = is_array($rendered['media'] ?? null) ? $rendered['media'] : [];
        if ($const !== Provider::MEDIA_PHOTO || $mode !== 'photo') {
            return [];
        }
        $photo = is_array($media['photo'] ?? null) ? $media['photo'] : [];
        $file = trim((string) ($photo['file'] ?? ''));
        if ($file === '') {
            return [];
        }
        return [
            'path' => $file,
            'filename' => basename($file),
            'mime' => (string) ($photo['mime'] ?? ''),
            'size' => (int) ($photo['size'] ?? 0),
            'width' => (int) ($photo['width'] ?? 0),
            'height' => (int) ($photo['height'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $send
     * @param object|null $state
     * @param array<string, mixed> $prePatch
     * @return array<string, mixed>
     */
    private static function classifySend(
        array $send,
        ?object $state,
        array $prePatch,
        string $mode,
        string $mediaIdentity,
        string $fingerprint,
        string $token,
        string $verb,
        string $productFingerprint = ''
    ): array {
        if (!empty($send['ok'])) {
            $patch = self::baseStatePatch('published', $state);
            $patch = array_merge($patch, $prePatch);
            $patch['state'] = 'published';
            $patch['remote_message_id'] = (string) ($send['external_id'] ?? '');
            $patch['remote_kind'] = (string) ($send['remote_kind'] ?? $mode);
            $patch['remote_media_identity'] = $mediaIdentity;
            $patch['last_fingerprint'] = $fingerprint;
            if ($productFingerprint !== '') {
                $patch['product_fingerprint'] = $productFingerprint;
            }
            $patch['last_error'] = null;
            $patch['last_synced_at'] = Plugin::nowUtc();
            $patch['restore_on_stock'] = 0;
            $patch['previous_remote_message_id'] = '';
            $patch['previous_operation_id'] = '';
            $patch['needs_action_reason'] = '';
            return [
                'ok' => true,
                'result_code' => (string) ($send['result_code'] ?? $verb),
                'external_id' => (string) ($send['external_id'] ?? ''),
                'remote_kind' => $patch['remote_kind'],
                'media_identity' => $mediaIdentity,
                'fingerprint' => $fingerprint,
                'after_action' => 'send',
                'state_patch' => $patch,
            ];
        }
        if (!empty($send['ambiguous'])) {
            $patch = self::baseStatePatch('unknown', $state);
            $patch = array_merge($patch, $prePatch);
            $patch['state'] = 'unknown';
            $patch['last_error'] = Crypto::redact((string) ($send['error'] ?? __('نتیجه ارسال نامشخص است.', 'woo-telegram-bale-publisher')), $token);
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'result_code' => (string) ($send['result_code'] ?? 'ambiguous_send'),
                'error' => Crypto::redact((string) ($send['error'] ?? __('نتیجه ارسال نامشخص است؛ ارسال مجدد خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher')), $token),
                'state_patch' => $patch,
            ];
        }
        if (!empty($send['retryable'])) {
            $retryPatch = [];
            if ($prePatch) {
                // The previous message was already deleted before this send
                // was rate-limited/deferred. Persist that fact so a retry or
                // manual reconciliation never points at the deleted message.
                $retryPatch = array_merge(self::baseStatePatch('pending', $state), $prePatch);
                $retryPatch['state'] = 'pending';
                $retryPatch['last_error'] = Crypto::redact((string) ($send['error'] ?? __('محدودیت نرخ API', 'woo-telegram-bale-publisher')), $token);
            }
            return [
                'ok' => false,
                'ambiguous' => false,
                'retryable' => true,
                'definitive' => true,
                'result_code' => (string) ($send['result_code'] ?? 'rate_limited'),
                'error' => Crypto::redact((string) ($send['error'] ?? __('محدودیت نرخ API', 'woo-telegram-bale-publisher')), $token),
                'retry_after' => (int) ($send['retry_after'] ?? 0),
                'state_patch' => $retryPatch,
            ];
        }
        $error = Crypto::redact((string) ($send['error'] ?? __('ارسال توسط API رد شد.', 'woo-telegram-bale-publisher')), $token);
        $patch = self::baseStatePatch('failed', $state);
        $patch = array_merge($patch, $prePatch);
        $patch['state'] = 'failed';
        $patch['last_error'] = $error;
        return self::failure((string) ($send['result_code'] ?? 'send_rejected'), $error, true, false, $patch);
    }

    /**
     * Handles the unpublish/delete operation.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function deliverUnpublish(object $job, object $destination, Provider $provider, array $snapshot): array
    {
        $destinationId = (int) $job->destination_id;
        $productId = (int) $job->product_id;
        $variationId = (int) $job->variation_id;
        $state = States::get($destinationId, $productId, $variationId);
        $remoteId = $state ? (string) $state->remote_message_id : '';
        if ($remoteId === '' && isset($snapshot['remote_message_id'])) {
            $remoteId = (string) $snapshot['remote_message_id'];
        }
        if ($remoteId === '') {
            $patch = self::baseStatePatch('unpublished', $state);
            $patch['restore_on_stock'] = !empty($snapshot['restore_on_stock']) ? 1 : 0;
            $patch['last_error'] = null;
            $patch['last_synced_at'] = Plugin::nowUtc();
            return ['ok' => true, 'result_code' => 'no_remote_message', 'state_patch' => $patch];
        }
        $token = Destinations::token($destinationId);
        if ($token === '') {
            $message = __('توکن مقصد در دسترس نیست؛ حذف پیام انجام نشد و توکن باید دوباره وارد شود.', 'woo-telegram-bale-publisher');
            Destinations::markNeedsReconnect($destinationId, $message);
            return self::failure(
                'token_unavailable',
                $message,
                true,
                false,
                self::preserveStatePatch($state, $state ? (string) $state->state : 'failed')
            );
        }
        $deleted = $provider->delete($token, (string) $destination->chat_id, $remoteId);
        if (!empty($deleted['ok'])) {
            $restore = !empty($snapshot['restore_on_stock']);
            $patch = self::baseStatePatch('unpublished', $state);
            $patch['state'] = 'unpublished';
            $patch['remote_message_id'] = '';
            $patch['remote_kind'] = '';
            $patch['remote_media_identity'] = '';
            $patch['last_fingerprint'] = '';
            $patch['product_fingerprint'] = '';
            $patch['previous_remote_message_id'] = '';
            $patch['previous_operation_id'] = '';
            $patch['needs_action_reason'] = '';
            $patch['last_error'] = null;
            $patch['last_synced_at'] = Plugin::nowUtc();
            $patch['restore_on_stock'] = $restore ? 1 : 0;
            if (!$restore) {
                $patch['paused'] = 1;
            } else {
                $patch['paused'] = 0;
            }
            return [
                'ok' => true,
                'result_code' => (string) ($deleted['result_code'] ?? 'deleted'),
                'external_id' => $remoteId,
                'state_patch' => $patch,
            ];
        }
        return self::classifyDeleteFailure($deleted, $state, $snapshot, $token);
    }

    /**
     * @param array<string, mixed> $delete
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function classifyDeleteFailure(array $delete, ?object $state, array $snapshot, string $token): array
    {
        $error = Crypto::redact((string) ($delete['error'] ?? __('حذف پیام راه دور ناموفق بود.', 'woo-telegram-bale-publisher')), $token);
        if (!empty($delete['ambiguous'])) {
            $patch = self::preserveStatePatch($state, 'unknown');
            $patch['last_error'] = $error;
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'result_code' => (string) ($delete['result_code'] ?? 'ambiguous_delete'),
                'error' => $error,
                'state_patch' => $patch,
            ];
        }
        if (!empty($delete['retryable'])) {
            return [
                'ok' => false,
                'ambiguous' => false,
                'retryable' => true,
                'definitive' => true,
                'result_code' => (string) ($delete['result_code'] ?? 'rate_limited'),
                'error' => $error,
                'retry_after' => (int) ($delete['retry_after'] ?? 0),
                'state_patch' => [],
            ];
        }
        $patch = self::preserveStatePatch($state, $state ? (string) $state->state : 'failed');
        $patch['last_error'] = $error;
        return self::failure((string) ($delete['result_code'] ?? 'delete_rejected'), $error, true, false, $patch);
    }

    /**
     * Deletes a remote message before a resend.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    private static function deleteRemote(
        Provider $provider,
        string $token,
        string $chatId,
        string $remoteId,
        ?object $state,
        array $snapshot,
        bool $restoreOnStock
    ): array {
        $deleted = $provider->delete($token, $chatId, $remoteId);
        if (!empty($deleted['ok'])) {
            $patch = self::baseStatePatch('unpublished', $state);
            $patch['state'] = 'unpublished';
            $patch['remote_message_id'] = '';
            $patch['remote_kind'] = '';
            $patch['remote_media_identity'] = '';
            $patch['last_fingerprint'] = '';
            $patch['product_fingerprint'] = '';
            $patch['previous_remote_message_id'] = '';
            $patch['previous_operation_id'] = '';
            $patch['needs_action_reason'] = '';
            $patch['last_error'] = null;
            $patch['last_synced_at'] = Plugin::nowUtc();
            $patch['restore_on_stock'] = $restoreOnStock ? 1 : 0;
            $patch['paused'] = $restoreOnStock ? 0 : 1;
            return [
                'ok' => true,
                'result_code' => 'removed_out_of_stock',
                'state_patch' => $patch,
            ];
        }
        return self::classifyDeleteFailure($deleted, $state, $snapshot, $token);
    }

    /**
     * Preserves existing remote fields while changing the state label/error.
     *
     * @return array<string, mixed>
     */
    private static function preserveStatePatch(?object $state, string $newState): array
    {
        $patch = ['state' => $newState];
        if ($state) {
            $patch['remote_message_id'] = (string) $state->remote_message_id;
            $patch['remote_kind'] = (string) $state->remote_kind;
            $patch['remote_media_identity'] = (string) $state->remote_media_identity;
            $patch['last_fingerprint'] = (string) $state->last_fingerprint;
            $patch['product_fingerprint'] = (string) ($state->product_fingerprint ?? '');
            $patch['previous_remote_message_id'] = (string) ($state->previous_remote_message_id ?? '');
            $patch['previous_operation_id'] = (string) ($state->previous_operation_id ?? '');
            $patch['needs_action_reason'] = (string) ($state->needs_action_reason ?? '');
        }
        return $patch;
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseStatePatch(string $newState, ?object $state): array
    {
        return ['state' => $newState];
    }

    /**
     * @param array<string, mixed> $statePatch
     * @return array<string, mixed>
     */
    private static function failure(
        string $code,
        string $error,
        bool $definitive,
        bool $skipState = false,
        array $statePatch = []
    ): array {
        $result = [
            'ok' => false,
            'ambiguous' => false,
            'retryable' => false,
            'definitive' => $definitive,
            'result_code' => $code,
            'error' => $error,
            'state_patch' => $statePatch,
        ];
        if ($skipState) {
            $result['skip_state'] = true;
        }
        return $result;
    }
}
