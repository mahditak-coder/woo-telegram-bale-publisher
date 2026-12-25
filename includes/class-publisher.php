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
            return ['ok' => false, 'error' => __('مقصد انتخاب‌شده پیدا نشد.', 'woo-telegram-bale-publisher'), 'text' => '', 'link' => '', 'fingerprint' => ''];
        }
        $product = self::loadProduct($productId, $variationId);
        if (!$product) {
            return ['ok' => false, 'error' => __('محصول یا تنوع انتخاب‌شده پیدا نشد یا برای انتشار تکی معتبر نیست.', 'woo-telegram-bale-publisher'), 'text' => '', 'link' => '', 'fingerprint' => ''];
        }
        $rendered = Templates::renderForProduct($product, self::destinationContext($destination), max(0, $templateId), '', false, $templateBodyOverride);
        if (empty($rendered['ok'])) {
            $rendered['fingerprint'] = '';
            if (!isset($rendered['link'])) {
                $rendered['link'] = '';
            }
            return $rendered;
        }
        $rendered['fingerprint'] = self::fingerprint(
            (string) $destination->provider,
            (string) $rendered['mode'],
            (string) $rendered['media_identity'],
            (string) $rendered['text'],
            !empty($rendered['has_button'])
        );
        return $rendered;
    }

    public static function fingerprint(string $provider, string $mode, string $mediaIdentity, string $text, bool $hasButton = false): string
    {
        return hash('sha256', (string) wp_json_encode([
            'v' => 2,
            'provider' => $provider,
            'mode' => $mode,
            'media' => $mediaIdentity,
            'text' => $text,
            'button' => $hasButton,
        ], JSON_UNESCAPED_UNICODE));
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

        $settings = Destinations::settings($destination);
        $state = States::get($destinationId, $productId, $variationId);
        if ($state && (int) $state->paused === 1 && !$manual) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'paused'];
        }
        if ($state && in_array((string) $state->state, ['unknown', 'needs_review'], true) && !$manual) {
            return ['ok' => true, 'skipped' => true, 'reason' => 'needs_review'];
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
            $needsResync = in_array((string) $state->state, ['unknown', 'needs_review'], true)
                || (string) $state->remote_kind !== $mode
                || (string) $state->remote_media_identity !== $mediaIdentity;
            if ($needsResync) {
                $operation = 'resync';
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
            if ($state && in_array((string) $state->state, ['unknown', 'needs_review'], true)) {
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
                continue;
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
        $mustResync = $remoteId !== '' && ($operation === 'resync' || !$sameMedia);

        if ($remoteId !== '') {
            if ($mustResync) {
                $delete = $provider->delete($token, (string) $destination->chat_id, $remoteId);
                if (empty($delete['ok'])) {
                    $deleted = self::classifyDeleteFailure($delete, $state, $snapshot, $token);
                    if (!empty($deleted['ok'])) {
                        $delete = $deleted;
                    } else {
                        return $deleted;
                    }
                }
                // Old message removed: clear remote reference before sending new.
                $remoteId = '';
                $statePatchAfterDelete = [
                    'remote_message_id' => '',
                    'remote_kind' => '',
                    'remote_media_identity' => '',
                    'last_fingerprint' => '',
                ];
                $send = $provider->send($token, (string) $destination->chat_id, $mode, [
                    'chat_id' => (string) $destination->chat_id,
                    'text' => $text,
                    'button_url' => $buttonUrl,
                    'fallback_text' => $fallbackText,
                    'photo_url' => self::providerMedia(Provider::MEDIA_PHOTO, $mode, $rendered),
                    'photo_file' => self::providerPhotoFile(Provider::MEDIA_PHOTO, $mode, $rendered),
                    'video_url' => self::providerMedia(Provider::MEDIA_VIDEO, $mode, $rendered),
                ]);
                return self::classifySend($send, $state, $statePatchAfterDelete, $mode, $mediaIdentity, $fingerprint, $token, 'resent');
            }
            if ($stateName === 'published' && (string) $state->last_fingerprint === $fingerprint && $operation !== 'resync') {
                return ['ok' => true, 'result_code' => 'already_synced', 'state_patch' => []];
            }
            if ($stateName !== 'published' && (string) $state->last_fingerprint === $fingerprint && $sameMedia && $operation === 'edit') {
                // Content matches state but state was not marked published; safe edit confirms it.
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
            if (empty($edit['ok'])) {
                if (!empty($edit['ambiguous'])) {
                    $patch = self::preserveStatePatch($state, 'unknown');
                    $patch['last_error'] = Crypto::redact((string) ($edit['error'] ?? ''), $token);
                    return [
                        'ok' => false,
                        'ambiguous' => true,
                        'retryable' => false,
                        'definitive' => false,
                        'result_code' => (string) ($edit['result_code'] ?? 'ambiguous_edit'),
                        'error' => Crypto::redact((string) ($edit['error'] ?? __('نتیجه ویرایش نامشخص است.', 'woo-telegram-bale-publisher')), $token),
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
                        'error' => Crypto::redact((string) ($edit['error'] ?? ''), $token),
                        'retry_after' => (int) ($edit['retry_after'] ?? 0),
                        'state_patch' => [],
                    ];
                }
                $error = Crypto::redact((string) ($edit['error'] ?? __('ویرایش پیام توسط API رد شد.', 'woo-telegram-bale-publisher')), $token);
                $patch = self::preserveStatePatch($state, 'failed');
                $patch['last_error'] = $error;
                return self::failure((string) ($edit['result_code'] ?? 'edit_failed'), $error, true, false, $patch);
            }
            $statePatch = self::baseStatePatch('published', $state);
            $statePatch['remote_message_id'] = (string) ($edit['external_id'] ?? $remoteId);
            $statePatch['remote_kind'] = $remoteKind;
            $statePatch['remote_media_identity'] = $remoteMedia;
            $statePatch['last_fingerprint'] = $fingerprint;
            $statePatch['last_error'] = null;
            $statePatch['last_synced_at'] = Plugin::nowUtc();
            $statePatch['restore_on_stock'] = 0;
            return [
                'ok' => true,
                'result_code' => (string) ($edit['result_code'] ?? 'edited'),
                'external_id' => (string) ($edit['external_id'] ?? $remoteId),
                'remote_kind' => $remoteKind,
                'media_identity' => $remoteMedia,
                'fingerprint' => $fingerprint,
                'after_action' => 'edit',
                'state_patch' => $statePatch,
            ];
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
        return self::classifySend($send, $state, [], $mode, $mediaIdentity, $fingerprint, $token, 'sent');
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
        string $verb
    ): array {
        if (!empty($send['ok'])) {
            $patch = self::baseStatePatch('published', $state);
            $patch = array_merge($patch, $prePatch);
            $patch['state'] = 'published';
            $patch['remote_message_id'] = (string) ($send['external_id'] ?? '');
            $patch['remote_kind'] = (string) ($send['remote_kind'] ?? $mode);
            $patch['remote_media_identity'] = $mediaIdentity;
            $patch['last_fingerprint'] = $fingerprint;
            $patch['last_error'] = null;
            $patch['last_synced_at'] = Plugin::nowUtc();
            $patch['restore_on_stock'] = 0;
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
