<?php
/**
 * Plugin Name:       WooCommerce Telegram & Bale Publisher
 * Plugin URI:        https://github.com/mahditak-coder/woo-telegram-bale-publisher
 * Description:       انتشار، ویرایش و مدیریت مستقل محصولات ووکامرس در چند کانال تلگرام و بله با صف قابل‌اعتماد، پیش‌نمایش و تاریخچه.
 * Version:           1.4.0
 * Requires at least: 7.2
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * WC requires at least: 11.3
 * WC tested up to:   11.3
 * Author:            Mahdi Tak
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       woo-telegram-bale-publisher
 * Domain Path:       /languages
 *
 * @package WCTBP
 */

if (!defined('ABSPATH')) {
    exit;
}

define('WCTBP_VERSION', '1.4.0');
define('WCTBP_DB_VERSION', '1.3.0');
define('WCTBP_FILE', __FILE__);
define('WCTBP_DIR', plugin_dir_path(__FILE__));
define('WCTBP_URL', plugin_dir_url(__FILE__));
define('WCTBP_BASENAME', plugin_basename(__FILE__));
define('WCTBP_TEXT_DOMAIN', 'woo-telegram-bale-publisher');
define('WCTBP_AS_GROUP', 'wctbp');

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'WCTBP\\', 6) !== 0) {
        return;
    }
    $name = substr($class, 6);
    $file = WCTBP_DIR . 'includes/class-' . strtolower(str_replace('_', '-', $name)) . '.php';
    if (is_readable($file)) {
        require_once $file;
    }
});

register_activation_hook(__FILE__, ['WCTBP\\Install', 'activate']);
register_deactivation_hook(__FILE__, ['WCTBP\\Install', 'deactivate']);

add_action('before_woocommerce_init', static function (): void {
    if (class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil')) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    \WCTBP\Plugin::boot();
}, 20);

add_action('init', static function (): void {
    load_plugin_textdomain(WCTBP_TEXT_DOMAIN, false, dirname(WCTBP_BASENAME) . '/languages');
}, 1);
