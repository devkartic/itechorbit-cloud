<?php

namespace App\Domain\Billing;

use App\Domain\Notifications\Events;
use App\Domain\Purchases\Purchases;
use App\Models\Organization;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Renewals
{
    public function tick(): void
    {
        Subscription::whereNotNull('period_end')->whereIn('status', ['active', 'trialing', 'past_due', 'suspended'])->select('id')->chunkById(100, function ($subscriptions): void {
            foreach ($subscriptions as $row) {
                $this->reconcile($row->id);
            }
        });
    }

    public function reconcile(string $id): void
    {
        $candidate = Subscription::findOrFail($id);
        DB::transaction(function () use ($candidate): void {
            $org = Organization::whereKey($candidate->organization_id)->lockForUpdate()->firstOrFail();
            $s = Subscription::whereKey($candidate->id)->lockForUpdate()->firstOrFail();
            if (! in_array($s->status, ['active', 'trialing', 'past_due', 'suspended'], true) || ! $s->period_end || ! $org->is_active) {
                return;
            }
            $billing = app(Billing::class);
            if ($s->access_kind === 'paid') {
                $future = $s->periods()->whereNull('superseded_at')->where('access_kind', 'paid')->where('starts_at', '<=', now())->where('ends_at', '>', now())->where('id', '!=', $s->current_period_id)->orderBy('starts_at', 'desc')->first();
                if ($future) {
                    $billing->applyPeriod($s, $future);
                    Audit::record(null, $org, 'subscription.renewed', $s->id);
                }
            }
            if ($s->administratively_suspended) {
                return;
            }
            if ($s->status === 'suspended') {
                return;
            }
            if ($s->period_end->isFuture()) {
                if ($s->access_kind === 'paid') {
                    $billing->usageWindow($s);
                    if (! $s->cancel_at_period_end && $s->period_end->lessThanOrEqualTo(now()->addDays(7))) {
                        $this->invoiceDue($s, $org);
                    }
                    foreach (config('billing.reminder_days') as $days) {
                        if ($s->period_end->lessThanOrEqualTo(now()->addDays($days))) {
                            Events::record('billing.renewal_reminder', 'renewal:'.$s->id.':'.$s->period_end->timestamp.':'.$days, $org->id, $s->id);
                        }
                    }
                }

                return;
            }
            if ($s->cancel_at_period_end) {
                $s->update(['status' => 'canceled', 'ended_at' => $s->period_end]);
                Events::record('subscription.canceled', 'canceled:'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);
            } elseif ($s->access_kind === 'paid') {
                $grace = $s->grace_ends_at ?? $s->period_end->addDays((int) config('billing.grace_days', 7));
                $status = $grace->isFuture() ? 'past_due' : 'suspended';
                if ($s->status !== $status) {
                    $s->update(['status' => $status, 'grace_ends_at' => $grace]);
                    Audit::record(null, $org, 'subscription.'.$status, $s->id);
                    Events::record('subscription.'.$status, $status.':'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);
                }
                if ($status === 'past_due') {
                    Events::record('billing.renewal_due', 'renewal-due:'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);
                    $this->invoiceDue($s, $org);
                    Events::record('billing.grace', 'grace:'.$s->id.':'.$s->period_end->timestamp.':'.now()->format('Y-m-d'), $org->id, $s->id);
                    if ($grace->lessThanOrEqualTo(now()->addDay())) {
                        Events::record('billing.suspension_warning', 'suspending:'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);
                    }
                }
            } else {
                $s->update(['status' => 'expired', 'ended_at' => $s->period_end]);
                Events::record('subscription.expired', 'expired:'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);
            }
        }, 3);
    }

    private function invoiceDue(Subscription $s, Organization $org): void
    {
        if (PurchaseRequest::where('organization_product_id', $s->organization_product_id)->whereIn('state', ['pending_payment', 'pending_verification', 'under_review', 'information_required'])->exists()) {
            return;
        }
        if ($s->periods()->where('starts_at', '>=', $s->period_end)->where('access_kind', 'paid')->whereNull('superseded_at')->exists()) {
            return;
        }
        $membership = $org->memberships()->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->whereHas('user', fn ($q) => $q->where('is_active', true)->whereNotNull('email_verified_at'))->first();
        if (! $membership) {
            Events::record('billing.renewal_blocked', 'renewal-blocked:'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);

            return;
        }
        try {
            $attempt = PurchaseRequest::where('organization_product_id', $s->organization_product_id)->where('intent', 'renewal')->count();
            $purchase = app(Purchases::class)->request($org, User::findOrFail($membership->user_id), $s->plan,
                'renewal-'.$s->id.'-'.$s->period_end->timestamp.'-'.$attempt, null, $s->ownership->website_id, $s->billing_interval, 'renewal');
            Events::record('billing.invoice_due', 'invoice-due:'.$purchase->id, $org->id, $purchase->id);
        } catch (ValidationException) {
            Events::record('billing.renewal_blocked', 'renewal-blocked:'.$s->id.':'.$s->period_end->timestamp, $org->id, $s->id);
        }
    }
}
