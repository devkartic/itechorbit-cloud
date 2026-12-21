<?php

namespace App\Access;

/** User-facing names only: stored permission codes and authority stay unchanged. */
final class Presentation
{
    /** @return array<string,array{label:string,description:string}> */
    public static function features(): array
    {
        $rows = [
            'organization' => ['Organization details', 'View and update the organization name shown across your workspace.'],
            'branding' => ['Organization branding', 'Manage the organization logo, colors and appearance.'],
            'workspace' => ['Workspace dashboard', 'Open the customer workspace and its overview.'],
            'members' => ['Team members', 'View, invite and manage people in this organization.'],
            'roles' => ['Team roles', 'Create roles and configure responsibilities within the organization.'],
            'websites' => ['Websites & ownership', 'Register websites and verify ownership with an HTML meta tag or root text file.'],
            'chatbots' => ['AI Assistants & publishing', 'Create assistants, use responses and manage publication.'],
            'knowledge' => ['Knowledge sources', 'Manage verified website pages and retained reference documents.'],
            'conversations' => ['Conversation history', 'View and export retained customer conversations.'],
            'keys' => ['API keys', 'Issue and revoke credentials for authorized API access.'],
            'subscriptions' => ['Subscription & billing', 'View subscriptions and request or cancel product access.'],
            'audit' => ['Organization activity', 'Review recorded organization access and security changes.'],
            'platform' => ['Administration dashboard', 'Open Cloud administration and its overview.'],
            'platform.plan' => ['Default plan limits', 'Configure the existing product pricing and limit controls.'],
            'platform.plans' => ['Plan pricing & versions', 'Publish plan terms, pricing and availability.'],
            'platform.subscriptions' => ['Customer subscriptions', 'Activate periods and suspend or restore contracted access.'],
            'platform.organizations' => ['Customer organizations', 'Manage customer organizations and organization-wide access limits.'],
            'platform.organization-roles' => ['Customer role definitions', 'Configure customer role definitions through platform governance.'],
            'platform.access' => ['Platform security administration', 'Protected administration of platform authority and navigation.'],
            'platform.entitlements' => ['Feature allowances & exceptions', 'Manage temporary exceptions to contracted feature allowances.'],
            'platform.websites.claims' => ['Website ownership review', 'Review disputed website claims and recover verified ownership with fresh proof.'],
            'platform.trials' => ['Trial campaigns', 'Configure trial availability and allowances for new trials.'],
            'platform.notifications' => ['Mail delivery', 'Review notification delivery and retry failed messages.'],
            'platform.usage' => ['Usage & performance', 'Review delivered responses and aggregate inference metrics.'],
            'platform.promotions' => ['Promotions', 'Manage discount campaigns and their availability.'],
            'platform.payments' => ['Payment review', 'Review submitted payments before approving product access.'],
            'platform.complimentary' => ['Complimentary access', 'Grant product access without a payment.'],
            'platform.users' => ['Administrator accounts', 'View, invite and suspend platform accounts.'],
            'platform.roles' => ['Administrator roles', 'Manage platform roles below your own authority.'],
            'platform.audit' => ['Platform activity', 'Review recorded platform access and security changes.'],
        ];

        return array_map(fn ($row) => ['label' => $row[0], 'description' => $row[1]], $rows);
    }

    /** @param array<string,string> $catalog
     * @return array<string,string> */
    public static function labels(array $catalog): array
    {
        $overrides = [
            'websites.verify' => 'Verify website ownership', 'chatbots.use' => 'Use AI Assistant responses and the website widget',
            'knowledge.sync' => 'Update the search index from knowledge sources', 'keys.revoke' => 'Revoke API keys',
            'subscriptions.manage' => 'Request or cancel subscription access',
            'platform.entitlements.manage' => 'Manage feature allowance exceptions',
            'platform.subscriptions.suspend' => 'Suspend or restore customer access',
            'platform.payments.verify' => 'Review and approve submitted payments',
            'platform.complimentary.grant' => 'Grant complimentary product access',
            'platform.organizations.restrict' => 'Set organization-wide access limits',
            'platform.roles.manage' => 'Manage roles below your own authority',
        ];

        return array_replace($catalog, array_intersect_key($overrides, $catalog));
    }
}
