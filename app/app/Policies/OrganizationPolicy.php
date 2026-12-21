<?php

namespace App\Policies;

use App\Models\Organization;
use App\Models\User;
use App\Services\Access;

class OrganizationPolicy
{
    public function __construct(private Access $access) {}

    public function view(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'workspace.view');
    }

    public function manage(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'manage');
    }

    public function members(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'members');
    }

    public function websites(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'websites');
    }

    public function chatbots(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'chatbots');
    }

    public function knowledge(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'knowledge');
    }

    public function keys(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'keys');
    }

    public function subscriptions(User $user, Organization $organization): bool
    {
        return $this->access->organization($user, $organization, 'subscriptions');
    }
}
