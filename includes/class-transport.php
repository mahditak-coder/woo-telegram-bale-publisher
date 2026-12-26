<?php
/**
 * Bounded HTTP transport for Telegram/Bale Bot APIs, including the optional
 * Telegram routing modes (direct API, customer-owned Cloudflare Worker and
 * WordPress' standard WP_HTTP_Proxy).
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Transport
{
    public const ROUTE_DIRECT = 'direct';
    public const ROUTE_WORKER = 'worker';
    public const ROUTE_WP_PROXY = 'wp_proxy';
    public const TELEGRAM_API_HOST = 'api.telegram.org';

    /**
     * @return array<int, string>
     */
    public static function routeModes(): array
    {
        return [self::ROUTE_DIRECT, self::ROUTE_WORKER, self::ROUTE_WP_PROXY];
    }

    /**
     * Sends a Bot API request. The optional $route array comes from
     * Destinations::routeContext() and never applies to Bale.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $route
     * @return array{transport_error:string, http_code:int, body:string, json:?array, retry_after:int}
     */
    public static function request(string $method, string $url, array $body = [], int $timeout = 20, string $token = '', array $route = []): array
    {
        $method = strtoupper($method) === 'GET' ? 'GET' : 'POST';
        if ($method === 'GET' && $body) {
            $url = add_query_arg($body, $url);
            $body = [];
        }
        $plan = self::planRequest($method, $url, $route);
        if ($plan['error'] !== '') {
            return self::transportError($plan['error']);
        }
        $args = self::baseArgs($timeout);
        if ($plan['headers']) {
            $args['headers'] = $plan['headers'];
        }
        if ($method === 'GET') {
            $response = wp_remote_get($plan['url'], $args);
        } else {
            $args['body'] = $body;
            $response = wp_remote_post($plan['url'], $args);
        }
        return self::parseResponse($response, $token, $plan['secret']);
    }

    /**
     * Sends a multipart/form-data POST with one binary file field. WordPress
     * HTTP API would serialize an array body as urlencoded, so the multipart
     * body is built explicitly with a fixed boundary and Content-Type header.
     * When a Telegram Worker route is active, the same multipart body and
     * Content-Type are forwarded verbatim to the customer-owned Worker.
     *
     * @param array<string, scalar> $fields Regular form fields.
     * @param array{path:string, filename?:string, mime?:string} $file File field data.
     * @param array<string, mixed> $route
     * @return array{transport_error:string, http_code:int, body:string, json:?array, retry_after:int}
     */
    public static function multipart(
        string $url,
        array $fields,
        string $fileField,
        array $file,
        int $timeout = 30,
        string $token = '',
        array $route = []
    ): array {
        $path = (string) ($file['path'] ?? '');
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return self::transportError(__('فایل محلی رسانه برای ارسال پیدا نشد یا خواندنی نیست.', 'woo-telegram-bale-publisher'));
        }
        $size = filesize($path);
        if ($size === false || $size < 1) {
            return self::transportError(__('فایل رسانه خالی یا نامعتبر است.', 'woo-telegram-bale-publisher'));
        }
        if ($size > Media::MAX_PHOTO_BYTES) {
            return self::transportError(__('حجم فایل رسانه از حد مجاز ۱۰ مگابایت برای ارسال بیشتر است.', 'woo-telegram-bale-publisher'));
        }
        $bytes = file_get_contents($path);
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > Media::MAX_PHOTO_BYTES) {
            return self::transportError(__('خواندن فایل رسانه برای ارسال ناموفق بود.', 'woo-telegram-bale-publisher'));
        }
        $plan = self::planRequest('POST', $url, $route);
        if ($plan['error'] !== '') {
            return self::transportError($plan['error']);
        }
        $boundary = self::boundary();
        $filename = self::safeFilename((string) ($file['filename'] ?? basename($path)));
        $mime = self::safeMime((string) ($file['mime'] ?? 'application/octet-stream'));
        $crlf = "\r\n";
        $body = '';
        foreach ($fields as $name => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $name = self::headerValue((string) $name);
            if ($name === '') {
                continue;
            }
            $body .= '--' . $boundary . $crlf;
            $body .= 'Content-Disposition: form-data; name="' . $name . '"' . $crlf . $crlf;
            $body .= (string) $value . $crlf;
        }
        $body .= '--' . $boundary . $crlf;
        $body .= 'Content-Disposition: form-data; name="' . self::headerValue($fileField) . '"; filename="' . $filename . '"' . $crlf;
        $body .= 'Content-Type: ' . $mime . $crlf . $crlf;
        $body .= $bytes . $crlf;
        $body .= '--' . $boundary . '--' . $crlf;

        $args = self::baseArgs($timeout);
        $args['headers'] = array_merge(
            ['Content-Type' => 'multipart/form-data; boundary=' . $boundary],
            $plan['headers']
        );
        $args['body'] = $body;
        $response = wp_remote_post($plan['url'], $args);
        return self::parseResponse($response, $token, $plan['secret']);
    }

    /**
     * Resolves the endpoint and extra headers for a request:
     * - direct: official Telegram/Bale host.
     * - worker: customer-owned Cloudflare Worker relay for Telegram.
     * - wp_proxy: WordPress WP_HTTP_Proxy (WP_PROXY_HOST/WP_PROXY_PORT).
     *
     * Non-Telegram providers (Bale) always keep their direct endpoint.
     *
     * @param array<string, mixed> $route
     * @return array{url:string, headers:array<string,string>, secret:string, error:string}
     */
    public static function planRequest(string $method, string $url, array $route = []): array
    {
        $direct = ['url' => $url, 'headers' => [], 'secret' => '', 'error' => ''];
        $mode = (string) ($route['mode'] ?? self::ROUTE_DIRECT);
        if ($mode === self::ROUTE_DIRECT || $mode === '') {
            return $direct;
        }
        $provider = (string) ($route['provider'] ?? '');
        if ($provider !== '' && $provider !== 'telegram') {
            // Telegram route settings never affect Bale.
            return $direct;
        }
        $parts = self::urlParts($url);
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');
        if ($host !== self::TELEGRAM_API_HOST) {
            return $direct;
        }
        if ($mode === self::ROUTE_WORKER) {
            $workerUrl = self::validateWorkerUrl((string) ($route['worker_url'] ?? ''));
            if ($workerUrl === '') {
                return [
                    'url' => $url,
                    'headers' => [],
                    'secret' => '',
                    'error' => __('نشانی Cloudflare Worker تلگرام معتبر نیست؛ باید یک نشانی HTTPS متعلق به Worker شخصی شما باشد.', 'woo-telegram-bale-publisher'),
                ];
            }
            $secret = (string) ($route['secret'] ?? '');
            if ($secret === '' || !self::isValidSecret($secret)) {
                return [
                    'url' => $url,
                    'headers' => [],
                    'secret' => '',
                    'error' => __('رمز مشترک Cloudflare Worker تلگرام تنظیم نشده یا معتبر نیست.', 'woo-telegram-bale-publisher'),
                ];
            }
            $target = $path . ($query !== '' ? '?' . $query : '');
            if (!preg_match('#^/bot[^/]+/[A-Za-z]+#', $target)) {
                return [
                    'url' => $url,
                    'headers' => [],
                    'secret' => '',
                    'error' => __('مسیر درخواست تلگرام برای ارسال از طریق Worker معتبر نیست.', 'woo-telegram-bale-publisher'),
                ];
            }
            return [
                'url' => $workerUrl,
                'headers' => [
                    'X-WCTBP-Target' => $target,
                    'X-WCTBP-Secret' => $secret,
                ],
                'secret' => $secret,
                'error' => '',
            ];
        }
        if ($mode === self::ROUTE_WP_PROXY) {
            $proxy = self::wpProxyStatus();
            if (empty($proxy['enabled'])) {
                $error = !empty($proxy['bypassed'])
                    ? __('میزبان api.telegram.org در WP_PROXY_BYPASS_HOSTS فهرست شده و پراکسی HTTP وردپرس برای آن اعمال نمی‌شود؛ این میزبان را از فهرست استثنا حذف کنید.', 'woo-telegram-bale-publisher')
                    : __('مسیر «پراکسی HTTP وردپرس» انتخاب شده اما پراکسی استاندارد وردپرس فعال نیست؛ ثابت‌های WP_PROXY_HOST و WP_PROXY_PORT را در wp-config.php تنظیم کنید.', 'woo-telegram-bale-publisher');
                return ['url' => $url, 'headers' => [], 'secret' => '', 'error' => $error];
            }
            return $direct;
        }
        return [
            'url' => $url,
            'headers' => [],
            'secret' => '',
            'error' => __('مسیر اتصال تلگرام نامعتبر است.', 'woo-telegram-bale-publisher'),
        ];
    }

    /**
     * Status of WordPress' standard HTTP proxy for the Telegram API host.
     * Never returns the proxy username/password.
     *
     * @return array{configured:bool, enabled:bool, bypassed:bool, host:string, port:int}
     */
    public static function wpProxyStatus(): array
    {
        $host = defined('WP_PROXY_HOST') ? trim((string) WP_PROXY_HOST) : '';
        $port = defined('WP_PROXY_PORT') ? (int) WP_PROXY_PORT : 0;
        $configured = $host !== '' && $port > 0;
        $enabled = false;
        $bypassed = false;
        if ($configured) {
            if (class_exists('\\WP_HTTP_Proxy')) {
                $proxy = new \WP_HTTP_Proxy();
                $isEnabled = (bool) $proxy->is_enabled();
                $through = $isEnabled && (bool) $proxy->send_through_proxy('https://' . self::TELEGRAM_API_HOST . '/bot0/getMe');
                $bypassed = $isEnabled && !$through;
                $enabled = $isEnabled && $through;
            } else {
                $enabled = true;
            }
        }
        return [
            'configured' => $configured,
            'enabled' => $enabled,
            'bypassed' => $bypassed,
            'host' => $host,
            'port' => $port,
        ];
    }

    /**
     * Validates and normalizes a customer-owned HTTPS Worker URL.
     * Returns an empty string when the URL is not acceptable.
     */
    public static function validateWorkerUrl(string $url): string
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 500) {
            return '';
        }
        if (preg_match('/[\x00-\x20\x7f]/', $url)) {
            return '';
        }
        $parts = self::urlParts($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($scheme !== 'https' || $host === '') {
            return '';
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return '';
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return '';
        }
        if ($host === self::TELEGRAM_API_HOST || str_ends_with($host, '.telegram.org')) {
            return '';
        }
        if (!preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host)) {
            return '';
        }
        if (isset($parts['port']) && ((int) $parts['port'] < 1 || (int) $parts['port'] > 65535)) {
            return '';
        }
        $path = (string) ($parts['path'] ?? '');
        $path = preg_replace('#/{2,}#', '/', $path) ?? $path;
        $path = rtrim($path, '/');
        if ($path !== '' && !preg_match('#^/[A-Za-z0-9._~/-]+$#', $path)) {
            return '';
        }
        $port = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
        return 'https://' . $host . $port . $path;
    }

    public static function isValidSecret(string $secret): bool
    {
        return (bool) preg_match('/^[\x21-\x7E]{16,256}$/', $secret);
    }

    /** @return array<string, mixed> */
    private static function urlParts(string $url): array
    {
        $parts = function_exists('wp_parse_url') ? wp_parse_url($url) : parse_url($url);
        return is_array($parts) ? $parts : [];
    }

    /** @return array<string, mixed> */
    private static function baseArgs(int $timeout): array
    {
        return [
            'timeout' => max(1, min(60, $timeout)),
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => 1048576,
            'user-agent' => 'WooCommerce-Telegram-Bale-Publisher/' . WCTBP_VERSION,
        ];
    }

    /** @param mixed $response */
    private static function parseResponse($response, string $token, string $secret = ''): array
    {
        if (is_wp_error($response)) {
            return self::transportError(self::redactSecrets((string) $response->get_error_message(), $token, $secret));
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $bodyString = (string) wp_remote_retrieve_body($response);
        if ($secret !== '') {
            $bodyString = str_replace([$secret, rawurlencode($secret)], '[REDACTED]', $bodyString);
        }
        $decoded = json_decode($bodyString, true);
        $json = is_array($decoded) ? $decoded : null;
        $retryAfter = 0;
        if (is_array($json) && isset($json['parameters']['retry_after']) && is_numeric($json['parameters']['retry_after'])) {
            $retryAfter = max(0, (int) $json['parameters']['retry_after']);
        }
        if ($retryAfter === 0) {
            $header = wp_remote_retrieve_header($response, 'retry-after');
            if (is_array($header)) {
                $header = reset($header);
            }
            $header = is_scalar($header) ? trim((string) $header) : '';
            if ($header !== '' && ctype_digit($header)) {
                $retryAfter = (int) $header;
            }
        }
        return [
            'transport_error' => '',
            'http_code' => $code,
            'body' => $bodyString,
            'json' => $json,
            'retry_after' => $retryAfter,
        ];
    }

    private static function redactSecrets(string $message, string $token = '', string $secret = ''): string
    {
        $message = Crypto::redact($message, $token);
        if ($secret !== '') {
            $message = str_replace([$secret, rawurlencode($secret)], '[REDACTED]', $message);
        }
        return $message;
    }

    private static function transportError(string $message): array
    {
        return [
            'transport_error' => Crypto::redact($message),
            'http_code' => 0,
            'body' => '',
            'json' => null,
            'retry_after' => 0,
        ];
    }

    private static function boundary(): string
    {
        try {
            return 'wctbp-' . bin2hex(random_bytes(16));
        } catch (\Throwable $throwable) {
            return 'wctbp-' . str_replace('.', '', uniqid('', true));
        }
    }

    private static function safeFilename(string $filename): string
    {
        $filename = basename(str_replace('\\', '/', $filename));
        $filename = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename) ?? '';
        $filename = ltrim($filename, '.');
        if ($filename === '') {
            $filename = 'image';
        }
        return substr($filename, 0, 120);
    }

    private static function safeMime(string $mime): string
    {
        $mime = strtolower(trim($mime));
        return preg_match('#^image/(jpeg|png|webp)$#', $mime) ? $mime : 'application/octet-stream';
    }

    private static function headerValue(string $value): string
    {
        $value = preg_replace('/[^A-Za-z0-9_.-]/', '', $value) ?? '';
        return substr($value, 0, 120);
    }
}
