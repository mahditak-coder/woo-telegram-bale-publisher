<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Transport;

final class TransportTest extends TestCase
{
    private const SECRET = 'unit-test-worker-secret-0123456789';

    public function testDirectRouteKeepsOriginalUrlAndAddsNoHeaders(): void
    {
        $url = 'https://api.telegram.org/bot123:ABC/getMe';
        $plan = Transport::planRequest('GET', $url, ['provider' => 'telegram', 'mode' => Transport::ROUTE_DIRECT]);
        $this->assertSame($url, $plan['url']);
        $this->assertSame([], $plan['headers']);
        $this->assertSame('', $plan['secret']);
        $this->assertSame('', $plan['error']);

        $default = Transport::planRequest('POST', $url, []);
        $this->assertSame($url, $default['url']);
        $this->assertSame([], $default['headers']);
    }

    public function testWorkerRouteRewritesTelegramRequestsAndPreservesTargetPathAndQuery(): void
    {
        $worker = 'https://wctbp-relay.example.workers.dev/relay';
        $route = [
            'provider' => 'telegram',
            'mode' => Transport::ROUTE_WORKER,
            'worker_url' => $worker,
            'secret' => self::SECRET,
        ];
        $plan = Transport::planRequest('GET', 'https://api.telegram.org/bot123:ABC/getMe?offset=5', $route);
        $this->assertSame('', $plan['error']);
        $this->assertSame($worker, $plan['url']);
        $this->assertSame('/bot123:ABC/getMe?offset=5', $plan['headers']['X-WCTBP-Target']);
        $this->assertSame(self::SECRET, $plan['headers']['X-WCTBP-Secret']);
        $this->assertSame(self::SECRET, $plan['secret']);

        $post = Transport::planRequest('POST', 'https://api.telegram.org/bot123:ABC/sendPhoto', $route);
        $this->assertSame($worker, $post['url']);
        $this->assertSame('/bot123:ABC/sendPhoto', $post['headers']['X-WCTBP-Target']);
    }

    public function testWorkerRouteNeverAppliesToBaleOrNonTelegramHosts(): void
    {
        $route = [
            'provider' => 'bale',
            'mode' => Transport::ROUTE_WORKER,
            'worker_url' => 'https://wctbp-relay.example.workers.dev',
            'secret' => self::SECRET,
        ];
        $baleUrl = 'https://tapi.bale.ai/bot123:ABC/getMe';
        $bale = Transport::planRequest('GET', $baleUrl, $route);
        $this->assertSame($baleUrl, $bale['url']);
        $this->assertSame([], $bale['headers']);

        $telegramRoute = [
            'provider' => 'telegram',
            'mode' => Transport::ROUTE_WORKER,
            'worker_url' => 'https://wctbp-relay.example.workers.dev',
            'secret' => self::SECRET,
        ];
        $other = Transport::planRequest('GET', 'https://api.bale.ai/bot123:ABC/getMe', $telegramRoute);
        $this->assertSame('https://api.bale.ai/bot123:ABC/getMe', $other['url']);
        $this->assertSame([], $other['headers']);
    }

    public function testWorkerRouteRejectsInvalidUrlSecretAndTarget(): void
    {
        $base = ['provider' => 'telegram', 'mode' => Transport::ROUTE_WORKER];
        $badUrl = Transport::planRequest('GET', 'https://api.telegram.org/bot1:a/getMe', $base + ['worker_url' => 'http://insecure.example.test', 'secret' => self::SECRET]);
        $this->assertNotSame('', $badUrl['error']);
        $this->assertStringContainsString('Worker', $badUrl['error']);

        $badSecret = Transport::planRequest('GET', 'https://api.telegram.org/bot1:a/getMe', $base + ['worker_url' => 'https://w.example.test', 'secret' => 'short']);
        $this->assertNotSame('', $badSecret['error']);
        $this->assertStringContainsString('رمز', $badSecret['error']);

        $noSecret = Transport::planRequest('GET', 'https://api.telegram.org/bot1:a/getMe', $base + ['worker_url' => 'https://w.example.test']);
        $this->assertNotSame('', $noSecret['error']);

        $badTarget = Transport::planRequest('GET', 'https://api.telegram.org/not-bot-path', $base + ['worker_url' => 'https://w.example.test', 'secret' => self::SECRET]);
        $this->assertNotSame('', $badTarget['error']);
    }

    public function testWorkerUrlValidationRequiresHttpsHostAndRejectsTelegramAndQuery(): void
    {
        $this->assertSame('https://relay.example.test', Transport::validateWorkerUrl('https://relay.example.test/'));
        $this->assertSame('https://relay.example.test/edge', Transport::validateWorkerUrl('https://relay.example.test/edge/'));
        $this->assertSame('', Transport::validateWorkerUrl('http://relay.example.test'));
        $this->assertSame('', Transport::validateWorkerUrl(''));
        $this->assertSame('', Transport::validateWorkerUrl('https://api.telegram.org'));
        $this->assertSame('', Transport::validateWorkerUrl('https://sub.telegram.org/relay'));
        $this->assertSame('', Transport::validateWorkerUrl('https://user:pass@relay.example.test'));
        $this->assertSame('', Transport::validateWorkerUrl('https://relay.example.test/?token=abc'));
        $this->assertSame('', Transport::validateWorkerUrl('https://relay.example.test/#fragment'));
        $this->assertSame('', Transport::validateWorkerUrl("https://relay.example.test/\nX"));
    }

    public function testSecretValidation(): void
    {
        $this->assertTrue(Transport::isValidSecret(self::SECRET));
        $this->assertFalse(Transport::isValidSecret('too-short'));
        $this->assertFalse(Transport::isValidSecret('has a space inside the secret value'));
        $this->assertFalse(Transport::isValidSecret(str_repeat('a', 257)));
    }

    public function testWpProxyRouteFailsHonestlyWhenWordPressProxyIsNotConfigured(): void
    {
        if (defined('WP_PROXY_HOST') && defined('WP_PROXY_PORT')) {
            $this->markTestSkipped('WP_PROXY_HOST/WP_PROXY_PORT are defined in this process.');
        }
        $plan = Transport::planRequest('GET', 'https://api.telegram.org/bot1:a/getMe', [
            'provider' => 'telegram',
            'mode' => Transport::ROUTE_WP_PROXY,
        ]);
        $this->assertNotSame('', $plan['error']);
        $this->assertStringContainsString('WP_PROXY_HOST', $plan['error']);
        $status = Transport::wpProxyStatus();
        $this->assertFalse($status['configured']);
        $this->assertFalse($status['enabled']);
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    public function testWpProxyRouteIsAcceptedWhenWordPressProxyConstantsAreDefined(): void
    {
        if (!defined('WP_PROXY_HOST')) {
            define('WP_PROXY_HOST', 'proxy.example.test');
        }
        if (!defined('WP_PROXY_PORT')) {
            define('WP_PROXY_PORT', '8080');
        }
        $status = Transport::wpProxyStatus();
        $this->assertTrue($status['configured']);
        $this->assertTrue($status['enabled']);
        $this->assertFalse($status['bypassed']);
        $plan = Transport::planRequest('GET', 'https://api.telegram.org/bot1:a/getMe', [
            'provider' => 'telegram',
            'mode' => Transport::ROUTE_WP_PROXY,
        ]);
        $this->assertSame('', $plan['error']);
        $this->assertSame('https://api.telegram.org/bot1:a/getMe', $plan['url']);
        $this->assertSame([], $plan['headers']);
    }
}
