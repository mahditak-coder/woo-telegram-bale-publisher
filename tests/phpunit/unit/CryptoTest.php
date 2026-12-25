<?php
declare(strict_types=1);

namespace WCTBP\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WCTBP\Crypto;

final class CryptoTest extends TestCase
{
    public function testEncryptDecryptRoundTripUsesVersionedPrefix(): void
    {
        $this->assertTrue(Crypto::available(), 'sodium secretbox must be available for fail-closed credential storage');
        $token = '123456789:AAExampleTokenForUnitTests_abcdefghijklmnop';
        $stored = Crypto::encrypt($token);
        $this->assertStringStartsWith('wctbp-enc:v1:', $stored);
        $this->assertStringNotContainsString($token, $stored);
        $this->assertSame($token, Crypto::decrypt($stored));
        $again = Crypto::encrypt($token);
        $this->assertNotSame($stored, $again, 'each encryption must use a fresh nonce');
        $this->assertSame($token, Crypto::decrypt($again));
    }

    public function testEncryptEmptyAndDecryptInvalidFailClosed(): void
    {
        $this->assertSame('', Crypto::encrypt(''));
        $this->assertSame('', Crypto::decrypt(''));
        $this->assertSame('', Crypto::decrypt('plain-token'));
        $this->assertSame('', Crypto::decrypt('wctbp-enc:v1:not-base64!!!'));
        $this->assertSame('', Crypto::decrypt('wctbp-enc:v1:'));
        $this->assertSame('', Crypto::decrypt('enc:legacy-not-supported-here'));
    }

    public function testDecryptTamperedCiphertextFailsClosed(): void
    {
        $stored = Crypto::encrypt('secret-token-value');
        $raw = base64_decode(substr($stored, strlen('wctbp-enc:v1:')), true);
        $this->assertIsString($raw);
        $this->assertNotSame('', $raw);
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);
        $tampered = 'wctbp-enc:v1:' . base64_encode($raw);
        $this->assertSame('', Crypto::decrypt($tampered));
    }

    public function testDecryptLegacyEnvelopeReadsOmniSellerFormat(): void
    {
        $secret = (string) AUTH_KEY;
        $key = hash('sha256', 'omniseller-hub|' . $secret, true);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox('legacy-bot-token-123', $nonce, $key);
        $legacy = 'enc:' . base64_encode($nonce . $box);
        $this->assertSame('legacy-bot-token-123', Crypto::decryptLegacy($legacy));
        $this->assertSame('', Crypto::decryptLegacy('wctbp-enc:v1:abc'));
        $this->assertSame('', Crypto::decryptLegacy('enc:!!!'));
    }

    public function testRedactRemovesTokensAndSecrets(): void
    {
        $known = '999999999:AAKnownTokenValueForRedactionTest';
        $text = 'failed for ' . $known . ' and raw 123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefgh plus Bearer abc.def-123';
        $redacted = Crypto::redact($text, $known);
        $this->assertStringNotContainsString($known, $redacted);
        $this->assertStringNotContainsString('ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefgh', $redacted);
        $this->assertStringNotContainsString('Bearer abc.def-123', $redacted);
        $this->assertStringContainsString('[REDACTED]', $redacted);

        $withStored = 'dump wctbp-enc:v1:' . base64_encode(random_bytes(40));
        $this->assertStringNotContainsString('wctbp-enc:v1:', Crypto::redact($withStored));
    }

    public function testScrubMasksSensitiveKeysRecursively(): void
    {
        $input = [
            'token' => 'abc',
            'nested' => [
                'Authorization' => 'Bearer xyz',
                'api_key' => 'key-1',
                'safe' => 'hello',
                'note' => 'contact 123456789:ABCDEFGHIJKLMNOPQRSTUVWXYZabc',
            ],
            'count' => 5,
            'flag' => true,
        ];
        $out = Crypto::scrub($input);
        $this->assertIsArray($out);
        $this->assertSame('[REDACTED]', $out['token']);
        $this->assertSame('[REDACTED]', $out['nested']['Authorization']);
        $this->assertSame('[REDACTED]', $out['nested']['api_key']);
        $this->assertSame('hello', $out['nested']['safe']);
        $this->assertStringNotContainsString('ABCDEFGHIJKLMNOPQRSTUVWXYZabc', (string) $out['nested']['note']);
        $this->assertSame(5, $out['count']);
        $this->assertTrue($out['flag']);
        $deep = Crypto::scrub(['a' => ['b' => ['c' => ['d' => ['e' => ['deep' => 'x']]]]]]);
        $this->assertNull($deep['a']['b']['c']['d']['e']);
    }

    public function testTruncateRespectsMultibyteLimit(): void
    {
        $this->assertSame('', Crypto::truncate('سلام', 0));
        $this->assertSame('سلام', Crypto::truncate('سلام دنیا', 4));
        $this->assertSame('abcd', Crypto::truncate('abcdef', 4));
    }
}
