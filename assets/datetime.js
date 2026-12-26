/**
 * Central Persian/Jalali date-time helper (Asia/Tehran).
 *
 * Mirrors includes/class-dates.php (WCTBP\Dates) so every admin page renders
 * the exact same Jalali date, Persian digits and Tehran time. Stored values
 * stay UTC; only presentation/input conversion happens here.
 */
(function (global) {
    'use strict';

    var PERSIAN_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
    var ARABIC_DIGITS = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];
    var LATIN_DIGITS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];
    var TEHRAN_OFFSET_MINUTES = 210;

    var DEFAULT_ERRORS = {
        empty: 'تاریخ و ساعت را وارد کنید.',
        invalid_date: 'تاریخ شمسی واردشده معتبر نیست؛ نمونه درست: ۱۴۰۵/۱۰/۰۵',
        invalid_time: 'ساعت واردشده معتبر نیست؛ ساعت را به شکل ۲۰:۳۰ وارد کنید.'
    };

    function toPersianDigits(value) {
        return String(value == null ? '' : value).replace(/[0-9]/g, function (digit) {
            return PERSIAN_DIGITS[digit.charCodeAt(0) - 48];
        });
    }

    function toLatinDigits(value) {
        var text = String(value == null ? '' : value);
        for (var i = 0; i < 10; i++) {
            text = text.split(PERSIAN_DIGITS[i]).join(LATIN_DIGITS[i]);
            text = text.split(ARABIC_DIGITS[i]).join(LATIN_DIGITS[i]);
        }
        return text;
    }

    function pad2(number) {
        return (number < 10 ? '0' : '') + number;
    }

    function pad4(number) {
        var text = String(number);
        while (text.length < 4) {
            text = '0' + text;
        }
        return text;
    }

    function gregorianToJalali(gy, gm, gd) {
        var gDaysInMonth = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        var gy2 = gm > 2 ? gy + 1 : gy;
        var days = 355666
            + (365 * gy)
            + Math.floor((gy2 + 3) / 4)
            - Math.floor((gy2 + 99) / 100)
            + Math.floor((gy2 + 399) / 400)
            + gd
            + (gDaysInMonth[Math.max(0, Math.min(12, gm - 1))] || 0);
        var jy = -1595 + (33 * Math.floor(days / 12053));
        days %= 12053;
        jy += 4 * Math.floor(days / 1461);
        days %= 1461;
        if (days > 365) {
            jy += Math.floor((days - 1) / 365);
            days = (days - 1) % 365;
        }
        var jm;
        var jd;
        if (days < 186) {
            jm = 1 + Math.floor(days / 31);
            jd = 1 + (days % 31);
        } else {
            jm = 7 + Math.floor((days - 186) / 30);
            jd = 1 + ((days - 186) % 30);
        }
        return [jy, jm, jd];
    }

    function jalaliToGregorian(jy, jm, jd) {
        jy += 1595;
        var days = -355668
            + (365 * jy)
            + (Math.floor(jy / 33) * 8)
            + Math.floor(((jy % 33) + 3) / 4)
            + jd
            + (jm < 7 ? (jm - 1) * 31 : ((jm - 7) * 30) + 186);
        var gy = 400 * Math.floor(days / 146097);
        days %= 146097;
        if (days > 36524) {
            days--;
            gy += 100 * Math.floor(days / 36524);
            days %= 36524;
            if (days >= 365) {
                days++;
            }
        }
        gy += 4 * Math.floor(days / 1461);
        days %= 1461;
        if (days > 365) {
            gy += Math.floor((days - 1) / 365);
            days = (days - 1) % 365;
        }
        var gd = days + 1;
        var leap = (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0;
        var gDaysInMonth = [0, 31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        var gm = 1;
        while (gm <= 12 && gd > gDaysInMonth[gm]) {
            gd -= gDaysInMonth[gm];
            gm++;
        }
        return [gy, gm, gd];
    }

    function isValidGregorian(gy, gm, gd) {
        if (gm < 1 || gm > 12 || gd < 1 || gy < 1) {
            return false;
        }
        var leap = (gy % 4 === 0 && gy % 100 !== 0) || gy % 400 === 0;
        var lengths = [31, leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        return gd <= lengths[gm - 1];
    }

    function isValidJalali(jy, jm, jd) {
        if (jy < 1 || jy > 3177 || jm < 1 || jm > 12 || jd < 1 || jd > 31) {
            return false;
        }
        var g = jalaliToGregorian(jy, jm, jd);
        if (!isValidGregorian(g[0], g[1], g[2])) {
            return false;
        }
        var back = gregorianToJalali(g[0], g[1], g[2]);
        return back[0] === jy && back[1] === jm && back[2] === jd;
    }

    function tehranParts(date) {
        try {
            if (typeof Intl !== 'undefined' && Intl.DateTimeFormat) {
                var parts = new Intl.DateTimeFormat('en-US', {
                    timeZone: 'Asia/Tehran',
                    year: 'numeric',
                    month: '2-digit',
                    day: '2-digit',
                    hour: '2-digit',
                    minute: '2-digit',
                    hourCycle: 'h23'
                }).formatToParts(date);
                var map = {};
                parts.forEach(function (part) {
                    map[part.type] = part.value;
                });
                var gy = parseInt(map.year, 10);
                var gm = parseInt(map.month, 10);
                var gd = parseInt(map.day, 10);
                var hh = parseInt(map.hour, 10);
                var mm = parseInt(map.minute, 10);
                if (isFinite(gy) && isFinite(gm) && isFinite(gd) && isFinite(hh) && isFinite(mm)) {
                    return {gy: gy, gm: gm, gd: gd, hh: hh % 24, mi: mm};
                }
            }
        } catch (error) {
            // Fall through to the fixed Asia/Tehran offset fallback.
        }
        var shifted = new Date(date.getTime() + TEHRAN_OFFSET_MINUTES * 60000);
        return {
            gy: shifted.getUTCFullYear(),
            gm: shifted.getUTCMonth() + 1,
            gd: shifted.getUTCDate(),
            hh: shifted.getUTCHours(),
            mi: shifted.getUTCMinutes()
        };
    }

    function parseUtcString(utc) {
        if (typeof utc !== 'string') {
            return null;
        }
        var match = utc.trim().match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})(?::(\d{2}))?/);
        if (!match) {
            return null;
        }
        var ms = Date.UTC(
            parseInt(match[1], 10),
            parseInt(match[2], 10) - 1,
            parseInt(match[3], 10),
            parseInt(match[4], 10),
            parseInt(match[5], 10),
            parseInt(match[6] || '0', 10)
        );
        if (!isFinite(ms)) {
            return null;
        }
        return new Date(ms);
    }

    function formatFromDate(date, style) {
        if (!(date instanceof Date) || isNaN(date.getTime())) {
            return '—';
        }
        var p = tehranParts(date);
        var j = gregorianToJalali(p.gy, p.gm, p.gd);
        var dateText = pad4(j[0]) + '/' + pad2(j[1]) + '/' + pad2(j[2]);
        var timeText = pad2(p.hh) + ':' + pad2(p.mi);
        if (style === 'date') {
            return toPersianDigits(dateText);
        }
        if (style === 'time') {
            return toPersianDigits(timeText);
        }
        return toPersianDigits(dateText + ' ' + timeText);
    }

    function formatUtc(utc, style) {
        if (utc == null || String(utc).trim() === '' || String(utc).indexOf('0000-00-00') === 0) {
            return '—';
        }
        var date = parseUtcString(String(utc));
        if (!date) {
            return '—';
        }
        return formatFromDate(date, style || 'datetime');
    }

    function formatTimestamp(timestamp, style) {
        var number = Number(timestamp);
        if (!isFinite(number) || number < 1) {
            return '—';
        }
        return formatFromDate(new Date(number * 1000), style || 'datetime');
    }

    function parseLocal(dateInput, timeInput) {
        var errors = (global.WCTBP_ADMIN && global.WCTBP_ADMIN.dateErrors) || DEFAULT_ERRORS;
        var date = toLatinDigits(dateInput == null ? '' : dateInput).trim();
        var time = toLatinDigits(timeInput == null ? '' : timeInput).trim();
        if (date === '' || time === '') {
            return {ok: false, code: 'empty', error: errors.empty || DEFAULT_ERRORS.empty};
        }
        date = date.replace(/[-／]/g, '/');
        time = time.replace(/[：]/g, ':');
        var dateMatch = date.match(/^(\d{3,4})\/(\d{1,2})\/(\d{1,2})$/);
        var timeMatch = time.match(/^(\d{1,2}):(\d{1,2})(?::(\d{1,2}))?$/);
        if (!dateMatch) {
            return {ok: false, code: 'invalid_date', error: errors.invalid_date || DEFAULT_ERRORS.invalid_date};
        }
        if (!timeMatch) {
            return {ok: false, code: 'invalid_time', error: errors.invalid_time || DEFAULT_ERRORS.invalid_time};
        }
        var year = parseInt(dateMatch[1], 10);
        var month = parseInt(dateMatch[2], 10);
        var day = parseInt(dateMatch[3], 10);
        var hour = parseInt(timeMatch[1], 10);
        var minute = parseInt(timeMatch[2], 10);
        var second = timeMatch[3] ? parseInt(timeMatch[3], 10) : 0;
        if (hour > 23 || minute > 59 || second > 59) {
            return {ok: false, code: 'invalid_time', error: errors.invalid_time || DEFAULT_ERRORS.invalid_time};
        }
        var gy;
        var gm;
        var gd;
        if (year > 1700) {
            gy = year;
            gm = month;
            gd = day;
            if (!isValidGregorian(gy, gm, gd)) {
                return {ok: false, code: 'invalid_date', error: errors.invalid_date || DEFAULT_ERRORS.invalid_date};
            }
        } else {
            if (!isValidJalali(year, month, day)) {
                return {ok: false, code: 'invalid_date', error: errors.invalid_date || DEFAULT_ERRORS.invalid_date};
            }
            var g = jalaliToGregorian(year, month, day);
            gy = g[0];
            gm = g[1];
            gd = g[2];
        }
        // Tehran is UTC+03:30; use Intl offset when available to compute exact UTC.
        var guess = new Date(Date.UTC(gy, gm - 1, gd, hour, minute, second));
        var offsetMinutes = TEHRAN_OFFSET_MINUTES;
        try {
            if (typeof Intl !== 'undefined' && Intl.DateTimeFormat) {
                var parts = new Intl.DateTimeFormat('en-US', {
                    timeZone: 'Asia/Tehran',
                    year: 'numeric',
                    month: '2-digit',
                    day: '2-digit',
                    hour: '2-digit',
                    minute: '2-digit',
                    second: '2-digit',
                    hourCycle: 'h23'
                }).formatToParts(guess);
                var map = {};
                parts.forEach(function (part) {
                    map[part.type] = part.value;
                });
                var asUtc = Date.UTC(
                    parseInt(map.year, 10),
                    parseInt(map.month, 10) - 1,
                    parseInt(map.day, 10),
                    parseInt(map.hour, 10),
                    parseInt(map.minute, 10),
                    parseInt(map.second, 10)
                );
                offsetMinutes = Math.round((asUtc - guess.getTime()) / 60000);
            }
        } catch (error) {
            offsetMinutes = TEHRAN_OFFSET_MINUTES;
        }
        var timestampMs = Date.UTC(gy, gm - 1, gd, hour, minute, second) - offsetMinutes * 60000;
        var utcDate = new Date(timestampMs);
        var utc = utcDate.getUTCFullYear()
            + '-' + pad2(utcDate.getUTCMonth() + 1)
            + '-' + pad2(utcDate.getUTCDate())
            + ' ' + pad2(utcDate.getUTCHours())
            + ':' + pad2(utcDate.getUTCMinutes())
            + ':' + pad2(utcDate.getUTCSeconds());
        return {ok: true, utc: utc, timestamp: Math.floor(timestampMs / 1000)};
    }

    /**
     * Rewrites every [data-wctbp-utc] element on the page using the data
     * attribute (raw stored UTC) so tables always show Persian/Tehran time.
     */
    function enhance(root) {
        var scope = root && root.querySelectorAll ? root : document;
        scope.querySelectorAll('[data-wctbp-utc]').forEach(function (element) {
            var raw = element.getAttribute('data-wctbp-utc') || '';
            var style = element.getAttribute('data-wctbp-utc-style') || 'datetime';
            element.textContent = formatUtc(raw, style);
        });
    }

    global.WCTBPDateTime = {
        TIMEZONE: 'Asia/Tehran',
        toPersianDigits: toPersianDigits,
        toLatinDigits: toLatinDigits,
        gregorianToJalali: gregorianToJalali,
        jalaliToGregorian: jalaliToGregorian,
        isValidJalali: isValidJalali,
        formatUtc: formatUtc,
        formatTimestamp: formatTimestamp,
        parseLocal: parseLocal,
        enhance: enhance
    };
})(window);
