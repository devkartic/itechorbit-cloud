<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationNames;
use App\Models\Organization;
use App\Services\Access;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class OrganizationSettingsController extends Controller
{
    public function edit(Request $request, string $organization): Response
    {
        $org = OrganizationController::authorized($request, $organization);

        return Inertia::render('OrganizationSettings', [
            'organization' => $org->only('id', 'name', 'contact_email', 'created_at'),
            'canUpdate' => app(Access::class)->organization($request->user(), $org, 'organization.update'),
        ]);
    }

    public function update(Request $request, string $organization): RedirectResponse
    {
        $org = OrganizationController::authorized($request, $organization, 'organization.update');
        $data = $request->validate(['name' => ['required', 'string', 'max:100']]);
        DB::transaction(function () use ($org, $request, $data): void {
            $current = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            Gate::authorize('organization.update', $current);
            $current->update(['name' => app(OrganizationNames::class)->forOrganization($current, $data['name'])]);
            Audit::record($request->user(), $current, 'organization.details.updated', $current->id);
        }, 3);

        return back()->with('status', 'Organization details updated.');
    }
}
