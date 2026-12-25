<?php
/**
 * Bale Bot API provider (Telegram-compatible API with distinct host/limits).
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Bale_Provider extends Provider
{
    public function key(): string
    {
        return 'bale';
    }

    public function label(): string
    {
        return __('بله', 'woo-telegram-bale-publisher');
    }

    protected function apiBase(): string
    {
        return 'https://tapi.bale.ai';
    }

    public function capabilities(): array
    {
        return ['text', 'photo', 'video', 'inline_url', 'test'];
    }

    /** Documented recommendation: up to 2 messages/sec, 120/min per chat. */
    public function rateLimits(): array
    {
        return ['min_interval_ms' => 500, 'max_per_minute' => 120];
    }
}
