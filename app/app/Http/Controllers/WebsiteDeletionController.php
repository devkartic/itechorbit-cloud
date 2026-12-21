<?php

namespace App\Http\Controllers;

use App\Domain\Websites\WebsiteDeletion;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class WebsiteDeletionController extends Controller
{
    public function show(Request $request, string $organization, string $website, WebsiteDeletion $deletion): Response
    {
        $org = OrganizationController::authorized($request, $organization);
        $site = $org->websites()->whereKey($website)->firstOrFail();

        return Inertia::render('WebsiteDeletion', ['organization' => $org->only('id', 'name'), 'website' => $site->only('id', 'name', 'origin'), 'references' => $this->labels($deletion->preview($org, $site, $request->user()))]);
    }

    public function destroy(Request $request, string $organization, string $website, WebsiteDeletion $deletion): RedirectResponse
    {
        $org = OrganizationController::authorized($request, $organization);
        $site = $org->websites()->whereKey($website)->firstOrFail();
        $data = $request->validate(['confirmation' => ['required', 'string', 'max:255']]);
        $result = $deletion->delete($org, $site, $request->user(), $data['confirmation']);

        return redirect('/organizations/'.$org->id.'/products/ai-assistant')->with('status', $result['cleanup_pending']
            ? 'Website and linked records deleted. File and search-index cleanup will finish in the background.'
            : 'Website and all linked records deleted.');
    }

    /**
     * @param  array<string,int>  $counts
     * @return array<string,int>
     */
    private function labels(array $counts): array
    {
        $groups = ['Website' => ['websites'], 'AI assistants' => ['pro_ac_chatbots'], 'Knowledge sources' => ['pro_ac_knowledge_sources'],
            'Knowledge versions and indexed content' => ['pro_ac_knowledge_revisions', 'pro_ac_knowledge_chunks'], 'Conversations' => ['pro_ac_chat_completions'],
            'API keys and access scopes' => ['api_keys', 'api_key_scopes'], 'Subscriptions and service periods' => ['organization_products', 'subscriptions', 'subscription_periods', 'period_entitlements', 'subscription_trials', 'complimentary_grants'],
            'Usage and processing records' => ['usage_periods', 'usage_reservations', 'pro_ac_ai_inference_runs', 'pro_ac_website_syncs', 'pro_ac_widget_sessions'],
            'Purchases and payment records' => ['purchase_requests', 'payment_submissions', 'payment_verifications', 'payment_transactions', 'promotion_redemptions'],
            'Feature exceptions' => ['organization_entitlement_overrides', 'entitlement_events'], 'Notifications and activity' => ['notification_deliveries', 'outbox_events', 'outbox_event_recipients', 'audit_events'],
            'Queued work' => ['jobs', 'failed_jobs']];
        $result = [];
        foreach ($groups as $label => $tables) {
            $count = array_sum(array_map(fn ($table) => $counts[$table] ?? 0, $tables));
            if ($count > 0) {
                $result[$label] = $count;
            }
        }

        return $result;
    }
}
