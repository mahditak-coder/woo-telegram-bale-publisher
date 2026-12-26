<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Admin;
use WCTBP\Admin_Products;
use WCTBP\Admin_Queue;
use WCTBP\Admin_Templates;
use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Hooks;
use WCTBP\Install;
use WCTBP\Plugin;
use WCTBP\Publisher;
use WCTBP\Queue;
use WCTBP\Reconciler;
use WCTBP\States;
use WCTBP\Templates;

final class V130Test extends IntegrationTestCase
{
    /** @var array<int, string> */
    private array $tempFiles = [];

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

    private function writeUpload(string $bytes, string $extension): string
    {
        $uploads = wp_get_upload_dir();
        $dir = rtrim((string) $uploads['basedir'], '/\\') . '/2026/12';
        wp_mkdir_p($dir);
        $filename = 'wctbp-v130-' . wp_generate_password(10, false) . '.' . $extension;
        $path = $dir . '/' . $filename;
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;
        return '2026/12/' . $filename;
    }

    private function realAttachment(string $mime = 'image/png', string $extension = 'png', ?string $bytes = null): int
    {
        $relative = $this->writeUpload($bytes ?? $this->onePixelPng(), $extension);
        $id = wp_insert_attachment([
            'post_title' => 'WCTBP v1.3 media',
            'post_mime_type' => $mime,
            'post_status' => 'inherit',
            'post_type' => 'attachment',
        ]);
        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);
        update_post_meta((int) $id, '_wp_attached_file', $relative);
        return (int) $id;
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

    private function latestJob(int $destinationId, int $productId): ?object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d ORDER BY id DESC LIMIT 1',
            $destinationId,
            $productId
        ));
        return $row ?: null;
    }

    /** @param array<string, mixed> $input */
    private function updateDestination(array $dest, array $overrides = []): void
    {
        $existing = Destinations::get((int) $dest['id']);
        $this->assertNotNull($existing);
        $saved = Destinations::save(array_merge([
            'id' => (int) $dest['id'],
            'provider' => (string) $existing->provider,
            'label' => (string) $existing->label,
            'chat_id' => (string) $existing->chat_id,
            'token' => (string) $dest['token'],
            'is_active' => (int) $existing->is_active === 1,
            'auto_publish_new' => false,
            'out_of_stock_action' => 'label',
            'default_template_id' => 0,
        ], $overrides));
        $this->assertTrue($saved['ok'] ?? false, (string) ($saved['error'] ?? 'destination update failed'));
    }

    public function testFingerprintV3CoversButtonTemplateSettingsAndProductFields(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct([
            'name' => 'کالای اثر انگشت',
            'regular_price' => '200000',
            'price' => '180000',
            'description' => 'توضیح کامل آزمایشی',
        ]);
        $base = [
            'button_url' => 'https://example.test/product?a=1',
            'button_supported' => true,
            'path' => 'button',
            'has_text_link' => false,
            'visible_text' => 'مشاهده محصول',
            'link' => 'https://example.test/product?a=1&utm_source=wctbp_telegram',
            'template_id' => 3,
            'template_slug' => 'standard',
            'template_body_hash' => hash('sha256', 'template body'),
            'template_source' => 'destination',
            'out_of_stock_action' => 'label',
            'republish_on_media_change' => 0,
            'non_publish_action' => 'delete',
            'product' => ['title' => 'A', 'regular_price' => '200000', 'price' => '180000', 'on_sale' => true],
        ];
        $fingerprint = Publisher::fingerprint('telegram', 'text', 'text', 'متن نهایی', true, $base);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);

        $variants = [
            'button_url' => ['button_url' => 'https://example.test/product?a=2'],
            'empty_button_url' => ['button_url' => ''],
            'button_supported' => ['button_supported' => false],
            'path' => ['path' => 'text'],
            'has_text_link' => ['has_text_link' => true],
            'visible_text' => ['visible_text' => 'متن دیگر'],
            'link' => ['link' => 'https://example.test/product?a=2'],
            'template_id' => ['template_id' => 4],
            'template_slug' => ['template_slug' => 'sale'],
            'template_body_hash' => ['template_body_hash' => hash('sha256', 'template body 2')],
            'template_source' => ['template_source' => 'product'],
            'out_of_stock_action' => ['out_of_stock_action' => 'delete'],
            'republish_on_media_change' => ['republish_on_media_change' => 1],
            'non_publish_action' => ['non_publish_action' => 'keep'],
            'product' => ['product' => ['title' => 'B', 'regular_price' => '200000', 'price' => '180000', 'on_sale' => true]],
        ];
        foreach ($variants as $label => $change) {
            $this->assertNotSame($fingerprint, Publisher::fingerprint('telegram', 'text', 'text', 'متن نهایی', true, array_merge($base, $change)), 'fingerprint must change with ' . $label);
        }
        $this->assertNotSame($fingerprint, Publisher::fingerprint('telegram', 'text', 'text', 'متن نهایی', false, $base));
        $this->assertNotSame($fingerprint, Publisher::fingerprint('bale', 'text', 'text', 'متن نهایی', true, $base));
        $this->assertNotSame($fingerprint, Publisher::fingerprint('telegram', 'photo', 'text', 'متن نهایی', true, $base));
        $this->assertNotSame($fingerprint, Publisher::fingerprint('telegram', 'text', 'photo|x', 'متن نهایی', true, $base));
        $this->assertNotSame($fingerprint, Publisher::fingerprint('telegram', 'text', 'text', 'متن دیگر', true, $base));

        $first = Publisher::render($productId, 0, $dest['id']);
        $second = Publisher::render($productId, 0, $dest['id']);
        $this->assertTrue($first['ok'] ?? false);
        $this->assertSame($first['fingerprint'], $second['fingerprint'], 'rendered fingerprint must be deterministic');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $first['fingerprint']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $first['product_fingerprint']);
        $productFingerprint = (string) $first['product_fingerprint'];

        // Effective destination settings affect the full fingerprint, not the
        // product-only hash used by reconciliation drift detection.
        $this->updateDestination($dest, ['republish_on_media_change' => true, 'non_publish_action' => 'keep']);
        $settingChanged = Publisher::render($productId, 0, $dest['id']);
        $this->assertTrue($settingChanged['ok'] ?? false);
        $this->assertNotSame($first['fingerprint'], $settingChanged['fingerprint']);
        $this->assertSame($productFingerprint, $settingChanged['product_fingerprint']);

        // Effective template changes affect the full fingerprint only.
        $template = Templates::save([
            'name' => 'قالب اثر انگشت',
            'provider' => 'telegram',
            'body' => "🔥 {title}\n💳 {price}\n🔗 {link}",
            'is_active' => true,
        ]);
        $this->assertTrue($template['ok'] ?? false);
        $this->updateDestination($dest, ['default_template_id' => (int) $template['id']]);
        $templateChanged = Publisher::render($productId, 0, $dest['id']);
        $this->assertTrue($templateChanged['ok'] ?? false);
        $this->assertNotSame($settingChanged['fingerprint'], $templateChanged['fingerprint']);
        $this->assertSame($productFingerprint, $templateChanged['product_fingerprint']);
    }

    public function testOperationIdIsUniqueAndEnforcedByDatabaseIndex(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $product1 = $this->makeProduct(['name' => 'کالای شناسه عملیات ۱']);
        $product2 = $this->makeProduct(['name' => 'کالای شناسه عملیات ۲']);
        $job1 = Queue::enqueue($dest['id'], $product1, 0, 'publish', []);
        $job2 = Queue::enqueue($dest['id'], $product2, 0, 'publish', []);
        $this->assertGreaterThan(0, $job1);
        $this->assertGreaterThan(0, $job2);
        $row1 = $this->job($job1);
        $row2 = $this->job($job2);
        $this->assertMatchesRegularExpression('/^op_[0-9a-f]{32}$/', (string) $row1->operation_id);
        $this->assertMatchesRegularExpression('/^op_[0-9a-f]{32}$/', (string) $row2->operation_id);
        $this->assertNotSame($row1->operation_id, $row2->operation_id);

        $indexes = $wpdb->get_results($wpdb->prepare('SHOW INDEX FROM ' . Plugin::table('jobs') . ' WHERE Key_name = %s', 'operation_id')) ?: [];
        $this->assertNotEmpty($indexes, 'jobs.operation_id unique index must exist');
        $this->assertSame(0, (int) $indexes[0]->Non_unique);

        $before = $this->jobCount();
        $suppress = $wpdb->suppress_errors(true);
        $duplicate = $wpdb->insert(Plugin::table('jobs'), [
            'destination_id' => $dest['id'],
            'product_id' => $product1,
            'variation_id' => 0,
            'operation' => 'publish',
            'status' => 'pending',
            'idempotency_key' => 'dup-test-key',
            'operation_id' => (string) $row1->operation_id,
            'created_at' => Plugin::nowUtc(),
            'updated_at' => Plugin::nowUtc(),
        ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s']);
        $wpdb->suppress_errors($suppress);
        $this->assertFalse($duplicate);
        $this->assertSame($before, $this->jobCount());
    }

    public function testReconcilerBaselinesDriftLockContentionAndSkipsAmbiguousStates(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای تطبیق دوره‌ای', 'regular_price' => '90000', 'price' => '90000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 501]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $stateTable = Plugin::table('product_state');
        $state = $this->state($dest['id'], $productId);
        $this->assertNotEmpty((string) $state->product_fingerprint);
        $jobsBefore = $this->jobCount();

        // v1.2.x rows have an empty product_fingerprint: reconcile baselines
        // them once without queuing any edit.
        $wpdb->update($stateTable, ['product_fingerprint' => ''], ['id' => (int) $state->id], ['%s'], ['%d']);
        $this->enableWooHooks();
        try {
            do_action('wctbp_reconcile');
        } finally {
            $this->disableWooHooks();
        }
        $baselined = $this->state($dest['id'], $productId);
        $this->assertNotEmpty((string) $baselined->product_fingerprint);
        $this->assertSame($jobsBefore, $this->jobCount(), 'baseline must not queue an edit');

        // Product changed while hooks were missed; lock held by another
        // session must skip the whole pass.
        $product = wc_get_product($productId);
        $product->set_name('کالای تطبیق دوره‌ای تغییرکرده');
        $product->save();

        $conn = $this->secondConnection();
        $this->holdLock($conn, 'wctbp_reconcile_lock');
        try {
            $this->enableWooHooks();
            try {
                do_action('wctbp_reconcile');
            } finally {
                $this->disableWooHooks();
            }
        } finally {
            $this->releaseLockOn($conn, 'wctbp_reconcile_lock');
            $conn->close();
        }
        $this->assertSame($jobsBefore, $this->jobCount(), 'busy reconciliation lock must skip without work');

        $this->enableWooHooks();
        try {
            do_action('wctbp_reconcile');
        } finally {
            $this->disableWooHooks();
        }
        $this->assertSame($jobsBefore + 1, $this->jobCount());
        $edit = $this->latestJob($dest['id'], $productId);
        $this->assertNotNull($edit);
        $this->assertSame('edit', $edit->operation);
        $this->assertSame('pending', $edit->status);
        $this->assertSame('product_change', json_decode((string) $edit->snapshot_json, true)['reason'] ?? '');

        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 501]));
        Queue::processJob((int) $edit->id);
        $this->assertSame('success', $this->job((int) $edit->id)->status);
        $edited = $this->state($dest['id'], $productId);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['fingerprint'], $edited->last_fingerprint);

        // Unknown and needs_action are never selected by automatic reconciliation.
        $jobsNow = $this->jobCount();
        foreach (['unknown' => 'reconcile_unknown', 'needs_action' => 'reconcile_needs_action'] as $stateName => $title) {
            $wpdb->update($stateTable, [
                'state' => $stateName,
                'last_error' => 'manual review needed',
            ], ['id' => (int) $edited->id], ['%s', '%s'], ['%d']);
            $product = wc_get_product($productId);
            $product->set_name($title . ' ' . wp_generate_password(4, false));
            $product->save();
            $this->enableWooHooks();
            try {
                do_action('wctbp_reconcile');
            } finally {
                $this->disableWooHooks();
            }
            $this->assertSame($jobsNow, $this->jobCount(), $stateName . ' must not be auto-retried by reconciliation');
        }
    }

    public function testLegacyNonPublishRowsArePreservedPausedAndNotAutoDeleted(): void
    {
        global $wpdb;
        $telegram = $this->makeDestination('telegram', ['non_publish_action' => 'delete']);
        $productId = $this->makeProduct(['name' => 'کالای قدیمی غیرمنتشرشده', 'regular_price' => '130000', 'price' => '130000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 711]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $telegram['id'], 'manual', 0, true)));
        $original = $this->state($telegram['id'], $productId);
        $this->assertSame('711', $original->remote_message_id);

        // Simulate a v1.2.x row: message already published, but the product
        // was already draft before the upgrade and product_fingerprint is empty.
        $wpdb->update($wpdb->posts, ['post_status' => 'draft'], ['ID' => $productId], ['%s'], ['%d']);
        clean_post_cache($productId);
        $wpdb->update(
            Plugin::table('product_state'),
            ['product_fingerprint' => '', 'paused' => 0],
            ['id' => (int) $original->id],
            ['%s', '%d'],
            ['%d']
        );
        $jobsBefore = $this->jobCount();
        $requestsBefore = count($this->http->requests);

        $this->enableWooHooks();
        try {
            do_action('wctbp_reconcile');
            do_action('wctbp_reconcile');
        } finally {
            $this->disableWooHooks();
        }

        $preserved = $this->state($telegram['id'], $productId);
        $this->assertSame($jobsBefore, $this->jobCount(), 'legacy non-publish baseline must not queue delete/update');
        $this->assertCount($requestsBefore, $this->http->requests, 'legacy non-publish baseline must not call provider');
        $this->assertSame('published', $preserved->state);
        $this->assertSame('711', $preserved->remote_message_id);
        $this->assertSame(1, (int) $preserved->paused);
        $this->assertNotEmpty((string) $preserved->product_fingerprint);
        $events = array_map(static fn ($event): string => (string) $event->event, Events::recent(30, null, $productId));
        $this->assertContains('reconcile_legacy_status_kept', $events);

        // Restoring such a legacy paused row to publish must not auto-sync or
        // auto-republish either; manual action is required.
        $wpdb->update($wpdb->posts, ['post_status' => 'publish'], ['ID' => $productId], ['%s'], ['%d']);
        clean_post_cache($productId);
        $this->enableWooHooks();
        try {
            do_action('wctbp_reconcile');
        } finally {
            $this->disableWooHooks();
        }
        $restored = $this->state($telegram['id'], $productId);
        $this->assertSame($jobsBefore, $this->jobCount(), 'restored legacy paused row must not auto-sync');
        $this->assertSame('711', $restored->remote_message_id);
        $this->assertSame(1, (int) $restored->paused);
    }

    public function testStatusPolicyDeleteKeepRestoreAndQueuedNonPublishGuard(): void
    {
        global $wpdb;
        $telegram = $this->makeDestination('telegram', ['non_publish_action' => 'delete']);
        $bale = $this->makeDestination('bale', ['non_publish_action' => 'keep']);
        $productId = $this->makeProduct(['name' => 'کالای سیاست وضعیت', 'regular_price' => '120000', 'price' => '120000']);

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 701]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $telegram['id'], 'manual', 0, true)));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 702]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $bale['id'], 'manual', 0, true)));
        $this->assertSame('701', $this->state($telegram['id'], $productId)->remote_message_id);
        $this->assertSame('702', $this->state($bale['id'], $productId)->remote_message_id);

        $product = wc_get_product($productId);
        $product->set_status('draft');
        $product->save();
        Hooks::onTransitionPostStatus('draft', 'publish', get_post($productId));

        $tgState = $this->state($telegram['id'], $productId);
        $baleState = $this->state($bale['id'], $productId);
        $this->assertSame(1, (int) $tgState->paused);
        $this->assertSame('701', $tgState->remote_message_id);
        $this->assertSame('published', $tgState->state);
        $this->assertSame(1, (int) $baleState->paused);
        $this->assertSame('702', $baleState->remote_message_id, 'keep policy must preserve the old message');
        $this->assertSame('published', $baleState->state);

        $unpublishJobs = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('jobs') . " WHERE product_id = %d AND operation = 'unpublish'",
            $productId
        )) ?: [];
        $this->assertCount(1, $unpublishJobs, 'default delete policy must queue cleanup only for that destination');
        $this->assertSame($telegram['id'], (int) $unpublishJobs[0]->destination_id);

        $this->http->when('deleteMessage', HttpMock::ok(true));
        Queue::processJob((int) $unpublishJobs[0]->id);
        $removed = $this->state($telegram['id'], $productId);
        $this->assertSame('unpublished', $removed->state);
        $this->assertSame('', $removed->remote_message_id);
        $this->assertSame(1, (int) $removed->paused);

        // Restoring to publish never auto-republishes (delete and keep).
        $product = wc_get_product($productId);
        $product->set_status('publish');
        $product->save();
        Hooks::onTransitionPostStatus('publish', 'draft', get_post($productId));
        $jobsBefore = $this->jobCount();
        Hooks::onUpdateProduct($productId);
        $this->assertSame($jobsBefore, $this->jobCount(), 'restored product must not auto-republish');
        $this->assertSame('702', $this->state($bale['id'], $productId)->remote_message_id);
        $this->assertSame('', $this->state($telegram['id'], $productId)->remote_message_id);
        $events = array_map(static fn ($event): string => (string) $event->event, Events::recent(30, null, $productId));
        $this->assertContains('product_restored', $events);

        // Explicit sync/resync still rejects non-publish products early.
        $draftId = $this->makeProduct(['name' => 'کالای پیش‌نویس', 'status' => 'draft']);
        $sync = Publisher::sync($draftId, 0, $telegram['id'], 'manual', 0, true);
        $this->assertFalse($sync['ok'] ?? true);
        $this->assertStringContainsString('فقط محصول', (string) ($sync['error'] ?? ''));
        $resync = Publisher::resync($draftId, 0, $telegram['id']);
        $this->assertFalse($resync['ok'] ?? true);
        $this->assertStringContainsString('فقط محصول', (string) ($resync['error'] ?? ''));

        // A publish job queued while the product was published must not send
        // after the product left publish status.
        $queuedProduct = $this->makeProduct(['name' => 'کالای صف پیش‌نویس‌شده']);
        $queuedJob = $this->assertQueued(Publisher::sync($queuedProduct, 0, $telegram['id'], 'manual', 0, true));
        $this->assertSame('pending', $this->state($telegram['id'], $queuedProduct)->state);
        $queued = wc_get_product($queuedProduct);
        $queued->set_status('draft');
        $queued->save();
        $requestsBefore = count($this->http->requests);
        Queue::processJob($queuedJob);
        $guarded = $this->job($queuedJob);
        $this->assertSame('success', $guarded->status);
        $this->assertSame('skipped_non_publish', $guarded->result_code);
        $this->assertSame($requestsBefore, count($this->http->requests), 'non-publish job must not call the provider API');
        $guardedState = $this->state($telegram['id'], $queuedProduct);
        $this->assertSame('unpublished', $guardedState->state);
        $this->assertSame(1, (int) $guardedState->paused);
        $this->assertSame('', $guardedState->remote_message_id);

        // Trash hook applies the same destination policy.
        $trashProduct = $this->makeProduct(['name' => 'کالای حذف‌شده']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 703]));
        Queue::processJob($this->assertQueued(Publisher::sync($trashProduct, 0, $telegram['id'], 'manual', 0, true)));
        Hooks::onTrashPost($trashProduct);
        $trashState = $this->state($telegram['id'], $trashProduct);
        $this->assertSame(1, (int) $trashState->paused);
        $trashJob = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('jobs') . " WHERE product_id = %d AND destination_id = %d AND operation = 'unpublish' ORDER BY id DESC LIMIT 1",
            $trashProduct,
            $telegram['id']
        ));
        $this->assertNotNull($trashJob);
    }

    public function testScheduledSaleHooksStartEndWithRealWooCommerceCallbacksAndNoDuplicates(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct([
            'name' => 'کالای فروش زمان‌بندی‌شده',
            'regular_price' => '500000',
            'price' => '500000',
            'stock_status' => 'instock',
        ]);

        // Future schedule is persisted and real WooCommerce/AS events are scheduled.
        $product = wc_get_product($productId);
        $product->set_sale_price('400000');
        $product->set_date_on_sale_from(time() + 3600);
        $product->set_date_on_sale_to(time() + 7200);
        $product->save();
        if (function_exists('as_has_scheduled_action')) {
            $this->assertTrue(as_has_scheduled_action('wc_product_start_scheduled_sale', ['product_id' => $productId], 'woocommerce-sales'));
            $this->assertTrue(as_has_scheduled_action('wc_product_end_scheduled_sale', ['product_id' => $productId], 'woocommerce-sales'));
        }

        $initial = Publisher::render($productId, 0, $dest['id']);
        $this->assertTrue($initial['ok'] ?? false);
        $this->assertStringContainsString('500,000', (string) $initial['text']);
        $this->assertStringNotContainsString('400,000', (string) $initial['text']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 801]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $this->assertSame(1, $this->http->count('sendMessage'));
        $publishedState = $this->state($dest['id'], $productId);
        $this->assertSame('801', $publishedState->remote_message_id);

        // Sale became due: make the stored active price the regular price so
        // WooCommerce's real scheduled-sale handler has to apply the discount.
        $product = wc_get_product($productId);
        $product->set_date_on_sale_from(time() - 120);
        $product->set_date_on_sale_to(time() + 3600);
        $product->save();
        update_post_meta($productId, '_price', '500000');
        $jobsBeforeStart = $this->jobCount();

        $this->enableWooHooks();
        try {
            do_action('wc_product_start_scheduled_sale', $productId);
        } finally {
            $this->disableWooHooks();
        }
        $afterStart = wc_get_product($productId);
        $this->assertSame('400000', (string) $afterStart->get_price('edit'), 'WooCommerce callback must apply scheduled sale price');
        $this->assertSame($jobsBeforeStart + 1, $this->jobCount(), 'sale start must queue exactly one edit (no duplicate from save + hook)');
        $startJob = $this->latestJob($dest['id'], $productId);
        $this->assertSame('edit', $startJob->operation);
        $this->assertSame('pending', $startJob->status);

        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 801]));
        Queue::processJob((int) $startJob->id);
        $startRow = $this->job((int) $startJob->id);
        $this->assertSame('success', $startRow->status);
        $this->assertSame('ok', $startRow->result_code);
        $editReq = $this->http->calls('editMessageText')[0]['body'];
        $this->assertSame('801', $editReq['message_id']);
        $this->assertStringContainsString('400,000', (string) $editReq['text']);
        $this->assertSame(1, $this->http->count('sendMessage'), 'sale start must edit the existing message, never send a new one');
        $afterStartState = $this->state($dest['id'], $productId);
        $this->assertSame('801', $afterStartState->remote_message_id);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['fingerprint'], $afterStartState->last_fingerprint);

        // Re-firing the same scheduled hook creates no duplicate edit.
        $jobsAfterStart = $this->jobCount();
        $this->enableWooHooks();
        try {
            do_action('wc_product_start_scheduled_sale', $productId);
        } finally {
            $this->disableWooHooks();
        }
        $this->assertSame($jobsAfterStart, $this->jobCount(), 'repeated sale-start hook must not duplicate');
        $this->assertSame(1, $this->http->count('editMessageText'));

        // Sale ended: ensure stored price is still the sale price before the
        // real WooCommerce end handler runs.
        $product = wc_get_product($productId);
        $product->set_date_on_sale_from(time() - 7200);
        $product->set_date_on_sale_to(time() - 60);
        $product->save();
        update_post_meta($productId, '_price', '400000');
        $this->enableWooHooks();
        try {
            do_action('wc_product_end_scheduled_sale', $productId);
        } finally {
            $this->disableWooHooks();
        }
        $afterEnd = wc_get_product($productId);
        $this->assertSame('500000', (string) $afterEnd->get_price('edit'), 'WooCommerce callback must restore regular price');
        $this->assertSame($jobsAfterStart + 1, $this->jobCount(), 'sale end must queue exactly one edit without duplicates');
        $endJob = $this->latestJob($dest['id'], $productId);
        $this->assertSame('edit', $endJob->operation);
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 801]));
        Queue::processJob((int) $endJob->id);
        $endRow = $this->job((int) $endJob->id);
        $this->assertSame('success', $endRow->status);
        $endReq = $this->http->calls('editMessageText')[1]['body'];
        $this->assertSame('801', $endReq['message_id']);
        $this->assertStringContainsString('500,000', (string) $endReq['text']);
        $this->assertStringNotContainsString('400,000', (string) $endReq['text']);
        $this->assertSame(1, $this->http->count('sendMessage'), 'sale end must not send a new message');
        $afterEndState = $this->state($dest['id'], $productId);
        $this->assertSame('801', $afterEndState->remote_message_id);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['fingerprint'], $afterEndState->last_fingerprint);
        $this->assertSame($jobsAfterStart + 1, $this->jobCount(), 'repeated sale-end hook must not duplicate');

        // Daily WooCommerce safety net also runs without creating jobs when synced.
        $this->enableWooHooks();
        try {
            do_action('woocommerce_scheduled_sales');
            do_action('wctbp_reconcile');
        } finally {
            $this->disableWooHooks();
        }
        $this->assertSame($jobsAfterStart + 1, $this->jobCount());
        $this->assertSame(1, $this->http->count('sendMessage'));
    }

    public function testTelegramEditMediaUsesMultipartAndRejectedEditPreservesMessage(): void
    {
        $dest = $this->makeDestination('telegram');
        $firstImage = $this->realAttachment();
        $productId = $this->makeProduct([
            'name' => 'کالای ویرایش رسانه',
            'regular_price' => '88000',
            'price' => '88000',
            'image_id' => $firstImage,
        ]);
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 611]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $initialRequest = $this->http->calls('sendPhoto')[0];
        $this->assertTrue($initialRequest['multipart']);
        $this->assertArrayHasKey('photo', $initialRequest['files']);
        $this->assertSame('image/png', $initialRequest['files']['photo']['mime']);
        $initialState = $this->state($dest['id'], $productId);
        $this->assertSame('photo', $initialState->remote_kind);
        $this->assertSame('611', $initialState->remote_message_id);

        $secondImage = $this->realAttachment();
        $product = wc_get_product($productId);
        $product->set_image_id($secondImage);
        $product->save();
        $this->http->reset();
        $this->http->when('editMessageMedia', HttpMock::ok(['message_id' => 611]));
        $queued = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $jobId = $this->assertQueued($queued);
        $this->assertSame('edit', $queued['operation']);
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('success', $job->status);
        $this->assertSame('edited_media', $job->result_code);
        $this->assertSame(0, $this->http->count('sendPhoto'));
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $editRequest = $this->http->calls('editMessageMedia')[0];
        $this->assertTrue($editRequest['multipart'], 'local photo edit must upload bytes as multipart');
        $this->assertArrayHasKey('photo', $editRequest['files']);
        $this->assertSame('attach://photo', json_decode((string) $editRequest['body']['media'], true)['media'] ?? '');
        $this->assertSame('611', $editRequest['body']['message_id']);
        $this->assertSame($dest['chat_id'], $editRequest['body']['chat_id']);
        $media = json_decode((string) $editRequest['body']['media'], true);
        $this->assertSame('photo', $media['type'] ?? '');
        $this->assertSame('HTML', $media['parse_mode'] ?? '');
        $this->assertStringContainsString('کالای ویرایش رسانه', (string) ($media['caption'] ?? ''));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('611', $state->remote_message_id);

        // Definitive editMessageMedia rejection preserves the old photo and
        // requires manual action; nothing new is sent or deleted.
        $thirdImage = $this->realAttachment();
        $product = wc_get_product($productId);
        $product->set_image_id($thirdImage);
        $product->save();
        $this->http->reset();
        $this->http->when('editMessageMedia', HttpMock::apiError(400, "Bad Request: message can't be edited", 400));
        $rejected = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $rejectedJobId = $this->assertQueued($rejected);
        $this->assertSame('edit', $rejected['operation']);
        Queue::processJob($rejectedJobId);
        $rejectedJob = $this->job($rejectedJobId);
        $this->assertSame('needs_review', $rejectedJob->status);
        $this->assertSame('http_400', $rejectedJob->result_code);
        $this->assertSame(0, $this->http->count('sendPhoto'));
        $this->assertSame(0, $this->http->count('sendMessage'));
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $needsAction = $this->state($dest['id'], $productId);
        $this->assertSame('needs_action', $needsAction->state);
        $this->assertSame('611', $needsAction->remote_message_id);
        $this->assertSame('photo', $needsAction->remote_kind);
        $this->assertSame('media_edit_rejected', $needsAction->needs_action_reason);
        $this->assertStringContainsString("can't be edited", (string) $needsAction->last_error);
        $this->assertSame(64, strlen((string) $needsAction->last_fingerprint));
        $auto = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, false);
        $this->assertTrue($auto['skipped'] ?? false);
        $this->assertSame('needs_action', $auto['reason'] ?? '');
    }

    public function testInvalidFeaturedImageReplacementNeedsActionWithoutDuplicateOrSend(): void
    {
        $dest = $this->makeDestination('telegram');
        $validImage = $this->realAttachment();
        $productId = $this->makeProduct([
            'name' => 'کالای عکس نامعتبر',
            'regular_price' => '66000',
            'price' => '66000',
            'image_id' => $validImage,
        ]);
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 612]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $this->http->reset();

        // Corrupt content in a JPEG attachment must be rejected; render falls
        // back to text with a warning instead of uploading or bypassing via URL.
        $corrupt = $this->realAttachment('image/jpeg', 'jpg', 'not-a-real-jpeg');
        $product = wc_get_product($productId);
        $product->set_image_id($corrupt);
        $product->save();
        $render = Publisher::render($productId, 0, $dest['id']);
        $this->assertTrue($render['ok'] ?? false);
        $this->assertSame('text', $render['mode']);
        $this->assertNotEmpty($render['warnings'] ?? []);

        $queued = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $jobId = $this->assertQueued($queued);
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('needs_review', $job->status);
        $this->assertSame('media_change_unsupported', $job->result_code);
        $this->assertSame(0, count($this->http->requests), 'no send/delete/edit HTTP call may happen on unsupported media change without policy');
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('needs_action', $state->state);
        $this->assertSame('612', $state->remote_message_id);
        $this->assertSame('photo', $state->remote_kind);
        $this->assertSame('media_change_requires_republish', $state->needs_action_reason);
    }

    public function testTemplateChangeRequiresConfirmationAndLargeImpactUsesTask(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $template = Templates::save([
            'name' => 'قالب گروهی ۱.۳',
            'provider' => 'telegram',
            'body' => "🔥 {title}\n💳 {price}\n🔗 {link}",
            'is_active' => true,
        ]);
        $this->assertTrue($template['ok'] ?? false);
        $templateId = (int) $template['id'];
        $this->updateDestination($dest, ['default_template_id' => $templateId]);

        $product1 = $this->makeProduct(['name' => 'کالای قالب اول', 'regular_price' => '111000', 'price' => '111000']);
        $product2 = $this->makeProduct(['name' => 'کالای قالب دوم', 'regular_price' => '222000', 'price' => '222000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 901]));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 902]));
        Queue::processJob($this->assertQueued(Publisher::sync($product1, 0, $dest['id'], 'manual', $templateId, true)));
        Queue::processJob($this->assertQueued(Publisher::sync($product2, 0, $dest['id'], 'manual', $templateId, true)));
        $this->assertSame('901', $this->state($dest['id'], $product1)->remote_message_id);
        $this->assertSame('902', $this->state($dest['id'], $product2)->remote_message_id);

        $jobsBefore = $this->jobCount();
        $newBody = "🔥 {title}\n💳 {price} — تخفیف ویژه\n🔗 {link}";
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_template'),
            'id' => (string) $templateId,
            'name' => 'قالب گروهی ۱.۳',
            'provider' => 'telegram',
            'body' => $newBody,
            'is_active' => '1',
        ];
        $saveUrl = $this->captureRedirect(static function (): void {
            Admin_Templates::handleSave();
        });
        $this->assertStringContainsString('page=wctbp-templates', $saveUrl);
        $this->assertStringContainsString('template_review=1', $saveUrl);
        $this->assertSame($jobsBefore, $this->jobCount(), 'saving a template must not queue jobs before confirmation');
        $review = get_transient('wctbp_template_review_' . $admin);
        $this->assertIsArray($review);
        $this->assertSame($templateId, (int) ($review['template_id'] ?? 0));
        $this->assertSame(2, (int) ($review['affected'] ?? 0));
        $this->assertCount(2, (array) ($review['needs'] ?? []));
        $this->assertNotEmpty((string) ($review['token'] ?? ''));

        // Review screen renders the affected action without leaking anything.
        $_GET = ['page' => 'wctbp-templates', 'template_review' => '1'];
        $reviewHtml = $this->capture(static function (): void {
            Admin_Templates::render();
        });
        $this->assertStringContainsString('template-review', $reviewHtml);
        $this->assertStringContainsString('2', $reviewHtml);
        $_GET = [];

        // Forged confirmation token is rejected without queueing or losing review.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_apply_template_update'),
            'wctbp_template_token' => 'forged-token',
        ];
        $forgedUrl = $this->captureRedirect(static function (): void {
            Admin_Templates::handleApplyTemplateUpdate();
        });
        $this->assertStringContainsString('page=wctbp-templates', $forgedUrl);
        $this->assertSame($jobsBefore, $this->jobCount());
        $this->assertIsArray(get_transient('wctbp_template_review_' . $admin));

        // Confirmed update queues one edit per affected message, never publish.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_apply_template_update'),
            'wctbp_template_token' => (string) $review['token'],
        ];
        $confirmUrl = $this->captureRedirect(static function (): void {
            Admin_Templates::handleApplyTemplateUpdate();
        });
        $this->assertStringContainsString('template_results=1', $confirmUrl);
        $this->assertSame($jobsBefore + 2, $this->jobCount());
        $results = get_transient('wctbp_template_results_' . $admin);
        $this->assertIsArray($results);
        $this->assertSame(2, (int) ($results['counts']['queued'] ?? 0));
        $this->assertSame(0, (int) ($results['counts']['failed'] ?? 0));
        $this->assertCount(2, (array) ($results['results'] ?? []));
        $this->assertFalse(get_transient('wctbp_template_review_' . $admin));

        $this->http->reset();
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 901]));
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 902]));
        $jobs = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND operation = %s ORDER BY id DESC LIMIT 2',
            $dest['id'],
            'edit'
        )) ?: [];
        $this->assertCount(2, $jobs);
        foreach ($jobs as $jobRow) {
            $this->assertSame('pending', $jobRow->status);
            Queue::processJob((int) $jobRow->id);
            $this->assertSame('success', $this->job((int) $jobRow->id)->status);
        }
        $this->assertSame(0, $this->http->count('sendMessage'));
        $this->assertSame(2, $this->http->count('editMessageText'));
        foreach ($this->http->calls('editMessageText') as $call) {
            $this->assertStringContainsString('تخفیف ویژه', (string) ($call['body']['text'] ?? ''));
        }
        $this->assertSame('901', $this->state($dest['id'], $product1)->remote_message_id);
        $this->assertSame('902', $this->state($dest['id'], $product2)->remote_message_id);

        // Grow to 21 affected published messages and edit again: the confirmed
        // update must be split into a durable background bulk task.
        for ($i = 0; $i < 19; $i++) {
            $extraId = $this->makeProduct([
                'name' => 'کالای گروهی قالب ' . $i,
                'regular_price' => (string) (300000 + $i * 1000),
                'price' => (string) (300000 + $i * 1000),
            ]);
            $render = Publisher::render($extraId, 0, $dest['id']);
            $this->assertTrue($render['ok'] ?? false);
            States::upsert($dest['id'], $extraId, 0, [
                'state' => 'published',
                'remote_message_id' => (string) (1000 + $i),
                'remote_kind' => 'text',
                'remote_media_identity' => 'text',
                'last_fingerprint' => (string) $render['fingerprint'],
                'product_fingerprint' => (string) $render['product_fingerprint'],
            ]);
        }
        $jobsBeforeLarge = $this->jobCount();
        $tasksBefore = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('tasks'));
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_template'),
            'id' => (string) $templateId,
            'name' => 'قالب گروهی ۱.۳',
            'provider' => 'telegram',
            'body' => "🔥 {title}\n💳 {price} — ویرایش سوم\n🔗 {link}",
            'is_active' => '1',
        ];
        $largeSaveUrl = $this->captureRedirect(static function (): void {
            Admin_Templates::handleSave();
        });
        $this->assertStringContainsString('template_review=1', $largeSaveUrl);
        $largeReview = get_transient('wctbp_template_review_' . $admin);
        $this->assertIsArray($largeReview);
        $this->assertSame(21, (int) ($largeReview['affected'] ?? 0));
        $this->assertCount(21, (array) ($largeReview['needs'] ?? []));
        $this->assertSame($jobsBeforeLarge, $this->jobCount());

        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_apply_template_update'),
            'wctbp_template_token' => (string) $largeReview['token'],
        ];
        $largeConfirmUrl = $this->captureRedirect(static function (): void {
            Admin_Templates::handleApplyTemplateUpdate();
        });
        $this->assertStringContainsString('page=wctbp-templates', $largeConfirmUrl);
        $this->assertSame($jobsBeforeLarge, $this->jobCount(), '>20 updates wait in a durable task, not immediate jobs');
        $this->assertSame($tasksBefore + 1, (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('tasks')));
        $task = $wpdb->get_row('SELECT * FROM ' . Plugin::table('tasks') . ' ORDER BY id DESC LIMIT 1');
        $this->assertNotNull($task);
        $this->assertSame('bulk', $task->type);
        $this->assertSame('pending', $task->status);
        $this->assertSame(21, (int) $task->total);
        $payload = json_decode((string) $task->payload_json, true);
        $this->assertCount(21, (array) ($payload['pairs'] ?? []));
        $this->assertSame([$dest['id']], array_map('intval', (array) ($payload['destination_ids'] ?? [])));
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('success', $notice['type'] ?? '');
        $this->assertStringContainsString('پس‌زمینه', (string) ($notice['message'] ?? ''));
        $this->clearPost();
    }

    public function testBulkSummaryPerDestinationResultsAndOver20Task(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $pA = $this->makeProduct(['name' => 'کالای گروهی الف']);
        $pB = $this->makeProduct(['name' => 'کالای گروهی ب']);
        $pC = $this->makeProduct(['name' => 'کالای گروهی ج']);
        $pD = $this->makeProduct(['name' => 'کالای گروهی پیش‌نویس', 'status' => 'draft']);

        $renderB = Publisher::render($pB, 0, $telegram['id']);
        $this->assertTrue($renderB['ok'] ?? false);
        States::upsert($telegram['id'], $pB, 0, [
            'state' => 'published',
            'remote_message_id' => '111',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
            'last_fingerprint' => (string) $renderB['fingerprint'],
        ]);
        States::upsert($telegram['id'], $pC, 0, [
            'state' => 'needs_action',
            'remote_message_id' => '222',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
            'last_error' => 'manual review',
            'needs_action_reason' => 'edit_rejected',
        ]);

        $pairs = [$pA . ':0', $pB . ':0', $pC . ':0', $pD . ':0'];
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'template_id' => '0',
            'bulk_pairs' => $pairs,
            'destination_ids' => [(string) $telegram['id'], (string) $bale['id']],
        ];
        $jobsBefore = $this->jobCount();
        $step1 = $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $this->assertStringContainsString('bulk_review=1', $step1);
        $this->assertSame($jobsBefore, $this->jobCount());
        $review = get_transient('wctbp_bulk_review_' . $admin);
        $this->assertIsArray($review);
        $summary = (array) ($review['summary'] ?? []);
        $this->assertSame(8, (int) ($summary['total'] ?? 0));
        $this->assertSame(4, (int) ($summary['pairs'] ?? 0));
        $this->assertSame(2, (int) ($summary['destination_count'] ?? 0));
        $tgSummary = (array) ($summary['per_destination'][$telegram['id']] ?? []);
        $this->assertSame(2, (int) ($tgSummary['eligible'] ?? -1));
        $this->assertSame(1, (int) ($tgSummary['eligible_unpublished'] ?? -1));
        $this->assertSame(1, (int) ($tgSummary['already_published'] ?? -1));
        $this->assertSame(2, (int) ($tgSummary['blocked'] ?? -1));
        $baleSummary = (array) ($summary['per_destination'][$bale['id']] ?? []);
        $this->assertSame(3, (int) ($baleSummary['eligible'] ?? -1));
        $this->assertSame(3, (int) ($baleSummary['eligible_unpublished'] ?? -1));
        $this->assertSame(0, (int) ($baleSummary['already_published'] ?? -1));
        $this->assertSame(1, (int) ($baleSummary['blocked'] ?? -1));

        // Confirmation uses only the server-stored selection even if the
        // client sends altered pairs.
        $confirmUrl = $this->confirmBulkReview(['bulk_pairs' => [$pD . ':0']]);
        $this->assertStringContainsString('bulk_results=1', $confirmUrl);
        $results = get_transient('wctbp_bulk_results_' . $admin);
        $this->assertIsArray($results);
        $this->assertCount(8, (array) ($results['results'] ?? []));
        $this->assertSame(5, (int) ($results['counts']['queued'] ?? 0));
        $this->assertSame(1, (int) ($results['counts']['skipped'] ?? 0));
        $this->assertSame(2, (int) ($results['counts']['failed'] ?? 0));
        $this->assertSame(5, $this->jobCount() - $jobsBefore);
        $byPair = [];
        foreach ((array) $results['results'] as $row) {
            $byPair[(int) $row['product_id'] . ':' . (int) $row['destination_id']] = $row;
        }
        $this->assertSame('queued', $byPair[$pA . ':' . $telegram['id']]['status'] ?? '');
        $this->assertSame('queued', $byPair[$pA . ':' . $bale['id']]['status'] ?? '');
        $this->assertSame('queued', $byPair[$pB . ':' . $bale['id']]['status'] ?? '');
        $this->assertSame('skipped', $byPair[$pB . ':' . $telegram['id']]['status'] ?? '');
        $this->assertSame('queued', $byPair[$pC . ':' . $telegram['id']]['status'] ?? '');
        $this->assertSame('queued', $byPair[$pC . ':' . $bale['id']]['status'] ?? '');
        $this->assertSame('failed', $byPair[$pD . ':' . $telegram['id']]['status'] ?? '');
        $this->assertSame('failed', $byPair[$pD . ':' . $bale['id']]['status'] ?? '');
        $this->assertStringContainsString('فقط محصول', (string) ($byPair[$pD . ':' . $telegram['id']]['message'] ?? ''));
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE product_id = %d',
            $pD
        )));
        // Results render distinct destination labels.
        $_GET = ['page' => 'wctbp-products', 'bulk_results' => '1'];
        $resultsHtml = $this->capture(static function (): void {
            Admin_Products::render();
        });
        $this->assertStringContainsString('wctbp-bulk-results', $resultsHtml);
        $this->assertStringContainsString('کالای گروهی الف', $resultsHtml);
        $_GET = [];

        // 11 pairs x 2 destinations = 22 > 20 becomes a durable bulk task.
        $manyPairs = [];
        for ($i = 0; $i < 11; $i++) {
            $pid = $this->makeProduct(['name' => 'کالای گروهی بزرگ ' . $i]);
            $manyPairs[] = $pid . ':0';
        }
        $jobsBeforeLarge = $this->jobCount();
        $tasksBefore = (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('tasks'));
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'template_id' => '0',
            'bulk_pairs' => $manyPairs,
            'destination_ids' => [(string) $telegram['id'], (string) $bale['id']],
        ];
        $largeStep1 = $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $this->assertStringContainsString('bulk_review=1', $largeStep1);
        $largeReview = get_transient('wctbp_bulk_review_' . $admin);
        $this->assertIsArray($largeReview);
        $this->assertSame(22, (int) ($largeReview['summary']['total'] ?? 0));
        $this->assertSame($jobsBeforeLarge, $this->jobCount());
        $largeConfirm = $this->confirmBulkReview();
        $this->assertStringContainsString('page=wctbp-products', $largeConfirm);
        $this->assertSame($jobsBeforeLarge, $this->jobCount(), 'large bulk waits in task, not immediate jobs');
        $this->assertSame($tasksBefore + 1, (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . Plugin::table('tasks')));
        $task = $wpdb->get_row('SELECT * FROM ' . Plugin::table('tasks') . ' ORDER BY id DESC LIMIT 1');
        $this->assertNotNull($task);
        $this->assertSame('bulk', $task->type);
        $this->assertSame('pending', $task->status);
        $this->assertSame(22, (int) $task->total);
        $payload = json_decode((string) $task->payload_json, true);
        $this->assertCount(11, (array) ($payload['pairs'] ?? []));
        $this->assertSame([$telegram['id'], $bale['id']], array_map('intval', (array) ($payload['destination_ids'] ?? [])));
        $this->clearPost();
    }

    public function testNeedsReviewManualRetryRequiresConfirmationAndUsesSafeSync(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای نیازمند بررسی', 'regular_price' => '77000', 'price' => '77000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 601]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $product = wc_get_product($productId);
        $product->set_name('کالای نیازمند بررسی ویرایش‌شده');
        $product->save();
        $this->http->reset();
        $this->http->when('editMessageText', HttpMock::apiError(400, "Bad Request: message can't be edited", 400));
        $editJobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        Queue::processJob($editJobId);
        $editJob = $this->job($editJobId);
        $this->assertSame('needs_review', $editJob->status);
        $this->assertSame('http_400', $editJob->result_code);
        $this->assertMatchesRegularExpression('/^op_[0-9a-f]{32}$/', (string) $editJob->operation_id);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('needs_action', $state->state);
        $this->assertSame('601', $state->remote_message_id);
        $this->assertSame('edit_rejected', $state->needs_action_reason);
        $this->assertStringContainsString("can't be edited", (string) $state->last_error);

        // Without explicit confirmation the retry is refused.
        $jobsBefore = $this->jobCount();
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_retry_job'),
            'job_id' => (string) $editJobId,
        ];
        $refusedUrl = $this->captureRedirect(static function (): void {
            Admin_Queue::handleRetryJob();
        });
        $this->assertStringContainsString('page=wctbp-queue', $refusedUrl);
        $this->assertSame($jobsBefore, $this->jobCount());
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('error', $notice['type'] ?? '');
        $this->assertStringContainsString('تأیید', (string) ($notice['message'] ?? ''));

        // Confirmed manual retry queues safe sync (not resync): existing
        // message is edited in place and never duplicated.
        $_POST['confirm_manual_retry'] = '1';
        $retryUrl = $this->captureRedirect(static function (): void {
            Admin_Queue::handleRetryJob();
        });
        $this->assertStringContainsString('page=wctbp-queue', $retryUrl);
        $this->assertSame($jobsBefore + 1, $this->jobCount());
        $newJob = $this->latestJob($dest['id'], $productId);
        $this->assertNotNull($newJob);
        $this->assertSame('edit', $newJob->operation);
        $this->assertSame('pending', $newJob->status);
        $this->assertSame('manual_review_retry', json_decode((string) $newJob->snapshot_json, true)['reason'] ?? '');
        $this->assertMatchesRegularExpression('/^op_[0-9a-f]{32}$/', (string) $newJob->operation_id);
        $this->assertNotSame($editJob->operation_id, $newJob->operation_id);
        $this->assertSame('needs_action', $this->state($dest['id'], $productId)->state);

        $this->http->reset();
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 601]));
        Queue::processJob((int) $newJob->id);
        $retried = $this->job((int) $newJob->id);
        $this->assertSame('success', $retried->status);
        $this->assertSame('ok', $retried->result_code);
        $this->assertSame(0, $this->http->count('sendMessage'));
        $done = $this->state($dest['id'], $productId);
        $this->assertSame('published', $done->state);
        $this->assertSame('601', $done->remote_message_id);
        $this->assertSame('', (string) $done->needs_action_reason);
        $this->assertNull($done->last_error);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['fingerprint'], $done->last_fingerprint);
        $this->assertSame('needs_review', $this->job($editJobId)->status, 'old needs_review job stays for audit');
        $this->clearPost();
    }

    public function testDashboardStatsDrilldownFiltersAndSummaryStayConsistent(): void
    {
        global $wpdb;
        $admin = $this->makeAdminUser();
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');

        $products = [];
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'] as $key) {
            $products[$key] = $this->makeProduct(['name' => 'کالای داشبورد ' . $key]);
        }
        $tg = $telegram['id'];
        $bl = $bale['id'];
        States::upsert($tg, $products['A'], 0, ['state' => 'published', 'remote_message_id' => '111', 'remote_kind' => 'text', 'remote_media_identity' => 'text']);
        States::upsert($tg, $products['B'], 0, ['state' => 'unknown', 'remote_message_id' => '112', 'remote_kind' => 'text', 'remote_media_identity' => 'text', 'last_error' => 'timeout']);
        States::upsert($bl, $products['C'], 0, ['state' => 'published', 'remote_message_id' => '113', 'remote_kind' => 'text', 'remote_media_identity' => 'text']);
        States::upsert($tg, $products['D'], 0, ['state' => 'published', 'remote_message_id' => '', 'remote_kind' => '', 'remote_media_identity' => '']);
        States::upsert($tg, $products['E'], 0, ['state' => 'needs_action', 'remote_message_id' => '114', 'remote_kind' => 'text', 'remote_media_identity' => 'text', 'last_error' => 'media', 'needs_action_reason' => 'edit_rejected']);
        States::upsert($tg, $products['F'], 0, ['state' => 'unpublished', 'remote_message_id' => '']);
        States::upsert($bl, $products['G'], 0, ['state' => 'failed', 'remote_message_id' => '', 'last_error' => 'boom']);
        States::upsert($bl, $products['H'], 0, ['state' => 'pending', 'remote_message_id' => '']);
        // Orphan state row whose destination row does not exist must never be counted.
        States::upsert(999999, $products['I'], 0, ['state' => 'published', 'remote_message_id' => '999', 'remote_kind' => 'text', 'remote_media_identity' => 'text']);

        $stats = States::statsByProvider();
        $this->assertSame(
            ['published' => 1, 'unpublished' => 1, 'needs_sync' => 3, 'error' => 2, 'needs_action' => 1, 'total' => 5],
            $stats['telegram'] ?? null
        );
        $this->assertSame(
            ['published' => 1, 'unpublished' => 0, 'needs_sync' => 2, 'error' => 1, 'needs_action' => 0, 'total' => 3],
            $stats['bale'] ?? null
        );
        $summary = States::summary();
        $this->assertSame(8, (int) $summary['unique_products']);
        $this->assertSame(2, (int) $summary['total_publications']);
        $this->assertSame(1, (int) $summary['needs_action']);
        $this->assertSame(1, (int) $summary['pending']);

        $ids = static fn (array $rows): array => array_map(static fn ($row): int => (int) $row->product_id, $rows);
        $sortIds = static function (array $rows): array {
            $out = array_map(static fn ($row): int => (int) $row->product_id, $rows);
            sort($out);
            return $out;
        };
        $this->assertSame([$products['A']], $ids(States::queryForAdmin(['provider' => 'telegram', 'state' => 'published'])));
        $this->assertSame([$products['F']], $ids(States::queryForAdmin(['provider' => 'telegram', 'state' => 'unpublished'])));
        $this->assertSame([$products['C']], $ids(States::queryForAdmin(['provider' => 'bale', 'state' => 'published'])));
        $this->assertSame([$products['E']], $ids(States::queryForAdmin(['state' => 'needs_action'])));
        $expectedTgSync = [$products['B'], $products['D'], $products['E']];
        $expectedTgError = [$products['B'], $products['E']];
        sort($expectedTgSync);
        sort($expectedTgError);
        $this->assertSame($expectedTgSync, $sortIds(States::queryForAdmin(['provider' => 'telegram', 'needs_sync' => 1])));
        $this->assertSame($expectedTgError, $sortIds(States::queryForAdmin(['provider' => 'telegram', 'error' => 1])));
        $expectedBaleSync = [$products['G'], $products['H']];
        sort($expectedBaleSync);
        $this->assertSame($expectedBaleSync, $sortIds(States::queryForAdmin(['provider' => 'bale', 'needs_sync' => 1])));
        $this->assertSame([], States::queryForAdmin(['provider' => 'telegram', 'state' => 'pending']));
        $this->assertSame([], States::queryForAdmin(['provider' => 'bale', 'state' => 'needs_action']));
        // Orphan destination row is excluded from every dashboard list.
        $this->assertSame([], States::queryForAdmin(['state' => 'published', 'provider' => 'bale', 'error' => 1]));
        foreach (States::queryForAdmin([], 500) as $row) {
            $this->assertNotSame($products['I'], (int) $row->product_id);
        }
        $pairs = States::managedPairs(200);
        $this->assertCount(8, $pairs);
        $pairIds = array_map(static fn (array $pair): int => (int) $pair['product_id'], $pairs);
        $this->assertNotContains($products['I'], $pairIds);
        foreach (['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H'] as $key) {
            $this->assertContains($products[$key], $pairIds);
        }

        $dashboard = $this->capture(static function (): void {
            Admin::renderDashboard();
        });
        $decodedDashboard = html_entity_decode($dashboard, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $this->assertStringContainsString('آمار مستقل تلگرام و بله', $dashboard);
        $this->assertStringContainsString('data-provider="telegram"', $dashboard);
        $this->assertStringContainsString('data-provider="bale"', $dashboard);
        $this->assertStringContainsString('provider=telegram&state=published', $decodedDashboard);
        $this->assertStringContainsString('provider=bale&state=published', $decodedDashboard);
        $this->assertStringContainsString('provider=telegram&needs_sync=1', $decodedDashboard);
        $this->assertStringContainsString('provider=telegram&error=1', $decodedDashboard);
        $this->assertStringContainsString('state=needs_action', $decodedDashboard);
        $this->assertStringContainsString('managed=1', $decodedDashboard);
        $this->assertMatchesRegularExpression('/data-provider="telegram".*?data-stat="published".*?<strong class="wctbp-stat-value">1<\/strong>/s', $dashboard);
        $this->assertMatchesRegularExpression('/data-provider="bale".*?data-stat="needs_sync".*?<strong class="wctbp-stat-value">2<\/strong>/s', $dashboard);

        $drill = function (array $get) use ($admin): string {
            wp_set_current_user($admin);
            $_GET = ['page' => 'wctbp-products'] + $get;
            $html = $this->capture(static function (): void {
                Admin_Products::render();
            });
            $_GET = [];
            $this->assertMatchesRegularExpression('/<section class="wctbp-panel wctbp-drilldown"[^>]*>(.*?)<\/section>/s', $html);
            preg_match('/<section class="wctbp-panel wctbp-drilldown"[^>]*>(.*?)<\/section>/s', $html, $matches);
            return (string) ($matches[1] ?? '');
        };
        $syncSection = $drill(['provider' => 'telegram', 'needs_sync' => '1']);
        $this->assertStringContainsString('نیازمند همگام‌سازی', $syncSection);
        $this->assertStringContainsString('کالای داشبورد B', $syncSection);
        $this->assertStringContainsString('کالای داشبورد D', $syncSection);
        $this->assertStringContainsString('کالای داشبورد E', $syncSection);
        $this->assertStringNotContainsString('کالای داشبورد A', $syncSection);
        $this->assertSame(4, substr_count($syncSection, '<tr>'));
        $errorSection = $drill(['provider' => 'telegram', 'error' => '1']);
        $this->assertStringContainsString('کالای داشبورد B', $errorSection);
        $this->assertStringContainsString('کالای داشبورد E', $errorSection);
        $this->assertStringNotContainsString('کالای داشبورد D', $errorSection);
        $this->assertSame(3, substr_count($errorSection, '<tr>'));
        $managedSection = $drill(['managed' => '1']);
        $this->assertStringContainsString('فهرست محصولات/تنوع‌های یکتای مدیریت‌شده', $managedSection);
        $this->assertStringContainsString('کالای داشبورد A', $managedSection);
        $this->assertStringContainsString('کالای داشبورد H', $managedSection);
        $this->assertStringNotContainsString('کالای داشبورد I', $managedSection);
        $this->assertSame(9, substr_count($managedSection, '<tr>'));
    }

    public function testAdminMenuIsSingleTopLevelWithNoSubmenusOrIcon(): void
    {
        if (!function_exists('add_menu_page')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        $this->makeAdminUser();
        global $menu, $submenu, $_registered_pages, $_parent_pages, $admin_page_hooks;
        $backup = [
            'menu' => $menu,
            'submenu' => $submenu,
            'registered' => $_registered_pages,
            'parents' => $_parent_pages,
            'hooks' => $admin_page_hooks,
        ];
        $menu = [];
        $submenu = [];
        $_registered_pages = [];
        $_parent_pages = [];
        $admin_page_hooks = [];
        try {
            Admin::menu();
            $top = [];
            foreach ((array) $menu as $item) {
                if (is_array($item) && isset($item[2]) && str_starts_with((string) $item[2], 'wctbp')) {
                    $top[] = $item;
                }
            }
            $this->assertCount(1, $top, 'plugin must register exactly one top-level menu item');
            $item = $top[0];
            $this->assertSame('wctbp', $item[2]);
            $this->assertSame('تلگرام و بله', $item[0], 'menu title must be the Persian plugin name');
            $this->assertSame(Admin::CAP_PUBLISH, $item[1]);
            $this->assertSame('تلگرام و بله', $item[3], 'page title must match the menu title');
            $this->assertSame('none', $item[6], 'menu icon must be explicitly disabled');

            $submenuSlugs = array_map(static fn ($row): string => (string) ($row[2] ?? ''), (array) ($submenu['wctbp'] ?? []));
            $this->assertSame([], $submenuSlugs, 'plugin must not expose submenu items');
            foreach (array_keys(Admin::PAGES) as $slug) {
                $this->assertNotContains($slug, $submenuSlugs, 'plugin must not expose submenu items');
                $hook = $slug === 'wctbp' ? 'toplevel_page_wctbp' : 'toplevel_page_' . $slug;
                $this->assertArrayHasKey($hook, $_registered_pages, 'direct page must stay registered: ' . $slug);
                $this->assertNotFalse(get_plugin_page_hook($slug, 'admin.php'), 'direct request must resolve the page hook: ' . $slug);
                $this->assertArrayHasKey($slug, $_parent_pages, 'hidden page must keep a parent registration: ' . $slug);
                $this->assertFalse($_parent_pages[$slug], 'registered pages must be top-level hidden pages: ' . $slug);
                $this->assertStringContainsString('page=' . $slug, menu_page_url($slug, false));
                if ($slug !== 'wctbp') {
                    foreach ((array) $menu as $menuItem) {
                        $this->assertNotSame($slug, is_array($menuItem) ? ($menuItem[2] ?? '') : '', 'hidden page must not appear in the sidebar: ' . $slug);
                    }
                }
            }
        } finally {
            $menu = $backup['menu'];
            $submenu = $backup['submenu'];
            $_registered_pages = $backup['registered'];
            $_parent_pages = $backup['parents'];
            $admin_page_hooks = $backup['hooks'];
        }
    }
}
