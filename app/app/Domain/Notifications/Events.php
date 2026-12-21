<?php

namespace App\Domain\Notifications;

use App\Models\OutboxEvent;

final class Events
{
    /** @param list<int> $recipients */
    public static function record(string $type, string $key, ?string $org, ?string $subject = null, array $recipients = []): OutboxEvent
    {
        $event = OutboxEvent::firstOrCreate(['event_key' => $key], ['organization_id' => $org, 'type' => $type, 'subject_id' => $subject ?? $org ?? 'platform']);
        if ($recipients !== []) {
            $event->recipients()->syncWithoutDetaching($recipients);
        }

        return $event;
    }
}
