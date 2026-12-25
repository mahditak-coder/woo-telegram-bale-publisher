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
        if ($product->is_type('variable')) {
            Publisher::syncVariableChildren($productId, false);
            return;
        }
        if ($product->is_type('variation')) {
            return;
        }
        if ($product->get_status() !== 'publish') {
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
        if (!$post || $post->post_type !== 'product') {
            return;
        }
        self::unpublishTree($postId);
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
