<?php

namespace App\Http\Controllers;

use App\Http\Requests\StorePromotionRequest;
use App\Models\Organization;
use App\Models\Plan;
use App\Models\PromotionCampaign;
use App\Models\PromotionCode;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class PromotionController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('platform.promotions.manage');

        return Inertia::render('Promotions', ['campaigns' => PromotionCampaign::with('plans')->latest()->paginate(20)->through(fn ($c) => [...$c->only('id', 'name', 'type', 'value', 'currency', 'starts_at', 'ends_at', 'is_active', 'max_redemptions', 'per_organization_limit', 'duration', 'duration_months'), 'redemptions' => $c->redemptions()->whereNull('released_at')->count(), 'plans' => $c->plans->pluck('name')]), 'plans' => Plan::orderBy('name')->get(['id', 'name', 'is_active']), 'organizations' => Organization::orderBy('name')->get(['id', 'name'])]);
    }

    public function store(StorePromotionRequest $request): RedirectResponse
    {
        Gate::authorize('platform.promotions.manage');
        $data = $request->validated();
        $data['value'] = $request->discountValue();
        DB::transaction(function () use ($request, $data): void {
            $campaign = PromotionCampaign::create(['duration' => $data['duration'] ?? 'once', 'duration_months' => $data['duration_months'] ?? null, 'name' => $data['name'], 'type' => $data['type'], 'value' => $data['value'], 'currency' => $data['currency'] ?? null, 'starts_at' => $data['starts_at'], 'ends_at' => $data['ends_at'], 'max_redemptions' => $data['max_redemptions'], 'per_organization_limit' => $data['per_organization_limit'], 'is_active' => $data['is_active']]);
            $campaign->plans()->sync($data['plan_ids']);
            $campaign->organizations()->sync($data['organization_ids'] ?? []);
            PromotionCode::create(['promotion_campaign_id' => $campaign->id, 'code' => $data['code']]);
            Audit::record($request->user(), null, 'promotion.created', $campaign->id);
        });

        return back()->with('status', 'Promotion created for future purchases.');
    }

    public function status(Request $request, PromotionCampaign $campaign): RedirectResponse
    {
        Gate::authorize('platform.promotions.manage');
        $data = $request->validate(['active' => 'required|boolean']);
        $campaign->update(['is_active' => $data['active']]);
        Audit::record($request->user(), null, 'promotion.status.changed', $campaign->id);

        return back()->with('status', 'Promotion availability updated; existing quotes preserved.');
    }
}
