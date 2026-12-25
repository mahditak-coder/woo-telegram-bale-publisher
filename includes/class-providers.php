<?php
/**
 * Provider registry (only real Telegram/Bale providers implemented).
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Providers
{
    /** @var array<string, Provider>|null */
    private static ?array $providers = null;

    /** @return array<string, Provider> */
    public static function all(): array
    {
        if (self::$providers === null) {
            self::$providers = [
                'telegram' => new Telegram_Provider(),
                'bale' => new Bale_Provider(),
            ];
        }
        return self::$providers;
    }

    public static function get(string $key): ?Provider
    {
        return self::all()[$key] ?? null;
    }
}
