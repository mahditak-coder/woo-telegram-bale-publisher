<?php
/**
 * Runtime coordinator for WooCommerce Telegram & Bale Publisher.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Plugin
{
    private static bool $booted = false;

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;

        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', static function (): void {
                if (current_user_can('activate_plugins')) {
                    echo '<div class="notice notice-error"><p>' . esc_html__('افزونه WooCommerce Telegram & Bale Publisher برای کار به ووکامرس فعال نیاز دارد.', 'woo-telegram-bale-publisher') . '</p></div>';
                }
            });
            return;
        }

        Install::maybeUpgrade();
        Hooks::register();
        Queue::registerHooks();
        Schedules::registerHooks();

        if (is_admin()) {
            Admin::register();
        }
    }

    public static function table(string $name): string
    {
        global $wpdb;
        $allowed = ['destinations', 'templates', 'product_state', 'jobs', 'tasks', 'events', 'schedules'];
        if (!in_array($name, $allowed, true)) {
            throw new \InvalidArgumentException('Unknown WCTBP table.');
        }
        return $wpdb->prefix . 'wctbp_' . $name;
    }

    public static function wooActive(): bool
    {
        return class_exists('WooCommerce') && function_exists('wc_get_product');
    }

    /** @return array<int, string> */
    public static function providers(): array
    {
        return ['telegram', 'bale'];
    }

    public static function providerLabel(string $provider): string
    {
        return $provider === 'telegram'
            ? __('تلگرام', 'woo-telegram-bale-publisher')
            : ($provider === 'bale' ? __('بله', 'woo-telegram-bale-publisher') : __('نامشخص', 'woo-telegram-bale-publisher'));
    }

    public static function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public static function nowLocal(): string
    {
        return current_time('mysql');
    }

    /**
     * One-time capability and schema setup on activation.
     */
    public static function activate(): void
    {
        Install::activate();
    }

    public static function addCaps(): void
    {
        $admin = get_role('administrator');
        if ($admin) {
            $admin->add_cap('wctbp_manage_channels');
            $admin->add_cap('wctbp_publish_products');
        }
        $manager = get_role('shop_manager');
        if ($manager) {
            $manager->add_cap('wctbp_publish_products');
        }
    }
}
