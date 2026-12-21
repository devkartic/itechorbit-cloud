<?php

namespace App\AI\Rag;

use App\Models\Organization;
use App\Models\User;
use App\Services\Access;

final readonly class PreviewAccess
{
    public function __construct(private Access $access) {}

    public function allows(User $user, Organization $tenant, ?string $websiteId = null): bool
    {
        // Preview reveals private knowledge. Platform governance and support-read
        // approval alone must never grant inference against customer content.
        $membership = $this->access->membership($user, $tenant);
        $required = ['chatbots.view', 'chatbots.use', 'knowledge.view'];

        return $membership?->role && ! $membership->role->archived_at
            && $membership->role->permissions()->whereIn('code', $required)->count() === count($required)
            && $this->access->organization($user, $tenant, 'chatbots.view')
            && $this->access->organization($user, $tenant, 'chatbots.use', $websiteId)
            && $this->access->organization($user, $tenant, 'knowledge.view');
    }

    public function authorize(Organization $tenant, string $userId, ?string $websiteId = null): void
    {
        $user = User::find($userId);
        if (! $user || ! $this->allows($user, $tenant, $websiteId)) {
            throw new CompletionError('preview_forbidden', 'Your access to test this AI Assistant is no longer available.', 403);
        }
    }
}
