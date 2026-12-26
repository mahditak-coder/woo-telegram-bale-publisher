<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Plugin;
use WCTBP\Publisher;
use WCTBP\Queue;
use WCTBP\States;

final class QueueTest extends IntegrationTestCase
{
    public function testTransientRateLimitRetriesWithBackoffThenSucceeds(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای محدودیت نرخ', 'price' => '55000']);
        $this->http->when('sendMessage', HttpMock::rateLimited(7));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 601]));

        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($jobId);

        $retry = $this->job($jobId);
        $this->assertSame('pending', $retry->status);
        $this->assertSame('rate_limited', $retry->result_code);
        $this->assertSame(1, (int) $retry->attempts);
        $this->assertNotEmpty($retry->last_error);
        $this->assertNotNull($retry->next_attempt_at);
        $delay = strtotime((string) $retry->next_attempt_at . ' UTC') - time();
        $this->assertGreaterThanOrEqual(5, $delay);
        $this->assertLessThanOrEqual(9, $delay);
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertSame('pending', $this->state($dest['id'], $productId)->state);

        global $wpdb;
        $wpdb->update(
            Plugin::table('jobs'),
            ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() - 5)],
            ['id' => $jobId],
            ['%s'],
            ['%d']
        );
        Queue::processJob($jobId);

        $done = $this->job($jobId);
        $this->assertSame('success', $done->status);
        $this->assertSame('ok', $done->result_code);
        $this->assertSame(2, (int) $done->attempts);
        $this->assertSame(2, $this->http->count('sendMessage'));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('601', $state->remote_message_id);

        $events = Events::recent(20, $dest['id']);
        $names = array_map(static fn ($e): string => (string) $e->event, $events);
        $this->assertContains('job_retry', $names);
        $this->assertContains('job_success', $names);
    }

    public function testRetryStopsAtMaxAttemptsAndMarksFailed(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای پایان تلاش', 'price' => '41000']);
        $this->http->when('sendMessage', HttpMock::rateLimited(5));
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        global $wpdb;
        $wpdb->update(Plugin::table('jobs'), ['max_attempts' => 1], ['id' => $jobId], ['%d'], ['%d']);

        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('failed', $job->status);
        $this->assertSame('rate_limited', $job->result_code);
        $this->assertNull($job->next_attempt_at);
        $this->assertSame('', (string) $job->lease_owner);
        $this->assertSame('failed', $this->state($dest['id'], $productId)->state);
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertContains('job_failed', array_map(static fn ($e): string => (string) $e->event, Events::recent(10, $dest['id'])));
    }

    public function testTimeoutProducesUnknownWithoutAutomaticRetry(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای نامشخص', 'price' => '61000']);
        $this->http->when('sendMessage', HttpMock::timeout());
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));

        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('unknown', $job->status);
        $this->assertSame('unknown_transport', $job->result_code);
        $this->assertSame(1, (int) $job->attempts);
        $this->assertNull($job->next_attempt_at);
        $this->assertNull($job->active_dedupe_key);
        $this->assertSame(1, $this->http->count('sendMessage'));

        $state = $this->state($dest['id'], $productId);
        $this->assertSame('unknown', $state->state);
        $this->assertNotEmpty($state->last_error);
        $this->assertSame('', (string) $state->remote_message_id);

        // Re-running the worker does not resend an unknown outcome.
        Queue::processJob($jobId);
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertSame(1, (int) $this->job($jobId)->attempts);
        $this->assertContains('job_unknown', array_map(static fn ($e): string => (string) $e->event, Events::recent(10, $dest['id'])));

        // Automatic sync refuses to touch unknown states; plain manual sync is
        // refused too and explicit resync is the confirmed manual path.
        $product = wc_get_product($productId);
        $product->set_regular_price('62000');
        $product->save();
        $auto = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, false);
        $this->assertTrue($auto['skipped'] ?? false);
        $this->assertSame('unknown', $auto['reason'] ?? '');
        $this->assertSame(1, $this->http->count('sendMessage'));

        $refused = Publisher::sync($productId, 0, $dest['id'], 'manual_review', 0, true);
        $this->assertFalse($refused['ok'] ?? true);
        $this->assertSame(1, $this->http->count('sendMessage'));

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 6011]));
        $manual = Publisher::resync($productId, 0, $dest['id']);
        $this->assertTrue($manual['queued'] ?? false, wp_json_encode($manual));
        $this->assertNotSame($jobId, (int) $manual['job_id']);
        $this->assertSame('resync', $this->job((int) $manual['job_id'])->operation);
        $this->assertNotSame((string) $this->job($jobId)->operation_id, (string) $this->job((int) $manual['job_id'])->operation_id);
        Queue::processJob((int) $manual['job_id']);
        $this->assertSame('published', $this->state($dest['id'], $productId)->state);
        $this->assertSame('6011', $this->state($dest['id'], $productId)->remote_message_id);
        $this->assertSame(2, $this->http->count('sendMessage'));
    }

    public function testServerErrorsAndUnreadableResponsesAreAmbiguousUnknown(): void
    {
        $dest = $this->makeDestination('telegram');

        $product1 = $this->makeProduct(['name' => 'خطای HTTP 500', 'price' => '11000']);
        $this->http->when('sendMessage', HttpMock::serverError());
        $job1 = $this->assertQueued(Publisher::sync($product1, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($job1);
        $this->assertSame('unknown', $this->job($job1)->status);
        $this->assertSame('ambiguous_http', $this->job($job1)->result_code);
        $this->assertSame('unknown', $this->state($dest['id'], $product1)->state);

        $product2 = $this->makeProduct(['name' => 'خطای API 500', 'price' => '12000']);
        $this->http->when('sendMessage', HttpMock::json(200, ['ok' => false, 'error_code' => 500, 'description' => 'Internal error']));
        $job2 = $this->assertQueued(Publisher::sync($product2, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($job2);
        $this->assertSame('unknown', $this->job($job2)->status);
        $this->assertSame('ambiguous_api_error', $this->job($job2)->result_code);
        $this->assertSame('unknown', $this->state($dest['id'], $product2)->state);

        $product3 = $this->makeProduct(['name' => 'پاسخ نامعتبر', 'price' => '13000']);
        $this->http->when('sendMessage', HttpMock::raw(200, '<html>not json</html>'));
        $job3 = $this->assertQueued(Publisher::sync($product3, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($job3);
        $this->assertSame('unknown', $this->job($job3)->status);
        $this->assertSame('invalid_response', $this->job($job3)->result_code);
        $this->assertSame('unknown', $this->state($dest['id'], $product3)->state);

        $this->assertSame(3, $this->http->count('sendMessage'));
        foreach ([$job1, $job2, $job3] as $jid) {
            $this->assertNull($this->job($jid)->next_attempt_at);
            $this->assertSame(1, (int) $this->job($jid)->attempts);
        }
    }

    public function testDefinitiveApiRejectionFailsWithoutRetry(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای ردشده', 'price' => '18000']);
        $this->http->when('sendMessage', HttpMock::json(200, [
            'ok' => false,
            'error_code' => 400,
            'description' => 'Bad Request: chat not found',
        ]));
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('failed', $job->status);
        $this->assertSame('api_rejected', $job->result_code);
        $this->assertStringContainsString('chat not found', (string) $job->last_error);
        $this->assertNull($job->next_attempt_at);
        $this->assertSame(1, $this->http->count('sendMessage'));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('failed', $state->state);
        $this->assertStringContainsString('chat not found', (string) $state->last_error);
    }

    public function testLeaseRecoveryMarksRunningJobUnknownAndReschedulesPending(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای Lease', 'price' => '19000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));

        global $wpdb;
        $wpdb->update(
            Plugin::table('jobs'),
            [
                'status' => 'running',
                'attempts' => 1,
                'lease_owner' => 'dead-worker',
                'lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 120),
                'updated_at' => gmdate('Y-m-d H:i:s', time() - 120),
            ],
            ['id' => $jobId],
            ['%s', '%d', '%s', '%s', '%s'],
            ['%d']
        );

        $pendingProduct = $this->makeProduct(['name' => 'کالای سررسیده', 'price' => '20000']);
        $pendingJob = $this->assertQueued(Publisher::sync($pendingProduct, 0, $dest['id'], 'manual', 0, true));
        $wpdb->update(
            Plugin::table('jobs'),
            ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() - 30)],
            ['id' => $pendingJob],
            ['%s'],
            ['%d']
        );
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('wctbp_process_job', [$pendingJob], WCTBP_AS_GROUP);
        } else {
            wp_clear_scheduled_hook('wctbp_process_job', [$pendingJob]);
        }

        $task = Queue::createTask('bulk', [
            'pairs' => [['product_id' => $pendingProduct, 'variation_id' => 0]],
            'destination_ids' => [$dest['id']],
            'operation' => 'sync',
        ]);
        $this->assertTrue($task['ok'] ?? false);
        $taskId = (int) $task['id'];
        $wpdb->update(
            Plugin::table('tasks'),
            ['status' => 'running', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 700)],
            ['id' => $taskId],
            ['%s', '%s'],
            ['%d']
        );

        Queue::recover();

        $expired = $this->job($jobId);
        $this->assertSame('unknown', $expired->status);
        $this->assertSame('lease_expired', $expired->result_code);
        $this->assertNull($expired->next_attempt_at);
        $this->assertNull($expired->active_dedupe_key);
        $this->assertSame('', (string) $expired->lease_owner);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('unknown', $state->state);
        $this->assertStringContainsString('Lease', (string) $state->last_error);
        $this->assertSame(0, $this->http->count('sendMessage'), 'recovery must never resend');
        $this->assertContains('job_lease_expired', array_map(static fn ($e): string => (string) $e->event, Events::recent(10, $dest['id'])));

        // Due pending job is still pending and rescheduled.
        $this->assertSame('pending', $this->job($pendingJob)->status);
        $scheduled = function_exists('as_has_scheduled_action')
            ? as_has_scheduled_action('wctbp_process_job', [$pendingJob], WCTBP_AS_GROUP)
            : (bool) wp_next_scheduled('wctbp_process_job', [$pendingJob]);
        $this->assertTrue((bool) $scheduled, 'recovery must reschedule due pending jobs');

        // Stale running task returns to pending.
        $taskRow = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('tasks') . ' WHERE id = %d', $taskId));
        $this->assertSame('pending', $taskRow->status);
    }

    public function testDedupeAndForceSupersedePendingJobs(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای صف', 'price' => '22000']);

        $id1 = Queue::enqueue($dest['id'], $productId, 0, 'publish', ['a' => 1], 0, 'dest:1:prod:1', false);
        $this->assertGreaterThan(0, $id1);
        $same = Queue::enqueue($dest['id'], $productId, 0, 'publish', ['a' => 2], 0, 'dest:1:prod:1', false);
        $this->assertSame($id1, $same);
        global $wpdb;
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d', $dest['id'], $productId)));

        $id2 = Queue::enqueue($dest['id'], $productId, 0, 'publish', ['a' => 3], 0, 'dest:1:prod:1', true);
        $this->assertGreaterThan(0, $id2);
        $this->assertNotSame($id1, $id2);
        $old = $this->job($id1);
        $this->assertSame('canceled', $old->status);
        $this->assertSame('superseded', $old->result_code);
        $this->assertNull($old->active_dedupe_key);
        $this->assertSame('pending', $this->job($id2)->status);
    }

    public function testNeedsReviewStateBlocksAutomaticButNotManualSync(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای بازبینی', 'price' => '23000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 555]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        States::upsert($dest['id'], $productId, 0, [
            'state' => 'needs_review',
            'last_error' => 'بررسی دستی لازم است',
        ]);
        $blocked = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, false);
        $this->assertTrue($blocked['ok']);
        $this->assertTrue($blocked['skipped'] ?? false);
        $this->assertSame('needs_review', $blocked['reason'] ?? '');
        $this->assertSame(1, $this->http->count('sendMessage'));

        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 555, 'text' => 'edited']));
        $manual = Publisher::sync($productId, 0, $dest['id'], 'manual_review', 0, true);
        $jobId = $this->assertQueued($manual);
        $this->assertSame('edit', $this->job($jobId)->operation, 'manual retry of a failed review with known remote id edits the same message');
        Queue::processJob($jobId);
        $this->assertSame('published', $this->state($dest['id'], $productId)->state);
        $this->assertSame('555', $this->state($dest['id'], $productId)->remote_message_id);
        $this->assertSame('555', $this->http->calls('editMessageText')[0]['body']['message_id']);
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertSame(1, $this->http->count('editMessageText'));
    }

    public function testRateLimitDefersSecondSendWithoutHttpCall(): void
    {
        add_filter('wctbp_rate_limits', static function (): array {
            return ['min_interval_ms' => 60000, 'max_per_minute' => 1000];
        }, 20, 3);
        try {
            $dest = $this->makeDestination('telegram');
            $p1 = $this->makeProduct(['name' => 'کالای اول', 'price' => '24000']);
            $p2 = $this->makeProduct(['name' => 'کالای دوم', 'price' => '25000']);
            $this->http->when('sendMessage', HttpMock::ok(['message_id' => 301]));
            $this->http->when('sendMessage', HttpMock::ok(['message_id' => 302]));

            $j1 = $this->assertQueued(Publisher::sync($p1, 0, $dest['id'], 'manual', 0, true));
            Queue::processJob($j1);
            $this->assertSame('success', $this->job($j1)->status);
            $this->assertSame(1, $this->http->count('sendMessage'));

            $j2 = $this->assertQueued(Publisher::sync($p2, 0, $dest['id'], 'manual', 0, true));
            Queue::processJob($j2);
            $deferred = $this->job($j2);
            $this->assertSame('pending', $deferred->status);
            $this->assertSame('rate_deferred', $deferred->result_code);
            $this->assertSame(0, (int) $deferred->attempts);
            $this->assertNotEmpty($deferred->next_attempt_at);
            $this->assertSame(1, $this->http->count('sendMessage'), 'deferred job must not call the API');
            $this->assertSame('pending', $this->state($dest['id'], $p2)->state);
        } finally {
            remove_all_filters('wctbp_rate_limits');
            add_filter('wctbp_rate_limits', [$this, 'fastRateLimits'], 10, 3);
        }

        global $wpdb;
        $wpdb->update(
            Plugin::table('jobs'),
            ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() - 5)],
            ['id' => $j2],
            ['%s'],
            ['%d']
        );
        Queue::processJob($j2);
        $this->assertSame('success', $this->job($j2)->status);
        $this->assertSame(2, $this->http->count('sendMessage'));
    }

    public function testBulkTaskProcessesChunksAndResumesFromPersistedCursor(): void
    {
        $dest = $this->makeDestination('telegram');
        $p1 = $this->makeProduct(['name' => 'گروهی ۱', 'price' => '10000']);
        $p2 = $this->makeProduct(['name' => 'گروهی ۲', 'price' => '11000']);

        $invalid = Queue::createTask('bulk', ['pairs' => [], 'destination_ids' => [$dest['id']]]);
        $this->assertFalse($invalid['ok']);
        $unknownType = Queue::createTask('campaign', ['pairs' => [['product_id' => $p1]], 'destination_ids' => [$dest['id']]]);
        $this->assertFalse($unknownType['ok']);

        $created = Queue::createTask('bulk', [
            'pairs' => [
                ['product_id' => $p1, 'variation_id' => 0],
                ['product_id' => $p2, 'variation_id' => 0],
            ],
            'destination_ids' => [$dest['id']],
            'operation' => 'sync',
        ]);
        $this->assertTrue($created['ok'] ?? false);
        $this->assertSame(2, $created['total']);
        $taskId = (int) $created['id'];

        Queue::processTask($taskId);
        $task = $this->getTask($taskId);
        $this->assertSame('completed', $task->status);
        $this->assertSame(2, (int) $task->cursor);
        $this->assertSame(2, (int) $task->processed);
        $this->assertSame(0, (int) $task->failed);
        $this->assertNull($task->last_error);

        global $wpdb;
        $jobCount = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id IN (%d, %d)',
            $dest['id'],
            $p1,
            $p2
        ));
        $this->assertSame(2, $jobCount);
        $names = array_map(static fn ($e): string => (string) $e->event, Events::recent(100));
        $this->assertContains('task_completed', $names);

        // Simulate a crashed/interrupted task with persisted cursor 1 of 3.
        $a = $this->makeProduct(['name' => 'ادامه ۱', 'price' => '12000']);
        $b = $this->makeProduct(['name' => 'ادامه ۲', 'price' => '13000']);
        $c = $this->makeProduct(['name' => 'ادامه ۳', 'price' => '14000']);
        $resume = Queue::createTask('bulk', [
            'pairs' => [
                ['product_id' => $a, 'variation_id' => 0],
                ['product_id' => $b, 'variation_id' => 0],
                ['product_id' => $c, 'variation_id' => 0],
            ],
            'destination_ids' => [$dest['id']],
            'operation' => 'sync',
        ]);
        $this->assertTrue($resume['ok'] ?? false);
        $resumeId = (int) $resume['id'];
        $this->assertSame(3, $resume['total']);
        $wpdb->update(
            Plugin::table('tasks'),
            ['cursor' => 1, 'processed' => 1, 'updated_at' => Plugin::nowUtc()],
            ['id' => $resumeId],
            ['%d', '%d', '%s'],
            ['%d']
        );
        Queue::processTask($resumeId);
        $resumed = $this->getTask($resumeId);
        $this->assertSame('completed', $resumed->status);
        $this->assertSame(3, (int) $resumed->cursor);
        $this->assertSame(3, (int) $resumed->processed);
        $this->assertSame(0, (int) $resumed->failed);
        $this->assertSame(0, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d',
            $dest['id'],
            $a
        )), 'resumed task must not redo pairs before cursor');
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d',
            $dest['id'],
            $b
        )));
        $this->assertSame(1, (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d',
            $dest['id'],
            $c
        )));

        // Failure in one pair is counted and does not abort the task.
        $failedTask = Queue::createTask('bulk', [
            'pairs' => [['product_id' => 999999, 'variation_id' => 0]],
            'destination_ids' => [$dest['id']],
            'operation' => 'sync',
        ]);
        $this->assertTrue($failedTask['ok'] ?? false);
        Queue::processTask((int) $failedTask['id']);
        $row = $this->getTask((int) $failedTask['id']);
        $this->assertSame('completed', $row->status);
        $this->assertSame(1, (int) $row->failed);
        $this->assertNotEmpty((string) $row->last_error);
    }

    public function testDestinationLockContentionLeavesJobPendingWithoutAttemptOrApiCall(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای قفل مقصد', 'price' => '26000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        $conn = $this->secondConnection();
        $lockName = 'wctbp_dest_' . $dest['id'];
        add_filter('wctbp_destination_lock_timeout', '__return_zero', 10, 2);
        try {
            $this->holdLock($conn, $lockName);
            Queue::processJob($jobId);
        } finally {
            $this->releaseLockOn($conn, $lockName);
            $conn->close();
            remove_filter('wctbp_destination_lock_timeout', '__return_zero', 10);
        }

        $blocked = $this->job($jobId);
        $this->assertSame('pending', $blocked->status);
        $this->assertSame(0, (int) $blocked->attempts, 'lock contention must not consume an attempt');
        $this->assertSame('', (string) $blocked->result_code);
        $this->assertNotNull($blocked->next_attempt_at);
        $this->assertSame(0, $this->http->count('sendMessage'));
        $this->assertSame('pending', $this->state($dest['id'], $productId)->state);

        global $wpdb;
        $wpdb->update(
            Plugin::table('jobs'),
            ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() - 5)],
            ['id' => $jobId],
            ['%s'],
            ['%d']
        );
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 2601]));
        Queue::processJob($jobId);
        $this->assertSame('success', $this->job($jobId)->status);
        $this->assertSame('2601', $this->state($dest['id'], $productId)->remote_message_id);
    }

    public function testRecoverySkipsRunningJobAndStaleTaskHeldByLiveWorkers(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای کارگر زنده', 'price' => '27000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        $wpdb->update(
            Plugin::table('jobs'),
            [
                'status' => 'running',
                'attempts' => 1,
                'lease_owner' => 'live-worker',
                'lease_expires_at' => gmdate('Y-m-d H:i:s', time() - 30),
            ],
            ['id' => $jobId],
            ['%s', '%d', '%s', '%s'],
            ['%d']
        );
        $task = Queue::createTask('bulk', [
            'pairs' => [['product_id' => $productId, 'variation_id' => 0]],
            'destination_ids' => [$dest['id']],
            'operation' => 'sync',
        ]);
        $this->assertTrue($task['ok'] ?? false);
        $taskId = (int) $task['id'];
        $wpdb->update(
            Plugin::table('tasks'),
            ['status' => 'running', 'updated_at' => gmdate('Y-m-d H:i:s', time() - 700)],
            ['id' => $taskId],
            ['%s', '%s'],
            ['%d']
        );

        $conn = $this->secondConnection();
        $jobLock = 'wctbp_job_' . $jobId;
        $taskLock = 'wctbp_task_' . $taskId;
        try {
            $this->holdLock($conn, $jobLock);
            $this->holdLock($conn, $taskLock);
            Queue::recover();
            $this->assertSame('running', $this->job($jobId)->status, 'a live worker job lock must prevent lease reclassification');
            $this->assertSame('running', $this->getTask($taskId)->status, 'a live worker task lock must prevent stale reset');
            $this->assertSame('pending', $this->state($dest['id'], $productId)->state);
            $this->assertSame(0, $this->http->count('sendMessage'));

            $this->releaseLockOn($conn, $jobLock);
            Queue::recover();
            $expired = $this->job($jobId);
            $this->assertSame('unknown', $expired->status);
            $this->assertSame('lease_expired', $expired->result_code);
            $this->assertSame('unknown', $this->state($dest['id'], $productId)->state);
            $this->assertSame('running', $this->getTask($taskId)->status, 'task lock still held by live worker');

            $this->releaseLockOn($conn, $taskLock);
            Queue::recover();
            $this->assertSame('pending', $this->getTask($taskId)->status);
        } finally {
            $this->releaseLockOn($conn, $jobLock);
            $this->releaseLockOn($conn, $taskLock);
            $conn->close();
        }
    }

    public function testDestinationInactiveOrDeletedRaceFailsJobWithoutApiAndPreservesState(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای مقصد غیرفعال', 'price' => '28000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        global $wpdb;
        // Simulate a race where the destination was switched off after enqueue
        // but before cancellation logic ran.
        $wpdb->update(Plugin::table('destinations'), ['is_active' => 0], ['id' => $dest['id']], ['%d'], ['%d']);
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('failed', $job->status);
        $this->assertSame('destination_inactive', $job->result_code);
        $this->assertSame(0, $this->http->count('sendMessage'));
        $this->assertSame('pending', $this->state($dest['id'], $productId)->state, 'skip_state must preserve the queued state for review');

        $dest2 = $this->makeDestination('telegram');
        $product2 = $this->makeProduct(['name' => 'کالای مقصد حذف‌شده', 'price' => '29000']);
        $job2 = $this->assertQueued(Publisher::sync($product2, 0, $dest2['id'], 'manual', 0, true));
        $wpdb->delete(Plugin::table('destinations'), ['id' => $dest2['id']], ['%d']);
        Queue::processJob($job2);
        $missing = $this->job($job2);
        $this->assertSame('failed', $missing->status);
        $this->assertSame('destination_missing', $missing->result_code);
        $this->assertSame(0, $this->http->count('sendMessage'));
    }

    public function testTransportTimeoutContainingTokenIsRedactedFromJobStateAndEvents(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $token = $dest['token'];
        $productId = $this->makeProduct(['name' => 'کالای نشت توکن', 'price' => '30000']);
        $this->http->handler('sendMessage', static function () use ($token): \WP_Error {
            return new \WP_Error('http_request_failed', 'cURL error 28: timed out for https://api.telegram.org/bot' . $token . '/sendMessage');
        });
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('unknown', $job->status);
        $this->assertStringNotContainsString($token, (string) $job->last_error);
        $this->assertStringContainsString('[REDACTED]', (string) $job->last_error);
        $state = $this->state($dest['id'], $productId);
        $this->assertStringNotContainsString($token, (string) $state->last_error);
        foreach (Events::recent(10, $dest['id']) as $event) {
            $this->assertStringNotContainsString($token, (string) $event->message);
            $this->assertStringNotContainsString($token, (string) $event->context_json);
        }
        $allEvents = (string) wp_json_encode($wpdb->get_results('SELECT * FROM ' . Plugin::table('events'), ARRAY_A));
        $this->assertStringNotContainsString($token, $allEvents);
    }

    private function getTask(int $id): object
    {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . Plugin::table('tasks') . ' WHERE id = %d', $id));
        $this->assertNotNull($row);
        return $row;
    }
}
