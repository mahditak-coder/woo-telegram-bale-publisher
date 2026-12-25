<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Media;

final class MediaTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wctbp_unit'] = ['meta' => [], 'posts' => [], 'products' => []];
    }

    public function testHttpUrlValidation(): void
    {
        $this->assertTrue(Media::isHttpUrl('https://example.test/a.jpg'));
        $this->assertTrue(Media::isHttpUrl('http://example.test/a.jpg?x=1'));
        $this->assertFalse(Media::isHttpUrl(''));
        $this->assertFalse(Media::isHttpUrl('ftp://example.test/a.jpg'));
        $this->assertFalse(Media::isHttpUrl('javascript:alert(1)'));
        $this->assertFalse(Media::isHttpUrl('https://'));
        $this->assertFalse(Media::isHttpUrl('/relative/path.jpg'));
    }

    public function testValidateVideoUrlAcceptsDirectVideoExtensionsOnly(): void
    {
        $ok = Media::validateVideoUrl('https://cdn.example.test/uploads/demo.mp4');
        $this->assertTrue($ok['ok']);
        $this->assertSame('https://cdn.example.test/uploads/demo.mp4', $ok['url']);

        $withQuery = Media::validateVideoUrl('https://cdn.example.test/demo.WEBM?token=abc');
        $this->assertTrue($withQuery['ok']);

        foreach ([
            'https://cdn.example.test/page.html',
            'https://cdn.example.test/demo.exe',
            'https://user:pass@cdn.example.test/demo.mp4',
            'ftp://cdn.example.test/demo.mp4',
            '',
            'not a url',
        ] as $bad) {
            $result = Media::validateVideoUrl($bad);
            $this->assertFalse($result['ok'], 'must reject: ' . $bad);
            $this->assertNotEmpty($result['error']);
        }
    }

    public function testModeLabels(): void
    {
        $this->assertSame('فقط متن', Media::modeLabel('text'));
        $this->assertSame('تصویر + کپشن', Media::modeLabel('photo'));
        $this->assertSame('ویدیو + کپشن', Media::modeLabel('video'));
        $this->assertSame('فقط متن', Media::modeLabel('unknown'));
    }

    public function testTextOnlyProduct(): void
    {
        $product = new \WC_Product(['id' => 10, 'image_id' => 0]);
        $media = Media::forProduct($product);
        $this->assertSame('text', $media['mode']);
        $this->assertFalse($media['has_media']);
        $this->assertSame('text', $media['identity']);
        $this->assertSame(4096, $media['caption_limit']);
        $this->assertSame([], $media['warnings']);
    }

    public function testPhotoProductUsesValidAttachment(): void
    {
        $GLOBALS['wctbp_unit']['posts'][50] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'image/jpeg',
            'image_url' => 'https://cdn.example.com/wp-content/uploads/photo.jpg',
        ];
        $product = new \WC_Product(['id' => 10, 'image_id' => 50]);
        $media = Media::forProduct($product);
        $this->assertSame('photo', $media['mode']);
        $this->assertTrue($media['has_media']);
        $this->assertSame(1024, $media['caption_limit']);
        $this->assertSame('photo|50|https://cdn.example.com/wp-content/uploads/photo.jpg', $media['identity']);
        $this->assertTrue($media['photo']['ok']);
    }

    public function testUnsupportedPhotoFormatIsSkippedWithWarning(): void
    {
        $GLOBALS['wctbp_unit']['posts'][51] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'image/svg+xml',
            'image_url' => 'https://example.test/logo.svg',
        ];
        $product = new \WC_Product(['id' => 10, 'image_id' => 51]);
        $media = Media::forProduct($product);
        $this->assertSame('text', $media['mode']);
        $this->assertFalse($media['photo']['ok']);
        $this->assertCount(1, $media['warnings']);
    }

    public function testVideoMetaTakesPrecedenceOverPhoto(): void
    {
        $GLOBALS['wctbp_unit']['posts'][50] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'image/png',
            'image_url' => 'https://cdn.example.com/photo.png',
        ];
        $GLOBALS['wctbp_unit']['posts'][60] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'video/mp4',
            'url' => 'https://example.test/video.mp4',
        ];
        $GLOBALS['wctbp_unit']['meta'][10][Media::META_VIDEO_ID] = 60;
        $product = new \WC_Product(['id' => 10, 'image_id' => 50]);
        $media = Media::forProduct($product);
        $this->assertSame('video', $media['mode']);
        $this->assertSame('video|https://example.test/video.mp4', $media['identity']);
        $this->assertSame(1024, $media['caption_limit']);
    }

    public function testVariationInheritsParentPhotoAndVideoMeta(): void
    {
        $GLOBALS['wctbp_unit']['posts'][50] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'image/webp',
            'image_url' => 'https://cdn.example.com/parent.webp',
        ];
        $GLOBALS['wctbp_unit']['meta'][10][Media::META_VIDEO_URL] = 'https://example.test/parent-video.MP4';
        $parent = new \WC_Product(['id' => 10, 'image_id' => 50, 'types' => ['variable']]);
        $GLOBALS['wctbp_unit']['products'][10] = $parent;
        $variation = new \WC_Product(['id' => 11, 'parent_id' => 10, 'types' => ['variation'], 'image_id' => 0]);
        $media = Media::forProduct($variation);
        $this->assertSame('video', $media['mode']);
        $this->assertSame('video|https://example.test/parent-video.MP4', $media['identity']);
        $this->assertTrue($media['photo']['ok'], 'photo fallback from parent must still resolve');
    }

    public function testTrashedAttachmentIsRejected(): void
    {
        $GLOBALS['wctbp_unit']['posts'][52] = [
            'post_type' => 'attachment',
            'post_status' => 'trash',
            'mime' => 'image/jpeg',
            'image_url' => 'https://example.test/deleted.jpg',
        ];
        $result = Media::photoAttachment(52);
        $this->assertFalse($result['ok']);
        $this->assertNotEmpty($result['error']);
    }

    private function tempFile(string $contents): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'wctbp-media-');
        file_put_contents($path, $contents);
        return $path;
    }

    private function pngHeader(int $width, int $height): string
    {
        return "\x89PNG\r\n\x1a\n"
            . pack('N', 13) . 'IHDR' . pack('N', $width) . pack('N', $height)
            . "\x08\x06\x00\x00\x00"
            . "\x00\x00\x00\x00"
            . pack('N', 0) . 'IEND' . "\x00\x00\x00\x00";
    }

    private function onePixelPng(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    }

    public function testPhotoAttachmentUsesValidatedLocalFileForMultipartUpload(): void
    {
        $path = $this->tempFile($this->onePixelPng());
        try {
            $GLOBALS['wctbp_unit']['posts'][60] = [
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'mime' => 'image/png',
                'image_url' => 'https://cdn.example.com/wp-content/uploads/photo.png',
                'file' => $path,
            ];
            $result = Media::photoAttachment(60);
            $this->assertTrue($result['ok']);
            $this->assertSame($path, $result['file']);
            $this->assertSame('image/png', $result['mime']);
            $this->assertSame(filesize($path), $result['size']);
            $this->assertSame(1, $result['width']);
            $this->assertSame(1, $result['height']);
            $this->assertSame('', $result['error']);

            $product = new \WC_Product(['id' => 10, 'image_id' => 60]);
            $media = Media::forProduct($product);
            $this->assertSame('photo', $media['mode']);
            $this->assertSame([], $media['warnings']);
        } finally {
            @unlink($path);
        }
    }

    public function testAttachmentFilePathFallsBackToUploadsDirectoryMeta(): void
    {
        $path = $this->tempFile($this->onePixelPng());
        try {
            $GLOBALS['wctbp_unit']['upload_basedir'] = dirname($path);
            $GLOBALS['wctbp_unit']['meta'][61]['_wp_attached_file'] = basename($path);
            $GLOBALS['wctbp_unit']['posts'][61] = [
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'mime' => 'image/png',
                'image_url' => 'https://cdn.example.com/wp-content/uploads/' . basename($path),
            ];
            $result = Media::photoAttachment(61);
            $this->assertTrue($result['ok']);
            $this->assertSame($path, $result['file']);
            $this->assertSame($path, Media::attachmentFilePath(61));
        } finally {
            @unlink($path);
        }
    }

    public function testCorruptLocalPhotoIsRejectedWithoutUrlBypassAndFallsBackToText(): void
    {
        $path = $this->tempFile('definitely not an image');
        try {
            $GLOBALS['wctbp_unit']['posts'][62] = [
                'post_type' => 'attachment',
                'post_status' => 'inherit',
                'mime' => 'image/jpeg',
                'image_url' => 'https://cdn.example.com/wp-content/uploads/fake.jpg',
                'file' => $path,
            ];
            $result = Media::photoAttachment(62);
            $this->assertFalse($result['ok']);
            $this->assertSame('', $result['file']);
            $this->assertNotSame('', $result['error']);

            $product = new \WC_Product(['id' => 10, 'image_id' => 62]);
            $media = Media::forProduct($product);
            $this->assertSame('text', $media['mode']);
            $this->assertFalse($media['photo']['ok']);
            $this->assertCount(1, $media['warnings']);
        } finally {
            @unlink($path);
        }
    }

    public function testPhotoWithoutLocalFileRequiresPublicUrlFallback(): void
    {
        $GLOBALS['wctbp_unit']['posts'][63] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'image/jpeg',
            'image_url' => 'http://127.0.0.1:8098/wp-content/uploads/local.jpg',
        ];
        $result = Media::photoAttachment(63);
        $this->assertFalse($result['ok']);
        $this->assertNotSame('', $result['error']);

        $GLOBALS['wctbp_unit']['posts'][64] = [
            'post_type' => 'attachment',
            'post_status' => 'inherit',
            'mime' => 'image/jpeg',
            'image_url' => 'https://cdn.example.com/wp-content/uploads/public.jpg',
        ];
        $public = Media::photoAttachment(64);
        $this->assertTrue($public['ok']);
        $this->assertSame('', $public['file']);
        $this->assertSame('https://cdn.example.com/wp-content/uploads/public.jpg', $public['url']);
    }

    public function testValidatePhotoFileEnforcesMimeSizeDimensionsAndAspectRatio(): void
    {
        $okPath = $this->tempFile($this->pngHeader(800, 600));
        $ratioPath = $this->tempFile($this->pngHeader(3000, 100));
        $sumPath = $this->tempFile($this->pngHeader(9000, 2000));
        $bigPath = $this->tempFile('x');
        $handle = fopen($bigPath, 'r+');
        if ($handle !== false) {
            ftruncate($handle, Media::MAX_PHOTO_BYTES + 1);
            fclose($handle);
        }
        try {
            $ok = Media::validatePhotoFile($okPath, 'image/png');
            $this->assertTrue($ok['ok']);
            $this->assertSame(800, $ok['width']);
            $this->assertSame(600, $ok['height']);
            $this->assertSame('image/png', $ok['mime']);

            $mismatch = Media::validatePhotoFile($okPath, 'image/jpeg');
            $this->assertFalse($mismatch['ok']);
            $this->assertStringContainsString('مطابقت', $mismatch['error']);

            $ratio = Media::validatePhotoFile($ratioPath);
            $this->assertFalse($ratio['ok']);
            $this->assertStringContainsString('۲۰', $ratio['error']);

            $sum = Media::validatePhotoFile($sumPath);
            $this->assertFalse($sum['ok']);
            $this->assertStringContainsString('۱۰۰۰۰', $sum['error']);

            $big = Media::validatePhotoFile($bigPath);
            $this->assertFalse($big['ok']);
            $this->assertStringContainsString('۱۰', $big['error']);

            $missing = Media::validatePhotoFile('/nonexistent/wctbp.png');
            $this->assertFalse($missing['ok']);
        } finally {
            @unlink($okPath);
            @unlink($ratioPath);
            @unlink($sumPath);
            @unlink($bigPath);
        }
    }
}
