<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\Onboarding;
use App\Domain\Organizations\OrganizationNames;
use App\Models\Organization;
use App\Services\Access;
use App\Services\Audit;
use App\Services\WorkspaceContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationController extends Controller
{
    public function index(Request $request): Response
    {
        $organizations = app(WorkspaceContext::class)->organizations($request->user());

        return Inertia::render('Organizations', ['organizations' => $organizations->map(fn (Organization $org) => [
            'can_edit' => app(Access::class)->organization($request->user(), $org, 'organization.update'), 'id' => $org->id, 'name' => $org->name, 'role' => $org->memberships()->where('user_id', $request->user()->id)->with('role')->first()?->role->name ?? 'Platform operator', 'onboarding_status' => $org->onboarding_status,
        ])]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        $organization = app(Onboarding::class)->create($request->user(), $data['name']);

        return redirect('/organizations/'.$organization->id.'/overview')->with('status', 'Organization created.');
    }

    public function draft(Request $request, string $organization): RedirectResponse
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        DB::transaction(function () use ($request, $organization, $data): void {
            $org = $request->user()->organizations()->wherePivot('is_active', true)->whereKey($organization)->where('onboarding_user_id', $request->user()->id)->where('onboarding_status', 'draft')->lockForUpdate()->firstOrFail();
            $org->update(['name' => app(OrganizationNames::class)->forOrganization($org, $data['name'])]);
            Audit::record($request->user(), $org, 'organization.draft.updated', $org->id);
        }, 3);

        return back()->with('status', 'Draft updated.');
    }

    public static function authorized(Request $request, string $id, string $ability = 'view'): Organization
    {
        // Scope lookup through membership before policy checks; foreign IDs are 404.
        $organization = app(Access::class)->platform($request->user(), 'platform.organizations.manage')
            ? Organization::findOrFail($id)
            : $request->user()->organizations()->whereKey($id)->firstOrFail();
        Gate::authorize($ability, $organization);

        return $organization;
    }
}
