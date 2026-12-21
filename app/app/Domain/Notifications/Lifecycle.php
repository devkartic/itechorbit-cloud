<?php

namespace App\Domain\Notifications;

use App\Domain\Billing\Renewals;
use App\Domain\Purchases\Purchases;
use App\Domain\Websites\WebsiteClaims;
use App\Jobs\DeliverBusinessNotification;
use App\Models\NotificationDelivery;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\OwnershipTransfer;
use App\Models\PurchaseRequest;
use App\Models\SubscriptionTrial;
use Illuminate\Support\Facades\DB;

final class Lifecycle
{
    public function tick(): void
    {
        app(WebsiteClaims::class)->tick();
        SubscriptionTrial::whereNull('converted_at')->whereIn('state', ['active', 'expired'])->orderBy('id')->chunkById(100, function ($trials): void {
            foreach ($trials as $candidate) {
                DB::transaction(function () use ($candidate): void {
                    Organization::whereKey($candidate->organization_id)->lockForUpdate()->firstOrFail();
                    $trial = SubscriptionTrial::where('organization_id', $candidate->organization_id)->whereKey($candidate->id)->first();
                    if (! $trial || $trial->converted_at) {
                        return;
                    }
                    if ($trial->state === 'active' && $trial->expires_at->lessThanOrEqualTo(now())) {
                        $trial->update(['state' => 'expired']);
                        $this->event($trial->organization_id, 'trial:'.$trial->id.':expired', 'trial.expired', $trial->id);
                    } elseif ($trial->state === 'active' && $trial->expires_at->lessThanOrEqualTo(now()->addDay())) {
                        $this->event($trial->organization_id, 'trial:'.$trial->id.':reminder', 'trial.expiring', $trial->id);
                    }
                    if ($trial->state === 'expired' && $trial->expires_at->lessThanOrEqualTo(now()->subDays(30))) {
                        $this->event($trial->organization_id, 'trial:'.$trial->id.':retention', 'trial.retention_notice', $trial->id);
                    }
                }, 3);
            }
        });
        app(Renewals::class)->tick();
        PurchaseRequest::whereIn('state', ['pending_payment', 'information_required'])->where('expires_at', '<=', now())->pluck('id')->each(function ($id): void {
            app(Purchases::class)->expire($id);
        });
        OwnershipTransfer::where('state', 'pending')->where('expires_at', '<=', now())->update(['state' => 'expired']);
        OutboxEvent::whereNull('processed_at')->orderBy('id')->chunkById(100, function ($events): void {
            foreach ($events as $event) {
                DB::transaction(function () use ($event): void {
                    if ($event->organization_id) {
                        Organization::whereKey($event->organization_id)->lockForUpdate()->firstOrFail();
                    }
                    $event = OutboxEvent::whereKey($event->id)->lockForUpdate()->first();
                    if (! $event || $event->processed_at) {
                        return;
                    }
                    if ($event->organization_id) {
                        $org = Organization::findOrFail($event->organization_id);
                        $owners = $org->memberships()->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->whereHas('user', fn ($q) => $q->where('is_active', true)->whereNotNull('email_verified_at'))->get();
                        $recipients = $owners->pluck('user_id')->all();
                    } else {
                        $recipients = [];
                    }
                    $recipients = array_unique([...$recipients, ...$event->recipients()->where('is_active', true)->whereNotNull('email_verified_at')->pluck('users.id')->all()]);
                    foreach ($recipients as $userId) {
                        $delivery = NotificationDelivery::firstOrCreate(['outbox_event_id' => $event->id, 'user_id' => $userId], ['state' => 'pending']);
                        DeliverBusinessNotification::dispatch($delivery->id)->afterCommit();
                    }
                    $event->update(['processed_at' => now()]);
                });
            }
        });
    }

    private function event(string $org, string $key, string $type, string $subject): void
    {
        OutboxEvent::firstOrCreate(['event_key' => $key], ['organization_id' => $org, 'type' => $type, 'subject_id' => $subject]);
    }
}
