<?php

namespace App\Http\Middleware;

use App\Access\Presentation;
use App\AI\Rag\OrganizationAssistant;
use App\Domain\Organizations\Ownership;
use App\Models\AccessInvitation;
use App\Models\NotificationDelivery;
use App\Models\OrganizationBranding;
use App\Services\Access;
use App\Services\ProductWebsite;
use App\Services\WorkspaceContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        return [
            ...parent::share($request),
            'auth' => ['user' => $request->user() ? [
                ...$request->user()->only('id', 'name', 'email', 'email_verified_at', 'created_at'),
                'role_label' => $request->user()->platformRole->name ?? 'Customer',
            ] : null],
            'workspaceContext' => $this->workspaceContext($request),
            'productWorkspace' => $request->user() && ($org = app(WorkspaceContext::class)->resolve($request)['current']) && $org->onboarding_status === 'ready' ? app(ProductWebsite::class)->state($org) : null,
            'organizationAssistant' => $request->user() ? app(OrganizationAssistant::class)->configuration($request) : null,
            'pendingInvitations' => $request->user()?->hasVerifiedEmail() ? AccessInvitation::where('email', $request->user()->email)->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->with('organization:id,name')->get()->map(fn ($invite) => ['workspace' => $invite->organization->name ?? 'Cloud platform', 'expires_at' => $invite->expires_at]) : [],
            'permissionFeatures' => Presentation::features(),
            'navigation' => $request->user() ? $this->navigation($request) : [],
            'flash' => ['status' => fn () => $request->session()->get('status')],
            'apiUrl' => config('cloud.api_url'),
            'unreadNotifications' => $request->user() ? NotificationDelivery::where('user_id', $request->user()->id)->whereNull('read_at')->count() : 0,
            'organizationBranding' => $this->branding($request),
        ];
    }

    /** @return array<string,mixed>|null */
    private function workspaceContext(Request $request): ?array
    {
        if (! $request->user()) {
            return null;
        }
        $context = app(WorkspaceContext::class)->resolve($request);

        return ['cloudWorkspace' => (bool) $request->user()->platform_role_id, 'mode' => $context['mode'], 'current' => $context['current']?->only('id', 'name', 'onboarding_status'), 'organizations' => $context['organizations']->map(fn ($org) => $org->only('id', 'name', 'onboarding_status'))->values()];
    }

    /** @return array<string,mixed>|null */
    private function branding(Request $request): ?array
    {
        $org = app(WorkspaceContext::class)->resolve($request)['current'];
        if (! $org || ! $request->user() || ! app(Access::class)->organization($request->user(), $org, 'branding.view')) {
            return null;
        }
        $branding = OrganizationBranding::where('organization_id', $org->id)->first();
        if (! $branding) {
            return null;
        }

        return [...$branding->only('theme', 'primary_color', 'secondary_color', 'background_color', 'text_color'), 'organization_name' => $org->name, 'logo_url' => $branding->logo_path ? '/organizations/'.$org->id.'/branding/assets/logo' : null, 'favicon_url' => $branding->favicon_path ? '/organizations/'.$org->id.'/branding/assets/favicon' : null];
    }

    /** @return list<array{key: string, label: string, href: string, icon: string, section: string}> */
    private function navigation(Request $request): array
    {
        $user = $request->user();
        $access = app(Access::class);
        $items = $access->navigation($user);
        if (! $user->hasVerifiedEmail() || ! app(WorkspaceContext::class)->cloudReady($user)) {
            $items = array_values(array_filter($items, fn ($item) => in_array($item['key'], ['overview', 'security', 'getting-started', 'profile'], true)));
        }
        $items[] = ['key' => 'browse-plans', 'label' => 'Browse plans', 'href' => '/plans', 'icon' => 'CreditCard', 'section' => 'Resources'];
        if (! $access->platform($user, 'platform.organizations.manage') || ! $user->hasVerifiedEmail()) {
            $items = array_values(array_filter($items, fn ($item) => $item['key'] !== 'organizations'));
            $items[] = ['key' => 'my-organizations', 'label' => 'My organizations', 'href' => '/organizations', 'icon' => 'Building2', 'section' => 'Organizations'];
        }
        if ($access->platform($user, 'platform.organizations.manage')) {
            foreach ($items as &$item) {
                if ($item['key'] === 'organizations') {
                    $item['href'] = '/administration/manage/organizations';
                }
            }
            unset($item);
        }
        $org = app(WorkspaceContext::class)->resolve($request)['current'];
        if ($org) {
            $items = array_values(array_filter($items, fn ($item) => ! str_starts_with($item['href'], '/administration') && ! in_array($item['key'], ['overview', 'my-organizations', 'registration'], true)));
            $base = '/organizations/'.$org->id;
            $items[] = ['key' => 'organization-overview', 'label' => $org->onboarding_status === 'draft' ? 'Organization setup' : 'Dashboard', 'href' => $base.'/overview', 'icon' => 'LayoutDashboard', 'section' => 'Workspace'];
            $overview = array_pop($items);
            array_unshift($items, $overview);
            if ($org->onboarding_status === 'draft') {
                return $items;
            }
            $site = app(ProductWebsite::class)->selected($org);
            $productBase = $base.'/products/ai-assistant';
            $productQuery = $site ? '?product_website='.$site->id : '';
            if (app(ProductWebsite::class)->state($org)) {
                $items[] = ['key' => 'product-ai-assistant', 'label' => 'Overview', 'href' => $productBase.$productQuery, 'icon' => 'Sparkles', 'section' => 'AI Assistant'];
            }
            foreach ([
                ['websites', 'Websites', 'Globe', 'AI Assistant', 'websites.view'],
                ['chatbots', 'AI Assistants', 'Sparkles', 'AI Assistant', 'chatbots.view'],
                ['knowledge', 'Knowledge', 'BookOpen', 'AI Assistant', 'knowledge.view'],
                ['conversations', 'Conversations', 'BookOpen', 'AI Assistant', 'conversations.view'],
                ['users', 'Team members', 'Users', 'Team', 'members.view'],
                ['roles', 'Roles', 'Users', 'Team', 'roles.view'],
                ['access', 'Access', 'KeyRound', 'Team', 'roles.view'],
                ['invitations', 'Invitations', 'Users', 'Team', 'members.invite'],
                ['audit', 'Organization audit', 'ShieldCheck', 'Team', 'audit.view'],
                ['purchases', 'Purchase history', 'CreditCard', 'Billing & Usage', 'subscriptions.view'],
                ['usage', 'Usage periods', 'CreditCard', 'AI Assistant', 'subscriptions.view'],
                ['keys', 'API keys', 'KeyRound', 'AI Assistant', 'keys.view'],
            ] as [$resource, $label, $icon, $section, $permission]) {
                if ($access->organization($user, $org, $permission) || (in_array($resource, ['roles', 'access'], true) && ($access->organization($user, $org, 'roles.create') || $access->organization($user, $org, 'roles.update')))) {
                    if ($section !== 'AI Assistant' || $site) {
                        $items[] = ['key' => 'organization-'.$resource, 'label' => $label, 'href' => $base.'/manage/'.$resource.$productQuery, 'icon' => $icon, 'section' => $section];
                    }
                }
            }
            if ($access->organization($user, $org, 'subscriptions.view')) {
                $items[] = ['key' => 'organization-billing', 'label' => 'Subscription & billing', 'href' => $base.'/billing'.$productQuery, 'icon' => 'CreditCard', 'section' => 'AI Assistant'];
                $items[] = ['key' => 'organization-analytics', 'label' => 'Inference analytics', 'href' => $base.'/usage'.$productQuery, 'icon' => 'CreditCard', 'section' => 'AI Assistant'];
            }
            $items[] = ['key' => 'organization-details', 'label' => 'Organization details', 'href' => $base.'/settings', 'icon' => 'Settings2', 'section' => 'Organization settings'];
            if ($access->organization($user, $org, 'branding.view')) {
                $items[] = ['key' => 'organization-branding', 'label' => 'Branding', 'href' => $base.'/branding', 'icon' => 'Settings2', 'section' => 'Organization settings'];
            }
            $owner = app(Ownership::class)->owner($org, $user);
            if ($owner || $org->ownershipTransfers()->where('recipient_id', $user->id)->where('state', 'pending')->where('expires_at', '>', now())->exists()) {
                $items[] = ['key' => 'ownership', 'label' => 'Ownership', 'href' => $base.'/manage/ownership', 'icon' => 'ShieldCheck', 'section' => 'Organization settings'];
            }
            if ($owner || $access->platform($user, 'platform.organizations.manage')) {
                $items[] = ['key' => 'support', 'label' => 'Support access', 'href' => $base.'/manage/support', 'icon' => 'ShieldCheck', 'section' => 'Organization settings'];
            }
        }

        $sections = $org
            ? ['Workspace', 'Platform', 'Organizations', 'AI Assistant', 'Team', 'Billing & Usage', 'Organization settings', 'Users & Access', 'Billing', 'Operations', 'Resources', 'Settings']
            : ['Workspace', 'Platform', 'Organizations', 'Users & Access', 'Billing', 'Operations', 'Resources', 'Settings'];
        $rank = array_flip($sections);
        $indexed = [];
        foreach ($items as $index => $item) {
            $indexed[] = ['item' => $item, 'index' => $index];
        }
        usort($indexed, fn ($a, $b) => (($rank[$a['item']['section']] ?? 99) <=> ($rank[$b['item']['section']] ?? 99)) ?: ($a['index'] <=> $b['index']));

        return array_column($indexed, 'item');
    }
}
