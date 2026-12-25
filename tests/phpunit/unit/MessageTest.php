<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Message;
use WCTBP\Str;

final class MessageTest extends TestCase
{
    private const URL = 'https://shop.example.com/product/test/?utm_source=wctbp_telegram&utm_medium=channel';

    public function testProviderSpecificAnchorsUseShortLabelAndNeverShowRawUrl(): void
    {
        $telegram = Message::anchor(self::URL, 'telegram');
        $this->assertSame(
            '<a href="https://shop.example.com/product/test/?utm_source=wctbp_telegram&amp;utm_medium=channel">مشاهده محصول</a>',
            $telegram
        );
        $this->assertSame('مشاهده محصول', Message::visibleText($telegram, 'telegram'));
        $this->assertSame(Str::length('مشاهده محصول'), Message::visibleLength($telegram, 'telegram'));
        $this->assertStringNotContainsString('shop.example.com', Message::visibleText($telegram, 'telegram'));

        $bale = Message::anchor(self::URL, 'bale');
        $this->assertSame(
            '[مشاهده محصول](https://shop.example.com/product/test/?utm_source=wctbp_telegram&utm_medium=channel)',
            $bale
        );
        $this->assertSame('مشاهده محصول', Message::visibleText($bale, 'bale'));
        $this->assertSame(Str::length('مشاهده محصول'), Message::visibleLength($bale, 'bale'));
        $this->assertStringNotContainsString('shop.example.com', Message::visibleText($bale, 'bale'));

        $this->assertSame('', Message::anchor('javascript:alert(1)', 'telegram'));
        $this->assertSame('', Message::anchor('/relative', 'bale'));
        $this->assertTrue(Message::supportsHtml('telegram'));
        $this->assertFalse(Message::supportsHtml('bale'));
    }

    public function testMarkupIsEscapedPerProviderSoContentCannotInjectMarkup(): void
    {
        $raw = '<b>bold</b> & "quote" [x](https://evil.example) *star* _under_';
        $telegram = Message::escapeText($raw, 'telegram');
        $this->assertStringNotContainsString('<b>', $telegram);
        $this->assertStringContainsString('&lt;b&gt;bold&lt;/b&gt; &amp; "quote"', $telegram);
        $this->assertStringContainsString('[x](https://evil.example)', $telegram);
        $this->assertSame($raw, Message::visibleText($telegram, 'telegram'));

        $bale = Message::escapeText($raw, 'bale');
        $this->assertStringContainsString('<b>bold</b> & "quote"', $bale);
        $this->assertStringContainsString('\\[x\\](https://evil.example)', $bale);
        $this->assertStringContainsString('\\*star\\*', $bale);
        $this->assertStringContainsString('\\_under\\_', $bale);
        $this->assertSame($raw, Message::visibleText($bale, 'bale'));

        // Hashtags keep intraword underscores (Bale italic needs phrase delimiters).
        $hashtag = Message::escapeText('خرید #دسته_آزمایشی_ووکامرس و (ویژه)', 'bale');
        $this->assertSame('خرید #دسته_آزمایشی_ووکامرس و (ویژه)', $hashtag);
    }

    public function testRawProductUrlsAreReplacedByAnchorsInBodyText(): void
    {
        $untracked = 'https://shop.example.com/product/test/';
        $text = 'برای خرید به ' . $untracked . ' یا ' . self::URL . ' مراجعه کنید';
        $telegram = Message::escapeWithLinks($text, 'telegram', self::URL, [$untracked]);
        $this->assertSame(2, substr_count($telegram, '<a href="https://shop.example.com/product/test/?utm_source=wctbp_telegram&amp;utm_medium=channel">مشاهده محصول</a>'));
        $this->assertStringNotContainsString('<a href="https://shop.example.com/product/test/">', $telegram);
        $visible = Message::visibleText($telegram, 'telegram');
        $this->assertStringContainsString('برای خرید به مشاهده محصول یا مشاهده محصول مراجعه کنید', $visible);
        $this->assertStringNotContainsString('shop.example.com', $visible);

        $bale = Message::escapeWithLinks($text, 'bale', self::URL, [$untracked]);
        $this->assertSame(2, substr_count($bale, '[مشاهده محصول](' . self::URL . ')'));
        $this->assertStringNotContainsString('shop.example.com', Message::visibleText($bale, 'bale'));
    }

    public function testVisibleLengthIgnoresAnchorHrefAndMarkup(): void
    {
        $longUrl = 'https://shop.example.com/product/test/?utm_source=wctbp_telegram&utm_medium=channel&utm_campaign=' . str_repeat('x', 120);
        $html = str_repeat('a', 1024) . ' ' . Message::anchor($longUrl, 'telegram');
        $this->assertGreaterThan(1100, strlen($html));
        $this->assertSame(1024 + 1 + Str::length('مشاهده محصول'), Message::visibleLength($html, 'telegram'));
        $this->assertSame(1024 + 1 + Str::length('مشاهده محصول'), Message::visibleLength(Message::escapeText(str_repeat('a', 1024), 'telegram') . ' ' . Message::anchor($longUrl, 'telegram'), 'telegram'));
    }

    public function testPublicUrlDetectionRejectsLocalPrivateAndSpecialUseHosts(): void
    {
        foreach ([
            'https://shop.example.com/product/1',
            'http://www.shop.co.uk/p?x=1',
            'https://93.184.216.34/product',
        ] as $public) {
            $this->assertTrue(Message::isPublicUrl($public), 'expected public: ' . $public);
        }
        foreach ([
            '',
            'not-a-url',
            'ftp://shop.example.com/file',
            'http://localhost:8098/?product=1',
            'http://127.0.0.1:8098/?product=1',
            'http://[::1]:8098/',
            'http://10.0.0.5/product',
            'http://192.168.1.20/product',
            'http://172.16.0.9/product',
            'https://shop.local/product',
            'https://shop.internal/product',
            'https://shop.test/product',
            'http://intranet/product',
        ] as $private) {
            $this->assertFalse(Message::isPublicUrl($private), 'expected non-public: ' . $private);
        }
        $this->assertSame('', Message::publicUrlWarning('https://shop.example.com/product/1'));
        $this->assertNotSame('', Message::publicUrlWarning('http://127.0.0.1:8098/?product=1'));
        $this->assertSame('', Message::publicUrlWarning(''));
    }
}
