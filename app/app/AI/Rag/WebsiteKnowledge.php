<?php

namespace App\AI\Rag;

use App\AI\Crawling\CrawlFailure;
use App\AI\Crawling\SameOriginUrl;
use App\AI\Crawling\WebsiteCrawlPolicy;
use App\Domain\Websites\WebsiteClaims;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Website;

final class WebsiteKnowledge
{
    public function website(Organization $tenant, string $chatbotId): ?Website
    {
        $bot = $tenant->chatbots()->whereKey($chatbotId)->firstOrFail();
        $website = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();

        return app(WebsiteClaims::class)->current($website) ? $website : null;
    }

    public function contains(?Website $website, KnowledgeSource $source): bool
    {
        if (! $website || $source->organization_id !== $website->organization_id
            || $source->kind !== 'website' || ! is_string($source->canonical_url)) {
            return false;
        }
        try {
            return SameOriginUrl::normalize($website->origin, $source->canonical_url) === $source->canonical_url
                && app(WebsiteCrawlPolicy::class)->allows($website, $source->canonical_url);
        } catch (CrawlFailure) {
            return false;
        }
    }

    public function reference(?Website $website, KnowledgeSource $source): ?string
    {
        if (! $this->contains($website, $source)) {
            return null;
        }
        $url = (string) $source->canonical_url;
        $cloudHost = mb_strtolower((string) parse_url((string) config('app.url'), PHP_URL_HOST));
        if (mb_strtolower((string) parse_url($url, PHP_URL_HOST)) === $cloudHost
            && preg_match('~^/organizations/[^/]+/chatbots/[^/]+/knowledge(?:/|$)~', (string) parse_url($url, PHP_URL_PATH))) {
            return null;
        }

        return $url;
    }
}
