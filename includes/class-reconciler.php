<?php
/**
 * Periodic reconciliation safety net: recovers missed WooCommerce status,
 * scheduled-sale, stock and product-data drift and resumes restore-on-stock
 * states. Never auto-retries unknown or needs_action states.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Reconciler
{
    private static bool $running = false;

    public static function register(): void
    {
        add_action('wctbp_reconcile', [self::class, 'run'], 10, 0);
        add_action('woocommerce_scheduled_sales', [self::class, 'onWooScheduledSales'], 20, 0);
    }

    /**
     * WooCommerce's daily scheduled-sales safety net ran. Sync drift is
     * picked up by run() (which is also triggered by the periodic action).
     */
    public static function onWooScheduledSales(): void
    {
        if (self::$running) {
            return;
        }
        self::run();
    }

    /**
     * Bounded reconciliation pass protected by a non-blocking advisory lock.
     * Skips unknown/needs_action states so ambiguous or rejected operations
     * are never retried automatically.
     */
    public static function run(): void
    {
        if (self::$running) {
            return;
        }
        if (!Queue::acquireLock('wctbp_reconcile_lock', 0)) {
            return;
        }
        self::$running = true;
        try {
            self::reconcile();
        } finally {
            self::$running = false;
            Queue::releaseLock('wctbp_reconcile_lock');
        }
    }

    private static function reconcile(): void
    {
        global $wpdb;
        $stateTable = Plugin::table('product_state');
        $destTable = Plugin::table('destinations');
        $rows = $wpdb->get_results(
            "SELECT s.*, d.provider AS provider, d.is_active AS destination_active
             FROM {$stateTable} s
             INNER JOIN {$destTable} d ON d.id = s.destination_id
             WHERE d.is_active = 1
               AND s.state IN ('published','unpublished','needs_review','pending','failed')
             ORDER BY s.updated_at ASC, s.id ASC
             LIMIT 200"
        ) ?: [];
        if (!$rows) {
            return;
        }

        // Apply any due WooCommerce scheduled-sale transitions through the
        // real WooCommerce safety net once per pass, when available.
        if (function_exists('wc_scheduled_sales') && apply_filters('wctbp_reconciler_run_wc_scheduled_sales', true)) {
            try {
                wc_scheduled_sales();
            } catch (\Throwable $e) {
                Events::log('reconcile_warning', 'warning', Crypto::redact($e->getMessage()), []);
            }
        }

        $acted = 0;
        $seen = [];
        foreach ($rows as $row) {
            $stateName = (string) $row->state;
            $destinationId = (int) $row->destination_id;
            $productId = (int) $row->product_id;
            $variationId = (int) $row->variation_id;
            if ($productId < 1 || $destinationId < 1) {
                continue;
            }
            $key = $destinationId . ':' . $productId . ':' . $variationId;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $product = Publisher::loadProduct($productId, $variationId);
            if (!$product) {
                continue;
            }
            $parent = null;
            if ($variationId > 0 && $product->is_type('variation')) {
                $parent = function_exists('wc_get_product') ? wc_get_product((int) $product->get_parent_id()) : null;
            }
            $statusProduct = $parent instanceof \WC_Product ? $parent : $product;
            $status = (string) $statusProduct->get_status();
            if ($status !== 'publish') {
                if ($stateName === 'published' && (string) $row->remote_message_id !== '') {
                    $storedHash = (string) ($row->product_fingerprint ?? '');
                    if ($storedHash === '') {
                        // Legacy v1.2.x rows may already belong to draft/private
                        // products. Baseline them as paused without deleting the
                        // existing remote message; the admin decides manually.
                        $rendered = Publisher::render($productId, $variationId, $destinationId, 0);
                        $productHash = (string) ($rendered['product_fingerprint'] ?? '');
                        $patch = ['paused' => 1];
                        if ($productHash !== '') {
                            $patch['product_fingerprint'] = $productHash;
                        }
                        States::upsert($destinationId, $productId, $variationId, $patch);
                        Events::log('reconcile_legacy_status_kept', 'warning', sprintf(
                            /* translators: 1: product ID, 2: WooCommerce status. */
                            __('محصول #%1$d در وضعیت «%2$s» بود؛ پیام قبلی حفظ و همگام‌سازی خودکار متوقف شد. حذف یا انتشار مجدد نیازمند اقدام دستی است.', 'woo-telegram-bale-publisher'),
                            $productId,
                            $status
                        ), [
                            'destination_id' => $destinationId,
                            'product_id' => $productId,
                            'variation_id' => $variationId,
                            'status' => $status,
                        ]);
                        continue;
                    }
                    if ((int) $row->paused === 0) {
                        $rendered = Publisher::render($productId, $variationId, $destinationId, 0);
                        $productHash = (string) ($rendered['product_fingerprint'] ?? '');
                        if ($productHash === '' || $productHash !== $storedHash) {
                            $statusProductId = $parent instanceof \WC_Product ? (int) $parent->get_id() : $productId;
                            Publisher::handleStatusChange($statusProductId, $variationId, $status, []);
                            $acted++;
                        }
                    }
                }
                continue;
            }

            if ($stateName === 'pending') {
                continue;
            }

            $destObject = Destinations::get($destinationId);
            if (!$destObject) {
                continue;
            }
            $settings = Destinations::settings($destObject);
            $restore = (int) $row->restore_on_stock === 1;
            if ((int) $row->paused === 1) {
                if ($restore && $product->is_in_stock() && (string) $settings['out_of_stock_action'] === 'delete') {
                    States::upsert($destinationId, $productId, $variationId, ['paused' => 0, 'restore_on_stock' => 0]);
                    Publisher::syncProduct($productId, $variationId, false);
                    $acted++;
                }
                continue;
            }

            if ($stateName === 'unpublished') {
                if ($restore && $product->is_in_stock() && (string) $settings['out_of_stock_action'] === 'delete') {
                    Publisher::syncProduct($productId, $variationId, false);
                    $acted++;
                }
                continue;
            }

            if ($stateName !== 'published') {
                // needs_review/failed are left for explicit manual retry unless
                // WooCommerce status changed above.
                continue;
            }

            $rendered = Publisher::render($productId, $variationId, $destinationId, 0);
            if (empty($rendered['ok'])) {
                continue;
            }
            $productHash = (string) ($rendered['product_fingerprint'] ?? '');
            $storedHash = (string) ($row->product_fingerprint ?? '');
            if ($productHash === '') {
                continue;
            }
            if ($storedHash === '') {
                // Baseline existing v1.2.x rows once without queuing edits.
                States::upsert($destinationId, $productId, $variationId, [
                    'product_fingerprint' => $productHash,
                ]);
                continue;
            }
            if ($productHash !== $storedHash) {
                Publisher::syncProduct($productId, $variationId, false);
                $acted++;
            }
        }
        if ($acted > 0) {
            Events::log('reconcile_completed', 'info', sprintf(
                /* translators: %d: number of product/destination pairs reconciled. */
                __('تطبیق دوره‌ای %d مورد تغییر یا مرز زمان‌بندی‌شده را بررسی و در صف قرار داد.', 'woo-telegram-bale-publisher'),
                $acted
            ), ['processed' => $acted]);
        }
    }
}
