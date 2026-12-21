<?php

namespace App\Http\Controllers;

use App\Domain\Plans\ProductCatalog;
use App\Models\ApiKey;
use App\Models\Chatbot;
use App\Models\Organization;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\SubscriptionTrial;
use App\Models\UsagePeriod;
use App\Models\Website;
use App\Services\Access;
use App\Services\WorkspaceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function plans(ProductCatalog $catalog): Response
    {
        return Inertia::render('Plans', ['plans' => $catalog->listing()]);
    }

    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $context = app(WorkspaceContext::class)->resolve($request);
        if (! $user->hasVerifiedEmail() || ! app(WorkspaceContext::class)->cloudReady($user)) {
            return Inertia::render('Onboarding', ['organization' => null, 'needsMfa' => $user->hasVerifiedEmail() && (bool) $user->platform_role_id]);
        }
        $access = app(Access::class);
        $organizations = $context['organizations'];
        $ids = fn (string $permission) => $organizations->filter(fn (Organization $org) => $access->organization($user, $org, $permission))->pluck('id');
        $billing = $ids('subscriptions.view');

        return Inertia::render('Dashboard', ['summary' => [
            'organizations' => $organizations->count(),
            'websites' => $ids('websites.view')->isEmpty() ? null : Website::whereIn('organization_id', $ids('websites.view'))->count(),
            'chatbots' => $ids('chatbots.view')->isEmpty() ? null : Chatbot::whereIn('organization_id', $ids('chatbots.view'))->count(),
            'api_keys' => $ids('keys.view')->isEmpty() ? null : ApiKey::whereIn('organization_id', $ids('keys.view'))->whereNull('revoked_at')->where('expires_at', '>', now())->count(),
        ], 'operational' => [
            'active_subscriptions' => $billing->isEmpty() ? null : Subscription::whereIn('organization_id', $billing)->whereIn('status', ['active', 'trialing'])->where('period_start', '<=', now())->where('period_end', '>', now())->count(),
            'active_trials' => $billing->isEmpty() ? null : SubscriptionTrial::whereIn('organization_id', $billing)->where('state', 'active')->where('expires_at', '>', now())->count(),
            'pending_approvals' => $access->platform($user, 'platform.payments.verify') ? PurchaseRequest::whereIn('state', ['pending_verification', 'under_review'])->count() : null,
            'used_responses' => $billing->isEmpty() ? null : (int) UsagePeriod::whereIn('organization_id', $billing)->where('starts_at', '<=', now())->where('ends_at', '>', now())->sum('used'),
            'failed_jobs' => $access->platform($user, 'platform.notifications.manage') ? DB::table('failed_jobs')->count() : null,
            'inference_cost' => 'Rates not configured',
        ], 'organizationAccess' => $organizations->map(fn (Organization $org) => [
            'id' => $org->id, 'name' => $org->name, 'canBilling' => $access->organization($user, $org, 'subscriptions.view'),
            'subscription' => $access->organization($user, $org, 'subscriptions.view') ? $org->subscriptions()->orderByDesc('period_start')->first()?->only('status', 'access_kind', 'period_end', 'limits') : null,
        ])]);
    }
}
