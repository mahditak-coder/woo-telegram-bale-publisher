<?php
/**
 * Independent pricing view: always reads the current valid WooCommerce price.
 *
 * This plugin never owns a price/inventory table and never reads price data
 * from other plugins.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Price
{
    /**
     * @param mixed $product WC_Product
     * @return array{ok:bool, price?:float, regular?:float|null, discount_percent?:int, formatted?:string, regular_formatted?:string, is_on_sale?:bool, error?:string}
     */
    public static function forProduct($product): array
    {
        if (!$product instanceof \WC_Product) {
            return ['ok' => false, 'error' => __('محصول موجود نیست.', 'woo-telegram-bale-publisher')];
        }
        if ($product->is_type('variable')) {
            return ['ok' => false, 'error' => __('برای محصول متغیر، هر تنوع را جداگانه انتخاب و منتشر کنید.', 'woo-telegram-bale-publisher')];
        }
        $rawPrice = $product->get_price();
        if ($rawPrice === '' || $rawPrice === null || !is_numeric($rawPrice)) {
            return ['ok' => false, 'error' => __('قیمت معتبری برای این محصول در ووکامرس ثبت نشده است.', 'woo-telegram-bale-publisher')];
        }
        $price = (float) $rawPrice;
        if (!is_finite($price) || $price < 0) {
            return ['ok' => false, 'error' => __('قیمت فعلی محصول معتبر نیست.', 'woo-telegram-bale-publisher')];
        }
        $regularRaw = $product->get_regular_price('edit');
        $regular = ($regularRaw !== '' && is_numeric($regularRaw) && (float) $regularRaw >= 0) ? (float) $regularRaw : null;
        $discount = 0;
        if ($regular !== null && $regular > 0 && $price > 0 && $price < $regular) {
            $discount = (int) round((($regular - $price) / $regular) * 100);
        }
        $formatted = self::format($price);
        $regularFormatted = ($regular !== null && $regular > $price) ? self::format($regular) : '';
        return [
            'ok' => true,
            'price' => $price,
            'regular' => $regular,
            'discount_percent' => $discount,
            'formatted' => $formatted,
            'regular_formatted' => $regularFormatted,
            'is_on_sale' => $regular !== null && $price < $regular,
        ];
    }

    public static function format(float $amount): string
    {
        if (function_exists('wc_price')) {
            $html = wc_price($amount);
            $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES, 'UTF-8');
            return trim($text);
        }
        return number_format_i18n($amount);
    }
}
