<?php
/**
 * Destination repository: multiple independent Telegram/Bale channels.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Destinations
{
    public const OUT_OF_STOCK = ['label', 'delete', 'keep'];

    /** @return object[] */
    public static function all(bool $activeOnly = false, string $provider = ''): array
    {
        global $wpdb;
        $table = Plugin::table('destinations');
        $where = [];
        $args = [];
        if ($activeOnly) {
            $where[] = 'is_active = 1';
        }
        if (in_array($provider, Plugin::providers(), true)) {
            $where[] = 'provider = %s';
            $args[] = $provider;
        }
        $sql = "SELECT * FROM {$table}";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY provider ASC, id ASC';
        if ($args) {
            return $wpdb->get_results($wpdb->prepare($sql, ...$args)) ?: [];
        }
        return $wpdb->get_results($sql) ?: [];
    }

    public static function get(int $id): ?object
    {
        global $wpdb;
        if ($id < 1) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('destinations') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    public static function active(): array
    {
        return self::all(true);
    }

    public static function findByProviderChat(string $provider, string $chatId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('destinations') . ' WHERE provider = %s AND chat_id = %s',
            $provider,
            $chatId
        ));
        return $row ?: null;
    }

    /** @return array<string, mixed> */
    public static function settings(object $destination): array
    {
        $raw = json_decode((string) ($destination->settings_json ?? ''), true);
        $raw = is_array($raw) ? $raw : [];
        $action = (string) ($raw['out_of_stock_action'] ?? 'label');
        if (!in_array($action, self::OUT_OF_STOCK, true)) {
            $action = 'label';
        }
        return [
            'out_of_stock_action' => $action,
            'default_template_id' => max(0, (int) ($raw['default_template_id'] ?? 0)),
        ];
    }

    public static function token(int $destinationId): string
    {
        $destination = self::get($destinationId);
        if (!$destination) {
            return '';
        }
        return Crypto::decrypt((string) $destination->credentials_enc);
    }

    public static function tokenConfigured(object $destination): bool
    {
        return str_starts_with((string) $destination->credentials_enc, 'wctbp-enc:v1:')
            && Crypto::decrypt((string) $destination->credentials_enc) !== '';
    }

    /**
     * Creates or updates a destination. Empty token on update keeps the stored token.
     *
     * @param array<string, mixed> $input
     * @return array{ok:bool, id?:int, error?:string}
     */
    public static function save(array $input): array
    {
        global $wpdb;
        $id = (int) ($input['id'] ?? 0);
        $provider = sanitize_key((string) ($input['provider'] ?? ''));
        $label = trim(sanitize_text_field(wp_unslash((string) ($input['label'] ?? ''))));
        $chatId = trim(sanitize_text_field(wp_unslash((string) ($input['chat_id'] ?? ''))));
        $token = trim((string) ($input['token'] ?? ''));
        $active = !empty($input['is_active']) ? 1 : 0;
        $auto = !empty($input['auto_publish_new']) ? 1 : 0;
        $action = sanitize_key((string) ($input['out_of_stock_action'] ?? 'label'));
        $templateId = max(0, (int) ($input['default_template_id'] ?? 0));

        if (!in_array($provider, Plugin::providers(), true)) {
            return ['ok' => false, 'error' => __('پیام‌رسان انتخاب‌شده معتبر نیست.', 'woo-telegram-bale-publisher')];
        }
        if ($label === '' || mb_strlen($label) > 190) {
            return ['ok' => false, 'error' => __('نام مقصد الزامی است و نباید بیش از ۱۹۰ کاراکتر باشد.', 'woo-telegram-bale-publisher')];
        }
        if ($chatId === '' || !preg_match('/^@?[A-Za-z0-9_.-]{2,190}$/', $chatId)) {
            return ['ok' => false, 'error' => __('شناسه کانال (chat_id) معتبر نیست؛ نمونه: -1001234567890 یا @channelname', 'woo-telegram-bale-publisher')];
        }
        if (!in_array($action, self::OUT_OF_STOCK, true)) {
            $action = 'label';
        }
        if ($templateId > 0) {
            $template = Templates::get($templateId);
            if (!$template || (int) $template->is_active !== 1 || !in_array((string) $template->provider, ['', $provider], true)) {
                return ['ok' => false, 'error' => __('قالب پیش‌فرض انتخاب‌شده برای این پیام‌رسان معتبر یا فعال نیست.', 'woo-telegram-bale-publisher')];
            }
        }

        $existing = $id > 0 ? self::get($id) : null;
        if ($id > 0 && !$existing) {
            return ['ok' => false, 'error' => __('مقصد موردنظر پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if ($existing && (string) $existing->provider !== $provider) {
            return ['ok' => false, 'error' => __('پیام‌رسان یک مقصد موجود قابل تغییر نیست؛ مقصد جدید بسازید.', 'woo-telegram-bale-publisher')];
        }

        $encrypted = (string) ($existing->credentials_enc ?? '');
        if ($token !== '') {
            if (!Crypto::available()) {
                return ['ok' => false, 'error' => __('رمزنگاری امن در دسترس نیست؛ توکن ذخیره نشد. کلید امنیتی وردپرس و افزونه Sodium را بررسی کنید.', 'woo-telegram-bale-publisher')];
            }
            if (strlen($token) < 10 || strlen($token) > 512 || !preg_match('/^[A-Za-z0-9:_-]+$/', $token)) {
                return ['ok' => false, 'error' => __('توکن ربات معتبر نیست.', 'woo-telegram-bale-publisher')];
            }
            $encrypted = Crypto::encrypt($token);
            if ($encrypted === '') {
                return ['ok' => false, 'error' => __('رمزنگاری توکن ناموفق بود؛ توکن ذخیره نشد.', 'woo-telegram-bale-publisher')];
            }
        } elseif (!$existing || $encrypted === '') {
            return ['ok' => false, 'error' => __('توکن ربات برای مقصد جدید الزامی است.', 'woo-telegram-bale-publisher')];
        }

        $duplicate = self::findByProviderChat($provider, $chatId);
        if ($duplicate && (int) $duplicate->id !== $id) {
            return ['ok' => false, 'error' => __('این کانال قبلاً برای همین پیام‌رسان ثبت شده است.', 'woo-telegram-bale-publisher')];
        }

        $now = Plugin::nowUtc();
        $settings = [
            'out_of_stock_action' => $action,
            'default_template_id' => $templateId,
        ];
        $data = [
            'provider' => $provider,
            'label' => $label,
            'chat_id' => $chatId,
            'credentials_enc' => $encrypted,
            'settings_json' => wp_json_encode($settings, JSON_UNESCAPED_UNICODE),
            'is_active' => $active,
            'auto_publish_new' => $auto,
            'updated_at' => $now,
        ];
        $formats = ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s'];

        if ($existing) {
            $tokenChanged = $token !== '' || (string) $existing->chat_id !== $chatId;
            if ($tokenChanged) {
                $data['verified_at'] = null;
                $data['last_test_status'] = 'unverified';
                $data['last_test_message'] = null;
                $data['last_tested_at'] = null;
                $formats[] = '%s';
                $formats[] = '%s';
                $formats[] = '%s';
                $formats[] = '%s';
            }
            $saved = $wpdb->update(Plugin::table('destinations'), $data, ['id' => $id], $formats, ['%d']);
            if ($saved === false) {
                return ['ok' => false, 'error' => __('ذخیره مقصد ناموفق بود.', 'woo-telegram-bale-publisher')];
            }
            Events::log('destination_updated', 'info', 'مقصد به‌روزرسانی شد.', ['destination_id' => $id]);
            return ['ok' => true, 'id' => $id];
        }

        $data['created_by'] = get_current_user_id();
        $data['created_at'] = $now;
        $data['last_test_status'] = 'unverified';
        $formats[] = '%d';
        $formats[] = '%s';
        $formats[] = '%s';
        $inserted = $wpdb->insert(Plugin::table('destinations'), $data, $formats);
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ساخت مقصد ناموفق بود.', 'woo-telegram-bale-publisher')];
        }
        $newId = (int) $wpdb->insert_id;
        Events::log('destination_created', 'info', 'مقصد جدید ساخته شد.', ['destination_id' => $newId]);
        return ['ok' => true, 'id' => $newId];
    }

    public static function recordTest(int $id, bool $ok, string $status, string $message): void
    {
        global $wpdb;
        $status = in_array($status, ['verified', 'failed', 'unverified', 'needs_reconnect'], true) ? $status : 'failed';
        $now = Plugin::nowUtc();
        $wpdb->update(Plugin::table('destinations'), [
            'verified_at' => $ok ? $now : null,
            'last_test_status' => $status,
            'last_test_message' => Crypto::redact($message, ''),
            'last_tested_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id], ['%s', '%s', '%s', '%s', '%s'], ['%d']);
    }

    public static function setActive(int $id, bool $active): void
    {
        global $wpdb;
        $now = Plugin::nowUtc();
        $lock = 'wctbp_dest_' . $id;
        $locked = Queue::acquireLock($lock, 5);
        try {
            $wpdb->update(
                Plugin::table('destinations'),
                ['is_active' => $active ? 1 : 0, 'updated_at' => $now],
                ['id' => $id],
                ['%d', '%s'],
                ['%d']
            );
            if (!$active) {
                $wpdb->query($wpdb->prepare(
                    'UPDATE ' . Plugin::table('jobs') . " SET status = 'canceled', active_dedupe_key = NULL, result_code = 'destination_disabled', updated_at = %s WHERE destination_id = %d AND status = 'pending'",
                    $now,
                    $id
                ));
            }
        } finally {
            if ($locked) {
                Queue::releaseLock($lock);
            }
        }
    }

    /**
     * Deletes a destination together with its local state rows and cancels
     * its pending jobs. Event history is kept (references become decorative).
     *
     * @return array{ok:bool, error?:string}
     */
    public static function delete(int $id): array
    {
        global $wpdb;
        $lock = 'wctbp_dest_' . $id;
        if (!Queue::acquireLock($lock, 10)) {
            return ['ok' => false, 'error' => __('مقصد در حال پردازش است؛ چند لحظه بعد دوباره برای حذف تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $destination = self::get($id);
            if (!$destination) {
                return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
            }
            $now = Plugin::nowUtc();
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . Plugin::table('jobs') . " SET status = 'canceled', active_dedupe_key = NULL, result_code = 'destination_deleted', updated_at = %s WHERE destination_id = %d AND status IN ('pending','running')",
                $now,
                $id
            ));
            $wpdb->delete(Plugin::table('product_state'), ['destination_id' => $id], ['%d']);
            $wpdb->delete(Plugin::table('destinations'), ['id' => $id], ['%d']);
            Events::log('destination_deleted', 'info', 'مقصد حذف شد.', ['destination_id' => $id]);
            return ['ok' => true];
        } finally {
            Queue::releaseLock($lock);
        }
    }
}
