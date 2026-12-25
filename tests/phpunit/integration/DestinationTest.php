<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Crypto;
use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Plugin;
use WCTBP\Publisher;
use WCTBP\Providers;
use WCTBP\Queue;
use WCTBP\States;

final class DestinationTest extends IntegrationTestCase
{
    public function testDestinationsSaveEncryptedTokensAndValidateInput(): void
    {
        global $wpdb;
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $table = \WCTBP\Plugin::table('destinations');

        foreach ([$telegram, $bale] as $dest) {
            $row = Destinations::get($dest['id']);
            $this->assertNotNull($row);
            $this->assertStringStartsWith('wctbp-enc:v1:', (string) $row->credentials_enc);
            $this->assertStringNotContainsString($dest['token'], (string) $row->credentials_enc);
            $this->assertSame($dest['token'], Crypto::decrypt((string) $row->credentials_enc));
            $this->assertSame($dest['token'], Destinations::token($dest['id']));
            $this->assertTrue(Destinations::tokenConfigured($row));
            $settings = Destinations::settings($row);
            $this->assertSame('label', $settings['out_of_stock_action']);
            $this->assertSame(0, $settings['default_template_id']);
        }

        // Full row scan must never contain the plaintext token anywhere.
        $dump = (string) wp_json_encode($wpdb->get_results("SELECT * FROM {$table}", ARRAY_A));
        $this->assertStringNotContainsString($telegram['token'], $dump);
        $this->assertStringNotContainsString($bale['token'], $dump);

        // Validation failures.
        $badProvider = Destinations::save(['provider' => 'whatsapp', 'label' => 'X', 'chat_id' => '@valid_channel', 'token' => 'abcdefghijklmno']);
        $this->assertFalse($badProvider['ok']);
        $badChat = Destinations::save(['provider' => 'telegram', 'label' => 'X', 'chat_id' => 'bad chat id!', 'token' => 'abcdefghijklmno']);
        $this->assertFalse($badChat['ok']);
        $missingToken = Destinations::save(['provider' => 'telegram', 'label' => 'X', 'chat_id' => '@new_unique_channel', 'token' => '']);
        $this->assertFalse($missingToken['ok']);
        $badToken = Destinations::save(['provider' => 'telegram', 'label' => 'X', 'chat_id' => '@new_unique_channel', 'token' => 'short']);
        $this->assertFalse($badToken['ok']);
        $badTokenChars = Destinations::save(['provider' => 'telegram', 'label' => 'X', 'chat_id' => '@new_unique_channel', 'token' => 'abc def ghi jkl']);
        $this->assertFalse($badTokenChars['ok']);
        $emptyLabel = Destinations::save(['provider' => 'telegram', 'label' => '', 'chat_id' => '@new_unique_channel', 'token' => 'abcdefghijklmno']);
        $this->assertFalse($emptyLabel['ok']);

        // Duplicate provider+chat id is rejected.
        $duplicate = Destinations::save([
            'provider' => $telegram['provider'],
            'label' => 'Duplicate',
            'chat_id' => $telegram['chat_id'],
            'token' => 'another_token_value_123456',
        ]);
        $this->assertFalse($duplicate['ok']);

        // Invalid provider change on existing destination is rejected.
        $changeProvider = Destinations::save([
            'id' => $telegram['id'],
            'provider' => 'bale',
            'label' => 'Changed',
            'chat_id' => $telegram['chat_id'],
            'token' => '',
            'is_active' => true,
        ]);
        $this->assertFalse($changeProvider['ok']);
    }

    public function testUpdatingDestinationWithEmptyTokenKeepsStoredSecretAndVerifiedFlagReset(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $this->telegramBasics();
        $provider = Providers::get('telegram');
        $this->assertNotNull($provider);
        $this->assertTrue($provider->test($this->row($dest['id']), $dest['token'])['ok']);
        Destinations::recordTest($dest['id'], true, 'verified', 'ok');
        $before = Destinations::get($dest['id']);
        $this->assertNotNull($before);
        $this->assertNotEmpty($before->verified_at);

        $updated = Destinations::save([
            'id' => $dest['id'],
            'provider' => 'telegram',
            'label' => 'Renamed Destination',
            'chat_id' => $dest['chat_id'],
            'token' => '',
            'is_active' => true,
            'auto_publish_new' => true,
            'out_of_stock_action' => 'bogus-action',
            'default_template_id' => 0,
        ]);
        $this->assertTrue($updated['ok'] ?? false);
        $after = Destinations::get($dest['id']);
        $this->assertSame('Renamed Destination', $after->label);
        $this->assertSame($dest['token'], Destinations::token($dest['id']));
        $this->assertSame('label', Destinations::settings($after)['out_of_stock_action']);
        $this->assertSame(1, (int) $after->auto_publish_new);
        $this->assertNotEmpty($after->verified_at, 'editing label only keeps prior verification');
        $this->assertSame((string) $before->credentials_enc, (string) $after->credentials_enc);

        // Changing chat_id invalidates verification.
        $chatChanged = Destinations::save([
            'id' => $dest['id'],
            'provider' => 'telegram',
            'label' => 'Renamed Destination',
            'chat_id' => '@new_chat_' . substr(md5((string) mt_rand()), 0, 6),
            'token' => '',
            'is_active' => true,
        ]);
        $this->assertTrue($chatChanged['ok'] ?? false);
        $afterChat = Destinations::get($dest['id']);
        $this->assertNull($afterChat->verified_at);
        $this->assertSame('unverified', $afterChat->last_test_status);
        $this->assertSame($dest['token'], Destinations::token($dest['id']));
    }

    public function testTelegramConnectionTestUsesAllChecksAndHonestBaleBehavior(): void
    {
        $telegram = $this->makeDestination('telegram');
        $this->telegramBasics();
        $provider = Providers::get('telegram');
        $this->assertNotNull($provider);
        $result = $provider->test($this->row($telegram['id']), $telegram['token']);
        $this->assertTrue($result['ok']);
        $this->assertSame('verified', $result['status']);
        $this->assertStringContainsString('phpunit_test_bot', $result['message']);
        $this->assertStringContainsString('PHPUnit Test Channel', $result['message']);
        $this->assertStringContainsString('getChatMember', implode(',', array_column($this->http->requests, 'method')) . '');
        $this->assertCount(3, $this->http->requests);
        $this->assertStringStartsWith('https://api.telegram.org/bot' . $telegram['token'] . '/getMe', $this->http->requests[0]['url']);
        $this->assertStringContainsString('getChatMember', $this->http->requests[2]['url']);

        Destinations::recordTest($telegram['id'], true, 'verified', $result['message']);
        $row = Destinations::get($telegram['id']);
        $this->assertSame('verified', $row->last_test_status);
        $this->assertNotEmpty($row->verified_at);
        $this->assertNotEmpty($row->last_tested_at);

        // Bot left the channel -> honest failure.
        $this->http->reset();
        $this->http->when('getMe', HttpMock::ok(['id' => 123456789, 'username' => 'phpunit_test_bot']));
        $this->http->when('getChat', HttpMock::ok(['title' => 'PHPUnit Test Channel']));
        $this->http->when('getChatMember', HttpMock::ok(['status' => 'left']));
        $left = $provider->test($this->row($telegram['id']), $telegram['token']);
        $this->assertFalse($left['ok']);
        $this->assertSame('failed', $left['status']);
        Destinations::recordTest($telegram['id'], false, 'failed', $left['message']);
        $row = Destinations::get($telegram['id']);
        $this->assertNull($row->verified_at);
        $this->assertSame('failed', $row->last_test_status);

        // Bale documents getChatMember in its official Bot API docs, so the
        // real connection test requests it and reports confirmed membership.
        $bale = $this->makeDestination('bale');
        $this->http->reset();
        $this->baleBasics();
        $baleProvider = Providers::get('bale');
        $this->assertNotNull($baleProvider);
        $baleResult = $baleProvider->test($this->row($bale['id']), $bale['token']);
        $this->assertTrue($baleResult['ok']);
        $this->assertSame('verified', $baleResult['status']);
        $methods = array_column($this->http->requests, 'method');
        $this->assertSame(['getMe', 'getChat', 'getChatMember'], $methods);
        $this->assertStringContainsString('bale_phpunit_bot', $baleResult['message']);
        $this->assertStringContainsString('Bale PHPUnit Channel', $baleResult['message']);
        $this->assertStringContainsString('تأیید شد', $baleResult['message']);
        foreach ($this->http->requests as $request) {
            $this->assertStringStartsWith('https://tapi.bale.ai/bot' . $bale['token'] . '/', $request['url']);
        }
    }

    public function testBaleConnectionTestHandlesUnsupportedGetChatMemberGracefully(): void
    {
        $bale = $this->makeDestination('bale');
        $this->http->when('getMe', HttpMock::ok(['id' => 987654321, 'username' => 'bale_phpunit_bot']));
        $this->http->when('getChat', HttpMock::ok(['id' => 123456789, 'title' => 'Bale PHPUnit Channel']));
        // Empty 404 body is classified as an unsupported endpoint (no JSON description).
        $this->http->when('getChatMember', HttpMock::raw(404, ''));
        $provider = Providers::get('bale');
        $this->assertNotNull($provider);
        $result = $provider->test($this->row($bale['id']), $bale['token']);
        $this->assertTrue($result['ok']);
        $this->assertSame('verified', $result['status']);
        $this->assertSame(['getMe', 'getChat', 'getChatMember'], array_column($this->http->requests, 'method'));
        $this->assertStringContainsString('ارائه نکرد', $result['message']);
        $this->assertStringNotContainsString('تأیید شد', $result['message']);
    }

    public function testTamperedTokenRequiresReconnectAndBlocksActivationAndDelivery(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $table = Plugin::table('destinations');
        $originalEnc = (string) Destinations::get($dest['id'])->credentials_enc;
        $tampered = 'wctbp-enc:v1:' . base64_encode(str_repeat("\x00", 60));
        $wpdb->update(
            $table,
            [
                'is_active' => 0,
                'verified_at' => Plugin::nowUtc(),
                'last_test_status' => 'verified',
                'credentials_enc' => $tampered,
            ],
            ['id' => $dest['id']],
            ['%d', '%s', '%s', '%s'],
            ['%d']
        );
        $row = $this->row($dest['id']);
        $this->assertSame('', Destinations::token($dest['id']));
        $this->assertFalse(Destinations::tokenConfigured($row));
        $this->assertSame('needs_reconnect', Destinations::connectionStatus($row));

        // Activation is rejected while the stored token cannot be decrypted.
        $activate = Destinations::setActive($dest['id'], true);
        $this->assertFalse($activate['ok'] ?? true);
        $this->assertStringContainsString('قابل رمزگشایی نیست', (string) $activate['error']);
        $this->assertSame(0, (int) $this->row($dest['id'])->is_active);

        // Saving metadata without supplying a new token is rejected.
        $saveWithoutToken = Destinations::save([
            'id' => $dest['id'],
            'provider' => 'telegram',
            'label' => 'Changed Label',
            'chat_id' => $dest['chat_id'],
            'token' => '',
            'is_active' => true,
        ]);
        $this->assertFalse($saveWithoutToken['ok']);
        $this->assertSame($tampered, (string) $this->row($dest['id'])->credentials_enc);

        // A stale test result for old credentials must never mark the tampered row verified.
        $wpdb->update($table, ['last_test_status' => 'needs_reconnect', 'verified_at' => null], ['id' => $dest['id']], ['%s', '%s'], ['%d']);
        Destinations::recordTest($dest['id'], true, 'verified', 'stale', '', $originalEnc);
        $this->assertSame('needs_reconnect', $this->row($dest['id'])->last_test_status);
        $this->assertNull($this->row($dest['id'])->verified_at);

        // Supplying a new token recovers the destination and resets verification.
        $newToken = '123456789:AA_new_token_for_reconnect_test_12345';
        $saved = Destinations::save([
            'id' => $dest['id'],
            'provider' => 'telegram',
            'label' => 'Reconnected',
            'chat_id' => $dest['chat_id'],
            'token' => $newToken,
            'is_active' => false,
        ]);
        $this->assertTrue($saved['ok'] ?? false, (string) ($saved['error'] ?? ''));
        $reconnected = $this->row($dest['id']);
        $this->assertSame($newToken, Destinations::token($dest['id']));
        $this->assertSame('unverified', $reconnected->last_test_status);
        $this->assertNull($reconnected->verified_at);
        $this->assertTrue(Destinations::setActive($dest['id'], true)['ok'] ?? false);

        // A queued job hitting an undecryptable token fails closed and marks the
        // destination for reconnect without making any API request.
        $productId = $this->makeProduct(['name' => 'کالای توکن خراب', 'price' => '31000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        $wpdb->update($table, ['credentials_enc' => $tampered], ['id' => $dest['id']], ['%s'], ['%d']);
        Queue::processJob($jobId);
        $job = $this->job($jobId);
        $this->assertSame('failed', $job->status);
        $this->assertSame('token_unavailable', $job->result_code);
        $this->assertSame(0, $this->http->count('sendMessage'));
        $after = $this->row($dest['id']);
        $this->assertSame('needs_reconnect', Destinations::connectionStatus($after));
        $this->assertSame('needs_reconnect', $after->last_test_status);
        $this->assertNull($after->verified_at);
        $this->assertSame('failed', $this->state($dest['id'], $productId)->state);
    }

    public function testDestinationMutationLocksBlockConcurrentRequests(): void
    {
        $dest = $this->makeDestination('telegram');
        $conn = $this->secondConnection();
        $lockName = 'wctbp_dest_' . $dest['id'];
        add_filter('wctbp_destination_lock_timeout', '__return_zero', 10, 2);
        try {
            $this->holdLock($conn, $lockName);

            $save = Destinations::save([
                'id' => $dest['id'],
                'provider' => 'telegram',
                'label' => 'Blocked Rename',
                'chat_id' => $dest['chat_id'],
                'token' => '',
                'is_active' => true,
            ]);
            $this->assertFalse($save['ok']);
            $this->assertStringContainsString('در حال پردازش', (string) $save['error']);
            $this->assertNotSame('Blocked Rename', $this->row($dest['id'])->label);

            $toggle = Destinations::setActive($dest['id'], false);
            $this->assertFalse($toggle['ok']);
            $this->assertStringContainsString('در حال پردازش', (string) $toggle['error']);
            $this->assertSame(1, (int) $this->row($dest['id'])->is_active);

            $delete = Destinations::delete($dest['id']);
            $this->assertFalse($delete['ok']);
            $this->assertStringContainsString('در حال پردازش', (string) $delete['error']);
            $this->assertNotNull(Destinations::get($dest['id']));
        } finally {
            $this->releaseLockOn($conn, $lockName);
            $conn->close();
            remove_filter('wctbp_destination_lock_timeout', '__return_zero', 10);
        }

        // Once the contention clears the same mutations succeed normally.
        $toggle = Destinations::setActive($dest['id'], false);
        $this->assertTrue($toggle['ok'] ?? false);
        $this->assertSame(0, (int) $this->row($dest['id'])->is_active);
        $delete = Destinations::delete($dest['id']);
        $this->assertTrue($delete['ok'] ?? false);
        $this->assertNull(Destinations::get($dest['id']));
    }

    public function testDeletingDestinationMarksRunningJobUnknownInsteadOfCanceling(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای حذف مقصد', 'price' => '33000']);
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        $wpdb->update(
            Plugin::table('jobs'),
            [
                'status' => 'running',
                'attempts' => 1,
                'lease_owner' => 'live-worker',
                'lease_expires_at' => gmdate('Y-m-d H:i:s', time() + 300),
                'active_dedupe_key' => 'dest:' . $dest['id'] . ':prod:' . $productId . ':var:0',
            ],
            ['id' => $jobId],
            ['%s', '%d', '%s', '%s', '%s'],
            ['%d']
        );
        States::upsert($dest['id'], $productId, 0, ['state' => 'pending']);

        $deleted = Destinations::delete($dest['id']);
        $this->assertTrue($deleted['ok'] ?? false);
        $job = $this->job($jobId);
        $this->assertSame('unknown', $job->status, 'a running job with unknown remote outcome must stay visible for review');
        $this->assertSame('destination_deleted_ambiguous', $job->result_code);
        $this->assertNull($job->active_dedupe_key);
        $this->assertNull($job->next_attempt_at);
        $this->assertNull($this->state($dest['id'], $productId));
        $this->assertNull(Destinations::get($dest['id']));
    }

    public function testFailedTestAndEventsNeverLeakTokens(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $token = $dest['token'];
        $this->http->when('getMe', HttpMock::json(401, [
            'ok' => false,
            'error_code' => 401,
            'description' => 'Unauthorized: token ' . $token . ' is invalid',
        ]));
        $provider = Providers::get('telegram');
        $result = $provider->test($this->row($dest['id']), $token);
        $this->assertFalse($result['ok']);
        $this->assertStringNotContainsString($token, $result['message']);
        $this->assertStringContainsString('[REDACTED]', $result['message']);
        Destinations::recordTest($dest['id'], false, 'failed', $result['message']);

        Events::log('test_event', 'error', 'Failed with token ' . $token, [
            'destination_id' => $dest['id'],
            'token' => $token,
            'nested' => ['authorization' => 'Bearer ' . $token, 'safe' => 'visible'],
        ]);

        $row = Destinations::get($dest['id']);
        $this->assertStringNotContainsString($token, (string) $row->last_test_message);
        $events = Events::recent(10, $dest['id']);
        $this->assertNotEmpty($events);
        foreach ($events as $event) {
            $this->assertStringNotContainsString($token, (string) $event->message);
            $this->assertStringNotContainsString($token, (string) $event->context_json);
            $this->assertStringNotContainsString('wctbp-enc:v1:', (string) $event->context_json);
        }
        $latest = $events[0];
        $context = json_decode((string) $latest->context_json, true);
        $this->assertSame('[REDACTED]', $context['token']);
        $this->assertSame('[REDACTED]', $context['nested']['authorization']);
        $this->assertSame('visible', $context['nested']['safe']);

        $allEvents = (string) wp_json_encode($wpdb->get_results('SELECT * FROM ' . \WCTBP\Plugin::table('events'), ARRAY_A));
        $this->assertStringNotContainsString($token, $allEvents);
    }

    public function testDisableCancelsPendingJobsAndDeleteRemovesOwnStateButKeepsEvents(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $other = $this->makeDestination('bale');
        $productId = $this->makeProduct();

        $queued = Publisher::sync($productId, 0, $dest['id'], 'manual_test', 0, true);
        $jobId = $this->assertQueued($queued);
        $this->assertSame('pending', $this->job($jobId)->status);

        Destinations::setActive($dest['id'], false);
        $this->assertSame(0, (int) Destinations::get($dest['id'])->is_active);
        $canceled = $this->job($jobId);
        $this->assertSame('canceled', $canceled->status);
        $this->assertSame('destination_disabled', $canceled->result_code);
        $this->assertNull($canceled->active_dedupe_key);

        // Reactivate and seed state on both destinations.
        Destinations::setActive($dest['id'], true);
        States::upsert($dest['id'], $productId, 0, [
            'state' => 'published',
            'remote_message_id' => '501',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
            'last_fingerprint' => 'abc',
        ]);
        States::upsert($other['id'], $productId, 0, [
            'state' => 'published',
            'remote_message_id' => '777',
            'remote_kind' => 'text',
            'remote_media_identity' => 'text',
        ]);
        Events::log('dest_keep_event', 'info', 'event must survive destination delete', ['destination_id' => $dest['id']]);
        $pendingUnpublish = Publisher::unpublish($productId, 0, $dest['id'], false, true, 'manual');
        $unpublishJob = $this->assertQueued($pendingUnpublish);

        $deleted = Destinations::delete($dest['id']);
        $this->assertTrue($deleted['ok'] ?? false);
        $this->assertNull(Destinations::get($dest['id']));
        $this->assertNull($this->state($dest['id'], $productId));
        $this->assertSame('canceled', $this->job($unpublishJob)->status);
        $this->assertSame('destination_deleted', $this->job($unpublishJob)->result_code);

        $remainingEvent = (int) $wpdb->get_var($wpdb->prepare(
            'SELECT COUNT(*) FROM ' . \WCTBP\Plugin::table('events') . " WHERE event = 'dest_keep_event' AND destination_id = %d",
            $dest['id']
        ));
        $this->assertSame(1, $remainingEvent, 'event history must be preserved after destination deletion');
        $this->assertNotNull($this->state($other['id'], $productId), 'other destination state must be untouched');
        $this->assertSame('777', $this->state($other['id'], $productId)->remote_message_id);
        $this->assertSame('', Destinations::token($dest['id']));
        $this->assertFalse(Destinations::tokenConfigured((object) ['credentials_enc' => '']));

        $missing = Destinations::delete(999999);
        $this->assertFalse($missing['ok']);
    }

    private function row(int $id): object
    {
        $row = Destinations::get($id);
        $this->assertNotNull($row);
        return $row;
    }
}
