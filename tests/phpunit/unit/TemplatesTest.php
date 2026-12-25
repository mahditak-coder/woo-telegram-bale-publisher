<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Str;
use WCTBP\Templates;

final class TemplatesTest extends TestCase
{
    public function testDefaultTemplatesExistAndUseOnlyKnownVariables(): void
    {
        $defaults = Templates::defaults();
        $this->assertArrayHasKey('standard', $defaults);
        $this->assertArrayHasKey('sale', $defaults);
        $this->assertArrayHasKey('short', $defaults);
        foreach ($defaults as $slug => $template) {
            $this->assertNotSame('', $template['name']);
            $this->assertNotSame('', $template['body']);
            $this->assertLessThanOrEqual(Templates::MAX_BODY, Str::length($template['body']), $slug);
            $this->assertSame([], Templates::unknownTokens($template['body']), 'default template ' . $slug . ' has unknown variables');
        }
    }

    public function testUnknownTokensReportsOnlyUnknownOnes(): void
    {
        $body = '{title} {price} {link} {attribute:pa_color} {attribute:} {bogus} {bogus} {متن}';
        $unknown = Templates::unknownTokens($body);
        $this->assertContains('bogus', $unknown);
        $this->assertNotContains('title', $unknown);
        $this->assertNotContains('price', $unknown);
        $this->assertNotContains('link', $unknown);
        $this->assertNotContains('attribute:pa_color', $unknown);
        $this->assertSame(1, count(array_keys($unknown, 'bogus', true)));
    }

    public function testVariablesListIsUnique(): void
    {
        $vars = Templates::variables();
        $this->assertSame($vars, array_values(array_unique($vars)));
        foreach (['title', 'price', 'regular_price', 'discount_percent', 'stock_status', 'sku', 'categories', 'short_description', 'description', 'attributes', 'link', 'cta', 'shop_name', 'hashtags'] as $expected) {
            $this->assertContains($expected, $vars);
        }
    }

    public function testSanitizeBodyStripsTagsShortcodesAndControlCharacters(): void
    {
        $dirty = "<script>alert(1)</script>[gallery ids=\"1,2\"]\n\n\n\r\n<b>سلام</b>\x00\x07 دنیا  ";
        $clean = Templates::sanitizeBody($dirty);
        $this->assertStringNotContainsString('<', $clean);
        $this->assertStringNotContainsString('alert(1)', $clean);
        $this->assertStringNotContainsString('[gallery', $clean);
        $this->assertStringNotContainsString("\x00", $clean);
        $this->assertStringContainsString('سلام', $clean);
        $this->assertStringNotContainsString("\n\n\n", $clean);
        $this->assertSame(trim($clean), $clean);
    }

    public function testSanitizeBodyConvertsLineEndings(): void
    {
        $this->assertSame("line1\nline2\nline3", Templates::sanitizeBody("line1\r\nline2\rline3"));
    }

    public function testDefaultTemplatesUseSinglePurchasePathPlaceholders(): void
    {
        $defaults = Templates::defaults();
        foreach ($defaults as $slug => $template) {
            $this->assertStringNotContainsString('{link}', $template['body'], 'default template must not force a duplicate text link: ' . $slug);
            $this->assertStringContainsString('{cta}', $template['body'], 'default template must include CTA: ' . $slug);
            $this->assertStringContainsString('{price_block}', $template['body'], 'default template must use price_block: ' . $slug);
        }
        $this->assertSame("✨ {title}\n\n{short_description}\n\n{price_block}\n📦 وضعیت: {stock_status}\n🏷 دسته: {categories}\n🔖 کد: {sku}\n\n{cta}\n\n{hashtags}", $defaults['standard']['body']);
    }
}
