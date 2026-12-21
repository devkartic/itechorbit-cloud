<?php

namespace App\AI\Providers;

use App\AI\ProviderFailure;
use Illuminate\Support\Facades\Http;
use Throwable;

final class PrivateJsonClient
{
    /** @param array<string, mixed> $payload
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    public function request(string $method, string $baseUrl, string $path, array $payload, array $headers = [], bool $allowMissing = false, bool $allowDisabled = false, ?int $timeoutSeconds = null): array
    {
        if (! config('ai.enabled') && ! $allowDisabled) {
            throw new ProviderFailure('AI services are disabled.');
        }
        $parts = parse_url($baseUrl);
        if (! is_array($parts) || ! in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || ! in_array($parts['path'] ?? '', ['', '/'], true)
            || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new ProviderFailure('Invalid AI service configuration.');
        }
        $maximum = (int) config('ai.max_response_bytes');
        $timeout = $timeoutSeconds ?? (int) config('ai.timeout');
        if ($maximum < 1024 || $maximum > 8 * 1024 * 1024 || $timeout < 1 || $timeout > 90) {
            throw new ProviderFailure('Invalid AI transport limits.');
        }
        try {
            $deadline = microtime(true) + $timeout;
            // No retries: a timed-out generation may still be consuming CPU.
            // Never follow redirects with the private service key.
            $response = Http::acceptJson()->withHeaders($headers)->connectTimeout(3)->timeout($timeout)
                ->withOptions(['allow_redirects' => false, 'stream' => true, 'proxy' => '', 'read_timeout' => $timeout])
                ->send($method, rtrim($baseUrl, '/').$path, ['json' => $payload]);
            $stream = $response->toPsrResponse()->getBody();
            try {
                if ($allowMissing && $method === 'GET' && $response->status() === 404) {
                    return [];
                }
                if (! $response->successful()) {
                    throw new ProviderFailure('AI service request failed.');
                }
                $length = $response->header('Content-Length');
                if ($length !== '' && (! ctype_digit($length) || (int) $length > $maximum)) {
                    throw new ProviderFailure('AI service response exceeds its limit.');
                }
                $body = '';
                while (! $stream->eof()) {
                    if (microtime(true) >= $deadline) {
                        throw new ProviderFailure('AI service response timed out.');
                    }
                    $body .= $stream->read(min(8192, $maximum + 1 - strlen($body)));
                    if (strlen($body) > $maximum) {
                        throw new ProviderFailure('AI service response exceeds its limit.');
                    }
                }
                if (microtime(true) >= $deadline) {
                    throw new ProviderFailure('AI service response timed out.');
                }
                $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
                if (! is_array($decoded) || array_is_list($decoded)) {
                    throw new ProviderFailure('Invalid AI service response.');
                }

                return $decoded;
            } finally {
                $stream->close();
            }
        } catch (ProviderFailure $e) {
            throw $e;
        } catch (Throwable) {
            // Do not retain the HTTP exception: its message can contain secrets.
            throw new ProviderFailure('AI service is unavailable or returned an invalid response.');
        }
    }
}
