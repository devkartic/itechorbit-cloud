<?php

namespace App\Http\Controllers;

use App\Models\AiInferenceRun;
use App\Models\UsagePeriod;
use App\Services\Access;
use App\Services\ProductWebsite;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class UsageAnalyticsController extends Controller
{
    public function index(Request $request): Response
    {
        $org = $request->route('organization') ? OrganizationController::authorized($request, (string) $request->route('organization')) : null;
        if ($org) {
            abort_unless(app(Access::class)->organization($request->user(), $org, 'subscriptions.view'), 403);
        } else {
            Gate::authorize('platform.usage.view');
        }
        $site = $org ? app(ProductWebsite::class)->selected($org) : null;
        $subscriptionIds = $org?->subscriptions()->when($site, fn ($q) => $q->whereHas('ownership', fn ($o) => $o->where('website_id', $site->id)))->pluck('id');
        $botIds = $org?->chatbots()->when($site, fn ($q) => $q->where('website_id', $site->id))->pluck('id');
        $periods = UsagePeriod::with('organization:id,name')->when($org, fn ($q) => $q->where('organization_id', $org->id)->whereIn('subscription_id', $subscriptionIds))->orderByDesc('starts_at')->paginate(20)->through(fn ($period) => [...$period->only('id', 'organization_id', 'starts_at', 'ends_at', 'response_limit', 'used', 'reserved'), 'organization_name' => $period->organization->name]);
        $metrics = AiInferenceRun::when($org, fn ($q) => $q->where('organization_id', $org->id)->where(fn ($runs) => $runs->whereHas('completion', fn ($c) => $c->whereIn('chatbot_id', $botIds))->orWhereHas('revision', fn ($r) => $r->whereIn('chatbot_id', $botIds))));
        $summary = ['runs' => (clone $metrics)->count(), 'reported_input_tokens' => (clone $metrics)->sum('input_tokens'), 'reported_output_tokens' => (clone $metrics)->sum('output_tokens'), 'unreported_token_runs' => (clone $metrics)->whereNull('input_tokens')->count(), 'cost' => 'Not configured'];

        return Inertia::render('UsageAnalytics', ['organization' => $org?->only('id', 'name'), 'periods' => $periods, 'summary' => $summary]);
    }
}
