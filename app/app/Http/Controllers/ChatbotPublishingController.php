<?php

namespace App\Http\Controllers;

use App\AI\Crawling\CrawlFailure;
use App\AI\Crawling\SameOriginUrl;
use App\AI\Rag\ChatbotReadiness;
use App\Models\Organization;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChatbotPublishingController extends Controller
{
    public function __invoke(Request $request, string $organization, string $chatbot): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'chatbots');
        $data = $request->validate(['published' => ['required', 'boolean'], 'support_url' => ['nullable', 'string', 'max:255']]);
        DB::transaction(function () use ($tenant, $request, $chatbot, $data): void {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $bot = $tenant->chatbots()->whereKey($chatbot)->firstOrFail();
            if (! $data['published']) {
                $bot->update(['status' => 'draft']);
                Audit::record($request->user(), $tenant, 'chatbot.unpublished', $bot->id);

                return;
            }
            $site = $tenant->websites()->whereKey($bot->website_id)->firstOrFail();
            if (! app(ChatbotReadiness::class)->inspect($tenant, $bot)['can_publish']) {
                throw ValidationException::withMessages(['chatbot' => 'Publishing requires enabled AI, a ready knowledge source, active widget access and current website ownership proof.']);
            }
            $support = null;
            if (! empty($data['support_url'])) {
                try {
                    $support = SameOriginUrl::normalize($site->origin, $data['support_url']);
                } catch (CrawlFailure) {
                    throw ValidationException::withMessages(['support_url' => 'Use an HTTPS support page on this verified website, without query parameters.']);
                }
            }
            $bot->forceFill(['status' => 'published', 'support_url' => $support])->save();
            Audit::record($request->user(), $tenant, 'chatbot.published', $bot->id);
        }, 3);

        return back()->with('status', $data['published'] ? 'Widget published for the verified website.' : 'Widget unpublished. Existing sessions can no longer generate answers.');
    }
}
