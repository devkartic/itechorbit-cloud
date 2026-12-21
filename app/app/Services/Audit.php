<?php

namespace App\Services;

use App\Domain\Notifications\Events;
use App\Models\AuditEvent;
use App\Models\Organization;
use App\Models\User;

final class Audit
{
    /** @param array<string, mixed> $metadata */
    public static function record(?User $actor, ?Organization $organization, string $action, ?string $subject = null, array $metadata = []): void
    {
        $event = AuditEvent::create(['actor_id' => $actor?->id, 'organization_id' => $organization?->id,
            'action' => $action, 'subject_id' => $subject, 'metadata' => $metadata]);
        if ($actor && in_array($action, ['access.role.saved', 'access.assignment.changed', 'access.suspended', 'access.reactivated', 'access.role.archived', 'access.organization.restricted'], true)) {
            $recipients = [$actor->id];
            if (in_array($action, ['access.assignment.changed', 'access.suspended', 'access.reactivated'], true) && $subject && ctype_digit($subject) && User::whereKey($subject)->exists()) {
                $recipients[] = (int) $subject;
            }
            Events::record('security.access.changed', 'audit:'.$event->id, $organization?->id, $subject ?? $event->id, $recipients);
        }
    }
}
