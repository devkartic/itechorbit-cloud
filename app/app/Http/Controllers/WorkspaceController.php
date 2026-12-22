<?php

namespace App\Http\Controllers;

use App\Access\ApiScopes;
use App\Domain\Websites\WebsiteClaims;
use App\Domain\Websites\WebsiteHost;
use App\Domain\Websites\WebsiteNames;
use App\Models\Organization;
use App\Models\WebsiteSync;
use App\Rules\PublicWebsiteOrigin;
use App\Services\AssistantSetup;
use App\Services\Audit;
use App\Services\ProductWebsite;
use App\Services\Subscriptions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WorkspaceController extends Controller
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function show(Request $request, string $organization): Response|RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization);
        $site = app(ProductWebsite::class)->selected($tenant);
        if (! $site && $tenant->websites()->count() > 1) {
            return redirect('/organizations/'.$tenant->id.'/products/ai-assistant');
        }
        $subscription = $tenant->subscriptions()->where('product_id', $this->subscriptions->standard()->product_id)->when($site, fn ($q) => $q->whereHas('ownership', fn ($o) => $o->where('website_id', $site->id)))->first();
        $period = $tenant->usagePeriods()->where('subscription_id', $subscription?->id)->where('starts_at', '<=', now())->where('ends_at', '>', now())->first();
        $manage = Gate::allows('manage', $tenant);
        $members = Gate::allows('members', $tenant);

        $memberRows = $members ? $tenant->users()->get(['users.id', 'users.name', 'users.email']) : collect();
        if ($memberRows->isNotEmpty()) {
            (new Collection($memberRows->map(fn ($user) => $user->getRelation('pivot'))->all()))->load('role');
        }

        return Inertia::render('OrganizationWorkspace', [
            'organization' => $tenant->only('id', 'name'), 'canManage' => $manage, 'canManageMembers' => $members,
            'resourcePermissions' => collect(['websites', 'chatbots', 'knowledge', 'keys', 'subscriptions'])->mapWithKeys(fn ($ability): array => [$ability => Gate::allows($ability, $tenant)])->all(),
            'organizationRoles' => $tenant->roles()->whereNull('archived_at')->where('is_system', false)->orderBy('name')->get(['key', 'name']),
            'plan' => $this->subscriptions->standard()->only('name', 'billing_cycle', 'price_minor', 'currency', 'limits'),
            'subscription' => $subscription?->only('id', 'status', 'price_minor', 'currency', 'limits', 'period_start', 'period_end'),
            'usage' => $period?->only('used', 'reserved', 'response_limit', 'starts_at', 'ends_at'),
            'websites' => $tenant->websites()->when($site, fn ($q) => $q->whereKey($site->id))->orderBy('created_at')->get(['id', 'name', 'origin', 'verified_at', 'verification_token', 'verification_expires_at'])->map(function ($site): array {
                $status = app(WebsiteClaims::class)->status($site);

                return [...$site->toArray(), 'ownership_verified' => $status === 'active', 'claim_status' => $status];
            }),
            'websiteSyncs' => WebsiteSync::where('organization_id', $tenant->id)->when($site, fn ($q) => $q->whereIn('chatbot_id', $tenant->chatbots()->where('website_id', $site->id)->select('id')))->latest()->limit(20)->get(['id', 'chatbot_id', 'status', 'pages', 'failure_code', 'finished_at']),
            'crawlingEnabled' => (bool) config('ai.crawling_enabled'),
            'chatbots' => $tenant->chatbots()->when($site, fn ($q) => $q->where('website_id', $site->id))->orderBy('created_at')->with('website')->get(['id', 'website_id', 'public_id', 'name', 'status', 'welcome_message', 'brand_color', 'support_url'])->map(fn ($bot) => [...$bot->toArray(), 'name' => $bot->displayName()]),
            'apiKeys' => Gate::allows('keys', $tenant) ? $tenant->apiKeys()->when($site, fn ($q) => $q->where('website_id', $site->id))->latest()->get(['id', 'name', 'expires_at', 'last_used_at', 'revoked_at']) : [],
            'members' => $memberRows->map(fn ($user): array => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'role' => $user->getRelation('pivot')->role->name,
            ]),
        ]);
    }

    public function subscribe(Request $request, string $organization): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'subscriptions');
        $this->subscriptions->request($tenant, $request->user());

        return back()->with('status', 'Subscription request recorded. Nothing has been charged.');
    }

    public function cancel(Request $request, string $organization): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'subscriptions');
        $this->subscriptions->cancel($tenant, $request->user());

        return back()->with('status', 'Cancellation scheduled. Current prepaid access remains available until period end.');
    }

    public function website(Request $request, string $organization): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'websites');
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'origin' => ['required', new PublicWebsiteOrigin]]);
        $origin = WebsiteHost::origin($data['origin']);
        DB::transaction(function () use ($tenant, $request, $data, $origin): void {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            if ($tenant->websites()->where('origin', $origin)->lockForUpdate()->first(['id'])) {
                throw ValidationException::withMessages(['origin' => 'This website is already registered in this organization.']);
            }
            $name = app(WebsiteNames::class)->forOrganization($tenant, $data['name']);
            $website = $tenant->websites()->create(['name' => $name, 'origin' => $origin]);
            Audit::record($request->user(), $tenant, 'website.created', $website->id);
        }, 3);

        return back()->with('status', 'Website registered. Ownership verification will be required before crawling.');
    }

    public function chatbot(Request $request, string $organization): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'chatbots');
        $data = $request->validate(['website_id' => ['required', 'ulid'],
            'welcome_message' => ['required', 'string', 'max:500'], 'brand_color' => ['required', 'regex:/^#[a-fA-F0-9]{6}$/D']]);
        // Tenant relation lookup guarantees a foreign website cannot be referenced.
        $website = $tenant->websites()->whereKey($data['website_id'])->firstOrFail();
        $chatbot = DB::transaction(function () use ($tenant, $request, $data, $website) {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $subscription = $this->subscriptions->active($tenant, $website->id);
            if ($tenant->chatbots()->where('website_id', $website->id)->count() >= $subscription->limits['chatbots']) {
                throw ValidationException::withMessages(['chatbot' => 'AI Assistant allowance reached.']);
            }
            $chatbot = $tenant->chatbots()->create([...$data, 'name' => mb_substr($website->name, 0, 87).' AI Assistant', 'website_id' => $website->id, 'public_id' => (string) Str::ulid(), 'status' => 'draft']);
            $chatbot->forceFill(['requires_admin_approval' => true])->save();
            Audit::record($request->user(), $tenant, 'chatbot.created', $chatbot->id);

            return $chatbot;
        }, 3);

        $next = app(AssistantSetup::class)->queueKnowledge($tenant, $chatbot->id, $request->user());

        return redirect('/organizations/'.$tenant->id.'/chatbots/'.$chatbot->id)->with('status', 'AI Assistant draft created. Administrative approval is required before chat can be enabled. '.$next);
    }

    public function createKey(Request $request, string $organization): JsonResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'keys');
        $data = $request->validate(['name' => ['required', 'string', 'max:100'], 'expires_in_days' => ['required', 'integer', 'between:1,90'],
            'scopes' => ['sometimes', 'required', 'array', 'min:1', 'max:'.count(ApiScopes::ALL)], 'scopes.*' => ['required', 'distinct', Rule::in(ApiScopes::ALL)]]);
        $token = 'itoc_'.bin2hex(random_bytes(32));
        DB::transaction(function () use ($tenant, $request, $data, $token): void {
            Organization::whereKey($tenant->id)->lockForUpdate()->firstOrFail();
            $subscription = $this->subscriptions->active($tenant);
            if (! $subscription->limits['api_access']) {
                throw ValidationException::withMessages(['api_key' => 'API access is not included in this subscription.']);
            }
            if ($tenant->apiKeys()->where('website_id', $subscription->ownership->website_id)->whereNull('revoked_at')->where('expires_at', '>', now())->count() >= 5) {
                throw ValidationException::withMessages(['api_key' => 'Revoke an existing key before creating another (maximum 5 active keys).']);
            }
            $key = $tenant->apiKeys()->create(['website_id' => $subscription->ownership->website_id, 'name' => $data['name'], 'token_hash' => hash('sha256', $token),
                'scopes' => $data['scopes'] ?? ['usage:read'], 'expires_at' => now()->addDays($data['expires_in_days'])]);
            Audit::record($request->user(), $tenant, 'api_key.created', $key->id);
        }, 3);

        // Returned exactly once, never flashed to sessions, logged, or persisted in plaintext.
        // JSON response keeps the secret out of Inertia browser-history state.
        return response()->json(['token' => $token], 201);
    }

    public function revokeKey(Request $request, string $organization, string $key): RedirectResponse
    {
        $tenant = OrganizationController::authorized($request, $organization, 'keys');
        DB::transaction(function () use ($tenant, $request, $key): void {
            $record = $tenant->apiKeys()->whereKey($key)->lockForUpdate()->firstOrFail();
            $record->update(['revoked_at' => now()]);
            Audit::record($request->user(), $tenant, 'api_key.revoked', $record->id);
        }, 3);

        return back()->with('status', 'API key revoked.');
    }
}
