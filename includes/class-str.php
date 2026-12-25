<?php
/**
 * UTF-8 string helpers that work with or without the mbstring extension.
 *
 * Bot API limits are expressed in characters (code points), not bytes. A
 * byte-based fallback would over-count Persian/Arabic/emoji text and could
 * split a multi-byte sequence. These helpers prefer mbstring and otherwise
 * use a Unicode-aware regular expression/preg_split fallback.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Str
{
    public static function length(string $value): int
    {
        if ($value === '') {
            return 0;
        }
        if (function_exists('mb_strlen')) {
            return (int) mb_strlen($value, 'UTF-8');
        }
        return self::unicodeLength($value);
    }

    public static function substr(string $value, int $start, ?int $length = null): string
    {
        if ($value === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return $length === null
                ? (string) mb_substr($value, $start, null, 'UTF-8')
                : (string) mb_substr($value, $start, $length, 'UTF-8');
        }
        return self::unicodeSubstr($value, $start, $length);
    }

    public static function truncate(string $value, int $limit): string
    {
        if ($limit < 1 || $value === '') {
            return '';
        }
        if (self::length($value) <= $limit) {
            return $value;
        }
        return self::substr($value, 0, $limit);
    }

    /**
     * Fallback used only when mbstring is unavailable. Public for direct
     * regression tests of the no-mbstring path.
     */
    public static function unicodeLength(string $value): int
    {
        if ($value === '') {
            return 0;
        }
        $count = preg_match_all('/./us', $value, $matches);
        if (is_int($count)) {
            return $count;
        }
        // Invalid UTF-8: byte length is an upper bound for every code point,
        // so limit checks stay fail-closed instead of under-counting.
        return strlen($value);
    }

    /**
     * Fallback used only when mbstring is unavailable. Public for direct
     * regression tests of the no-mbstring path.
     */
    public static function unicodeSubstr(string $value, int $start, ?int $length = null): string
    {
        if ($value === '') {
            return '';
        }
        $chars = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return $length === null ? substr($value, $start) : substr($value, $start, $length);
        }
        $count = count($chars);
        if ($start < 0) {
            $start = max(0, $count + $start);
        }
        $slice = $length === null
            ? array_slice($chars, $start)
            : array_slice($chars, $start, $length);
        return implode('', $slice);
    }
}
