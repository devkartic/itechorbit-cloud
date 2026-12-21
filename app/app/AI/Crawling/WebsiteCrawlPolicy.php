<?php

namespace App\AI\Crawling;

use App\Models\Website;

final class WebsiteCrawlPolicy
{
    private const PRIVATE_SEGMENTS = ['admin', 'administrator', 'wp-admin', 'wp-login.php', 'login', 'logout', 'signin', 'sign-in', 'signup', 'sign-up', 'register', 'account', 'my-account', 'dashboard', 'checkout', 'cart', 'billing', 'password', 'reset-password', 'verify-email'];

    public function allows(Website $website, string $url): bool
    {
        try {
            $normalized = SameOriginUrl::normalize($website->origin, $url);
        } catch (CrawlFailure) {
            return false;
        }
        $path = $this->path((string) parse_url($normalized, PHP_URL_PATH));
        if (preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) || str_contains($path, '\\') || str_contains($path, '%') || array_intersect(explode('/', trim($path, '/')), self::PRIVATE_SEGMENTS) !== []) {
            return false;
        }
        foreach ($website->excluded_paths ?? [] as $prefix) {
            $prefix = $this->path($prefix);
            if ($prefix === '/' || $path === $prefix || str_starts_with($path, $prefix.'/')) {
                return false;
            }
        }

        return true;
    }

    private function path(string $path): string
    {
        // Decode before matching so encoded account/admin path segments cannot bypass policy.
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }

        return '/'.trim(mb_strtolower($path), '/');
    }
}
