<?php

namespace App\Jobs;

use App\AI\Crawling\WebsiteOwnership;
use App\Models\Organization;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class VerifyWebsiteOwnership implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $timeout = 60;

    public int $tries = 2;

    public int $uniqueFor = 600;

    public function __construct(public string $organizationId, public string $websiteId) {}

    public function uniqueId(): string
    {
        return $this->organizationId.':'.$this->websiteId;
    }

    public function handle(WebsiteOwnership $ownership): void
    {
        $tenant = Organization::findOrFail($this->organizationId);
        $site = $tenant->websites()->whereKey($this->websiteId)->first();
        if ($site) {
            $ownership->verify($site);
        }
    }
}
