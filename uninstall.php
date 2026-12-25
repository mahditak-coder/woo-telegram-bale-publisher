<?php
/**
 * Uninstall entry point for WooCommerce Telegram & Bale Publisher.
 *
 * Never loads or touches the legacy OmniSeller Hub or the other product.
 *
 * @package WCTBP
 */

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$wctbp_dir = __DIR__ . '/includes/';
foreach (['class-plugin.php', 'class-install.php', 'class-migration.php', 'class-uninstall.php'] as $wctbp_file) {
    if (is_readable($wctbp_dir . $wctbp_file)) {
        require_once $wctbp_dir . $wctbp_file;
    }
}
if (class_exists('\\WCTBP\\Uninstall')) {
    \WCTBP\Uninstall::run();
}
