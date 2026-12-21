<?php

namespace App\Http\Controllers;

use App\AI\Crawling\WebsiteSyncProgress;
use App\Services\Access;
use App\Services\ProductWebsite;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ProductWorkspaceController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $state = app(ProductWebsite::class)->state($org);
        abort_unless($state !== null, 403);
        $site = $state['current'];
        $access = app(Access::class);
        $canBilling = $access->organization($request->user(), $org, 'subscriptions.view');
        $canAssistant = $access->organization($request->user(), $org, 'chatbots.view');
        $subscription = $site && $canBilling ? $org->subscriptions()->whereHas('ownership', fn ($q) => $q->where('website_id', $site['id']))->with('plan')->first() : null;
        $bot = $site && $canAssistant ? $org->chatbots()->where('website_id', $site['id'])->first() : null;
        $access = app(Access::class);

        return Inertia::render('ProductWorkspace', ['organization' => $org->only('id', 'name'),
            'product' => $state, 'assistant' => $bot ? [...$bot->only('id', 'status'), 'name' => $bot->displayName()] : null,
            'subscription' => $subscription ? [...$subscription->only('id', 'status', 'access_kind', 'period_end'), 'plan' => $subscription->plan->name] : null,
            'syncProgress' => $bot && $access->organization($request->user(), $org, 'knowledge.view', $site['id']) ? app(WebsiteSyncProgress::class)->inspect($org, $bot) : null,
            'canRegister' => $access->organization($request->user(), $org, 'websites.create'),
            'canCreateAssistant' => $site && $access->organization($request->user(), $org, 'chatbots.create', $site['id']),
            'canViewAssistant' => $access->organization($request->user(), $org, 'chatbots.view'),
            'canViewSubscription' => $canBilling,
            'canPurchase' => $access->organization($request->user(), $org, 'subscriptions.manage')]);
    }
}
