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
            'image_url' => 'https://example.test/wp-content/uploads/photo.jpg',
        ];
        $product = new \WC_Product(['id' => 10, 'image_id' => 50]);
        $media = Media::forProduct($product);
        $this->assertSame('photo', $media['mode']);
        $this->assertTrue($media['has_media']);
        $this->assertSame(1024, $media['caption_limit']);
        $this->assertSame('photo|50|https://example.test/wp-content/uploads/photo.jpg', $media['identity']);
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
            'image_url' => 'https://example.test/photo.png',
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
            'image_url' => 'https://example.test/parent.webp',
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
}
