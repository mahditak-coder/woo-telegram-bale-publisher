<?php
/**
 * Telegram Bot API provider.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Telegram_Provider extends Provider
{
    public function key(): string
    {
        return 'telegram';
    }

    public function label(): string
    {
        return __('تلگرام', 'woo-telegram-bale-publisher');
    }

    protected function apiBase(): string
    {
        return 'https://api.telegram.org';
    }

    public function capabilities(): array
    {
        return ['text', 'photo', 'video', 'inline_url', 'get_chat_member', 'test'];
    }

    /** Conservative per-destination limits; configurable by filter. */
    public function rateLimits(): array
    {
        return ['min_interval_ms' => 1000, 'max_per_minute' => 20];
    }
}
