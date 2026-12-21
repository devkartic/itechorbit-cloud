<?php

namespace App\AI\Crawling;

use App\Rules\PublicWebsiteOrigin;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Validator;
use Throwable;

final class SameOriginUrl
{
    public static function normalize(string $origin, string $input, ?string $base = null): string
    {
        if (Validator::make(['origin' => $origin], ['origin' => [new PublicWebsiteOrigin]])->fails()
            || strlen($input) > 2048 || preg_match('/[\x00-\x20\x7f\\\\]/', $input) || preg_match('/%(2f|5c|2e|00)/i', $input)) {
            throw new CrawlFailure('Invalid website URL.');
        }
        try {
            $url = UriResolver::resolve(new Uri($base ?? $origin.'/'), new Uri($input))->withFragment('');
        } catch (Throwable) {
            throw new CrawlFailure('Invalid website URL.');
        }
        if ($url->getScheme() !== 'https' || strtolower($url->getHost()) !== strtolower((string) parse_url($origin, PHP_URL_HOST))
            || $url->getUserInfo() !== '' || ($url->getPort() !== null && $url->getPort() !== 443) || $url->getQuery() !== '') {
            // Query URLs are deliberately excluded to bound crawl space and avoid tokens.
            throw new CrawlFailure('Only query-free URLs on the verified HTTPS origin are allowed.');
        }

        return (string) $url->withHost(strtolower($url->getHost()));
    }
}
