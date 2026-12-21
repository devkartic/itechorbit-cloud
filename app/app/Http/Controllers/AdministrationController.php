<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Subscription;
use App\Services\Audit;
use App\Services\Subscriptions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class AdministrationController extends Controller
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function index(Request $request): Response
    {
        Gate::authorize('platform.view');
        Audit::record($request->user(), null, 'administration.viewed');

        return Inertia::render('Administration', [
            'canManagePlan' => Gate::allows('platform.plans.manage'),
            'canReviewWebsiteClaims' => Gate::allows('platform.websites.claims.review'),
            'canReviewPayments' => Gate::allows('platform.payments.verify'),
            'canActivateSubscriptions' => Gate::allows('platform.subscriptions.manage'),
            'plan' => $this->subscriptions->standard()->only('id', 'name', 'price_minor', 'currency', 'limits'),
            'subscriptions' => Subscription::latest()->limit(50)->get()->map(fn (Subscription $subscription): array => [
                ...$subscription->only('id', 'organization_id', 'status', 'period_start', 'period_end'),
                'organization_name' => Organization::findOrFail($subscription->organization_id)->name,
            ]),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('platform.plan.manage');
        $data = $request->validate([
            'price_minor' => ['required', 'integer', 'between:0,100000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D'],
            'limits' => ['required', 'array:websites,chatbots,monthly_responses,indexed_pages,sync_interval_hours,api_access,widget,conversation_history'],
            'limits.websites' => ['required', 'integer', 'between:0,10000'],
            'limits.chatbots' => ['required', 'integer', 'between:0,10000'],
            'limits.monthly_responses' => ['required', 'integer', 'between:0,100000000'],
            'limits.indexed_pages' => ['required', 'integer', 'between:0,1000000'],
            'limits.sync_interval_hours' => ['required', 'integer', 'between:1,720'],
            'limits.api_access' => ['required', 'boolean'], 'limits.widget' => ['required', 'boolean'],
            'limits.conversation_history' => ['required', 'boolean'],
        ]);
        foreach (['websites', 'chatbots', 'monthly_responses', 'indexed_pages', 'sync_interval_hours'] as $limit) {
            $data['limits'][$limit] = (int) $data['limits'][$limit];
        }
        foreach (['api_access', 'widget', 'conversation_history'] as $limit) {
            $data['limits'][$limit] = (bool) $data['limits'][$limit];
        }
        DB::transaction(function () use ($request, $data): void {
            $plan = $this->subscriptions->standard();
            $plan->update($data);
            Audit::record($request->user(), null, 'plan.updated', $plan->id);
        });

        return back()->with('status', 'Standard plan updated. Existing active periods keep their snapshots.');
    }
}
