<?php
/**
 * Message templates and deterministic server-side rendering.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Templates
{
    public const CAPTION_LIMIT = 1024;
    public const TEXT_LIMIT = 4096;
    public const MAX_BODY = 4000;
    public const CTA_OPTION = 'wctbp_cta_text';

    /** @return array<string, array{name:string, body:string}> */
    public static function defaults(): array
    {
        return [
            'standard' => [
                'name' => __('معرفی استاندارد محصول', 'woo-telegram-bale-publisher'),
                'body' => __("✨ {title}\n\n{short_description}\n\n{price_block}\n📦 وضعیت: {stock_status}\n🏷 دسته: {categories}\n🔖 کد: {sku}\n\n{cta}\n\n{hashtags}", 'woo-telegram-bale-publisher'),
            ],
            'sale' => [
                'name' => __('پیشنهاد تخفیف‌دار', 'woo-telegram-bale-publisher'),
                'body' => __("🔥 پیشنهاد ویژه: {title}\n\n{short_description}\n\n{price_block}\n📦 وضعیت: {stock_status}\n\n{cta}\n\n{hashtags}", 'woo-telegram-bale-publisher'),
            ],
            'short' => [
                'name' => __('پیام کوتاه', 'woo-telegram-bale-publisher'),
                'body' => __("⚡ {title}\n{price_block}\n📦 {stock_status}\n\n{cta}", 'woo-telegram-bale-publisher'),
            ],
        ];
    }

    /**
     * Previous v1.1.0 built-in bodies, kept only to recognize untouched
     * system templates during upgrade. User-edited templates are preserved.
     *
     * @return array<string, string>
     */
    private static function legacyDefaults(): array
    {
        return [
            'standard' => "✨ {title}\n\n{short_description}\n\n💳 قیمت: {price}\n📦 وضعیت: {stock_status}\n🏷 دسته: {categories}\n🔖 کد: {sku}\n\n{cta}\n🔗 {link}\n\n{hashtags}",
            'sale' => "🔥 پیشنهاد ویژه: {title}\n\n{short_description}\n\n💳 قیمت با تخفیف: {price}\n🏷 قیمت قبلی: {regular_price}\n📉 تخفیف: {discount_percent}٪\n📦 وضعیت: {stock_status}\n\n{cta}\n🔗 {link}\n\n{hashtags}",
            'short' => "⚡ {title}\n💳 {price} · {stock_status}\n\n{cta}\n🔗 {link}",
        ];
    }

    /**
     * Upgrades only untouched built-in templates to the v1.2.0 single-path
     * defaults. Custom templates and edited system templates are untouched.
     */
    public static function upgradeDefaults(): int
    {
        global $wpdb;
        $table = Plugin::table('templates');
        $legacy = self::legacyDefaults();
        $now = Plugin::nowUtc();
        $updated = 0;
        foreach (self::defaults() as $slug => $default) {
            $row = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM {$table} WHERE provider = '' AND slug = %s AND is_system = 1",
                $slug
            ));
            if (!$row) {
                continue;
            }
            $current = trim((string) $row->body);
            if ($current === trim((string) $default['body'])) {
                continue;
            }
            if (!isset($legacy[$slug]) || $current !== trim($legacy[$slug])) {
                continue;
            }
            $wpdb->update($table, [
                'name' => $default['name'],
                'body' => $default['body'],
                'updated_at' => $now,
            ], ['id' => (int) $row->id], ['%s', '%s', '%s'], ['%d']);
            $updated++;
        }
        return $updated;
    }

    public static function ensureDefaults(): void
    {
        global $wpdb;
        $table = Plugin::table('templates');
        $now = Plugin::nowUtc();
        foreach (self::defaults() as $slug => $default) {
            $exists = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT id FROM {$table} WHERE provider = '' AND slug = %s",
                $slug
            ));
            if ($exists > 0) {
                continue;
            }
            $wpdb->insert($table, [
                'provider' => '',
                'slug' => $slug,
                'name' => $default['name'],
                'body' => $default['body'],
                'is_system' => 1,
                'is_active' => 1,
                'created_by' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ], ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s']);
        }
    }

    /** @return object[] */
    public static function all(bool $activeOnly = false, string $provider = ''): array
    {
        global $wpdb;
        $table = Plugin::table('templates');
        $where = [];
        $args = [];
        if ($activeOnly) {
            $where[] = 'is_active = 1';
        }
        if (in_array($provider, Plugin::providers(), true)) {
            $where[] = "provider IN ('', %s)";
            $args[] = $provider;
        }
        $sql = "SELECT * FROM {$table}";
        if ($where) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= ' ORDER BY is_system DESC, provider ASC, id ASC';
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
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('templates') . ' WHERE id = %d', $id));
        return $row ?: null;
    }

    public static function bySlug(string $slug, string $provider = ''): ?object
    {
        global $wpdb;
        $table = Plugin::table('templates');
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE slug = %s AND (provider = %s OR provider = '') ORDER BY provider = %s DESC, id ASC LIMIT 1",
            $slug,
            $provider,
            $provider
        ));
        return $row ?: null;
    }

    /** @return array{ok:bool, id?:int, error?:string} */
    public static function save(array $input): array
    {
        global $wpdb;
        $id = (int) ($input['id'] ?? 0);
        $name = trim(sanitize_text_field(wp_unslash((string) ($input['name'] ?? ''))));
        $provider = sanitize_key((string) ($input['provider'] ?? ''));
        $body = self::sanitizeBody((string) ($input['body'] ?? ''));
        $active = !empty($input['is_active']) ? 1 : 0;

        if ($name === '' || Str::length($name) > 190) {
            return ['ok' => false, 'error' => __('نام قالب الزامی است و نباید بیش از ۱۹۰ کاراکتر باشد.', 'woo-telegram-bale-publisher')];
        }
        if ($provider !== '' && !in_array($provider, Plugin::providers(), true)) {
            return ['ok' => false, 'error' => __('پیام‌رسان قالب نامعتبر است.', 'woo-telegram-bale-publisher')];
        }
        if ($body === '') {
            return ['ok' => false, 'error' => __('متن قالب خالی است.', 'woo-telegram-bale-publisher')];
        }
        if (Str::length($body) > self::MAX_BODY) {
            /* translators: %d: maximum template body length in characters. */
            return ['ok' => false, 'error' => sprintf(__('متن قالب نباید بیش از %d کاراکتر باشد.', 'woo-telegram-bale-publisher'), self::MAX_BODY)];
        }
        $unknown = self::unknownTokens($body);
        if ($unknown) {
            return ['ok' => false, 'error' => __('متغیرهای ناشناخته در قالب: ', 'woo-telegram-bale-publisher') . implode('، ', array_map(static fn ($token) => '{' . $token . '}', $unknown))];
        }
        $now = Plugin::nowUtc();
        if ($id > 0) {
            $existing = self::get($id);
            if (!$existing) {
                return ['ok' => false, 'error' => __('قالب پیدا نشد.', 'woo-telegram-bale-publisher')];
            }
            if ((int) $existing->is_system === 1 && $provider !== (string) $existing->provider) {
                return ['ok' => false, 'error' => __('دامنه پیام‌رسان قالب سیستمی قابل تغییر نیست.', 'woo-telegram-bale-publisher')];
            }
            $updated = $wpdb->update(Plugin::table('templates'), [
                'provider' => $provider,
                'name' => $name,
                'body' => $body,
                'is_active' => $active,
                'updated_at' => $now,
            ], ['id' => $id], ['%s', '%s', '%s', '%d', '%s'], ['%d']);
            if ($updated === false) {
                return ['ok' => false, 'error' => __('ذخیره قالب ناموفق بود.', 'woo-telegram-bale-publisher')];
            }
            return ['ok' => true, 'id' => $id];
        }
        $slug = 'custom-' . strtolower(wp_generate_password(8, false));
        $inserted = $wpdb->insert(Plugin::table('templates'), [
            'provider' => $provider,
            'slug' => $slug,
            'name' => $name,
            'body' => $body,
            'is_system' => 0,
            'is_active' => $active,
            'created_by' => get_current_user_id(),
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s']);
        if (!$inserted) {
            return ['ok' => false, 'error' => __('ساخت قالب ناموفق بود.', 'woo-telegram-bale-publisher')];
        }
        return ['ok' => true, 'id' => (int) $wpdb->insert_id];
    }

    /** @return array{ok:bool, error?:string} */
    public static function delete(int $id): array
    {
        global $wpdb;
        $template = self::get($id);
        if (!$template) {
            return ['ok' => false, 'error' => __('قالب پیدا نشد.', 'woo-telegram-bale-publisher')];
        }
        if ((int) $template->is_system === 1) {
            return ['ok' => false, 'error' => __('قالب سیستمی حذف نمی‌شود؛ می‌توانید آن را ویرایش یا بازنشانی کنید.', 'woo-telegram-bale-publisher')];
        }
        $wpdb->delete(Plugin::table('templates'), ['id' => $id], ['%d']);
        return ['ok' => true];
    }

    public static function restoreDefaults(): int
    {
        global $wpdb;
        $table = Plugin::table('templates');
        $now = Plugin::nowUtc();
        $restored = 0;
        foreach (self::defaults() as $slug => $default) {
            $existing = self::bySlug($slug, '');
            if ($existing && (string) $existing->provider === '') {
                $wpdb->update($table, [
                    'name' => $default['name'],
                    'body' => $default['body'],
                    'is_active' => 1,
                    'updated_at' => $now,
                ], ['id' => (int) $existing->id], ['%s', '%s', '%d', '%s'], ['%d']);
            } else {
                $wpdb->insert($table, [
                    'provider' => '',
                    'slug' => $slug,
                    'name' => $default['name'],
                    'body' => $default['body'],
                    'is_system' => 1,
                    'is_active' => 1,
                    'created_by' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], ['%s', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s']);
            }
            $restored++;
        }
        return $restored;
    }

    public static function ctaText(): string
    {
        $value = trim((string) get_option(self::CTA_OPTION, ''));
        if ($value === '') {
            return __('برای مشاهده جزئیات و ثبت سفارش:', 'woo-telegram-bale-publisher');
        }
        return self::sanitizeBody($value);
    }

    public static function sanitizeBody(string $body): string
    {
        if (function_exists('strip_shortcodes')) {
            $body = strip_shortcodes($body);
        }
        $body = wp_strip_all_tags($body);
        $body = str_replace(["\r\n", "\r"], "\n", $body);
        $body = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $body) ?? '';
        $body = preg_replace("/\n{3,}/", "\n\n", $body) ?? $body;
        return trim($body);
    }

    /** @return array<int, string> */
    public static function variables(): array
    {
        return [
            'title', 'price', 'regular_price', 'discount_percent', 'price_block', 'stock_status', 'sku',
            'categories', 'short_description', 'description', 'attributes', 'link', 'cta',
            'shop_name', 'hashtags',
        ];
    }

    /** @return array<int, string> */
    public static function unknownTokens(string $body): array
    {
        if (!preg_match_all('/\{([a-zA-Z0-9_:.-]+)\}/', $body, $matches)) {
            return [];
        }
        $allowed = self::variables();
        $unknown = [];
        foreach (array_unique($matches[1]) as $token) {
            if (in_array($token, $allowed, true)) {
                continue;
            }
            if (str_starts_with($token, 'attribute:')) {
                $slug = substr($token, 10);
                if ($slug !== '' && preg_match('/^[a-zA-Z0-9_-]+$/', $slug)) {
                    continue;
                }
            }
            $unknown[] = $token;
        }
        return array_values(array_unique($unknown));
    }

    public static function resolveTemplate(int $productId, array $destination, int $explicitId = 0): array
    {
        $provider = (string) ($destination['provider'] ?? '');
        $warnings = [];
        $candidates = [];
        if ($explicitId > 0) {
            $candidates[] = [$explicitId, 'explicit'];
        }
        $parentId = self::parentProductId($productId);
        $providerTemplateId = 0;
        foreach (array_filter([$productId, $parentId]) as $scopeId) {
            $providerTemplateId = (int) get_post_meta($scopeId, '_wctbp_template_' . $provider, true);
            if ($providerTemplateId > 0) {
                break;
            }
        }
        if ($providerTemplateId > 0) {
            $candidates[] = [$providerTemplateId, 'product_provider'];
        }
        $storedId = 0;
        foreach (array_filter([$productId, $parentId]) as $scopeId) {
            $storedId = (int) get_post_meta($scopeId, '_wctbp_template_id', true);
            if ($storedId > 0) {
                break;
            }
        }
        if ($storedId > 0) {
            $candidates[] = [$storedId, 'product'];
        }
        $destTemplate = (int) ($destination['settings']['default_template_id'] ?? 0);
        if ($destTemplate > 0) {
            $candidates[] = [$destTemplate, 'destination'];
        }
        foreach ($candidates as [$id, $source]) {
            $template = self::get($id);
            if ($template && (int) $template->is_active === 1 && in_array((string) $template->provider, ['', $provider], true)) {
                return ['template' => $template, 'warnings' => $warnings];
            }
            if ($explicitId > 0 && $source === 'explicit') {
                $warnings[] = __('قالب انتخاب‌شده فعال یا برای این پیام‌رسان مجاز نیست؛ قالب پیش‌فرض استفاده می‌شود.', 'woo-telegram-bale-publisher');
            }
        }
        $standard = self::bySlug('standard', $provider);
        if ($standard && (int) $standard->is_active === 1) {
            return ['template' => $standard, 'warnings' => $warnings];
        }
        $warnings[] = __('هیچ قالب فعالی پیدا نشد.', 'woo-telegram-bale-publisher');
        return ['template' => null, 'warnings' => $warnings];
    }

    public static function providerSupportsButton(string $provider): bool
    {
        if (!class_exists(Providers::class)) {
            return false;
        }
        $instance = Providers::get($provider);
        return $instance instanceof Provider && $instance->supports('inline_url');
    }

    private static function emptyMedia(): array
    {
        return [
            'mode' => 'text',
            'has_media' => false,
            'caption_limit' => self::TEXT_LIMIT,
            'photo' => ['ok' => false, 'id' => 0, 'url' => '', 'file' => '', 'present' => false, 'error' => ''],
            'video' => ['ok' => false, 'id' => 0, 'url' => '', 'present' => false, 'error' => ''],
            'warnings' => [],
            'identity' => 'text',
        ];
    }

    /**
     * Renders the exact provider-ready payload for one product/destination.
     *
     * Single primary purchase path:
     * - Provider supports inline buttons: the primary CTA button is the only
     *   purchase path (no duplicate text link) unless a custom template/caption
     *   explicitly contains a product link; then the short text link is kept
     *   and no redundant button is added.
     * - Provider lacks inline buttons: one short clickable text link is used.
     *
     * @param mixed $product
     * @param array<string, mixed> $destination
     * @param string|null $templateBodyOverride Optional unsaved template body used only for live previews.
     * @return array{ok:bool, text:string, visible_text:string, error:string, warnings:string[], mode:string, media:array, media_identity:string, template_id:int, limit:int, length:int, price:float, link:string, button_url:string, button_text:string, button_supported:bool, path:string, has_button:bool}
     */
    public static function renderForProduct($product, array $destination, int $templateId = 0, string $override = '', bool $forceTextLink = false, ?string $templateBodyOverride = null): array
    {
        $provider = (string) ($destination['provider'] ?? '');
        if (!in_array($provider, Plugin::providers(), true)) {
            return self::fail(__('پیام‌رسان مقصد معتبر نیست.', 'woo-telegram-bale-publisher'));
        }
        if (!$product instanceof \WC_Product) {
            return self::fail(__('محصول موجود نیست.', 'woo-telegram-bale-publisher'));
        }
        $media = Media::forProduct($product);
        $mode = (string) $media['mode'];
        $limit = (int) $media['caption_limit'];
        $warnings = (array) $media['warnings'];
        $price = Price::forProduct($product);
        if (empty($price['ok'])) {
            return self::fail((string) ($price['error'] ?? __('قیمت معتبر محصول پیدا نشد.', 'woo-telegram-bale-publisher')), $media, $limit);
        }
        $values = self::values($product, $provider, $price, $media);
        $link = (string) ($values['link'] ?? '');
        $rawUrls = self::rawProductUrls($product, $provider);
        if ($link === '' || !Media::isHttpUrl($link)) {
            return self::fail(__('نشانی محصول برای ساخت لینک معتبر نیست.', 'woo-telegram-bale-publisher'), $media, $limit, $warnings, (float) $price['price']);
        }
        $linkWarning = self::publicLinkWarning($link);
        if ($linkWarning !== '') {
            $warnings[] = $linkWarning;
        }
        $outOfStock = !$product->is_in_stock();
        $action = (string) ($destination['settings']['out_of_stock_action'] ?? 'label');
        $outNote = ($outOfStock && $action === 'label') ? __('⛔ ناموجود', 'woo-telegram-bale-publisher') : '';
        $supportsButton = self::providerSupportsButton($provider);
        $allowButton = $supportsButton && !$forceTextLink;
        if (array_key_exists('is_active', $destination) && (int) $destination['is_active'] !== 1) {
            $warnings[] = __('مقصد غیرفعال است؛ پیش‌نمایش نمایش داده می‌شود اما انتشار انجام نمی‌شود.', 'woo-telegram-bale-publisher');
        }
        if (($destination['connection_status'] ?? '') === 'needs_reconnect') {
            $warnings[] = __('اتصال این مقصد نیازمند اتصال مجدد و تست دوباره است؛ تا آن زمان انتشار قابل اعتماد نیست.', 'woo-telegram-bale-publisher');
        }

        $caption = trim($override);
        $captionScopes = array_filter([(int) $product->get_id(), self::parentProductId((int) $product->get_id())]);
        if ($caption === '') {
            foreach ($captionScopes as $scopeId) {
                $caption = trim((string) get_post_meta($scopeId, Media::META_CAPTION . '_' . $provider, true));
                if ($caption !== '') {
                    break;
                }
            }
        }
        if ($caption === '') {
            foreach ($captionScopes as $scopeId) {
                $caption = trim((string) get_post_meta($scopeId, Media::META_CAPTION, true));
                if ($caption !== '') {
                    break;
                }
            }
        }
        if ($caption !== '') {
            $rawCaption = self::sanitizeBody($caption);
            if ($rawCaption === '' || $link === '') {
                return self::fail(__('متن شخصی‌سازی‌شده یا لینک محصول معتبر نیست.', 'woo-telegram-bale-publisher'), $media, $limit, $warnings, (float) $price['price']);
            }
            $hasExplicitLink = self::sourceHasProductLink($rawCaption, $rawUrls);
            $useButton = $allowButton && !$hasExplicitLink;
            $text = self::renderSource($rawCaption, [], $provider, $link, $rawUrls);
            if (!$hasExplicitLink && !$useButton) {
                $text = rtrim($text) . "\n\n🔗 " . Message::anchor($link, $provider);
            }
            if ($outNote !== '' && !str_contains(Message::visibleText($text, $provider), $outNote)) {
                $text = Message::escapeText($outNote, $provider) . "\n" . $text;
            }
            $visible = Message::visibleText($text, $provider);
            if (trim($visible) === '' || $link === '') {
                return self::fail(__('متن شخصی‌سازی‌شده یا لینک محصول معتبر نیست.', 'woo-telegram-bale-publisher'), $media, $limit, $warnings, (float) $price['price']);
            }
            $length = Message::visibleLength($text, $provider);
            if ($length > $limit) {
                /* translators: %d: media caption character limit. */
                return self::fail(sprintf(__('متن پیام از محدودیت %d کاراکتری این حالت رسانه بیشتر است.', 'woo-telegram-bale-publisher'), $limit), $media, $limit, $warnings, (float) $price['price']);
            }
            return self::success($text, $visible, $warnings, $mode, $media, 0, $limit, $length, (float) $price['price'], $link, $useButton, $supportsButton, $provider, ['source' => 'caption', 'slug' => 'caption', 'body_hash' => hash('sha256', $rawCaption), 'provider' => $provider]);
        }

        if ($templateBodyOverride !== null) {
            $resolved = [
                'template' => (object) ['id' => 0, 'body' => self::sanitizeBody($templateBodyOverride)],
                'warnings' => [],
            ];
        } else {
            $resolved = self::resolveTemplate((int) $product->get_id(), $destination, $templateId);
        }
        $warnings = array_merge($warnings, (array) $resolved['warnings']);
        $template = $resolved['template'];
        if (!$template) {
            return self::fail(__('قالب فعالی برای انتشار پیدا نشد.', 'woo-telegram-bale-publisher'), $media, $limit, $warnings, $price['price']);
        }
        $body = self::sanitizeBody((string) $template->body);
        $unknown = self::unknownTokens($body);
        if ($unknown) {
            return self::fail(__('متغیرهای ناشناخته در قالب: ', 'woo-telegram-bale-publisher') . implode('، ', $unknown), $media, $limit, $warnings, $price['price']);
        }
        $hasLinkToken = (bool) preg_match('/\{link\}/', $body);
        $hasRawUrl = self::containsAnyUrl($body, $rawUrls);
        $hasExplicitLink = $hasLinkToken || $hasRawUrl;
        $useButton = $allowButton && !$hasExplicitLink;
        if ($body === '') {
            return self::fail(__('قالب پس از حذف داده‌های خالی متنی برای انتشار ندارد.', 'woo-telegram-bale-publisher'), $media, $limit, $warnings, $price['price']);
        }
        $attempts = [
            [],
            ['description'],
            ['description', 'attributes'],
            ['description', 'attributes', 'short_description'],
            ['description', 'attributes', 'short_description', 'hashtags'],
        ];
        $lastLength = 0;
        foreach ($attempts as $omit) {
            $attemptValues = self::values($product, $provider, $price, $media, $omit);
            $text = self::renderSource($body, $attemptValues, $provider, $link, $rawUrls);
            if (!$hasExplicitLink && !$useButton) {
                $text = rtrim($text) . "\n\n🔗 " . Message::anchor($link, $provider);
            }
            if ($outNote !== '' && !str_contains(Message::visibleText($text, $provider), $outNote)) {
                $text = Message::escapeText($outNote, $provider) . "\n" . $text;
            }
            $visible = Message::visibleText($text, $provider);
            if (trim($visible) === '') {
                return self::fail(__('قالب پس از حذف داده‌های خالی متنی برای انتشار ندارد.', 'woo-telegram-bale-publisher'), $media, $limit, $warnings, $price['price']);
            }
            $length = Message::visibleLength($text, $provider);
            $lastLength = $length;
            if ($length <= $limit) {
                return self::success($text, $visible, $warnings, $mode, $media, (int) $template->id, $limit, $length, (float) $price['price'], $link, $useButton, $supportsButton, $provider, ['source' => (int) $template->id > 0 ? 'template' : 'override', 'slug' => (string) ($template->slug ?? ''), 'body_hash' => hash('sha256', $body), 'provider' => (string) ($template->provider ?? '')]);
            }
        }
        /* translators: %d: media caption character limit. */
        return self::fail(sprintf(__('متن پیام از محدودیت %d کاراکتری این حالت رسانه بیشتر است؛ قالب را کوتاه‌تر کنید.', 'woo-telegram-bale-publisher'), $limit) . ' (' . $lastLength . ')', $media, $limit, $warnings, $price['price']);
    }

    /**
     * @param array<string, mixed> $media
     * @param string[] $warnings
     * @return array<string, mixed>
     */
    private static function success(
        string $text,
        string $visible,
        array $warnings,
        string $mode,
        array $media,
        int $templateId,
        int $limit,
        int $length,
        float $price,
        string $link,
        bool $useButton,
        bool $supportsButton,
        string $provider,
        array $templateMeta = []
    ): array {
        $hasTextLink = $link !== '' && str_contains($text, Message::anchor($link, $provider));
        return [
            'ok' => true,
            'text' => $text,
            'visible_text' => $visible,
            'error' => '',
            'warnings' => $warnings,
            'mode' => $mode,
            'media' => $media,
            'media_identity' => (string) ($media['identity'] ?? 'text'),
            'template_id' => $templateId,
            'limit' => $limit,
            'length' => $length,
            'price' => $price,
            'link' => $link,
            'button_url' => $useButton ? $link : '',
            'button_text' => $useButton ? Provider::buttonText() : '',
            'button_supported' => $supportsButton,
            'path' => $useButton ? 'button' : 'text',
            'has_button' => $useButton,
            'has_text_link' => $hasTextLink,
            'template_source' => (string) ($templateMeta['source'] ?? ''),
            'template_slug' => (string) ($templateMeta['slug'] ?? ''),
            'template_body_hash' => (string) ($templateMeta['body_hash'] ?? ''),
            'template_provider' => (string) ($templateMeta['provider'] ?? ''),
        ];
    }

    /** @param array<int, string> $rawUrls */
    private static function containsAnyUrl(string $source, array $rawUrls): bool
    {
        foreach ($rawUrls as $candidate) {
            if ($candidate !== '' && str_contains($source, $candidate)) {
                return true;
            }
        }
        return false;
    }

    /** @param array<int, string> $rawUrls */
    private static function sourceHasProductLink(string $source, array $rawUrls): bool
    {
        return (bool) preg_match('/\{link\}/', $source) || self::containsAnyUrl($source, $rawUrls);
    }

    private static function parentProductId(int $productId): int
    {
        if ($productId < 1) {
            return 0;
        }
        if (function_exists('get_post_type') && get_post_type($productId) !== 'product_variation') {
            return 0;
        }
        if (!function_exists('wp_get_post_parent_id')) {
            return 0;
        }
        return max(0, (int) wp_get_post_parent_id($productId));
    }

    private static function fail(string $error, ?array $media = null, int $limit = self::CAPTION_LIMIT, array $warnings = [], float $price = 0.0): array
    {
        $media = $media ?? self::emptyMedia();
        $limit = $limit > 0 ? $limit : self::CAPTION_LIMIT;
        return [
            'ok' => false,
            'text' => '',
            'visible_text' => '',
            'error' => $error,
            'warnings' => array_merge($warnings, (array) ($media['warnings'] ?? [])),
            'mode' => (string) ($media['mode'] ?? 'text'),
            'media' => $media,
            'media_identity' => (string) ($media['identity'] ?? 'text'),
            'template_id' => 0,
            'limit' => $limit,
            'length' => 0,
            'price' => $price,
            'link' => '',
            'button_url' => '',
            'button_text' => '',
            'button_supported' => false,
            'path' => 'none',
            'has_button' => false,
            'has_text_link' => false,
            'template_source' => '',
            'template_slug' => '',
            'template_body_hash' => '',
            'template_provider' => '',
        ];
    }

    /** @return array<string, mixed> */
    private static function values($product, string $provider, array $price, array $media, array $omit = []): array
    {
        $parentId = (int) $product->get_parent_id();
        $parent = $parentId > 0 ? wc_get_product($parentId) : null;
        $parent = $parent instanceof \WC_Product ? $parent : $product;
        $isVariation = $product->is_type('variation') && $parentId > 0;
        $plain = static function (string $html): string {
            $text = wp_strip_all_tags($html);
            $text = html_entity_decode($text, ENT_QUOTES, 'UTF-8');
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            return trim($text);
        };
        $short = $plain((string) $product->get_short_description());
        if ($short === '') {
            $short = $plain((string) $product->get_description());
        }
        $short = function_exists('wp_trim_words') ? wp_trim_words($short, 35, '…') : $short;
        $categoryNames = [];
        if (function_exists('get_the_terms')) {
            $terms = get_the_terms((int) $parent->get_id(), 'product_cat');
            if (is_array($terms)) {
                foreach (array_slice($terms, 0, 4) as $term) {
                    $categoryNames[] = (string) $term->name;
                }
            }
        }
        $attributes = [];
        $attributeTokens = [];
        $variationParts = [];
        $resolvedAttributes = [];
        if ($isVariation) {
            $rawAttrs = $product->get_attributes();
            if (!$rawAttrs) {
                // Raw variation meta fallback for variations saved outside the
                // standard parent attribute matrix.
                $meta = get_post_meta((int) $product->get_id());
                $rawAttrs = [];
                foreach ((array) $meta as $metaKey => $metaValues) {
                    if (!str_starts_with((string) $metaKey, 'attribute_')) {
                        continue;
                    }
                    $first = is_array($metaValues) ? ($metaValues[0] ?? '') : $metaValues;
                    if (is_scalar($first) && trim((string) $first) !== '') {
                        $rawAttrs[(string) $metaKey] = (string) $first;
                    }
                }
            }
            if (is_array($rawAttrs)) {
                foreach ($rawAttrs as $rawName => $value) {
                    $rawName = (string) $rawName;
                    if ($rawName === '' || !is_scalar($value)) {
                        continue;
                    }
                    $rawValue = trim((string) $value);
                    if ($rawValue === '') {
                        continue;
                    }
                    $name = str_starts_with($rawName, 'attribute_') ? substr($rawName, 10) : $rawName;
                    if ($name === '') {
                        continue;
                    }
                    $taxonomy = taxonomy_exists($name) ? $name : '';
                    $label = function_exists('wc_attribute_label') ? wc_attribute_label($name, $parent) : $name;
                    $display = $rawValue;
                    if ($taxonomy !== '' && function_exists('get_term_by')) {
                        $term = get_term_by('slug', $rawValue, $taxonomy);
                        if (!$term && ctype_digit($rawValue)) {
                            $term = get_term_by('id', (int) $rawValue, $taxonomy);
                        }
                        if ($term && isset($term->name)) {
                            $display = (string) $term->name;
                        }
                    }
                    $resolvedAttributes[$name] = $display;
                    $attributeTokens[$name] = $display;
                    $attributeTokens[$rawName] = $display;
                    $attributes[] = '• ' . $label . ': ' . $display;
                    $variationParts[] = $label . ': ' . $display;
                }
            }
        } else {
            $attrs = $product->get_attributes();
            foreach ((array) $attrs as $attribute) {
                if (!is_object($attribute) || !method_exists($attribute, 'get_name')) {
                    continue;
                }
                $name = (string) $attribute->get_name();
                $values = [];
                if (method_exists($attribute, 'is_taxonomy') && $attribute->is_taxonomy()) {
                    $terms = wc_get_product_terms($product->get_id(), $name, ['fields' => 'names']);
                    $values = array_map('strval', (array) $terms);
                } elseif (method_exists($attribute, 'get_options')) {
                    $values = array_map('strval', (array) $attribute->get_options());
                }
                if (!$values) {
                    continue;
                }
                $label = function_exists('wc_attribute_label') ? wc_attribute_label($name, $product) : $name;
                $joined = implode(', ', array_slice($values, 0, 5));
                $attributeTokens[$name] = $joined;
                $resolvedAttributes[$name] = $joined;
                $attributes[] = '• ' . $label . ': ' . $joined;
            }
        }
        $title = (string) $product->get_name();
        if ($isVariation) {
            $parentName = (string) $parent->get_name();
            $ownName = trim($title);
            $variationLabel = implode('، ', $variationParts);
            if ($ownName === '' || $ownName === $parentName) {
                $title = $variationLabel !== '' ? $parentName . ' – ' . $variationLabel : $parentName;
            } elseif (!str_contains($ownName, $parentName)) {
                $title = $parentName . ' – ' . ($variationLabel !== '' ? $variationLabel : $ownName);
            } else {
                $title = $ownName;
            }
        }
        $urls = self::rawProductUrls($product, $provider);
        $link = $urls[0] ?? '';
        $hashtags = [];
        foreach (array_merge($categoryNames, [(string) get_bloginfo('name')]) as $tag) {
            $clean = preg_replace('/[^\p{L}\p{N}_]+/u', '_', $tag) ?? '';
            $clean = trim($clean, '_');
            if ($clean !== '') {
                $hashtags[] = '#' . $clean;
            }
        }
        $formattedPrice = (string) $price['formatted'];
        $regularFormatted = (string) ($price['regular_formatted'] ?? '');
        $discount = (int) ($price['discount_percent'] ?? 0);
        if ($regularFormatted !== '' && $discount > 0) {
            $priceBlock = '💳 قیمت با تخفیف: ' . $formattedPrice . "\n🏷 قیمت قبلی: " . $regularFormatted . "\n📉 تخفیف: " . $discount . '٪';
        } else {
            $priceBlock = '💳 قیمت: ' . $formattedPrice;
        }
        $values = [
            'title' => $title,
            'price' => $formattedPrice,
            'regular_price' => $regularFormatted,
            'discount_percent' => $discount > 0 ? (string) $discount : '',
            'price_block' => $priceBlock,
            'stock_status' => $product->is_in_stock() ? __('موجود', 'woo-telegram-bale-publisher') : __('ناموجود', 'woo-telegram-bale-publisher'),
            'sku' => trim((string) $product->get_sku()),
            'categories' => implode('، ', $categoryNames),
            'short_description' => $short,
            'description' => $plain((string) $product->get_description()),
            'attributes' => implode("\n", $attributes),
            'link' => $link,
            'cta' => self::ctaText(),
            'shop_name' => (string) get_bloginfo('name'),
            'hashtags' => implode(' ', array_unique($hashtags)),
        ];
        foreach ($attributeTokens as $name => $val) {
            $values['attribute:' . $name] = $val;
            if (str_starts_with($name, 'attribute_')) {
                $values['attribute:' . substr($name, 10)] = $val;
            }
        }
        foreach ($resolvedAttributes as $name => $val) {
            if (str_starts_with($name, 'pa_')) {
                $values['attribute:' . $name] = $val;
            }
        }
        foreach ($omit as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = '';
            }
        }
        return $values;
    }

    /**
     * Returns the tracked canonical product URL first and the untracked
     * permalink second (both used to replace literal URLs safely).
     *
     * @param mixed $product
     * @return array<int, string>
     */
    private static function rawProductUrls($product, string $provider): array
    {
        if (!$product instanceof \WC_Product) {
            return [];
        }
        $base = trim((string) $product->get_permalink());
        if ($base === '') {
            return [];
        }
        $tracked = (string) add_query_arg(
            ['utm_source' => 'wctbp_' . $provider, 'utm_medium' => 'channel'],
            $base
        );
        return array_values(array_unique(array_filter([$tracked, $base])));
    }

    private static function publicLinkWarning(string $link): string
    {
        if ($link === '') {
            return '';
        }
        $site = function_exists('home_url') ? trim((string) home_url('/')) : '';
        if (Message::isPublicUrl($link) && ($site === '' || Message::isPublicUrl($site))) {
            return '';
        }
        return Message::publicUrlWarning($link);
    }

    /**
     * Renders template/caption source with provider-safe escaping. Known
     * placeholders are substituted; `{link}` and literal product URLs always
     * become a short clickable anchor, never a visible raw URL.
     *
     * @param array<string, string> $values
     * @param array<int, string> $rawUrls
     */
    private static function renderSource(string $source, array $values, string $provider, string $link, array $rawUrls): string
    {
        $anchor = Message::anchor($link, $provider);
        $parts = preg_split('/(\{[a-zA-Z0-9_:.-]+\})/', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return Message::escapeWithLinks($source, $provider, $link, $rawUrls);
        }
        $out = '';
        foreach ($parts as $part) {
            if (preg_match('/^\{([a-zA-Z0-9_:.-]+)\}$/', $part, $match)) {
                $key = $match[1];
                if ($key === 'link') {
                    $out .= $anchor;
                    continue;
                }
                if (array_key_exists($key, $values)) {
                    $out .= Message::escapeWithLinks((string) $values[$key], $provider, $link, $rawUrls);
                    continue;
                }
            }
            $out .= Message::escapeWithLinks($part, $provider, $link, $rawUrls);
        }
        return $out;
    }
}
