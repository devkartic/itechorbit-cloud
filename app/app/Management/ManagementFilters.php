<?php

namespace App\Management;

use App\Models;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

final class ManagementFilters
{
    /** @param Builder<Model> $query
     * @param array<string,mixed> $filters
     * @param list<string> $search */
    public function apply(Builder $query, string $key, ?Models\Organization $org, array $filters, array $search): void
    {
        $key = $key === 'approvals' ? 'purchases' : $key;
        if (! empty($filters['search']) && $search !== []) {
            $query->where(function ($q) use ($search, $filters): void {
                foreach ($search as $field) {
                    if (str_contains($field, '.')) {
                        [$relation, $column] = explode('.', $field, 2);
                        $q->orWhereHas($relation, fn ($r) => $r->where($column, 'like', '%'.$filters['search'].'%'));
                    } else {
                        $q->orWhere($q->getModel()->qualifyColumn($field), 'like', '%'.$filters['search'].'%');
                    }
                }
            });
        }
        if (! empty($filters['organization_id']) && ! $org && in_array($key, ['purchases', 'approvals', 'subscriptions', 'usage', 'overrides'], true)) {
            $query->where('organization_id', $filters['organization_id']);
        }
        if (! empty($filters['chatbot_id']) && in_array($key, ['knowledge', 'conversations'], true)) {
            $query->where('chatbot_id', $filters['chatbot_id']);
        }
        if (! empty($filters['kind']) && $key === 'knowledge') {
            $query->where('kind', $filters['kind']);
        }
        if (! empty($filters['role']) && $key === 'users') {
            $org ? $query->whereIn('id', $org->memberships()->where('role_id', $filters['role'])->select('user_id')) : $query->where('platform_role_id', $filters['role']);
        }
        if ($key === 'audit') {
            $query->when(! empty($filters['event']), fn ($q) => $q->where('action', 'like', '%'.$filters['event'].'%'))->when(! empty($filters['actor_id']), fn ($q) => $q->where('actor_id', $filters['actor_id']));
        }
        if ($key === 'notifications' && ! empty($filters['read'])) {
            $filters['read'] === 'read' ? $query->whereNotNull('read_at') : $query->whereNull('read_at');
        }
        $date = $key === 'usage' ? 'starts_at' : 'created_at';
        foreach (['from' => '>=', 'to' => '<='] as $filter => $operator) {
            if (! empty($filters[$filter])) {
                $query->whereDate($query->getModel()->qualifyColumn($date), $operator, $filters[$filter]);
            }
        }
        $state = $filters['state'] ?? null;
        if (! $state) {
            return;
        }
        switch ($key) {
            case 'organizations': case 'plans': case 'trials':
                $query->where('is_active', $state === 'active');
                break;
            case 'users':
                $active = fn ($q) => $q->where('is_active', true)->when($org, fn ($q) => $q->whereIn('id', $org->memberships()->where('is_active', true)->select('user_id')));
                if ($state === 'suspended') {
                    $query->where(fn ($q) => $q->where('is_active', false)->when($org, fn ($q) => $q->orWhereIn('id', $org->memberships()->where('is_active', false)->select('user_id'))));
                } else {
                    $active($query);
                    $state === 'unverified' ? $query->whereNull('email_verified_at') : $query->whereNotNull('email_verified_at');
                }
                break;
            case 'roles':
                $state === 'archived' ? $query->whereNotNull('archived_at') : $query->whereNull('archived_at');
                break;
            case 'invitations':
                if ($state === 'accepted') {
                    $query->whereNotNull('accepted_at');
                } elseif ($state === 'revoked') {
                    $query->whereNull('accepted_at')->whereNotNull('revoked_at');
                } else {
                    $query->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', $state === 'expired' ? '<=' : '>', now());
                }
                break;
            case 'websites':
                if ($state === 'unverified') {
                    $query->whereNull('verified_at');
                } else {
                    if ($state === 'verified') {
                        $query->whereIn('websites.id', Models\Website::currentlyClaimed()->select('websites.id'));
                    } else {
                        $query->whereNotNull('verified_at')->whereNotIn('websites.id', Models\Website::currentlyClaimed()->select('websites.id'));
                    }
                }
                break;
            case 'overrides': case 'keys': case 'support':
                $end = $key === 'overrides' ? 'ends_at' : 'expires_at';
                if ($state === 'revoked') {
                    $query->whereNotNull('revoked_at');
                } else {
                    $query->whereNull('revoked_at')->where($end, $state === 'expired' ? '<=' : '>', now());
                    if ($key === 'support' && $state !== 'expired') {
                        $state === 'approved' ? $query->whereNotNull('approved_at') : $query->whereNull('approved_at');
                    }
                }
                break;
            case 'promotions':
                $query->where('ends_at', $state === 'expired' ? '<=' : '>', now());
                if ($state !== 'expired') {
                    $query->where('is_active', $state === 'active');
                }
                break;
            case 'knowledge': $query->where('enabled', $state === 'enabled');
                break;
            case 'grants': case 'subscriptions':
                if ($state === 'expired') {
                    $query->where(fn ($q) => $q->where('status', 'expired')->orWhere(fn ($q) => $q->where('status', 'active')->where('period_end', '<=', now())));
                } else {
                    $query->where('status', $state);
                    if ($state === 'active') {
                        $query->where('period_end', '>', now());
                    }
                }
                break;
            case 'chatbots': $query->where('status', $state);
                break;
            default: $query->where('state', $state);
        }
    }
}
