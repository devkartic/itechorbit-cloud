<?php

namespace App\Domain\Purchases;

use App\Domain\Billing\Billing;
use App\Domain\Billing\Discounts;
use App\Domain\Notifications\Events;
use App\Domain\Plans\ProductCatalog;
use App\Domain\Promotions\Promotions;
use App\Domain\Subscriptions\ProductAccess;
use App\Models\ComplimentaryGrant;
use App\Models\Invoice;
use App\Models\Organization;
use App\Models\OutboxEvent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\PromotionRedemption;
use App\Models\PurchaseRequest;
use App\Models\SubscriptionPlanChange;
use App\Models\User;
use App\Services\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class Purchases
{
    public function __construct(private ProductAccess $access, private ProductCatalog $catalog) {}

    public function request(Organization $org, User $actor, Plan $plan, string $idempotency, ?string $promotion = null, ?string $websiteId = null, string $interval = 'monthly', string $intent = 'initial', ?int $expectedTotal = null, ?string $quoteToken = null): PurchaseRequest
    {
        Gate::forUser($actor)->authorize('subscriptions', $org);
        if (! $actor->hasVerifiedEmail() || ! $actor->is_active) {
            abort(403);
        }
        if (! preg_match('/^[a-zA-Z0-9_-]{8,128}$/D', $idempotency)) {
            throw ValidationException::withMessages(['request' => 'A bounded idempotency key is required.']);
        }

        return DB::transaction(function () use ($org, $actor, $plan, $idempotency, $promotion, $websiteId, $interval, $intent, $expectedTotal, $quoteToken): PurchaseRequest {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $plan->refresh();
            $ownership = $this->access->ownership($org, $plan->product_id, $websiteId);
            $hash = hash('sha256', $idempotency);
            $fingerprint = hash('sha256', $plan->id.'|'.strtoupper(trim($promotion ?? '')).'|'.$interval.'|'.$intent);
            $existing = PurchaseRequest::where('organization_product_id', $ownership->id)->where('idempotency_hash', $hash)->first();
            if ($existing) {
                if (! hash_equals($existing->request_hash, $fingerprint)) {
                    throw ValidationException::withMessages(['request' => 'Idempotency key already used for another plan.']);
                }

                return $existing;
            }
            $version = $plan->versions()->latest('version')->firstOrFail();
            if (! $org->is_active || ! $plan->is_active || ! $plan->is_public || ! $plan->is_purchasable || $version->price_minor === null || $version->currency === null) {
                throw ValidationException::withMessages(['plan' => 'This plan is not currently available for purchase.']);
            }
            PurchaseRequest::where('organization_product_id', $ownership->id)->whereIn('state', ['pending_payment', 'information_required'])->where('expires_at', '<=', now())->pluck('id')->each(fn ($id) => $this->expire($id));
            if (PurchaseRequest::where('organization_product_id', $ownership->id)->whereIn('state', ['pending_payment', 'pending_verification', 'under_review', 'information_required'])->exists()) {
                throw ValidationException::withMessages(['purchase' => 'An open purchase request already exists.']);
            }
            $billing = app(Billing::class);
            $subscription = $ownership->subscriptions()->first();
            if ($intent === 'renewal' && $subscription) {
                $scheduled = SubscriptionPlanChange::where('subscription_id', $subscription->id)->where('status', 'scheduled')->first();
                if ($scheduled) {
                    $version = PlanVersion::findOrFail($scheduled->to_plan_version_id);
                    $interval = $scheduled->billing_interval;
                } else {
                    // Renew the existing contract, not an unrelated new catalog price.
                    $version = PlanVersion::findOrFail($subscription->plan_version_id);
                    $interval = $subscription->billing_interval;
                }
            }
            $quote = $intent === 'change' && $quoteToken ? $billing->confirmedQuote($ownership, $version, $interval, $actor, $quoteToken) : $billing->quote($ownership, $version, $interval, $intent);
            $version = PlanVersion::findOrFail($quote['plan_version_id']);
            if ($intent === 'change' && $expectedTotal !== null && $expectedTotal !== $quote['total_minor']) {
                throw ValidationException::withMessages(['plan' => 'The preview has changed. Review the updated amount before confirming.']);
            }
            if ($quote['scheduled']) {
                throw ValidationException::withMessages(['plan' => 'Schedule this downgrade rather than creating an immediate charge.']);
            }
            $cycle = $intent === 'renewal' ? hash('sha256', $ownership->id.'|'.$quote['coverage_start']) : null;
            if ($cycle && PurchaseRequest::where('cycle_key', $cycle)->exists()) {
                throw ValidationException::withMessages(['purchase' => 'A renewal obligation already exists for this cycle.']);
            }
            $expiry = $intent === 'change' ? CarbonImmutable::parse($quote['expires_at']) : ($intent === 'renewal' ? CarbonImmutable::parse($quote['coverage_start'])->addDays((int) config('billing.grace_days', 7)) : now()->addDays(7));
            $zeroUpgrade = $quote['monthly_upgrade'] && $quote['total_minor'] === 0;
            $purchase = PurchaseRequest::create(['organization_id' => $org->id, 'product_id' => $plan->product_id,
                'organization_product_id' => $ownership->id, 'plan_version_id' => $version->id, 'requested_by' => $actor->id,
                'idempotency_hash' => $hash, 'request_hash' => $fingerprint, 'state' => $zeroUpgrade ? 'pending_verification' : 'pending_payment',
                'expires_at' => $expiry, 'intent' => $intent, 'billing_interval' => $interval,
                'coverage_start' => $quote['coverage_start'], 'coverage_end' => $quote['coverage_end'],
                'base_period_id' => $quote['base_period_id'], 'cycle_key' => $cycle,
                'subtotal_minor' => $quote['subtotal_minor'], 'credit_minor' => $quote['credit_minor'],
                'total_minor' => $quote['total_minor'], 'currency' => $version->currency, 'billing_snapshot' => $quote]);
            if (! $promotion) {
                app(Discounts::class)->renewal($purchase, $subscription);
            }
            if ($promotion && $intent === 'change') {
                throw ValidationException::withMessages(['promotion' => 'Adjustment invoices do not support checkout promotions.']);
            }
            if ($promotion) {
                app(Promotions::class)->apply($purchase, $org, $version, $promotion);
            }
            $snapshot = [...$quote, 'discount_terms' => $purchase->billing_snapshot['discount_terms'] ?? null, 'discount_minor' => $purchase->discount_minor, 'total_minor' => $purchase->total_minor, 'promotion_code' => $promotion ? strtoupper(trim($promotion)) : null];
            $purchase->update(['billing_snapshot' => $snapshot]);
            $billing->invoice($purchase->fresh());
            Audit::record($actor, $org, 'purchase.requested', $purchase->id);
            if ($zeroUpgrade) {
                $this->notifyReviewers($org, $purchase, 'zero-upgrade:'.$purchase->id.':requested');
            }

            return $purchase;
        }, 3);
    }

    public function submit(Organization $org, User $actor, string $purchaseId, string $method, string $reference, ?string $evidence = null): void
    {
        Gate::forUser($actor)->authorize('subscriptions', $org);
        DB::transaction(function () use ($org, $actor, $purchaseId, $method, $reference, $evidence): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $purchase = PurchaseRequest::where('organization_id', $org->id)->whereKey($purchaseId)->lockForUpdate()->firstOrFail();
            if ($purchase->expires_at && ! $purchase->expires_at->isFuture()) {
                throw ValidationException::withMessages(['purchase' => 'This payment request has expired. Create a new purchase request.']);
            }
            if (! in_array($purchase->state, ['pending_payment', 'information_required'], true)) {
                throw ValidationException::withMessages(['purchase' => 'Payment evidence cannot be submitted in this state.']);
            }
            if ($purchase->billing_snapshot['monthly_upgrade'] ?? false) {
                app(Billing::class)->validateMonthlyUpgrade($purchase->ownership->subscriptions()->firstOrFail(), $purchase->billing_snapshot);
            }
            $zeroUpgrade = ($purchase->billing_snapshot['monthly_upgrade'] ?? false) && $purchase->total_minor === 0;
            if (! $zeroUpgrade) {
                $purchase->submissions()->create(['organization_id' => $org->id, 'method' => $method, 'reference' => $reference, 'evidence_path' => $evidence]);
            }
            $purchase->update(['state' => 'pending_verification']);
            $eventKey = $zeroUpgrade ? 'zero-upgrade:'.$purchase->id.':resubmitted:'.$purchase->verifications()->count() : 'payment-submission:'.$purchase->submissions()->latest()->value('id');
            $this->notifyReviewers($org, $purchase, $eventKey);
            Audit::record($actor, $org, 'payment.submitted', $purchase->id);
        }, 3);
    }

    public function review(User $actor, string $purchaseId, string $decision, string $reason, ?string $method = null, ?string $externalIdentity = null, ?int $amount = null, ?string $currency = null): void
    {
        Gate::forUser($actor)->authorize('platform.payments.verify');
        if (! in_array($decision, ['approved', 'rejected', 'information_required', 'under_review'], true)) {
            throw ValidationException::withMessages(['decision' => 'Unsupported payment decision.']);
        }
        DB::transaction(function () use ($actor, $purchaseId, $decision, $reason, $method, $externalIdentity, $amount, $currency): void {
            $candidate = PurchaseRequest::findOrFail($purchaseId);
            $org = Organization::whereKey($candidate->organization_id)->lockForUpdate()->firstOrFail();
            $purchase = PurchaseRequest::whereKey($purchaseId)->lockForUpdate()->firstOrFail();
            if ($purchase->state === 'approved' && $decision === 'approved') {
                return;
            }
            if (! in_array($purchase->state, ['pending_verification', 'under_review'], true)) {
                throw ValidationException::withMessages(['purchase' => 'This request is not awaiting review.']);
            }
            if ($decision === 'approved') {
                Gate::forUser($actor)->authorize('platform.subscriptions.manage');
                $zeroUpgrade = ($purchase->billing_snapshot['monthly_upgrade'] ?? false) && $purchase->total_minor === 0;
                if (! $zeroUpgrade && (! $method || ! $externalIdentity || $amount !== $purchase->total_minor || $currency !== $purchase->currency)) {
                    throw ValidationException::withMessages(['payment' => 'Confirm the trusted transaction identity, exact amount and currency.']);
                }
                if (! $zeroUpgrade) {
                    if (PaymentTransaction::where('method', $method)->where('external_identity_hash', hash('sha256', $externalIdentity))->exists()
                        || DB::table('retired_payment_identities')->where('method', $method)->where('external_identity_hash', hash('sha256', $externalIdentity))->exists()) {
                        throw ValidationException::withMessages(['payment' => 'This external payment is already allocated.']);
                    }
                    PaymentTransaction::create(['organization_id' => $org->id, 'purchase_request_id' => $purchase->id, 'method' => $method, 'external_identity_hash' => hash('sha256', $externalIdentity), 'amount_minor' => $amount, 'currency' => $currency]);
                }
                $version = $purchase->planVersion;
                if (! $version->plan->is_active) {
                    throw ValidationException::withMessages(['plan' => 'The selected plan is inactive; review with the customer.']);
                }
                app(Billing::class)->settle($purchase, $actor);
            }
            if ($decision === 'rejected') {
                Invoice::where('purchase_request_id', $purchase->id)->where('status', 'open')->update(['status' => 'void']);
                PromotionRedemption::where('purchase_request_id', $purchase->id)->whereNull('released_at')->update(['released_at' => now()]);
            }
            $purchase->verifications()->create(['organization_id' => $org->id, 'verified_by' => $actor->id, 'decision' => $decision, 'reason' => $reason]);
            $purchase->update(['state' => $decision, 'cycle_key' => $decision === 'rejected' ? null : $purchase->cycle_key, 'reviewed_by' => $actor->id, 'review_reason' => $reason]);
            OutboxEvent::firstOrCreate(['event_key' => 'purchase:'.$purchase->id.':'.$decision], ['organization_id' => $org->id, 'type' => 'payment.'.$decision, 'subject_id' => $purchase->id]);
            Audit::record($actor, $org, 'payment.'.$decision, $purchase->id);
        }, 3);
    }

    private function notifyReviewers(Organization $org, PurchaseRequest $purchase, string $key): void
    {
        $reviewers = User::where('is_active', true)->whereNotNull('email_verified_at')->whereHas('platformRole', function ($roles): void {
            $roles->whereNull('archived_at')->where(function ($roles): void {
                $roles->where('key', 'super_admin')->orWhereHas('permissions', fn ($permissions) => $permissions->where('code', 'platform.payments.verify'));
            });
        })->pluck('id')->all();
        Events::record('payment.submitted', $key, $org->id, $purchase->id, $reviewers);
    }

    public function cancel(Organization $org, User $actor, string $id): void
    {
        Gate::forUser($actor)->authorize('subscriptions', $org);
        DB::transaction(function () use ($org, $actor, $id): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $purchase = PurchaseRequest::where('organization_id', $org->id)->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($purchase->state === 'cancelled') {
                return;
            }
            if (! in_array($purchase->state, ['pending_payment', 'information_required'], true)) {
                throw ValidationException::withMessages(['purchase' => 'Submitted payments must be reviewed before cancellation.']);
            }
            $purchase->update(['state' => 'cancelled', 'cycle_key' => null]);
            Invoice::where('purchase_request_id', $purchase->id)->where('status', 'open')->update(['status' => 'void']);
            PromotionRedemption::where('purchase_request_id', $id)->whereNull('released_at')->update(['released_at' => now()]);
            Audit::record($actor, $org, 'purchase.cancelled', $id);
            Events::record('purchase.cancelled', 'purchase:'.$id.':cancelled', $org->id, $id);
        }, 3);
    }

    public function expire(string $id): void
    {
        DB::transaction(function () use ($id): void {
            $candidate = PurchaseRequest::find($id);
            if (! $candidate) {
                return;
            }
            Organization::whereKey($candidate->organization_id)->lockForUpdate()->firstOrFail();
            $purchase = PurchaseRequest::whereKey($id)->lockForUpdate()->first();
            if (! $purchase) {
                return;
            }
            if (! in_array($purchase->state, ['pending_payment', 'information_required'], true) || ! $purchase->expires_at || $purchase->expires_at->isFuture()) {
                return;
            }
            $purchase->update(['state' => 'expired', 'cycle_key' => null]);
            Invoice::where('purchase_request_id', $purchase->id)->where('status', 'open')->update(['status' => 'void']);
            PromotionRedemption::where('purchase_request_id', $id)->whereNull('released_at')->update(['released_at' => now()]);
            Events::record('purchase.expired', 'purchase:'.$id.':expired', $purchase->organization_id, $id);
        }, 3);
    }

    public function complimentary(User $actor, Organization $org, Plan $plan, string $reason, ?string $websiteId = null): void
    {
        Gate::forUser($actor)->authorize('platform.complimentary.grant');
        DB::transaction(function () use ($actor, $org, $plan, $reason, $websiteId): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            if (! $plan->is_active) {
                throw ValidationException::withMessages(['plan' => 'An active plan is required.']);
            }$version = $plan->versions()->latest('version')->firstOrFail();
            $ownership = $this->access->ownership($org, $plan->product_id, $websiteId);
            $period = $this->access->activate($org, $ownership, $version, 'complimentary', $this->catalog->values($version), now()->addMonthNoOverflow());
            ComplimentaryGrant::create(['organization_id' => $org->id, 'subscription_period_id' => $period->id, 'approved_by' => $actor->id, 'reason' => $reason]);
            Audit::record($actor, $org, 'subscription.complimentary', $period->id, ['reason' => $reason]);
        }, 3);
    }
}
