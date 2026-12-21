<?php

namespace App\Http\Controllers;

use App\Domain\Organizations\OrganizationNames;
use App\Jobs\SendAccessInvitation;
use App\Models\AccessInvitation;
use App\Models\Organization;
use App\Models\OrganizationRegistrationRequest;
use App\Models\Plan;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class RegistrationRequestController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('platform.organizations.manage');
        $search = $request->validate(['search' => 'nullable|string|max:100'])['search'] ?? '';

        return Inertia::render('RegistrationRequests', ['requests' => OrganizationRegistrationRequest::with('organization')->latest()->paginate(20)->through(fn ($r) => ['id' => $r->id, 'name' => $r->organization->name, 'contact_email' => $r->organization->contact_email, 'state' => $r->state]), 'plans' => Plan::where('is_active', true)->get(['id', 'name']), 'matches' => $search ? Organization::where(fn ($q) => $q->where('contact_email', $search)->orWhere('name', 'like', '%'.$search.'%'))->limit(20)->get(['id', 'name', 'contact_email']) : [], 'search' => $search]);
    }

    public function store(Request $request): JsonResponse
    {
        Gate::authorize('platform.organizations.manage');
        $data = $request->validate(['name' => 'required|string|max:100', 'contact_email' => 'required|email|lowercase|max:255', 'plan_id' => 'nullable|exists:plans,id']);
        if (! empty($data['plan_id']) && ! Plan::whereKey($data['plan_id'])->where('is_active', true)->exists()) {
            abort(422, 'Select an active plan.');
        }
        $url = DB::transaction(function () use ($request, $data): string {
            $names = app(OrganizationNames::class);
            $owner = User::where('email', $data['contact_email'])->lockForUpdate()->first();
            $name = $owner ? $names->forOwner($owner, $data['name']) : $names->display($data['name']);
            $org = Organization::create(['name' => $name]);
            $org->forceFill(['contact_email' => $data['contact_email']])->save();
            $token = bin2hex(random_bytes(32));
            $owner = $org->roles()->where('key', 'owner')->firstOrFail();
            $invite = AccessInvitation::create(['email' => $data['contact_email'], 'organization_id' => $org->id, 'organization_role_id' => $owner->id, 'invited_by' => $request->user()->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(48)]);
            OrganizationRegistrationRequest::create(['organization_id' => $org->id, 'access_invitation_id' => $invite->id, 'plan_id' => $data['plan_id'] ?? null, 'created_by' => $request->user()->id, 'state' => 'owner_invited']);
            SendAccessInvitation::dispatch($invite->id, $token)->afterCommit();
            Audit::record($request->user(), $org, 'organization.owner.invited', $invite->id);

            return url('/invitations/accept').'#token='.$token;
        });

        return response()->json(['local_url' => app()->environment(['local', 'development', 'testing']) ? $url : null, 'message' => 'Owner invitation queued; no product activated.'], 201)->header('Cache-Control', 'no-store');
    }
}
