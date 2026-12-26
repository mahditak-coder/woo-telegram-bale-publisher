<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Admin;
use WCTBP\Admin_Destinations;
use WCTBP\Admin_Products;
use WCTBP\Admin_Queue;
use WCTBP\Admin_Schedules;
use WCTBP\Admin_Settings;
use WCTBP\Admin_Templates;
use WCTBP\Dates;
use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Migration;
use WCTBP\Plugin;
use WCTBP\Providers;
use WCTBP\Publisher;
use WCTBP\Queue;
use WCTBP\Reconciler;
use WCTBP\Schedules;
use WCTBP\States;
use WCTBP\Transport;

final class V140Test extends IntegrationTestCase
{
    /** @var array<int, string> */
    private array $tempFiles = [];

    private const WORKER_SECRET = 'worker-secret-0123456789abcdef';

    public function tear_down(): void
    {
        foreach ($this->tempFiles as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        $this->tempFiles = [];
        parent::tear_down();
    }

    private function onePixelPng(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    }

    /** @return array{date:string, time:string, utc:string, timestamp:int} */
    private function futureInput(int $offsetSeconds = 7200): array
    {
        $ts = time() + $offsetSeconds;
        $local = Dates::localInputFromTimestamp($ts);
        $parsed = Dates::parseLocalToUtc($local['date'], $local['time']);
        return [
            'date' => $local['date'],
            'time' => $local['time'],
            'utc' => (string) $parsed['utc'],
            'timestamp' => (int) $parsed['timestamp'],
        ];
    }

    private function capture(callable $callback): string
    {
        ob_start();
        try {
            $callback();
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }

    private function header(array $request, string $name): string
    {
        $headers = $request['args']['headers'] ?? [];
        if (!is_array($headers)) {
            return '';
        }
        foreach ($headers as $key => $value) {
            if (strtolower((string) $key) === strtolower($name) && is_scalar($value)) {
                return (string) $value;
            }
        }
        return '';
    }

    private function scheduleHookExists(int $id): bool
    {
        if (function_exists('as_has_scheduled_action')) {
            return (bool) as_has_scheduled_action(Schedules::HOOK, [$id], WCTBP_AS_GROUP);
        }
        return (bool) wp_next_scheduled(Schedules::HOOK, [$id]);
    }

    private function makeScheduleDue(int $id): void
    {
        global $wpdb;
        $wpdb->update(
            Plugin::table('schedules'),
            ['run_at' => gmdate('Y-m-d H:i:s', time() - 60)],
            ['id' => $id],
            ['%s'],
            ['%d']
        );
    }

    private function jobCount(?int $destinationId = null, ?int $productId = null): int
    {
        global $wpdb;
        $table = Plugin::table('jobs');
        if ($destinationId !== null && $productId !== null) {
            return (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE destination_id = %d AND product_id = %d",
                $destinationId,
                $productId
            ));
        }
        return (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}");
    }

    public function testJalaliTehranDatesReplaceRawUtcLabelsAcrossAdminPages(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای تاریخ تهران', 'price' => '88000']);
        $fixedUtc = '2026-12-26 16:34:00';
        $fixedTehran = '۱۴۰۵/۱۰/۰۵ ۲۰:۰۴';

        States::upsert($dest['id'], $productId, 0, [
            'state' => 'published',
            'remote_message_id' => '1234',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
            'last_synced_at' => $fixedUtc,
        ]);
        $wpdb->update(
            Plugin::table('product_state'),
            ['last_synced_at' => $fixedUtc, 'updated_at' => $fixedUtc],
            ['destination_id' => $dest['id'], 'product_id' => $productId, 'variation_id' => 0],
            ['%s', '%s'],
            ['%d', '%d', '%d']
        );
        $wpdb->update(Plugin::table('destinations'), ['last_tested_at' => $fixedUtc, 'verified_at' => $fixedUtc], ['id' => $dest['id']], ['%s', '%s'], ['%d']);
        Events::log('job_success', 'info', 'پیام زمان‌دار', ['destination_id' => $dest['id'], 'product_id' => $productId]);
        $wpdb->query($wpdb->prepare('UPDATE ' . Plugin::table('events') . ' SET created_at = %s', $fixedUtc));
        $jobId = Queue::enqueue($dest['id'], $productId, 0, 'publish', []);
        $this->assertGreaterThan(0, $jobId);
        $wpdb->update(
            Plugin::table('jobs'),
            ['next_attempt_at' => $fixedUtc, 'updated_at' => $fixedUtc, 'created_at' => $fixedUtc],
            ['id' => $jobId],
            ['%s', '%s', '%s'],
            ['%d']
        );
        $task = Queue::createTask('bulk', [
            'pairs' => [['product_id' => $productId, 'variation_id' => 0]],
            'destination_ids' => [$dest['id']],
            'operation' => 'sync',
        ]);
        $this->assertTrue($task['ok'] ?? false);
        $wpdb->update(
            Plugin::table('tasks'),
            ['created_at' => $fixedUtc, 'updated_at' => $fixedUtc],
            ['id' => (int) $task['id']],
            ['%s', '%s'],
            ['%d']
        );

        $pages = [
            'dashboard' => [Admin::class, 'renderDashboard'],
            'channels' => [Admin_Destinations::class, 'render'],
            'products' => [Admin_Products::class, 'render'],
            'templates' => [Admin_Templates::class, 'render'],
            'queue' => [Admin_Queue::class, 'renderQueue'],
            'history' => [Admin_Queue::class, 'renderHistory'],
            'settings' => [Admin_Settings::class, 'render'],
            'migration' => [Admin_Settings::class, 'renderMigration'],
            'schedules' => [Admin_Schedules::class, 'render'],
        ];
        $_GET = [];
        foreach ($pages as $name => [$class, $method]) {
            $html = $this->capture(static function () use ($class, $method): void {
                call_user_func([$class, $method]);
            });
            $this->assertStringNotContainsString('UTC', $html, 'raw UTC label found on ' . $name);
            $this->assertStringContainsString('data-wctbp-open-all', $html, 'open-all control missing on ' . $name);
            $this->assertStringContainsString('data-wctbp-close-all', $html, 'close-all control missing on ' . $name);
            $this->assertStringContainsString('باز کردن همه', $html, 'open-all label missing on ' . $name);
            $this->assertStringContainsString('بستن همه', $html, 'close-all label missing on ' . $name);
        }

        $_GET = [];
        $dashboard = $this->capture(static function (): void {
            Admin::renderDashboard();
        });
        $this->assertStringContainsString($fixedTehran, $dashboard);
        $this->assertStringContainsString('زمان (تهران)', $dashboard);

        $history = $this->capture(static function (): void {
            Admin_Queue::renderHistory();
        });
        $this->assertStringContainsString($fixedTehran, $history);
        $this->assertStringContainsString('زمان (تهران)', $history);

        $queue = $this->capture(static function (): void {
            Admin_Queue::renderQueue();
        });
        $this->assertStringContainsString($fixedTehran, $queue);
        $this->assertStringContainsString('زمان بعدی / به‌روزرسانی (تهران)', $queue);
        $this->assertStringContainsString('ایجاد (تهران)', $queue);

        $_GET = ['page' => 'wctbp-channels', 'edit' => (string) $dest['id']];
        $channels = $this->capture(static function (): void {
            Admin_Destinations::render();
        });
        $this->assertStringContainsString($fixedTehran, $channels);
        $this->assertStringContainsString('آخرین تست (به وقت تهران)', $channels);
        $_GET = [];

        $_GET = ['page' => 'wctbp-products', 'provider' => 'telegram', 'state' => 'published'];
        $products = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString($fixedTehran, $products);
        $this->assertStringContainsString('به‌روزرسانی (تهران)', $products);
        $_GET = [];

        update_option(Migration::OPTION, (string) wp_json_encode([
            'status' => 'running',
            'steps' => [],
            'started_at' => $fixedUtc,
            'updated_at' => $fixedUtc,
            'finished_at' => '2026-12-26 16:35:00',
        ]), false);
        $migration = $this->capture(static function (): void {
            Admin_Settings::renderMigration();
        });
        $this->assertStringContainsString($fixedTehran, $migration);
        $this->assertStringContainsString('۱۴۰۵/۱۰/۰۵ ۲۰:۰۵', $migration);
        $this->assertStringContainsString('در حال اجرا', $migration);
        delete_option(Migration::OPTION);

        $settings = $this->capture(static function (): void {
            Admin_Settings::render();
        });
        $this->assertStringContainsString('۱.۴.۰', $settings);
        $this->assertStringContainsString('پشتیبان‌گیری و بازگردانی', $settings);
        $this->assertStringContainsString('حذف داده هنگام حذف افزونه', $settings);
        $this->assertStringContainsString('راهنمای کوتاه Cutover', $settings);
    }

    public function testTelegramWorkerRouteHandlesTestMultipartAndRedactsSecrets(): void
    {
        $workerUrl = 'https://wctbp-relay.example.test/relay';
        $dest = $this->makeDestination('telegram', [
            'route_mode' => 'worker',
            'worker_url' => $workerUrl . '/',
            'worker_secret' => self::WORKER_SECRET,
        ]);
        $row = Destinations::get($dest['id']);
        $this->assertNotNull($row);
        $settings = Destinations::settings($row);
        $this->assertSame('worker', $settings['route_mode']);
        $this->assertSame($workerUrl, $settings['worker_url']);
        $this->assertTrue($settings['worker_secret_configured']);
        $this->assertStringNotContainsString(self::WORKER_SECRET, (string) $row->settings_json);
        $this->assertStringNotContainsString(self::WORKER_SECRET, (string) $row->credentials_enc);
        $this->assertStringContainsString('wctbp-enc:v1:', (string) $row->settings_json);
        $context = Destinations::routeContext($row);
        $this->assertSame(self::WORKER_SECRET, $context['secret']);
        $this->assertSame($workerUrl, $context['worker_url']);

        $this->http->allowUrl($workerUrl);
        $this->telegramBasics();
        $provider = Providers::get('telegram');
        $this->assertNotNull($provider);
        $result = $provider->test($row, $dest['token']);
        $this->assertTrue($result['ok'] ?? false, (string) ($result['message'] ?? ''));
        $this->assertSame('verified', $result['status'] ?? '');
        $this->assertStringContainsString('Cloudflare Worker', (string) $result['message']);
        $this->assertCount(3, $this->http->requests);
        $expectedMethods = ['getMe', 'getChat', 'getChatMember'];
        foreach ($this->http->requests as $index => $request) {
            $this->assertSame($workerUrl, $request['url']);
            $this->assertTrue($request['args']['sslverify'] ?? false, 'sslverify must stay enabled on Worker route');
            $this->assertSame(self::WORKER_SECRET, $this->header($request, 'X-WCTBP-Secret'));
            $this->assertStringStartsWith('/bot' . $dest['token'] . '/' . $expectedMethods[$index], $this->header($request, 'X-WCTBP-Target'));
        }
        $this->assertStringContainsString('chat_id=', $this->header($this->http->requests[1], 'X-WCTBP-Target'));

        // Multipart photo upload through the Worker keeps body/boundary bytes intact.
        $png = $this->onePixelPng();
        $tmp = wp_tempnam('wctbp-worker-photo.png');
        $this->assertIsString($tmp);
        file_put_contents($tmp, $png);
        $this->tempFiles[] = $tmp;
        $this->http->reset();
        $this->http->allowUrl($workerUrl);
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 777]));
        $routed = $provider->forDestination($row);
        $send = $routed->send($dest['token'], $dest['chat_id'], 'photo', [
            'text' => 'کپشن تست Worker',
            'button_url' => 'https://shop.example.test/p/1',
            'photo_file' => ['path' => $tmp, 'filename' => 'photo.png', 'mime' => 'image/png'],
        ]);
        $this->assertTrue($send['ok'] ?? false, (string) ($send['error'] ?? ''));
        $this->assertSame('777', $send['external_id'] ?? '');
        $photoCall = $this->http->calls('sendPhoto')[0] ?? null;
        $this->assertNotNull($photoCall);
        $this->assertSame($workerUrl, $photoCall['url']);
        $this->assertTrue($photoCall['multipart']);
        $this->assertTrue($photoCall['args']['sslverify'] ?? false, 'sslverify must stay enabled on Worker route');
        $this->assertStringContainsString('multipart/form-data; boundary=', (string) ($photoCall['args']['headers']['Content-Type'] ?? ''));
        $this->assertSame('/bot' . $dest['token'] . '/sendPhoto', $this->header($photoCall, 'X-WCTBP-Target'));
        $this->assertSame(self::WORKER_SECRET, $this->header($photoCall, 'X-WCTBP-Secret'));
        $this->assertSame($png, $photoCall['files']['photo']['content']);
        $this->assertSame('image/png', $photoCall['files']['photo']['mime']);
        $this->assertSame('کپشن تست Worker', $photoCall['body']['caption']);

        // Error descriptions returned through the Worker redact token and secret.
        $this->http->reset();
        $this->http->allowUrl($workerUrl);
        $this->http->when('getMe', HttpMock::apiError(401, 'Unauthorized token ' . $dest['token'] . ' secret ' . self::WORKER_SECRET, 403));
        $failed = $provider->test($row, $dest['token']);
        $this->assertFalse($failed['ok'] ?? true);
        $message = (string) ($failed['message'] ?? '');
        $this->assertStringNotContainsString($dest['token'], $message);
        $this->assertStringNotContainsString(self::WORKER_SECRET, $message);
        $this->assertStringContainsString('[REDACTED]', $message);

        // Transport errors never leak the Worker secret either.
        $this->http->reset();
        $this->http->allowUrl($workerUrl);
        add_filter('pre_http_request', static function ($preempt, $args, $url) {
            if (str_starts_with($url, 'https://wctbp-relay.example.test/')) {
                return new \WP_Error('http_request_failed', 'cURL error 28 with ' . self::WORKER_SECRET . ' and ' . $args['headers']['X-WCTBP-Target']);
            }
            return $preempt;
        }, 1, 3);
        try {
            $transport = Transport::request('GET', 'https://api.telegram.org/bot' . $dest['token'] . '/getMe', [], 10, $dest['token'], $context);
            $this->assertStringNotContainsString(self::WORKER_SECRET, (string) $transport['transport_error']);
            $this->assertStringContainsString('[REDACTED]', (string) $transport['transport_error']);
            $this->assertStringNotContainsString($dest['token'], (string) $transport['transport_error']);
        } finally {
            remove_all_filters('pre_http_request');
            $this->http->install();
        }
    }

    public function testTelegramRouteValidationSwitchToDirectAndBaleIndependence(): void
    {
        $workerUrl = 'https://wctbp-relay.example.test/relay';
        $base = [
            'provider' => 'telegram',
            'label' => 'کانال تلگرام مسیر',
            'chat_id' => '@route_validation_' . substr(md5(uniqid('', true)), 0, 6),
            'token' => '123456789:AA_route_validation_token_12345',
            'is_active' => true,
        ];

        $badUrl = Destinations::save($base + ['route_mode' => 'worker', 'worker_url' => 'http://insecure.example.test', 'worker_secret' => self::WORKER_SECRET]);
        $this->assertFalse($badUrl['ok'] ?? true);
        $this->assertStringContainsString('Worker', (string) ($badUrl['error'] ?? ''));

        $badSecret = Destinations::save($base + ['route_mode' => 'worker', 'worker_url' => $workerUrl, 'worker_secret' => 'short']);
        $this->assertFalse($badSecret['ok'] ?? true);
        $this->assertStringContainsString('رمز', (string) ($badSecret['error'] ?? ''));

        $missingSecret = Destinations::save($base + ['route_mode' => 'worker', 'worker_url' => $workerUrl, 'worker_secret' => '']);
        $this->assertFalse($missingSecret['ok'] ?? true);
        $this->assertStringContainsString('رمز', (string) ($missingSecret['error'] ?? ''));

        $badMode = Destinations::save($base + ['route_mode' => 'socks5']);
        $this->assertFalse($badMode['ok'] ?? true);
        $this->assertStringContainsString('مسیر', (string) ($badMode['error'] ?? ''));

        // Bale ignores Telegram route fields entirely.
        $bale = $this->makeDestination('bale', [
            'route_mode' => 'worker',
            'worker_url' => $workerUrl,
            'worker_secret' => self::WORKER_SECRET,
        ]);
        $baleRow = Destinations::get($bale['id']);
        $this->assertNotNull($baleRow);
        $this->assertSame('direct', Destinations::settings($baleRow)['route_mode']);
        $this->assertSame('', Destinations::settings($baleRow)['worker_url']);
        $this->assertFalse(Destinations::settings($baleRow)['worker_secret_configured']);
        $this->assertStringNotContainsString('worker_url', (string) $baleRow->settings_json);
        $this->assertStringNotContainsString('worker_secret_enc', (string) $baleRow->settings_json);
        $this->assertSame('direct', Destinations::routeContext($baleRow)['mode']);

        $this->baleBasics();
        $baleResult = Providers::get('bale')->test($baleRow, $bale['token']);
        $this->assertTrue($baleResult['ok'] ?? false);
        foreach ($this->http->requests as $request) {
            $this->assertStringStartsWith('https://tapi.bale.ai/bot' . $bale['token'] . '/', $request['url']);
        }

        // A stale connection test result from the old route is ignored.
        $this->http->reset();
        $this->telegramBasics();
        $tg = $this->makeDestination('telegram', [
            'route_mode' => 'worker',
            'worker_url' => $workerUrl,
            'worker_secret' => self::WORKER_SECRET,
        ]);
        $tgRow = Destinations::get($tg['id']);
        $this->assertNotNull($tgRow);
        $oldFingerprint = Destinations::routeFingerprint($tgRow);
        $oldCredentials = (string) $tgRow->credentials_enc;
        $savedDirect = Destinations::save([
            'id' => $tg['id'],
            'provider' => 'telegram',
            'label' => (string) $tgRow->label,
            'chat_id' => (string) $tgRow->chat_id,
            'token' => '',
            'is_active' => true,
            'route_mode' => 'direct',
        ]);
        $this->assertTrue($savedDirect['ok'] ?? false, (string) ($savedDirect['error'] ?? ''));
        $afterDirect = Destinations::get($tg['id']);
        $this->assertNotNull($afterDirect);
        $this->assertSame('direct', Destinations::settings($afterDirect)['route_mode']);
        $this->assertSame('', Destinations::settings($afterDirect)['worker_url']);
        $this->assertSame('unverified', $afterDirect->last_test_status);
        Destinations::recordTest($tg['id'], true, 'verified', 'stale', $tg['token'], $oldCredentials, $oldFingerprint);
        $this->assertSame('unverified', (string) Destinations::get($tg['id'])->last_test_status);
        $this->assertNull(Destinations::get($tg['id'])->verified_at);

        // Switch back to direct action clears worker settings and resets verification.
        $savedWorker = Destinations::save([
            'id' => $tg['id'],
            'provider' => 'telegram',
            'label' => (string) $tgRow->label,
            'chat_id' => (string) $tgRow->chat_id,
            'token' => '',
            'is_active' => true,
            'route_mode' => 'worker',
            'worker_url' => $workerUrl,
            'worker_secret' => self::WORKER_SECRET,
        ]);
        $this->assertTrue($savedWorker['ok'] ?? false, (string) ($savedWorker['error'] ?? ''));
        $workerRow = Destinations::get($tg['id']);
        $this->assertNotNull($workerRow);
        $this->assertSame('worker', Destinations::settings($workerRow)['route_mode']);
        $this->http->reset();
        $this->http->allowUrl($workerUrl);
        $this->telegramBasics();
        $workerTest = Providers::get('telegram')->test($workerRow, $tg['token']);
        $this->assertTrue($workerTest['ok'] ?? false);
        Destinations::recordTest($tg['id'], true, 'verified', 'ok', $tg['token'], (string) $workerRow->credentials_enc, Destinations::routeFingerprint($workerRow));
        $this->assertSame('verified', (string) Destinations::get($tg['id'])->last_test_status);

        $switch = Destinations::setRouteDirect($tg['id']);
        $this->assertTrue($switch['ok'] ?? false);
        $this->assertTrue($switch['changed'] ?? false);
        $directRow = Destinations::get($tg['id']);
        $this->assertNotNull($directRow);
        $this->assertSame('direct', Destinations::settings($directRow)['route_mode']);
        $this->assertSame('', Destinations::settings($directRow)['worker_url']);
        $this->assertFalse(Destinations::settings($directRow)['worker_secret_configured']);
        $this->assertStringNotContainsString('worker_secret_enc', (string) $directRow->settings_json);
        $this->assertNull($directRow->verified_at);
        $this->assertSame('unverified', $directRow->last_test_status);

        $this->http->reset();
        $this->telegramBasics();
        $directTest = Providers::get('telegram')->test($directRow, $tg['token']);
        $this->assertTrue($directTest['ok'] ?? false);
        foreach ($this->http->requests as $request) {
            $this->assertStringStartsWith('https://api.telegram.org/bot' . $tg['token'] . '/', $request['url']);
            $this->assertSame('', $this->header($request, 'X-WCTBP-Secret'));
        }

        // switch-to-direct is rejected for Bale.
        $baleDirect = Destinations::setRouteDirect($bale['id']);
        $this->assertFalse($baleDirect['ok'] ?? true);
        $this->assertStringContainsString('بله', (string) ($baleDirect['error'] ?? ''));
    }

    public function testTelegramWpProxyRouteFailsHonestlyWhenWordPressProxyIsMissing(): void
    {
        if (defined('WP_PROXY_HOST') && defined('WP_PROXY_PORT')) {
            $this->markTestSkipped('WP_PROXY_HOST/WP_PROXY_PORT are defined in this process.');
        }
        $dest = $this->makeDestination('telegram', ['route_mode' => 'wp_proxy']);
        $row = Destinations::get($dest['id']);
        $this->assertNotNull($row);
        $this->assertSame('wp_proxy', Destinations::settings($row)['route_mode']);
        $this->assertSame('wp_proxy', Destinations::routeContext($row)['mode']);
        $status = Transport::wpProxyStatus();
        $this->assertFalse($status['configured']);
        $this->assertFalse($status['enabled']);

        $this->http->reset();
        $result = Providers::get('telegram')->test($row, $dest['token']);
        $this->assertFalse($result['ok'] ?? true);
        $this->assertStringContainsString('WP_PROXY_HOST', (string) ($result['message'] ?? ''));
        $this->assertCount(0, $this->http->requests, 'unconfigured WP HTTP proxy must not attempt any network request');

        $transport = Transport::request('GET', 'https://api.telegram.org/bot' . $dest['token'] . '/getMe', [], 10, $dest['token'], Destinations::routeContext($row));
        $this->assertNotSame('', $transport['transport_error']);
        $this->assertStringContainsString('WP_PROXY_HOST', $transport['transport_error']);
        $this->assertCount(0, $this->http->requests);
    }

    public function testScheduleCreateMultiProductMultiDestinationValidationAndUniqueIds(): void
    {
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $inactive = $this->makeDestination('telegram', ['is_active' => false]);
        $product1 = $this->makeProduct(['name' => 'محصول زمان‌بندی ۱']);
        $product2 = $this->makeProduct(['name' => 'محصول زمان‌بندی ۲']);
        $future = $this->futureInput(7200);

        $result = Schedules::create([
            'pairs' => [$product1 . ':0', $product2 . ':0'],
            'destination_ids' => [(string) $telegram['id'], (string) $bale['id']],
            'date' => $future['date'],
            'time' => $future['time'],
            'template_id' => 0,
        ]);
        $this->assertTrue($result['ok'] ?? false, implode(' | ', (array) ($result['errors'] ?? [])));
        $this->assertSame(4, $result['created']);
        $this->assertSame([], $result['errors']);
        $this->assertCount(4, $result['ids']);

        $keys = [];
        $providers = [];
        foreach ($result['ids'] as $id) {
            $row = Schedules::get((int) $id);
            $this->assertNotNull($row);
            $this->assertMatchesRegularExpression('/^sch_[0-9a-f]{32}$/', (string) $row->schedule_key);
            $keys[] = (string) $row->schedule_key;
            $providers[] = (string) $row->provider;
            $this->assertSame('scheduled', $row->status);
            $this->assertSame($future['utc'], $row->run_at);
            $this->assertNotEmpty((string) $row->active_key);
            $this->assertTrue($this->scheduleHookExists((int) $id), 'schedule hook must be scheduled');
        }
        $this->assertCount(4, array_unique($keys));
        $this->assertSame(2, count(array_filter($providers, static fn (string $p): bool => $p === 'telegram')));
        $this->assertSame(2, count(array_filter($providers, static fn (string $p): bool => $p === 'bale')));
        $this->assertSame(4, Schedules::countActive());

        // Events are logged without secrets.
        $events = Events::recent(30);
        $created = array_filter($events, static fn ($event): bool => (string) $event->event === 'schedule_created');
        $this->assertCount(4, $created);

        // Duplicate active schedule for the same pair/destination is rejected.
        $duplicate = Schedules::create([
            'pairs' => [$product1 . ':0'],
            'destination_ids' => [(string) $telegram['id']],
            'date' => $future['date'],
            'time' => $future['time'],
        ]);
        $this->assertFalse($duplicate['ok'] ?? true);
        $this->assertSame(0, $duplicate['created']);
        $this->assertStringContainsString('از قبل', implode(' ', (array) $duplicate['errors']));

        // Past time, empty selection and >MAX_BATCH are rejected without creating rows.
        $countBefore = Schedules::countActive();
        $past = $this->futureInput(-3600);
        $pastResult = Schedules::create([
            'pairs' => [$product1 . ':0'],
            'destination_ids' => [(string) $telegram['id']],
            'date' => $past['date'],
            'time' => $past['time'],
        ]);
        $this->assertFalse($pastResult['ok'] ?? true);
        $this->assertStringContainsString('گذشته', implode(' ', (array) $pastResult['errors']));

        $emptyPairs = Schedules::create(['pairs' => [], 'destination_ids' => [(string) $telegram['id']], 'date' => $future['date'], 'time' => $future['time']]);
        $this->assertFalse($emptyPairs['ok'] ?? true);
        $emptyDests = Schedules::create(['pairs' => [$product1 . ':0'], 'destination_ids' => [], 'date' => $future['date'], 'time' => $future['time']]);
        $this->assertFalse($emptyDests['ok'] ?? true);

        $tooManyDests = range(1, Schedules::MAX_BATCH + 1);
        $tooMany = Schedules::create(['pairs' => [$product1 . ':0'], 'destination_ids' => $tooManyDests, 'date' => $future['date'], 'time' => $future['time']]);
        $this->assertFalse($tooMany['ok'] ?? true);
        $this->assertStringContainsString('500', implode(' ', (array) $tooMany['errors']));

        $inactiveResult = Schedules::create([
            'pairs' => [$product1 . ':0'],
            'destination_ids' => [(string) $inactive['id']],
            'date' => $future['date'],
            'time' => $future['time'],
        ]);
        $this->assertFalse($inactiveResult['ok'] ?? true);
        $this->assertStringContainsString('غیرفعال', implode(' ', (array) $inactiveResult['errors']));
        $this->assertSame($countBefore, Schedules::countActive());
    }

    public function testScheduleRunValidatesAtSendTimeRendersFreshAndDeliversOnce(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'نام اولیه زمان‌بندی', 'regular_price' => '500000', 'price' => '500000']);
        $future = $this->futureInput(7200);
        $created = Schedules::create([
            'pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $dest['id']],
            'date' => $future['date'],
            'time' => $future['time'],
        ]);
        $this->assertTrue($created['ok'] ?? false, implode(' | ', (array) $created['errors']));
        $scheduleId = (int) $created['ids'][0];

        // Reconciler does not conflict with a pending schedule and creates no job.
        Reconciler::run();
        $this->assertSame(0, $this->jobCount($dest['id'], $productId), 'reconciler must not run a future schedule');
        $this->assertSame('scheduled', (string) Schedules::get($scheduleId)->status);

        // Product changes between scheduling and run time: fresh render must use new data.
        $product = wc_get_product($productId);
        $product->set_name('نام تازه‌شده زمان‌بندی');
        $product->set_regular_price('640000');
        $product->save();

        $this->makeScheduleDue($scheduleId);
        Schedules::run($scheduleId);

        $row = Schedules::get($scheduleId);
        $this->assertNotNull($row);
        $this->assertSame('queued', $row->status);
        $this->assertGreaterThan(0, (int) $row->job_id);
        $this->assertNull($row->active_key);
        $this->assertSame('schedule_triggered', $row->result_code);
        $this->assertNotEmpty($row->last_run_at);
        $job = $this->job((int) $row->job_id);
        $this->assertNotNull($job);
        $this->assertSame('pending', $job->status);
        $this->assertSame('publish', $job->operation);
        $snapshot = json_decode((string) $job->snapshot_json, true);
        $this->assertSame('scheduled', (string) ($snapshot['reason'] ?? ''));
        $this->assertStringContainsString('نام تازه‌شده زمان‌بندی', (string) ($snapshot['text'] ?? ''));
        $this->assertStringContainsString('640,000', (string) ($snapshot['text'] ?? ''));

        // Duplicate hook/worker calls after claiming must not create another job.
        Schedules::run($scheduleId);
        $this->assertSame(1, $this->jobCount($dest['id'], $productId));

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 4242]));
        Queue::processJob((int) $row->job_id);
        $delivered = $this->job((int) $row->job_id);
        $this->assertSame('success', $delivered->status);
        $this->assertSame('ok', $delivered->result_code);
        $this->assertSame(1, $this->http->count('sendMessage'));
        $sent = $this->http->calls('sendMessage')[0];
        $this->assertStringContainsString('نام تازه‌شده زمان‌بندی', (string) ($sent['body']['text'] ?? ''));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('4242', $state->remote_message_id);
        $finished = Schedules::get($scheduleId);
        $this->assertSame('success', $finished->status);
        $this->assertSame('ok', $finished->result_code);
        $this->assertNull($finished->last_error);

        // Reconciler after a successful scheduled publish must not duplicate.
        $jobsAfter = $this->jobCount($dest['id'], $productId);
        Reconciler::run();
        $this->assertSame($jobsAfter, $this->jobCount($dest['id'], $productId));
        $this->assertSame(1, $this->http->count('sendMessage'));

        $names = array_map(static fn ($event): string => (string) $event->event, Events::recent(20));
        $this->assertContains('schedule_triggered', $names);
    }

    public function testScheduleRunFailsSafelyForInactiveDestinationDraftProductPausedAndAmbiguousStates(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'محصول بررسی زمان‌بندی', 'price' => '120000']);
        $future = $this->futureInput(7200);
        $make = function (int $pid, int $did) use ($future): int {
            $result = Schedules::create([
                'pairs' => [$pid . ':0'],
                'destination_ids' => [(string) $did],
                'date' => $future['date'],
                'time' => $future['time'],
            ]);
            $this->assertTrue($result['ok'] ?? false, implode(' | ', (array) ($result['errors'] ?? [])));
            return (int) $result['ids'][0];
        };

        // Inactive destination at run time.
        $inactiveDest = $this->makeDestination('telegram');
        $id = $make($productId, $inactiveDest['id']);
        Destinations::setActive($inactiveDest['id'], false);
        $this->makeScheduleDue($id);
        $this->http->reset();
        Schedules::run($id);
        $row = Schedules::get($id);
        $this->assertSame('failed', $row->status);
        $this->assertSame('schedule_destination_unavailable', $row->result_code);
        $this->assertStringContainsString('غیرفعال', (string) $row->last_error);
        $this->assertSame(0, $this->jobCount($inactiveDest['id'], $productId));
        $this->assertCount(0, $this->http->requests);

        // Product no longer published at run time.
        $draftProduct = $this->makeProduct(['name' => 'محصول پیش‌نویس زمان‌بندی', 'price' => '130000']);
        $idDraft = $make($draftProduct, $dest['id']);
        $wc = wc_get_product($draftProduct);
        $wc->set_status('draft');
        $wc->save();
        $this->makeScheduleDue($idDraft);
        Schedules::run($idDraft);
        $draftRow = Schedules::get($idDraft);
        $this->assertSame('failed', $draftRow->status);
        $this->assertSame('schedule_product_unavailable', $draftRow->result_code);
        $this->assertStringContainsString('منتشرشده', (string) $draftRow->last_error);
        $this->assertSame(0, $this->jobCount($dest['id'], $draftProduct));

        // Paused state: schedule skips, never forces a send.
        $pausedProduct = $this->makeProduct(['name' => 'محصول متوقف زمان‌بندی', 'price' => '140000']);
        $idPaused = $make($pausedProduct, $dest['id']);
        States::setPaused($dest['id'], $pausedProduct, 0, true);
        $this->makeScheduleDue($idPaused);
        Schedules::run($idPaused);
        $pausedRow = Schedules::get($idPaused);
        $this->assertSame('skipped', $pausedRow->status);
        $this->assertSame('paused', $pausedRow->result_code);
        $this->assertStringContainsString('توقف', (string) $pausedRow->last_error);
        $this->assertSame(0, $this->jobCount($dest['id'], $pausedProduct));

        // Ambiguous state: schedule never auto-sends or retries.
        $ambiguousProduct = $this->makeProduct(['name' => 'محصول نامشخص زمان‌بندی', 'price' => '150000']);
        $idAmbiguous = $make($ambiguousProduct, $dest['id']);
        States::upsert($dest['id'], $ambiguousProduct, 0, [
            'state' => 'unknown',
            'remote_message_id' => '999',
            'last_error' => 'timeout',
        ]);
        $this->makeScheduleDue($idAmbiguous);
        Schedules::run($idAmbiguous);
        $ambiguousRow = Schedules::get($idAmbiguous);
        $this->assertSame('failed', $ambiguousRow->status);
        $this->assertSame('schedule_ambiguous_state', $ambiguousRow->result_code);
        $this->assertStringContainsString('نیازمند بررسی', (string) $ambiguousRow->last_error);
        $this->assertSame(0, $this->jobCount($dest['id'], $ambiguousProduct));

        $failureEvents = array_filter(Events::recent(20), static fn ($event): bool => (string) $event->event === 'schedule_failed');
        $this->assertCount(3, $failureEvents);
        $skippedEvents = array_filter(Events::recent(20), static fn ($event): bool => (string) $event->event === 'schedule_skipped');
        $this->assertCount(1, $skippedEvents);
    }

    public function testScheduleAmbiguousApiOutcomeNeverRetriesAndDuplicateHooksAreSuppressed(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'محصول نتیجه مبهم', 'price' => '160000']);
        $future = $this->futureInput(7200);
        $created = Schedules::create([
            'pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $dest['id']],
            'date' => $future['date'],
            'time' => $future['time'],
        ]);
        $scheduleId = (int) $created['ids'][0];
        $this->makeScheduleDue($scheduleId);

        Schedules::registerHooks();
        // Hold the per-schedule lock from a second connection: run must do nothing.
        $conn = $this->secondConnection();
        $lockName = 'wctbp_schedule_' . $scheduleId;
        $this->holdLock($conn, $lockName);
        Schedules::run($scheduleId);
        $this->assertSame('scheduled', (string) Schedules::get($scheduleId)->status);
        $this->assertSame(0, $this->jobCount($dest['id'], $productId));
        $this->releaseLockOn($conn, $lockName);
        $conn->close();

        // First run claims and queues exactly one job.
        Schedules::run($scheduleId);
        $row = Schedules::get($scheduleId);
        $this->assertSame('queued', $row->status);
        $this->assertSame(1, $this->jobCount($dest['id'], $productId));

        // Duplicate hook invocations while queued are suppressed.
        do_action('wctbp_run_schedule', $scheduleId);
        do_action('wctbp_run_schedule', $scheduleId);
        Schedules::run($scheduleId);
        $this->assertSame(1, $this->jobCount($dest['id'], $productId));

        // Ambiguous transport outcome -> job unknown, schedule unknown, no retry.
        $this->http->when('sendMessage', HttpMock::timeout());
        Queue::processJob((int) $row->job_id);
        $job = $this->job((int) $row->job_id);
        $this->assertSame('unknown', $job->status);
        $this->assertSame('unknown_transport', $job->result_code);
        $this->assertNull($job->next_attempt_at);
        $this->assertSame(1, (int) $job->attempts);
        $scheduleAfter = Schedules::get($scheduleId);
        $this->assertSame('unknown', $scheduleAfter->status);
        $this->assertStringContainsString('نامشخص', (string) $scheduleAfter->last_error);
        $this->assertSame(1, $this->http->count('sendMessage'));

        // Re-running the hook or recovery never resends.
        Schedules::run($scheduleId);
        Queue::recover();
        $this->assertSame(1, $this->jobCount($dest['id'], $productId));
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertSame('unknown', (string) Schedules::get($scheduleId)->status);
        $pending = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Plugin::table('jobs') . " WHERE destination_id = %d AND status = 'pending'", $dest['id']));
        $this->assertSame(0, $pending);
    }

    public function testStaleRunningScheduleIsFailedWithoutAutoRetry(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'محصول بازیابی زمان‌بندی', 'price' => '110000']);
        $future = $this->futureInput(7200);
        $created = Schedules::create([
            'pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $dest['id']],
            'date' => $future['date'],
            'time' => $future['time'],
        ]);
        $id = (int) $created['ids'][0];
        $wpdb->update(
            Plugin::table('schedules'),
            ['status' => 'running', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 1200)],
            ['id' => $id],
            ['%s', '%s'],
            ['%d']
        );
        Queue::recover();
        $row = Schedules::get($id);
        $this->assertSame('failed', $row->status);
        $this->assertSame('schedule_interrupted', $row->result_code);
        $this->assertStringContainsString('بررسی', (string) $row->last_error);
        $this->assertSame(0, $this->jobCount($dest['id'], $productId));
        Schedules::run($id);
        $this->assertSame(0, $this->jobCount($dest['id'], $productId));
        $this->assertSame('failed', (string) Schedules::get($id)->status);
    }

    public function testScheduleEditCancelAndPublishNowInvalidatePriorJobs(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'محصول ویرایش زمان‌بندی', 'price' => '210000']);
        $future = $this->futureInput(7200);
        $later = $this->futureInput(10800);
        $make = function () use ($productId, $dest, $future): int {
            $created = Schedules::create([
                'pairs' => [$productId . ':0'],
                'destination_ids' => [(string) $dest['id']],
                'date' => $future['date'],
                'time' => $future['time'],
            ]);
            $this->assertTrue($created['ok'] ?? false, implode(' | ', (array) ($created['errors'] ?? [])));
            return (int) $created['ids'][0];
        };

        // Edit a pending schedule updates its stored run time/hook.
        $firstId = $make();
        $updated = Schedules::update($firstId, ['date' => $later['date'], 'time' => $later['time'], 'template_id' => 0]);
        $this->assertTrue($updated['ok'] ?? false, (string) ($updated['error'] ?? ''));
        $edited = Schedules::get($firstId);
        $this->assertSame($later['utc'], $edited->run_at);
        $this->assertSame('scheduled', $edited->status);
        $this->assertTrue($this->scheduleHookExists($firstId));

        // Cancel a pending schedule: hook removed, run does nothing, no job.
        $canceled = Schedules::cancel($firstId);
        $this->assertTrue($canceled['ok'] ?? false, (string) ($canceled['error'] ?? ''));
        $this->assertSame('canceled', Schedules::get($firstId)->status);
        $this->assertNull(Schedules::get($firstId)->active_key);
        $this->assertFalse($this->scheduleHookExists($firstId));
        $this->makeScheduleDue($firstId);
        Schedules::run($firstId);
        $this->assertSame(0, $this->jobCount($dest['id'], $productId));
        $cancelAgain = Schedules::cancel($firstId);
        $this->assertFalse($cancelAgain['ok'] ?? true);

        // Edit a queued schedule: the prior pending job is canceled and never fires.
        $secondId = $make();
        $this->makeScheduleDue($secondId);
        Schedules::run($secondId);
        $queuedRow = Schedules::get($secondId);
        $this->assertSame('queued', $queuedRow->status);
        $oldJobId = (int) $queuedRow->job_id;
        $rescheduled = Schedules::update($secondId, ['date' => $later['date'], 'time' => $later['time'], 'template_id' => 0]);
        $this->assertTrue($rescheduled['ok'] ?? false, (string) ($rescheduled['error'] ?? ''));
        $oldJob = $this->job($oldJobId);
        $this->assertSame('canceled', $oldJob->status);
        $this->assertSame('schedule_updated', $oldJob->result_code);
        $resetRow = Schedules::get($secondId);
        $this->assertSame('scheduled', $resetRow->status);
        $this->assertSame(0, (int) $resetRow->job_id);
        $this->assertNotEmpty($resetRow->active_key);
        $this->assertTrue($this->scheduleHookExists($secondId));
        $this->http->reset();
        Queue::processJob($oldJobId);
        $this->assertCount(0, $this->http->requests, 'canceled old schedule job must never deliver');
        $this->assertSame(1, $this->jobCount($dest['id'], $productId));

        // Cancel a queued schedule cancels its pending job.
        $this->makeScheduleDue($secondId);
        Schedules::run($secondId);
        $secondRow = Schedules::get($secondId);
        $secondJobId = (int) $secondRow->job_id;
        $cancelQueued = Schedules::cancel($secondId);
        $this->assertTrue($cancelQueued['ok'] ?? false, (string) ($cancelQueued['error'] ?? ''));
        $this->assertSame('canceled', $this->job($secondJobId)->status);
        $this->assertSame('schedule_canceled', $this->job($secondJobId)->result_code);
        $this->assertSame('canceled', Schedules::get($secondId)->status);
        $this->assertFalse($this->scheduleHookExists($secondId));

        // Convert to immediate publish: cancels schedule hook and queues now.
        $thirdId = $make();
        $immediate = Schedules::publishNow($thirdId);
        $this->assertTrue($immediate['ok'] ?? false, (string) ($immediate['error'] ?? ''));
        $this->assertTrue($immediate['queued'] ?? false);
        $immediateJobId = (int) ($immediate['job_id'] ?? 0);
        $this->assertGreaterThan(0, $immediateJobId);
        $thirdRow = Schedules::get($thirdId);
        $this->assertSame('queued', $thirdRow->status);
        $this->assertSame('converted_to_immediate', $thirdRow->result_code);
        $this->assertSame($immediateJobId, (int) $thirdRow->job_id);
        $this->assertNull($thirdRow->active_key);
        $this->assertFalse($this->scheduleHookExists($thirdId));

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 5151]));
        Queue::processJob($immediateJobId);
        $this->assertSame('success', $this->job($immediateJobId)->status);
        $this->assertSame('5151', $this->state($dest['id'], $productId)->remote_message_id);
        $this->assertSame('success', Schedules::get($thirdId)->status);

        $names = array_map(static fn ($event): string => (string) $event->event, Events::recent(30));
        $this->assertContains('schedule_updated', $names);
        $this->assertContains('schedule_canceled', $names);
        $this->assertContains('schedule_converted', $names);

        // Completed schedule cannot be edited or published now.
        $editDone = Schedules::update($thirdId, ['date' => $later['date'], 'time' => $later['time']]);
        $this->assertFalse($editDone['ok'] ?? true);
        $nowDone = Schedules::publishNow($thirdId);
        $this->assertFalse($nowDone['ok'] ?? true);
        $this->assertSame($admin, get_current_user_id());

        // Deleting a destination cancels its pending schedules and clears hooks.
        $deleteDest = $this->makeDestination('telegram');
        $deleteProduct = $this->makeProduct(['name' => 'محصول حذف زمان‌بندی', 'price' => '170000']);
        $delCreated = Schedules::create([
            'pairs' => [$deleteProduct . ':0'],
            'destination_ids' => [(string) $deleteDest['id']],
            'date' => $later['date'],
            'time' => $later['time'],
        ]);
        $this->assertTrue($delCreated['ok'] ?? false);
        $delScheduleId = (int) $delCreated['ids'][0];
        $deleted = Destinations::delete($deleteDest['id']);
        $this->assertTrue($deleted['ok'] ?? false);
        $this->assertSame('canceled', (string) Schedules::get($delScheduleId)->status);
        $this->assertFalse($this->scheduleHookExists($delScheduleId));
    }

    public function testScheduleAdminHandlerSecurityPageAndChannelRouteUi(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $productId = $this->makeProduct(['name' => 'محصول صفحه زمان‌بندی', 'price' => '310000']);
        $future = $this->futureInput(7200);

        $this->assertContains('wctbp-schedules', Admin::ADVANCED_PAGES);
        $this->assertArrayHasKey('wctbp-schedules', Admin::PAGES);
        $this->assertSame('زمان‌بندی‌شده', Admin::scheduleStatusLabel('scheduled'));
        $this->assertSame('اجرای زمان‌بندی', Admin::resultCodeLabel('schedule_triggered'));
        $this->assertSame('ویرایش زمان‌بندی', Admin::resultCodeLabel('schedule_updated'));

        // Guard: anonymous / missing nonce / subscriber denied, admin allowed.
        wp_set_current_user(0);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'), 'do' => 'create'];
        $this->expectWpDie(static function (): void {
            Admin_Schedules::handleAction();
        }, 403);

        wp_set_current_user($admin);
        $_POST = ['do' => 'create'];
        $this->expectWpDie(static function (): void {
            Admin_Schedules::handleAction();
        }, 403);

        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'), 'do' => 'create'];
        $this->expectWpDie(static function (): void {
            Admin_Schedules::handleAction();
        }, 403);

        // Admin with nonce creates a schedule through the handler.
        wp_set_current_user($admin);
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'),
            'do' => 'create',
            'pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $dest['id']],
            'schedule_date' => $future['date'],
            'schedule_time' => $future['time'],
            'template_id' => '0',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Schedules::handleAction();
        });
        $this->assertStringContainsString('page=wctbp-schedules', $url);
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('success', $notice['type'] ?? '');
        $this->assertStringContainsString('زمان‌بندی', (string) ($notice['message'] ?? ''));
        $this->clearPost();

        $rows = Schedules::upcoming(10);
        $this->assertCount(1, $rows);
        $scheduleId = (int) $rows[0]->id;

        $_GET = ['page' => 'wctbp-schedules'];
        $page = $this->capture(static function (): void {
            Admin_Schedules::render();
        });
        $this->assertStringNotContainsString('UTC', $page);
        $this->assertStringContainsString('زمان‌بندی‌های آینده', $page);
        $this->assertStringContainsString('زمان‌بندی انتشار جدید', $page);
        $this->assertStringContainsString((string) $rows[0]->schedule_key, $page);
        $this->assertStringContainsString('محصول صفحه زمان‌بندی', $page);
        $this->assertStringContainsString((string) Destinations::get($dest['id'])->label, $page);
        $this->assertStringContainsString(Dates::formatUtc((string) $rows[0]->run_at), $page);
        $this->assertStringContainsString('name="schedule_date"', $page);
        $this->assertStringContainsString('name="schedule_time"', $page);
        $this->assertStringContainsString('data-wctbp-schedule-preview', $page);
        $this->assertStringContainsString('value="' . (int) $dest['id'] . '"', $page);
        $this->assertStringContainsString('value="' . (int) $bale['id'] . '"', $page);
        $this->assertStringContainsString('انتشار فوری', $page);
        $this->assertStringContainsString('ویرایش', $page);
        $this->assertStringContainsString('لغو', $page);
        $this->assertStringContainsString('باز کردن همه', $page);
        $this->assertStringContainsString('بستن همه', $page);
        $_GET = [];

        // Channel edit page for Telegram shows route UI, Worker guide/code and switch-back button.
        $workerDest = $this->makeDestination('telegram', [
            'route_mode' => 'worker',
            'worker_url' => 'https://wctbp-relay.example.test/relay',
            'worker_secret' => self::WORKER_SECRET,
        ]);
        $_GET = ['page' => 'wctbp-channels', 'edit' => (string) $workerDest['id']];
        $telegramPage = $this->capture(static function (): void {
            Admin_Destinations::render();
        });
        $this->assertStringContainsString('name="route_mode"', $telegramPage);
        $this->assertStringContainsString('name="worker_url"', $telegramPage);
        $this->assertStringContainsString('name="worker_secret"', $telegramPage);
        $this->assertStringContainsString('https://wctbp-relay.example.test/relay', $telegramPage);
        $this->assertStringContainsString('WCTBP_RELAY_SECRET', $telegramPage);
        $this->assertStringContainsString('بازگشت به اتصال مستقیم تلگرام', $telegramPage);
        $this->assertStringContainsString('راه‌اندازی Cloudflare Worker تلگرام', $telegramPage);
        $this->assertStringContainsString('data-wctbp-section="telegram-worker-guide"', $telegramPage);
        $this->assertStringNotContainsString(self::WORKER_SECRET, $telegramPage, 'worker secret must never be redisplayed');
        $this->assertStringNotContainsString('UTC', $telegramPage);
        $this->assertMatchesRegularExpression('/<input[^>]+id="wctbp-worker-secret"[^>]+value=""/', $telegramPage);
        $_GET = [];

        // Bale edit page never exposes Telegram route fields or switch-direct.
        $_GET = ['page' => 'wctbp-channels', 'edit' => (string) $bale['id']];
        $balePage = $this->capture(static function (): void {
            Admin_Destinations::render();
        });
        $this->assertStringNotContainsString('name="worker_url"', $balePage);
        $this->assertStringNotContainsString('name="route_mode"', $balePage);
        $this->assertStringNotContainsString('بازگشت به اتصال مستقیم تلگرام', $balePage);
        $this->assertStringContainsString('کانال بله همیشه مستقیماً به API رسمی بله', $balePage);
        $_GET = [];

        // Cancel via handler.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'),
            'do' => 'cancel',
            'schedule_id' => (string) $scheduleId,
        ];
        $cancelUrl = $this->captureRedirect(static function (): void {
            Admin_Schedules::handleAction();
        });
        $this->assertStringContainsString('page=wctbp-schedules', $cancelUrl);
        $this->assertSame('canceled', Schedules::get($scheduleId)->status);
        $this->assertSame('success', get_transient('wctbp_notice_' . $admin)['type'] ?? '');
        $this->clearPost();
    }

    public function testScheduleAdminUpdateAndPublishNowHandlersAndInactiveConversionSafety(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'محصول هندلر زمان‌بندی', 'price' => '260000']);
        $future = $this->futureInput(7200);
        $later = $this->futureInput(14400);

        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'),
            'do' => 'create',
            'pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $dest['id']],
            'schedule_date' => $future['date'],
            'schedule_time' => $future['time'],
            'template_id' => '0',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Schedules::handleAction();
        });
        $rows = Schedules::upcoming(10);
        $this->assertCount(1, $rows);
        $scheduleId = (int) $rows[0]->id;
        $this->assertSame($future['utc'], $rows[0]->run_at);

        // Update via handler reschedules the stored run time.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'),
            'do' => 'update',
            'schedule_id' => (string) $scheduleId,
            'schedule_date' => $later['date'],
            'schedule_time' => $later['time'],
            'template_id' => '0',
        ];
        $updateUrl = $this->captureRedirect(static function (): void {
            Admin_Schedules::handleAction();
        });
        $this->assertStringContainsString('page=wctbp-schedules', $updateUrl);
        $this->assertSame($later['utc'], (string) Schedules::get($scheduleId)->run_at);
        $this->assertSame('success', get_transient('wctbp_notice_' . $admin)['type'] ?? '');
        $this->clearPost();

        // Converting to immediate publish queues a job for the existing queue.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'),
            'do' => 'publish_now',
            'schedule_id' => (string) $scheduleId,
        ];
        $nowUrl = $this->captureRedirect(static function (): void {
            Admin_Schedules::handleAction();
        });
        $this->assertStringContainsString('page=wctbp-schedules', $nowUrl);
        $row = Schedules::get($scheduleId);
        $this->assertSame('queued', $row->status);
        $this->assertSame('converted_to_immediate', $row->result_code);
        $this->assertGreaterThan(0, (int) $row->job_id);
        $this->assertSame('success', get_transient('wctbp_notice_' . $admin)['type'] ?? '');
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertStringContainsString('صف', (string) ($notice['message'] ?? ''));
        $this->clearPost();

        // Invalid action is rejected with an error notice.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_schedule_action'), 'do' => 'bogus'];
        $this->captureRedirect(static function (): void {
            Admin_Schedules::handleAction();
        });
        $this->assertSame('error', get_transient('wctbp_notice_' . $admin)['type'] ?? '');
        $this->clearPost();

        // Publish-now against an inactive destination leaves the schedule intact.
        $inactive = $this->makeDestination('telegram');
        $secondFuture = $this->futureInput(21600);
        $created = Schedules::create([
            'pairs' => [$productId . ':0'],
            'destination_ids' => [(string) $inactive['id']],
            'date' => $secondFuture['date'],
            'time' => $secondFuture['time'],
        ]);
        $this->assertTrue($created['ok'] ?? false);
        $keepId = (int) $created['ids'][0];
        Destinations::setActive($inactive['id'], false);
        $converted = Schedules::publishNow($keepId);
        $this->assertFalse($converted['ok'] ?? true);
        $this->assertStringContainsString('غیرفعال', (string) ($converted['error'] ?? ''));
        $kept = Schedules::get($keepId);
        $this->assertSame('scheduled', $kept->status);
        $this->assertSame('', (string) $kept->result_code);
    }

    public function testDashboardProviderStatCardsAreCollapsibleCompactAndIsolated(): void
    {
        $admin = $this->makeAdminUser();
        $telegramA = $this->makeDestination('telegram', ['label' => 'کانال تلگرام آ']);
        $telegramB = $this->makeDestination('telegram', ['label' => 'کانال تلگرام ب']);
        $bale = $this->makeDestination('bale', ['label' => 'کانال بله']);
        $productA = $this->makeProduct(['name' => 'محصول آمار ۱']);
        $productB = $this->makeProduct(['name' => 'محصول آمار ۲']);
        $productC = $this->makeProduct(['name' => 'محصول آمار ۳']);

        States::upsert($telegramA['id'], $productA, 0, ['state' => 'published', 'remote_message_id' => '11', 'remote_kind' => 'text', 'remote_media_identity' => 'text']);
        States::upsert($telegramB['id'], $productB, 0, ['state' => 'unpublished', 'remote_message_id' => '']);
        States::upsert($telegramB['id'], $productC, 0, ['state' => 'failed', 'remote_message_id' => '', 'last_error' => 'boom']);
        States::upsert($bale['id'], $productA, 0, ['state' => 'published', 'remote_message_id' => '22', 'remote_kind' => 'text', 'remote_media_identity' => 'text']);
        States::upsert($bale['id'], $productB, 0, ['state' => 'pending', 'remote_message_id' => '']);

        $perDest = States::statsByDestination();
        $this->assertSame(['published' => 1, 'unpublished' => 0, 'needs_sync' => 0, 'error' => 0, 'needs_action' => 0, 'total' => 1], $perDest[$telegramA['id']]);
        $this->assertSame(['published' => 0, 'unpublished' => 1, 'needs_sync' => 1, 'error' => 1, 'needs_action' => 0, 'total' => 2], $perDest[$telegramB['id']]);
        $this->assertSame(['published' => 1, 'unpublished' => 0, 'needs_sync' => 1, 'error' => 0, 'needs_action' => 0, 'total' => 2], $perDest[$bale['id']]);

        $dashboard = $this->capture(static function (): void {
            Admin::renderDashboard();
        });
        $this->assertStringNotContainsString('UTC', $dashboard);
        $this->assertStringContainsString('data-wctbp-section="provider-stat-telegram"', $dashboard);
        $this->assertStringContainsString('data-wctbp-section="provider-stat-bale"', $dashboard);
        $this->assertStringContainsString('data-wctbp-open-all', $dashboard);
        $this->assertStringContainsString('data-wctbp-close-all', $dashboard);
        $this->assertStringContainsString('باز کردن همه', $dashboard);
        $this->assertStringContainsString('بستن همه', $dashboard);

        preg_match('/<details class="wctbp-subpanel wctbp-provider-stat" data-provider="telegram".*?(?=<details class="wctbp-subpanel wctbp-provider-stat" data-provider="bale")/s', $dashboard, $tgBlock);
        preg_match('/<details class="wctbp-subpanel wctbp-provider-stat" data-provider="bale".*?(?=<div class="wctbp-global-stats")/s', $dashboard, $baleBlock);
        $tgHtml = (string) ($tgBlock[0] ?? '');
        $baleHtml = (string) ($baleBlock[0] ?? '');
        $this->assertNotSame('', $tgHtml);
        $this->assertNotSame('', $baleHtml);

        $this->assertStringContainsString('منتشرشده: 1', $tgHtml);
        $this->assertStringContainsString('منتشرنشده: 1', $tgHtml);
        $this->assertStringContainsString('نیازمند همگام‌سازی: 1', $tgHtml);
        $this->assertStringContainsString('دارای خطا: 1', $tgHtml);
        $this->assertStringContainsString('منتشرشده: 1', $baleHtml);
        $this->assertStringContainsString('منتشرنشده: 0', $baleHtml);
        $this->assertStringContainsString('نیازمند همگام‌سازی: 1', $baleHtml);
        $this->assertStringContainsString('دارای خطا: 0', $baleHtml);

        // Per-destination detail appears only inside the matching provider card.
        $this->assertStringContainsString('کانال تلگرام آ', $tgHtml);
        $this->assertStringContainsString('کانال تلگرام ب', $tgHtml);
        $this->assertStringNotContainsString('کانال بله', $tgHtml);
        $this->assertStringContainsString('کانال بله', $baleHtml);
        $this->assertStringNotContainsString('کانال تلگرام آ', $baleHtml);

        // Existing links and filter URLs still exist.
        $decoded = html_entity_decode($dashboard, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('provider=telegram&state=published', $decoded);
        $this->assertStringContainsString('provider=bale&state=published', $decoded);
        $this->assertStringContainsString('page=wctbp-schedules', $dashboard);

        // Collapsible controls and persisted section markers on other pages.
        foreach ([
            'channels' => [Admin_Destinations::class, 'render'],
            'templates' => [Admin_Templates::class, 'render'],
            'queue' => [Admin_Queue::class, 'renderQueue'],
            'history' => [Admin_Queue::class, 'renderHistory'],
            'settings' => [Admin_Settings::class, 'render'],
            'migration' => [Admin_Settings::class, 'renderMigration'],
        ] as $name => [$class, $method]) {
            $_GET = [];
            $html = $this->capture(static function () use ($class, $method): void {
                call_user_func([$class, $method]);
            });
            $this->assertStringContainsString('data-wctbp-open-all', $html, 'missing open-all on ' . $name);
            $this->assertStringContainsString('data-wctbp-close-all', $html, 'missing close-all on ' . $name);
            $this->assertStringContainsString('data-wctbp-section=', $html, 'missing persisted collapsible section on ' . $name);
            $this->assertStringNotContainsString('UTC', $html, 'raw UTC label on ' . $name);
        }
        $this->assertSame($admin, get_current_user_id());
    }
}
