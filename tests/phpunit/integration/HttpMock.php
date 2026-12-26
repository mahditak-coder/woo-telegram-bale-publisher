<?php
/**
 * Explicit HTTP mock for external Telegram/Bale Bot API calls.
 *
 * Every request is intercepted through `pre_http_request`; any unmocked or
 * non-provider URL returns WP_Error so a test can never reach the network.
 */
declare(strict_types=1);

namespace WCTBP\Tests\Integration;

final class HttpMock
{
    /** @var array<string, array<int, mixed>> */
    private array $responses = [];

    /** @var array<string, callable> */
    private array $handlers = [];

    /** @var array<int, array<string, mixed>> */
    public array $requests = [];

    /** @var array<int, string> Extra URL prefixes (e.g. customer Worker URLs) allowed in a test. */
    private array $allowedPrefixes = [];

    private bool $installed = false;

    public function allowUrl(string $prefix): void
    {
        $this->allowedPrefixes[] = $prefix;
    }

    public function install(): void
    {
        add_filter('pre_http_request', [$this, 'handle'], 10, 3);
        $this->installed = true;
    }

    public function remove(): void
    {
        if ($this->installed) {
            remove_filter('pre_http_request', [$this, 'handle'], 10);
            $this->installed = false;
        }
    }

    /**
     * Queues one or many responses for an API method (sendMessage, getMe, ...).
     *
     * @param array<string, mixed>|\WP_Error|array<int, array<string, mixed>|\WP_Error> $response
     */
    public function when(string $method, $response): void
    {
        $isList = is_array($response) && array_is_list($response) && isset($response[0]) && is_array($response[0]) && (isset($response[0]['response']) || $response[0] instanceof \WP_Error);
        $queue = $isList ? $response : [$response];
        foreach ($queue as $item) {
            $this->responses[$method][] = $item;
        }
    }

    public function handler(string $method, callable $handler): void
    {
        $this->handlers[$method] = $handler;
    }

    /**
     * @param mixed $preempt
     * @param array<string, mixed> $args
     * @return mixed
     */
    public function handle($preempt, array $args, string $url)
    {
        if ($preempt !== false && $preempt !== null) {
            return $preempt;
        }
        if (!preg_match('#^https://(api\.telegram\.org|tapi\.bale\.ai)/bot[^/]+/([A-Za-z]+)#', $url, $matches)) {
            $allowed = false;
            foreach ($this->allowedPrefixes as $prefix) {
                if (str_starts_with($url, $prefix)) {
                    $allowed = true;
                    break;
                }
            }
            if (!$allowed) {
                return new \WP_Error('wctbp_test_blocked_http', 'Blocked non-provider HTTP in tests: ' . $url);
            }
            $target = '';
            $headers = $args['headers'] ?? [];
            if (is_array($headers)) {
                foreach ($headers as $headerName => $headerValue) {
                    if (strtolower((string) $headerName) === 'x-wctbp-target' && is_scalar($headerValue)) {
                        $target = (string) $headerValue;
                    }
                }
            }
            if (!preg_match('#^/bot[^/]+/([A-Za-z]+)#', $target, $targetMatch)) {
                return new \WP_Error('wctbp_test_bad_worker_target', 'Worker request missing a valid X-WCTBP-Target header: ' . $url);
            }
            $matches[2] = $targetMatch[1];
        }
        $method = $matches[2];
        $body = $args['body'] ?? [];
        $files = [];
        $multipart = false;
        if (is_string($body)) {
            $contentType = '';
            $headers = $args['headers'] ?? [];
            if (is_array($headers)) {
                foreach ($headers as $headerName => $headerValue) {
                    if (strtolower((string) $headerName) === 'content-type' && is_scalar($headerValue)) {
                        $contentType = (string) $headerValue;
                    }
                }
            } elseif (is_scalar($headers)) {
                $contentType = (string) $headers;
            }
            if (stripos($contentType, 'multipart/form-data') !== false) {
                $multipart = true;
                [$body, $files] = self::parseMultipart($body, $contentType);
            } else {
                $parsed = [];
                parse_str($body, $parsed);
                $body = $parsed;
            }
        }
        if (!is_array($body)) {
            $body = [];
        }
        $query = [];
        $urlQuery = (string) parse_url($url, PHP_URL_QUERY);
        if ($urlQuery !== '') {
            parse_str($urlQuery, $query);
        }
        $record = [
            'url' => $url,
            'method' => $method,
            'body' => $body,
            'files' => $files,
            'multipart' => $multipart,
            'query' => $query,
            'args' => $args,
        ];
        $this->requests[] = $record;

        if (isset($this->handlers[$method])) {
            return ($this->handlers[$method])($record);
        }
        if (!empty($this->responses[$method])) {
            return array_shift($this->responses[$method]);
        }
        return new \WP_Error('wctbp_test_unexpected_http', 'Unexpected mocked HTTP call: ' . $method);
    }

    /**
     * Parses a multipart/form-data request body into text fields and files.
     *
     * @return array{0:array<string,string>, 1:array<string,array{filename:string,mime:string,content:string,size:int}>}
     */
    private static function parseMultipart(string $body, string $contentType): array
    {
        $fields = [];
        $files = [];
        if (!preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i', $contentType, $match)) {
            return [$fields, $files];
        }
        $boundary = (string) ($match[1] !== '' ? $match[1] : ($match[2] ?? ''));
        if ($boundary === '') {
            return [$fields, $files];
        }
        $chunks = explode('--' . $boundary, $body);
        foreach ($chunks as $chunk) {
            if ($chunk === '' || str_starts_with($chunk, '--')) {
                continue;
            }
            if (str_starts_with($chunk, "\r\n")) {
                $chunk = substr($chunk, 2);
            }
            $split = strpos($chunk, "\r\n\r\n");
            if ($split === false) {
                continue;
            }
            $rawHeaders = substr($chunk, 0, $split);
            $content = substr($chunk, $split + 4);
            if (str_ends_with($content, "\r\n")) {
                $content = substr($content, 0, -2);
            }
            $headers = [];
            foreach (explode("\r\n", $rawHeaders) as $line) {
                $pos = strpos($line, ':');
                if ($pos === false) {
                    continue;
                }
                $headers[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
            }
            $disposition = $headers['content-disposition'] ?? '';
            if (!preg_match('/name="([^"]*)"/', $disposition, $nameMatch)) {
                continue;
            }
            $name = (string) $nameMatch[1];
            if (preg_match('/filename="([^"]*)"/', $disposition, $fileMatch)) {
                $files[$name] = [
                    'filename' => (string) $fileMatch[1],
                    'mime' => (string) ($headers['content-type'] ?? 'application/octet-stream'),
                    'content' => $content,
                    'size' => strlen($content),
                ];
            } else {
                $fields[$name] = $content;
            }
        }
        return [$fields, $files];
    }

    /** @return array<int, array<string, mixed>> */
    public function calls(string $method): array
    {
        return array_values(array_filter($this->requests, static fn (array $r): bool => $r['method'] === $method));
    }

    public function count(string $method): int
    {
        return count($this->calls($method));
    }

    public function reset(): void
    {
        $this->requests = [];
        $this->responses = [];
        $this->handlers = [];
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    public static function json(int $httpCode, array $payload, array $headers = []): array
    {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        return [
            'headers' => $lower,
            'body' => (string) wp_json_encode($payload),
            'response' => ['code' => $httpCode, 'message' => (string) (get_status_header_desc($httpCode) ?: 'Response')],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /** @param array<string, mixed> $result */
    /** @param array<string, mixed> $headers */
    public static function raw(int $httpCode, string $body, array $headers = []): array
    {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower($name)] = $value;
        }
        return [
            'headers' => $lower,
            'body' => $body,
            'response' => ['code' => $httpCode, 'message' => (string) (get_status_header_desc($httpCode) ?: 'Response')],
            'cookies' => [],
            'filename' => null,
        ];
    }

    /** @param mixed $result */
    public static function ok($result = []): array
    {
        return self::json(200, ['ok' => true, 'result' => $result]);
    }

    public static function apiError(int $errorCode, string $description, int $httpCode = 200, ?int $retryAfter = null): array
    {
        $payload = ['ok' => false, 'error_code' => $errorCode, 'description' => $description];
        $headers = [];
        if ($retryAfter !== null) {
            $payload['parameters'] = ['retry_after' => $retryAfter];
            $headers['Retry-After'] = (string) $retryAfter;
        }
        return self::json($httpCode, $payload, $headers);
    }

    public static function rateLimited(int $retryAfter = 5): array
    {
        return self::apiError(429, 'Too Many Requests: retry after ' . $retryAfter, 429, $retryAfter);
    }

    public static function serverError(): array
    {
        return self::json(500, ['ok' => false, 'error_code' => 500, 'description' => 'Internal Server Error']);
    }

    public static function timeout(): \WP_Error
    {
        return new \WP_Error('http_request_failed', 'cURL error 28: Operation timed out after 20001 milliseconds');
    }

    public static function connectionReset(): \WP_Error
    {
        return new \WP_Error('http_request_failed', 'cURL error 52: Empty reply from server');
    }
}
