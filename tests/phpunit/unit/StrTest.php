<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Str;

final class StrTest extends TestCase
{
    public function testLengthAndTruncateCountCharactersNotBytes(): void
    {
        $persian = 'سلام دنیا';
        $this->assertSame(9, Str::length($persian));
        $this->assertGreaterThan(9, strlen($persian), 'fixture must be multi-byte');
        $this->assertSame('سلام', Str::truncate($persian, 4));
        $this->assertSame('سلام', Str::substr($persian, 0, 4));
        $this->assertSame('دنیا', Str::substr($persian, 5));
        $this->assertSame('', Str::truncate($persian, 0));
        $this->assertSame($persian, Str::truncate($persian, 9));
        $this->assertSame($persian, Str::truncate($persian, 100));
    }

    public function testEmojiAndMixedScriptsAreNeverSplitMidCodePoint(): void
    {
        $value = '🎁 پیشنهاد ویژه';
        $this->assertSame(14, Str::length($value));
        $cut = Str::truncate($value, 1);
        $this->assertSame('🎁', $cut);
        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'));
        $prefix = Str::truncate($value, 5);
        $this->assertTrue(mb_check_encoding($prefix, 'UTF-8'));
        $this->assertSame('🎁 پیش', $prefix);
    }

    public function testUnicodeFallbackMatchesMbstringResultsWithoutExtension(): void
    {
        $samples = [
            'سلام دنیا',
            '🎁 پیشنهاد ویژه',
            'abc',
            '',
            '中文测试文本',
            "خط اول\nخط دوم",
        ];
        foreach ($samples as $sample) {
            $this->assertSame(mb_strlen($sample, 'UTF-8'), Str::unicodeLength($sample), $sample);
            $this->assertSame(mb_substr($sample, 0, 4, 'UTF-8'), Str::unicodeSubstr($sample, 0, 4), $sample);
            $this->assertSame(mb_substr($sample, 2, null, 'UTF-8'), Str::unicodeSubstr($sample, 2), $sample);
        }
        $this->assertSame('', Str::unicodeSubstr('', 0, 3));
        $this->assertSame('دنیا', Str::unicodeSubstr('سلام دنیا', -4));
    }

    public function testUnicodeFallbackNeverSplitsMultibyteSequence(): void
    {
        $persian = 'متن فارسی طولانی برای آزمون برش';
        $cut = Str::unicodeSubstr($persian, 0, 7);
        $this->assertTrue(mb_check_encoding($cut, 'UTF-8'));
        $this->assertSame(7, Str::unicodeLength($cut));
        $this->assertStringStartsWith($cut, $persian);
    }
}
