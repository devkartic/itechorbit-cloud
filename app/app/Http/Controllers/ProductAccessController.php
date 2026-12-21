<?php

namespace App\Http\Controllers;

use App\Domain\Entitlements\Entitlements;
use App\Models\EntitlementOverride;
use App\Models\Organization;
use App\Models\TrialCampaign;
use App\Models\Website;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProductAccessController extends Controller
{
    public function index(Request $request): Response
    {
        abort_unless(Gate::allows('platform.entitlements.manage') || Gate::allows('platform.trials.manage') || Gate::allows('platform.subscriptions.suspend'), 403);

        return Inertia::render('ProductAccess', ['canSuspend' => Gate::allows('platform.subscriptions.suspend'), 'canOverride' => Gate::allows('platform.entitlements.manage'), 'canTrials' => Gate::allows('platform.trials.manage'),
            'websites' => Gate::allows('platform.entitlements.manage') ? Website::orderBy('name')->get(['id', 'name', 'organization_id']) : [], 'organizations' => (Gate::allows('platform.entitlements.manage') || Gate::allows('platform.subscriptions.suspend')) ? Organization::with('subscriptions')->orderBy('name')->get()->map(fn ($o) => ['id' => $o->id, 'name' => $o->name, 'subscriptions' => $o->subscriptions->map(fn ($s) => [...$s->only('id', 'status', 'access_kind', 'period_end', 'limits'), 'website' => $s->ownership?->website?->name])]) : [],
            'campaigns' => Gate::allows('platform.trials.manage') ? TrialCampaign::orderBy('code')->get() : [],
            'overrides' => Gate::allows('platform.entitlements.manage') ? EntitlementOverride::with('organization:id,name', 'feature:id,code', 'events.actor:id,name')->latest()->paginate(30)->through(fn ($o) => ['id' => $o->id, 'organization_id' => $o->organization_id, 'organization' => $o->organization->name, 'feature' => $o->feature->code, 'value' => $o->value, 'reason' => $o->reason, 'ends_at' => $o->ends_at, 'revoked_at' => $o->revoked_at, 'events' => $o->events->sortBy('id')->values()->map(fn ($event) => ['id' => $event->id, 'action' => $event->action, 'reason' => $event->reason, 'actor' => $event->actor?->name, 'created_at' => $event->created_at])]) : null]);
    }

    public function grant(Request $request, Entitlements $entitlements): RedirectResponse
    {
        Gate::authorize('platform.entitlements.manage');
        $data = $request->validate(['organization_id' => 'required|ulid', 'website_id' => 'nullable|ulid', 'feature' => 'required|in:chatbot.monthly_responses,chatbot.max_indexed_pages', 'value' => 'required|integer|min:0|max:100000000', 'reason' => 'required|string|min:10|max:500', 'ends_at' => 'required|date|after:now']);
        $org = Organization::findOrFail($data['organization_id']);
        $entitlements->grant($org, $request->user(), $data['feature'], $data['value'], $data['reason'], new \DateTimeImmutable($data['ends_at']), $data['website_id'] ?? null);

        return back()->with('status', 'Contract override recorded.');
    }

    public function revoke(Request $request, Entitlements $entitlements): RedirectResponse
    {
        Gate::authorize('platform.entitlements.manage');
        $data = $request->validate(['reason' => 'required|string|min:10|max:500']);
        $override = EntitlementOverride::findOrFail($request->route('override'));
        $entitlements->revoke($override->organization, $request->user(), $override->id, $data['reason']);

        return back()->with('status', 'Override revoked; history retained.');
    }

    public function campaign(Request $request): RedirectResponse
    {
        Gate::authorize('platform.trials.manage');
        $data = $request->validate(['is_active' => 'required|boolean', 'duration_days' => 'required|integer|between:1,30', 'responses_total' => 'required|integer|between:1,10000', 'indexed_pages' => 'required|integer|between:1,50']);
        DB::transaction(function () use ($request, $data): void {
            $campaign = TrialCampaign::whereKey($request->route('campaign'))->lockForUpdate()->firstOrFail();
            $before = $campaign->only(array_keys($data));
            $campaign->update($data);
            Audit::record($request->user(), null, 'trial.campaign.updated', $campaign->id, ['before' => $before, 'after' => $data]);
        });

        return back()->with('status', 'Trial campaign saved. Existing trials retain their original terms.');
    }
}
