# راهنمای آزمون و نتایج اجراشده — نسخه ۱.۴.۰

تاریخ: ۲۰۲۶-۱۲-۲۶

این سند فقط نتایجی را گزارش می‌کند که واقعاً اجرا شده‌اند. هر موردی که به دلیل نبود مقصد خصوصی تأییدشده، Worker/پراکسی واقعی یا ابزار اجرایی قابل اجرا نبود، صریحاً `BLOCKED` یا `NOT TESTED` علامت‌گذاری شده است.

## ۱) لایه‌های آزمون

| لایه | ورودی | پوشش |
|---|---|---|
| واحد (Unit) | `phpunit.xml.dist` | رمزنگاری، UTF-8، قیمت، رسانه محلی، متن/لینک‌ها، قالب‌ها، Provider و قابلیت‌ها، **تبدیل تاریخ شمسی/میلادی/تهران و ارقام فارسی (`DatesTest`)** و **قرارداد مسیرهای حمل‌ونقل مستقیم/Cloudflare Worker/پراکسی HTTP وردپرس (`TransportTest`)**. بدون وردپرس (استاب حداقلی). |
| یکپارچه (Integration) | `phpunit-integration.xml.dist` | وردپرس + ووکامرس + افزونه واقعی با `WCTBP_TESTING=true`؛ HTTP فقط با `HttpMock` (میزبان‌های `api.telegram.org`، `tapi.bale.ai` و Worker مجاز آزمایشی) شبیه‌سازی می‌شود. شامل همه آزمون‌های ۱.۳.۰ و **`V140Test` (۱۳ آزمون)** برای تاریخ‌های تهران در UI، مسیر Worker، multipart، پاک‌سازی توکن/رمز، بازگشت به مستقیم، استقلال بله، پراکسی وردپرس، زمان‌بندی‌ها، ویرایش/لغو/انتشار فوری، امنیت هندلر، صفحه زمان‌بندی و آمار مستقل پیام‌رسان‌ها. |
| وضعیت‌دار (Stateful) | `phpunit-stateful.xml.dist` | پایگاه‌داده جداگانه یک‌بارمصرف؛ DDL، ارتقای درجای شِمای نسخه ۱.۲.۰ به ۱.۳.۰ (ساخت افزایشی `wctbp_schedules`)، حفظ داده‌ها و زمان‌بندی‌ها در ارتقای تکراری، تکمیل شناسه‌های عملیات، idempotence و جداسازی حذف/نگه‌داشت داده شامل جدول/هوک زمان‌بندی. |
| مرورگر واقعی (Chromium CDP) | `tests/browser/admin-e2e.mjs` | ورود واقعی مدیر، هر ۹ صفحه پنل (شامل «زمان‌بندی انتشار»)، RTL، منوی واحد بدون زیرمنو/آیکون، بخش‌های بازشو و حفظ وضعیت در `localStorage`، کارت‌های آماری جمع‌وجور/کامل تلگرام و بله، فرم کانال تلگرام (مسیر اتصال + راهنمای Worker) و کانال بله (بدون فیلدهای مسیر تلگرام)، نبود برچسب خام UTC، تاریخ‌های شمسی/تهران، تبدیل JS تاریخ، پیش‌نمایش زنده و رد تاریخ نامعتبر زمان‌بندی، آمار و جداول، موبایل ۳۹۰×۸۴۴ برای هر صفحه کلیدی، نبود خطای کنسول/استثنا/پاسخ ۴xx-۵xx و ۲۰ اسکرین‌شات. |
| ابزارهای طراحی (فقط توسعه) | `ui-review-agent`، `design-slop`، `ui-audit-ai` | ارزیابی و اجرای خارج از بسته افزونه؛ جزئیات در بخش ۸. |

## ۲) دستورهای اجرا (از ریشه افزونه)

```bash
# واحد
php vendor/bin/phpunit --configuration phpunit.xml.dist

# یکپارچه (وردپرس + ووکامرس + پایگاه‌داده آزمون)
WCTBP_TEST_WP_CORE_DIR=/path/to/wordpress \
WCTBP_TEST_DB_NAME=wctbp_phpunit_test \
WCTBP_TEST_DB_USER=root WCTBP_TEST_DB_PASSWORD= \
WCTBP_TEST_DB_HOST=127.0.0.1:3307 \
php vendor/bin/phpunit --configuration phpunit-integration.xml.dist

# وضعیت‌دار (نام پایگاه‌داده باید test/qa/sandbox/ci داشته باشد)
WCTBP_TEST_WP_CORE_DIR=/path/to/wordpress \
WCTBP_TEST_DB_NAME=wctbp_stateful_test \
WCTBP_TEST_DB_USER=root WCTBP_TEST_DB_PASSWORD= \
WCTBP_TEST_DB_HOST=127.0.0.1:3307 \
php vendor/bin/phpunit --configuration phpunit-stateful.xml.dist

# لینت PHP/JS/PHPCS، تازگی POT و ساخت بسته
bash bin/lint.sh
php bin/build-pot.php --check
bash bin/build-plugin.sh

# مرورگر واقعی روی سایت محلی در حال اجرا
WCTBP_BASE_URL=http://127.0.0.1:8098 \
WCTBP_ADMIN_CREDENTIALS_FILE=/path/to/admin.txt \
WCTBP_SCREENSHOT_DIR=/path/to/screenshots \
WCTBP_BROWSER_REPORT=/path/to/browser-report.json \
WCTBP_SCREENSHOT_PREFIX=v140- \
node tests/browser/admin-e2e.mjs
```

## ۳) نتایج اجراشده در محیط توسعه (۲۰۲۶-۱۲-۲۶)

محیط: PHP 8.5.14، وردپرس 7.2، ووکامرس 11.3.2، MariaDB 13.1.2 (پورت 3307)، PHPUnit 10.5.67، Chromium 159.0.8154.107 (headless CDP).

| آزمون/بررسی | نتیجه | تعداد | جزئیات |
|---|---|---|---|
| واحد (`phpunit.xml.dist`) | PASS | 75 آزمون / 496 ادعا | شامل `DatesTest` (۷ آزمون)، `TransportTest` (۸ آزمون) و آزمون‌های حفظ‌شده |
| یکپارچه (`phpunit-integration.xml.dist`) | PASS | 99 آزمون / 2842 ادعا | شامل ۱۳ آزمون `V140Test` و آزمون‌های حفظ‌شده نسخه‌های قبل |
| وضعیت‌دار (`phpunit-stateful.xml.dist`) | PASS | 6 آزمون / 425 ادعا | شامل ارتقای درجای ۱.۲.۰→۱.۳.۰ و حفظ زمان‌بندی در ارتقای تکراری |
| لینت و PHPCS (`bin/lint.sh`) | PASS | ۳۳ فایل PHP + JS/MJS | `php -l`، `node --check` و PHPCS متمرکز: صفر خطا/هشدار |
| تازگی POT (`bin/build-pot.php --check`) | PASS | 1144 رشته | نسخه پروژه ۱.۴.۰ |
| ساخت قطعی بسته (`bin/build-plugin.sh`) | PASS | ۴۱ فایل اجرایی (۲۳۴۲۷۲ بایت) | ZIP و SHA-256 بازتولیدپذیر (`f8d0371edb02a82a18e0e77e486ba3d8b3cb7ec967cf3d3466c18349dce92240`)؛ بدون فایل توسعه/آزمون/مستندات |
| مرورگر واقعی (`admin-e2e.mjs`) | PASS | 165/165 بررسی | ۲۰ اسکرین‌شات؛ صفر خطای کنسول، صفر استثنای ثبت‌نشده، صفر پاسخ ۴xx/۵xx هم‌مبدأ، بدون سرریز افقی در موبایل |
| WP Plugin Check | NOT TESTED | — | در این دور اجرا نشد؛ نتیجه تاریخی ۱.۳.۰ در `docs/PRODUCTION-READINESS-AUDIT.md` ثبت شده است |
| PHPStan | NOT TESTED | — | در این محیط نصب نیست (`vendor/bin` فقط phpunit/phpcs/phpcbf/php-parse دارد) |

فایل گزارش مرورگر و اسکرین‌شات‌ها در `runtime/v140-browser/` و خارج از مخزن/بسته نگهداری می‌شوند.

### پوشش افزوده‌شده در ۱.۴.۰

* `V140Test::testJalaliTehranDatesReplaceRawUtcLabelsAcrossAdminPages` — نمایش تاریخ شمسی/تهران در همه ۹ صفحه، نبود برچسب خام `UTC`، وجود کنترل‌های «باز کردن همه»/«بستن همه»، فرمت خروجی صفحه‌های قدیمی و جدید.
* `V140Test::testTelegramWorkerRouteHandlesTestMultipartAndRedactsSecrets` — هدایت کامل `getMe`/`getChat`/`getChatMember` از طریق Worker، حفظ multipart/boundary و بایت‌های فایل در `sendPhoto`، `sslverify=true`، رمزنگاری رمز Worker در پایگاه‌داده، پاک‌سازی توکن/رمز از پاسخ خطا و خطای حمل‌ونقل.
* `V140Test::testTelegramRouteValidationSwitchToDirectAndBaleIndependence` — رد نشانی ناقص/غیر HTTPS، رمز کوتاه/خالی، حالت نامعتبر، نادیده‌گرفتن فیلدهای مسیر در بله، رد نتیجه تست قدیمی پس از تغییر مسیر، بازگشت به مستقیم و تست مستقیم، رد بازگشت برای کانال بله.
* `V140Test::testTelegramWpProxyRouteFailsHonestlyWhenWordPressProxyIsMissing` — پیام خطای صریح فارسی و صفر درخواست شبکه وقتی `WP_PROXY_HOST`/`WP_PROXY_PORT` تنظیم نشده‌اند.
* `V140Test::testScheduleCreateMultiProductMultiDestinationValidationAndUniqueIds` — ۴ زمان‌بندی از ۲ محصول × ۲ کانال (۲ تلگرام/۲ بله)، شناسه یکتای `sch_<32hex>`، زمان UTC درست، هوک زمان‌بندی‌شده، رد تکراری/گذشته/خالی/بیش از ۵۰۰/کانال غیرفعال.
* `V140Test::testScheduleRunValidatesAtSendTimeRendersFreshAndDeliversOnce` — تغییر نام/قیمت محصول پس از ثبت زمان‌بندی، اجرای تازه، ثبت در صف، تحویل یک‌باره، عدم تداخل Reconciler پیش/پس از اجرا.
* `V140Test::testScheduleRunFailsSafelyForInactiveDestinationDraftProductPausedAndAmbiguousStates` — رد امن زمان‌بندی برای کانال غیرفعال، محصول غیرمنتشرشده، وضعیت Pause و وضعیت نامشخص بدون ارسال.
* `V140Test::testScheduleAmbiguousApiOutcomeNeverRetriesAndDuplicateHooksAreSuppressed` — قفل هم‌زمان زمان‌بندی، مهار دعوت تکراری هوک، نتیجه مبهم API → `unknown` بدون ارسال مجدد در اجرای دوباره و `Queue::recover()`.
* `V140Test::testStaleRunningScheduleIsFailedWithoutAutoRetry` — بازیابی زمان‌بندی `running` قدیمی به `failed` با دلیل خوانا و بدون اجرای خودکار.
* `V140Test::testScheduleEditCancelAndPublishNowInvalidatePriorJobs` — ویرایش/لغو زمان‌بندی، لغو کار در انتظار قبلی (`schedule_updated`/`schedule_canceled`)، عدم تحویل کار لغوشده، تبدیل به انتشار فوری، رد ویرایش/اجرای فوری برای پایان‌یافته‌ها و لغو زمان‌بندی‌ها با حذف کانال.
* `V140Test::testScheduleAdminHandlerSecurityPageAndChannelRouteUi` — رد کاربر ناشناس/بدون نانس/مشترک، اجرای موفق مدیر، رندر صفحه زمان‌بندی، فرم کانال تلگرام با راهنمای Worker و عدم نمایش رمز، فرم بله بدون فیلدهای مسیر تلگرام، لغو از طریق هندلر.
* `V140Test::testScheduleAdminUpdateAndPublishNowHandlersAndInactiveConversionSafety` — هندلر ویرایش/انتشار فوری/اکشن نامعتبر و ایمنی تبدیل فوری در کانال غیرفعال.
* `V140Test::testDashboardProviderStatCardsAreCollapsibleCompactAndIsolated` — کارت‌های `<details>` جمع‌وجور/کامل، اعداد مستقل هر پیام‌رسان، تفکیک هر کانال فقط داخل کارت خودش، کنترل‌های سراسری و نبود UTC.
* `DatesTest`/`TransportTest` — تبدیل تقویم، ارقام فارسی، منطقه تهران، اعتبارسنجی، ورودی‌های فارسی/لاتین/میلادی، قالب‌بندی و مسیرهای حمل‌ونقل.
* مرورگر واقعی: ورود مدیر، ۹ صفحه، حفظ وضعیت بخش‌ها پس از reload، کارت‌های جمع‌وجور/کامل، مسیر تلگرام/راهنمای Worker، استقلال بله، صفحه و پیش‌نمایش زمان‌بندی (بدون ارسال فرم واقعی به کانال‌ها)، موبایل ۳۹۰×۸۴۴ برای داشبورد/محصولات/قالب‌ها/کانال‌ها/زمان‌بندی.

### پوشش حفظ‌شده از ۱.۰.۱ تا ۱.۳.۰ (همگی دوباره اجرا شدند)

* قراردادهای مسیر خرید واحد، لینک‌های کوتاه تلگرام/بله، فرار HTML/Markdown، آپلود multipart محلی، اعتبارسنجی MIME/حجم/ابعاد، محصولات متغیر و تنوع.
* صف پایدار: lease، بازیابی، قفل مقصد، رقابت قفل، تلاش محدود، `token_unavailable`، خطای مبهم و عدم ارسال مجدد.
* امنیت: قابلیت‌ها و نانس‌ها، escape خروجی، عدم نمایش مجدد توکن، رمزنگاری libsodium، مهاجرت فقط‌خواندنی `osh_*` و حذف داده فقط با انتخاب صریح.
* اثر انگشت نسخه ۳، ویرایش رسانه تلگرام، سیاست‌های وضعیت/موجودی، عملیات گروهی دومرحله‌ای، تغییر گروهی قالب، آمار داشبورد و فیلترهای آن، منوی واحد.
* ارتقای درجای ۱.۳.۰ → ۱.۴.۰ روی نصب «جنگل»: پیش از تغییر پشتیبان کامل در `runtime/jungle-pre-mission-20261226-v140/` گرفته شد (dump پایگاه‌داده، کپی پوشه افزونه ۱.۳.۰ و `wp-config.php` با `SHA256SUMS.txt`). پیش و پس از ارتقا: مقصدها ۲، قالب‌ها ۴، وضعیت محصولات ۱۷، کارها ۲۵، وظیفه‌ها ۰، رخدادها ۷۲ (بدون تغییر)؛ جدول `wctbp_schedules` با ۰ ردیف ساخته شد و `wctbp_db_version` از `1.2.0` به `1.3.0` رفت. هیچ پیامی ارسال/حذف یا ردیفی تغییر/حذف نشد.

## ۴) آزمون‌های واقعی تلگرام/بله/Worker/پراکسی: BLOCKED / NOT TESTED

* **ارسال واقعی Telegram/Bale و تست واقعی `getMe` با توکن‌های واقعی: BLOCKED.** مقصدهای موجود در «جنگل» عمومی هستند (`@motivateknowledge` و `@Testwoo1405`) و هیچ کانال/چت خصوصی تحت کنترل مدیر در دسترس نبود؛ هیچ پیام واقعی ارسال/ویرایش/حذف نشد و در آزمون مرورگر هم دکمه نهایی انتشار/زمان‌بندی کلیک نشد. رفتار شبکه فقط در لایه یکپارچه با `HttpMock` (شامل مسیر Worker و multipart) و در تست واحد برای قرارداد مسیرها تأیید شد.
* **Cloudflare Worker واقعی (Deploy روی حساب Cloudflare و TLS واقعی): NOT TESTED/BLOCKED.** کد Worker در بسته هست و منطق آن به‌صورت محلی با Node و `fetch` شبیه‌سازی‌شده بررسی شد (پاسخ به روش‌ها، خطای رمز/نشانی/روش و ارسال درست به `https://api.telegram.org`) اما Worker واقعی روی Cloudflare و آزمون `getMe` واقعی از طریق آن اجرا نشد.
* **پراکسی HTTP واقعی و اعتبارسنجی SSL آن: NOT TESTED/BLOCKED.** نبود پراکسی واقعی باعث شد فقط حالت خطای صریح (نبود ثابت‌ها) در آزمایش خودکار و حالت تشخیص فعال با تست جداگانه واحد تأیید شود؛ اتصال واقعی از طریق پراکسی و بررسی گواهی SSL آن آزموده نشد. `sslverify` در کد همیشه `true` است و در تست‌های مسیر Worker بررسی شد.
* **SOCKS5:** پیاده‌سازی نشده و پشتیبانی نمی‌شود؛ آزمونی ندارد.
* **PHPStan:** نصب نیست → NOT TESTED.
* **WP Plugin Check:** در این دور اجرا نشد → NOT TESTED.
* **اجرای واقعی WP-Cron fallback برای زمان‌بندی:** مسیر Action Scheduler در تست یکپارچه اجرا شد؛ مسیر جایگزین WP-Cron (همان الگوی `Queue`) در آزمون مجزا اجرا نشد، اما پاک‌سازی هوک WP-Cron در آزمون حالت‌دار Uninstall پوشش داده شد.

## ۵) ارزیابی ابزارهای طراحی (فقط توسعه، خارج از افزونه)

سه مخزن درخواستی در پوشه موقت `/data/data/com.termux/files/usr/tmp/opencode/wctbp-ui-audit-tools/` کلون شدند و هیچ‌کدام وارد مخزن/بسته/زمان اجرای افزونه نشدند:

1. **`MartinCastroAlvarez/ui-review-agent`** (Python/MIT، مبتنی بر Playwright + axe-core):
   * پوشش: پیمایش و اسکرین‌شات در موبایل/تبلت/دسکتاپ و حالت روشن/تاریک، بررسی‌های قطعی overflow/overlap/clipped-text/tap-target/کنترل‌های form/لینک‌ها/تصاویر/کنسول، axe-core WCAG 2.2 A/AA، diff بصری و گزارش HTML/JSON/JUnit.
   * اجرا: در venv موقت با `PLAYWRIGHT_NODEJS_PATH` و `UI_REVIEW_CHROMIUM_PATH` روی صفحات استاتیک گرفته‌شده از پنل واقعی (فقط `.wctbp-wrap` + `admin.css`) اجرا شد. نتایج: `dashboard-open` → ۰ خطای major و ۲ مورد minor (نبود landmarkهای پوسته وردپرس در خارج از پنل)؛ `settings` → ۰ سرریز افقی پس از اصلاح، ۲ مورد tap-target چک‌باکس ۱۸px (ناحیه کلیک‌پذیر برچسب بزرگ‌تر است)؛ `schedules-open` → ۲۵ مورد overlap که همه متعلق به فرآیند اسکرول داخلی فهرست محصولات (`overflow-y:auto`) بود (در DOM واقعی بریده شده و overlap تصویری نیست) و ۳۰ مورد tap-target چک‌باکس ۱۸px؛ `dashboard-default` → تنها گزارش‌های overlap مربوط به محتوای `<details>` بسته بود که در Chromium `checkVisibility()===false` دارند (مثبت کاذب ابزار). گزارش‌ها در `runtime/v140-ui-review/` نگهداری می‌شوند.
   * نتیجه استفاده: بهبودهای واقعی اعمال شد (رنگ/اندازه دکمه‌ها، حذف حاشیه‌های ضخیم روی کارت‌های گرد، `min-width:0` برای شبکه‌ها، `tabindex=0` پویا برای جدول‌های قابل اسکرول، اصلاح ترتیب سرتیترها). محدودیت‌های مثبت کاذب (جزئیات بسته/ظرف‌های اسکرول/پوسته وردپرس) در گزارش ثبت شد.
2. **`wpgaurav/design-slop`** (Markdown/MIT، مهارت عامل):
   * پوشش: چک‌لیست طراحی (نه ابزار اجرایی): حاشیه‌های ضخیم + گرد، card soup، سلسله‌مراتب، تایپوگرافی، رنگ/گرادیان/سایه، وضعیت‌های UX، موبایل، دسترس‌پذیری، کد.
   * اجرا: `scripts/validate.sh` با موفقیت اجرا شد؛ SKILL.md و `references/slop-patterns.md` مطالعه و روی CSS/HTML پنل اعمال شد.
   * یافته‌ها و اصلاحات: حاشیه‌های ۳/۴ پیکسلی رنگی روی کانتینرهای گرد (کارت‌ها، هشدارها، وضعیت‌ها، پیش‌نمایش، لینک‌های آماری) به `1px` با رنگ‌بندی معنادار و پس‌زمینه ملایم تبدیل شد؛ نقطه وضعیت به کارت‌ها اضافه شد؛ اندازه/رنگ یکپارچه دکمه‌ها اعمال شد؛ پنل‌ها همچنان با تفکیک روشن و بدون سایه‌های تزئینی حفظ شدند.
3. **`shahroz-a/ui-audit-ai`** (TypeScript/MIT، CLI بدون وابستگی در حالت Node):
   * پوشش: CLI/حالت Node فقط متادیتای تصویر (ابعاد/فرمت) را بررسی می‌کند؛ بررسی pixel/contrast/density در اپ مرورگر آن است.
   * اجرا: `node bin/ui-auditor.mjs audit <screenshot> --viewport <width> --format json --out ...` روی اسکرین‌شات‌های نهایی داشبورد و زمان‌بندی (دسکتاپ ۱۴۴۰ و موبایل ۳۹۰) اجرا شد: داشبورد و زمان‌بندی دسکتاپ ۱۰۰؛ موبایل ۳۹۰ هر کدام ۱ یافته `typography.pixel-density` (major) با توضیح «رزولوشن برای بازبینی تایپوگرافی پایین است» چون عرض تصویر ۳۹۰px کمتر از حد پیشنهادی ابزار است. این ابزار در حالت CLI هیچ نقص چیدمان/کنتراست واقعی را بررسی نکرد؛ خروجی‌ها در `runtime/v140-ui-audit/` است.
   * نتیجه: برای بازبینی خودکار چیدمان مفید نبود؛ فقط به‌عنوان بررسی متادیتای اسکرین‌شات اجرا شد و در بسته اضافه نشد.

## ۶) محدودیت‌های صریح

* اجرای زمان‌بندی‌ها به اجرای Cron سایت (Action Scheduler یا WP-Cron) وابسته است.
* گالری چندتصویری و SOCKS5 پشتیبانی نمی‌شوند؛ بله `editMessageMedia` ندارد.
* لینک عمومی محصول روی سایت محلی (`http://127.0.0.1:8098`) هشدار غیرعمومی می‌دهد و آزمون خارجی دامنه عمومی انجام نشد.
* آزمون بار/چندپردازشی سنگین انجام نشد؛ رقابت قفل با اتصال دوم پایگاه‌داده آزموده شد.
