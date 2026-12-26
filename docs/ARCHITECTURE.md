# معماری فنی — ووکامرس تلگرام و بله پابلیشر ۱.۴.۰

## استقلال و ساختار

افزونه کاملاً مستقل است: فضای نام `WCTBP`، پیشوند `wctbp_`، دامنه متن `woo-telegram-bale-publisher`، جدول‌ها/گزینه نسخه پایگاه‌داده مستقل (`wctbp_db_version`)، قابلیت‌های اختصاصی، گروه Action Scheduler مستقل (`wctbp`) و هوک‌های مستقل. هیچ کد، جدول، گزینه یا هوکی با افزونه‌های دیگر به اشتراک گذاشته نمی‌شود. تنها ارتباط با داده‌های قدیمی، جادوگر مهاجرت **فقط‌خواندنی** `osh_*` است.

کلاس‌ها در `includes/` قرار دارند و با اتولودر PSR-4-مانند فایل اصلی (`WCTBP\*` → `includes/class-*.php`) بارگذاری می‌شوند.

## مؤلفه‌های زمان اجرا

| کلاس | مسئولیت |
|---|---|
| `Plugin` | راه‌اندازی، ثابت‌ها، اعلام سازگاری HPOS، نام جدول‌ها، ثبت کران/هوک‌های Action Scheduler، متادیتای پیام‌رسان‌ها. |
| `Install` | فعال‌سازی، ساخت جدول‌ها با `dbDelta` (`createTables` شامل جدول جدید `wctbp_schedules`)، قالب‌ها/گزینه‌های پیش‌فرض، قابلیت‌ها، زمان‌بندی بازیابی/تطبیق/زمان‌بندی‌ها، پاک‌سازی هوک‌ها در غیرفعال‌سازی (شامل `wctbp_run_schedule`)، ارتقای محافظت‌شده (`maybeUpgrade`). `migrateData()` ستون‌های تازه، شناسه‌های عملیات قدیمی، ایندکس یکتای `operation_id`، پیش‌فرض سیاست‌ها و `product_fingerprint` را مدیریت می‌کند. |
| `Dates` | تبدیل مرکزی تاریخ شمسی/میلادی، ارقام فارسی/لاتین و منطقه زمانی `Asia/Tehran` برای نمایش و ورودی زمان‌بندی؛ ذخیره‌سازی همچنان UTC است. همتای جاوااسکریپتی آن `assets/datetime.js` (`window.WCTBPDateTime`) است. |
| `Schedules` | سرویس زمان‌بندی مستقل تلگرام/بله روی جدول `wctbp_schedules` و همان صف/Action Scheduler: `create()`، `update()`، `cancel()`، `publishNow()`، `run()` (هوک `wctbp_run_schedule`)، `syncFromJob()`، `cancelForDestination()`، `recoverStale()`، `ensureScheduled()`، `scheduleHook()`/`unscheduleHook()`. |
| `Uninstall` | سیاست حذف داده (حفظ/حذف) و حذف فقط داده‌های خود افزونه. |
| `Crypto` | رمزنگاری secretbox با `wctbp-enc:v1:`، رمزگشایی، مشتق‌سازی کلید از `AUTH_KEY`، پاک‌سازی توکن (`redact`). |
| `Str` | طول/برش UTF-8 ایمن با mbstring یا fallback ایمن. |
| `Provider` (abstract) + `Telegram_Provider` + `Bale_Provider` + `Providers` | کلاینت HTTP با فهرست میزبان مجاز، نگاشت نقطه‌پایانی، امکان‌سنجی قابلیت‌ها، اعتبارسنجی طول قابل مشاهده، `send`/`edit`/`editMedia`/`delete`/`testConnection`، طبقه‌بندی پاسخ (success/retryable/ambiguous/definitive) و `buttonText()`. `forDestination()` مسیر حمل‌ونقل مقصد را روی نمونه Provider اعمال می‌کند و `test()` مسیر را از خود مقصد می‌خواند. قابلیت `edit_media` فقط برای تلگرام اعلام می‌شود؛ بله پیش از هر فراخوانی با `edit_media_unsupported` رد می‌کند و همیشه روی API مستقیم بله می‌ماند. |
| `Message` | قالب‌بندی پیام مخصوص پیام‌رسان: لینک کوتاه قابل کلیک (HTML تلگرام / Markdown بله)، فرار کاراکترها، جایگزینی نشانی خام، متن قابل مشاهده/طول، تشخیص نشانی عمومی. |
| `Transport` | انتقال محدود `wp_remote_*` برای JSON/form و multipart صریح با اعتبارسنجی مجدد فایل، رمزگشایی پاسخ و پاک‌سازی توکن/رمز Worker. `planRequest()` مسیر هر درخواست را تعیین می‌کند: مستقیم، Cloudflare Worker شخصی مشتری (برای `api.telegram.org`؛ هدرهای `X-WCTBP-Target` و `X-WCTBP-Secret`، حفظ کامل بدنه multipart) یا `WP_HTTP_Proxy` وردپرس (`wpProxyStatus()`، `validateWorkerUrl()`، `isValidSecret()`). `sslverify` همیشه `true` است. |
| `Price` | قالب‌بندی قیمت عادی/تخفیف/واحد پول و موجودی؛ تخفیف فقط وقتی `0 < price < regular` معتبر است. |
| `Media` | تبدیل تصویر/ویدیوی محصول یا تنوع به رسانه قابل ارسال؛ اعتبارسنجی فایل محلی (JPG/PNG/WebP، MIME منطبق، ۱ بایت تا ۱۰MB، مجموع ابعاد ≤ ۱۰۰۰۰، نسبت ≤ ۲۰:۱). |
| `Templates` | اعتبارسنجی قالب، توکن‌های مجاز، پاک‌سازی، پیش‌فرض‌های سیستمی (`standard`/`sale`/`short`)، `upgradeDefaults()`، `providerSupportsButton()`، `resolveTemplate()` (قالب مؤثر)، `values()` و `renderForProduct()` با مسیر خرید واحد. |
| `Publisher` | ساخت رندر و اثر انگشت، `render()`/`fingerprint()` نسخه ۳ (شامل متن نهایی، نشانی نهایی دکمه، وضعیت دکمه، قالب مؤثر و تنظیمات مؤثر) و `productFingerprint()` نسخه ۱ برای تشخیص تغییرات جامانده محصول؛ `sync()`/`resync()`/`unpublish()`، `deliverJob()`، تصمیم ویرایش/رسانه/انتشار مجدد/نیازمند اقدام/نامشخص، محافظ غیرمنتشرشده و مدیریت `paused`/`needs_action`. |
| `Hooks` | هوک‌های چرخه حیات ووکامرس: ذخیره/به‌روزرسانی محصول و تنوع، تغییر موجودی/وضعیت، سطل زباله/حذف/بازیابی، شروع/پایان تخفیف زمان‌بندی‌شده و انتقال وضعیت والد/فرزند. |
| `Reconciler` | تطبیق دوره‌ای امن: هوک `wctbp_reconcile` و `woocommerce_scheduled_sales` (اولویت ۲۰ پس از `wc_scheduled_sales` ووکامرس)؛ قفل مشورتی `wctbp_reconcile_lock`؛ بررسی حداکثر ۲۰۰ وضعیت فعال؛ رسیدگی به غیرمنتشرشده، paused/restore، baseline و drift اثر انگشت محصول؛ هرگز `unknown`/`needs_action` را لمس نمی‌کند. |
| `Queue` | صف پایدار: `enqueue` با `operation_id` یکتا (`op_<32hex>`)، `idempotency_key` و `active_dedupe_key`، claim با lease، اجرای کار، طبقه‌بندی نتیجه، تلاش مجدد محدود با backoff، وظیفه‌های گروهی تکه‌ای (`type=bulk`)، بازیابی lease منقضی (شامل `Schedules::recoverStale()`)، `cancelPendingSync()`، رویدادها. `applyResult()` وضعیت زمان‌بندی متصل به کار را هم به‌روزرسانی می‌کند (`Schedules::syncFromJob()`). |
| `States` | دسترسی و انتقال وضعیت هر مقصد × محصول/تنوع؛ آمار `statsByDestination()` (فقط ردیف‌های هر کانال) و `statsByProvider()` (تجمیع مستقل تلگرام/بله)، `summary()`، `queryForAdmin()` (فیلترهای ادمین)، `managedPairs()`، `setPaused()` (با لغو کارهای در انتظار همگام‌سازی). |
| `Events` | لاگ فقط-افزودنی رخدادها با پاک‌سازی و مرجع‌های متنی. |
| `Destinations` | CRUD، قفل مشورتی `wctbp_dest_<id>` برای ذخیره/فعال‌سازی/حذف، وضعیت مؤثر اتصال (`connectionStatus`)، محافظ توکن غیرقابل رمزگشایی، محافظ نتیجه تست قدیمی (شامل اثر انگشت مسیر)، تنظیمات مسیر تلگرام (`routeContext()`، `routeFingerprint()`، `setRouteDirect()`)، حذف امن. |
| `Migration` | واردسازی فقط‌خواندنی، تکه‌ای و نشانگرمحور داده قدیمی `osh_*` با preflight، نگاشت شناسه‌ها و قفل مشورتی. |
| `Admin` | راه‌اندازی پنل، `guardPost` (قابلیت + نانس)، پیام‌های flash، منوی اصلی واحد بدون زیرمنو/آیکون، ناوبری داخلی (اصلی + ابزارهای پیشرفته)، نشان‌ها، برچسب‌های فارسی، `dateTimeHtml()`، کنترل‌های «باز کردن همه»/«بستن همه»، کارت‌های مستقل تلگرام/بله (جمع‌وجور/کامل) و داشبورد. |
| `Admin_Destinations` | فرم مرحله‌ای افزودن/ویرایش کانال، گزینه‌های پیشرفته (ناموجودی، سیاست رسانه، سیاست محصول غیرمنتشرشده، انتشار خودکار)، انتخاب مسیر اتصال تلگرام + راهنمای Worker + بازگشت به مستقیم، تست اتصال، حذف ایزوله. |
| `Admin_Schedules` | صفحه `wctbp-schedules`: فرم زمان‌بندی چند محصول/کانال با تاریخ شمسی تهران، فهرست آینده/اخیر، ویرایش، لغو و انتشار فوری؛ همه POSTها با قابلیت و نانس محافظت می‌شوند. |
| `Admin_Templates` | CRUD قالب، chips متغیر، پیش‌نمایش زنده AJAX، ذخیره CTA مشترک، بازنشانی پیش‌فرض‌ها با حفظ سفارشی‌ها، گردش کار تأیید به‌روزرسانی گروهی قالب (`templateImpact()`، `handleApplyTemplateUpdate`). |
| `Admin_Products` | مرکز محصولات: جست‌وجوی GET/AJAX، فیلترها، وضعیت هر کانال، انتخاب تنوع‌ها، پیش‌نمایش/حباب، شخصی‌سازی، ماتریس وضعیت، عملیات تک‌محصولی و گروهی دومرحله‌ای با خلاصه/تأیید/نتیجه. |
| `Admin_Queue` | صفحات صف و تاریخچه با برچسب‌های فارسی، اقدام‌های دستی امن (تلاش مجدد، لغو، بازیابی، تأیید نامشخص/نیازمند اقدام)، گزارش وضعیت کانال‌ها. |
| `Admin_Settings` | تنظیمات پیشرفته، سیاست Uninstall، راهنمای پشتیبان/بازگردانی، صفحه مهاجرت و عیب‌یابی. |

## طرح پایگاه‌داده (نسخه اسکیما `1.3.0`)

* `{$wpdb->prefix}wctbp_destinations` — provider، label، chat_id، credentials_enc، settings_json، is_active، auto_publish_new، verified_at، آخرین تست، created_by/at، updated_at، legacy_id. کلیدهای یکتا: `(provider, chat_id)`، `legacy_id`.
* `{$wpdb->prefix}wctbp_templates` — provider، slug، name، body، is_system، is_active، created_by/at، updated_at، legacy_id. کلیدهای یکتا: `(provider, slug)`، `legacy_id`.
* `{$wpdb->prefix}wctbp_product_state` — destination_id، product_id، variation_id، state، remote_message_id، remote_kind، remote_media_identity، last_fingerprint، last_error، last_synced_at، paused، restore_on_stock، **previous_remote_message_id**، **previous_operation_id**، **needs_action_reason**، **product_fingerprint**، created_at، updated_at، legacy_id. کلید یکتا `(destination_id, product_id, variation_id)`.
* `{$wpdb->prefix}wctbp_jobs` — destination_id، product_id، variation_id، operation، status، idempotency_key، active_dedupe_key، attempts، max_attempts، next_attempt_at، lease_owner، lease_expires_at، result_code، external_id، last_error، snapshot_json، template_id، correlation_id، **operation_id** (یکتا)، created_by/at، updated_at، legacy_id. کلیدهای یکتا: `operation_id`، `idempotency_key`، `active_dedupe_key`، `legacy_id`.
* `{$wpdb->prefix}wctbp_tasks` — type، status، payload_json، cursor، total، processed، failed، last_error، created_by/at، updated_at، legacy_id.
* `{$wpdb->prefix}wctbp_events` — destination_id، job_id، product_id، event، severity، message، context_json، created_at.
* `{$wpdb->prefix}wctbp_schedules` — schedule_key (یکتا، `sch_<32hex>`)، destination_id، provider، product_id، variation_id، template_id، run_at (UTC)، status (`scheduled`/`running`/`queued`/`success`/`failed`/`canceled`/`unknown`/`needs_review`/`skipped`)، active_key (یکتا برای جلوگیری از زمان‌بندی فعال تکراری همان محصول×کانال)، job_id، result_code، last_error، last_run_at، created_by/at، updated_at. در نسخه ۱.۴.۰ به‌صورت افزایشی ساخته می‌شود.

تنظیمات مسیر تلگرام در `settings_json` جدول `wctbp_destinations` ذخیره می‌شود: `route_mode` (`direct`/`worker`/`wp_proxy`)، `worker_url` و `worker_secret_enc` (رمزنگاری‌شده با `Crypto::encrypt()`). کانال‌های بله این فیلدها را ذخیره نمی‌کنند و همیشه `direct` هستند.

نسخه اسکیما در گزینه `wctbp_db_version` ذخیره می‌شود. `Install::maybeUpgrade()` فقط وقتی نسخه ذخیره‌شده متفاوت باشد (و هرگز نزولی) جدول‌ها/پیش‌فرض‌ها/`migrateData()`/قابلیت‌ها را اجرا می‌کند. `createTables()` ایندکس یکتای `jobs.operation_id` را نمی‌سازد؛ این ایندکس پس از backfill در `migrateData()` ساخته می‌شود تا ارتقای درجای نسخه ۱.۲.۰ (که همه ردیف‌ها `operation_id=''` دارند) با خطای تکراری `dbDelta` مواجه نشود. در نصب تازه نیز `activate()`/`maybeUpgrade()` همیشه `migrateData()` را پس از `createTables()` اجرا می‌کنند.

## اثر انگشت و تصمیم همگام‌سازی

* `Publisher::fingerprint()` (نسخه ۳) هش قطعی از همه ورودی‌های مؤثر بر خروجی است: شناسه محصول/تنوع، قالب مؤثر (`resolveTemplate`)، تنظیمات مؤثر مقصد، عنوان، توضیحات، قیمت عادی/فروش، وجود تخفیف معتبر، موجودی/وضعیت، وضعیت انتشار، تصویر اصلی، حالت رسانه، متن نهایی رندرشده، نشانی نهایی دکمه، وضعیت دکمه (`button_url`/`path`) و برچسب‌های مؤثر. نقص نسخه قبل (نبود نشانی دکمه) برطرف شده است.
* `Publisher::productFingerprint()` (نسخه ۱) فقط داده محصول (به‌جز قالب/تنظیمات) را هش می‌کند و Reconciler با آن تغییرات محصول را تشخیص می‌دهد؛ ردیف‌های نسخه ۱.۲.x که این ستون را خالی دارند یک بار baseline می‌شوند تا موج ویرایش ناخواسته ساخته نشود.
* در `sync()` (غیردستی) اگر وضعیت `paused` یا `needs_review`/`unknown`/`needs_action` باشد یا محصول غیرمنتشرشده باشد، کاری ساخته نمی‌شود. `resync()` و `sync()` محصول غیرمنتشرشده را در `Publisher::isPublishableStatus()` رد می‌کنند. تحویل کار (`deliverJob`) هم محافظ دوم غیرمنتشرشده دارد و نتیجه `skipped_non_publish` برمی‌گرداند.
* ویرایش موفق → همان پیام به‌روزرسانی می‌شود و `paused` دست‌نخورده می‌ماند. تغییر رسانه:
  * سیاست خاموش + تلگرام + همانندی نوع رسانه → `editMedia()` (`editMessageMedia` با multipart).
  * سیاست خاموش + بله/بدون پشتیبانی/تغییر نوع → پیام قبلی حفظ، `needs_action` با دلیل، رخداد و اطلاع مدیر.
  * سیاست روشن یا resync → ارسال پیام تازه و سپس حذف قدیمی. خطای حذف: `previous_remote_message_id`/`previous_operation_id` ثبت و `needs_action_reason=old_message_delete_failed` با وضعیت `published` و پیام جدید به‌عنوان پیام فعلی. نتیجه نامشخص در هر مرحله → `unknown`.
* ویرایش قطعی ناموفق (از جمله HTTP 400 تلگرام) → `needs_action` با حفظ پیام قبلی، ثبت خطا، رخداد و اطلاع مدیر؛ بدون ارسال/حذف جدید. نتیجه نامشخص → `unknown`. خطای موقت → تلاش مجدد طبق صف.
* تغییر قالب: `templateImpact()` ردیف‌های `published` را که قالب مؤثرشان همان قالب است می‌یابد، رندر و اثر انگشت را مقایسه می‌کند و با یک transient تأیید (`wctbp_template_review_<uid>`) + توکن، فقط پس از تأیید مدیر (`wctbp_apply_template_update`) کارها را می‌سازد. بیش از ۲۰ مورد به‌ازای هر کانال به وظیفه `bulk` با `operation=template_update`/`sync` تبدیل می‌شود.
* عملیات گروهی: `summarizeBulk()` + transient `wctbp_bulk_review_<uid>` (بدون ساخت کار) → صفحه تأیید → `handleBulkAction` با `wctbp_bulk_confirmed=1` و توکن → `executeBulk()` یا وظیفه `bulk` برای بیش از ۲۰ کار. نتیجه هر جفت در `wctbp_bulk_results_<uid>` ذخیره و نمایش داده می‌شود.

## هوک‌ها و زمان‌بندی

* `Hooks` روی `woocommerce_new_product`، `woocommerce_update_product`، `woocommerce_new_product_variation`، `woocommerce_update_product_variation`، `woocommerce_product_set_stock_status`، `woocommerce_variation_set_stock_status`، `woocommerce_product_set_stock`، `woocommerce_variation_set_stock`، `wp_trash_post`، `before_delete_post`، `woocommerce_trash_product`/`untrash`/بازیابی و هوک‌های وضعیت/والد ثبت می‌شود.
* تخفیف زمان‌بندی‌شده: `wc_product_start_scheduled_sale`، `wc_product_end_scheduled_sale`، `wc_before_products_starting_sales`، `wc_before_products_ending_sales`، `wc_after_products_starting_sales`، `wc_after_products_ending_sales`؛ ووکامرس خودش `woocommerce_scheduled_sales` را به `wc_scheduled_sales()` وصل می‌کند و `Reconciler` با اولویت ۲۰ پس از آن اجرا می‌شود.
* `wctbp_reconcile` (تطبیق دوره‌ای) و `wctbp_recover` (بازیابی leaseها) زمان‌بندی می‌شوند. اجرای هم‌زمان Reconciler با قفل `GET_LOCK('wctbp_reconcile_lock', 0)` و پرچم پردازش مهار می‌شود. `Reconciler` در هر پاس `wc_scheduled_sales()` را یک بار (با فیلتر `wctbp_reconciler_run_wc_scheduled_sales`) صدا می‌زند.
* `wctbp_run_schedule` (آرگومان: شناسه ردیف زمان‌بندی) با Action Scheduler در گروه `wctbp` یا در نبود آن `wp_schedule_single_event` ثبت می‌شود. اجرای هم‌زمان با قفل `wctbp_schedule_<id>` و تغییر شرطی `scheduled → running` مهار می‌شود؛ ویرایش/لغو کار در انتظار متصل را لغو می‌کند؛ اجرای زمان‌بندی از `Publisher::sync(..., 'scheduled', template_id, false)` استفاده می‌کند (اعتبارسنجی کامل محصول/کانال در زمان اجرا، رندر تازه، استفاده از dedupe صف موجود، احترام به paused/ambiguous) و نتیجه در `wctbp_schedules` و رخدادها ثبت می‌شود.
* ترتیب قفل‌ها: قفل کار → قفل کانال؛ عملیات کانال فقط قفل کانال را می‌گیرد (بدون چرخه)؛ قفل زمان‌بندی (`wctbp_schedule_<id>`) مستقل است و پیش از تماس با `Publisher::sync` گرفته می‌شود (که خودش قفل کار/کانال را در زمان ارسال می‌گیرد).

## رفتار صف (خلاصه)

* `Queue::enqueue()` کار `pending` با `operation_id` یکتا، `idempotency_key` و `active_dedupe_key` می‌سازد؛ درخواست هم‌زمان برای همان خانه فعال ادغام می‌شود مگر با `force`.
* زمان‌بندی: Action Scheduler در گروه `wctbp` یا در نبود آن `wp_schedule_single_event` (`wctbp_process_job`، `wctbp_process_task`، `wctbp_recover`، `wctbp_reconcile`، `wctbp_run_schedule`).
* نتیجه‌ها: موفق → `success`؛ موقت (۴۲۹/خطای موقت) → `pending` با backoff و سقف تلاش؛ مبهم (timeout/5xx/پاسخ ناخوانا) → `unknown` بدون تلاش مجدد؛ قطعی → `failed` یا برای ویرایش `needs_action`؛ `needs_action` هرگز خودکار تکرار نمی‌شود تا مدیر «تلاش مجدد امن» را با تأیید اجرا کند.
* جابجایی‌های دستی صف: `failed` → تلاش مجدد؛ `unknown` (فقط انتشار/ویرایش، نه حذف/توقف) با `confirm_unknown` → `Publisher::resync()`؛ `needs_action` با `confirm_manual_retry` → `Publisher::sync(..., 'manual_review_retry', template_id, true)` که پیام قبلی را حفظ می‌کند (`job_manual_retry`). لغو فقط `pending`.
* حذف کانال فقط کارهای `pending` را لغو می‌کند؛ کارهای `running` به `unknown` (`destination_deleted_ambiguous`) تبدیل می‌شوند.

## پنل مدیریت

* یک منوی اصلی `add_menu_page` با عنوان «تلگرام و بله» و آیکون `'none'` در جایگاه ۵۶. صفحات داخلی با `add_submenu_page` ثبت می‌شوند تا دسترسی مستقیم با `admin.php?page=...` و بررسی قابلیت وردپرس کار کند، سپس همه با `remove_submenu_page` از فهرست زیرمنو حذف می‌شوند. ناوبری داخل صفحات با `Admin::renderNav()` (چهار لینک اصلی + `<details>` ابزارهای پیشرفته) انجام می‌شود.
* JS (`assets/datetime.js` + `assets/admin.js`) فقط بهبود تدریجی است: تبدیل و نمایش تاریخ شمسی/تهران و بازنویسی عناصر `[data-wctbp-utc]`، جست‌وجوی AJAX با تأخیر/لغو/ناوبری کیبورد، شمارش زنده عملیات گروهی و هشدارهای سقف/تأیید، درج chip متغیر در محل نشانگر، پیش‌نمایش زنده با debounce، حفظ وضعیت بخش‌های بازشو (`localStorage` کلید `wctbp_sections_v1`)، نمایش/پنهان‌سازی فیلدهای مسیر تلگرام، فیلتر و پیش‌نمایش زنده تاریخ زمان‌بندی، و یکپارچه‌سازی دیالوگ تأیید. همه فرم‌ها بدون JS هم کار می‌کنند و محدودیت‌ها/تأییدها سمت سرور اعمال می‌شوند.
* CSS (`assets/admin.css`) کاملاً RTL، واکنش‌گرا (زیر ۷۸۲px جدول‌ها به کارت تبدیل می‌شوند)، با فوکوس قابل مشاهده، پشتیبانی reduced-motion، حالت‌های طراحی‌شده خالی/بارگذاری/خطا/موفقیت، سبک بخش‌های بازشو، کارت‌های آماری جمع‌وجور/کامل، فیلدهای مسیر تلگرام، صفحه زمان‌بندی و حباب‌های رنگی تلگرام/بله.

## HPOS و سازگاری

`Plugin::declareHposCompatibility()` سازگاری `custom_order_tables` را با `FeaturesUtil::declare_compatibility` روی `before_woocommerce_init` اعلام می‌کند. افزونه داده سفارش ذخیره نمی‌کند و برای دسترسی به محصول از APIهای رسمی ووکامرس (`wc_get_product` و CRUD) استفاده می‌کند؛ بدون دسترسی مستقیم به جدول‌های ووکامرس. امنیت، مهاجرت و سیاست Uninstall در `docs/SECURITY.md` و `docs/MIGRATION.md` آمده است.
