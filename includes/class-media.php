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

    public const MAX_PHOTO_BYTES = 10485760;
    public const MAX_DIMENSION_SUM = 10000;
    public const MAX_ASPECT_RATIO = 20;

    private const PHOTO_MIMES = ['image/jpeg', 'image/png', 'image/webp'];
    private const VIDEO_MIMES = ['video/mp4', 'video/quicktime', 'video/webm'];
    private const VIDEO_EXTENSIONS = ['mp4', 'm4v', 'mov', 'webm'];

    /**
     * @param mixed $product
     * @return array{mode:string, has_media:bool, caption_limit:int, photo:array, video:array, warnings:string[], identity:string}
     */
    public static function forProduct($product): array
    {
        $failed = static fn (string $error = ''): array => [
            'ok' => false,
            'id' => 0,
            'url' => '',
            'file' => '',
            'size' => 0,
            'width' => 0,
            'height' => 0,
            'mime' => '',
            'present' => false,
            'error' => $error,
        ];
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

    /**
     * Resolves a product photo. When the local attachment file exists it is
     * validated (MIME/size/dimensions) for multipart upload to the Bot API;
     * otherwise a public HTTP URL fallback is allowed. Local/private URLs are
     * never relied upon by the external API.
     *
     * @return array{ok:bool, id:int, url:string, file:string, size:int, width:int, height:int, mime:string, error:string}
     */
    public static function photoAttachment(int $attachmentId): array
    {
        $fail = static fn (string $error, string $url = ''): array => [
            'ok' => false,
            'id' => $attachmentId,
            'url' => $url,
            'file' => '',
            'size' => 0,
            'width' => 0,
            'height' => 0,
            'mime' => '',
            'error' => $error,
        ];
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

        $path = self::attachmentFilePath($attachmentId);
        if ($path !== '') {
            $checked = self::validatePhotoFile($path, $mime);
            if (empty($checked['ok'])) {
                return $fail((string) $checked['error'], $url);
            }
            return [
                'ok' => true,
                'id' => $attachmentId,
                'url' => $url,
                'file' => $path,
                'size' => (int) $checked['size'],
                'width' => (int) $checked['width'],
                'height' => (int) $checked['height'],
                'mime' => (string) $checked['mime'],
                'error' => '',
            ];
        }

        if (!Message::isPublicUrl($url)) {
            return $fail(__('فایل محلی عکس پیدا نشد و نشانی عمومی آن نیز برای ارسال مستقیم در دسترس نیست.', 'woo-telegram-bale-publisher'), $url);
        }
        return [
            'ok' => true,
            'id' => $attachmentId,
            'url' => $url,
            'file' => '',
            'size' => 0,
            'width' => 0,
            'height' => 0,
            'mime' => $mime,
            'error' => '',
        ];
    }

    /**
     * Resolves the local filesystem path of a Media Library attachment.
     */
    public static function attachmentFilePath(int $attachmentId): string
    {
        if ($attachmentId < 1) {
            return '';
        }
        $path = '';
        if (function_exists('get_attached_file')) {
            $maybe = get_attached_file($attachmentId);
            if (is_string($maybe)) {
                $path = trim($maybe);
            }
        }
        if ($path === '') {
            $relative = trim((string) get_post_meta($attachmentId, '_wp_attached_file', true));
            if ($relative !== '' && function_exists('wp_get_upload_dir')) {
                $uploads = wp_get_upload_dir();
                $basedir = is_array($uploads) ? (string) ($uploads['basedir'] ?? '') : '';
                if ($basedir !== '') {
                    $path = rtrim($basedir, '/\\') . '/' . ltrim($relative, '/\\');
                }
            }
        }
        if ($path !== '' && is_file($path) && is_readable($path)) {
            return $path;
        }
        return '';
    }

    /**
     * Validates a local photo file for Bot API upload.
     *
     * @return array{ok:bool, size:int, width:int, height:int, mime:string, error:string}
     */
    public static function validatePhotoFile(string $path, string $expectedMime = ''): array
    {
        $fail = static fn (string $error): array => [
            'ok' => false,
            'size' => 0,
            'width' => 0,
            'height' => 0,
            'mime' => '',
            'error' => $error,
        ];
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return $fail(__('فایل محلی عکس پیدا نشد یا خواندنی نیست.', 'woo-telegram-bale-publisher'));
        }
        $size = filesize($path);
        if ($size === false || $size < 1) {
            return $fail(__('فایل عکس خالی یا نامعتبر است.', 'woo-telegram-bale-publisher'));
        }
        if ($size > self::MAX_PHOTO_BYTES) {
            return $fail(__('حجم فایل عکس از حد مجاز ۱۰ مگابایت برای ارسال بیشتر است.', 'woo-telegram-bale-publisher'));
        }
        $dimensions = function_exists('getimagesize') ? getimagesize($path) : false;
        if (!is_array($dimensions)) {
            return $fail(__('فایل انتخاب‌شده تصویر معتبر JPG، PNG یا WebP نیست.', 'woo-telegram-bale-publisher'));
        }
        $width = (int) ($dimensions[0] ?? 0);
        $height = (int) ($dimensions[1] ?? 0);
        $mime = self::normalizePhotoMime((string) ($dimensions['mime'] ?? ''));
        if ($mime === '' && function_exists('wp_get_image_mime')) {
            $maybe = wp_get_image_mime($path);
            if (is_string($maybe)) {
                $mime = self::normalizePhotoMime($maybe);
            }
        }
        if ($mime === '' && function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $maybe = finfo_file($finfo, $path);
                finfo_close($finfo);
                if (is_string($maybe)) {
                    $mime = self::normalizePhotoMime($maybe);
                }
            }
        }
        if (!in_array($mime, self::PHOTO_MIMES, true)) {
            return $fail(__('محتوای فایل با تصویر معتبر JPG، PNG یا WebP مطابقت ندارد.', 'woo-telegram-bale-publisher'));
        }
        $expected = self::normalizePhotoMime($expectedMime);
        if ($expected !== '' && $expected !== $mime) {
            return $fail(__('نوع فایل اعلام‌شده با محتوای واقعی عکس مطابقت ندارد.', 'woo-telegram-bale-publisher'));
        }
        if ($width < 1 || $height < 1) {
            return $fail(__('ابعاد عکس معتبر نیست.', 'woo-telegram-bale-publisher'));
        }
        if ($width + $height > self::MAX_DIMENSION_SUM) {
            return $fail(__('مجموع عرض و ارتفاع عکس از محدودیت ۱۰۰۰۰ پیکسل برای ارسال بیشتر است.', 'woo-telegram-bale-publisher'));
        }
        $ratio = max($width, $height) / max(1, min($width, $height));
        if ($ratio > self::MAX_ASPECT_RATIO) {
            return $fail(__('نسبت ابعاد عکس از محدودیت ۲۰ به ۱ برای ارسال بیشتر است.', 'woo-telegram-bale-publisher'));
        }
        return [
            'ok' => true,
            'size' => (int) $size,
            'width' => $width,
            'height' => $height,
            'mime' => $mime,
            'error' => '',
        ];
    }

    private static function normalizePhotoMime(string $mime): string
    {
        $mime = strtolower(trim($mime));
        return match ($mime) {
            'image/jpg', 'image/pjpeg' => 'image/jpeg',
            'image/x-png' => 'image/png',
            default => $mime,
        };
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
