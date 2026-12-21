<?php

namespace App\Http\Controllers;

use App\Access\Catalog;
use App\Models\AccessInvitation;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\Permission;
use App\Models\PlatformRole;
use App\Models\User;
use App\Services\Access;
use App\Services\AccessInvitations;
use App\Services\AccessManagement;
use App\Services\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class AccessController extends Controller
{
    public function __construct(private Access $access, private AccessManagement $management, private AccessInvitations $invitations) {}

    private function tenant(Request $request): ?Organization
    {
        return $request->route('organization') ? OrganizationController::authorized($request, (string) $request->route('organization')) : null;
    }

    private function roleFor(Request $request, ?Organization $org, int $id): PlatformRole|OrganizationRole
    {
        return $org ? $org->roles()->findOrFail($id) : PlatformRole::findOrFail($id);
    }

    public function index(Request $request): Response|RedirectResponse
    {
        if (! $request->route('organization') && $request->query('tab') === 'settings') {
            return redirect('/administration/manage/platform-controls');
        }
        $actor = $request->user();
        $org = $this->tenant($request);
        $allowed = fn (string $action): bool => $org ? $this->access->organization($actor, $org, $action) : $this->access->platform($actor, 'platform.'.$action);
        $can = ['viewRoles' => $allowed('roles.view') || $allowed($org ? 'roles.create' : 'roles.manage'), 'editRoles' => $allowed($org ? 'roles.create' : 'roles.manage'), 'invite' => $allowed($org ? 'members.invite' : 'users.invite'), 'assign' => $allowed($org ? 'members.assign' : 'roles.assign'), 'suspend' => $allowed($org ? 'members.suspend' : 'users.suspend'), 'viewUsers' => $allowed($org ? 'members.view' : 'users.view'), 'viewAudit' => $allowed('audit.view'), 'menus' => ! $org && $this->access->super($actor), 'restrict' => ! $org && $allowed('organizations.restrict')];
        abort_if(count(array_filter($can)) === 0, 403);
        $search = $request->validate(['search' => 'nullable|string|max:100'])['search'] ?? '';
        $roleRows = $org ? $org->roles()->with('permissions')->orderBy('rank')->orderBy('name')->get()->all() : PlatformRole::with('permissions')->orderBy('rank')->orderBy('name')->get()->all();
        $roles = collect($roleRows)->filter(fn ($role) => $can['viewRoles'] || $this->management->eligible($actor, $org, $role))->map(fn ($role) => ['id' => $role->id, 'key' => $role->key, 'name' => $role->name, 'description' => $role->description, 'rank' => $role->rank, 'permissions' => $role->permissions->pluck('code'), 'delegable_permissions' => $role instanceof PlatformRole ? $role->delegablePermissions()->pluck('code') : [], 'is_system' => $role->is_system, 'archived' => (bool) $role->archived_at, 'editable' => $this->management->manageable($actor, $org, $role), 'assignable' => $this->management->eligible($actor, $org, $role), 'assigned_count' => $role instanceof PlatformRole ? $role->users()->count() : $role->memberships()->count()])->values();
        $accounts = null;
        if ($can['viewUsers']) {
            $query = $org ? $org->users()->with('platformRole') : User::with('platformRole');
            $accounts = $query->when($search !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$search.'%')->orWhere('email', 'like', '%'.$search.'%')))->orderBy('users.id')->paginate(20)->withQueryString()->through(function (User $user) use ($org): array {
                $membership = $org ? $org->memberships()->where('user_id', $user->id)->first() : null;

                return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role_id' => $org ? $membership?->role_id : $user->platform_role_id, 'active' => $user->is_active && (! $org || $membership?->is_active), 'verified' => $user->hasVerifiedEmail()];
            });
        }
        $invitations = $can['invite'] ? AccessInvitation::where('organization_id', $org?->id)->latest()->paginate(10, ['id', 'email', 'expires_at', 'accepted_at', 'revoked_at'], 'invitations_page')->withQueryString() : null;
        $audit = $can['viewAudit'] ? AuditEvent::when($org, fn ($q) => $q->where('organization_id', $org->id))->latest()->paginate(20, ['id', 'actor_id', 'action', 'subject_id', 'metadata', 'created_at'], 'audit_page')->withQueryString() : null;

        return Inertia::render('AccessManagement', ['context' => $org ? ['id' => $org->id, 'name' => $org->name] : null, 'can' => $can, 'roles' => $roles, 'accounts' => $accounts, 'invitations' => $invitations, 'audit' => $audit, 'catalog' => $org ? Catalog::organization() : array_diff_key(Catalog::platform(), ['platform.access.manage' => true]), 'budget' => $this->management->budget($actor, $org), 'minimumRank' => $this->management->rank($actor, $org) + 1, 'search' => $search, 'needsPasswordConfirmation' => time() - (int) $request->session()->get('auth.password_confirmed_at', 0) > 900, 'menus' => $can['menus'] ? DB::table('workspace_menus')->orderBy('position')->get() : [], 'organizations' => $can['restrict'] ? Organization::orderBy('name')->get(['id', 'name', 'is_active'])->map(fn (Organization $o) => [...$o->only('id', 'name', 'is_active'), 'permissions' => $o->allowedPermissions()->pluck('code')]) : [], 'organizationCatalog' => $can['restrict'] ? Catalog::organization() : []]);
    }

    public function role(Request $request): RedirectResponse
    {
        $org = $this->tenant($request);
        $id = $request->route('role');
        $role = $id ? $this->roleFor($request, $org, (int) $id) : null;
        $data = $request->validate(['key' => 'required|regex:/^[a-z][a-z0-9_]{2,15}$/D', 'name' => 'required|string|max:80', 'description' => 'nullable|string|max:500', 'rank' => 'required|integer|between:1,1000000', 'permissions' => 'present|array', 'permissions.*' => 'required|string|distinct', 'delegable_permissions' => 'sometimes|array', 'delegable_permissions.*' => 'required|string|distinct']);
        $this->management->saveRole($request->user(), $org, $data, $role);

        return back()->with('status', 'Role saved. Authorization changes take effect immediately.');
    }

    public function archive(Request $request): RedirectResponse
    {
        $org = $this->tenant($request);
        $this->management->archive($request->user(), $org, $this->roleFor($request, $org, (int) $request->route('role')));

        return back()->with('status', 'Role archived; history retained.');
    }

    public function assign(Request $request): RedirectResponse
    {
        $org = $this->tenant($request);
        $data = $request->validate(['role_id' => 'present|nullable|integer']);
        $role = $data['role_id'] ? $this->roleFor($request, $org, $data['role_id']) : null;
        $account = $org ? $org->users()->findOrFail($request->route('account')) : User::findOrFail($request->route('account'));
        $this->management->assign($request->user(), $org, $account, $role);

        return back()->with('status', 'Role assignment updated.');
    }

    public function status(Request $request): RedirectResponse
    {
        $data = $request->validate(['active' => 'required|boolean']);
        $org = $this->tenant($request);
        $account = $org ? $org->users()->findOrFail($request->route('account')) : User::findOrFail($request->route('account'));
        $this->management->status($request->user(), $org, $account, $data['active']);

        return back()->with('status', 'Access status updated.');
    }

    public function invite(Request $request): JsonResponse
    {
        $org = $this->tenant($request);
        $data = $request->validate(['email' => 'required|email|lowercase|max:255', 'role_id' => 'nullable|integer']);
        $role = empty($data['role_id']) ? null : $this->roleFor($request, $org, $data['role_id']);
        $result = $this->invitations->create($request->user(), $org, $data['email'], $role);

        return response()->json(['message' => 'Invitation queued.', 'local_url' => app()->environment(['local', 'development', 'testing']) ? $result['url'] : null], 201)->header('Cache-Control', 'no-store');
    }

    public function invitation(Request $request): RedirectResponse
    {
        $org = $this->tenant($request);
        $invite = AccessInvitation::where('organization_id', $org?->id)->findOrFail($request->route('invitation'));
        $this->invitations->revoke($request->user(), $invite);
        if ($request->boolean('resend')) {
            $this->invitations->create($request->user(), $org, $invite->email, $org ? $invite->organizationRole : $invite->platformRole);
        }

        return back()->with('status', 'Invitation '.($request->boolean('resend') ? 'resent.' : 'revoked.'));
    }

    public function restrict(Request $request, string $organization): RedirectResponse
    {
        $this->management->require($request->user(), null, 'organizations.restrict');
        $org = Organization::findOrFail($organization);
        $data = $request->validate(['active' => 'required|boolean', 'permissions' => 'present|array', 'permissions.*' => 'required|string|distinct']);
        if (array_diff($data['permissions'], array_keys(Catalog::organization())) !== []) {
            abort(422);
        }
        DB::transaction(function () use ($request, $org, $data): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $before = $org->allowedPermissions()->pluck('code')->all();
            $org->allowedPermissions()->sync(Permission::where('scope', 'organization')->whereIn('code', $data['permissions'])->pluck('id'));
            $org->forceFill(['is_active' => $data['active']])->save();
            $org->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
            Audit::record($request->user(), $org, 'access.organization.restricted', $org->id, ['before' => $before, 'after' => $data['permissions'], 'active' => $data['active']]);
        });

        return back()->with('status', 'Organization access ceiling updated.');
    }

    public function menu(Request $request, string $menu): RedirectResponse
    {
        abort_unless($this->access->super($request->user()), 403);
        abort_unless(array_key_exists($menu, config('access.menus')), 404);
        $data = $request->validate(['label' => 'required|string|max:60', 'position' => 'required|integer|between:0,65535', 'enabled' => 'required|boolean']);
        if (in_array($menu, ['overview', 'access', 'profile', 'security'], true) && ! $data['enabled']) {
            throw ValidationException::withMessages(['enabled' => 'Core navigation must remain enabled.']);
        }
        DB::transaction(function () use ($request, $menu, $data): void {
            DB::table('workspace_menus')->where('key', $menu)->update([...$data, 'updated_at' => now()]);
            Audit::record($request->user(), null, 'access.menu.updated', $menu);
        });

        return back()->with('status', 'Navigation updated.');
    }
}
