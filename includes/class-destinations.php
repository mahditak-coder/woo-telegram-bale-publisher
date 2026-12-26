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
    public const STATUS_ACTIONS = ['delete', 'keep'];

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
    public static function rawSettings(object $destination): array
    {
        $raw = json_decode((string) ($destination->settings_json ?? ''), true);
        return is_array($raw) ? $raw : [];
    }

    /** @return array<string, mixed> */
    public static function settings(object $destination): array
    {
        $raw = self::rawSettings($destination);
        $action = (string) ($raw['out_of_stock_action'] ?? 'label');
        if (!in_array($action, self::OUT_OF_STOCK, true)) {
            $action = 'label';
        }
        $statusAction = (string) ($raw['non_publish_action'] ?? 'delete');
        if (!in_array($statusAction, self::STATUS_ACTIONS, true)) {
            $statusAction = 'delete';
        }
        $isTelegram = (string) ($destination->provider ?? '') === 'telegram';
        $routeMode = $isTelegram ? self::sanitizeRouteMode((string) ($raw['route_mode'] ?? Transport::ROUTE_DIRECT)) : Transport::ROUTE_DIRECT;
        $workerUrl = $isTelegram && $routeMode === Transport::ROUTE_WORKER
            ? Transport::validateWorkerUrl((string) ($raw['worker_url'] ?? ''))
            : '';
        $workerConfigured = $isTelegram
            && $routeMode === Transport::ROUTE_WORKER
            && (string) ($raw['worker_secret_enc'] ?? '') !== '';
        return [
            'out_of_stock_action' => $action,
            'default_template_id' => max(0, (int) ($raw['default_template_id'] ?? 0)),
            'republish_on_media_change' => !empty($raw['republish_on_media_change']) ? 1 : 0,
            'non_publish_action' => $statusAction,
            'route_mode' => $routeMode,
            'worker_url' => $workerUrl,
            'worker_secret_configured' => $workerConfigured,
        ];
    }

    public static function sanitizeRouteMode(string $mode): string
    {
        $mode = sanitize_key($mode);
        return in_array($mode, Transport::routeModes(), true) ? $mode : Transport::ROUTE_DIRECT;
    }

    /**
     * Transport route for a destination. Bale always stays on its direct API.
     *
     * @return array<string, mixed>
     */
    public static function routeContext(object $destination): array
    {
        $provider = (string) ($destination->provider ?? '');
        if ($provider !== 'telegram') {
            return ['provider' => $provider, 'mode' => Transport::ROUTE_DIRECT];
        }
        $raw = self::rawSettings($destination);
        $mode = self::sanitizeRouteMode((string) ($raw['route_mode'] ?? Transport::ROUTE_DIRECT));
        if ($mode === Transport::ROUTE_WORKER) {
            return [
                'provider' => 'telegram',
                'mode' => $mode,
                'worker_url' => Transport::validateWorkerUrl((string) ($raw['worker_url'] ?? '')),
                'secret' => Crypto::decrypt((string) ($raw['worker_secret_enc'] ?? '')),
            ];
        }
        return ['provider' => 'telegram', 'mode' => $mode];
    }

    /**
     * Stable fingerprint of the configured Telegram route. Used to reject a
     * stale connection test result after the route was changed.
     */
    public static function routeFingerprint(object $destination): string
    {
        $raw = self::rawSettings($destination);
        return hash('sha256', (string) wp_json_encode([
            'provider' => (string) ($destination->provider ?? ''),
            'route_mode' => self::sanitizeRouteMode((string) ($raw['route_mode'] ?? Transport::ROUTE_DIRECT)),
            'worker_url' => (string) ($raw['worker_url'] ?? ''),
            'worker_secret_enc' => (string) ($raw['worker_secret_enc'] ?? ''),
        ]));
    }

    /**
     * Switches a Telegram destination back to the direct Telegram Bot API and
     * clears any stored Worker URL/secret. Verification is reset because the
     * route changed.
     *
     * @return array{ok:bool, changed?:bool, error?:string}
     */
    public static function setRouteDirect(int $id): array
    {
        global $wpdb;
        if ($id < 1) {
            return ['ok' => false, 'error' => __('کانال پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        $lock = 'wctbp_dest_' . $id;
        if (!self::lockDestination($id, 5)) {
            return ['ok' => false, 'error' => __('کانال در حال پردازش است؛ چند لحظه بعد دوباره تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $destination = self::get($id);
            if (!$destination) {
                return ['ok' => false, 'error' => __('کانال پیدا نشد.', 'woo-telegram-bale-publisher')];
            }
            if ((string) $destination->provider !== 'telegram') {
                return ['ok' => false, 'error' => __('بازگشت به اتصال مستقیم فقط برای کانال‌های تلگرام است؛ کانال بله همیشه مستقیماً به API بله متصل می‌شود.', 'woo-telegram-bale-publisher')];
            }
            $raw = self::rawSettings($destination);
            $before = self::routeFingerprint($destination);
            unset($raw['route_mode'], $raw['worker_url'], $raw['worker_secret_enc']);
            $raw['route_mode'] = Transport::ROUTE_DIRECT;
            $now = Plugin::nowUtc();
            $saved = $wpdb->update(
                Plugin::table('destinations'),
                [
                    'settings_json' => (string) wp_json_encode($raw, JSON_UNESCAPED_UNICODE),
                    'verified_at' => null,
                    'last_test_status' => 'unverified',
                    'last_test_message' => null,
                    'last_tested_at' => null,
                    'updated_at' => $now,
                ],
                ['id' => $id],
                ['%s', '%s', '%s', '%s', '%s', '%s'],
                ['%d']
            );
            if ($saved === false) {
                return ['ok' => false, 'error' => __('ذخیره تغییر مسیر اتصال ناموفق بود.', 'woo-telegram-bale-publisher')];
            }
            $after = self::routeFingerprint((object) array_merge((array) $destination, [
                'settings_json' => (string) wp_json_encode($raw, JSON_UNESCAPED_UNICODE),
            ]));
            $changed = $before !== $after;
            Events::log(
                'destination_updated',
                'info',
                __('مسیر اتصال تلگرام بررسی/تغییر شد؛ تست اتصال واقعی دوباره لازم است.', 'woo-telegram-bale-publisher'),
                ['destination_id' => $id, 'route_mode' => Transport::ROUTE_DIRECT]
            );
            return ['ok' => true, 'changed' => $changed];
        } finally {
            Queue::releaseLock($lock);
        }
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
     * Effective connection status, accounting for an AUTH_KEY change or a
     * corrupt stored token even before the next manual connection test.
     */
    public static function connectionStatus(object $destination): string
    {
        if (!self::tokenConfigured($destination)) {
            return 'needs_reconnect';
        }
        $status = (string) ($destination->last_test_status ?? '');
        return in_array($status, ['verified', 'failed', 'unverified', 'needs_reconnect'], true)
            ? $status
            : 'unverified';
    }

    public static function markNeedsReconnect(int $id, string $message = ''): void
    {
        global $wpdb;
        if ($id < 1) {
            return;
        }
        $now = Plugin::nowUtc();
        $wpdb->update(
            Plugin::table('destinations'),
            [
                'verified_at' => null,
                'last_test_status' => 'needs_reconnect',
                'last_test_message' => $message !== ''
                    ? Crypto::redact($message)
                    : __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ توکن ربات را دوباره وارد و اتصال را تست کنید.', 'woo-telegram-bale-publisher'),
                'updated_at' => $now,
            ],
            ['id' => $id],
            ['%s', '%s', '%s', '%s'],
            ['%d']
        );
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
        $republishMedia = !empty($input['republish_on_media_change']) ? 1 : 0;
        $nonPublish = sanitize_key((string) ($input['non_publish_action'] ?? 'delete'));
        $routeModeInput = isset($input['route_mode']) ? sanitize_key((string) $input['route_mode']) : '';
        $workerUrlInput = trim(sanitize_text_field(wp_unslash((string) ($input['worker_url'] ?? ''))));
        $workerSecretInput = trim((string) ($input['worker_secret'] ?? ''));

        if (!in_array($provider, Plugin::providers(), true)) {
            return ['ok' => false, 'error' => __('پیام‌رسان انتخاب‌شده معتبر نیست.', 'woo-telegram-bale-publisher')];
        }
        if ($label === '' || Str::length($label) > 190) {
            return ['ok' => false, 'error' => __('نام مقصد الزامی است و نباید بیش از ۱۹۰ کاراکتر باشد.', 'woo-telegram-bale-publisher')];
        }
        if ($chatId === '' || !preg_match('/^@?[A-Za-z0-9_.-]{2,190}$/', $chatId)) {
            return ['ok' => false, 'error' => __('شناسه کانال (chat_id) معتبر نیست؛ نمونه: -1001234567890 یا @channelname', 'woo-telegram-bale-publisher')];
        }
        if (!in_array($action, self::OUT_OF_STOCK, true)) {
            $action = 'label';
        }
        if (!in_array($nonPublish, self::STATUS_ACTIONS, true)) {
            $nonPublish = 'delete';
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

        $lock = 'wctbp_dest_' . $id;
        $locked = false;
        if ($existing) {
            if (!self::lockDestination($id, 5)) {
                return ['ok' => false, 'error' => __('مقصد در حال پردازش است؛ چند لحظه بعد دوباره برای ذخیره تلاش کنید.', 'woo-telegram-bale-publisher')];
            }
            $locked = true;
        }
        try {
            if ($existing) {
                $fresh = self::get($id);
                if (!$fresh) {
                    return ['ok' => false, 'error' => __('مقصد موردنظر پیدا نشد.', 'woo-telegram-bale-publisher')];
                }
                if ((string) $fresh->provider !== $provider) {
                    return ['ok' => false, 'error' => __('پیام‌رسان یک مقصد موجود قابل تغییر نیست؛ مقصد جدید بسازید.', 'woo-telegram-bale-publisher')];
                }
                $existing = $fresh;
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
            } elseif (Crypto::decrypt($encrypted) === '') {
                return ['ok' => false, 'error' => __('توکن ذخیره‌شده قابل رمزگشایی نیست (برای نمونه پس از تغییر AUTH_KEY)؛ برای ذخیره باید توکن جدید ربات را وارد کنید.', 'woo-telegram-bale-publisher')];
            }

            $duplicate = self::findByProviderChat($provider, $chatId);
            if ($duplicate && (int) $duplicate->id !== $id) {
                return ['ok' => false, 'error' => __('این کانال قبلاً برای همین پیام‌رسان ثبت شده است.', 'woo-telegram-bale-publisher')];
            }

            $now = Plugin::nowUtc();
            $rawBefore = $existing ? self::rawSettings($existing) : [];
            $routeMode = self::sanitizeRouteMode((string) ($rawBefore['route_mode'] ?? Transport::ROUTE_DIRECT));
            $workerUrl = (string) ($rawBefore['worker_url'] ?? '');
            $workerSecretEnc = (string) ($rawBefore['worker_secret_enc'] ?? '');
            if ($provider === 'telegram') {
                if ($routeModeInput !== '') {
                    if (!in_array($routeModeInput, Transport::routeModes(), true)) {
                        return ['ok' => false, 'error' => __('مسیر اتصال تلگرام معتبر نیست.', 'woo-telegram-bale-publisher')];
                    }
                    $routeMode = $routeModeInput;
                }
                if ($routeMode === Transport::ROUTE_WORKER) {
                    $candidateUrl = $workerUrlInput !== '' ? $workerUrlInput : (string) ($rawBefore['worker_url'] ?? '');
                    $validatedUrl = Transport::validateWorkerUrl($candidateUrl);
                    if ($validatedUrl === '') {
                        return ['ok' => false, 'error' => __('نشانی Cloudflare Worker تلگرام باید یک نشانی HTTPS معتبر بدون query یا fragment باشد و نمی‌تواند دامنه تلگرام باشد.', 'woo-telegram-bale-publisher')];
                    }
                    $workerUrl = $validatedUrl;
                    if ($workerSecretInput !== '') {
                        if (!Crypto::available()) {
                            return ['ok' => false, 'error' => __('رمزنگاری امن در دسترس نیست؛ رمز Worker ذخیره نشد. کلید امنیتی وردپرس و افزونه Sodium را بررسی کنید.', 'woo-telegram-bale-publisher')];
                        }
                        if (!Transport::isValidSecret($workerSecretInput)) {
                            return ['ok' => false, 'error' => __('رمز مشترک Worker باید بین ۱۶ تا ۲۵۶ کاراکتر ASCII بدون فاصله باشد.', 'woo-telegram-bale-publisher')];
                        }
                        $encryptedSecret = Crypto::encrypt($workerSecretInput);
                        if ($encryptedSecret === '') {
                            return ['ok' => false, 'error' => __('رمزنگاری رمز Worker ناموفق بود؛ ذخیره انجام نشد.', 'woo-telegram-bale-publisher')];
                        }
                        $workerSecretEnc = $encryptedSecret;
                    } elseif ($workerSecretEnc === '') {
                        return ['ok' => false, 'error' => __('برای حالت Cloudflare Worker وارد کردن رمز مشترک Worker الزامی است.', 'woo-telegram-bale-publisher')];
                    }
                } else {
                    $workerUrl = '';
                    $workerSecretEnc = '';
                }
            } else {
                // Bale always uses its official direct API; Telegram route
                // fields are ignored and never stored for Bale.
                $routeMode = Transport::ROUTE_DIRECT;
                $workerUrl = '';
                $workerSecretEnc = '';
            }
            $routeChanged = $existing
                && (
                    self::sanitizeRouteMode((string) ($rawBefore['route_mode'] ?? Transport::ROUTE_DIRECT)) !== $routeMode
                    || (string) ($rawBefore['worker_url'] ?? '') !== $workerUrl
                    || (string) ($rawBefore['worker_secret_enc'] ?? '') !== $workerSecretEnc
                );
            $settings = [
                'out_of_stock_action' => $action,
                'default_template_id' => $templateId,
                'republish_on_media_change' => $republishMedia,
                'non_publish_action' => $nonPublish,
            ];
            if ($provider === 'telegram') {
                $settings['route_mode'] = $routeMode;
                $settings['worker_url'] = $workerUrl;
                $settings['worker_secret_enc'] = $workerSecretEnc;
            }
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
                $tokenChanged = $token !== '' || (string) $existing->chat_id !== $chatId || $routeChanged;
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
                if ($active === 0) {
                    $wpdb->query($wpdb->prepare(
                        'UPDATE ' . Plugin::table('jobs') . " SET status = 'canceled', active_dedupe_key = NULL, result_code = 'destination_disabled', updated_at = %s WHERE destination_id = %d AND status = 'pending'",
                        $now,
                        $id
                    ));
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
        } finally {
            if ($locked) {
                Queue::releaseLock($lock);
            }
        }
    }

    public static function recordTest(int $id, bool $ok, string $status, string $message, string $knownToken = '', string $expectedCredentials = '', string $expectedRouteFingerprint = ''): void
    {
        global $wpdb;
        $status = in_array($status, ['verified', 'failed', 'unverified', 'needs_reconnect'], true) ? $status : 'failed';
        if ($status === 'needs_reconnect') {
            $ok = false;
        }
        if ($expectedCredentials !== '' || $expectedRouteFingerprint !== '') {
            $current = self::get($id);
            $staleCredentials = $expectedCredentials !== '' && (!$current || !hash_equals((string) $current->credentials_enc, $expectedCredentials));
            $staleRoute = $expectedRouteFingerprint !== '' && (!$current || !hash_equals(self::routeFingerprint($current), $expectedRouteFingerprint));
            if (!$current || $staleCredentials || $staleRoute) {
                // A slow connection test finished after the token, chat or
                // Telegram route was changed (or the destination was
                // deleted); never mark the new configuration as verified
                // using the old test result.
                return;
            }
        }
        $now = Plugin::nowUtc();
        $wpdb->update(Plugin::table('destinations'), [
            'verified_at' => $ok ? $now : null,
            'last_test_status' => $status,
            'last_test_message' => Crypto::redact($message, $knownToken),
            'last_tested_at' => $now,
            'updated_at' => $now,
        ], ['id' => $id], ['%s', '%s', '%s', '%s', '%s'], ['%d']);
    }

    /**
     * @return array{ok:bool, error?:string, canceled?:int}
     */
    public static function setActive(int $id, bool $active): array
    {
        global $wpdb;
        if ($id < 1) {
            return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        $lock = 'wctbp_dest_' . $id;
        if (!self::lockDestination($id, 5)) {
            return ['ok' => false, 'error' => __('مقصد در حال پردازش است؛ چند لحظه بعد دوباره برای تغییر وضعیت تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $destination = self::get($id);
            if (!$destination) {
                return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
            }
            if ($active && !self::tokenConfigured($destination)) {
                return ['ok' => false, 'error' => __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ پیش از فعال‌سازی، توکن ربات را دوباره وارد و ذخیره کنید.', 'woo-telegram-bale-publisher')];
            }
            $now = Plugin::nowUtc();
            $updated = $wpdb->update(
                Plugin::table('destinations'),
                ['is_active' => $active ? 1 : 0, 'updated_at' => $now],
                ['id' => $id],
                ['%d', '%s'],
                ['%d']
            );
            if ($updated === false) {
                return ['ok' => false, 'error' => __('تغییر وضعیت مقصد ناموفق بود.', 'woo-telegram-bale-publisher')];
            }
            $canceled = 0;
            if (!$active) {
                $canceled = (int) $wpdb->query($wpdb->prepare(
                    'UPDATE ' . Plugin::table('jobs') . " SET status = 'canceled', active_dedupe_key = NULL, result_code = 'destination_disabled', updated_at = %s WHERE destination_id = %d AND status = 'pending'",
                    $now,
                    $id
                ));
            }
            return ['ok' => true, 'canceled' => $canceled];
        } finally {
            Queue::releaseLock($lock);
        }
    }

    /**
     * Deletes a destination together with its local state rows and cancels
     * its pending jobs. Ambiguous running jobs are preserved as "unknown" so
     * they are never silently hidden. Event history is kept (references become
     * decorative).
     *
     * @return array{ok:bool, error?:string}
     */
    public static function delete(int $id): array
    {
        global $wpdb;
        if ($id < 1) {
            return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        $lock = 'wctbp_dest_' . $id;
        if (!self::lockDestination($id, 10)) {
            return ['ok' => false, 'error' => __('مقصد در حال پردازش است؛ چند لحظه بعد دوباره برای حذف تلاش کنید.', 'woo-telegram-bale-publisher')];
        }
        try {
            $destination = self::get($id);
            if (!$destination) {
                return ['ok' => false, 'error' => __('مقصد پیدا نشد.', 'woo-telegram-bale-publisher')];
            }
            $now = Plugin::nowUtc();
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . Plugin::table('jobs') . " SET status = 'canceled', active_dedupe_key = NULL, result_code = 'destination_deleted', updated_at = %s WHERE destination_id = %d AND status = 'pending'",
                $now,
                $id
            ));
            $ambiguous = __('مقصد هنگام اجرای کار حذف شد؛ نتیجه راه دور نامشخص است و کانال باید دستی بررسی شود.', 'woo-telegram-bale-publisher');
            $wpdb->query($wpdb->prepare(
                'UPDATE ' . Plugin::table('jobs') . " SET status = 'unknown', active_dedupe_key = NULL, result_code = 'destination_deleted_ambiguous', last_error = %s, next_attempt_at = NULL, lease_owner = '', lease_expires_at = NULL, updated_at = %s WHERE destination_id = %d AND status = 'running'",
                $ambiguous,
                $now,
                $id
            ));
            if (class_exists(Schedules::class)) {
                Schedules::cancelForDestination($id, 'destination_deleted');
            }
            $wpdb->delete(Plugin::table('product_state'), ['destination_id' => $id], ['%d']);
            $wpdb->delete(Plugin::table('destinations'), ['id' => $id], ['%d']);
            Events::log('destination_deleted', 'info', 'مقصد حذف شد.', ['destination_id' => $id]);
            return ['ok' => true];
        } finally {
            Queue::releaseLock($lock);
        }
    }

    /**
     * Acquires the per-destination advisory lock. Filterable only to keep
     * deterministic lock-contention tests fast; production keeps blocking
     * timeouts so concurrent mutation/delivery serializes.
     */
    private static function lockDestination(int $id, int $timeout): bool
    {
        $timeout = (int) apply_filters('wctbp_destination_lock_timeout', $timeout, $id);
        return Queue::acquireLock('wctbp_dest_' . $id, max(0, $timeout));
    }
}
