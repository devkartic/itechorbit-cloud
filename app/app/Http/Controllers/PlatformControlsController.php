<?php

namespace App\Http\Controllers;

use App\Access\Catalog;
use App\Access\Presentation;
use App\Models\Organization;
use App\Services\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class PlatformControlsController extends Controller
{
    public function index(Request $request): Response
    {
        $access = app(Access::class);
        $navigation = $access->super($request->user());
        $restrict = $access->platform($request->user(), 'platform.organizations.restrict');
        abort_unless($navigation || $restrict, 403);
        $input = $request->validate(['tab' => ['nullable', Rule::in(['navigation', 'organization'])], 'module' => ['nullable', Rule::in(array_keys(config('access.menus')))], 'organization_id' => 'nullable|ulid']);
        $tab = $input['tab'] ?? ($navigation ? 'navigation' : 'organization');
        abort_unless($tab === 'navigation' ? $navigation : $restrict, 403);
        abort_if(! empty($input['organization_id']) && ! $restrict, 403);
        $org = ! empty($input['organization_id']) ? Organization::findOrFail($input['organization_id']) : null;
        $menus = $navigation ? DB::table('workspace_menus')->orderBy('position')->orderBy('key')->get()->filter(fn ($row) => is_array(config('access.menus.'.$row->key)))->map(fn ($row) => ['key' => $row->key, 'label' => $row->label, 'section' => in_array($row->key, ['users', 'roles', 'access', 'invitations', 'audit', 'access-controls'], true) ? 'Users & Access' : config('access.menus.'.$row->key.'.section'), 'position' => (int) $row->position, 'enabled' => (bool) $row->enabled, 'protected' => in_array($row->key, ['overview', 'access', 'profile', 'security'], true)])->sortBy(fn ($row) => [array_search($row['section'], ['Workspace', 'Platform', 'Organizations', 'Users & Access', 'Billing', 'Operations', 'Resources', 'Settings'], true), $row['position'], $row['key']])->values() : collect();

        return Inertia::render('management/PlatformControls', [
            'canNavigation' => $navigation, 'canRestrict' => $restrict,
            'tab' => $tab, 'module' => $input['module'] ?? '', 'menus' => $menus,
            'organizations' => $restrict ? Organization::orderBy('name')->get(['id', 'name'])->map(fn ($row) => ['value' => $row->id, 'label' => $row->name]) : [],
            'selected' => $org ? ['id' => $org->id, 'name' => $org->name, 'active' => (bool) $org->is_active, 'permissions' => $org->allowedPermissions()->pluck('code')] : null,
            'catalog' => Presentation::labels(Catalog::organization()),
            'passwordConfirmed' => time() - (int) $request->session()->get('auth.password_confirmed_at', 0) < (int) config('auth.password_timeout', 10800),
        ]);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $this->index($request);

        return redirect('/administration/manage/platform-controls'.($request->getQueryString() ? '?'.$request->getQueryString() : ''));
    }
}
