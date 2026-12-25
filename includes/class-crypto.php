<?php
/**
 * Fail-closed encryption and redaction for channel credentials.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Crypto
{
    private const PREFIX = 'wctbp-enc:v1:';
    private const LEGACY_PREFIX = 'enc:';

    public static function available(): bool
    {
        return function_exists('sodium_crypto_secretbox')
            && function_exists('sodium_crypto_secretbox_open')
            && self::key() !== '';
    }

    public static function key(): string
    {
        $secret = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
        if (strlen($secret) < 16) {
            return '';
        }
        return hash('sha256', 'woo-telegram-bale-publisher|' . $secret, true);
    }

    public static function encrypt(string $plain): string
    {
        if ($plain === '' || !self::available()) {
            return '';
        }
        try {
            $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
            $box = sodium_crypto_secretbox($plain, $nonce, self::key());
        } catch (\Throwable $error) {
            return '';
        }
        return self::PREFIX . base64_encode($nonce . $box);
    }

    public static function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, self::PREFIX) || !self::available()) {
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        $macBytes = defined('SODIUM_CRYPTO_SECRETBOX_MACBYTES') ? (int) SODIUM_CRYPTO_SECRETBOX_MACBYTES : 16;
        if (!is_string($raw) || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + $macBytes) {
            return '';
        }
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        try {
            $plain = sodium_crypto_secretbox_open($box, $nonce, self::key());
        } catch (\Throwable $error) {
            return '';
        }
        return is_string($plain) ? $plain : '';
    }

    /**
     * Read-only helper for migrating the legacy OmniSeller Hub envelope.
     * Never stores or returns the legacy token to UI or logs.
     */
    public static function decryptLegacy(string $stored): string
    {
        if (!str_starts_with($stored, self::LEGACY_PREFIX) || !function_exists('sodium_crypto_secretbox_open')) {
            return '';
        }
        $secret = defined('AUTH_KEY') ? (string) AUTH_KEY : '';
        if (strlen($secret) < 16) {
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::LEGACY_PREFIX)), true);
        $macBytes = defined('SODIUM_CRYPTO_SECRETBOX_MACBYTES') ? (int) SODIUM_CRYPTO_SECRETBOX_MACBYTES : 16;
        if (!is_string($raw) || strlen($raw) < SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + $macBytes) {
            return '';
        }
        $key = hash('sha256', 'omniseller-hub|' . $secret, true);
        $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        try {
            $plain = sodium_crypto_secretbox_open($box, $nonce, $key);
        } catch (\Throwable $error) {
            return '';
        }
        return is_string($plain) ? $plain : '';
    }

    /**
     * Removes token-like strings from any message before storage or display.
     */
    public static function redact(string $value, string $knownToken = ''): string
    {
        if ($knownToken !== '') {
            $value = str_replace([$knownToken, rawurlencode($knownToken)], '[REDACTED]', $value);
        }
        if (function_exists('wp_check_invalid_utf8')) {
            $value = (string) wp_check_invalid_utf8($value, true);
        }
        $value = preg_replace('/\b\d{6,12}:[A-Za-z0-9_-]{20,}\b/u', '[REDACTED]', $value) ?? $value;
        $value = preg_replace('/bot\d+:[A-Za-z0-9_-]+/i', 'bot[REDACTED]', $value) ?? $value;
        $value = preg_replace('/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i', 'Bearer [REDACTED]', $value) ?? $value;
        $value = preg_replace('/wctbp-enc:v1:[A-Za-z0-9+\/=]{20,}/', '[REDACTED]', $value) ?? $value;
        $value = preg_replace('/\benc:[A-Za-z0-9+\/=]{20,}/', '[REDACTED]', $value) ?? $value;
        return self::truncate($value, 500);
    }

    /**
     * @param mixed $data
     * @return mixed
     */
    public static function scrub($data, int $depth = 0)
    {
        if ($depth > 4) {
            return null;
        }
        if (is_array($data)) {
            $out = [];
            foreach ($data as $key => $value) {
                $keyLower = strtolower((string) $key);
                if (preg_match('/token|secret|password|authorization|credential|api[_-]?key|cookie/', $keyLower)) {
                    $out[$key] = '[REDACTED]';
                } else {
                    $out[$key] = self::scrub($value, $depth + 1);
                }
            }
            return $out;
        }
        if (is_string($data)) {
            return self::redact($data);
        }
        if (is_scalar($data) || $data === null) {
            return $data;
        }
        return null;
    }

    public static function truncate(string $value, int $limit = 200): string
    {
        if ($limit < 1) {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($value, 0, $limit, 'UTF-8');
        }
        return substr($value, 0, $limit);
    }
}
