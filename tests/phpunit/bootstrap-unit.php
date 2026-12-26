<?php
/**
 * Pure unit test bootstrap (no WordPress runtime required).
 */

if (!defined('WCTBP_TESTING')) {
    define('WCTBP_TESTING', true);
}
if (!defined('ABSPATH')) {
    define('ABSPATH', dirname(__DIR__, 2) . '/tests/phpunit/');
}
if (!defined('AUTH_KEY')) {
    define('AUTH_KEY', 'wctbp-unit-test-auth-key-not-for-production');
}
$root = dirname(__DIR__, 2);
$vendorDir = getenv('WCTBP_VENDOR_DIR') ?: ($root . '/vendor');
$vendorDir = rtrim((string) $vendorDir, '/\\');
if (!is_readable($vendorDir . '/autoload.php')) {
    fwrite(STDERR, "Run `composer install` (or set WCTBP_VENDOR_DIR) before running unit tests.\n");
    exit(2);
}
require_once $vendorDir . '/autoload.php';

if (!isset($GLOBALS['wctbp_unit'])) {
    $GLOBALS['wctbp_unit'] = [
        'meta' => [],
        'posts' => [],
        'products' => [],
    ];
}

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string { return $text; }
}
if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
if (!function_exists('wp_check_invalid_utf8')) {
    function wp_check_invalid_utf8(string $text, bool $strip = false): string { return $text; }
}
if (!function_exists('wp_json_encode')) {
    function wp_json_encode($data, int $flags = 0, int $depth = 512) { return json_encode($data, $flags, $depth); }
}
if (!function_exists('wp_parse_url')) {
    function wp_parse_url(string $url, int $component = -1) { return $component === -1 ? parse_url($url) : parse_url($url, $component); }
}
if (!function_exists('esc_url_raw')) {
    function esc_url_raw(string $url, ?array $protocols = null): string
    {
        $url = trim($url);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $allowed = $protocols ?? ['http', 'https', 'ftp', 'mailto'];
        return in_array($scheme, $allowed, true) ? $url : '';
    }
}
if (!function_exists('wp_strip_all_tags')) {
    function wp_strip_all_tags(string $text, bool $remove_breaks = false): string
    {
        $text = preg_replace('@<(script|style)[^>]*?>.*?</\\1>@si', '', $text) ?? $text;
        $text = strip_tags($text);
        if ($remove_breaks) {
            $text = preg_replace('/[\r\n\t ]+/', ' ', $text) ?? $text;
        }
        return trim($text);
    }
}
if (!function_exists('strip_shortcodes')) {
    function strip_shortcodes(string $content): string
    {
        return preg_replace('/\[\[?[^\[\]]*\]?\]/', '', $content) ?? $content;
    }
}
if (!function_exists('number_format_i18n')) {
    function number_format_i18n(float $number, int $decimals = 0): string { return number_format($number, $decimals, '.', ','); }
}
if (!function_exists('get_post_meta')) {
    function get_post_meta(int $postId, string $key = '', bool $single = false)
    {
        $value = $GLOBALS['wctbp_unit']['meta'][$postId][$key] ?? '';
        return $single ? $value : ($value === '' ? [] : [$value]);
    }
}
if (!function_exists('get_post')) {
    function get_post(int $postId)
    {
        $post = $GLOBALS['wctbp_unit']['posts'][$postId] ?? null;
        return $post ? (object) $post : null;
    }
}
if (!function_exists('wc_get_product')) {
    function wc_get_product(int $productId)
    {
        return $GLOBALS['wctbp_unit']['products'][$productId] ?? null;
    }
}
if (!function_exists('get_post_mime_type')) {
    function get_post_mime_type(int $postId): string
    {
        return (string) ($GLOBALS['wctbp_unit']['posts'][$postId]['mime'] ?? '');
    }
}
if (!function_exists('wp_get_attachment_image_url')) {
    function wp_get_attachment_image_url(int $attachmentId, string $size = 'thumbnail'): string
    {
        return (string) ($GLOBALS['wctbp_unit']['posts'][$attachmentId]['image_url'] ?? '');
    }
}
if (!function_exists('wp_get_attachment_url')) {
    function wp_get_attachment_url(int $attachmentId): string
    {
        return (string) ($GLOBALS['wctbp_unit']['posts'][$attachmentId]['url'] ?? '');
    }
}
if (!function_exists('get_attached_file')) {
    function get_attached_file(int $attachmentId): string
    {
        return (string) ($GLOBALS['wctbp_unit']['posts'][$attachmentId]['file'] ?? '');
    }
}
if (!function_exists('wp_get_upload_dir')) {
    function wp_get_upload_dir(): array
    {
        $base = (string) ($GLOBALS['wctbp_unit']['upload_basedir'] ?? sys_get_temp_dir());
        return ['basedir' => $base, 'baseurl' => 'https://cdn.example.com/wp-content/uploads'];
    }
}
if (!function_exists('wp_get_image_mime')) {
    function wp_get_image_mime(string $path)
    {
        $info = function_exists('getimagesize') ? @getimagesize($path) : false;
        return is_array($info) && isset($info['mime']) ? (string) $info['mime'] : false;
    }
}
if (!function_exists('home_url')) {
    function home_url(string $path = ''): string
    {
        $home = rtrim((string) ($GLOBALS['wctbp_unit']['home_url'] ?? 'https://shop.example.com'), '/');
        return $home . ($path === '' ? '' : '/' . ltrim($path, '/'));
    }
}

require_once __DIR__ . '/stubs/class-wc-product-stub.php';
require_once $root . '/includes/class-str.php';
require_once $root . '/includes/class-crypto.php';
require_once $root . '/includes/class-dates.php';
require_once $root . '/includes/class-price.php';
require_once $root . '/includes/class-media.php';
require_once $root . '/includes/class-transport.php';
require_once $root . '/includes/class-message.php';
require_once $root . '/includes/class-templates.php';
require_once $root . '/includes/class-provider.php';
require_once $root . '/includes/class-telegram-provider.php';
require_once $root . '/includes/class-bale-provider.php';
require_once $root . '/includes/class-providers.php';
