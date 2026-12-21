<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\Permission;
use App\Models\SupportAccessSession;
use App\Services\Access;
use App\Services\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class SupportAccessController extends Controller
{
    public function index(Request $request): Response
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $owner = $org->memberships()->where('user_id', $request->user()->id)->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->exists();
        abort_unless($owner || app(Access::class)->platform($request->user(), 'platform.organizations.manage'), 403);

        return Inertia::render('SupportAccess', ['organization' => $org->only('id', 'name'), 'owner' => $owner, 'sessions' => SupportAccessSession::where('organization_id', $org->id)->with('permissions', 'requester:id,name')->latest()->paginate(20)->through(fn ($s) => ['id' => $s->id, 'requester' => $s->requester->name, 'reason' => $s->reason, 'scopes' => $s->permissions->pluck('code'), 'approved_at' => $s->approved_at, 'expires_at' => $s->expires_at, 'revoked_at' => $s->revoked_at])]);
    }

    public function request(Request $request): RedirectResponse
    {
        $actor = $request->user();
        abort_unless(app(Access::class)->platform($actor, 'platform.organizations.manage'), 403);
        $org = Organization::findOrFail($request->route('organization'));
        $data = $request->validate(['reason' => 'required|string|min:10|max:500', 'permissions' => 'required|array|min:1|max:2', 'permissions.*' => 'required|distinct|in:knowledge.view,conversations.view']);
        DB::transaction(function () use ($actor, $org, $data): void {
            $session = new SupportAccessSession(['reason' => $data['reason'], 'expires_at' => now()->addHour()]);
            $session->organization()->associate($org);
            $session->requester()->associate($actor);
            $session->save();
            $session->permissions()->sync(Permission::whereIn('code', $data['permissions'])->pluck('id'));
            Audit::record($actor, $org, 'support.requested', $session->id);
        });

        return back()->with('status', 'Support request created. An organization owner must approve it.');
    }

    public function decide(Request $request): RedirectResponse
    {
        $org = OrganizationController::authorized($request, (string) $request->route('organization'));
        $actor = $request->user();
        abort_unless($org->memberships()->where('user_id', $actor->id)->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->exists(), 403);
        $data = $request->validate(['approve' => 'required|boolean']);
        DB::transaction(function () use ($request, $org, $actor, $data): void {
            $session = SupportAccessSession::where('organization_id', $org->id)->whereKey($request->route('session'))->lockForUpdate()->firstOrFail();
            abort_if($session->requested_by === $actor->id, 403, 'A different organization owner must approve support access.');
            abort_if($session->expires_at->isPast() || $session->revoked_at, 422);
            if ($data['approve']) {
                $session->approver()->associate($actor);
                $session->forceFill(['approved_at' => now()])->save();
            } else {
                $session->forceFill(['revoked_at' => now()])->save();
            }Audit::record($actor, $org, $data['approve'] ? 'support.approved' : 'support.revoked', $session->id);
        });

        return back()->with('status', 'Support request updated.');
    }
}
