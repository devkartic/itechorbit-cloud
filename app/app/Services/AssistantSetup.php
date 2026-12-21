<?php

namespace App\Services;

use App\AI\Crawling\RequestWebsiteSync;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class AssistantSetup
{
    public function queueKnowledge(Organization $org, string $botId, User $actor): string
    {
        try {
            app(RequestWebsiteSync::class)->queue($org, $botId, $actor);

            return 'Website indexing has been queued. Open the studio to follow its progress.';
        } catch (ValidationException) {
            return 'Open the studio to review website indexing requirements and synchronize when ready.';
        } catch (AuthorizationException) {
            return 'Ask your organization owner to synchronize the website in the studio.';
        } catch (\Throwable) {
            Log::warning('assistant_setup_sync_unavailable', ['organization_id' => $org->id, 'chatbot_id' => $botId]);

            return 'Your access is active, but automatic indexing could not start. Open the studio and contact your Cloud administrator if synchronization is unavailable.';
        }
    }
}
