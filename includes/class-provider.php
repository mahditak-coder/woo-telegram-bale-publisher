<?php
/**
 * Shared Bot API contract. Telegram and Bale supply distinct hosts,
 * capabilities and rate limits.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

abstract class Provider
{
    public const MEDIA_PHOTO = 'photo';
    public const MEDIA_VIDEO = 'video';

    abstract public function key(): string;

    abstract public function label(): string;

    abstract protected function apiBase(): string;

    /** @return array<int, string> */
    abstract public function capabilities(): array;

    /** @return array{min_interval_ms:int, max_per_minute:int} */
    abstract public function rateLimits(): array;

    public const TEXT_LIMIT = 4096;
    public const CAPTION_LIMIT = 1024;

    /** @var array<string, mixed> Per-destination transport route (Telegram only). */
    protected array $route = [];

    /**
     * Returns a provider instance bound to the transport route of a concrete
     * destination, so every request (send/edit/editMedia/delete/test) uses
     * the route selected for that Telegram channel. Bale stays direct.
     */
    public function forDestination(object $destination): static
    {
        $clone = clone $this;
        $clone->route = $this->routeForDestination($destination);
        return $clone;
    }

    /** @return array<string, mixed> */
    protected function routeForDestination(object $destination): array
    {
        if ($this->key() !== 'telegram') {
            return ['provider' => $this->key(), 'mode' => Transport::ROUTE_DIRECT];
        }
        return Destinations::routeContext($destination);
    }

    /** @return array<int, string> */
    public function mediaModes(): array
    {
        $modes = ['text'];
        if (in_array('photo', $this->capabilities(), true)) {
            $modes[] = 'photo';
        }
        if (in_array('video', $this->capabilities(), true)) {
            $modes[] = 'video';
        }
        return $modes;
    }

    public function supports(string $capability): bool
    {
        return in_array($capability, $this->capabilities(), true);
    }

    protected function endpoint(string $token, string $method): string
    {
        return rtrim($this->apiBase(), '/') . '/bot' . $token . '/' . $method;
    }

    /**
     * Verifies token and destination reachability. Sending permission is
     * reported honestly when the API does not expose getChatMember.
     *
     * @return array{ok:bool, status:string, message:string}
     */
    public function test(object $destination, string $token): array
    {
        if ($token === '') {
            return ['ok' => false, 'status' => 'needs_reconnect', 'message' => __('توکن ذخیره‌شده قابل رمزگشایی نیست؛ توکن را دوباره وارد کنید.', 'woo-telegram-bale-publisher')];
        }
        $this->route = $this->routeForDestination($destination);
        $me = $this->apiGet($token, 'getMe');
        if (empty($me['ok'])) {
            return ['ok' => false, 'status' => 'failed', 'message' => (string) $me['error']];
        }
        $botId = (int) ($me['result']['id'] ?? 0);
        $chatId = (string) $destination->chat_id;
        $chat = $this->apiGet($token, 'getChat', ['chat_id' => $chatId]);
        if (empty($chat['ok'])) {
            return ['ok' => false, 'status' => 'failed', 'message' => __('توکن معتبر است اما کانال مقصد پیدا نشد: ', 'woo-telegram-bale-publisher') . (string) $chat['error']];
        }
        $chatTitle = is_scalar($chat['result']['title'] ?? null) ? (string) $chat['result']['title'] : $chatId;
        /* translators: 1: bot username, 2: destination chat title. */
        $message = sprintf(__('اتصال برقرار شد؛ ربات «%1$s» و مقصد «%2$s» شناسایی شدند.', 'woo-telegram-bale-publisher'), (string) ($me['result']['username'] ?? $botId), $chatTitle);
        $mode = (string) ($this->route['mode'] ?? Transport::ROUTE_DIRECT);
        if ($this->key() === 'telegram' && $mode !== Transport::ROUTE_DIRECT) {
            $message .= ' ' . ($mode === Transport::ROUTE_WORKER
                ? __('مسیر استفاده‌شده: Cloudflare Worker شخصی (getMe از طریق Worker پاسخ داد).', 'woo-telegram-bale-publisher')
                : __('مسیر استفاده‌شده: پراکسی HTTP استاندارد وردپرس (getMe از طریق پراکسی پاسخ داد).', 'woo-telegram-bale-publisher'));
        }
        if ($botId > 0 && $this->supports('get_chat_member')) {
            $member = $this->apiGet($token, 'getChatMember', ['chat_id' => $chatId, 'user_id' => $botId]);
            if (!empty($member['ok'])) {
                $status = is_scalar($member['result']['status'] ?? null) ? (string) $member['result']['status'] : '';
                if ($status !== '' && in_array($status, ['left', 'kicked'], true)) {
                    return ['ok' => false, 'status' => 'failed', 'message' => __('ربات عضو یا مدیر این مقصد نیست؛ مجوز ارسال وجود ندارد.', 'woo-telegram-bale-publisher')];
                }
                if (in_array($status, ['creator', 'administrator', 'member', 'restricted'], true)) {
                    $message .= ' ' . __('مجوز عضویت/مدیریت ربات در مقصد تأیید شد.', 'woo-telegram-bale-publisher');
                } else {
                    $message .= ' ' . __('وضعیت عضویت ربات در پاسخ getChatMember مشخص نبود؛ مجوز انتشار فقط با نخستین ارسال واقعی تأیید می‌شود.', 'woo-telegram-bale-publisher');
                }
            } elseif (!empty($member['unsupported'])) {
                $message .= ' ' . __('این API بررسی مجوز ارسال (getChatMember) را ارائه نکرد؛ مجوز انتشار فقط با نخستین ارسال واقعی مشخص می‌شود.', 'woo-telegram-bale-publisher');
            } else {
                $message .= ' ' . __('بررسی مجوز ارسال نامشخص ماند: ', 'woo-telegram-bale-publisher') . (string) ($member['error'] ?? '');
            }
        } elseif ($botId > 0) {
            $message .= ' ' . __('این پیام‌رسان بررسی مجوز عضویت (getChatMember) را ارائه نمی‌کند؛ مجوز انتشار فقط با نخستین ارسال واقعی مشخص می‌شود.', 'woo-telegram-bale-publisher');
        }
        return ['ok' => true, 'status' => 'verified', 'message' => $message];
    }

    /** @return array{ok:bool, result:array, error?:string, unsupported?:bool} */
    protected function apiGet(string $token, string $method, array $query = []): array
    {
        $response = Transport::request('GET', $this->endpoint($token, $method), $query, 15, $token, $this->route);
        if ($response['transport_error'] !== '') {
            return ['ok' => false, 'result' => [], 'error' => $response['transport_error']];
        }
        $json = $response['json'];
        if ($response['http_code'] === 200 && is_array($json) && !empty($json['ok'])) {
            return ['ok' => true, 'result' => is_array($json['result'] ?? null) ? $json['result'] : []];
        }
        $description = is_array($json) && is_scalar($json['description'] ?? null) ? (string) $json['description'] : '';
        /* translators: %d: HTTP status code. */
        $error = $description !== '' ? $description : sprintf(__('HTTP %d با پاسخ نامعتبر', 'woo-telegram-bale-publisher'), $response['http_code']);
        $error = Crypto::redact($error, $token);
        $unsupported = ($response['http_code'] === 404 && $description === '')
            || (bool) preg_match('/unknown method|method not found|invalid method|not implemented|unsupported/i', $description);
        return ['ok' => false, 'result' => [], 'error' => $error, 'unsupported' => $unsupported];
    }

    /**
     * @param array{chat_id?:string, text:string, button_url:string, photo_url?:string, photo_file?:array, video_url?:string} $payload
     * @return array<string, mixed>
     */
    public function send(string $token, string $chatId, string $mode, array $payload): array
    {
        if (!in_array($mode, $this->mediaModes(), true)) {
            return $this->fail('unsupported_mode', __('این حالت رسانه در API این پیام‌رسان پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher'));
        }
        $text = (string) ($payload['text'] ?? '');
        $limit = $mode === 'text' ? self::TEXT_LIMIT : self::CAPTION_LIMIT;
        $visible = Message::visibleText($text, $this->key());
        if ($text === '' || trim($visible) === '' || Str::length($visible) > $limit) {
            return $this->fail('invalid_text', __('متن پیام خالی یا بیش از محدودیت مجاز است.', 'woo-telegram-bale-publisher'));
        }
        $markup = $this->replyMarkup((string) ($payload['button_url'] ?? ''));
        $fallbackText = trim((string) ($payload['fallback_text'] ?? ''));
        $body = ['chat_id' => $chatId];
        $timeout = 20;
        $multipartFile = [];
        $parseMode = $this->supports('parse_mode_html');
        if ($mode === 'photo') {
            $file = is_array($payload['photo_file'] ?? null) ? $payload['photo_file'] : [];
            $path = trim((string) ($file['path'] ?? ''));
            if ($path !== '') {
                // Local Media Library files are uploaded as multipart bytes;
                // an invalid or unreadable local file is rejected rather than
                // silently bypassed through a possibly private URL.
                $checked = Media::validatePhotoFile($path, (string) ($file['mime'] ?? ''));
                if (empty($checked['ok'])) {
                    return $this->fail('invalid_media', (string) $checked['error']);
                }
                $multipartFile = [
                    'path' => $path,
                    'filename' => (string) ($file['filename'] ?? basename($path)),
                    'mime' => (string) $checked['mime'],
                ];
            } else {
                $url = (string) ($payload['photo_url'] ?? '');
                if (!Media::isHttpUrl($url)) {
                    return $this->fail('missing_media', __('نشانی عکس برای ارسال معتبر نیست.', 'woo-telegram-bale-publisher'));
                }
                $body['photo'] = $url;
            }
            $body['caption'] = $text;
            if ($parseMode) {
                $body['parse_mode'] = 'HTML';
            }
            $method = 'sendPhoto';
            $timeout = 30;
        } elseif ($mode === 'video') {
            $url = (string) ($payload['video_url'] ?? '');
            if (!Media::isHttpUrl($url)) {
                return $this->fail('missing_media', __('نشانی ویدیو برای ارسال معتبر نیست.', 'woo-telegram-bale-publisher'));
            }
            $body += ['video' => $url, 'caption' => $text];
            if ($parseMode) {
                $body['parse_mode'] = 'HTML';
            }
            if ($this->supports('supports_streaming')) {
                $body['supports_streaming'] = 'true';
            }
            $method = 'sendVideo';
            $timeout = 45;
        } else {
            $body += ['text' => $text];
            if ($parseMode) {
                $body['parse_mode'] = 'HTML';
            }
            if ($this->supports('disable_web_page_preview')) {
                $body['disable_web_page_preview'] = 'false';
            }
            $method = 'sendMessage';
        }
        if ($markup !== '') {
            $body['reply_markup'] = $markup;
        }
        $transmit = function (array $fields) use ($token, $method, $timeout, $multipartFile): array {
            if ($multipartFile !== []) {
                return Transport::multipart(
                    $this->endpoint($token, $method),
                    $fields,
                    'photo',
                    $multipartFile,
                    $timeout,
                    $token,
                    $this->route
                );
            }
            return Transport::request('POST', $this->endpoint($token, $method), $fields, $timeout, $token, $this->route);
        };
        $result = $this->classify($transmit($body), false, $token);
        if (empty($result['ok']) && $markup !== '' && $this->definitiveButtonFailure($result)) {
            unset($body['reply_markup']);
            if ($fallbackText !== '') {
                $fallbackVisible = Message::visibleText($fallbackText, $this->key());
                if (trim($fallbackVisible) !== '' && Str::length($fallbackVisible) <= $limit) {
                    if ($mode === 'text') {
                        $body['text'] = $fallbackText;
                    } else {
                        $body['caption'] = $fallbackText;
                    }
                }
            }
            $retry = $this->classify($transmit($body), false, $token);
            if (!empty($retry['ok'])) {
                $retry['button_fallback'] = true;
            }
            $result = $retry;
        }
        if (!empty($result['ok'])) {
            $result['remote_kind'] = $mode;
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function edit(string $token, string $chatId, string $remoteId, string $remoteKind, string $currentMode, string $text, string $buttonUrl = '', string $fallbackText = ''): array
    {
        if ($remoteKind !== $currentMode) {
            return $this->fail('media_changed', __('رسانه پیام منتشرشده با رسانه فعلی محصول یکی نیست. ویرایش، عکس یا ویدیو را تغییر نمی‌دهد؛ ابتدا پیام قبلی را از کانال بردارید و سپس دوباره منتشر کنید.', 'woo-telegram-bale-publisher'));
        }
        if (!in_array($remoteKind, ['text', 'photo', 'video'], true)) {
            return $this->fail('invalid_remote_kind', __('نوع پیام منتشرشده نامشخص است؛ حذف و انتشار مجدد لازم است.', 'woo-telegram-bale-publisher'));
        }
        $limit = $remoteKind === 'text' ? self::TEXT_LIMIT : self::CAPTION_LIMIT;
        $visible = Message::visibleText($text, $this->key());
        if ($text === '' || trim($visible) === '' || Str::length($visible) > $limit) {
            return $this->fail('invalid_text', __('متن ویرایش خالی یا بیش از محدودیت مجاز است.', 'woo-telegram-bale-publisher'));
        }
        $method = $remoteKind === 'text' ? 'editMessageText' : 'editMessageCaption';
        $markup = $this->replyMarkup($buttonUrl);
        $body = ['chat_id' => $chatId, 'message_id' => $remoteId];
        if ($this->supports('parse_mode_html')) {
            $body['parse_mode'] = 'HTML';
        }
        if ($remoteKind === 'text') {
            $body['text'] = $text;
            if ($this->supports('disable_web_page_preview')) {
                $body['disable_web_page_preview'] = 'false';
            }
        } else {
            $body['caption'] = $text;
        }
        if ($markup !== '') {
            $body['reply_markup'] = $markup;
        }
        $result = $this->classify(Transport::request('POST', $this->endpoint($token, $method), $body, 20, $token, $this->route), true, $token, $remoteId);
        if (empty($result['ok']) && $markup !== '' && $this->definitiveButtonFailure($result)) {
            unset($body['reply_markup']);
            $fallbackText = trim($fallbackText);
            if ($fallbackText !== '') {
                $fallbackVisible = Message::visibleText($fallbackText, $this->key());
                if (trim($fallbackVisible) !== '' && Str::length($fallbackVisible) <= $limit) {
                    if ($remoteKind === 'text') {
                        $body['text'] = $fallbackText;
                    } else {
                        $body['caption'] = $fallbackText;
                    }
                }
            }
            $retry = $this->classify(Transport::request('POST', $this->endpoint($token, $method), $body, 20, $token, $this->route), true, $token, $remoteId);
            if (!empty($retry['ok'])) {
                $retry['button_fallback'] = true;
            }
            $result = $retry;
        }
        if (!empty($result['ok'])) {
            $result['external_id'] = $remoteId;
        }
        return $result;
    }

    /**
     * Edits only the media (photo/video) and caption of an existing message
     * in place. Providers that do not expose editMessageMedia/InputMedia
     * must not advertise the `edit_media` capability; callers fall back to
     * the configured republish-on-media-change policy or needs_action.
     *
     * @param array{path?:string, filename?:string, mime?:string} $photoFile
     * @return array<string, mixed>
     */
    public function editMedia(
        string $token,
        string $chatId,
        string $remoteId,
        string $mode,
        string $text,
        string $buttonUrl = '',
        array $photoFile = [],
        string $photoUrl = '',
        string $videoUrl = '',
        string $fallbackText = ''
    ): array {
        if (!$this->supports('edit_media')) {
            return $this->fail('edit_media_unsupported', __('این پیام‌رسان ویرایش رسانه پیام موجود (editMessageMedia) را پشتیبانی نمی‌کند.', 'woo-telegram-bale-publisher'));
        }
        if (!in_array($mode, ['photo', 'video'], true) || !in_array($mode, $this->mediaModes(), true)) {
            return $this->fail('unsupported_mode', __('ویرایش این حالت رسانه پشتیبانی نمی‌شود.', 'woo-telegram-bale-publisher'));
        }
        $limit = self::CAPTION_LIMIT;
        $visible = Message::visibleText($text, $this->key());
        if ($text === '' || trim($visible) === '' || Str::length($visible) > $limit) {
            return $this->fail('invalid_text', __('متن ویرایش خالی یا بیش از محدودیت مجاز است.', 'woo-telegram-bale-publisher'));
        }
        $markup = $this->replyMarkup($buttonUrl);
        $parseMode = $this->supports('parse_mode_html') ? 'HTML' : '';
        $file = [];
        $upload = false;
        if ($mode === 'photo') {
            $path = trim((string) ($photoFile['path'] ?? ''));
            if ($path !== '') {
                $checked = Media::validatePhotoFile($path, (string) ($photoFile['mime'] ?? ''));
                if (empty($checked['ok'])) {
                    return $this->fail('invalid_media', (string) $checked['error']);
                }
                $file = [
                    'path' => $path,
                    'filename' => (string) ($photoFile['filename'] ?? basename($path)),
                    'mime' => (string) $checked['mime'],
                ];
                $upload = true;
                $mediaValue = 'attach://photo';
            } else {
                if (!Media::isHttpUrl($photoUrl)) {
                    return $this->fail('missing_media', __('نشانی عکس برای ویرایش معتبر نیست.', 'woo-telegram-bale-publisher'));
                }
                $mediaValue = $photoUrl;
            }
        } else {
            if (!Media::isHttpUrl($videoUrl)) {
                return $this->fail('missing_media', __('نشانی ویدیو برای ویرایش معتبر نیست.', 'woo-telegram-bale-publisher'));
            }
            $mediaValue = $videoUrl;
        }
        $media = [
            'type' => $mode,
            'media' => $mediaValue,
            'caption' => $text,
        ];
        if ($parseMode !== '') {
            $media['parse_mode'] = $parseMode;
        }
        $fields = [
            'chat_id' => $chatId,
            'message_id' => $remoteId,
            'media' => (string) wp_json_encode($media, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($markup !== '') {
            $fields['reply_markup'] = $markup;
        }
        $transmit = function (array $input) use ($token, $upload, $file): array {
            if ($upload) {
                return Transport::multipart($this->endpoint($token, 'editMessageMedia'), $input, 'photo', $file, 30, $token, $this->route);
            }
            return Transport::request('POST', $this->endpoint($token, 'editMessageMedia'), $input, 25, $token, $this->route);
        };
        $result = $this->classify($transmit($fields), true, $token, $remoteId);
        if (empty($result['ok']) && $markup !== '' && $this->definitiveButtonFailure($result)) {
            unset($fields['reply_markup']);
            $retry = $this->classify($transmit($fields), true, $token, $remoteId);
            if (!empty($retry['ok'])) {
                $retry['button_fallback'] = true;
            }
            $result = $retry;
        }
        if (!empty($result['ok'])) {
            $result['external_id'] = $remoteId;
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function delete(string $token, string $chatId, string $remoteId): array
    {
        if ($remoteId === '') {
            return ['ok' => true, 'external_id' => '', 'result_code' => 'already_deleted', 'remote_kind' => '', 'reused' => true];
        }
        $response = Transport::request('POST', $this->endpoint($token, 'deleteMessage'), [
            'chat_id' => $chatId,
            'message_id' => $remoteId,
        ], 20, $token, $this->route);
        $result = $this->classify($response, false, $token, $remoteId);
        if (empty($result['ok']) && !empty($result['definitive'])) {
            $error = (string) ($result['error'] ?? '');
            if (preg_match('/message to delete not found|message not found|MESSAGE_ID_INVALID/i', $error)) {
                return ['ok' => true, 'external_id' => $remoteId, 'result_code' => 'already_deleted', 'remote_kind' => '', 'reused' => true];
            }
        }
        if (!empty($result['ok'])) {
            $result['result_code'] = 'deleted';
        }
        return $result;
    }

    public static function buttonText(): string
    {
        return Str::truncate(__('مشاهده محصول و ثبت سفارش', 'woo-telegram-bale-publisher'), 64);
    }

    public function replyMarkup(string $url): string
    {
        if (!$this->supports('inline_url') || !Media::isHttpUrl($url)) {
            return '';
        }
        return (string) wp_json_encode([
            'inline_keyboard' => [[
                [
                    'text' => self::buttonText(),
                    'url' => $url,
                ],
            ]],
        ], JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    protected function classify(array $response, bool $editing, string $token, string $remoteId = ''): array
    {
        if ($response['transport_error'] !== '') {
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'result_code' => 'unknown_transport',
                'error' => __('ارتباط با API قطع یا نامشخص شد؛ نتیجه ارسال معلوم نیست و ارسال مجدد خودکار انجام نمی‌شود: ', 'woo-telegram-bale-publisher') . $response['transport_error'],
            ];
        }
        $code = (int) $response['http_code'];
        $json = $response['json'];
        $description = is_array($json) && is_scalar($json['description'] ?? null) ? (string) $json['description'] : '';
        $safeDescription = Crypto::redact($description, $token);
        if ($code === 200 && is_array($json) && array_key_exists('ok', $json)) {
            if (!empty($json['ok'])) {
                $messageId = is_scalar($json['result']['message_id'] ?? null) ? (string) $json['result']['message_id'] : $remoteId;
                return [
                    'ok' => true,
                    'ambiguous' => false,
                    'retryable' => false,
                    'definitive' => true,
                    'external_id' => $messageId,
                    'result_code' => 'ok',
                    'error' => '',
                ];
            }
            $apiCode = is_numeric($json['error_code'] ?? null) ? (int) $json['error_code'] : 0;
            if ($editing && $apiCode === 400 && stripos($description, 'message is not modified') !== false) {
                return [
                    'ok' => true,
                    'ambiguous' => false,
                    'retryable' => false,
                    'definitive' => true,
                    'external_id' => $remoteId,
                    'result_code' => 'not_modified',
                    'error' => '',
                ];
            }
            if ($apiCode === 429) {
                return [
                    'ok' => false,
                    'ambiguous' => false,
                    'retryable' => true,
                    'definitive' => true,
                    'retry_after' => (int) $response['retry_after'],
                    'http_status' => 200,
                    'result_code' => 'rate_limited',
                    'error' => $safeDescription !== '' ? $safeDescription : __('محدودیت نرخ API؛ تلاش مجدد کنترل‌شده', 'woo-telegram-bale-publisher'),
                ];
            }
            $ambiguous = $apiCode >= 500;
            return [
                'ok' => false,
                'ambiguous' => $ambiguous,
                'retryable' => false,
                'definitive' => !$ambiguous,
                'http_status' => 200,
                'result_code' => $ambiguous ? 'ambiguous_api_error' : 'api_rejected',
                'error' => $safeDescription !== '' ? $safeDescription : __('API درخواست را رد کرد.', 'woo-telegram-bale-publisher'),
            ];
        }
        if ($code === 200) {
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'http_status' => 200,
                'result_code' => 'invalid_response',
                'error' => __('پاسخ API خالی یا JSON نامعتبر بود؛ نتیجه ارسال نامشخص است و ارسال مجدد خودکار انجام نمی‌شود.', 'woo-telegram-bale-publisher'),
            ];
        }
        if ($code === 400 && $editing && stripos($description, 'message is not modified') !== false) {
            return [
                'ok' => true,
                'ambiguous' => false,
                'retryable' => false,
                'definitive' => true,
                'external_id' => $remoteId,
                'result_code' => 'not_modified',
                'error' => '',
            ];
        }
        if ($code === 429) {
            return [
                'ok' => false,
                'ambiguous' => false,
                'retryable' => true,
                'definitive' => true,
                'retry_after' => (int) $response['retry_after'],
                'http_status' => 429,
                'result_code' => 'rate_limited',
                'error' => $safeDescription !== '' ? $safeDescription : __('محدودیت نرخ API (HTTP 429)', 'woo-telegram-bale-publisher'),
            ];
        }
        if ($code === 0 || $code === 408 || $code >= 500) {
            return [
                'ok' => false,
                'ambiguous' => true,
                'retryable' => false,
                'definitive' => false,
                'http_status' => $code,
                'result_code' => 'ambiguous_http',
                'error' => ($safeDescription !== '' ? $safeDescription : __('خطای موقت/نامشخص HTTP ', 'woo-telegram-bale-publisher') . $code) . ' — ' . __('نتیجه ارسال نامشخص است؛ برای جلوگیری از ارسال تکراری Retry خودکار انجام نشد.', 'woo-telegram-bale-publisher'),
            ];
        }
        return [
            'ok' => false,
            'ambiguous' => false,
            'retryable' => false,
            'definitive' => true,
            'http_status' => $code,
            'result_code' => 'http_' . $code,
            /* translators: %d: HTTP status code. */
            'error' => $safeDescription !== '' ? $safeDescription : sprintf(__('API با HTTP %d درخواست را رد کرد.', 'woo-telegram-bale-publisher'), $code),
        ];
    }

    /** @param array<string, mixed> $result */
    protected function definitiveButtonFailure(array $result): bool
    {
        if (empty($result['definitive']) || !empty($result['ambiguous']) || !empty($result['retryable'])) {
            return false;
        }
        $error = (string) ($result['error'] ?? '');
        return $error !== '' && (bool) preg_match('/reply_markup|inline[_ ]keyboard|button|keyboard/i', $error);
    }

    /** @return array<string, mixed> */
    protected function fail(string $code, string $error): array
    {
        return [
            'ok' => false,
            'ambiguous' => false,
            'retryable' => false,
            'definitive' => true,
            'result_code' => $code,
            'error' => $error,
        ];
    }
}
