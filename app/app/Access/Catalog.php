<?php

namespace App\Access;

final class Catalog
{
    /** @return list<string> */
    public static function platformEquivalents(string $permission): array
    {
        return in_array($permission, ['platform.plan.manage', 'platform.plans.manage'], true)
            ? ['platform.plan.manage', 'platform.plans.manage'] : [$permission];
    }

    public static function privateOrganizationPermission(string $code): bool
    {
        return in_array($code, ['websites.delete', 'websites.update'], true) || str_starts_with($code, 'knowledge.') || str_starts_with($code, 'conversations.');
    }

    /** @return array<string,string> */
    public static function organization(): array
    {
        return [
            'branding.view' => 'View organization branding', 'branding.update' => 'Manage organization branding',
            'organization.update' => 'Edit organization details', 'workspace.view' => 'View workspace', 'members.view' => 'View team', 'members.invite' => 'Invite team members',
            'members.assign' => 'Assign team roles', 'members.suspend' => 'Suspend or remove team members',
            'roles.view' => 'View organization roles', 'roles.create' => 'Create organization roles', 'roles.update' => 'Edit organization roles', 'roles.archive' => 'Archive organization roles',
            'websites.view' => 'View websites', 'websites.create' => 'Register websites', 'websites.verify' => 'Manage ownership verification', 'websites.update' => 'Manage website name and public crawl rules', 'websites.delete' => 'Delete websites and associated data',
            'chatbots.use' => 'Use AI Assistant responses and widget', 'chatbots.view' => 'View AI Assistants', 'chatbots.create' => 'Create AI Assistants', 'chatbots.update' => 'Edit AI Assistants', 'chatbots.publish' => 'Publish AI Assistants',
            'knowledge.view' => 'View knowledge', 'knowledge.create' => 'Create knowledge', 'knowledge.update' => 'Edit knowledge', 'knowledge.upload' => 'Upload PDF knowledge', 'knowledge.sync' => 'Synchronize knowledge',
            'conversations.view' => 'View conversation history', 'conversations.export' => 'Export conversation history',
            'keys.view' => 'View API key metadata', 'keys.create' => 'Issue API keys', 'keys.revoke' => 'Revoke API keys',
            'subscriptions.view' => 'View subscription', 'subscriptions.manage' => 'Request/cancel subscription',
            'audit.view' => 'View organization access activity',
        ];
    }

    /** @return array<string,string> */
    public static function platform(): array
    {
        return [...config('access.platform'),
            'platform.entitlements.manage' => 'Manage contracted entitlement overrides',
            'platform.websites.claims.review' => 'Review disputed global website ownership claims',
            'platform.trials.manage' => 'Configure trial campaigns',
            'platform.notifications.manage' => 'Review and retry notification deliveries',
            'platform.subscriptions.suspend' => 'Suspend or reinstate contracted access',
            'platform.usage.view' => 'View aggregate usage and inference metrics',
            'platform.promotions.manage' => 'Manage promotion campaigns',
            'platform.payments.verify' => 'Verify trusted payment transactions', 'platform.complimentary.grant' => 'Authorize complimentary product access', 'platform.plans.manage' => 'Publish plan versions and availability',
            'platform.users.view' => 'View accounts', 'platform.users.invite' => 'Invite accounts', 'platform.users.suspend' => 'Suspend accounts',
            'platform.roles.view' => 'View platform roles', 'platform.roles.manage' => 'Manage lower platform roles', 'platform.roles.assign' => 'Assign lower platform roles',
            'platform.organizations.restrict' => 'Restrict organization access', 'platform.audit.view' => 'View platform audit activity',
        ];
    }

    /**
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function expand(array $permissions): array
    {
        $read = ['branding.view', 'workspace.view', 'websites.view', 'chatbots.view', 'knowledge.view', 'conversations.view', 'subscriptions.view'];
        $write = ['websites.update', 'organization.update', 'branding.update', 'websites.create', 'websites.verify', 'chatbots.create', 'chatbots.update', 'chatbots.publish', 'knowledge.create', 'knowledge.update', 'knowledge.upload', 'knowledge.sync', 'keys.view', 'keys.create', 'keys.revoke', 'subscriptions.manage'];
        $map = ['view' => $read, 'manage' => $write, 'members' => ['members.view', 'members.invite', 'members.assign', 'members.suspend', 'roles.view', 'roles.create', 'roles.update', 'roles.archive', 'audit.view']];
        foreach (['websites', 'chatbots', 'knowledge', 'keys', 'subscriptions'] as $module) {
            $map[$module] = array_values(array_filter($write, fn ($code) => str_starts_with($code, $module.'.')));
        }
        $out = [];
        foreach ($permissions as $permission) {
            $out = [...$out, ...($map[$permission] ?? [$permission])];
        }

        return array_values(array_unique($out));
    }
}
