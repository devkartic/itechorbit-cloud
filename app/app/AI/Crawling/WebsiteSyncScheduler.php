<?php

namespace App\AI\Crawling;

use App\Domain\Websites\WebsiteClaims;
use App\Jobs\CrawlWebsite;
use App\Models\Chatbot;
use App\Models\Organization;
use App\Models\WebsiteSync;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class WebsiteSyncScheduler
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function dispatchDue(): int
    {
        if (! config('ai.crawling_enabled') || ! in_array(config('queue.default'), ['redis', 'database'], true)
            || (int) config('queue.connections.'.config('queue.default').'.retry_after') < 300) {
            return 0;
        }
        $count = 0;
        Chatbot::select('id', 'organization_id', 'website_id')->chunkById(100, function ($bots) use (&$count): void {
            foreach ($bots as $bot) {
                $queued = DB::transaction(function () use ($bot): bool {
                    $tenant = Organization::whereKey($bot->organization_id)->lockForUpdate()->firstOrFail();
                    if (! $tenant->chatbots()->whereKey($bot->id)->exists()) {
                        return false;
                    }
                    try {
                        $subscription = $this->subscriptions->forBot($tenant, $bot->id);
                    } catch (ValidationException) {
                        return false;
                    }
                    $website = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
                    if (! app(WebsiteClaims::class)->current($website) || ! $website->verification_token) {
                        return false;
                    }
                    $latest = WebsiteSync::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)->latest()->first();
                    if ($latest && in_array($latest->status, ['queued', 'crawling'], true)) {
                        if ($latest->updated_at->lt(now()->subMinutes(5))) {
                            CrawlWebsite::dispatch($tenant->id, $latest->id)->afterCommit();
                            $latest->touch();

                            return true;
                        }

                        return false;
                    }
                    $hours = max(1, (int) $subscription->limits['sync_interval_hours']);
                    if ($latest && $latest->created_at->gt(now()->subHours($hours))) {
                        return false;
                    }
                    $sync = WebsiteSync::create(['organization_id' => $tenant->id, 'chatbot_id' => $bot->id]);
                    CrawlWebsite::dispatch($tenant->id, $sync->id)->afterCommit();

                    return true;
                }, 3);
                $count += $queued ? 1 : 0;
            }
        });

        return $count;
    }
}
