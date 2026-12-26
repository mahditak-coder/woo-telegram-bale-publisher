<?php
declare(strict_types=1);

namespace WCTBP\Tests\Stateful;

use WCTBP\Destinations;
use WCTBP\Install;
use WCTBP\Migration;
use WCTBP\Plugin;
use WCTBP\Templates;

final class MigrationTest extends StatefulTestCase
{
    /** @var array<int, int> */
    private array $posts = [];
    private string $plainToken = '123456789:AA_legacy_token_for_migration_test';
    private string $legacyEncryptedToken = '';

    public function testMigrationIsReadOnlyIdempotentChunkedAndNeverSchedulesLegacyWork(): void
    {
        global $wpdb;
        $this->createLegacyTables();
        $this->legacyEncryptedToken = $this->legacyEncrypt($this->plainToken);
        $legacyOptions = [
            'osh_db_version' => '2.4.0',
            'osh_template_cta' => '<script>alert(1)</script>برای خرید کلیک کنید',
            'osh_template_default_telegram' => '1',
            'osh_auto_publish_new_telegram' => 'yes',
        ];
        foreach ($legacyOptions as $key => $value) {
            update_option($key, $value, false);
        }

        // 35 legacy templates: #2 has an unsupported token and must be skipped;
        // #1 contains a legacy-only token that is stripped; #4 is for Bale.
        $tplTable = $wpdb->prefix . 'osh_templates';
        for ($i = 1; $i <= 35; $i++) {
            $provider = $i === 4 ? 'bale' : 'telegram';
            $body = "کالای {title} — {price} — {link} #{$i}";
            if ($i === 1) {
                $body = "{title}\n{brand}\n{price}\n{link}";
            } elseif ($i === 2) {
                $body = '{title} {unknown_thing}';
            }
            $wpdb->insert($tplTable, [
                'id' => $i,
                'channel_key' => $provider,
                'slug' => 'legacy-tpl-' . $i,
                'name' => 'قالب قدیمی ' . $i,
                'body' => $body,
                'is_active' => 1,
            ], ['%d', '%s', '%s', '%s', '%s', '%d']);
        }

        // Legacy channels: one decryptable Telegram token, one unreadable Bale
        // token, one invalid chat id that must be skipped.
        $chTable = $wpdb->prefix . 'osh_channels';
        $wpdb->insert($chTable, [
            'id' => 1,
            'channel_key' => 'telegram',
            'label' => 'کانال قدیمی تلگرام',
            'status' => 'active',
            'settings' => (string) wp_json_encode([
                'chat_id' => '@legacy_tg_main',
                'token' => $this->legacyEncryptedToken,
                'stock_action' => 'unpublish',
            ]),
        ], ['%d', '%s', '%s', '%s', '%s']);
        $wpdb->insert($chTable, [
            'id' => 2,
            'channel_key' => 'bale',
            'label' => 'کانال قدیمی بله',
            'status' => 'active',
            'settings' => (string) wp_json_encode([
                'chat_id' => '@legacy_bale_main',
                'token' => 'enc:not-a-valid-ciphertext-but-long-enough',
                'stock_action' => 'update',
            ]),
        ], ['%d', '%s', '%s', '%s', '%s']);
        $wpdb->insert($chTable, [
            'id' => 3,
            'channel_key' => 'telegram',
            'label' => 'کانال نامعتبر',
            'status' => 'active',
            'settings' => (string) wp_json_encode(['chat_id' => '!!bad!!']),
        ], ['%d', '%s', '%s', '%s', '%s']);

        // 20 posts x 6 legacy meta values = 120 rows, plus one invalid video URL
        // so the 100-row cursor must resume mid-post using (post_id, meta_key, meta_id).
        for ($i = 0; $i < 20; $i++) {
            $postId = $this->makePost('محصول قدیمی ' . $i);
            $this->posts[] = $postId;
            update_post_meta($postId, '_osh_caption_telegram', 'کپشن تلگرام قدیمی ' . $i);
            update_post_meta($postId, '_osh_caption_bale', 'کپشن بله قدیمی ' . $i);
            update_post_meta($postId, '_osh_template_telegram', '1');
            update_post_meta($postId, '_osh_template_bale', '4');
            update_post_meta($postId, '_osh_video_url', 'https://cdn.example.test/videos/item-' . $i . '.mp4');
            update_post_meta($postId, '_osh_video_id', (string) (200 + $i));
        }
        $badMetaPost = $this->makePost('محصول با لینک نامعتبر');
        update_post_meta($badMetaPost, '_osh_video_url', 'javascript:alert(1)');

        $p0 = $this->posts[0];
        $p1 = $this->posts[1];
        $p2 = $this->posts[2];
        $p3 = $this->posts[3];

        // Legacy state rows.
        $stateTable = $wpdb->prefix . 'osh_channel_product_state';
        $wpdb->insert($stateTable, [
            'id' => 1, 'channel_key' => 'telegram', 'product_id' => $p0, 'variation_id' => 0,
            'state' => 'published', 'remote_id' => '555001', 'remote_kind' => 'text',
            'last_confirmed_at' => '2026-01-02 03:04:05',
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s']);
        $wpdb->insert($stateTable, [
            'id' => 2, 'channel_key' => 'telegram', 'product_id' => $p1, 'variation_id' => 0,
            'state' => 'published', 'remote_id' => '555002', 'remote_kind' => '',
            'last_confirmed_at' => '2026-01-02 03:04:05',
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s']);
        $wpdb->insert($stateTable, [
            'id' => 3, 'channel_key' => 'bale', 'product_id' => $p0, 'variation_id' => 0,
            'state' => 'pending', 'remote_id' => '', 'remote_kind' => '', 'last_confirmed_at' => null,
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s']);
        $wpdb->insert($stateTable, [
            'id' => 4, 'channel_key' => 'telegram', 'product_id' => $p2, 'variation_id' => 77,
            'state' => 'published', 'remote_id' => '555004', 'remote_kind' => 'photo',
            'last_confirmed_at' => '2026-02-03 04:05:06',
        ], ['%d', '%s', '%d', '%d', '%s', '%s', '%s', '%s']);

        // Legacy jobs: pending/running/unknown become needs_review and never run;
        // completed and malformed rows are skipped.
        $jobTable = $wpdb->prefix . 'osh_jobs';
        $jobRows = [
            [1, 'telegram', 'pending', 'publish_product', ['product_id' => $p0], 1],
            [2, 'telegram', 'running', 'sync_product', ['product_id' => $p1], 2],
            [3, 'bale', 'pending', 'publish_product', ['product_id' => $p0], 0],
            [4, 'telegram', 'failed', 'publish_product', ['product_id' => $p0], 4],
            [5, 'telegram', 'pending', 'bogus_action', ['product_id' => $p0], 0],
            [6, 'telegram', 'pending', 'publish_product', [], 0],
            [7, 'bale', 'unknown', 'unpublish_product', ['product_id' => $p0, 'variation_id' => 77], 3],
        ];
        foreach ($jobRows as [$id, $provider, $status, $action, $payload, $attempts]) {
            $wpdb->insert($jobTable, [
                'id' => $id,
                'channel_key' => $provider,
                'status' => $status,
                'action' => $action,
                'payload' => (string) wp_json_encode($payload),
                'attempts' => $attempts,
            ], ['%d', '%s', '%s', '%s', '%s', '%d']);
        }

        // Legacy tasks: publish-related types are imported as history-only,
        // unrelated task types are ignored.
        $taskTable = $wpdb->prefix . 'osh_tasks';
        $wpdb->insert($taskTable, [
            'id' => 'legacy-task-1', 'type' => 'publish_products', 'status' => 'running',
            'total' => 10, 'processed' => 4, 'failed' => 1,
        ], ['%s', '%s', '%s', '%d', '%d', '%d']);
        $wpdb->insert($taskTable, [
            'id' => 'legacy-task-2', 'type' => 'other_type', 'status' => 'pending',
            'total' => 2, 'processed' => 0, 'failed' => 0,
        ], ['%s', '%s', '%s', '%d', '%d', '%d']);
        $wpdb->insert($taskTable, [
            'id' => 'legacy-task-3', 'type' => 'sync_products', 'status' => 'pending',
            'total' => 5, 'processed' => 0, 'failed' => 0,
        ], ['%s', '%s', '%s', '%d', '%d', '%d']);

        $legacySchedule = wp_schedule_single_event(time() + 3600, 'osh_process_task', [], true);
        $this->assertTrue($legacySchedule);

        // Preflight is read-only and reports legacy tables, never secrets.
        $before = $this->legacySnapshot();
        $preflight = Migration::preflight();
        $this->assertTrue($preflight['can_run']);
        $this->assertFalse($preflight['legacy_plugin_active']);
        $this->assertSame(3, $preflight['tables']['channels']['count']);
        $this->assertSame(35, $preflight['tables']['templates']['count']);
        $this->assertSame(6, $preflight['pending_jobs']);
        $this->assertSame($before, $this->legacySnapshot());
        $preflightJson = (string) wp_json_encode($preflight);
        $this->assertStringNotContainsString($this->plainToken, $preflightJson);
        $this->assertStringNotContainsString($this->legacyEncryptedToken, $preflightJson);

        $result = Migration::run();
        $this->assertTrue($result['ok'] ?? false, (string) ($result['error'] ?? ''));
        $this->assertTrue($result['completed'] ?? false, 'migration should finish within bounded iterations');
        $state = $this->migrationState();
        $this->assertSame('completed', $state['status']);
        $this->assertSame(3, $state['summary']['options']['imported']);

        // Legacy fixture is untouched (tables/options/meta) and legacy schedule kept.
        $after = $this->legacySnapshot();
        foreach ($before as $key => $hash) {
            $this->assertSame($hash, $after[$key] ?? null, 'legacy data changed: ' . $key);
        }
        $this->assertSame('1', (string) $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = '_osh_template_telegram'",
            $p0
        )));
        $this->assertNotFalse(wp_next_scheduled('osh_process_task'));

        // Mapping/secret safety: state option never contains token or legacy ciphertext.
        $stateRaw = (string) get_option(Migration::OPTION, '');
        $this->assertStringNotContainsString($this->plainToken, $stateRaw);
        $this->assertStringNotContainsString($this->legacyEncryptedToken, $stateRaw);
        $this->assertStringNotContainsString('enc:', $stateRaw);

        // Templates: 34 imported (one skipped unknown token), legacy-only token stripped.
        $tplOwn = Plugin::table('templates');
        $this->assertSame(34, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tplOwn} WHERE legacy_id LIKE 'osh_template:%'"));
        $this->assertNull($wpdb->get_row("SELECT * FROM {$tplOwn} WHERE legacy_id = 'osh_template:2'"));
        $newTpl1 = (int) ($state['maps']['templates']['osh_template:1'] ?? 0);
        $newTpl4 = (int) ($state['maps']['templates']['osh_template:4'] ?? 0);
        $this->assertGreaterThan(0, $newTpl1);
        $this->assertGreaterThan(0, $newTpl4);
        $tpl1 = Templates::get($newTpl1);
        $this->assertNotNull($tpl1);
        $this->assertSame('telegram', $tpl1->provider);
        $this->assertSame(1, (int) $tpl1->is_active);
        $this->assertStringNotContainsString('{brand}', (string) $tpl1->body);
        $this->assertStringContainsString('{title}', (string) $tpl1->body);
        $this->assertStringContainsString('{price}', (string) $tpl1->body);
        $this->assertSame('bale', Templates::get($newTpl4)->provider);
        $this->assertStringContainsString('#4', (string) Templates::get($newTpl4)->body);

        // Destinations: Telegram token re-encrypted with the new envelope; Bale
        // token unreadable => inactive needs_reconnect; bad chat id skipped.
        $destTable = Plugin::table('destinations');
        $this->assertSame(2, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$destTable} WHERE legacy_id LIKE 'osh_channel:%'"));
        $tgDestId = (int) ($state['maps']['destinations']['telegram'] ?? 0);
        $baleDestId = (int) ($state['maps']['destinations']['bale'] ?? 0);
        $this->assertGreaterThan(0, $tgDestId);
        $this->assertGreaterThan(0, $baleDestId);
        $tgRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$destTable} WHERE id = %d", $tgDestId));
        $this->assertNotNull($tgRow);
        $this->assertSame('telegram', $tgRow->provider);
        $this->assertSame('@legacy_tg_main', $tgRow->chat_id);
        $this->assertStringStartsWith('wctbp-enc:v1:', (string) $tgRow->credentials_enc);
        $this->assertStringNotContainsString($this->plainToken, (string) $tgRow->credentials_enc);
        $this->assertSame($this->plainToken, \WCTBP\Crypto::decrypt((string) $tgRow->credentials_enc));
        $this->assertSame(1, (int) $tgRow->is_active);
        $this->assertSame(1, (int) $tgRow->auto_publish_new);
        $tgSettings = json_decode((string) $tgRow->settings_json, true);
        $this->assertSame('delete', $tgSettings['out_of_stock_action'] ?? '');
        $this->assertSame($newTpl1, (int) ($tgSettings['default_template_id'] ?? 0));

        $baleRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$destTable} WHERE id = %d", $baleDestId));
        $this->assertNotNull($baleRow);
        $this->assertSame('bale', $baleRow->provider);
        $this->assertSame('@legacy_bale_main', $baleRow->chat_id);
        $this->assertSame('', (string) $baleRow->credentials_enc);
        $this->assertSame(0, (int) $baleRow->is_active);
        $this->assertSame('needs_reconnect', $baleRow->last_test_status);
        $baleSettings = json_decode((string) $baleRow->settings_json, true);
        $this->assertSame('label', $baleSettings['out_of_stock_action'] ?? '');
        $this->assertSame(0, (int) ($baleSettings['default_template_id'] ?? 0));
        $this->assertSame(0, (int) $baleRow->auto_publish_new);

        // CTA option sanitized; legacy option preserved.
        $cta = (string) get_option(Templates::CTA_OPTION, '');
        $this->assertStringContainsString('برای خرید کلیک کنید', $cta);
        $this->assertStringNotContainsString('<script', $cta);
        $this->assertSame($legacyOptions['osh_template_cta'], (string) get_option('osh_template_cta'));

        // States: trusted published row accepted; ambiguous legacy rows need review.
        $stateOwn = Plugin::table('product_state');
        $this->assertSame(4, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$stateOwn} WHERE legacy_id LIKE 'osh_state:%'"));
        $st1 = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$stateOwn} WHERE destination_id = %d AND product_id = %d AND variation_id = 0",
            $tgDestId, $p0
        ));
        $this->assertNotNull($st1);
        $this->assertSame('published', $st1->state);
        $this->assertSame('555001', $st1->remote_message_id);
        $this->assertSame('text', $st1->remote_kind);
        $this->assertSame('text', $st1->remote_media_identity);
        $this->assertSame('2026-01-02 03:04:05', $st1->last_synced_at);
        $st2 = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$stateOwn} WHERE destination_id = %d AND product_id = %d",
            $tgDestId, $p1
        ));
        $this->assertSame('needs_review', $st2->state);
        $this->assertSame('', $st2->remote_message_id);
        $this->assertNotEmpty($st2->last_error);
        $st3 = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$stateOwn} WHERE destination_id = %d AND product_id = %d",
            $baleDestId, $p0
        ));
        $this->assertSame('needs_review', $st3->state);
        $st4 = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$stateOwn} WHERE destination_id = %d AND product_id = %d AND variation_id = 77",
            $tgDestId, $p2
        ));
        $this->assertSame('published', $st4->state);
        $this->assertSame('photo', $st4->remote_kind);
        $this->assertSame('', $st4->remote_media_identity);

        // Meta: all 120 valid rows migrated, invalid video URL skipped; legacy meta kept.
        $stMeta = $state['steps']['meta'] ?? [];
        $this->assertSame(121, (int) ($stMeta['processed'] ?? 0));
        $this->assertSame(120, (int) ($stMeta['imported'] ?? 0));
        $this->assertSame(1, (int) ($stMeta['skipped'] ?? 0));
        foreach ($this->posts as $i => $postId) {
            $this->assertSame('کپشن تلگرام قدیمی ' . $i, (string) get_post_meta($postId, '_wctbp_caption_telegram', true));
            $this->assertSame('کپشن بله قدیمی ' . $i, (string) get_post_meta($postId, '_wctbp_caption_bale', true));
            $this->assertSame((string) $newTpl1, (string) get_post_meta($postId, '_wctbp_template_telegram', true));
            $this->assertSame((string) $newTpl4, (string) get_post_meta($postId, '_wctbp_template_bale', true));
            $this->assertSame('https://cdn.example.test/videos/item-' . $i . '.mp4', (string) get_post_meta($postId, '_wctbp_video_url', true));
            $this->assertSame((string) (200 + $i), (string) get_post_meta($postId, '_wctbp_video_id', true));
            $this->assertSame('کپشن تلگرام قدیمی ' . $i, (string) get_post_meta($postId, '_osh_caption_telegram', true));
        }
        $this->assertSame('', (string) get_post_meta($badMetaPost, '_wctbp_video_url', true));

        // Jobs: only pending/running/unknown imported, all needs_review, never rescheduled.
        $jobsTable = Plugin::table('jobs');
        $this->assertSame(4, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$jobsTable} WHERE legacy_id LIKE 'osh_job:%'"));
        $this->assertSame(4, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$jobsTable} WHERE legacy_id LIKE 'osh_job:%' AND status = 'needs_review' AND next_attempt_at IS NULL AND active_dedupe_key IS NULL"));
        $this->assertSame(0, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$jobsTable} WHERE legacy_id LIKE 'osh_job:%' AND status IN ('pending','running')"));
        $j2 = $wpdb->get_row("SELECT * FROM {$jobsTable} WHERE legacy_id = 'osh_job:2'");
        $this->assertSame('edit', $j2->operation);
        $this->assertSame($tgDestId, (int) $j2->destination_id);
        $this->assertSame($p1, (int) $j2->product_id);
        $this->assertSame('legacy_running', $j2->result_code);
        $j7 = $wpdb->get_row("SELECT * FROM {$jobsTable} WHERE legacy_id = 'osh_job:7'");
        $this->assertSame('unpublish', $j7->operation);
        $this->assertSame($baleDestId, (int) $j7->destination_id);
        $this->assertSame(77, (int) $j7->variation_id);
        $this->assertSame(3, (int) $j7->attempts);
        $this->assertSame('legacy_unknown', $j7->result_code);
        $this->assertStringContainsString('هرگز ادامه پیدا نمی‌کند', (string) $j7->last_error);
        $this->assertNull($wpdb->get_row("SELECT * FROM {$jobsTable} WHERE legacy_id = 'osh_job:4'"));

        // Tasks: publish-related old tasks preserved as history-only needs_review.
        $tasksTable = Plugin::table('tasks');
        $this->assertSame(2, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tasksTable} WHERE legacy_id LIKE 'osh_task:%'"));
        $this->assertSame(2, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tasksTable} WHERE legacy_id LIKE 'osh_task:%' AND type = 'legacy_history' AND status = 'needs_review'"));
        $t1 = $wpdb->get_row("SELECT * FROM {$tasksTable} WHERE legacy_id = 'osh_task:legacy-task-1'");
        $this->assertNotNull($t1);
        $this->assertSame(10, (int) $t1->total);
        $this->assertSame(4, (int) $t1->processed);
        $this->assertSame(1, (int) $t1->failed);
        $payload = json_decode((string) $t1->payload_json, true);
        $this->assertSame('publish_products', $payload['legacy_type'] ?? '');
        $this->assertSame('running', $payload['legacy_status'] ?? '');
        $this->assertNull($wpdb->get_row("SELECT * FROM {$tasksTable} WHERE legacy_id = 'osh_task:legacy-task-2'"));

        // Idempotent second run: completed immediately and no duplicate rows.
        $countTpl = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tplOwn}");
        $countJobs = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$jobsTable}");
        $countStates = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$stateOwn}");
        $second = Migration::run();
        $this->assertTrue($second['completed'] ?? false);
        $this->assertSame($countTpl, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$tplOwn}"));
        $this->assertSame($countJobs, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$jobsTable}"));
        $this->assertSame($countStates, (int) $wpdb->get_var("SELECT COUNT(*) FROM {$stateOwn}"));
        $this->assertSame(120, (int) ($this->migrationState()['summary']['meta']['imported'] ?? -1));
        $this->assertSame($before, $this->legacySnapshot());
    }

    public function testExistingV120SchemaUpgradesInPlacePreservingDataAndBackfillingOperationIds(): void
    {
        global $wpdb;
        $dest = Destinations::save([
            'provider' => 'telegram',
            'label' => 'مقصد نسخه ۱.۲',
            'chat_id' => '@v120_destination',
            'token' => '123456789:AA_v120_upgrade_test_token_12345',
            'is_active' => true,
        ]);
        $this->assertTrue($dest['ok'] ?? false);
        $destId = (int) $dest['id'];

        $stateTable = Plugin::table('product_state');
        $jobsTable = Plugin::table('jobs');
        $wpdb->query("DROP TABLE IF EXISTS {$stateTable}");
        $wpdb->query("DROP TABLE IF EXISTS {$jobsTable}");
        $charset = $wpdb->get_charset_collate();

        // Exact v1.2.0 schema (no product_fingerprint/previous_*/needs_action_reason,
        // no jobs.operation_id and no unique index on it).
        $wpdb->query("CREATE TABLE {$stateTable} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            destination_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            state varchar(20) NOT NULL DEFAULT 'pending',
            remote_message_id varchar(190) NOT NULL DEFAULT '',
            remote_kind varchar(20) NOT NULL DEFAULT '',
            remote_media_identity varchar(191) NOT NULL DEFAULT '',
            last_fingerprint varchar(64) NOT NULL DEFAULT '',
            last_error text NULL,
            last_synced_at datetime NULL,
            paused tinyint(1) NOT NULL DEFAULT 0,
            restore_on_stock tinyint(1) NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY dest_product (destination_id, product_id, variation_id),
            UNIQUE KEY legacy_id (legacy_id),
            KEY dest_state (destination_id, state),
            KEY product_variation (product_id, variation_id)
        ) {$charset}");
        $this->assertSame('', (string) $wpdb->last_error);

        $wpdb->query("CREATE TABLE {$jobsTable} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            destination_id bigint(20) unsigned NOT NULL,
            product_id bigint(20) unsigned NOT NULL,
            variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            operation varchar(30) NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            idempotency_key varchar(191) NOT NULL,
            active_dedupe_key varchar(191) NULL DEFAULT NULL,
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            max_attempts tinyint(3) unsigned NOT NULL DEFAULT 4,
            next_attempt_at datetime NULL,
            lease_owner varchar(64) NOT NULL DEFAULT '',
            lease_expires_at datetime NULL,
            result_code varchar(64) NOT NULL DEFAULT '',
            external_id varchar(190) NOT NULL DEFAULT '',
            last_error text NULL,
            snapshot_json longtext NULL,
            template_id bigint(20) unsigned NOT NULL DEFAULT 0,
            correlation_id varchar(64) NOT NULL DEFAULT '',
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL,
            updated_at datetime NOT NULL,
            legacy_id varchar(64) NULL DEFAULT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY idempotency_key (idempotency_key),
            UNIQUE KEY active_dedupe_key (active_dedupe_key),
            UNIQUE KEY legacy_id (legacy_id),
            KEY dest_product (destination_id, product_id, variation_id),
            KEY status_next (status, next_attempt_at),
            KEY correlation_id (correlation_id)
        ) {$charset}");
        $this->assertSame('', (string) $wpdb->last_error);

        $fingerprint = str_repeat('a', 64);
        $wpdb->insert($stateTable, [
            'destination_id' => $destId,
            'product_id' => 101,
            'variation_id' => 0,
            'state' => 'published',
            'remote_message_id' => '111',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
            'last_fingerprint' => $fingerprint,
            'last_error' => null,
            'last_synced_at' => '2026-01-05 06:07:08',
            'paused' => 1,
            'restore_on_stock' => 1,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-05 06:07:08',
            'legacy_id' => 'v120-state-1',
        ], ['%d', '%d', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']);
        $this->assertSame(1, (int) $wpdb->insert_id);

        $now = '2026-01-05 06:07:08';
        $jobRows = [
            [1, 'publish', 'success', 'key-1', 'corrA', '111', 1],
            [2, 'publish', 'failed', 'key-2', 'corrA', '112', 4],
            [3, 'edit', 'pending', 'key-3', '', '113', 0],
            [4, 'unpublish', 'pending', 'key-4', 'corr-A', '114', 0],
        ];
        foreach ($jobRows as [$id, $operation, $status, $key, $correlation, $externalId, $attempts]) {
            $wpdb->insert($jobsTable, [
                'id' => $id,
                'destination_id' => $destId,
                'product_id' => 100 + $id,
                'variation_id' => 0,
                'operation' => $operation,
                'status' => $status,
                'idempotency_key' => $key,
                'active_dedupe_key' => null,
                'attempts' => $attempts,
                'max_attempts' => 4,
                'next_attempt_at' => null,
                'lease_owner' => '',
                'lease_expires_at' => null,
                'result_code' => $status === 'success' ? 'ok' : '',
                'external_id' => $externalId,
                'last_error' => null,
                'snapshot_json' => '{}',
                'template_id' => 0,
                'correlation_id' => $correlation,
                'created_by' => 0,
                'created_at' => $now,
                'updated_at' => $now,
                'legacy_id' => null,
            ], ['%d', '%d', '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s']);
            $this->assertSame($id, (int) $wpdb->insert_id);
        }

        update_option(Install::DB_OPTION, '1.1.0', false);
        Install::maybeUpgrade();

        $this->assertSame(WCTBP_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $this->assertSame('1.3.0', WCTBP_DB_VERSION);
        $schedulesTable = Plugin::table('schedules');
        $this->assertSame($schedulesTable, (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $schedulesTable)), 'upgrade must add the schedules table without dropping existing data');

        foreach (['product_fingerprint', 'previous_remote_message_id', 'previous_operation_id', 'needs_action_reason'] as $column) {
            $col = $wpdb->get_results($wpdb->prepare("SHOW COLUMNS FROM {$stateTable} LIKE %s", $column));
            $this->assertNotEmpty($col, 'missing product_state column: ' . $column);
            $this->assertSame('', (string) $col[0]->Default);
        }
        $columns = $wpdb->get_results("SHOW COLUMNS FROM {$jobsTable} LIKE 'operation_id'");
        $this->assertNotEmpty($columns, 'missing jobs.operation_id column');
        $this->assertSame('', (string) $columns[0]->Default);

        $stateRow = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$stateTable} WHERE legacy_id = %s", 'v120-state-1'));
        $this->assertNotNull($stateRow);
        $this->assertSame('published', $stateRow->state);
        $this->assertSame('111', $stateRow->remote_message_id);
        $this->assertSame('text', $stateRow->remote_kind);
        $this->assertSame($fingerprint, $stateRow->last_fingerprint);
        $this->assertSame('2026-01-05 06:07:08', $stateRow->last_synced_at);
        $this->assertSame(1, (int) $stateRow->paused);
        $this->assertSame(1, (int) $stateRow->restore_on_stock);
        $this->assertSame('', $stateRow->product_fingerprint);
        $this->assertSame('', $stateRow->previous_remote_message_id);
        $this->assertSame('', $stateRow->previous_operation_id);
        $this->assertSame('', $stateRow->needs_action_reason);

        $expected = [
            1 => 'op_corrA',
            2 => 'op_corrA_1',
            3 => 'op_legacy_job_3',
            4 => 'op_corrA_2',
        ];
        foreach ($expected as $id => $operationId) {
            $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$jobsTable} WHERE id = %d", $id));
            $this->assertNotNull($row);
            $this->assertSame($operationId, $row->operation_id);
            $this->assertSame(100 + $id, (int) $row->product_id);
            $this->assertSame((string) (110 + $id), $row->external_id);
            $this->assertSame($destId, (int) $row->destination_id);
        }

        $indexes = $wpdb->get_results($wpdb->prepare("SHOW INDEX FROM {$jobsTable} WHERE Key_name = %s", 'operation_id')) ?: [];
        $this->assertNotEmpty($indexes, 'upgrade must create the unique operation_id index');
        $this->assertSame(0, (int) $indexes[0]->Non_unique);

        // A schedule created on the new schema survives a repeated upgrade.
        $now = '2026-12-26 12:00:00';
        $wpdb->insert($schedulesTable, [
            'schedule_key' => 'sch_upgrade_preserve_0000000000000000',
            'destination_id' => $destId,
            'provider' => 'telegram',
            'product_id' => 101,
            'variation_id' => 0,
            'template_id' => 0,
            'run_at' => '2026-12-27 12:00:00',
            'status' => 'scheduled',
            'active_key' => 'dest:' . $destId . ':prod:101:var:0',
            'job_id' => 0,
            'result_code' => '',
            'last_error' => null,
            'last_run_at' => null,
            'created_by' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], ['%s', '%d', '%s', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s']);

        // Existing operation IDs are never reassigned on a repeated upgrade.
        $before = $wpdb->get_results("SELECT id, operation_id FROM {$jobsTable} ORDER BY id ASC", ARRAY_A);
        update_option(Install::DB_OPTION, '1.1.0', false);
        Install::maybeUpgrade();
        $after = $wpdb->get_results("SELECT id, operation_id FROM {$jobsTable} ORDER BY id ASC", ARRAY_A);
        $this->assertSame($before, $after);
        $this->assertSame(WCTBP_DB_VERSION, (string) get_option(Install::DB_OPTION));
        $keptSchedule = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$schedulesTable} WHERE schedule_key = %s", 'sch_upgrade_preserve_0000000000000000'));
        $this->assertNotNull($keptSchedule, 'repeated upgrade must preserve schedule rows');
        $this->assertSame('scheduled', $keptSchedule->status);
        $this->assertSame('2026-12-27 12:00:00', $keptSchedule->run_at);
    }

    public function testMigrationRefusesToRunWhileLegacyPluginIsActive(): void
    {
        global $wpdb;
        $this->createLegacyTables();
        $wpdb->insert($wpdb->prefix . 'osh_templates', [
            'id' => 1, 'channel_key' => 'telegram', 'slug' => 'old', 'name' => 'قدیمی', 'body' => '{title} {price}', 'is_active' => 1,
        ], ['%d', '%s', '%s', '%s', '%s', '%d']);
        $originalActive = (array) get_option('active_plugins', []);
        update_option('active_plugins', ['omniseller-hub/omniseller-hub.php']);

        $preflight = Migration::preflight();
        $this->assertTrue($preflight['legacy_plugin_active']);
        $this->assertFalse($preflight['can_run']);

        $begin = Migration::begin();
        $this->assertFalse($begin['ok'] ?? true);
        $this->assertStringContainsString('غیرفعال', (string) ($begin['error'] ?? ''));

        $run = Migration::run();
        $this->assertFalse($run['ok'] ?? true);
        $this->assertSame('idle', $this->migrationState()['status']);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('templates') . ' WHERE legacy_id LIKE %s',
            $wpdb->esc_like('osh_template:') . '%'
        )));

        update_option('active_plugins', $originalActive);
        $this->assertTrue(Migration::preflight()['can_run']);
    }

    public function testMigrationRunRefusesConcurrentExecution(): void
    {
        $conn = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $conn->suppress_errors(true);
        $this->assertTrue((bool) $conn->dbh, 'second wpdb connection failed');
        $got = $conn->get_var($conn->prepare('SELECT GET_LOCK(%s, 0)', 'wctbp_migration_run'));
        $this->assertSame('1', (string) $got, 'could not acquire migration lock');
        try {
            $result = Migration::run();
            $this->assertFalse($result['ok'] ?? true);
            $this->assertStringContainsString('در حال اجرا', (string) ($result['error'] ?? ''));
            $this->assertSame('idle', $this->migrationState()['status']);
        } finally {
            $conn->get_var($conn->prepare('SELECT RELEASE_LOCK(%s)', 'wctbp_migration_run'));
            $conn->close();
        }
    }
}
