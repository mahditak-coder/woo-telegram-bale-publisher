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
use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Install;
use WCTBP\Migration;
use WCTBP\Plugin;
use WCTBP\Queue;
use WCTBP\States;
use WCTBP\Templates;

final class AdminTest extends IntegrationTestCase
{
    /** @return array<int, array{0:string,1:array{0:class-string,1:string}}> */
    private function guardedPostHandlers(): array
    {
        return [
            ['wctbp_save_destination', [Admin_Destinations::class, 'handleSave']],
            ['wctbp_destination_action', [Admin_Destinations::class, 'handleAction']],
            ['wctbp_save_template', [Admin_Templates::class, 'handleSave']],
            ['wctbp_apply_template_update', [Admin_Templates::class, 'handleApplyTemplateUpdate']],
            ['wctbp_delete_template', [Admin_Templates::class, 'handleDelete']],
            ['wctbp_restore_templates', [Admin_Templates::class, 'handleRestore']],
            ['wctbp_save_template_settings', [Admin_Templates::class, 'handleSaveSettings']],
            ['wctbp_preview', [Admin_Products::class, 'handlePreview']],
            ['wctbp_product_action', [Admin_Products::class, 'handleProductAction']],
            ['wctbp_bulk_action', [Admin_Products::class, 'handleBulkAction']],
            ['wctbp_personalize', [Admin_Products::class, 'handlePersonalize']],
            ['wctbp_retry_job', [Admin_Queue::class, 'handleRetryJob']],
            ['wctbp_cancel_job', [Admin_Queue::class, 'handleCancelJob']],
            ['wctbp_recover_queue', [Admin_Queue::class, 'handleRecover']],
            ['wctbp_schedule_action', [Admin_Schedules::class, 'handleAction']],
            ['wctbp_save_settings', [Admin_Settings::class, 'handleSaveSettings']],
            ['wctbp_migration_run', [Admin_Settings::class, 'handleMigrationRun']],
        ];
    }

    public function testDedicatedCapabilitiesAndPostGuardEnforceNonceAndCapability(): void
    {
        $adminRole = get_role('administrator');
        $managerRole = get_role('shop_manager');
        $this->assertNotNull($adminRole);
        $this->assertNotNull($managerRole);
        $this->assertTrue($adminRole->has_cap(Admin::CAP_MANAGE));
        $this->assertTrue($adminRole->has_cap(Admin::CAP_PUBLISH));
        $this->assertFalse($managerRole->has_cap(Admin::CAP_MANAGE));
        $this->assertTrue($managerRole->has_cap(Admin::CAP_PUBLISH));

        // Anonymous user denied even with a valid nonce.
        wp_set_current_user(0);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_recover_queue')];
        $this->expectWpDie(static function (): void {
            Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_recover_queue');
        }, 403);

        // Subscriber has neither capability nor nonce validity.
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_recover_queue')];
        $this->expectWpDie(static function (): void {
            Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_recover_queue');
        }, 403);

        // Shop manager can pass publish capability but not manage-channels.
        $manager = $this->makeShopManager();
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_product_action')];
        $_REQUEST = $_POST;
        Admin::guardPost(Admin::CAP_PUBLISH, 'wctbp_product_action');
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_product_action')];
        $this->expectWpDie(static function (): void {
            Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_product_action');
        }, 403);

        // Administrator with missing or wrong nonce denied.
        $admin = $this->makeAdminUser();
        $_POST = [];
        $this->expectWpDie(static function (): void {
            Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_settings');
        }, 403);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_save_destination')];
        $this->expectWpDie(static function (): void {
            Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_settings');
        }, 403);

        // Valid nonce for the exact action passes.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_save_settings')];
        $this->syncRequest();
        Admin::guardPost(Admin::CAP_MANAGE, 'wctbp_save_settings');
        $this->assertSame($admin, get_current_user_id());
    }

    public function testEveryAdminPostHandlerIsHookedAndRejectsAnonymousAndMissingNonce(): void
    {
        Admin::register();
        $handlers = $this->guardedPostHandlers();
        foreach ($handlers as [$action, $callback]) {
            $this->assertNotFalse(has_action('admin_post_' . $action, $callback), 'missing admin_post hook for ' . $action);
        }

        foreach ($handlers as [$action, $callback]) {
            wp_set_current_user(0);
            $_POST = ['_wctbp_nonce' => wp_create_nonce($action)];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }

        $this->makeAdminUser();
        foreach ($handlers as [$action, $callback]) {
            $_POST = [];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
            $_POST = ['_wctbp_nonce' => wp_create_nonce('wrong_action')];
            $this->expectWpDie(static function () use ($callback): void {
                call_user_func($callback);
            }, 403);
        }
    }

    public function testAjaxProductSearchRequiresNonceAndCapability(): void
    {
        $productId = $this->makeProduct(['name' => 'کالای جست‌وجوی ایجکس', 'price' => '33000']);
        Admin::register();

        wp_set_current_user(0);
        $_REQUEST = ['nonce' => wp_create_nonce('wctbp_product_search'), 'term' => 'کالای'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Products::ajaxProductSearch();
            });
        });

        // Shop manager may search with a valid nonce.
        $this->makeShopManager();
        $_REQUEST = ['nonce' => wp_create_nonce('wctbp_product_search'), 'term' => 'کالای جست‌وجوی'];
        $response = $this->runAjax(static function (): void {
            Admin_Products::ajaxProductSearch();
        });
        $this->assertTrue($response['success'] ?? false);
        $items = $response['data']['items'] ?? [];
        $this->assertNotEmpty($items);
        $ids = array_map(static fn (array $item): int => (int) ($item['id'] ?? 0), $items);
        $this->assertContains($productId, $ids);
        $found = null;
        foreach ($items as $item) {
            if ((int) $item['id'] === $productId) {
                $found = $item;
            }
        }
        $this->assertNotNull($found);
        $this->assertSame('کالای جست‌وجوی ایجکس', $found['title']);
        $this->assertStringContainsString('page=wctbp-products&product_id=' . $productId, (string) $found['url']);

        // Missing/invalid nonce is rejected.
        $_REQUEST = ['nonce' => 'invalid', 'term' => 'کالای'];
        $this->expectWpDie(function (): void {
            $this->withAjax(static function (): void {
                Admin_Products::ajaxProductSearch();
            });
        }, 403);
    }

    public function testDestinationHandlersSaveTestAndDeleteWithExactConfirmation(): void
    {
        $admin = $this->makeAdminUser();
        $token = '123456789:AA_handler_token_for_tests_12345';
        $chat = '@handler_test_' . substr(md5(uniqid('', true)), 0, 6);
        $_POST = [
            'action' => 'wctbp_save_destination',
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_destination'),
            'provider' => 'telegram',
            'label' => 'مقصد تست هندلر',
            'chat_id' => $chat,
            'token' => $token,
            'is_active' => '1',
            'auto_publish_new' => '1',
            'out_of_stock_action' => 'delete',
            'default_template_id' => '0',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Destinations::handleSave();
        });
        $query = $this->redirectQuery($url);
        $this->assertSame('wctbp-channels', $query['page'] ?? '');
        $id = (int) ($query['edit'] ?? 0);
        $this->assertGreaterThan(0, $id);
        $saved = Destinations::get($id);
        $this->assertNotNull($saved);
        $this->assertSame('مقصد تست هندلر', $saved->label);
        $this->assertSame($token, Destinations::token($id));
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertStringNotContainsString($token, (string) $notice['message']);

        // Wrong nonce on save does not create or modify anything.
        $countBefore = count(Destinations::all());
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wrong'),
            'provider' => 'telegram',
            'label' => 'نباید ساخته شود',
            'chat_id' => '@never_created_' . substr(md5(uniqid('', true)), 0, 8),
            'token' => '123456789:AA_never_used_token_1234567',
            'is_active' => '1',
        ];
        $this->expectWpDie(static function (): void {
            Admin_Destinations::handleSave();
        }, 403);
        $this->assertCount($countBefore, Destinations::all());

        // Connection test handler uses mocked provider API and stores outcome.
        $this->telegramBasics();
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_destination_action'),
            'id' => (string) $id,
            'do' => 'test',
        ];
        $testUrl = $this->captureRedirect(static function (): void {
            Admin_Destinations::handleAction();
        });
        $this->assertStringContainsString('page=wctbp-channels', $testUrl);
        $tested = Destinations::get($id);
        $this->assertSame('verified', $tested->last_test_status);
        $this->assertNotEmpty($tested->verified_at);
        $this->assertStringContainsString('phpunit_test_bot', (string) $tested->last_test_message);
        $this->assertStringNotContainsString($token, (string) $tested->last_test_message);

        // Deactivate cancels pending jobs.
        $productId = $this->makeProduct(['name' => 'کالای مقصد غیرفعال', 'price' => '19000']);
        $jobId = $this->assertQueued(\WCTBP\Publisher::sync($productId, 0, $id, 'manual', 0, true));
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_destination_action'),
            'id' => (string) $id,
            'do' => 'deactivate',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Destinations::handleAction();
        });
        $this->assertSame(0, (int) Destinations::get($id)->is_active);
        $this->assertSame('canceled', $this->job($jobId)->status);
        $this->assertSame('destination_disabled', $this->job($jobId)->result_code);

        // Delete requires exact label.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_destination_action'),
            'id' => (string) $id,
            'do' => 'delete',
            'confirm_label' => 'اشتباه',
        ];
        $wrongDelete = $this->captureRedirect(static function (): void {
            Admin_Destinations::handleAction();
        });
        $wrongQuery = $this->redirectQuery($wrongDelete);
        $this->assertSame((string) $id, $wrongQuery['edit'] ?? '');
        $this->assertNotNull(Destinations::get($id));

        $_POST['confirm_label'] = 'مقصد تست هندلر';
        $deleted = $this->captureRedirect(static function (): void {
            Admin_Destinations::handleAction();
        });
        $this->assertStringContainsString('page=wctbp-channels', $deleted);
        $this->assertNull(Destinations::get($id));
        $this->assertNull($this->state($id, $productId));

        $this->clearPost();
    }

    public function testTemplateAndBulkProductHandlersWorkWithValidNonce(): void
    {
        $admin = $this->makeAdminUser();
        $body = "✨ {title}\n💳 {price}\n🔗 {link}";
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_template'),
            'name' => 'قالب تستی',
            'provider' => 'telegram',
            'body' => $body,
            'is_active' => '1',
        ];
        $saveUrl = $this->captureRedirect(static function (): void {
            Admin_Templates::handleSave();
        });
        $this->assertStringContainsString('page=wctbp-templates', $saveUrl);
        global $wpdb;
        $template = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('templates') . ' WHERE provider = %s AND name = %s',
            'telegram',
            'قالب تستی'
        ));
        $this->assertNotNull($template);
        $this->assertSame((int) $template->id > 0, true);

        // Unknown token template is rejected without writing.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_template'),
            'name' => 'قالب نامعتبر',
            'provider' => 'telegram',
            'body' => 'متن {unknown_variable}',
            'is_active' => '1',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Templates::handleSave();
        });
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('templates') . ' WHERE name = %s',
            'قالب نامعتبر'
        )));

        // Template settings CTA saved sanitized.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_template_settings'),
            'cta' => '<script>alert(1)</script>برای سفارش کلیک کنید',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Templates::handleSaveSettings();
        });
        $cta = (string) get_option(Templates::CTA_OPTION, '');
        $this->assertStringNotContainsString('<script>', $cta);
        $this->assertStringContainsString('برای سفارش کلیک کنید', $cta);

        // Custom template deleted; system template deletion refused.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_delete_template'),
            'id' => (string) $template->id,
        ];
        $this->captureRedirect(static function (): void {
            Admin_Templates::handleDelete();
        });
        $this->assertNull(Templates::get((int) $template->id));
        $standard = Templates::bySlug('standard');
        $this->assertNotNull($standard);
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_delete_template'),
            'id' => (string) $standard->id,
        ];
        $this->captureRedirect(static function (): void {
            Admin_Templates::handleDelete();
        });
        $this->assertNotNull(Templates::get((int) $standard->id));

        // Restore templates.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_restore_templates')];
        $this->captureRedirect(static function (): void {
            Admin_Templates::handleRestore();
        });
        $this->assertNotNull(Templates::bySlug('standard'));

        // Bulk action is two-step: first request only shows the confirmation
        // summary and must not queue anything yet.
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای گروهی ادمین', 'price' => '34000']);
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'product_id' => (string) $productId,
            'destination_ids' => [(string) $dest['id']],
            'template_id' => '0',
            'variation_ids' => ['0'],
        ];
        $bulkUrl = $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $this->assertStringContainsString('product_id=' . $productId, $bulkUrl);
        $this->assertStringContainsString('bulk_review=1', $bulkUrl);
        $review = get_transient('wctbp_bulk_review_' . $admin);
        $this->assertIsArray($review);
        $this->assertSame(1, (int) ($review['summary']['total'] ?? 0));
        $this->assertSame(1, (int) ($review['summary']['eligible_unpublished'] ?? 0));
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d',
            $dest['id'],
            $productId
        )), 'no job may be queued before bulk confirmation');

        // A forged token is rejected without queueing.
        $_POST['wctbp_bulk_confirmed'] = '1';
        $_POST['wctbp_bulk_token'] = 'forged';
        $forgedUrl = $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $this->assertStringContainsString('page=wctbp-products', $forgedUrl);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d',
            $dest['id'],
            $productId
        )));

        // Recreate the review (the forged attempt consumed it) and confirm.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_bulk_action'),
            'operation' => 'sync',
            'product_id' => (string) $productId,
            'destination_ids' => [(string) $dest['id']],
            'template_id' => '0',
            'variation_ids' => ['0'],
        ];
        $this->captureRedirect(static function (): void {
            Admin_Products::handleBulkAction();
        });
        $confirmUrl = $this->confirmBulkReview();
        $this->assertStringContainsString('bulk_results=1', $confirmUrl);
        $job = $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d ORDER BY id DESC LIMIT 1',
            $dest['id'],
            $productId
        ));
        $this->assertNotNull($job);
        $this->assertSame('pending', $job->status);
        $results = get_transient('wctbp_bulk_results_' . $admin);
        $this->assertIsArray($results);
        $this->assertCount(1, $results['results'] ?? []);
        $this->assertSame('queued', $results['results'][0]['status'] ?? '');
        $this->clearPost();
    }

    public function testProductActionPauseResumeUnpublishAndReconcile(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای عملیات ادمین', 'price' => '44000']);
        $this->telegramBasics();

        $post = static function (array $fields): array {
            return array_merge(['_wctbp_nonce' => wp_create_nonce('wctbp_product_action')], $fields);
        };

        $_POST = $post(['do' => 'pause', 'product_id' => (string) $productId, 'variation_id' => '0', 'destination_id' => (string) $dest['id']]);
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $state = $this->state($dest['id'], $productId);
        $this->assertSame(1, (int) $state->paused);

        $_POST = $post(['do' => 'resume', 'product_id' => (string) $productId, 'variation_id' => '0', 'destination_id' => (string) $dest['id']]);
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $state = $this->state($dest['id'], $productId);
        $this->assertSame(0, (int) $state->paused);
        $this->assertSame('pending', $state->state);
        $this->assertTrue(\WCTBP\Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)['ok']);

        // Reconcile unknown state as published manually.
        States::upsert($dest['id'], $productId, 0, [
            'state' => 'unknown',
            'remote_message_id' => '',
            'paused' => 1,
        ]);
        $_POST = $post([
            'do' => 'reconcile_published',
            'product_id' => (string) $productId,
            'variation_id' => '0',
            'destination_id' => (string) $dest['id'],
            'remote_message_id' => '987654',
            'remote_kind' => 'text',
        ]);
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $reconciled = $this->state($dest['id'], $productId);
        $this->assertSame('published', $reconciled->state);
        $this->assertSame('987654', $reconciled->remote_message_id);
        $this->assertSame(0, (int) $reconciled->paused);

        // Invalid remote id rejected and state not changed.
        $_POST = $post([
            'do' => 'reconcile_published',
            'product_id' => (string) $productId,
            'variation_id' => '0',
            'destination_id' => (string) $dest['id'],
            'remote_message_id' => '<script>',
            'remote_kind' => 'text',
        ]);
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $this->assertSame('987654', $this->state($dest['id'], $productId)->remote_message_id);

        // Reconcile removed.
        $_POST = $post([
            'do' => 'reconcile_removed',
            'product_id' => (string) $productId,
            'variation_id' => '0',
            'destination_id' => (string) $dest['id'],
        ]);
        $this->captureRedirect(static function (): void {
            Admin_Products::handleProductAction();
        });
        $removed = $this->state($dest['id'], $productId);
        $this->assertSame('unpublished', $removed->state);
        $this->assertSame('', (string) $removed->remote_message_id);

        // Personalization sanitiser rejects unsafe video URL.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_personalize'),
            'product_id' => (string) $productId,
            'variation_id' => '0',
            'template_id' => '0',
            'caption_telegram' => 'کپشن تست',
            'caption_bale' => '',
            'video_url' => 'javascript:alert(1)',
            'video_id' => '0',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Products::handlePersonalize();
        });
        $this->assertSame('', (string) get_post_meta($productId, '_wctbp_video_url', true));
        $this->assertSame('کپشن تست', (string) get_post_meta($productId, '_wctbp_caption_telegram', true));
        $this->clearPost();
    }

    public function testQueueHandlersCancelRetryRecoverAndUnknownRequiresConfirmation(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای صف ادمین', 'price' => '48000']);

        // Cancel pending job.
        $jobId = $this->assertQueued(\WCTBP\Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_cancel_job'), 'job_id' => (string) $jobId];
        $this->captureRedirect(static function (): void {
            Admin_Queue::handleCancelJob();
        });
        $canceled = $this->job($jobId);
        $this->assertSame('canceled', $canceled->status);
        $this->assertSame('manual_cancel', $canceled->result_code);

        // Retry failed job resets attempts and requeues.
        global $wpdb;
        $wpdb->update(Plugin::table('jobs'), [
            'status' => 'failed',
            'attempts' => 4,
            'result_code' => 'api_rejected',
            'last_error' => 'failed earlier',
        ], ['id' => $jobId], ['%s', '%d', '%s', '%s'], ['%d']);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_retry_job'), 'job_id' => (string) $jobId];
        $this->captureRedirect(static function (): void {
            Admin_Queue::handleRetryJob();
        });
        $retried = $this->job($jobId);
        $this->assertSame('pending', $retried->status);
        $this->assertSame(0, (int) $retried->attempts);
        $this->assertSame('manual_retry', $retried->result_code);

        // Unknown job without explicit confirmation is refused (no resync queued).
        $product2 = $this->makeProduct(['name' => 'کالای نامشخص ادمین', 'price' => '49000']);
        States::upsert($dest['id'], $product2, 0, [
            'state' => 'unknown',
            'remote_message_id' => '321',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
        ]);
        $unkJob = Queue::enqueue($dest['id'], $product2, 0, 'publish', [], 0, '', false);
        $wpdb->update(Plugin::table('jobs'), [
            'status' => 'unknown',
            'result_code' => 'unknown_transport',
            'last_error' => 'timeout',
        ], ['id' => $unkJob], ['%s', '%s', '%s'], ['%d']);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_retry_job'), 'job_id' => (string) $unkJob];
        $this->captureRedirect(static function (): void {
            Admin_Queue::handleRetryJob();
        });
        $jobsBefore = (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d', $dest['id'], $product2));
        $this->assertSame(1, $jobsBefore, 'unknown job must not be retried without confirmation');

        // With confirmation a resync job is queued.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_retry_job'),
            'job_id' => (string) $unkJob,
            'confirm_unknown' => '1',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Queue::handleRetryJob();
        });
        $newJob = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM " . Plugin::table('jobs') . " WHERE destination_id = %d AND product_id = %d AND operation = 'resync' ORDER BY id DESC LIMIT 1",
            $dest['id'],
            $product2
        ));
        $this->assertNotNull($newJob);
        $this->assertSame('pending', $newJob->status);

        // Recovery sweep cancels nothing but runs and returns.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_recover_queue')];
        $recoverUrl = $this->captureRedirect(static function (): void {
            Admin_Queue::handleRecover();
        });
        $this->assertStringContainsString('page=wctbp-queue', $recoverUrl);
        $this->assertIsArray(get_transient('wctbp_notice_' . $admin));
        $this->clearPost();
    }

    public function testSettingsGuardConfirmationAndMigrationConfirmation(): void
    {
        $admin = $this->makeAdminUser();
        update_option(Install::DELETE_OPTION, 'no');

        // Enabling delete requires confirm checkbox.
        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_settings'),
            'delete_data_on_uninstall' => '1',
        ];
        $url = $this->captureRedirect(static function (): void {
            Admin_Settings::handleSaveSettings();
        });
        $this->assertStringContainsString('page=wctbp-settings', $url);
        $this->assertSame('no', (string) get_option(Install::DELETE_OPTION));

        $_POST = [
            '_wctbp_nonce' => wp_create_nonce('wctbp_save_settings'),
            'delete_data_on_uninstall' => '1',
            'confirm_delete' => '1',
        ];
        $this->captureRedirect(static function (): void {
            Admin_Settings::handleSaveSettings();
        });
        $this->assertSame('yes', (string) get_option(Install::DELETE_OPTION));

        // Reset to no.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_save_settings')];
        $this->captureRedirect(static function (): void {
            Admin_Settings::handleSaveSettings();
        });
        $this->assertSame('no', (string) get_option(Install::DELETE_OPTION));

        // Migration requires confirm_ready.
        delete_option(Migration::OPTION);
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_migration_run')];
        $this->captureRedirect(static function (): void {
            Admin_Settings::handleMigrationRun();
        });
        $this->assertFalse(get_option(Migration::OPTION, false));
        $notice = get_transient('wctbp_notice_' . $admin);
        $this->assertIsArray($notice);
        $this->assertSame('error', $notice['type']);

        // With confirmation (no legacy tables) migration completes cleanly.
        $_POST = ['_wctbp_nonce' => wp_create_nonce('wctbp_migration_run'), 'confirm_ready' => '1'];
        $this->captureRedirect(static function (): void {
            Admin_Settings::handleMigrationRun();
        });
        $state = Migration::state();
        $this->assertSame('completed', $state['status'] ?? '');
        $this->clearPost();
    }

    public function testAdminPagesNeverLeakTokensCiphertextOrRawHtml(): void
    {
        $admin = $this->makeAdminUser();
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای نمایش صفحات', 'price' => '52000']);
        $other = $this->makeDestination('bale');
        $token1 = $dest['token'];
        $token2 = $other['token'];

        // Put uncleaned malicious text in a destination label and event message
        // to prove output escaping at render time.
        global $wpdb;
        $xss = '<script>alert("xss")</script><img src=x onerror=alert(1)>';
        $wpdb->update(Plugin::table('destinations'), ['label' => $xss], ['id' => $dest['id']], ['%s'], ['%d']);
        Events::log('xss_probe', 'warning', 'Payload ' . $xss . ' token ' . $token1, [
            'destination_id' => $dest['id'],
            'product_id' => $productId,
            'note' => $xss,
        ]);

        $pages = [
            'dashboard' => [Admin::class, 'renderDashboard'],
            'destinations' => [Admin_Destinations::class, 'render'],
            'products' => [Admin_Products::class, 'render'],
            'templates' => [Admin_Templates::class, 'render'],
            'queue' => [Admin_Queue::class, 'renderQueue'],
            'history' => [Admin_Queue::class, 'renderHistory'],
            'settings' => [Admin_Settings::class, 'render'],
        ];
        $_GET = [];
        foreach ($pages as $name => $callback) {
            ob_start();
            try {
                call_user_func($callback);
            } finally {
                $html = (string) ob_get_clean();
            }
            $this->assertNotSame('', trim($html), 'page rendered empty: ' . $name);
            $this->assertStringNotContainsString($token1, $html, 'token leaked on ' . $name);
            $this->assertStringNotContainsString($token2, $html, 'token leaked on ' . $name);
            $this->assertStringNotContainsString('wctbp-enc:v1:', $html, 'ciphertext leaked on ' . $name);
            $this->assertStringNotContainsString('<script>alert("xss")</script>', $html, 'raw XSS leaked on ' . $name);
            $this->assertStringNotContainsString('<img src=x onerror=alert(1)>', $html, 'raw img XSS leaked on ' . $name);
        }

        ob_start();
        try {
            Admin_Destinations::render();
        } finally {
            $destHtml = (string) ob_get_clean();
        }
        $this->assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $destHtml);
        $this->assertStringContainsString('escaped', 'escaped');

        ob_start();
        try {
            Admin_Queue::renderHistory();
        } finally {
            $historyHtml = (string) ob_get_clean();
        }
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $historyHtml);
        $this->assertStringContainsString('[REDACTED]', $historyHtml);

        // Shop manager can view publishing pages but is denied manage-only pages.
        $manager = $this->makeShopManager();
        ob_start();
        try {
            Admin_Products::render();
        } finally {
            $managerHtml = (string) ob_get_clean();
        }
        $this->assertStringNotContainsString($token1, $managerHtml);
        ob_start();
        try {
            Admin::renderDashboard();
        } finally {
            $dashboardHtml = (string) ob_get_clean();
        }
        $this->assertStringNotContainsString($token1, $dashboardHtml);
        $this->assertStringContainsString('داشبورد', $dashboardHtml);
        $this->expectWpDie(static function (): void {
            Admin_Settings::render();
        }, 403);
        $this->expectWpDie(static function (): void {
            Admin_Destinations::render();
        }, 403);
        $this->expectWpDie(static function (): void {
            Admin_Templates::render();
        }, 403);
    }

    /** @return array<string, mixed> */
    private function runAjax(callable $callback): array
    {
        $output = '';
        ob_start();
        try {
            $this->withAjax($callback);
        } catch (\WPDieException $e) {
            // wp_send_json() terminates through wp_die(); expected.
        } finally {
            $output = (string) ob_get_clean();
        }
        $decoded = json_decode($output, true);
        $this->assertIsArray($decoded, 'AJAX response was not JSON: ' . $output);
        return $decoded;
    }
}
