<?php
/**
 * Provider-specific message formatting: short clickable links, escaping,
 * visible-length counting and public URL detection.
 *
 * Telegram supports official HTML links (`parse_mode=HTML`). Bale's official
 * Bot API documentation does not define a parse_mode parameter and formats
 * messages as Markdown, so links are emitted as `[label](url)`.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Message
{
    /**
     * Short readable label used for optional in-text product links.
     */
    public static function linkLabel(): string
    {
        return __('مشاهده محصول', 'woo-telegram-bale-publisher');
    }

    /**
     * Only Telegram uses parse_mode=HTML. All other providers receive
     * Markdown-style links without an undocumented parse_mode field.
     */
    public static function supportsHtml(string $provider): bool
    {
        return $provider === 'telegram';
    }

    /**
     * Renders a provider-safe clickable anchor for a canonical product URL.
     * The raw URL is never shown as visible link text.
     */
    public static function anchor(string $url, string $provider): string
    {
        if (!Media::isHttpUrl($url)) {
            return '';
        }
        $label = self::linkLabel();
        if (self::supportsHtml($provider)) {
            return '<a href="' . self::escapeHtml($url) . '">' . self::escapeHtml($label) . '</a>';
        }
        return '[' . self::escapeMarkdown($label) . '](' . self::escapeMarkdownUrl($url) . ')';
    }

    /**
     * Escapes arbitrary text for the provider's markup mode. The escaped text
     * can never inject tags, Markdown links or extra entities.
     */
    public static function escapeText(string $text, string $provider): string
    {
        if ($text === '') {
            return '';
        }
        return self::supportsHtml($provider) ? self::escapeHtmlText($text) : self::escapeMarkdown($text);
    }

    /**
     * Escapes text content for Telegram's HTML parse mode. Only &, < and >
     * are special in text nodes; quotes stay readable (and avoid relying on
     * named entities beyond the three documented by Telegram).
     */
    public static function escapeHtmlText(string $value): string
    {
        return htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Escapes an HTML attribute value (used only for the <a href> target).
     */
    public static function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Escapes Bale's documented Markdown delimiters (bold `*`, italic `_`,
     * links `[label](url)`, code backticks). Underscores inside words (for
     * example generated hashtags) are left intact because Bale italic syntax
     * requires delimiters around a phrase; parentheses and angle brackets do
     * not start formatting on their own and common product titles keep them.
     */
    private static function escapeMarkdown(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $escaped = preg_replace_callback(
            '/[\\\\`*\[\]]/u',
            static fn (array $match): string => '\\' . $match[0],
            $value
        );
        $escaped = $escaped ?? $value;
        $escaped = preg_replace_callback(
            '/(?<![\p{L}\p{N}])_|_(?![\p{L}\p{N}])/u',
            static fn (array $match): string => '\\' . $match[0],
            $escaped
        );
        return $escaped ?? $value;
    }

    private static function escapeMarkdownUrl(string $url): string
    {
        return str_replace([' ', '(', ')', '<', '>', '[', ']'], ['%20', '%28', '%29', '%3C', '%3E', '%5B', '%5D'], $url);
    }

    /**
     * Escapes text while replacing any occurrence of the product URL(s) with
     * a short provider-safe clickable anchor. The anchor always points to the
     * canonical tracked URL `$url`.
     *
     * @param array<int, string> $rawUrls Additional raw product URL variants (for example without UTM).
     */
    public static function escapeWithLinks(string $text, string $provider, string $url, array $rawUrls = []): string
    {
        if ($text === '') {
            return '';
        }
        $candidates = [];
        if (Media::isHttpUrl($url)) {
            $candidates[] = $url;
        }
        foreach ($rawUrls as $raw) {
            $raw = trim((string) $raw);
            if ($raw !== '' && Media::isHttpUrl($raw)) {
                $candidates[] = $raw;
            }
        }
        $candidates = array_values(array_unique($candidates));
        if (!$candidates) {
            return self::escapeText($text, $provider);
        }
        usort($candidates, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        $any = false;
        foreach ($candidates as $candidate) {
            if (str_contains($text, $candidate)) {
                $any = true;
                break;
            }
        }
        if (!$any) {
            return self::escapeText($text, $provider);
        }
        $quoted = array_map(static fn (string $candidate): string => preg_quote($candidate, '/'), $candidates);
        $pattern = '/(' . implode('|', $quoted) . ')/u';
        $parts = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return self::escapeText($text, $provider);
        }
        $out = '';
        foreach ($parts as $part) {
            if (in_array($part, $candidates, true)) {
                $out .= self::anchor($url, $provider);
            } else {
                $out .= self::escapeText($part, $provider);
            }
        }
        return $out;
    }

    /**
     * Text users actually see after the provider parses entities/Markdown.
     * Used for converter limits and admin preview.
     */
    public static function visibleText(string $text, string $provider): string
    {
        if ($text === '') {
            return '';
        }
        if (self::supportsHtml($provider)) {
            $stripped = wp_strip_all_tags($text);
            return html_entity_decode($stripped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        $visible = preg_replace_callback(
            '/(?<!\\\\)\[((?:\\\\.|[^\]\\\\])*)\]\([^)]*\)/u',
            static function (array $match): string {
                return self::unescapeMarkdown((string) $match[1]);
            },
            $text
        );
        return self::unescapeMarkdown($visible ?? $text);
    }

    private static function unescapeMarkdown(string $value): string
    {
        $unescaped = preg_replace_callback(
            '/\\\\([\\\\`*\[\]_])/u',
            static fn (array $match): string => (string) $match[1],
            $value
        );
        return $unescaped ?? $value;
    }

    public static function visibleLength(string $text, string $provider): int
    {
        return Str::length(self::visibleText($text, $provider));
    }

    /**
     * True only for an http(s) URL that is plausibly reachable on the public
     * internet. Localhost, loopback, private/reserved IPs and special-use
     * domains (localhost/local/internal/test/invalid/example) are rejected.
     */
    public static function isPublicUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        $parts = wp_parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if (!in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        $host = strtolower(trim((string) $parts['host'], '[]'));
        if ($host === '' || $host === 'localhost' || $host === '0.0.0.0') {
            return false;
        }
        foreach (['.localhost', '.local', '.internal', '.lan', '.home', '.test', '.invalid', '.example'] as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return false;
            }
        }
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
        }
        return str_contains($host, '.');
    }

    public static function publicUrlWarning(string $url): string
    {
        if ($url === '' || self::isPublicUrl($url)) {
            return '';
        }
        return __('هشدار: نشانی لینک محصول عمومی یا قابل‌دسترس از اینترنت نیست (برای نمونه localhost یا دامنه محلی)؛ لینک و دکمه شیشه‌ای برای کاربران بیرونی باز نمی‌شود و باید دامنه عمومی سایت در وردپرس/ووکامرس تنظیم شود.', 'woo-telegram-bale-publisher');
    }
}
