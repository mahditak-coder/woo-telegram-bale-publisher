<?php
/**
 * WooCommerce lifecycle hooks that keep channel messages in sync with the
 * current WooCommerce price, stock, media and product data.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Hooks
{
    public static function register(): void
    {
        add_action('woocommerce_new_product', [self::class, 'onNewProduct'], 20, 1);
        add_action('woocommerce_update_product', [self::class, 'onUpdateProduct'], 20, 1);
        add_action('woocommerce_new_product_variation', [self::class, 'onNewVariation'], 20, 1);
        add_action('woocommerce_update_product_variation', [self::class, 'onUpdateVariation'], 20, 1);
        add_action('woocommerce_product_set_stock_status', [self::class, 'onProductStockStatus'], 20, 1);
        add_action('woocommerce_variation_set_stock_status', [self::class, 'onVariationStockStatus'], 20, 1);
        add_action('wp_trash_post', [self::class, 'onTrashPost'], 20, 1);
        add_action('before_delete_post', [self::class, 'onBeforeDeletePost'], 20, 1);
        add_action('transition_post_status', [self::class, 'onTransitionPostStatus'], 20, 3);

        // WooCommerce scheduled sale boundaries (exact per-product Action
        // Scheduler events plus the daily cron safety-net hooks).
        add_action('wc_product_start_scheduled_sale', [self::class, 'onScheduledSaleProduct'], 30, 1);
        add_action('wc_product_end_scheduled_sale', [self::class, 'onScheduledSaleProduct'], 30, 1);
        add_action('wc_after_products_starting_sales', [self::class, 'onScheduledSaleBatch'], 20, 1);
        add_action('wc_after_products_ending_sales', [self::class, 'onScheduledSaleBatch'], 20, 1);
        add_action('wc_before_products_starting_sales', [self::class, 'onScheduledSaleBefore'], 20, 1);
        add_action('wc_before_products_ending_sales', [self::class, 'onScheduledSaleBefore'], 20, 1);

        Reconciler::register();
    }

    public static function onNewProduct($productId): void
    {
        $productId = (int) $productId;
        if ($productId < 1) {
            return;
        }
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if (!$product instanceof \WC_Product || $product->get_status() !== 'publish') {
            return;
        }
        if ($product->is_type('variable')) {
            Publisher::syncVariableChildren($productId, true);
            return;
        }
        if ($product->is_type('variation')) {
            return;
        }
        Publisher::syncProduct($productId, 0, true);
    }

    public static function onUpdateProduct($productId): void
    {
        $productId = (int) $productId;
        if ($productId < 1) {
            return;
        }
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if (!$product instanceof \WC_Product) {
            return;
        }
        if ($product->is_type('variation')) {
            return;
        }
        if ($product->get_status() !== 'publish') {
            Publisher::handleStatusChange($productId, 0, (string) $product->get_status(), $product->is_type('variable') ? (array) $product->get_children() : []);
            return;
        }
        if ($product->is_type('variable')) {
            Publisher::syncVariableChildren($productId, false);
            return;
        }
        Publisher::syncProduct($productId, 0, false);
    }

    public static function onNewVariation($variationId): void
    {
        self::syncVariation((int) $variationId, true);
    }

    public static function onUpdateVariation($variationId): void
    {
        self::syncVariation((int) $variationId, false);
    }

    private static function syncVariation(int $variationId, bool $isNew): void
    {
        if ($variationId < 1 || !function_exists('wc_get_product')) {
            return;
        }
        $variation = wc_get_product($variationId);
        if (!$variation instanceof \WC_Product || !$variation->is_type('variation')) {
            return;
        }
        $parentId = (int) $variation->get_parent_id();
        if ($parentId < 1) {
            return;
        }
        $parent = wc_get_product($parentId);
        if ($parent instanceof \WC_Product && $parent->get_status() !== 'publish') {
            return;
        }
        Publisher::syncProduct($parentId, $variationId, $isNew);
    }

    public static function onProductStockStatus($productId): void
    {
        $productId = (int) $productId;
        if ($productId < 1) {
            return;
        }
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if (!$product instanceof \WC_Product) {
            return;
        }
        if ($product->is_type('variable')) {
            Publisher::syncVariableChildren($productId, false);
            return;
        }
        if ($product->get_status() !== 'publish') {
            return;
        }
        Publisher::syncProduct($productId, 0, false);
    }

    public static function onVariationStockStatus($variationId): void
    {
        self::syncVariation((int) $variationId, false);
    }

    public static function onTrashPost($postId): void
    {
        $postId = (int) $postId;
        if ($postId < 1) {
            return;
        }
        $post = get_post($postId);
        if (!$post || !in_array((string) $post->post_type, ['product', 'product_variation'], true)) {
            return;
        }
        if ((string) $post->post_type === 'product_variation') {
            $parentId = (int) wp_get_post_parent_id($postId);
            if ($parentId > 0) {
                Publisher::handleStatusChange($parentId, $postId, 'trash', []);
            }
            return;
        }
        $product = function_exists('wc_get_product') ? wc_get_product($postId) : null;
        $children = $product instanceof \WC_Product && $product->is_type('variable') ? (array) $product->get_children() : [];
        Publisher::handleStatusChange($postId, 0, 'trash', $children);
    }

    public static function onBeforeDeletePost($postId): void
    {
        $postId = (int) $postId;
        if ($postId < 1) {
            return;
        }
        $post = get_post($postId);
        if (!$post) {
            return;
        }
        if ($post->post_type === 'product') {
            self::unpublishTree($postId);
            return;
        }
        if ($post->post_type === 'product_variation') {
            $parentId = (int) wp_get_post_parent_id($postId);
            Publisher::unpublishProduct($parentId > 0 ? $parentId : $postId, $parentId > 0 ? $postId : 0, true);
        }
    }

    /**
     * Handles product status transitions (draft/private/pending/trash and
     * restoration). Non-publish statuses follow each destination's configured
     * policy (default delete prior message + pause); returning to publish
     * never auto-republishes a paused/removed product.
     *
     * @param string $newStatus
     * @param string $oldStatus
     * @param object $post
     */
    public static function onTransitionPostStatus($newStatus, $oldStatus, $post): void
    {
        if (!is_object($post) || !isset($post->post_type) || !in_array((string) $post->post_type, ['product', 'product_variation'], true)) {
            return;
        }
        $newStatus = (string) $newStatus;
        $oldStatus = (string) $oldStatus;
        if ($newStatus === $oldStatus) {
            return;
        }
        $postId = (int) ($post->ID ?? 0);
        if ($postId < 1) {
            return;
        }
        if ((string) $post->post_type === 'product_variation') {
            $parentId = (int) wp_get_post_parent_id($postId);
            if ($parentId < 1) {
                return;
            }
            if ($newStatus === 'publish' && $oldStatus !== 'publish') {
                Events::log('product_restored', 'info', __('تنوع به وضعیت انتشار بازگشت؛ انتشار خودکار انجام نمی‌شود و نیازمند اقدام دستی است.', 'woo-telegram-bale-publisher'), ['product_id' => $parentId, 'variation_id' => $postId]);
                return;
            }
            if ($newStatus !== 'publish' && $newStatus !== 'trash') {
                Publisher::handleStatusChange($parentId, $postId, $newStatus, []);
            }
            return;
        }
        if ($newStatus === 'publish' && $oldStatus !== 'publish') {
            Events::log('product_restored', 'info', __('محصول به وضعیت انتشار بازگشت؛ انتشار خودکار مجدد انجام نمی‌شود و نیازمند اقدام دستی است.', 'woo-telegram-bale-publisher'), ['product_id' => $postId]);
            return;
        }
        if ($newStatus !== 'publish' && $newStatus !== 'trash') {
            $product = function_exists('wc_get_product') ? wc_get_product($postId) : null;
            $children = $product instanceof \WC_Product && $product->is_type('variable') ? (array) $product->get_children() : [];
            Publisher::handleStatusChange($postId, 0, $newStatus, $children);
        }
    }

    public static function onScheduledSaleProduct($productId): void
    {
        $productId = (int) $productId;
        if ($productId < 1) {
            return;
        }
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if (!$product instanceof \WC_Product) {
            return;
        }
        if ($product->is_type('variation')) {
            $parentId = (int) $product->get_parent_id();
            $parent = $parentId > 0 ? wc_get_product($parentId) : null;
            if ($parent instanceof \WC_Product && $parent->get_status() === 'publish') {
                Publisher::syncProduct($parentId, $productId, false);
            }
            return;
        }
        if ($product->is_type('variable')) {
            if ($product->get_status() === 'publish') {
                Publisher::syncVariableChildren($productId, false);
            }
            return;
        }
        if ($product->get_status() === 'publish') {
            Publisher::syncProduct($productId, 0, false);
        }
    }

    public static function onScheduledSaleBatch($productIds): void
    {
        foreach ((array) $productIds as $productId) {
            self::onScheduledSaleProduct($productId);
        }
    }

    /**
     * Before-sale hooks are registered explicitly for compatibility; the
     * actual sync runs from wc_product_* and the after hooks once prices are
     * applied. This logs that WooCommerce's scheduled sale safety net ran.
     */
    public static function onScheduledSaleBefore($productIds): void
    {
        $ids = array_values(array_filter(array_map('intval', (array) $productIds)));
        if ($ids) {
            Events::log('sale_boundary_detected', 'info', __('مرز زمان‌بندی فروش ویژه توسط ووکامرس شناسایی شد.', 'woo-telegram-bale-publisher'), ['product_ids' => $ids]);
        }
    }

    private static function unpublishTree(int $productId): void
    {
        $product = function_exists('wc_get_product') ? wc_get_product($productId) : null;
        if ($product instanceof \WC_Product && $product->is_type('variable')) {
            foreach ((array) $product->get_children() as $childId) {
                Publisher::unpublishProduct($productId, (int) $childId, true);
            }
            return;
        }
        Publisher::unpublishProduct($productId, 0, true);
    }
}
