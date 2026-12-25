<?php
/**
 * Bounded HTTP transport for Telegram/Bale Bot APIs.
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
    /**
     * @return array{transport_error:string, http_code:int, body:string, json:?array, retry_after:int}
     */
    public static function request(string $method, string $url, array $body = [], int $timeout = 20, string $token = ''): array
    {
        $args = self::baseArgs($timeout);
        if ($method === 'GET') {
            if ($body) {
                $url = add_query_arg($body, $url);
            }
            $response = wp_remote_get($url, $args);
        } else {
            $args['body'] = $body;
            $response = wp_remote_post($url, $args);
        }
        return self::parseResponse($response, $token);
    }

    /**
     * Sends a multipart/form-data POST with one binary file field. WordPress
     * HTTP API would serialize an array body as urlencoded, so the multipart
     * body is built explicitly with a fixed boundary and Content-Type header.
     *
     * @param array<string, scalar> $fields Regular form fields.
     * @param array{path:string, filename?:string, mime?:string} $file File field data.
     * @return array{transport_error:string, http_code:int, body:string, json:?array, retry_after:int}
     */
    public static function multipart(
        string $url,
        array $fields,
        string $fileField,
        array $file,
        int $timeout = 30,
        string $token = ''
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
        $args['headers'] = [
            'Content-Type' => 'multipart/form-data; boundary=' . $boundary,
        ];
        $args['body'] = $body;
        $response = wp_remote_post($url, $args);
        return self::parseResponse($response, $token);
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
    private static function parseResponse($response, string $token): array
    {
        if (is_wp_error($response)) {
            return self::transportError(Crypto::redact($response->get_error_message(), $token));
        }
        $code = (int) wp_remote_retrieve_response_code($response);
        $bodyString = (string) wp_remote_retrieve_body($response);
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
