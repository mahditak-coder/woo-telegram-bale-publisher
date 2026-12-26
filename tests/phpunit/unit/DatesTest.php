<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Dates;

final class DatesTest extends TestCase
{
    public function testPersianAndLatinDigitsRoundTrip(): void
    {
        $this->assertSame('۱۴۰۵/۱۰/۰۵ ۲۰:۳۰', Dates::toPersianDigits('1405/10/05 20:30'));
        $this->assertSame('1405/10/05 20:30', Dates::toLatinDigits('۱۴۰۵/۱۰/۰۵ ۲۰:۳۰'));
        $this->assertSame('1405/10/05', Dates::toLatinDigits('١٤٠٥/١٠/٠٥'));
    }

    public function testGregorianToJalaliMatchesKnownNowruzDates(): void
    {
        $this->assertSame([1403, 1, 1], Dates::gregorianToJalali(2024, 3, 20));
        $this->assertSame([1404, 1, 1], Dates::gregorianToJalali(2025, 3, 21));
        $this->assertSame([1405, 1, 1], Dates::gregorianToJalali(2026, 3, 21));
        $this->assertSame([1405, 10, 5], Dates::gregorianToJalali(2026, 12, 26));
        $this->assertSame([1403, 12, 30], Dates::gregorianToJalali(2025, 3, 20));
        $this->assertSame([1404, 12, 29], Dates::gregorianToJalali(2026, 3, 20));
        $this->assertSame([2026, 12, 26], Dates::jalaliToGregorian(1405, 10, 5));
        $this->assertSame([2026, 3, 21], Dates::jalaliToGregorian(1405, 1, 1));
    }

    public function testJalaliValidationRejectsImpossibleDatesAndNonLeapEsfand30(): void
    {
        $this->assertTrue(Dates::isValidJalali(1403, 12, 30));
        $this->assertFalse(Dates::isValidJalali(1404, 12, 30));
        $this->assertFalse(Dates::isValidJalali(1405, 13, 1));
        $this->assertFalse(Dates::isValidJalali(1405, 7, 31));
        $this->assertTrue(Dates::isValidJalali(1405, 10, 5));
        $this->assertFalse(Dates::isValidJalali(1405, 0, 5));
        $this->assertFalse(Dates::isValidJalali(1405, 5, 0));
    }

    public function testFormatUtcConvertsToTehranWithPersianDigits(): void
    {
        $this->assertSame('۱۴۰۵/۱۰/۰۵ ۲۰:۰۴', Dates::formatUtc('2026-12-26 16:34:00'));
        $this->assertSame('۱۴۰۵/۱۰/۰۵', Dates::formatUtc('2026-12-26 16:34:00', Dates::FORMAT_DATE));
        $this->assertSame('۲۰:۰۴', Dates::formatUtc('2026-12-26 16:34:00', Dates::FORMAT_TIME));
        // 21:00 UTC is already the next day in Tehran (UTC+03:30).
        $this->assertSame('۱۴۰۵/۰۱/۰۱ ۰۰:۳۰', Dates::formatUtc('2026-03-20 21:00:00'));
        $this->assertSame('۱۴۰۵/۱۰/۰۵ ۲۰:۰۴', Dates::formatTimestamp((int) strtotime('2026-12-26 16:34:00 UTC')));
        $this->assertSame('—', Dates::formatUtc(''));
        $this->assertSame('—', Dates::formatUtc(null));
        $this->assertSame('—', Dates::formatUtc('0000-00-00 00:00:00'));
        $this->assertSame('—', Dates::formatUtc('not-a-date'));
    }

    public function testParseLocalToUtcAcceptsPersianAndLatinDigitsAndJalaliOrGregorian(): void
    {
        $persian = Dates::parseLocalToUtc('۱۴۰۵/۱۰/۰۵', '۲۰:۳۰');
        $this->assertTrue($persian['ok'] ?? false);
        $this->assertSame('2026-12-26 17:00:00', $persian['utc'] ?? '');
        $this->assertSame((int) strtotime('2026-12-26 17:00:00 UTC'), $persian['timestamp'] ?? 0);

        $latinDash = Dates::parseLocalToUtc('1405-10-05', '20:30');
        $this->assertSame($persian['utc'], $latinDash['utc'] ?? '');

        $gregorian = Dates::parseLocalToUtc('2026-12-26', '20:30');
        $this->assertSame($persian['utc'], $gregorian['utc'] ?? '');

        // Midnight Tehran is 20:30 on the previous UTC day.
        $midnight = Dates::parseLocalToUtc('1405/10/05', '00:00');
        $this->assertSame('2026-12-25 20:30:00', $midnight['utc'] ?? '');
    }

    public function testParseLocalToUtcRejectsEmptyInvalidDateAndInvalidTime(): void
    {
        $empty = Dates::parseLocalToUtc('', '20:30');
        $this->assertFalse($empty['ok'] ?? true);
        $this->assertStringContainsString('تاریخ', (string) ($empty['error'] ?? ''));

        $badDate = Dates::parseLocalToUtc('1404/12/30', '10:00');
        $this->assertFalse($badDate['ok'] ?? true);
        $this->assertStringContainsString('شمسی', (string) ($badDate['error'] ?? ''));

        $badTime = Dates::parseLocalToUtc('1405/10/05', '25:99');
        $this->assertFalse($badTime['ok'] ?? true);
        $this->assertStringContainsString('ساعت', (string) ($badTime['error'] ?? ''));
    }

    public function testLocalInputFromUtcRoundTripsBackToSameUtc(): void
    {
        $input = Dates::localInputFromUtc('2026-12-26 17:00:00');
        $this->assertSame('۱۴۰۵/۱۰/۰۵', $input['date']);
        $this->assertSame('۲۰:۳۰', $input['time']);
        $parsed = Dates::parseLocalToUtc($input['date'], $input['time']);
        $this->assertSame('2026-12-26 17:00:00', $parsed['utc'] ?? '');
        $fromTs = Dates::localInputFromTimestamp((int) strtotime('2026-12-26 17:00:00 UTC'));
        $this->assertSame($input, $fromTs);
    }
}
