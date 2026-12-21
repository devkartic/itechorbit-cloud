<?php

namespace App\Http\Controllers;

use App\AI\Rag\WebsiteReferences;
use App\Models\ChatCompletion;
use App\Services\Subscriptions;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ConversationsController extends Controller
{
    public function __invoke(Request $request, string $organization, string $chatbot, Subscriptions $subscriptions): Response
    {
        $tenant = OrganizationController::authorized($request, $organization);
        $bot = $tenant->chatbots()->whereKey($chatbot)->firstOrFail();
        // Historical content remains available after expiry to authorized members.
        $contract = $tenant->subscriptions()->whereHas('ownership', fn ($q) => $q->where('website_id', $bot->website_id))->whereNotNull('current_period_id')->latest('period_start')->first();
        abort_unless($contract && ($contract->limits['conversation_history'] ?? false), 403);
        $history = ChatCompletion::where('organization_id', $tenant->id)->where('chatbot_id', $bot->id)->where('history_enabled', true)
            ->where('status', 'completed')->latest()->paginate(20);

        return Inertia::render('Conversations', ['organization' => $tenant->only('id', 'name'), 'chatbot' => [...$bot->only('id', 'name'), 'website_origin' => $tenant->websites()->whereKey($bot->website_id)->firstOrFail()->origin],
            'conversations' => $history->getCollection()->map(fn (ChatCompletion $completion): array => [...$completion->only('id', 'question', 'created_at'), 'response' => app(WebsiteReferences::class)->history($tenant, $bot->id, $completion->response ?? [], $completion->evidence ?? [])]),
            'pagination' => ['next' => $history->nextPageUrl(), 'previous' => $history->previousPageUrl(), 'total' => $history->total()]]);
    }
}
