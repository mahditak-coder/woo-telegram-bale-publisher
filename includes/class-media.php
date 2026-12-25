<?php
/**
 * Product media resolution using only WooCommerce/media library data.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Media
{
    public const META_VIDEO_ID = '_wctbp_video_id';
    public const META_VIDEO_URL = '_wctbp_video_url';
    public const META_CAPTION = '_wctbp_caption';

    private const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];
    private const VIDEO_MIMES = ['video/mp4', 'video/quicktime', 'video/webm'];
    private const VIDEO_EXTENSIONS = ['mp4', 'm4v', 'mov', 'webm'];

    /**
     * @param mixed $product
     * @return array{mode:string, has_media:bool, caption_limit:int, photo:array, video:array, warnings:string[], identity:string}
     */
    public static function forProduct($product): array
    {
        $failed = static fn (string $error = ''): array => ['ok' => false, 'id' => 0, 'url' => '', 'present' => false, 'error' => $error];
        $photo = $failed();
        $video = $failed();
        if (!$product instanceof \WC_Product) {
            return [
                'mode' => 'text',
                'has_media' => false,
                'caption_limit' => Templates::TEXT_LIMIT,
                'photo' => $photo,
                'video' => $video,
                'warnings' => [],
                'identity' => 'text',
            ];
        }
        $parentId = (int) $product->get_parent_id();
        $parent = $parentId > 0 ? wc_get_product($parentId) : null;
        $imageId = (int) $product->get_image_id();
        if ($imageId < 1 && $parent instanceof \WC_Product) {
            $imageId = (int) $parent->get_image_id();
        }
        if ($imageId > 0) {
            $photo = self::photoAttachment($imageId);
            $photo['present'] = true;
        }

        $productId = (int) $product->get_id();
        $videoId = (int) get_post_meta($productId, self::META_VIDEO_ID, true);
        $videoUrlRaw = trim((string) get_post_meta($productId, self::META_VIDEO_URL, true));
        if ($videoId < 1 && $parentId > 0) {
            $videoId = (int) get_post_meta($parentId, self::META_VIDEO_ID, true);
            if ($videoUrlRaw === '') {
                $videoUrlRaw = trim((string) get_post_meta($parentId, self::META_VIDEO_URL, true));
            }
        }
        if ($videoId > 0) {
            $video = self::videoAttachment($videoId);
            $video['present'] = true;
        } elseif ($videoUrlRaw !== '') {
            $checked = self::validateVideoUrl($videoUrlRaw);
            $video = [
                'ok' => $checked['ok'],
                'id' => 0,
                'url' => $checked['url'],
                'present' => true,
                'error' => $checked['error'],
            ];
        }

        $mode = 'text';
        if (!empty($video['ok'])) {
            $mode = 'video';
        } elseif (!empty($photo['ok'])) {
            $mode = 'photo';
        }
        $warnings = [];
        if (!empty($video['present']) && empty($video['ok'])) {
            $warnings[] = __('ویدیو قابل ارسال نیست: ', 'woo-telegram-bale-publisher') . (string) $video['error'];
        }
        if ($mode !== 'video' && !empty($photo['present']) && empty($photo['ok'])) {
            $warnings[] = __('عکس محصول قابل ارسال نیست: ', 'woo-telegram-bale-publisher') . (string) $photo['error'];
        }
        $identity = 'text';
        if ($mode === 'video') {
            $identity = 'video|' . (string) $video['url'];
        } elseif ($mode === 'photo') {
            $identity = 'photo|' . (int) $photo['id'] . '|' . (string) $photo['url'];
        }
        return [
            'mode' => $mode,
            'has_media' => $mode !== 'text',
            'caption_limit' => $mode === 'text' ? Templates::TEXT_LIMIT : Templates::CAPTION_LIMIT,
            'photo' => $photo,
            'video' => $video,
            'warnings' => $warnings,
            'identity' => $identity,
        ];
    }

    public static function modeLabel(string $mode): string
    {
        return match ($mode) {
            'photo' => __('تصویر + کپشن', 'woo-telegram-bale-publisher'),
            'video' => __('ویدیو + کپشن', 'woo-telegram-bale-publisher'),
            default => __('فقط متن', 'woo-telegram-bale-publisher'),
        };
    }

    /** @return array{ok:bool, id:int, url:string, error:string} */
    public static function photoAttachment(int $attachmentId): array
    {
        $fail = static fn (string $error): array => ['ok' => false, 'id' => $attachmentId, 'url' => '', 'error' => $error];
        if ($attachmentId < 1) {
            return $fail(__('عکس محصول ثبت نشده است.', 'woo-telegram-bale-publisher'));
        }
        $post = get_post($attachmentId);
        if (!$post || $post->post_type !== 'attachment' || $post->post_status === 'trash') {
            return $fail(__('فایل عکس در کتابخانه رسانه پیدا نشد.', 'woo-telegram-bale-publisher'));
        }
        $mime = strtolower((string) get_post_mime_type($attachmentId));
        if (str_contains($mime, 'svg') || !in_array($mime, self::PHOTO_MIMES, true)) {
            return $fail(__('فقط عکس واقعی JPG، PNG یا WebP قابل ارسال است؛ SVG و فرمت‌های دیگر پذیرفته نمی‌شوند.', 'woo-telegram-bale-publisher'));
        }
        $url = (string) wp_get_attachment_image_url($attachmentId, 'large');
        if ($url === '') {
            $url = (string) wp_get_attachment_url($attachmentId);
        }
        if (!self::isHttpUrl($url)) {
            return $fail(__('نشانی عمومی عکس محصول معتبر نیست.', 'woo-telegram-bale-publisher'));
        }
        return ['ok' => true, 'id' => $attachmentId, 'url' => $url, 'error' => ''];
    }

    /** @return array{ok:bool, id:int, url:string, error:string} */
    public static function videoAttachment(int $attachmentId): array
    {
        $fail = static fn (string $error): array => ['ok' => false, 'id' => $attachmentId, 'url' => '', 'error' => $error];
        if ($attachmentId < 1) {
            return $fail(__('ویدیو انتخاب نشده است.', 'woo-telegram-bale-publisher'));
        }
        $post = get_post($attachmentId);
        if (!$post || $post->post_type !== 'attachment' || $post->post_status === 'trash') {
            return $fail(__('فایل ویدیو در کتابخانه رسانه پیدا نشد.', 'woo-telegram-bale-publisher'));
        }
        $mime = strtolower((string) get_post_mime_type($attachmentId));
        if (!in_array($mime, self::VIDEO_MIMES, true)) {
            return $fail(__('فقط ویدیوی MP4، M4V، MOV یا WEBM قابل ارسال است.', 'woo-telegram-bale-publisher'));
        }
        $url = (string) wp_get_attachment_url($attachmentId);
        if (!self::isHttpUrl($url)) {
            return $fail(__('نشانی عمومی ویدیو معتبر نیست.', 'woo-telegram-bale-publisher'));
        }
        return ['ok' => true, 'id' => $attachmentId, 'url' => $url, 'error' => ''];
    }

    /** @return array{ok:bool, url:string, error:string} */
    public static function validateVideoUrl(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو خالی است.', 'woo-telegram-bale-publisher')];
        }
        $clean = esc_url_raw($url, ['http', 'https']);
        $parts = $clean !== '' ? wp_parse_url($clean) : false;
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host']) || !in_array(strtolower((string) $parts['scheme']), ['http', 'https'], true)) {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو باید با http یا https شروع شود.', 'woo-telegram-bale-publisher')];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو نباید نام کاربری یا رمز داشته باشد.', 'woo-telegram-bale-publisher')];
        }
        $extension = strtolower((string) pathinfo((string) ($parts['path'] ?? ''), PATHINFO_EXTENSION));
        if (!in_array($extension, self::VIDEO_EXTENSIONS, true)) {
            return ['ok' => false, 'url' => '', 'error' => __('لینک ویدیو باید مستقیم به فایل MP4، M4V، MOV یا WEBM ختم شود.', 'woo-telegram-bale-publisher')];
        }
        return ['ok' => true, 'url' => $clean, 'error' => ''];
    }

    public static function isHttpUrl(string $url): bool
    {
        if ($url === '') {
            return false;
        }
        $scheme = strtolower((string) wp_parse_url($url, PHP_URL_SCHEME));
        return in_array($scheme, ['http', 'https'], true) && (string) wp_parse_url($url, PHP_URL_HOST) !== '';
    }
}
