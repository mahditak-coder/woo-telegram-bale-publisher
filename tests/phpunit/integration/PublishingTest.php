<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Destinations;
use WCTBP\Events;
use WCTBP\Hooks;
use WCTBP\Message;
use WCTBP\Publisher;
use WCTBP\Queue;
use WCTBP\States;

final class PublishingTest extends IntegrationTestCase
{
    public function testPublishSimpleProductToTelegramAndBaleCreatesStatePerDestination(): void
    {
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $productId = $this->makeProduct([
            'name' => 'کالای آزمایشی انتشار',
            'regular_price' => '250000',
            'price' => '220000',
            'short_description' => 'توضیح کوتاه محصول آزمایشی',
            'sku' => 'TEST-SKU-1',
        ]);

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 501]));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 777]));

        $render = Publisher::render($productId, 0, $telegram['id']);
        $this->assertTrue($render['ok'] ?? false);
        $this->assertSame('text', $render['mode']);
        $this->assertStringContainsString('کالای آزمایشی انتشار', (string) $render['text']);
        $this->assertStringContainsString('utm_source=wctbp_telegram', (string) $render['link']);
        $this->assertSame(64, strlen((string) $render['fingerprint']));

        $tgJob = $this->assertQueued(Publisher::sync($productId, 0, $telegram['id'], 'manual', 0, true));
        $baleJob = $this->assertQueued(Publisher::sync($productId, 0, $bale['id'], 'manual', 0, true));
        $this->assertSame('publish', $this->job($tgJob)->operation);
        $this->assertSame('publish', $this->job($baleJob)->operation);

        Queue::processJob($tgJob);
        Queue::processJob($baleJob);

        $tgJobRow = $this->job($tgJob);
        $baleJobRow = $this->job($baleJob);
        $this->assertSame('success', $tgJobRow->status);
        $this->assertSame('ok', $tgJobRow->result_code);
        $this->assertSame('501', $tgJobRow->external_id);
        $this->assertSame('success', $baleJobRow->status);
        $this->assertSame('777', $baleJobRow->external_id);

        $tgState = $this->state($telegram['id'], $productId);
        $baleState = $this->state($bale['id'], $productId);
        $this->assertSame('published', $tgState->state);
        $this->assertSame('501', $tgState->remote_message_id);
        $this->assertSame('text', $tgState->remote_kind);
        $this->assertSame('text', $tgState->remote_media_identity);
        $this->assertSame($render['fingerprint'], $tgState->last_fingerprint);
        $this->assertSame('published', $baleState->state);
        $this->assertSame('777', $baleState->remote_message_id);

        $this->assertCount(2, $this->http->requests);
        $tgRequest = $this->http->requests[0];
        $this->assertStringStartsWith('https://api.telegram.org/bot' . $telegram['token'] . '/sendMessage', $tgRequest['url']);
        $this->assertSame($telegram['chat_id'], $tgRequest['body']['chat_id']);
        $this->assertSame('HTML', $tgRequest['body']['parse_mode']);
        $this->assertStringContainsString('کالای آزمایشی انتشار', $tgRequest['body']['text']);
        $this->assertStringContainsString('220,000', $tgRequest['body']['text']);
        $this->assertStringNotContainsString(Message::anchor((string) $render['link'], 'telegram'), $tgRequest['body']['text']);
        $tgVisible = Message::visibleText((string) $tgRequest['body']['text'], 'telegram');
        $this->assertStringNotContainsString('http', $tgVisible);
        $this->assertStringNotContainsString('utm_source', $tgVisible);
        $this->assertStringContainsString('ثبت سفارش', $tgVisible);
        $markup = json_decode((string) $tgRequest['body']['reply_markup'], true);
        $this->assertSame(
            $render['link'],
            $markup['inline_keyboard'][0][0]['url']
        );
        $this->assertSame('مشاهده محصول و ثبت سفارش', $markup['inline_keyboard'][0][0]['text']);
        $baleRequest = $this->http->requests[1];
        $this->assertStringStartsWith('https://tapi.bale.ai/bot' . $bale['token'] . '/sendMessage', $baleRequest['url']);
        $baleRender = Publisher::render($productId, 0, $bale['id']);
        $this->assertTrue($baleRender['ok'] ?? false);
        $this->assertStringContainsString('utm_source=wctbp_bale', (string) $baleRender['link']);
        $this->assertArrayNotHasKey('parse_mode', $baleRequest['body']);
        $this->assertStringNotContainsString('[مشاهده محصول](', $baleRequest['body']['text']);
        $baleVisible = Message::visibleText((string) $baleRequest['body']['text'], 'bale');
        $this->assertStringNotContainsString('http', $baleVisible);
        $this->assertStringNotContainsString('utm_source', $baleVisible);
        $this->assertStringContainsString('ثبت سفارش', $baleVisible);
        $this->assertStringContainsString('220,000', $baleRequest['body']['text']);
        $baleMarkup = json_decode((string) $baleRequest['body']['reply_markup'], true);
        $this->assertSame($baleRender['link'], $baleMarkup['inline_keyboard'][0][0]['url']);
        $this->assertSame('مشاهده محصول و ثبت سفارش', $baleMarkup['inline_keyboard'][0][0]['text']);

        // Second identical sync is a no-op (idempotent, no duplicate send).
        $again = Publisher::sync($productId, 0, $telegram['id'], 'manual', 0, true);
        $this->assertTrue($again['ok']);
        $this->assertTrue($again['skipped'] ?? false);
        $this->assertSame('already_synced', $again['reason'] ?? '');

        // Job success event recorded without secrets.
        $events = Events::recent(10, $telegram['id']);
        $this->assertNotEmpty($events);
        $joined = (string) wp_json_encode(wp_list_pluck($events, 'event'));
        $this->assertStringContainsString('job_success', $joined);
    }

    public function testPriceChangeQueuesEditInsteadOfNewSendAndKeepsSameMessageId(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct([
            'name' => 'کالای ویرایش قیمت',
            'regular_price' => '100000',
            'price' => '90000',
        ]);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 501]));
        $first = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($first);
        $oldState = $this->state($dest['id'], $productId);
        $this->assertSame('published', $oldState->state);

        $product = wc_get_product($productId);
        $product->set_regular_price('130000');
        $product->set_sale_price('119000');
        $product->save();

        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 501, 'text' => 'edited']));
        $queued = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $jobId = $this->assertQueued($queued);
        $this->assertSame('edit', $queued['operation']);
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('success', $job->status);
        $this->assertSame('ok', $job->result_code);
        $this->assertSame('501', $job->external_id);
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertSame(1, $this->http->count('editMessageText'));
        $edit = $this->http->calls('editMessageText')[0];
        $this->assertSame('501', $edit['body']['message_id']);
        $this->assertSame($dest['chat_id'], $edit['body']['chat_id']);
        $this->assertSame('HTML', $edit['body']['parse_mode']);
        $this->assertStringContainsString('119,000', $edit['body']['text']);
        $this->assertStringNotContainsString('<a href="', $edit['body']['text']);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['link'], json_decode((string) $edit['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertStringNotContainsString('http', Message::visibleText((string) $edit['body']['text'], 'telegram'));

        $newState = $this->state($dest['id'], $productId);
        $this->assertSame('published', $newState->state);
        $this->assertSame('501', $newState->remote_message_id);
        $this->assertSame('text', $newState->remote_kind);
        $this->assertNotSame($oldState->last_fingerprint, $newState->last_fingerprint);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['fingerprint'], $newState->last_fingerprint);
    }

    public function testMediaKindChangeWithoutPolicyNeedsActionAndPreservesMessage(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای دارای عکس', 'price' => '50000', 'regular_price' => '60000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 601]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $this->assertSame('text', $this->state($dest['id'], $productId)->remote_kind);

        $attachmentId = $this->makeAttachment('image/jpeg', 'product.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $queued = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $jobId = $this->assertQueued($queued);
        $this->assertSame('edit', $queued['operation']);
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('needs_review', $job->status);
        $this->assertSame('media_change_unsupported', $job->result_code);
        $this->assertSame(0, $this->http->count('sendPhoto'), 'text to photo must not send a duplicate without policy');
        $this->assertSame(0, $this->http->count('deleteMessage'), 'old message must be preserved on unsupported media change');
        $this->assertSame(1, $this->http->count('sendMessage'));

        $state = $this->state($dest['id'], $productId);
        $this->assertSame('needs_action', $state->state);
        $this->assertSame('601', $state->remote_message_id);
        $this->assertSame('text', $state->remote_kind);
        $this->assertSame('media_change_requires_republish', $state->needs_action_reason);
        $this->assertStringContainsString('سیاست', (string) $state->last_error);

        // Automatic sync stays blocked while needs_action is pending.
        $auto = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, false);
        $this->assertTrue($auto['skipped'] ?? false);
        $this->assertSame('needs_action', $auto['reason'] ?? '');
    }

    public function testMediaChangeWithRepublishPolicySendsNewFirstDeletesOldThenOutOfStockLabel(): void
    {
        $dest = $this->makeDestination('telegram', ['republish_on_media_change' => true]);
        $productId = $this->makeProduct(['name' => 'کالای دارای عکس', 'price' => '50000', 'regular_price' => '60000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 601]));
        $first = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($first);
        $this->assertSame('text', $this->state($dest['id'], $productId)->remote_kind);

        $attachmentId = $this->makeAttachment('image/jpeg', 'product.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $this->http->reset();
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 701]));
        $this->http->when('deleteMessage', HttpMock::ok(true));
        $queued = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $jobId = $this->assertQueued($queued);
        $this->assertSame('edit', $queued['operation']);
        Queue::processJob($jobId);

        $methods = array_column($this->http->requests, 'method');
        $this->assertSame(['sendPhoto', 'deleteMessage'], $methods, 'new message must be sent before deleting the old one');
        $deleteBody = $this->http->calls('deleteMessage')[0]['body'];
        $this->assertSame('601', $deleteBody['message_id']);
        $photoBody = $this->http->calls('sendPhoto')[0]['body'];
        $this->assertStringContainsString('/wp-content/uploads/2026/12/product.jpg', $photoBody['photo']);
        $this->assertStringContainsString('کالای دارای عکس', $photoBody['caption']);
        $this->assertSame('HTML', $photoBody['parse_mode']);
        $this->assertStringNotContainsString('<a href="', $photoBody['caption']);
        $this->assertStringContainsString('ثبت سفارش', Message::visibleText((string) $photoBody['caption'], 'telegram'));
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['link'], json_decode((string) $photoBody['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertStringNotContainsString('http', Message::visibleText((string) $photoBody['caption'], 'telegram'));

        $job = $this->job($jobId);
        $this->assertSame('success', $job->status);
        $this->assertSame('resent', $job->result_code);
        $this->assertNotEmpty((string) $job->operation_id);

        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('701', $state->remote_message_id);
        $this->assertSame('photo', $state->remote_kind);
        $this->assertStringStartsWith('photo|', $state->remote_media_identity);
        $this->assertSame('', (string) $state->previous_remote_message_id);

        // Out of stock with label policy edits the existing photo caption with a clear label.
        $product = wc_get_product($productId);
        $product->set_stock_status('outofstock');
        $product->save();
        $this->http->when('editMessageCaption', HttpMock::ok(['message_id' => 701]));
        $labelJob = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        $this->assertSame('edit', $this->job($labelJob)->operation);
        Queue::processJob($labelJob);
        $editCaption = $this->http->calls('editMessageCaption')[0]['body'];
        $caption = $editCaption['caption'];
        $this->assertSame('701', $editCaption['message_id']);
        $this->assertStringContainsString('ناموجود', $caption);
        $this->assertSame('HTML', $editCaption['parse_mode']);
        $this->assertStringNotContainsString('<a href="', $caption);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['link'], json_decode((string) $editCaption['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertStringNotContainsString('http', Message::visibleText((string) $caption, 'telegram'));
        $this->assertSame('success', $this->job($labelJob)->status);
        $this->assertSame(1, $this->http->count('sendPhoto'), 'out-of-stock label change must not send another photo');
        $this->assertSame(1, $this->http->count('deleteMessage'));
    }

    public function testTelegramPhotoToPhotoMediaChangeUsesEditMessageMedia(): void
    {
        $dest = $this->makeDestination('telegram');
        $firstImage = $this->makeAttachment('image/jpeg', 'first.jpg');
        $productId = $this->makeProduct(['name' => 'کالای تعویض عکس', 'price' => '51000', 'regular_price' => '51000', 'image_id' => $firstImage]);
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 611]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $initial = $this->state($dest['id'], $productId);
        $this->assertSame('photo', $initial->remote_kind);
        $this->assertSame('611', $initial->remote_message_id);
        $firstIdentity = (string) $initial->remote_media_identity;

        $secondImage = $this->makeAttachment('image/jpeg', 'second.jpg');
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
        $edit = $this->http->calls('editMessageMedia');
        $this->assertCount(1, $edit);
        $this->assertSame('611', $edit[0]['body']['message_id']);
        $this->assertSame($dest['chat_id'], $edit[0]['body']['chat_id']);
        $media = json_decode((string) $edit[0]['body']['media'], true);
        $this->assertIsArray($media);
        $this->assertSame('photo', $media['type']);
        $this->assertStringContainsString('second.jpg', (string) $media['media']);
        $this->assertSame('HTML', $media['parse_mode']);
        $this->assertStringContainsString('کالای تعویض عکس', (string) $media['caption']);
        $this->assertStringNotContainsString('<a href="', (string) $media['caption']);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['link'], json_decode((string) $edit[0]['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);

        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('611', $state->remote_message_id);
        $this->assertSame('photo', $state->remote_kind);
        $this->assertNotSame($firstIdentity, (string) $state->remote_media_identity);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['fingerprint'], $state->last_fingerprint);
    }

    public function testBaleMediaChangeDoesNotPretendEditMediaAndUsesPolicyWhenEnabled(): void
    {
        $dest = $this->makeDestination('bale');
        $firstImage = $this->makeAttachment('image/jpeg', 'bale-first.jpg');
        $productId = $this->makeProduct(['name' => 'کالای بله عکس', 'price' => '52000', 'regular_price' => '52000', 'image_id' => $firstImage]);
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 621]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $secondImage = $this->makeAttachment('image/jpeg', 'bale-second.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($secondImage);
        $product->save();

        $this->http->reset();
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('needs_review', $job->status);
        $this->assertSame('media_change_unsupported', $job->result_code);
        $this->assertSame(0, $this->http->count('editMessageMedia'), 'Bale does not support editMessageMedia');
        $this->assertSame(0, $this->http->count('sendPhoto'));
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('needs_action', $state->state);
        $this->assertSame('621', $state->remote_message_id);
        $this->assertSame('photo', $state->remote_kind);
        $this->assertStringContainsString('پشتیبانی نمی‌کند', (string) $state->last_error);

        // Enabling the per-destination policy switches to safe send-first/delete-old.
        $destObj = Destinations::get($dest['id']);
        $saved = Destinations::save([
            'id' => $dest['id'],
            'provider' => 'bale',
            'label' => (string) $destObj->label,
            'chat_id' => (string) $destObj->chat_id,
            'token' => $dest['token'],
            'is_active' => true,
            'auto_publish_new' => false,
            'out_of_stock_action' => 'label',
            'default_template_id' => 0,
            'republish_on_media_change' => true,
            'non_publish_action' => 'delete',
        ]);
        $this->assertTrue($saved['ok'] ?? false);
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 622]));
        $this->http->when('deleteMessage', HttpMock::ok(true));
        $republishJob = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        Queue::processJob($republishJob);
        $this->assertSame(['sendPhoto', 'deleteMessage'], array_column($this->http->requests, 'method'));
        $this->assertSame('621', $this->http->calls('deleteMessage')[0]['body']['message_id']);
        $after = $this->state($dest['id'], $productId);
        $this->assertSame('published', $after->state);
        $this->assertSame('622', $after->remote_message_id);
    }

    public function testOutOfStockDeleteRemovesMessageAndPublishesAgainWhenRestored(): void
    {
        $dest = $this->makeDestination('telegram', ['out_of_stock_action' => 'delete']);
        $productId = $this->makeProduct(['name' => 'کالای ناموجود', 'price' => '70000', 'regular_price' => '80000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 801]));
        $first = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true));
        Queue::processJob($first);

        $product = wc_get_product($productId);
        $product->set_stock_status('outofstock');
        $product->save();
        $this->http->when('deleteMessage', HttpMock::ok(true));
        $outJob = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        $this->assertSame('unpublish', $this->job($outJob)->operation);
        Queue::processJob($outJob);

        $removed = $this->job($outJob);
        $this->assertSame('success', $removed->status);
        $this->assertSame('deleted', $removed->result_code);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('unpublished', $state->state);
        $this->assertSame('', $state->remote_message_id);
        $this->assertSame(1, (int) $state->restore_on_stock);
        $this->assertSame(0, (int) $state->paused);
        $this->assertSame('801', $this->http->calls('deleteMessage')[0]['body']['message_id']);

        // Repeating sync while still out of stock does not resend.
        $whileOut = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $this->assertTrue($whileOut['ok']);
        $this->assertTrue($whileOut['skipped'] ?? false);
        $this->assertSame('out_of_stock_not_published', $whileOut['reason'] ?? '');
        $this->assertSame(1, $this->http->count('sendMessage'));

        // Restocked -> new message published automatically via sync.
        $product = wc_get_product($productId);
        $product->set_stock_status('instock');
        $product->save();
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 802]));
        $backJob = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        $this->assertSame('publish', $this->job($backJob)->operation);
        Queue::processJob($backJob);
        $restored = $this->state($dest['id'], $productId);
        $this->assertSame('published', $restored->state);
        $this->assertSame('802', $restored->remote_message_id);
        $this->assertSame(0, (int) $restored->restore_on_stock);
        $this->assertSame(2, $this->http->count('sendMessage'));
    }

    public function testOutOfStockKeepLeavesPublishedMessageUntouched(): void
    {
        $dest = $this->makeDestination('telegram', ['out_of_stock_action' => 'keep']);
        $productId = $this->makeProduct(['name' => 'کالای حفظ‌شده', 'price' => '45000', 'regular_price' => '45000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 901]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $product = wc_get_product($productId);
        $product->set_stock_status('outofstock');
        $product->save();

        $result = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true);
        $this->assertTrue($result['ok']);
        $this->assertTrue($result['skipped'] ?? false);
        $this->assertSame('kept_out_of_stock', $result['reason'] ?? '');
        $this->assertSame(1, $this->http->count('sendMessage'));
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $this->assertSame(0, $this->http->count('editMessageText'));
        $this->assertSame('published', $this->state($dest['id'], $productId)->state);
    }

    public function testPersonalizedCaptionOverridesTemplateAndIsSentAsText(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای شخصی‌سازی‌شده', 'price' => '15000', 'regular_price' => '20000']);
        update_post_meta($productId, '_wctbp_caption', "🎁 پیشنهاد ویژه این هفته\nبا ارسال پیام سفارش دهید.");
        $render = Publisher::render($productId, 0, $dest['id']);
        $this->assertTrue($render['ok'] ?? false);
        $this->assertSame('button', $render['path']);
        $this->assertTrue($render['has_button']);
        $this->assertStringContainsString('پیشنهاد ویژه این هفته', (string) $render['text']);
        $this->assertStringNotContainsString(Message::anchor((string) $render['link'], 'telegram'), (string) $render['text']);
        $this->assertStringNotContainsString('<a href=', (string) $render['text']);
        $this->assertStringNotContainsString('{title}', (string) $render['text']);
        $this->assertStringNotContainsString('http', (string) $render['visible_text']);
        $this->assertStringNotContainsString('utm_source', (string) $render['visible_text']);

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 1101]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $sentBody = $this->http->calls('sendMessage')[0]['body'];
        $sent = $sentBody['text'];
        $this->assertStringContainsString('پیشنهاد ویژه این هفته', $sent);
        $this->assertSame('HTML', $sentBody['parse_mode']);
        $this->assertStringNotContainsString('<a href=', $sent);
        $this->assertSame(Publisher::render($productId, 0, $dest['id'])['link'], json_decode((string) $sentBody['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertStringNotContainsString('http', Message::visibleText((string) $sent, 'telegram'));
    }

    public function testUnpublishPausesAutoSyncAndCanBeResumedByExplicitSync(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای توقف', 'price' => '30000', 'regular_price' => '35000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 501]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $this->http->when('deleteMessage', HttpMock::ok(true));
        $stop = Publisher::unpublish($productId, 0, $dest['id'], false, true, 'manual_unpublish');
        $this->assertTrue($stop['ok'] ?? false);
        $stopJob = $this->assertQueued($stop);
        $this->assertSame('unpublish', $this->job($stopJob)->operation);
        Queue::processJob($stopJob);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('unpublished', $state->state);
        $this->assertSame('', $state->remote_message_id);
        $this->assertSame(1, (int) $state->paused);

        // Automatic sync is skipped for paused product/destination.
        $auto = Publisher::syncProduct($productId, 0, false);
        $this->assertSame([], $auto);
        $this->assertSame(1, $this->http->count('sendMessage'));

        // Explicit manual publish is allowed while automatic sync remains paused.
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 1502]));
        $manual = Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true);
        $manualJob = $this->assertQueued($manual);
        Queue::processJob($manualJob);
        $resumed = $this->state($dest['id'], $productId);
        $this->assertSame('published', $resumed->state);
        $this->assertSame('1502', $resumed->remote_message_id);
        $this->assertSame(1, (int) $resumed->paused, 'manual publish does not silently resume automatic sync');

        // Explicit resume clears the pause and automatic sync runs again.
        States::setPaused($dest['id'], $productId, 0, false);
        $this->assertSame(0, (int) $this->state($dest['id'], $productId)->paused);
        $product = wc_get_product($productId);
        $product->set_regular_price('39000');
        $product->set_sale_price('33000');
        $product->save();
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 1502]));
        $autoAfterResume = Publisher::syncProduct($productId, 0, false);
        $this->assertArrayHasKey($dest['id'], $autoAfterResume);
        $this->assertTrue($autoAfterResume[$dest['id']]['queued'] ?? false);
        Queue::processJob((int) $autoAfterResume[$dest['id']]['job_id']);
        $this->assertStringContainsString('33,000', $this->http->calls('editMessageText')[0]['body']['text']);
    }

    public function testWooCommerceHooksPublishNewProductWhenEnabledAndUpdateOnPriceChange(): void
    {
        $dest = $this->makeDestination('telegram', ['auto_publish_new' => true]);
        Hooks::register();
        try {
            $this->http->when('sendMessage', HttpMock::ok(['message_id' => 1601]));
            $productId = $this->makeProduct(['name' => 'کالای خودکار', 'price' => '42000', 'regular_price' => '45000']);

            global $wpdb;
            $jobs = $wpdb->get_results($wpdb->prepare(
                'SELECT * FROM ' . \WCTBP\Plugin::table('jobs') . ' WHERE destination_id = %d AND product_id = %d ORDER BY id ASC',
                $dest['id'],
                $productId
            ));
            $this->assertNotEmpty($jobs, 'new product hook must queue a publish when auto_publish_new is enabled');
            $firstJob = $jobs[0];
            $this->assertSame('publish', $firstJob->operation);
            $snapshot = json_decode((string) $firstJob->snapshot_json, true);
            $this->assertSame('new_product', $snapshot['reason']);
            Queue::processJob((int) $firstJob->id);
            $this->assertSame('published', $this->state($dest['id'], $productId)->state);

            // Update price through WooCommerce object -> hook queues one edit job.
            $product = wc_get_product($productId);
            $product->set_regular_price('49000');
            $product->set_sale_price('47000');
            $product->save();
            $editJobs = $wpdb->get_results($wpdb->prepare(
                "SELECT * FROM " . \WCTBP\Plugin::table('jobs') . " WHERE destination_id = %d AND product_id = %d AND operation = 'edit' ORDER BY id ASC",
                $dest['id'],
                $productId
            ));
            $this->assertCount(1, $editJobs);
            $this->http->when('editMessageText', HttpMock::ok(['message_id' => 1601]));
            Queue::processJob((int) $editJobs[0]->id);
            $this->assertSame('published', $this->state($dest['id'], $productId)->state);
            $this->assertStringContainsString('47,000', $this->http->calls('editMessageText')[0]['body']['text']);
        } finally {
            $this->disableWooHooks();
        }
    }

    public function testTrashUnpublishesExistingMessages(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای حذف‌شونده', 'price' => '21000', 'regular_price' => '21000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 1701]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        Hooks::register();
        try {
            wp_trash_post($productId);
            global $wpdb;
            $unpublish = $wpdb->get_row($wpdb->prepare(
                "SELECT * FROM " . \WCTBP\Plugin::table('jobs') . " WHERE destination_id = %d AND product_id = %d AND operation = 'unpublish' ORDER BY id DESC LIMIT 1",
                $dest['id'],
                $productId
            ));
            $this->assertNotNull($unpublish, 'trashing a published product must queue unpublish');
            $this->http->when('deleteMessage', HttpMock::ok(true));
            Queue::processJob((int) $unpublish->id);
            $state = $this->state($dest['id'], $productId);
            $this->assertSame('unpublished', $state->state);
            $this->assertSame('', $state->remote_message_id);
            $this->assertSame(1, (int) $state->paused);
        } finally {
            $this->disableWooHooks();
        }
    }

    public function testProviderPayloadsAreCapabilityGatedForTelegramAndBale(): void
    {
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 11]));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 12]));
        $this->http->when('sendVideo', HttpMock::ok(['message_id' => 21]));
        $this->http->when('sendVideo', HttpMock::ok(['message_id' => 22]));
        $telegram = \WCTBP\Providers::get('telegram');
        $bale = \WCTBP\Providers::get('bale');
        $this->assertNotNull($telegram);
        $this->assertNotNull($bale);
        $payload = [
            'text' => 'متن آزمایشی',
            'button_url' => 'https://shop.example.test/product/1',
            'video_url' => 'https://shop.example.test/video.mp4',
        ];
        $this->assertTrue($telegram->send('tg_tok', '-1001', 'text', $payload)['ok']);
        $this->assertTrue($bale->send('bale_tok', '@bale', 'text', $payload)['ok']);
        $this->assertTrue($telegram->send('tg_tok', '-1001', 'video', $payload)['ok']);
        $this->assertTrue($bale->send('bale_tok', '@bale', 'video', $payload)['ok']);

        $textCalls = $this->http->calls('sendMessage');
        $this->assertCount(2, $textCalls);
        $this->assertSame('HTML', $textCalls[0]['body']['parse_mode']);
        $this->assertArrayNotHasKey('parse_mode', $textCalls[1]['body'], 'Bale docs omit parse_mode');
        $this->assertArrayHasKey('disable_web_page_preview', $textCalls[0]['body']);
        $this->assertSame('false', $textCalls[0]['body']['disable_web_page_preview']);
        $this->assertArrayNotHasKey('disable_web_page_preview', $textCalls[1]['body'], 'Bale docs omit disable_web_page_preview');
        $this->assertArrayHasKey('reply_markup', $textCalls[0]['body']);
        $this->assertArrayHasKey('reply_markup', $textCalls[1]['body']);

        $videoCalls = $this->http->calls('sendVideo');
        $this->assertCount(2, $videoCalls);
        $this->assertSame('true', $videoCalls[0]['body']['supports_streaming']);
        $this->assertArrayNotHasKey('supports_streaming', $videoCalls[1]['body'], 'Bale docs omit supports_streaming');
        $this->assertSame('HTML', $videoCalls[0]['body']['parse_mode']);
        $this->assertArrayNotHasKey('parse_mode', $videoCalls[1]['body']);
    }

    public function testResyncAmbiguousSendPreservesOldMessageAndNeverAutoResends(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای ارسال نامشخص پس از حذف', 'price' => '52000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 601]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));
        $this->assertSame('601', $this->state($dest['id'], $productId)->remote_message_id);

        $attachmentId = $this->makeAttachment('image/jpeg', 'ambiguous.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $this->http->reset();
        $this->http->when('sendPhoto', HttpMock::timeout());
        $resync = Publisher::resync($productId, 0, $dest['id']);
        $jobId = $this->assertQueued($resync);
        $this->assertSame('resync', $this->job($jobId)->operation);
        $operationId = (string) $this->job($jobId)->operation_id;
        $this->assertMatchesRegularExpression('/^op_[0-9a-f]{32}$/', $operationId);
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('unknown', $job->status);
        $this->assertSame('unknown_transport', $job->result_code);
        $this->assertSame(1, (int) $job->attempts);
        $this->assertSame(0, $this->http->count('deleteMessage'), 'send-first flow must not delete before a confirmed new send');
        $this->assertSame(1, $this->http->count('sendPhoto'));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('unknown', $state->state);
        $this->assertSame('601', $state->remote_message_id, 'old remote message must be preserved when the new send is ambiguous');
        $this->assertSame('text', $state->remote_kind);
        $this->assertNotEmpty($state->last_error);

        // Re-running the finished unknown job must never trigger another delete or send.
        Queue::processJob($jobId);
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $this->assertSame(1, $this->http->count('sendPhoto'));
        $this->assertSame('unknown', $this->job($jobId)->status);

        // Automatic sync stays blocked; manual sync is refused too (explicit resync is the confirmed path).
        $auto = Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, false);
        $this->assertSame('unknown', $auto['reason'] ?? '');
        $manual = Publisher::sync($productId, 0, $dest['id'], 'manual_retry', 0, true);
        $this->assertFalse($manual['ok'] ?? true);
        $this->assertStringContainsString('نامشخص', (string) ($manual['error'] ?? ''));
    }

    public function testResyncRetryableSendKeepsOldMessageAndDeletesOnlyAfterRetrySucceeds(): void
    {
        global $wpdb;
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای تلاش مجدد پس از حذف', 'price' => '53000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 602]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $attachmentId = $this->makeAttachment('image/jpeg', 'retryable.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $this->http->reset();
        $this->http->when('sendPhoto', HttpMock::rateLimited(5));
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 702]));
        $this->http->when('deleteMessage', HttpMock::ok(true));
        $jobId = $this->assertQueued(Publisher::resync($productId, 0, $dest['id']));
        Queue::processJob($jobId);

        $retry = $this->job($jobId);
        $this->assertSame('pending', $retry->status);
        $this->assertSame('rate_limited', $retry->result_code);
        $this->assertSame(1, (int) $retry->attempts);
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $this->assertSame(1, $this->http->count('sendPhoto'));
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('602', $state->remote_message_id, 'rate-limited retry keeps pointing at the old message');
        $this->assertSame('text', $state->remote_kind);
        $this->assertStringContainsString('retry after', strtolower((string) $state->last_error));

        $wpdb->update(
            \WCTBP\Plugin::table('jobs'),
            ['next_attempt_at' => gmdate('Y-m-d H:i:s', time() - 5)],
            ['id' => $jobId],
            ['%s'],
            ['%d']
        );
        Queue::processJob($jobId);
        $done = $this->job($jobId);
        $this->assertSame('success', $done->status);
        $this->assertSame(2, (int) $done->attempts);
        $this->assertSame('resent', $done->result_code);
        $this->assertSame(1, $this->http->count('deleteMessage'), 'old message is deleted once after the successful send');
        $this->assertSame('602', $this->http->calls('deleteMessage')[0]['body']['message_id']);
        $this->assertSame(2, $this->http->count('sendPhoto'), 'one rate-limited attempt + one successful send');
        $final = $this->state($dest['id'], $productId);
        $this->assertSame('published', $final->state);
        $this->assertSame('702', $final->remote_message_id);
        $this->assertSame('photo', $final->remote_kind);
        $this->assertStringStartsWith('photo|', $final->remote_media_identity);
        $this->assertNull($final->last_error);
        $this->assertStringNotContainsString('602', (string) $final->last_error);
    }

    public function testResyncDefinitiveSendRejectionPreservesOldMessageAndNeedsAction(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای رد ارسال پس از حذف', 'price' => '54000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 603]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $attachmentId = $this->makeAttachment('image/jpeg', 'rejected.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $this->http->reset();
        $this->http->when('sendPhoto', HttpMock::apiError(400, 'Bad Request: wrong file identifier', 200));
        $jobId = $this->assertQueued(Publisher::resync($productId, 0, $dest['id']));
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('needs_review', $job->status);
        $this->assertSame('api_rejected', $job->result_code);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('needs_action', $state->state);
        $this->assertSame('603', $state->remote_message_id, 'definitive send rejection must leave the old message untouched');
        $this->assertSame('text', $state->remote_kind);
        $this->assertSame('republish_send_rejected', $state->needs_action_reason);
        $this->assertStringContainsString('wrong file identifier', (string) $state->last_error);
        $this->assertSame(0, $this->http->count('deleteMessage'));
        $this->assertSame(1, $this->http->count('sendPhoto'));
        $this->assertContains('job_needs_action', array_map(static fn ($e): string => (string) $e->event, Events::recent(15, $dest['id'])));
    }

    public function testResyncDeleteFailureAfterNewSendRecordsBothIdsAndNeverRetries(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای حذف ناموفق', 'price' => '55000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 604]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $attachmentId = $this->makeAttachment('image/jpeg', 'delete-fail.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $this->http->reset();
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 704]));
        $this->http->when('deleteMessage', HttpMock::timeout());
        $jobId = $this->assertQueued(Publisher::resync($productId, 0, $dest['id']));
        $operationId = (string) $this->job($jobId)->operation_id;
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('success', $job->status);
        $this->assertSame('resent_delete_failed', $job->result_code);
        $this->assertNotEmpty($job->operation_id);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('704', $state->remote_message_id, 'new message stays current even when deleting the old one fails');
        $this->assertSame('photo', $state->remote_kind);
        $this->assertSame('604', $state->previous_remote_message_id, 'old message id must be recorded for manual cleanup');
        $this->assertSame($operationId, $state->previous_operation_id);
        $this->assertSame('old_message_delete_failed', $state->needs_action_reason);
        $this->assertStringContainsString('704', (string) $state->last_error);
        $this->assertStringContainsString('604', (string) $state->last_error);
        $this->assertSame(['sendPhoto', 'deleteMessage'], array_column($this->http->requests, 'method'));
        $this->assertContains('republish_delete_failed', array_map(static fn ($e): string => (string) $e->event, Events::recent(15, $dest['id'])));

        // A finished job never re-runs, and automatic sync must not resend new duplicates.
        Queue::processJob($jobId);
        $this->assertSame(1, $this->http->count('sendPhoto'));
        $this->assertSame(1, $this->http->count('deleteMessage'));
        $this->assertSame('704', $this->state($dest['id'], $productId)->remote_message_id);
    }

    public function testRepublishPolicyDeleteFailureRecordsBothIds(): void
    {
        $dest = $this->makeDestination('telegram', ['republish_on_media_change' => true]);
        $productId = $this->makeProduct(['name' => 'کالای سیاست انتشار مجدد', 'price' => '56000']);
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 605]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'manual', 0, true)));

        $attachmentId = $this->makeAttachment('image/jpeg', 'policy-delete-fail.jpg');
        $product = wc_get_product($productId);
        $product->set_image_id($attachmentId);
        $product->save();

        $this->http->reset();
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 705]));
        $this->http->when('deleteMessage', HttpMock::apiError(400, 'Bad Request: message can\'t be deleted', 200));
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, $dest['id'], 'product_change', 0, true));
        Queue::processJob($jobId);

        $job = $this->job($jobId);
        $this->assertSame('success', $job->status);
        $this->assertSame('resent_delete_failed', $job->result_code);
        $state = $this->state($dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('705', $state->remote_message_id);
        $this->assertSame('605', $state->previous_remote_message_id);
        $this->assertSame((string) $job->operation_id, $state->previous_operation_id);
        $this->assertNotEmpty($state->previous_operation_id);
        $this->assertSame('old_message_delete_failed', $state->needs_action_reason);
        $this->assertSame(['sendPhoto', 'deleteMessage'], array_column($this->http->requests, 'method'));
    }

    private function makeAttachment(string $mime, string $filename): int
    {
        $id = wp_insert_attachment([
            'post_title' => 'Test Media',
            'post_mime_type' => $mime,
            'post_status' => 'inherit',
            'post_type' => 'attachment',
        ]);
        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);
        update_post_meta($id, '_wp_attached_file', '2026/12/' . $filename);
        return (int) $id;
    }
}
