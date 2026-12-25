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
        // Per official Bale Bot API docs (docs.bale.ai), getChatMember is
        // documented. get_chat_member verification is therefore requested,
        // with graceful handling if the endpoint returns unsupported/404.
        return ['text', 'photo', 'video', 'inline_url', 'get_chat_member', 'markdown_links', 'test'];
    }

    /**
     * Conservative plugin-side defaults. Bale's official docs describe
     * dynamic/interactive rate limits without a fixed numeric messages/sec
     * or messages/min value, so these are not presented as provider limits.
     */
    public function rateLimits(): array
    {
        return ['min_interval_ms' => 1000, 'max_per_minute' => 20];
    }
}
