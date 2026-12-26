<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Bale_Provider;
use WCTBP\Provider;
use WCTBP\Providers;
use WCTBP\Telegram_Provider;

final class ProviderTest extends TestCase
{
    private function harness(array $capabilities = ['text', 'photo', 'video', 'inline_url']): Provider
    {
        return new class ($capabilities) extends Provider {
            /** @var array<int, string> */
            private array $caps;

            /** @param array<int, string> $caps */
            public function __construct(array $caps)
            {
                $this->caps = $caps;
            }

            public function key(): string { return 'harness'; }
            public function label(): string { return 'Harness'; }
            protected function apiBase(): string { return 'https://api.example.test/'; }
            public function capabilities(): array { return $this->caps; }
            public function rateLimits(): array { return ['min_interval_ms' => 1000, 'max_per_minute' => 30]; }
            public function exposeEndpoint(string $token, string $method): string { return $this->endpoint($token, $method); }
            public function exposeClassify(array $response, bool $editing, string $token, string $remoteId = ''): array { return $this->classify($response, $editing, $token, $remoteId); }
        };
    }

    private function response(int $code, ?array $json = null, string $transportError = '', int $retryAfter = 0): array
    {
        return ['transport_error' => $transportError, 'http_code' => $code, 'body' => '', 'json' => $json, 'retry_after' => $retryAfter];
    }

    public function testRegistryContainsOnlyTelegramAndBale(): void
    {
        $all = Providers::all();
        $this->assertSame(['telegram', 'bale'], array_keys($all));
        $this->assertInstanceOf(Telegram_Provider::class, Providers::get('telegram'));
        $this->assertInstanceOf(Bale_Provider::class, Providers::get('bale'));
        $this->assertNull(Providers::get('whatsapp'));
        $this->assertNull(Providers::get(''));
    }

    public function testProviderCapabilitiesMatchOfficialApiContracts(): void
    {
        $telegram = new Telegram_Provider();
        $bale = new Bale_Provider();
        $this->assertSame('telegram', $telegram->key());
        $this->assertSame('bale', $bale->key());
        $this->assertTrue($telegram->supports('get_chat_member'));
        $this->assertTrue($bale->supports('get_chat_member'), 'Bale documents getChatMember in its official Bot API docs');
        $this->assertTrue($bale->supports('inline_url'));
        $this->assertTrue($telegram->supports('disable_web_page_preview'));
        $this->assertTrue($telegram->supports('supports_streaming'));
        $this->assertFalse($bale->supports('disable_web_page_preview'), 'Bale sendMessage docs omit disable_web_page_preview');
        $this->assertFalse($bale->supports('supports_streaming'), 'Bale sendVideo docs omit supports_streaming');
        $this->assertTrue($telegram->supports('parse_mode_html'));
        $this->assertTrue($telegram->supports('markdown_links'));
        $this->assertTrue($bale->supports('markdown_links'));
        $this->assertFalse($bale->supports('parse_mode_html'), 'Bale docs do not define parse_mode');
        $this->assertTrue($telegram->supports('edit_media'), 'Telegram supports editMessageMedia and InputMedia');
        $this->assertFalse($bale->supports('edit_media'), 'Bale API has no editMessageMedia or InputMedia endpoint');
        $this->assertSame(['text', 'photo', 'video'], $telegram->mediaModes());
        $this->assertSame(['text', 'photo', 'video'], $bale->mediaModes());
        $this->assertGreaterThan(0, $telegram->rateLimits()['max_per_minute']);
        $this->assertSame(1000, $bale->rateLimits()['min_interval_ms'], 'Bale uses conservative plugin-side defaults');
        $this->assertSame(20, $bale->rateLimits()['max_per_minute']);
    }

    public function testMediaModesReflectCapabilities(): void
    {
        $textOnly = $this->harness(['text']);
        $this->assertSame(['text'], $textOnly->mediaModes());
        $photoOnly = $this->harness(['text', 'photo']);
        $this->assertSame(['text', 'photo'], $photoOnly->mediaModes());
    }

    public function testEndpointFormatting(): void
    {
        $harness = $this->harness();
        $this->assertSame('https://api.example.test/bot123:ABC/getMe', $harness->exposeEndpoint('123:ABC', 'getMe'));
    }

    public function testClassifySuccessfulSend(): void
    {
        $result = $this->harness()->exposeClassify(
            $this->response(200, ['ok' => true, 'result' => ['message_id' => 77]]),
            false,
            'token'
        );
        $this->assertTrue($result['ok']);
        $this->assertFalse($result['ambiguous']);
        $this->assertFalse($result['retryable']);
        $this->assertSame('77', $result['external_id']);
        $this->assertSame('ok', $result['result_code']);
    }

    public function testClassifyEditNotModifiedIsSuccess(): void
    {
        $json = ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: message is not modified'];
        $result = $this->harness()->exposeClassify($this->response(200, $json), true, 'token', '55');
        $this->assertTrue($result['ok']);
        $this->assertSame('not_modified', $result['result_code']);
        $this->assertSame('55', $result['external_id']);

        $http400 = $this->harness()->exposeClassify(
            $this->response(400, ['ok' => false, 'description' => 'Bad Request: message is not modified']),
            true,
            'token',
            '55'
        );
        $this->assertTrue($http400['ok']);
        $this->assertSame('not_modified', $http400['result_code']);
    }

    public function testClassifyRateLimitIsControlledRetryable(): void
    {
        $json = ['ok' => false, 'error_code' => 429, 'description' => 'Too Many Requests: retry later', 'parameters' => ['retry_after' => 12]];
        $result = $this->harness()->exposeClassify($this->response(200, $json, '', 12), false, 'token');
        $this->assertFalse($result['ok']);
        $this->assertTrue($result['retryable']);
        $this->assertFalse($result['ambiguous']);
        $this->assertSame(12, $result['retry_after']);
        $this->assertSame('rate_limited', $result['result_code']);

        $http = $this->harness()->exposeClassify($this->response(429, ['description' => 'slow down'], '', 9), false, 'token');
        $this->assertTrue($http['retryable']);
        $this->assertSame(9, $http['retry_after']);
    }

    public function testClassifyServerAndTransportFailuresAreAmbiguousAndNeverAutoRetry(): void
    {
        foreach ([
            $this->response(0, null, 'cURL error 28: timeout'),
            $this->response(500, ['description' => 'Internal']),
            $this->response(502, null),
            $this->response(408, null),
            $this->response(200, ['ok' => false, 'error_code' => 500, 'description' => 'server error']),
            $this->response(200, null),
        ] as $response) {
            $result = $this->harness()->exposeClassify($response, false, 'token');
            $this->assertFalse($result['ok']);
            $this->assertTrue($result['ambiguous'], 'must be ambiguous: ' . wp_json_encode($response));
            $this->assertFalse($result['retryable'], 'ambiguous failures must never be auto-retried');
            $this->assertFalse($result['definitive']);
        }

        $transport = $this->harness()->exposeClassify($this->response(0, null, 'timeout'), false, 'token');
        $this->assertSame('unknown_transport', $transport['result_code']);
        $invalid = $this->harness()->exposeClassify($this->response(200, null), false, 'token');
        $this->assertSame('invalid_response', $invalid['result_code']);
        $server = $this->harness()->exposeClassify($this->response(503, null), false, 'token');
        $this->assertSame('ambiguous_http', $server['result_code']);
    }

    public function testClassifyDefinitiveRejections(): void
    {
        $api = $this->harness()->exposeClassify(
            $this->response(200, ['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found']),
            false,
            'token'
        );
        $this->assertFalse($api['ok']);
        $this->assertTrue($api['definitive']);
        $this->assertFalse($api['retryable']);
        $this->assertFalse($api['ambiguous']);
        $this->assertSame('api_rejected', $api['result_code']);

        $http403 = $this->harness()->exposeClassify($this->response(403, ['description' => 'Forbidden: bot was blocked by the user']), false, 'token');
        $this->assertTrue($http403['definitive']);
        $this->assertFalse($http403['retryable']);
        $this->assertSame('http_403', $http403['result_code']);
    }

    public function testClassifyRedactsTokenFromApiDescription(): void
    {
        $token = '123456789:AAVerySecretTokenValueForRedaction12345';
        $result = $this->harness()->exposeClassify(
            $this->response(200, ['ok' => false, 'error_code' => 401, 'description' => 'Unauthorized for ' . $token]),
            false,
            $token
        );
        $this->assertStringNotContainsString($token, (string) $result['error']);
        $this->assertStringContainsString('[REDACTED]', (string) $result['error']);
    }

    public function testReplyMarkupOnlyWhenSupportedAndUrlValid(): void
    {
        $telegram = new Telegram_Provider();
        $markup = $telegram->replyMarkup('https://shop.example.test/product/1');
        $decoded = json_decode($markup, true);
        $this->assertIsArray($decoded);
        $this->assertSame('https://shop.example.test/product/1', $decoded['inline_keyboard'][0][0]['url']);
        $this->assertSame('', $telegram->replyMarkup('javascript:alert(1)'));

        $noButtons = $this->harness(['text', 'photo', 'video']);
        $this->assertSame('', $noButtons->replyMarkup('https://shop.example.test/product/1'));
    }

    public function testSendRejectsInvalidPayloadBeforeAnyNetworkCall(): void
    {
        $harness = $this->harness(['text']);
        $unsupported = $harness->send('tok', '123', 'photo', ['text' => 'hi', 'photo_url' => 'https://example.test/a.jpg']);
        $this->assertSame('unsupported_mode', $unsupported['result_code']);
        $empty = $harness->send('tok', '123', 'text', ['text' => '']);
        $this->assertSame('invalid_text', $empty['result_code']);
        $tooLong = $harness->send('tok', '123', 'text', ['text' => str_repeat('a', Provider::TEXT_LIMIT + 1)]);
        $this->assertSame('invalid_text', $tooLong['result_code']);
    }

    public function testEditRejectsMediaKindChangeBeforeAnyNetworkCall(): void
    {
        $result = $this->harness()->edit('tok', '123', '55', 'photo', 'video', 'new text', '');
        $this->assertFalse($result['ok']);
        $this->assertSame('media_changed', $result['result_code']);
        $this->assertTrue($result['definitive']);
    }

    public function testDeleteEmptyRemoteIdIsIdempotentSuccess(): void
    {
        $result = $this->harness()->delete('tok', '123', '');
        $this->assertTrue($result['ok']);
        $this->assertSame('already_deleted', $result['result_code']);
    }

    public function testTelegramSendRejectsVisibleTextOverLimitDespiteShortHtmlMarkup(): void
    {
        $telegram = new Telegram_Provider();
        $tooLong = '<a href="https://shop.example.com/p">' . str_repeat('a', Provider::TEXT_LIMIT + 1) . '</a>';
        $result = $telegram->send('tok', '123', 'text', ['text' => $tooLong]);
        $this->assertFalse($result['ok']);
        $this->assertSame('invalid_text', $result['result_code']);
        $this->assertTrue($result['definitive']);

        $whitespace = $telegram->send('tok', '123', 'text', ['text' => "   \n  "]);
        $this->assertFalse($whitespace['ok']);
        $this->assertSame('invalid_text', $whitespace['result_code']);
    }

    public function testSendRejectsInvalidLocalPhotoFileBeforeAnyNetworkCall(): void
    {
        $telegram = new Telegram_Provider();
        $missing = $telegram->send('tok', '123', 'photo', [
            'text' => 'hi',
            'photo_file' => ['path' => '/nonexistent/wctbp-photo.jpg', 'mime' => 'image/jpeg', 'filename' => 'photo.jpg'],
        ]);
        $this->assertFalse($missing['ok']);
        $this->assertSame('invalid_media', $missing['result_code']);
        $this->assertTrue($missing['definitive']);
        $this->assertNotSame('', $missing['error']);

        $path = (string) tempnam(sys_get_temp_dir(), 'wctbp-provider-');
        file_put_contents($path, 'not an image');
        try {
            $corrupt = $telegram->send('tok', '123', 'photo', [
                'text' => 'hi',
                'photo_file' => ['path' => $path, 'mime' => 'image/jpeg', 'filename' => 'photo.jpg'],
            ]);
            $this->assertFalse($corrupt['ok']);
            $this->assertSame('invalid_media', $corrupt['result_code']);
            $this->assertStringContainsString('تصویر', $corrupt['error']);
        } finally {
            @unlink($path);
        }
    }

    public function testBaleDoesNotSupportEditMediaAndFailsBeforeAnyRequest(): void
    {
        $bale = new Bale_Provider();
        $result = $bale->editMedia(
            'tok',
            '123',
            '55',
            'photo',
            'کپشن جدید',
            'https://shop.example.test/p/1',
            [],
            'https://cdn.example.test/new.jpg'
        );
        $this->assertFalse($result['ok']);
        $this->assertSame('edit_media_unsupported', $result['result_code']);
        $this->assertTrue($result['definitive']);
        $this->assertStringContainsString('editMessageMedia', (string) $result['error']);

        $telegram = new Telegram_Provider();
        $missing = $telegram->editMedia('tok', '123', '55', 'photo', 'کپشن', '', [], '', '');
        $this->assertFalse($missing['ok']);
        $this->assertSame('missing_media', $missing['result_code']);
        $badMode = $telegram->editMedia('tok', '123', '55', 'text', 'کپشن', '', [], 'https://cdn.example.test/a.jpg');
        $this->assertFalse($badMode['ok']);
        $this->assertSame('unsupported_mode', $badMode['result_code']);
        $badText = $telegram->editMedia('tok', '123', '55', 'photo', '   ', '', [], 'https://cdn.example.test/a.jpg');
        $this->assertFalse($badText['ok']);
        $this->assertSame('invalid_text', $badText['result_code']);
        $badUrl = $telegram->editMedia('tok', '123', '55', 'video', 'کپشن', '', [], '', 'javascript:alert(1)');
        $this->assertFalse($badUrl['ok']);
        $this->assertSame('missing_media', $badUrl['result_code']);
    }
}
