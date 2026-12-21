<?php

namespace App\AI\Crawling;

final readonly class PinnedHttpsFetcher implements PublicFetcher
{
    public function __construct(private PublicDns $dns) {}

    public function fetch(string $origin, string $url, int $maximumBytes = 1048576): FetchedPage
    {
        if (! config('ai.crawling_enabled')) {
            throw new CrawlFailure('Website crawling is disabled.');
        }

        return $this->request($origin, $url, $maximumBytes);
    }

    public function fetchProof(string $origin, string $url, int $maximumBytes): FetchedPage
    {
        return $this->request($origin, $url, $maximumBytes);
    }

    private function request(string $origin, string $url, int $maximumBytes): FetchedPage
    {
        if (! extension_loaded('curl') || $maximumBytes < 1 || $maximumBytes > 1048576) {
            throw new CrawlFailure('Website crawling is disabled or unavailable.');
        }
        $url = SameOriginUrl::normalize($origin, $url);
        $host = (string) parse_url($url, PHP_URL_HOST);
        $addresses = $this->dns->addresses($host);
        foreach ($addresses as $address) {
            PublicAddress::validate($address);
        }
        // Exactly one validated address is pinned for this connection. There is no
        // second hostname resolution or ambient proxy, cookie jar, or redirect follow.
        $address = $addresses[0];
        $resolved = str_contains($address, ':') ? '['.$address.']' : $address;
        $handle = curl_init($url);
        if ($handle === false) {
            throw new CrawlFailure('Website transport is unavailable.');
        }
        $body = '';
        $headers = [];
        $headerBytes = 0;
        curl_setopt_array($handle, [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '', CURLOPT_RESOLVE => [$host.':443:'.$resolved], CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10,
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_USERAGENT => 'iTechOrbitBot/1.0',
            CURLOPT_HTTPHEADER => ['Accept: text/html, application/xml, text/xml, text/plain', 'Accept-Encoding: identity'],
            CURLOPT_HEADERFUNCTION => function ($curl, string $line) use (&$headers, &$headerBytes): int {
                $headerBytes += strlen($line);
                if ($headerBytes > 16384) {
                    return 0;
                }
                if (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $key = strtolower(trim($key));
                    if (in_array($key, ['location', 'content-type', 'content-encoding', 'x-robots-tag'], true)) {
                        $headers[$key] = trim($value);
                    }
                }

                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($curl, string $chunk) use (&$body, $maximumBytes): int {
                if (strlen($body) + strlen($chunk) > $maximumBytes) {
                    return 0;
                }
                $body .= $chunk;

                return strlen($chunk);
            }]);
        try {
            $ok = curl_exec($handle);
            $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            $connected = (string) curl_getinfo($handle, CURLINFO_PRIMARY_IP);
            if ($ok === false || inet_pton($connected) !== inet_pton($address)
                || ! in_array(strtolower($headers['content-encoding'] ?? 'identity'), ['', 'identity'], true)) {
                throw new CrawlFailure('Website fetch failed its transport or size checks.');
            }

            return new FetchedPage($status, $url, $headers, $body);
        } finally {
            curl_close($handle);
        }
    }
}
