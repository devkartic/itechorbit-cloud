<?php

namespace App\AI\Crawling;

use App\Domain\Websites\WebsiteClaims;
use App\Jobs\CrawlWebsite;
use App\Models\Organization;
use App\Models\User;
use App\Models\WebsiteSync;
use App\Services\Audit;
use App\Services\Subscriptions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class RequestWebsiteSync
{
    public function queue(Organization $organization, string $chatbotId, User $actor): WebsiteSync
    {
        return DB::transaction(function () use ($organization, $chatbotId, $actor): WebsiteSync {
            $org = Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('knowledge.sync', $org);
            $bot = $org->chatbots()->findOrFail($chatbotId);
            $site = $org->websites()->findOrFail($bot->website_id);
            app(Subscriptions::class)->active($org, $site->id);
            if (! config('ai.crawling_enabled') || ! app(WebsiteClaims::class)->current($site)
                || ! in_array(config('queue.default'), ['redis', 'database'], true)
                || (int) config('queue.connections.'.config('queue.default').'.retry_after') < 300) {
                throw ValidationException::withMessages(['website' => 'Synchronization needs current ownership verification, enabled public crawling and an asynchronous queue.']);
            }
            if (WebsiteSync::where('organization_id', $org->id)->where('chatbot_id', $bot->id)->whereIn('status', ['queued', 'crawling'])->exists()) {
                throw ValidationException::withMessages(['website' => 'A website sync is already queued or running.']);
            }
            $sync = WebsiteSync::create(['organization_id' => $org->id, 'chatbot_id' => $bot->id]);
            CrawlWebsite::dispatch($org->id, $sync->id)->afterCommit();
            Audit::record($actor, $org, 'website.sync_requested', $sync->id);

            return $sync;
        }, 3);
    }
}
