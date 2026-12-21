<?php

namespace App\Http\Controllers;

use App\Services\Access;
use App\Services\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationOverviewController extends Controller
{
    public function __invoke(Request $request, string $organization): Response|RedirectResponse
    {
        $context = app(WorkspaceContext::class)->resolve($request);
        $org = $context['current'] ?? abort(404);
        if ($org->onboarding_status === 'draft') {
            return Inertia::render('Onboarding', ['organization' => $org->only('id', 'name'), 'needsMfa' => false]);
        }
        abort_unless($request->user()->hasVerifiedEmail(), 403);
        if (! app(WorkspaceContext::class)->cloudReady($request->user())) {
            return redirect('/settings/security');
        }
        $access = app(Access::class);
        $counts = [];
        foreach (['websites' => 'Websites', 'chatbots' => 'AI Assistants', 'members' => 'Team members'] as $resource => $label) {
            if ($access->organization($request->user(), $org, $resource.'.view')) {
                $counts[] = ['label' => $label, 'value' => $resource === 'members' ? $org->memberships()->where('is_active', true)->count() : $org->{$resource}()->count()];
            }
        }
        $subscription = $access->organization($request->user(), $org, 'subscriptions.view') && $org->subscriptions()->count() === 1 ? $org->subscriptions()->with('plan')->first() : null;

        return Inertia::render('OrganizationOverview', ['organization' => $org->only('id', 'name'), 'canEditOrganization' => $access->organization($request->user(), $org, 'organization.update'), 'counts' => $counts, 'subscription' => $subscription ? ['plan' => $subscription->plan->name, ...$subscription->only('status', 'access_kind', 'period_end')] : null]);
    }
}
