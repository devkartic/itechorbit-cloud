<?php

namespace App\Jobs;

use App\AI\Crawling\WebsiteCrawler;
use App\Models\Organization;
use App\Models\WebsiteSync;
use App\Support\TenantContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;

class CrawlWebsite implements ShouldQueue
{
    use Queueable;

    public int $timeout = 210;

    public int $tries = 3;

    public function __construct(public string $organizationId, public string $syncId) {}

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('website-sync:'.$this->syncId))->releaseAfter(300)->expireAfter(240)];
    }

    public function handle(WebsiteCrawler $crawler): void
    {
        if (! WebsiteSync::where('organization_id', $this->organizationId)->whereKey($this->syncId)->first(['id'])) {
            return;
        }
        try {
            app(TenantContext::class)->run(Organization::findOrFail($this->organizationId), fn () => $crawler->batch($this->organizationId, $this->syncId));
        } catch (ModelNotFoundException $exception) {
            if (WebsiteSync::where('organization_id', $this->organizationId)->whereKey($this->syncId)->exists()) {
                throw $exception;
            }
        }
    }
}
