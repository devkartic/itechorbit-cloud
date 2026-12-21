<?php

namespace App\Management;

use App\Models;

/** Application-owned list definitions. Column names and permissions never come from the client. */
final class Resources
{
    /** @return array<string,array<string,mixed>> */
    public static function all(): array
    {
        return [
            'organizations' => self::entry('Organizations', Models\Organization::class, null, null, ['name' => 'Organization', 'state' => 'Status', 'created_at' => 'Created'], ['name', 'contact_email'], ['active', 'inactive']),
            'users' => self::entry('Users', Models\User::class, ['platform.users.view'], ['members.view'], ['name' => 'Name', 'email' => 'Email', 'role' => 'Role', 'state' => 'Status', 'created_at' => 'Joined'], ['name', 'email'], ['active', 'suspended', 'unverified']),
            'roles' => self::entry('Roles', Models\PlatformRole::class, ['platform.roles.view', 'platform.roles.manage'], ['roles.view', 'roles.create', 'roles.update'], ['name' => 'Role', 'key' => 'Stable key', 'rank' => 'Authority rank', 'state' => 'Status'], ['name', 'key'], ['active', 'archived']),
            'invitations' => self::entry('Invitations', Models\AccessInvitation::class, ['platform.users.invite'], ['members.invite'], ['email' => 'Email', 'state' => 'Status', 'expires_at' => 'Expires', 'created_at' => 'Invited'], ['email'], ['pending', 'accepted', 'revoked', 'expired']),
            'audit' => self::entry('Audit history', Models\AuditEvent::class, ['platform.audit.view'], ['audit.view'], ['action' => 'Event', 'actor' => 'Changed by', 'created_at' => 'Date'], ['action', 'subject_id']),
            'registration' => self::entry('Registration requests', Models\OrganizationRegistrationRequest::class, ['platform.organizations.manage'], null, ['organization' => 'Organization', 'contact_email' => 'Contact', 'state' => 'Status', 'created_at' => 'Created'], ['organization.name', 'organization.contact_email'], ['owner_invited', 'accepted', 'cancelled']),
            'plans' => self::entry('Plans', Models\Plan::class, ['platform.plans.manage', 'platform.view'], null, ['name' => 'Plan', 'price' => 'Monthly price', 'responses' => 'Responses', 'pages' => 'Indexed pages', 'state' => 'Status'], ['name', 'code'], ['active', 'inactive']),
            'purchases' => self::entry('Purchases', Models\PurchaseRequest::class, ['platform.payments.verify'], ['subscriptions.view'], ['id' => 'Purchase', 'intent' => 'Type', 'organization' => 'Organization', 'state' => 'Status', 'amount' => 'Quoted total', 'created_at' => 'Requested'], ['id', 'organization.name'], ['pending_payment', 'pending_verification', 'information_required', 'under_review', 'approved', 'rejected', 'cancelled', 'expired']),
            'approvals' => self::entry('Approvals', Models\PurchaseRequest::class, ['platform.payments.verify'], null, ['id' => 'Purchase', 'intent' => 'Type', 'organization' => 'Organization', 'state' => 'Status', 'amount' => 'Quoted total', 'created_at' => 'Requested'], ['id', 'organization.name'], ['pending_verification', 'under_review']),
            'grants' => self::entry('Complimentary access', Models\Subscription::class, ['platform.complimentary.grant'], null, ['organization' => 'Organization', 'plan' => 'Plan', 'state' => 'Status', 'period_end' => 'Period end'], ['organization.name'], ['pending', 'trialing', 'active', 'past_due', 'expired', 'suspended', 'canceled', 'cancelled']),
            'subscriptions' => self::entry('Subscriptions', Models\Subscription::class, ['platform.subscriptions.suspend', 'platform.subscriptions.manage'], ['subscriptions.view'], ['organization' => 'Organization', 'plan' => 'Plan', 'access_kind' => 'Access', 'state' => 'Status', 'period_end' => 'Period end'], ['organization.name'], ['active', 'pending', 'suspended', 'cancelled', 'expired']),
            'trials' => self::entry('Trial campaigns', Models\TrialCampaign::class, ['platform.trials.manage'], null, ['code' => 'Campaign', 'duration_days' => 'Days', 'responses_total' => 'Responses', 'indexed_pages' => 'Pages', 'state' => 'Status'], ['code'], ['active', 'inactive']),
            'overrides' => self::entry('Entitlement overrides', Models\EntitlementOverride::class, ['platform.entitlements.manage'], null, ['organization' => 'Organization', 'feature' => 'Feature', 'value' => 'Allowance', 'state' => 'Status', 'ends_at' => 'Expires'], ['organization.name', 'reason'], ['active', 'revoked', 'expired']),
            'promotions' => self::entry('Promotions', Models\PromotionCampaign::class, ['platform.promotions.manage'], null, ['name' => 'Campaign', 'discount' => 'Discount', 'redemptions' => 'Redemptions', 'state' => 'Status', 'ends_at' => 'Expires'], ['name'], ['active', 'inactive', 'expired']),
            'usage' => self::entry('Usage periods', Models\UsagePeriod::class, ['platform.usage.view'], ['subscriptions.view'], ['organization' => 'Organization', 'starts_at' => 'Period start', 'ends_at' => 'Period end', 'used' => 'Delivered', 'reserved' => 'Reserved', 'response_limit' => 'Allowance'], ['organization.name']),
            'notifications' => self::entry('Notifications', Models\NotificationDelivery::class, ['platform.notifications.manage'], [], ['event' => 'Event', 'recipient' => 'Recipient', 'state' => 'Delivery', 'read' => 'Read', 'attempts' => 'Attempts', 'created_at' => 'Date'], ['event.type'], ['pending', 'sent', 'failed']),
            'websites' => self::entry('Websites', Models\Website::class, null, ['websites.view'], ['name' => 'Website', 'origin' => 'Website URL', 'state' => 'Verification', 'created_at' => 'Added'], ['name', 'origin'], ['verified', 'unverified', 'expired']),
            'chatbots' => self::entry('AI Assistants', Models\Chatbot::class, null, ['chatbots.view'], ['name' => 'AI Assistant', 'state' => 'Publication', 'created_at' => 'Created'], ['name', 'website.name'], ['draft', 'published']),
            'knowledge' => self::entry('Knowledge', Models\KnowledgeSource::class, null, ['knowledge.view'], ['title' => 'Title', 'kind' => 'Type', 'state' => 'Status', 'updated_at' => 'Updated'], ['title'], ['enabled', 'disabled']),
            'conversations' => self::entry('Conversations', Models\ChatCompletion::class, null, ['conversations.view'], ['question' => 'Question', 'state' => 'Status', 'created_at' => 'Date'], ['id']),
            'keys' => self::entry('API keys', Models\ApiKey::class, null, ['keys.view'], ['name' => 'Name', 'state' => 'Status', 'last_used_at' => 'Last used', 'expires_at' => 'Expires'], ['name'], ['active', 'revoked', 'expired']),
            'ownership' => self::entry('Ownership history', Models\OwnershipTransfer::class, null, [], ['initiator' => 'From', 'recipient' => 'To', 'state' => 'Status', 'expires_at' => 'Expires'], [], ['pending', 'accepted', 'cancelled', 'expired']),
            'support' => self::entry('Support access', Models\SupportAccessSession::class, null, [], ['requester' => 'Requested by', 'state' => 'Status', 'expires_at' => 'Expires'], ['reason'], ['pending', 'approved', 'revoked', 'expired']),
        ];
    }

    /** @return array<string,mixed> */
    public static function get(string $key): array
    {
        abort_unless(isset(self::all()[$key]), 404);

        return self::all()[$key];
    }

    /**
     * @param  list<string>|null  $platform
     * @param  list<string>|null  $tenant
     * @param  array<string,string>  $columns
     * @param  list<string>  $search
     * @param  list<string>  $states
     * @return array<string,mixed>
     */
    private static function entry(string $title, string $model, ?array $platform, ?array $tenant, array $columns, array $search, array $states = []): array
    {
        return compact('title', 'model', 'platform', 'tenant', 'columns', 'search', 'states');
    }
}
