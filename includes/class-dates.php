<?php
/**
 * Central Persian/Jalali date and time formatting for Asia/Tehran.
 *
 * All timestamps are stored in UTC in the database; this class is the single
 * place that converts them for display and converts user-entered Jalali
 * date/time (Asia/Tehran) back to UTC. The JavaScript twin lives in
 * assets/datetime.js (window.WCTBPDateTime) and must stay algorithmically
 * identical.
 *
 * @package WCTBP
 */

declare(strict_types=1);

namespace WCTBP;

if (!defined('ABSPATH')) {
    exit;
}

final class Dates
{
    public const TIMEZONE = 'Asia/Tehran';
    public const FORMAT_DATETIME = 'datetime';
    public const FORMAT_DATE = 'date';
    public const FORMAT_TIME = 'time';

    private const PERSIAN_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    private const ARABIC_DIGITS = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    private const LATIN_DIGITS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    public static function timezone(): \DateTimeZone
    {
        return new \DateTimeZone(self::TIMEZONE);
    }

    public static function toPersianDigits(string $value): string
    {
        return str_replace(self::LATIN_DIGITS, self::PERSIAN_DIGITS, $value);
    }

    public static function toLatinDigits(string $value): string
    {
        $value = str_replace(self::PERSIAN_DIGITS, self::LATIN_DIGITS, $value);
        return str_replace(self::ARABIC_DIGITS, self::LATIN_DIGITS, $value);
    }

    /**
     * Converts a Gregorian calendar date to the Solar Hijri (Jalali) calendar.
     *
     * @return array{0:int,1:int,2:int} [year, month, day]
     */
    public static function gregorianToJalali(int $gy, int $gm, int $gd): array
    {
        $gDaysInMonth = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = $gm > 2 ? $gy + 1 : $gy;
        $days = 355666
            + (365 * $gy)
            + intdiv($gy2 + 3, 4)
            - intdiv($gy2 + 99, 100)
            + intdiv($gy2 + 399, 400)
            + $gd
            + ($gDaysInMonth[max(0, min(12, $gm - 1))] ?? 0);
        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }
        return [$jy, $jm, $jd];
    }

    /**
     * Converts a Solar Hijri (Jalali) calendar date to the Gregorian calendar.
     *
     * @return array{0:int,1:int,2:int} [year, month, day]
     */
    public static function jalaliToGregorian(int $jy, int $jm, int $jd): array
    {
        $jy += 1595;
        $days = -355668
            + (365 * $jy)
            + (intdiv($jy, 33) * 8)
            + intdiv(($jy % 33) + 3, 4)
            + $jd
            + ($jm < 7 ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);
        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $days--;
            $gy += 100 * intdiv($days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $leap = ($gy % 4 === 0 && $gy % 100 !== 0) || $gy % 400 === 0;
        $gDaysInMonth = [0, 31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        $gm = 1;
        while ($gm <= 12 && $gd > $gDaysInMonth[$gm]) {
            $gd -= $gDaysInMonth[$gm];
            $gm++;
        }
        return [$gy, $gm, $gd];
    }

    public static function isValidJalali(int $jy, int $jm, int $jd): bool
    {
        if ($jy < 1 || $jy > 3177 || $jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
            return false;
        }
        [$gy, $gm, $gd] = self::jalaliToGregorian($jy, $jm, $jd);
        if (!checkdate($gm, $gd, $gy)) {
            return false;
        }
        [$jy2, $jm2, $jd2] = self::gregorianToJalali($gy, $gm, $gd);
        return $jy2 === $jy && $jm2 === $jm && $jd2 === $jd;
    }

    /**
     * Formats a stored UTC MySQL datetime as Persian digits in Asia/Tehran.
     */
    public static function formatUtc(?string $utc, string $style = self::FORMAT_DATETIME): string
    {
        $utc = trim((string) $utc);
        if ($utc === '' || str_starts_with($utc, '0000-00-00')) {
            return '—';
        }
        try {
            $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        } catch (\Throwable $error) {
            return '—';
        }
        $parts = self::tehranParts($date);
        if ($parts === null) {
            return '—';
        }
        return self::formatParts($parts, $style);
    }

    public static function formatTimestamp(int $timestamp, string $style = self::FORMAT_DATETIME): string
    {
        if ($timestamp < 1) {
            return '—';
        }
        $date = (new \DateTimeImmutable('@' . $timestamp))->setTimezone(self::timezone());
        $parts = self::tehranParts($date);
        if ($parts === null) {
            return '—';
        }
        return self::formatParts($parts, $style);
    }

    /**
     * Returns the Tehran Jalali date/time input values for a stored UTC value.
     *
     * @return array{date:string, time:string}
     */
    public static function localInputFromUtc(?string $utc): array
    {
        $formatted = self::formatPartsFromUtc((string) $utc);
        if ($formatted === null) {
            return ['date' => '', 'time' => ''];
        }
        return [
            'date' => self::toPersianDigits(sprintf('%04d/%02d/%02d', $formatted['jy'], $formatted['jm'], $formatted['jd'])),
            'time' => self::toPersianDigits(sprintf('%02d:%02d', $formatted['hh'], $formatted['mi'])),
        ];
    }

    /**
     * @return array{date:string, time:string}
     */
    public static function localInputFromTimestamp(int $timestamp): array
    {
        if ($timestamp < 1) {
            return ['date' => '', 'time' => ''];
        }
        return self::localInputFromUtc(gmdate('Y-m-d H:i:s', $timestamp));
    }

    /**
     * Converts a Jalali (or Gregorian year > 1700) date and HH:MM time entered
     * in Asia/Tehran to a stored UTC datetime and Unix timestamp.
     *
     * @return array{ok:bool, utc?:string, timestamp?:int, error?:string}
     */
    public static function parseLocalToUtc(string $dateInput, string $timeInput): array
    {
        $date = trim(self::toLatinDigits($dateInput));
        $time = trim(self::toLatinDigits($timeInput));
        if ($date === '' || $time === '') {
            return ['ok' => false, 'error' => __('تاریخ و ساعت را وارد کنید.', 'woo-telegram-bale-publisher')];
        }
        $date = str_replace(['-', '／'], '/', $date);
        $time = str_replace(['：'], ':', $time);
        if (!preg_match('#^(\d{3,4})/(\d{1,2})/(\d{1,2})$#', $date, $dateMatch)) {
            return ['ok' => false, 'error' => __('تاریخ واردشده معتبر نیست؛ تاریخ شمسی را به شکل ۱۴۰۵/۱۰/۰۵ وارد کنید.', 'woo-telegram-bale-publisher')];
        }
        if (!preg_match('/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/', $time, $timeMatch)) {
            return ['ok' => false, 'error' => __('ساعت واردشده معتبر نیست؛ ساعت را به شکل ۲۰:۳۰ وارد کنید.', 'woo-telegram-bale-publisher')];
        }
        $year = (int) $dateMatch[1];
        $month = (int) $dateMatch[2];
        $day = (int) $dateMatch[3];
        $hour = (int) $timeMatch[1];
        $minute = (int) $timeMatch[2];
        $second = isset($timeMatch[3]) && $timeMatch[3] !== '' ? (int) $timeMatch[3] : 0;
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return ['ok' => false, 'error' => __('ساعت واردشده معتبر نیست؛ ساعت را به شکل ۲۰:۳۰ وارد کنید.', 'woo-telegram-bale-publisher')];
        }
        if ($year > 1700) {
            if (!checkdate($month, $day, $year)) {
                return ['ok' => false, 'error' => __('تاریخ میلادی واردشده معتبر نیست.', 'woo-telegram-bale-publisher')];
            }
            $gy = $year;
            $gm = $month;
            $gd = $day;
        } else {
            if (!self::isValidJalali($year, $month, $day)) {
                return ['ok' => false, 'error' => __('تاریخ شمسی واردشده معتبر نیست؛ نمونه درست: ۱۴۰۵/۱۰/۰۵', 'woo-telegram-bale-publisher')];
            }
            [$gy, $gm, $gd] = self::jalaliToGregorian($year, $month, $day);
        }
        try {
            $local = new \DateTimeImmutable(
                sprintf('%04d-%02d-%02d %02d:%02d:%02d', $gy, $gm, $gd, $hour, $minute, $second),
                self::timezone()
            );
        } catch (\Throwable $error) {
            return ['ok' => false, 'error' => __('ساخت زمان انتخاب‌شده ناموفق بود.', 'woo-telegram-bale-publisher')];
        }
        $timestamp = $local->getTimestamp();
        return [
            'ok' => true,
            'utc' => gmdate('Y-m-d H:i:s', $timestamp),
            'timestamp' => $timestamp,
        ];
    }

    /**
     * @return array{gy:int, gm:int, gd:int, hh:int, mi:int, jy:int, jm:int, jd:int}|null
     */
    private static function formatPartsFromUtc(string $utc): ?array
    {
        $utc = trim($utc);
        if ($utc === '' || str_starts_with($utc, '0000-00-00')) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable($utc, new \DateTimeZone('UTC'));
        } catch (\Throwable $error) {
            return null;
        }
        return self::tehranParts($date);
    }

    /**
     * @return array{gy:int, gm:int, gd:int, hh:int, mi:int, jy:int, jm:int, jd:int}
     */
    private static function tehranParts(\DateTimeImmutable $date): array
    {
        $local = $date->setTimezone(self::timezone());
        $gy = (int) $local->format('Y');
        $gm = (int) $local->format('n');
        $gd = (int) $local->format('j');
        $hh = (int) $local->format('G');
        $mi = (int) $local->format('i');
        [$jy, $jm, $jd] = self::gregorianToJalali($gy, $gm, $gd);
        return [
            'gy' => $gy,
            'gm' => $gm,
            'gd' => $gd,
            'hh' => $hh,
            'mi' => $mi,
            'jy' => $jy,
            'jm' => $jm,
            'jd' => $jd,
        ];
    }

    /**
     * @param array{gy:int, gm:int, gd:int, hh:int, mi:int, jy:int, jm:int, jd:int} $parts
     */
    private static function formatParts(array $parts, string $style): string
    {
        $dateText = sprintf('%04d/%02d/%02d', $parts['jy'], $parts['jm'], $parts['jd']);
        $timeText = sprintf('%02d:%02d', $parts['hh'], $parts['mi']);
        if ($style === self::FORMAT_DATE) {
            return self::toPersianDigits($dateText);
        }
        if ($style === self::FORMAT_TIME) {
            return self::toPersianDigits($timeText);
        }
        return self::toPersianDigits($dateText . ' ' . $timeText);
    }
}
