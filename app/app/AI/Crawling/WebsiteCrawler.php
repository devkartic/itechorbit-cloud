<?php

namespace App\AI\Crawling;

use App\AI\Ingestion\KnowledgeRevisionQueue;
use App\AI\Ingestion\WithdrawWebsiteKnowledge;
use App\Domain\Websites\WebsiteClaims;
use App\Jobs\CrawlWebsite;
use App\Models\KnowledgeSource;
use App\Models\Organization;
use App\Models\Website;
use App\Models\WebsiteSync;
use App\Services\Access;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final readonly class WebsiteCrawler
{
    public function __construct(private PublicFetcher $fetcher, private WebsiteOwnership $ownership,
        private HtmlKnowledge $html, private Subscriptions $subscriptions, private KnowledgeRevisionQueue $indexing) {}

    public function batch(string $tenantId, string $syncId): void
    {
        $tenant = Organization::findOrFail($tenantId);
        $sync = WebsiteSync::where('organization_id', $tenantId)->whereKey($syncId)->firstOrFail();
        if (in_array($sync->status, ['completed', 'partial', 'failed'], true)) {
            return;
        }
        $bot = $tenant->chatbots()->whereKey($sync->chatbot_id)->firstOrFail();
        $website = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
        try {
            if (! config('ai.crawling_enabled') || ! $this->ownership->verify($website)) {
                throw new CrawlFailure('Website crawling requires current ownership proof.');
            }
            $subscription = $this->subscriptions->active($tenant, $website->id);
            app(Access::class)->requireRuntime($tenant, 'knowledge.sync', $website->id);
            $limit = min(200, (int) $subscription->limits['indexed_pages']);
            $sync->update(['status' => 'crawling']);
            $robotPage = $this->fetch($website->origin, $website->origin.'/robots.txt', 524288);
            // A stricter policy than RFC 9309: redirects and every non-200 fail closed.
            if ($robotPage->status !== 200) {
                throw new CrawlFailure('A successful robots policy is required.');
            }
            $robots = new RobotsRules($robotPage->body);
            $frontier = $sync->frontier ?? [];
            $visited = $sync->visited ?? [];
            if ($visited === [] && $frontier === []) {
                $frontier = [$website->origin.'/', ...KnowledgeSource::where('organization_id', $tenant->id)
                    ->where('chatbot_id', $bot->id)->where('kind', 'website')->where('enabled', true)
                    ->orderBy('updated_at')->limit(200)->pluck('canonical_url')->filter()->all()];
                foreach (array_slice([...$robots->sitemaps, $website->origin.'/sitemap.xml'], 0, 5) as $url) {
                    try {
                        $url = SameOriginUrl::normalize($website->origin, $url);
                    } catch (CrawlFailure) {
                        continue;
                    }
                    if ($robots->allows($url)) {
                        $page = $this->fetch($website->origin, $url);
                        if ($page->status === 200) {
                            foreach ($this->html->sitemap($page->body) as $item) {
                                $frontier[] = $item;
                            }
                        }
                    }
                }
            }
            $frontier = array_slice($frontier, 0, 500);
            $sync->update(['frontier' => $frontier, 'visited' => $visited]);
            $steps = 0;
            $started = microtime(true);
            while ($frontier !== [] && count($visited) < $limit && $steps < 8 && microtime(true) - $started < 80) {
                $candidate = array_shift($frontier);
                try {
                    $url = SameOriginUrl::normalize($website->origin, $candidate);
                } catch (CrawlFailure) {
                    continue;
                }
                if (in_array($url, $visited, true)) {
                    continue;
                }
                $visited[] = $url;
                $steps++;
                try {
                    if (! $robots->allows($url) || ! app(WebsiteCrawlPolicy::class)->allows($website->fresh(), $url)) {
                        $sync->increment('skipped_pages');
                        $this->withdraw($tenant, $bot->id, $url);

                        continue;
                    }
                    if (KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)->where('kind', 'website')->where('url_hash', hash('sha256', $url))->where('enabled', false)->exists()) {
                        $sync->increment('skipped_pages');

                        continue;
                    }
                    $page = null;
                    $current = $url;
                    for ($redirect = 0; $redirect <= 3; $redirect++) {
                        $page = $this->fetch($website->origin, $current);
                        if (! in_array($page->status, [301, 302, 303, 307, 308], true)) {
                            break;
                        }
                        $current = SameOriginUrl::normalize($website->origin, $page->headers['location'] ?? '', $current);
                        if (! $robots->allows($current) || ! app(WebsiteCrawlPolicy::class)->allows($website->fresh(), $current)) {
                            $this->withdraw($tenant, $bot->id, $url);
                            $this->withdraw($tenant, $bot->id, $current);
                            $page = null;
                            break;
                        }
                    }
                    if ($page === null) {
                        $sync->increment('skipped_pages');

                        continue;
                    }
                    if (in_array($page->status, [401, 403, 404, 410], true)) {
                        $sync->increment('skipped_pages');
                        $this->withdraw($tenant, $bot->id, $url);
                        $this->withdraw($tenant, $bot->id, $current);

                        continue;
                    }
                    if ($page->status !== 200) {
                        $sync->increment('failed_pages');
                        $this->withdraw($tenant, $bot->id, $url);
                        $this->withdraw($tenant, $bot->id, $current);
                        throw new CrawlFailure('Website page could not be synchronized.');
                    }
                    if (str_contains(strtolower($page->headers['content-type'] ?? ''), 'xml')) {
                        $frontier = [...$frontier, ...$this->html->sitemap($page->body)];

                        continue;
                    }
                    if (! str_contains(strtolower($page->headers['content-type'] ?? ''), 'text/html')) {
                        $sync->increment('skipped_pages');
                        $this->withdraw($tenant, $bot->id, $url);
                        $this->withdraw($tenant, $bot->id, $current);

                        continue;
                    }
                    $content = $this->html->extract($page->body, $current);
                    if ($content['noindex'] || preg_match('/\b(noindex|none)\b/i', $page->headers['x-robots-tag'] ?? '')) {
                        $sync->increment('skipped_pages');
                        $this->withdraw($tenant, $bot->id, $url);
                        $this->withdraw($tenant, $bot->id, $current);

                        continue;
                    }
                    if (str_contains($content['text'], '[Page excerpt; remaining content not indexed.]')) {
                        $sync->increment('truncated_pages');
                    }
                    if ($content['text'] !== '') {
                        if ($current !== $url) {
                            $this->withdraw($tenant, $bot->id, $url);
                        }
                        $this->store($tenant, $bot->id, $website, $current, $content['title'], $content['text']);
                        $sync->increment('pages');
                    } else {
                        $this->withdraw($tenant, $bot->id, $url);
                        $this->withdraw($tenant, $bot->id, $current);
                    }
                    foreach ($content['links'] as $link) {
                        if (count($frontier) >= 500) {
                            break;
                        }
                        try {
                            $link = SameOriginUrl::normalize($website->origin, $link, $page->url);
                            if (! in_array($link, $visited, true) && ! in_array($link, $frontier, true)) {
                                $frontier[] = $link;
                            }
                        } catch (CrawlFailure) {
                            // External/query-bearing/unsafe links are never fetched.
                        }
                    }
                } finally {
                    $sync->update(['frontier' => array_slice($frontier, 0, 500), 'visited' => $visited]);
                }
            }
            $continued = $frontier !== [] && count($visited) < $limit;
            $sync->update(['status' => $continued ? 'queued' : ($frontier !== [] ? 'partial' : 'completed'),
                'frontier' => array_slice($frontier, 0, 500), 'visited' => $visited,
                'finished_at' => $continued ? null : now()]);
            if ($continued) {
                CrawlWebsite::dispatch($tenantId, $syncId)->delay(now()->addSeconds(5));
            }
        } catch (Throwable) {
            $sync->update(['status' => 'failed', 'failure_code' => 'crawl_failed', 'finished_at' => now()]);
            // Jobs and customer-visible errors never contain URLs, bodies or verification tokens.
        }
    }

    private function fetch(string $origin, string $url, int $maximum = 1048576): FetchedPage
    {
        $host = hash('sha256', $origin);

        return Cache::lock('crawl-network:'.$host, 15)->block(3, function () use ($host, $origin, $url, $maximum): FetchedPage {
            $remaining = 1.0 - (microtime(true) - (float) Cache::get('crawl-last:'.$host, 0));
            if ($remaining > 0) {
                usleep((int) ($remaining * 1000000));
            }
            try {
                return $this->fetcher->fetch($origin, $url, $maximum);
            } finally {
                Cache::put('crawl-last:'.$host, microtime(true), 60);
            }
        });
    }

    private function withdraw(Organization $tenant, string $botId, string $url): void
    {
        DB::transaction(function () use ($tenant, $botId, $url): void {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $ids = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $botId)->where('kind', 'website')->where('url_hash', hash('sha256', $url))->pluck('id')->all();
            app(WithdrawWebsiteKnowledge::class)->invalidate($tenant, $ids, true);
        });
    }

    private function store(Organization $tenant, string $botId, Website $website, string $url, string $title, string $text): void
    {
        DB::transaction(function () use ($tenant, $botId, $website, $url, $title, $text): void {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $subscription = $this->subscriptions->active($tenant, $website->id);
            app(Access::class)->requireRuntime($tenant, 'knowledge.sync', $website->id);
            $website->refresh();
            if (! app(WebsiteCrawlPolicy::class)->allows($website, $url)) {
                return;
            }
            if (! app(WebsiteClaims::class)->current($website)) {
                throw new CrawlFailure('Ownership proof expired during crawl.');
            }
            $source = KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $botId)->where('url_hash', hash('sha256', $url))->first();
            if (! $source && KnowledgeSource::where('organization_id', $tenant->id)->where('chatbot_id', $botId)->where('enabled', true)->sum('indexed_units') >= $subscription->limits['indexed_pages']) {
                throw new CrawlFailure('Knowledge source allowance reached.');
            }
            // Explicit disable is persistent; crawls do not republish withdrawn customer content.
            if ($source && ! $source->enabled) {
                return;
            }
            $source ??= new KnowledgeSource(['organization_id' => $tenant->id, 'chatbot_id' => $botId, 'kind' => 'website',
                'canonical_url' => $url, 'url_hash' => hash('sha256', $url)]);
            $source->fill(['title' => $title, 'body' => $text, 'content_hash' => hash('sha256', $title."\nwebsite\n".$url."\n".$text)])->save();
            if (config('ai.enabled')) {
                $this->indexing->enqueue($tenant, $botId, $source->id, fromCrawl: true);
            }
        }, 3);
    }
}
