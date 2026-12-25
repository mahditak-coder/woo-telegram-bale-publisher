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
        $args = [
            'timeout' => max(1, min(60, $timeout)),
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => 1048576,
            'user-agent' => 'WooCommerce-Telegram-Bale-Publisher/' . WCTBP_VERSION,
        ];
        if ($method === 'GET') {
            if ($body) {
                $url = add_query_arg($body, $url);
            }
            $response = wp_remote_get($url, $args);
        } else {
            $args['body'] = $body;
            $response = wp_remote_post($url, $args);
        }
        if (is_wp_error($response)) {
            return [
                'transport_error' => Crypto::redact($response->get_error_message(), $token),
                'http_code' => 0,
                'body' => '',
                'json' => null,
                'retry_after' => 0,
            ];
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
}
