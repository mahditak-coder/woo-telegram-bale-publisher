<?php
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

use WCTBP\Admin_Products;
use WCTBP\Events;
use WCTBP\Message;
use WCTBP\Publisher;
use WCTBP\Queue;
use WCTBP\Str;
use WCTBP\Templates;

final class LinkMediaTest extends IntegrationTestCase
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
        remove_all_filters('home_url');
        remove_all_filters('post_link');
        remove_all_filters('post_type_link');
        parent::tear_down();
    }

    private function onePixelPng(): string
    {
        return (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true);
    }

    private function writeUploadFile(string $bytes, string $extension): string
    {
        $uploads = wp_get_upload_dir();
        $dir = rtrim((string) $uploads['basedir'], '/\\') . '/2026/12';
        wp_mkdir_p($dir);
        $filename = 'wctbp-' . wp_generate_password(10, false) . '.' . $extension;
        $path = $dir . '/' . $filename;
        file_put_contents($path, $bytes);
        $this->tempFiles[] = $path;
        return '2026/12/' . $filename;
    }

    private function makeRealAttachment(string $mime, string $extension, string $bytes): int
    {
        $relative = $this->writeUploadFile($bytes, $extension);
        $id = wp_insert_attachment([
            'post_title' => 'WCTBP Real Media',
            'post_mime_type' => $mime,
            'post_status' => 'inherit',
            'post_type' => 'attachment',
        ]);
        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);
        update_post_meta((int) $id, '_wp_attached_file', $relative);
        return (int) $id;
    }

    private function makeCorruptAttachment(string $mime, string $extension, string $bytes): int
    {
        return $this->makeRealAttachment($mime, $extension, $bytes);
    }

    private function productWithSpecs(int $imageId = 0, string $name = 'محصول کامل آزمایشی'): int
    {
        $term = wp_insert_term('دسته آزمایشی ووکامرس', 'product_cat', ['slug' => 'wctbp-test-cat-' . wp_generate_password(6, false)]);
        $this->assertIsArray($term);
        $categoryId = (int) $term['term_id'];

        $product = new \WC_Product_Simple();
        $product->set_name($name);
        $product->set_status('publish');
        $product->set_regular_price('150000');
        $product->set_sale_price('123000');
        $product->set_sku('WCTBP-FULL-' . wp_generate_password(5, false));
        $product->set_manage_stock(true);
        $product->set_stock_quantity(7);
        $product->set_stock_status('instock');
        $product->set_short_description('توضیح کوتاه محصول آزمایشی با ویژگی‌های کامل');
        $product->set_description('توضیح کامل محصول آزمایشی برای انتشار.');
        $product->set_category_ids([$categoryId]);
        if ($imageId > 0) {
            $product->set_image_id($imageId);
        }
        $id = (int) $product->save();
        $this->assertGreaterThan(0, $id);
        wp_set_object_terms($id, [$categoryId], 'product_cat');
        return $id;
    }

    public function testTelegramAndBaleRenderShortClickableLinksWithoutVisibleRawUrlOrWarnings(): void
    {
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $name = 'کالای تست & "ویژه" [ویژگی] *ستاره*';
        $productId = $this->makeProduct(['name' => $name, 'price' => '120000', 'regular_price' => '150000', 'sku' => 'LINK-1']);
        $product = wc_get_product($productId);
        $this->assertNotNull($product);
        $actualName = (string) $product->get_name();

        foreach (['telegram' => $telegram, 'bale' => $bale] as $provider => $destination) {
            $render = Publisher::render($productId, 0, (int) $destination['id']);
            $this->assertTrue($render['ok'] ?? false, (string) ($render['error'] ?? ''));
            $this->assertSame([], $render['warnings']);
            $link = (string) $render['link'];
            $this->assertStringContainsString('utm_source=wctbp_' . $provider, $link);
            $this->assertSame($link, Publisher::productLink($product, $provider));
            $visible = (string) $render['visible_text'];
            $this->assertSame(Str::length($visible), (int) $render['length']);
            $this->assertLessThanOrEqual((int) $render['limit'], (int) $render['length']);
            $this->assertStringContainsString($actualName, $visible);
            $this->assertStringContainsString('ثبت سفارش', $visible);
            $this->assertStringNotContainsString('http', $visible);
            $this->assertStringNotContainsString($link, $visible);
            // Inline button is the single purchase path: no duplicate anchor in the body.
            $this->assertSame('button', $render['path']);
            $this->assertTrue($render['has_button']);
            $this->assertFalse($render['has_text_link']);
            $this->assertSame($link, (string) $render['button_url']);
            $this->assertSame('مشاهده محصول و ثبت سفارش', (string) $render['button_text']);

            if ($provider === 'telegram') {
                $this->assertStringNotContainsString(Message::anchor($link, 'telegram'), (string) $render['text']);
                $this->assertStringNotContainsString('<a href=', (string) $render['text']);
                $this->assertStringNotContainsString('🔗 ' . $link, (string) $render['text']);
            } else {
                $this->assertStringNotContainsString('[مشاهده محصول](' . $link . ')', (string) $render['text']);
                $this->assertStringNotContainsString('<a ', (string) $render['text']);
            }
        }

        // Custom caption without a link keeps the button as the single path.
        $untracked = (string) $product->get_permalink();
        update_post_meta($productId, '_wctbp_caption_telegram', "متن دلخواه بدون لینک");
        $plain = Publisher::render($productId, 0, (int) $telegram['id']);
        $this->assertTrue($plain['ok'] ?? false);
        $this->assertSame('button', $plain['path']);
        $this->assertTrue($plain['has_button']);
        $this->assertStringContainsString('متن دلخواه بدون لینک', (string) $plain['text']);
        $this->assertStringNotContainsString('<a href=', (string) $plain['text']);
        $this->assertStringNotContainsString('http', (string) $plain['visible_text']);

        // A caption that already contains a product link keeps one short text link and no button.
        update_post_meta($productId, '_wctbp_caption_telegram', 'خرید از ' . $untracked . ' یا {link}');
        $withRaw = Publisher::render($productId, 0, (int) $telegram['id']);
        $this->assertTrue($withRaw['ok'] ?? false, (string) ($withRaw['error'] ?? ''));
        $this->assertSame('text', $withRaw['path']);
        $this->assertFalse($withRaw['has_button']);
        $this->assertSame('', (string) $withRaw['button_url']);
        $this->assertSame(2, substr_count((string) $withRaw['text'], Message::anchor((string) $withRaw['link'], 'telegram')));
        $this->assertStringContainsString(Message::anchor((string) $withRaw['link'], 'telegram'), (string) $withRaw['text']);
        $this->assertStringNotContainsString($untracked, (string) $withRaw['visible_text']);
        $this->assertStringNotContainsString('{link}', (string) $withRaw['text']);
        $this->assertStringNotContainsString('http', (string) $withRaw['visible_text']);
    }

    public function testProviderPayloadsUseTelegramHtmlAndBaleMarkdownWithParseModeGates(): void
    {
        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $productId = $this->makeProduct(['name' => 'کالای پیام‌رسان', 'price' => '90000', 'regular_price' => '100000']);

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 301]));
        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 302]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, (int) $telegram['id'], 'manual', 0, true)));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, (int) $bale['id'], 'manual', 0, true)));

        $tgRender = Publisher::render($productId, 0, (int) $telegram['id']);
        $baleRender = Publisher::render($productId, 0, (int) $bale['id']);
        $tgCall = $this->http->calls('sendMessage')[0];
        $baleCall = $this->http->calls('sendMessage')[1];
        $this->assertStringStartsWith('https://api.telegram.org/', $tgCall['url']);
        $this->assertStringStartsWith('https://tapi.bale.ai/', $baleCall['url']);
        $this->assertSame('HTML', $tgCall['body']['parse_mode']);
        $this->assertStringNotContainsString('<a href="', $tgCall['body']['text']);
        $this->assertStringNotContainsString('http', Message::visibleText($tgCall['body']['text'], 'telegram'));
        $this->assertArrayNotHasKey('parse_mode', $baleCall['body']);
        $this->assertStringNotContainsString('[مشاهده محصول](', $baleCall['body']['text']);
        $this->assertStringNotContainsString('<a ', $baleCall['body']['text']);
        $this->assertStringNotContainsString('http', Message::visibleText($baleCall['body']['text'], 'bale'));
        $this->assertArrayNotHasKey('disable_web_page_preview', $baleCall['body']);
        foreach ([[$tgCall, $tgRender, 'telegram'], [$baleCall, $baleRender, 'bale']] as [$call, $render, $provider]) {
            $markup = json_decode((string) $call['body']['reply_markup'], true);
            $this->assertSame('مشاهده محصول و ثبت سفارش', $markup['inline_keyboard'][0][0]['text']);
            $this->assertSame($render['link'], $markup['inline_keyboard'][0][0]['url']);
            $this->assertStringContainsString('utm_source=wctbp_' . $provider, $markup['inline_keyboard'][0][0]['url']);
        }

        // Edits keep the same link policy and only Telegram receives parse_mode.
        $product = wc_get_product($productId);
        $product->set_regular_price('140000');
        $product->set_sale_price('130000');
        $product->save();
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 301]));
        $this->http->when('editMessageText', HttpMock::ok(['message_id' => 302]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, (int) $telegram['id'], 'product_change', 0, true)));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, (int) $bale['id'], 'product_change', 0, true)));
        $tgEdit = $this->http->calls('editMessageText')[0];
        $baleEdit = $this->http->calls('editMessageText')[1];
        $this->assertSame('HTML', $tgEdit['body']['parse_mode']);
        $this->assertStringContainsString('130,000', $tgEdit['body']['text']);
        $this->assertStringNotContainsString('<a href="', $tgEdit['body']['text']);
        $this->assertStringNotContainsString('http', Message::visibleText($tgEdit['body']['text'], 'telegram'));
        $this->assertSame($tgRender['link'], json_decode((string) $tgEdit['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertArrayNotHasKey('parse_mode', $baleEdit['body']);
        $this->assertStringContainsString('130,000', $baleEdit['body']['text']);
        $this->assertStringNotContainsString('[مشاهده محصول](', $baleEdit['body']['text']);
        $this->assertStringNotContainsString('http', Message::visibleText($baleEdit['body']['text'], 'bale'));
        $this->assertSame($baleRender['link'], json_decode((string) $baleEdit['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);

        // Direct provider calls: Telegram photo/video carry parse_mode; Bale does not.
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 311]));
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 312]));
        $this->http->when('sendVideo', HttpMock::ok(['message_id' => 313]));
        $this->http->when('sendVideo', HttpMock::ok(['message_id' => 314]));
        $tgProvider = \WCTBP\Providers::get('telegram');
        $baleProvider = \WCTBP\Providers::get('bale');
        $this->assertNotNull($tgProvider);
        $this->assertNotNull($baleProvider);
        $mediaPayload = [
            'text' => 'متن رسانه',
            'button_url' => 'https://shop.example.com/product/1',
            'photo_url' => 'https://cdn.example.com/photo.jpg',
            'video_url' => 'https://cdn.example.com/video.mp4',
        ];
        $this->assertTrue($tgProvider->send('tg_tok', '-1001', 'photo', $mediaPayload)['ok']);
        $this->assertTrue($baleProvider->send('bale_tok', '@bale_test', 'photo', $mediaPayload)['ok']);
        $this->assertTrue($tgProvider->send('tg_tok', '-1001', 'video', $mediaPayload)['ok']);
        $this->assertTrue($baleProvider->send('bale_tok', '@bale_test', 'video', $mediaPayload)['ok']);
        $photoCalls = $this->http->calls('sendPhoto');
        $this->assertSame('HTML', $photoCalls[0]['body']['parse_mode']);
        $this->assertArrayNotHasKey('parse_mode', $photoCalls[1]['body']);
        $videoCalls = $this->http->calls('sendVideo');
        $this->assertSame('HTML', $videoCalls[0]['body']['parse_mode']);
        $this->assertArrayNotHasKey('parse_mode', $videoCalls[1]['body']);
    }

    public function testRealProductPublishesMultipartImageAndFullDetailsToTelegramAndBale(): void
    {
        $png = $this->onePixelPng();
        $attachmentId = $this->makeRealAttachment('image/png', 'png', $png);
        $productId = $this->productWithSpecs($attachmentId, 'محصول تست کامل ووکامرس');
        $product = wc_get_product($productId);
        $this->assertNotNull($product);
        $this->assertSame($attachmentId, (int) $product->get_image_id());
        $slug = (string) $product->get_sku();
        $this->assertNotSame('', $slug);

        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');

        $tgRender = Publisher::render($productId, 0, (int) $telegram['id']);
        $this->assertTrue($tgRender['ok'] ?? false, (string) ($tgRender['error'] ?? ''));
        $this->assertSame('photo', $tgRender['mode']);
        $this->assertSame(1024, $tgRender['limit']);
        $this->assertSame([], $tgRender['warnings']);
        $this->assertSame($attachmentId, (int) $tgRender['media']['photo']['id']);
        $this->assertNotSame('', (string) $tgRender['media']['photo']['file']);
        foreach (['محصول تست کامل ووکامرس', '123,000', 'WCTBP-FULL-', 'دسته آزمایشی ووکامرس', 'موجود', 'ثبت سفارش', '#'] as $expected) {
            $this->assertStringContainsString($expected, (string) $tgRender['visible_text'], 'visible Telegram text missing: ' . $expected);
        }
        $this->assertSame('button', $tgRender['path']);
        $this->assertStringNotContainsString('http', (string) $tgRender['visible_text']);
        $this->assertStringContainsString('utm_source=wctbp_telegram', (string) $tgRender['link']);
        $this->assertStringContainsString('utm_source=wctbp_bale', (string) Publisher::render($productId, 0, (int) $bale['id'])['link']);

        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 4242]));
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 4243]));
        $tgJob = $this->assertQueued(Publisher::sync($productId, 0, (int) $telegram['id'], 'manual', 0, true));
        $baleJob = $this->assertQueued(Publisher::sync($productId, 0, (int) $bale['id'], 'manual', 0, true));
        Queue::processJob($tgJob);
        Queue::processJob($baleJob);
        $this->assertSame('success', $this->job($tgJob)->status);
        $this->assertSame('4242', $this->job($tgJob)->external_id);
        $this->assertSame('published', $this->state((int) $telegram['id'], $productId)->state);
        $this->assertSame('photo', $this->state((int) $telegram['id'], $productId)->remote_kind);
        $this->assertSame('published', $this->state((int) $bale['id'], $productId)->state);
        $this->assertSame('photo', $this->state((int) $bale['id'], $productId)->remote_kind);
        $this->assertStringStartsWith('photo|' . $attachmentId . '|', (string) $this->state((int) $telegram['id'], $productId)->remote_media_identity);

        $photoCalls = $this->http->calls('sendPhoto');
        $this->assertCount(2, $photoCalls);
        foreach ([['telegram', $telegram, $photoCalls[0], 4242], ['bale', $bale, $photoCalls[1], 4243]] as [$provider, $destination, $call, $messageId]) {
            $this->assertStringContainsString('/bot' . $destination['token'] . '/sendPhoto', $call['url']);
            $this->assertTrue($call['multipart']);
            $this->assertStringContainsString('multipart/form-data; boundary=', (string) ($call['args']['headers']['Content-Type'] ?? ''));
            $this->assertArrayHasKey('photo', $call['files']);
            $this->assertSame($png, $call['files']['photo']['content']);
            $this->assertSame(strlen($png), $call['files']['photo']['size']);
            $this->assertSame('image/png', $call['files']['photo']['mime']);
            $this->assertStringEndsWith('.png', $call['files']['photo']['filename']);
            $this->assertArrayNotHasKey('photo', $call['body'], 'URL fallback must not be sent when a local file is uploaded');
            $this->assertSame($destination['chat_id'], $call['body']['chat_id']);
            $this->assertStringContainsString('محصول تست کامل ووکامرس', $call['body']['caption']);
            $this->assertStringContainsString('123,000', $call['body']['caption']);
            $this->assertStringContainsString('WCTBP-FULL-', $call['body']['caption']);
            if ($provider === 'telegram') {
                $this->assertSame('HTML', $call['body']['parse_mode']);
                $this->assertStringNotContainsString('<a href=', $call['body']['caption']);
            } else {
                $this->assertArrayNotHasKey('parse_mode', $call['body']);
                $this->assertStringNotContainsString('[مشاهده محصول](', $call['body']['caption']);
            }
            $markup = json_decode((string) $call['body']['reply_markup'], true);
            $this->assertSame('مشاهده محصول و ثبت سفارش', $markup['inline_keyboard'][0][0]['text']);
            $this->assertSame(Publisher::render($productId, 0, (int) $destination['id'])['link'], $markup['inline_keyboard'][0][0]['url']);
            $this->assertStringNotContainsString('http', Message::visibleText($call['body']['caption'], $provider));
        }

        // Snapshot stores visible text and warning list for auditability.
        $snapshot = json_decode((string) $this->job($tgJob)->snapshot_json, true);
        $this->assertSame($tgRender['visible_text'], $snapshot['visible_text']);
        $this->assertSame([], $snapshot['warnings']);

        // Edit after price change uses editMessageCaption with parse_mode gate.
        $product = wc_get_product($productId);
        $product->set_regular_price('160000');
        $product->set_sale_price('119000');
        $product->save();
        $this->http->when('editMessageCaption', HttpMock::ok(['message_id' => 4242]));
        $this->http->when('editMessageCaption', HttpMock::ok(['message_id' => 4243]));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, (int) $telegram['id'], 'product_change', 0, true)));
        Queue::processJob($this->assertQueued(Publisher::sync($productId, 0, (int) $bale['id'], 'product_change', 0, true)));
        $captionCalls = $this->http->calls('editMessageCaption');
        $this->assertSame('HTML', $captionCalls[0]['body']['parse_mode']);
        $this->assertStringContainsString('119,000', $captionCalls[0]['body']['caption']);
        $this->assertStringNotContainsString('<a href=', $captionCalls[0]['body']['caption']);
        $this->assertSame($tgRender['link'], json_decode((string) $captionCalls[0]['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertArrayNotHasKey('parse_mode', $captionCalls[1]['body']);
        $this->assertStringNotContainsString('[مشاهده محصول](', $captionCalls[1]['body']['caption']);
        $this->assertSame(Publisher::render($productId, 0, (int) $bale['id'])['link'], json_decode((string) $captionCalls[1]['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);
        $this->assertSame('4242', $captionCalls[0]['body']['message_id']);
        $this->assertSame('published', $this->state((int) $telegram['id'], $productId)->state);
        $this->assertSame('photo', $this->state((int) $telegram['id'], $productId)->remote_kind);

        // Explicit resync deletes and re-uploads the image bytes.
        $this->http->when('deleteMessage', HttpMock::ok(true));
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 4244]));
        $resyncJob = $this->assertQueued(Publisher::resync($productId, 0, (int) $telegram['id'], 0));
        Queue::processJob($resyncJob);
        $this->assertSame('success', $this->job($resyncJob)->status);
        $allPhoto = $this->http->calls('sendPhoto');
        $lastPhoto = $allPhoto[count($allPhoto) - 1];
        $this->assertSame($png, $lastPhoto['files']['photo']['content']);
        $this->assertSame('4244', $this->state((int) $telegram['id'], $productId)->remote_message_id);
        $this->assertSame('4242', $this->http->calls('deleteMessage')[0]['body']['message_id']);
        $events = Events::recent(20, (int) $telegram['id']);
        $this->assertStringContainsString('job_success', (string) wp_json_encode(wp_list_pluck($events, 'event')));
    }

    public function testInvalidLocalPhotoIsRejectedWithoutUrlBypassAndFallsBackToTextWithWarning(): void
    {
        $corruptId = $this->makeCorruptAttachment('image/jpeg', 'jpg', 'this is not jpeg data');
        $productId = $this->makeProduct(['name' => 'کالای عکس خراب', 'price' => '50000', 'regular_price' => '60000', 'image_id' => $corruptId]);
        $dest = $this->makeDestination('telegram');

        $render = Publisher::render($productId, 0, (int) $dest['id']);
        $this->assertTrue($render['ok'] ?? false, (string) ($render['error'] ?? ''));
        $this->assertSame('text', $render['mode']);
        $this->assertFalse($render['media']['photo']['ok']);
        $this->assertNotEmpty($render['warnings']);
        $this->assertStringContainsString('عکس محصول قابل ارسال نیست', implode(' ', (array) $render['warnings']));
        $this->assertSame('button', $render['path']);
        $this->assertStringNotContainsString('<a href="', (string) $render['text']);
        $this->assertStringNotContainsString('http', (string) $render['visible_text']);

        // Oversized sparse local file is also rejected before upload.
        $uploads = wp_get_upload_dir();
        $dir = rtrim((string) $uploads['basedir'], '/\\') . '/2026/12';
        wp_mkdir_p($dir);
        $bigName = 'wctbp-big-' . wp_generate_password(8, false) . '.jpg';
        $bigPath = $dir . '/' . $bigName;
        $handle = fopen($bigPath, 'wb');
        $this->assertNotFalse($handle);
        ftruncate($handle, \WCTBP\Media::MAX_PHOTO_BYTES + 1);
        fclose($handle);
        $this->tempFiles[] = $bigPath;
        $bigId = wp_insert_attachment([
            'post_title' => 'Big Test Media',
            'post_mime_type' => 'image/jpeg',
            'post_status' => 'inherit',
            'post_type' => 'attachment',
        ]);
        update_post_meta((int) $bigId, '_wp_attached_file', '2026/12/' . $bigName);
        $big = \WCTBP\Media::photoAttachment((int) $bigId);
        $this->assertFalse($big['ok']);
        $this->assertStringContainsString('۱۰', (string) $big['error']);

        $this->http->when('sendMessage', HttpMock::ok(['message_id' => 5151]));
        $jobId = $this->assertQueued(Publisher::sync($productId, 0, (int) $dest['id'], 'manual', 0, true));
        Queue::processJob($jobId);
        $this->assertSame('success', $this->job($jobId)->status);
        $this->assertSame(0, $this->http->count('sendPhoto'));
        $this->assertSame(1, $this->http->count('sendMessage'));
        $sent = $this->http->calls('sendMessage')[0];
        $this->assertSame('HTML', $sent['body']['parse_mode']);
        $this->assertStringContainsString('کالای عکس خراب', $sent['body']['text']);
        $state = $this->state((int) $dest['id'], $productId);
        $this->assertSame('published', $state->state);
        $this->assertSame('text', $state->remote_kind);
        $snapshot = json_decode((string) $this->job($jobId)->snapshot_json, true);
        $this->assertNotEmpty($snapshot['warnings']);
        $events = Events::recent(20, (int) $dest['id'], $productId);
        $warningEvents = array_values(array_filter($events, static fn ($event): bool => (string) $event->event === 'render_warning'));
        $this->assertNotEmpty($warningEvents, 'photo fallback warning must be recorded in the event log');
        $this->assertSame('warning', (string) $warningEvents[0]->severity);
    }

    public function testVisibleLengthLimitUsesRenderedTextNotRawHtml(): void
    {
        $png = $this->onePixelPng();
        $attachmentId = $this->makeRealAttachment('image/png', 'png', $png);
        $productId = $this->makeProduct(['name' => 'کالای محدودیت طول', 'price' => '25000', 'regular_price' => '30000', 'image_id' => $attachmentId]);
        $dest = $this->makeDestination('telegram');
        update_post_meta($productId, '_wctbp_caption_telegram', 'x {link}');
        $base = Publisher::render($productId, 0, (int) $dest['id']);
        $this->assertTrue($base['ok'] ?? false, (string) ($base['error'] ?? ''));
        $overhead = (int) $base['length'] - 1;

        update_post_meta($productId, '_wctbp_caption_telegram', str_repeat('a', 1024 - $overhead) . ' {link}');
        $fits = Publisher::render($productId, 0, (int) $dest['id']);
        $this->assertTrue($fits['ok'] ?? false, (string) ($fits['error'] ?? ''));
        $this->assertSame(1024, (int) $fits['length']);
        $this->assertSame('photo', $fits['mode']);
        $this->assertGreaterThan(1024, strlen((string) $fits['text']), 'raw HTML with href may exceed 1024 while visible text fits');

        update_post_meta($productId, '_wctbp_caption_telegram', str_repeat('a', 1025 - $overhead) . ' {link}');
        $tooLong = Publisher::render($productId, 0, (int) $dest['id']);
        $this->assertFalse($tooLong['ok']);
        $this->assertStringContainsString('1024', (string) $tooLong['error']);
        $this->assertSame('photo', $tooLong['mode']);
    }

    public function testLocalHostLinkProducesNonBlockingPublicUrlWarningInPreviewRenderAndDelivery(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای لینک محلی', 'price' => '33000', 'regular_price' => '35000']);
        $rewrite = static function (string $url): string {
            return (string) preg_replace('#^https?://[^/]+#', 'http://127.0.0.1:8098', $url);
        };
        add_filter('home_url', static fn (): string => 'http://127.0.0.1:8098', 10, 1);
        add_filter('post_link', $rewrite, 10, 1);
        add_filter('post_type_link', $rewrite, 10, 1);
        try {
            $render = Publisher::render($productId, 0, (int) $dest['id']);
            $this->assertTrue($render['ok'] ?? false, (string) ($render['error'] ?? ''));
            $this->assertStringStartsWith('http://127.0.0.1:8098', (string) $render['link']);
            $warnings = implode(' ', (array) $render['warnings']);
            $this->assertStringContainsString('هشدار', $warnings);
            $this->assertStringNotContainsString('http', (string) $render['visible_text']);

            // Preview endpoint stores visible text + warning and renders them safely.
            $admin = $this->makeAdminUser();
            $_POST = [
                '_wctbp_nonce' => wp_create_nonce('wctbp_preview'),
                'context' => 'product',
                'product_id' => (string) $productId,
                'variation_id' => '0',
                'destination_id' => (string) $dest['id'],
                'template_id' => '0',
            ];
            $redirect = $this->captureRedirect(static function (): void {
                Admin_Products::handlePreview();
            });
            $this->clearPost();
            $this->assertStringContainsString('page=wctbp-products', $redirect);
            $preview = get_transient('wctbp_preview_' . $admin);
            $this->assertIsArray($preview);
            $this->assertSame($render['visible_text'], $preview['visible_text']);
            $this->assertStringContainsString('هشدار', implode(' ', (array) $preview['warnings']));
            $this->assertStringNotContainsString('http', (string) $preview['visible_text']);
            ob_start();
            Admin_Products::renderPreviewBox($preview);
            $html = (string) ob_get_clean();
            $this->assertStringContainsString($render['visible_text'], $html);
            $this->assertStringContainsString('هشدار', $html);
            $this->assertStringContainsString('متن فنی ارسال‌شده به API', $html);

            // Delivery remains allowed and records the warning in job snapshot + events.
            $this->http->when('sendMessage', HttpMock::ok(['message_id' => 6262]));
            $jobId = $this->assertQueued(Publisher::sync($productId, 0, (int) $dest['id'], 'manual', 0, true));
            $jobRow = $this->job($jobId);
            $snapshot = json_decode((string) $jobRow->snapshot_json, true);
            $this->assertStringContainsString('هشدار', implode(' ', (array) $snapshot['warnings']));
            Queue::processJob($jobId);
            $this->assertSame('success', $this->job($jobId)->status);
            $sent = $this->http->calls('sendMessage')[0];
            $this->assertStringStartsWith('http://127.0.0.1:8098', (string) json_decode((string) $sent['body']['reply_markup'], true)['inline_keyboard'][0][0]['url']);
            $this->assertSame('HTML', $sent['body']['parse_mode']);
            $events = Events::recent(20, (int) $dest['id'], $productId);
            $warningEvents = array_values(array_filter($events, static fn ($event): bool => (string) $event->event === 'render_warning'));
            $this->assertNotEmpty($warningEvents);
            $this->assertStringContainsString('هشدار', (string) $warningEvents[0]->message);
            $this->assertSame('published', $this->state((int) $dest['id'], $productId)->state);
        } finally {
            remove_all_filters('home_url');
            remove_all_filters('post_link');
            remove_all_filters('post_type_link');
            delete_transient('wctbp_preview_' . get_current_user_id());
            wp_set_current_user(0);
        }
    }

    public function testVariableProductVariationInheritsParentImageAndPublishesOwnPrice(): void
    {
        $png = $this->onePixelPng();
        $attachmentId = $this->makeRealAttachment('image/png', 'png', $png);
        $parent = new \WC_Product_Variable();
        $parent->set_name('پیراهن تست متغیر');
        $parent->set_status('publish');
        $parent->set_image_id($attachmentId);
        $sizeAttribute = new \WC_Product_Attribute();
        $sizeAttribute->set_name('Size');
        $sizeAttribute->set_options(['small', 'large']);
        $sizeAttribute->set_visible(true);
        $sizeAttribute->set_variation(true);
        $parent->set_attributes([$sizeAttribute]);
        $parentId = (int) $parent->save();
        $this->assertGreaterThan(0, $parentId);

        $variation = new \WC_Product_Variation();
        $variation->set_parent_id($parentId);
        $variation->set_attributes(['size' => 'large']);
        $variation->set_regular_price('210000');
        $variation->set_sale_price('199000');
        $variation->set_manage_stock(true);
        $variation->set_stock_quantity(3);
        $variation->set_stock_status('instock');
        $variationId = (int) $variation->save();
        $this->assertGreaterThan(0, $variationId);
        if (class_exists('\\WC_Product_Variable') && method_exists('\\WC_Product_Variable', 'sync')) {
            \WC_Product_Variable::sync($parentId);
        }

        $telegram = $this->makeDestination('telegram');
        $bale = $this->makeDestination('bale');
        $tgRender = Publisher::render($parentId, $variationId, (int) $telegram['id']);
        $this->assertTrue($tgRender['ok'] ?? false, (string) ($tgRender['error'] ?? ''));
        $this->assertSame('photo', $tgRender['mode']);
        $this->assertSame($attachmentId, (int) $tgRender['media']['photo']['id']);
        $this->assertSame('photo|' . $attachmentId . '|', substr((string) $tgRender['media_identity'], 0, strlen('photo|' . $attachmentId . '|')));
        $this->assertStringContainsString('199,000', (string) $tgRender['visible_text']);
        $this->assertStringContainsString('پیراهن تست متغیر', (string) $tgRender['visible_text']);
        $this->assertStringContainsString('large', (string) $tgRender['visible_text']);
        $this->assertStringContainsString('پیراهن تست متغیر', (string) $tgRender['visible_text']);
        $this->assertStringNotContainsString('http', (string) $tgRender['visible_text']);

        $baleRender = Publisher::render($parentId, $variationId, (int) $bale['id']);
        $this->assertTrue($baleRender['ok'] ?? false, (string) ($baleRender['error'] ?? ''));
        $this->assertSame('button', $baleRender['path']);
        $this->assertTrue($baleRender['has_button']);
        $this->assertStringNotContainsString('[مشاهده محصول](', (string) $baleRender['text']);
        $this->assertStringContainsString('large', (string) $baleRender['visible_text']);

        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 7101]));
        $this->http->when('sendPhoto', HttpMock::ok(['message_id' => 7102]));
        $tgJob = $this->assertQueued(Publisher::sync($parentId, $variationId, (int) $telegram['id'], 'manual', 0, true));
        $baleJob = $this->assertQueued(Publisher::sync($parentId, $variationId, (int) $bale['id'], 'manual', 0, true));
        Queue::processJob($tgJob);
        Queue::processJob($baleJob);
        $this->assertSame('success', $this->job($tgJob)->status);
        $this->assertSame('success', $this->job($baleJob)->status);
        $this->assertSame($variationId, (int) $this->state((int) $telegram['id'], $parentId, $variationId)->variation_id);
        $this->assertSame('published', $this->state((int) $bale['id'], $parentId, $variationId)->state);
        $calls = $this->http->calls('sendPhoto');
        $this->assertCount(2, $calls);
        $this->assertSame($png, $calls[0]['files']['photo']['content']);
        $this->assertSame($png, $calls[1]['files']['photo']['content']);
        $this->assertStringContainsString('199,000', $calls[0]['body']['caption']);

        // Variation price change edits the same message with the same image.
        $loaded = wc_get_product($variationId);
        $this->assertNotNull($loaded);
        $loaded->set_regular_price('230000');
        $loaded->set_sale_price('189000');
        $loaded->save();
        $this->http->when('editMessageCaption', HttpMock::ok(['message_id' => 7101]));
        $editJob = $this->assertQueued(Publisher::sync($parentId, $variationId, (int) $telegram['id'], 'product_change', 0, true));
        $this->assertSame('edit', $this->job($editJob)->operation);
        Queue::processJob($editJob);
        $edit = $this->http->calls('editMessageCaption')[0];
        $this->assertSame('7101', $edit['body']['message_id']);
        $this->assertSame('HTML', $edit['body']['parse_mode']);
        $this->assertStringContainsString('189,000', $edit['body']['caption']);
        $this->assertStringNotContainsString('http', Message::visibleText((string) $edit['body']['caption'], 'telegram'));
        $this->assertSame('published', $this->state((int) $telegram['id'], $parentId, $variationId)->state);
    }

    public function testProductWithoutValidPermalinkFailsRenderWithClearError(): void
    {
        $dest = $this->makeDestination('telegram');
        $productId = $this->makeProduct(['name' => 'کالای بدون لینک', 'price' => '10000', 'regular_price' => '12000']);
        add_filter('post_link', '__return_empty_string', 10, 1);
        add_filter('post_type_link', '__return_empty_string', 10, 1);
        add_filter('woocommerce_product_get_permalink', '__return_empty_string', 10, 1);
        $render = Publisher::render($productId, 0, (int) $dest['id']);
        $this->assertFalse($render['ok']);
        $this->assertStringContainsString('نشانی محصول', (string) $render['error']);
        $this->assertSame('', (string) ($render['link'] ?? ''));
    }
}
