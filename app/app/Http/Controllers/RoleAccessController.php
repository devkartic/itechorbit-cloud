<?php

namespace App\Http\Controllers;

use App\Access\Catalog;
use App\Access\Presentation;
use App\Http\Requests\RoleDetailsRequest;
use App\Http\Requests\RolePermissionsRequest;
use App\Models\Organization;
use App\Models\OrganizationRole;
use App\Models\PlatformRole;
use App\Services\Access;
use App\Services\AccessManagement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RoleAccessController extends Controller
{
    private function organization(Request $request): ?Organization
    {
        return $request->route('organization') ? OrganizationController::authorized($request, (string) $request->route('organization')) : null;
    }

    private function role(Request $request, ?Organization $org, int $id): PlatformRole|OrganizationRole
    {
        return $org ? $org->roles()->findOrFail($id) : PlatformRole::findOrFail($id);
    }

    private function base(?Organization $org): string
    {
        return $org ? '/organizations/'.$org->id.'/manage' : '/administration/manage';
    }

    public function index(Request $request): Response
    {
        $org = $this->organization($request);
        $access = app(Access::class);
        $actor = $request->user();
        $allowed = $org ? collect(['roles.view', 'roles.create', 'roles.update'])->contains(fn ($code) => $access->organization($actor, $org, $code)) : ($access->platform($actor, 'platform.roles.view') || $access->platform($actor, 'platform.roles.manage'));
        abort_unless($allowed, 403);
        $input = $request->validate(['role_id' => 'nullable|integer|min:1']);
        $selected = ! empty($input['role_id']) ? $this->role($request, $org, (int) $input['role_id']) : null;
        $management = app(AccessManagement::class);
        $mayUpdate = $org ? $access->organization($actor, $org, 'roles.update') : $access->platform($actor, 'platform.roles.manage');
        $editable = $selected && ! $selected->archived_at && $mayUpdate && $management->manageable($actor, $org, $selected);
        $confirmed = time() - (int) $request->session()->get('auth.password_confirmed_at', 0) < (int) config('auth.password_timeout', 10800);
        $reason = ! $selected ? null : ($selected->is_system ? 'Protected system roles are read-only.' : ($selected->archived_at ? 'Archived roles are read-only.' : (! $editable ? 'Your access allows viewing this role, but not changing its permissions.' : null)));
        $roles = ($org ? $org->roles() : PlatformRole::query())->orderBy('rank')->orderBy('name')->get();
        $base = $this->base($org);
        $target = ($org ? '/organizations/'.$org->id : '/administration').'/access/roles';

        return Inertia::render('management/Access', [
            'organization' => $org?->only('id', 'name'), 'base' => $base.'/access', 'rolesUrl' => $base.'/roles',
            'roles' => $roles->map(fn ($role) => ['value' => (string) $role->id, 'label' => $role->name.($role->is_system ? ' · protected' : ($role->archived_at ? ' · archived' : ''))]),
            'selected' => $selected ? [...$selected->only('id', 'name', 'description', 'rank'), 'permissions' => $selected->permissions()->pluck('code'), 'delegable_permissions' => $selected instanceof PlatformRole ? $selected->delegablePermissions()->pluck('code') : []] : null,
            'catalog' => Presentation::labels($org ? Catalog::organization() : Catalog::platform()), 'budget' => $management->budget($actor, $org),
            'editable' => (bool) $editable, 'passwordConfirmed' => $confirmed, 'readOnlyReason' => $reason,
            'target' => $selected ? $target.'/'.$selected->id.'/permissions' : null,
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $this->index($request);
        $org = $this->organization($request);

        return redirect($this->base($org).'/access'.($request->query('role_id') ? '?role_id='.(int) $request->query('role_id') : ''));
    }

    public function details(RoleDetailsRequest $request): RedirectResponse
    {
        $org = $this->organization($request);
        $record = $request->route('role') ? $this->role($request, $org, (int) $request->route('role')) : null;
        app(AccessManagement::class)->saveRoleDetails($request->user(), $org, $request->validated(), $record);

        $default = $this->base($org).'/roles';
        $back = $request->query('return_to', $default);
        if (! is_string($back) || ! str_starts_with($back, '/') || str_starts_with($back, '//') || str_contains($back, '\\') || parse_url($back, PHP_URL_PATH) !== $default || preg_match('/[\r\n]/', $back)) {
            $back = $default;
        }

        return redirect($back)->with('status', 'Role details saved. Configure permissions on the Access page.');
    }

    public function permissions(RolePermissionsRequest $request): RedirectResponse
    {
        $org = $this->organization($request);
        $role = $this->role($request, $org, (int) $request->route('role'));
        app(AccessManagement::class)->saveRolePermissions($request->user(), $org, $request->validated(), $role);

        return back()->with('status', 'Permissions saved. Authorization changes take effect immediately.');
    }
}
