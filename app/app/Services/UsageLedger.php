<?php

namespace App\Services;

use App\Domain\Billing\Billing;
use App\Domain\Notifications\Events;
use App\Models\Organization;
use App\Models\UsageReservation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UsageLedger
{
    public function __construct(private Subscriptions $subscriptions) {}

    public function reserve(Organization $organization, string $idempotencyKey, string $requestFingerprint, ?string $websiteId = null): UsageReservation
    {
        if ($idempotencyKey === '' || strlen($idempotencyKey) > 128 || $requestFingerprint === '') {
            throw ValidationException::withMessages(['request' => 'A bounded idempotency key and request fingerprint are required.']);
        }

        return DB::transaction(function () use ($organization, $idempotencyKey, $requestFingerprint, $websiteId): UsageReservation {
            Organization::whereKey($organization->id)->lockForUpdate()->firstOrFail();
            $subscription = $this->subscriptions->active($organization, $websiteId);
            app(Billing::class)->usageWindow($subscription);
            $period = $organization->usagePeriods()->where('starts_at', '<=', now())->where('ends_at', '>', now())->where('subscription_id', $subscription->id)
                ->when($subscription->current_period_id, fn ($q) => $q->where('subscription_period_id', $subscription->current_period_id), fn ($q) => $q->where('starts_at', $subscription->period_start))->lockForUpdate()->firstOrFail();
            $effectiveLimit = (int) $subscription->limits['monthly_responses'];
            if ($period->response_limit !== $effectiveLimit) {
                $period->update(['response_limit' => $effectiveLimit]);
            }
            $keyHash = hash('sha256', $idempotencyKey);
            $fingerprint = hash('sha256', $requestFingerprint);
            $existing = UsageReservation::where('organization_id', $organization->id)->where('usage_period_id', $period->id)
                ->where('idempotency_hash', $keyHash)->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $fingerprint)) {
                    throw ValidationException::withMessages(['request' => 'Idempotency key was already used for a different request.']);
                }

                return $existing;
            }
            // Conditional SQL update is the final quota guard, even under races.
            $updated = $organization->usagePeriods()->whereKey($period->id)
                ->whereRaw('used + reserved < response_limit')->increment('reserved');
            if ($updated !== 1) {
                throw ValidationException::withMessages(['quota' => 'Monthly AI response allowance is exhausted.']);
            }

            return UsageReservation::create(['organization_id' => $organization->id, 'usage_period_id' => $period->id,
                'idempotency_hash' => $keyHash, 'request_hash' => $fingerprint, 'status' => 'reserved',
                'expires_at' => now()->addMinutes(5)]);
        }, 3);
    }

    public function settle(Organization $organization, string $reservationId, bool $success): UsageReservation
    {
        return DB::transaction(function () use ($organization, $reservationId, $success): UsageReservation {
            $reservation = UsageReservation::where('organization_id', $organization->id)->whereKey($reservationId)->firstOrFail();
            $period = $organization->usagePeriods()->whereKey($reservation->usage_period_id)->lockForUpdate()->firstOrFail();
            $reservation = UsageReservation::where('organization_id', $organization->id)->whereKey($reservationId)->lockForUpdate()->firstOrFail();
            if ($reservation->status !== 'reserved') {
                return $reservation;
            }
            // Never settle a successful response after its bounded reservation expires.
            // Providers must abort before this deadline; released reservations cannot be reused.
            $billable = $success && $reservation->expires_at->isFuture();
            $period->update(['reserved' => $period->reserved - 1, 'used' => $period->used + ($billable ? 1 : 0)]);
            if ($billable && $period->response_limit > 0 && $period->used >= (int) ceil($period->response_limit * .8)) {
                Events::record('quota.warning', 'usage:'.$period->id.':warning', $organization->id, $period->id);
            }
            $reservation->update(['status' => $billable ? 'used' : 'released', 'settled_at' => now()]);

            return $reservation;
        }, 3);
    }

    public function releaseExpired(Organization $organization): int
    {
        $count = 0;
        UsageReservation::where('organization_id', $organization->id)->where('status', 'reserved')
            ->where('expires_at', '<=', now())->select(['id'])->chunkById(100, function ($items) use ($organization, &$count): void {
                foreach ($items as $item) {
                    $this->settle($organization, $item->id, false);
                    $count++;
                }
            });

        return $count;
    }
}
