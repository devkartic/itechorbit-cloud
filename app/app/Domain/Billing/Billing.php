<?php

namespace App\Domain\Billing;

use App\Domain\Notifications\Events;
use App\Domain\Plans\ProductCatalog;
use App\Models\EntitlementOverride;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Organization;
use App\Models\OrganizationProduct;
use App\Models\PaymentTransaction;
use App\Models\PlanVersion;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlanChange;
use App\Models\SubscriptionTrial;
use App\Models\UsagePeriod;
use App\Models\User;
use App\Services\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Financial transitions run under the existing organization lock, never across provider calls. */
final class Billing
{
    public function __construct(private Proration $money, private ProductCatalog $catalog) {}

    public function price(PlanVersion $version, string $interval): int
    {
        $price = match ($interval) {
            'monthly' => $version->price_minor,
            'yearly' => $version->yearly_price_minor,
            default => null,
        };
        if ($price === null || $price < 0 || $price > 100000000 || ! $version->currency) {
            throw ValidationException::withMessages(['billing_interval' => 'This billing interval has no published price.']);
        }

        return $price;
    }

    /** @return array<string,mixed> Frozen server-side financial quote. */
    public function quote(OrganizationProduct $ownership, PlanVersion $target, string $interval, string $intent): array
    {
        $price = $this->price($target, $interval);
        $subscription = $ownership->subscriptions()->first();
        $start = now()->toImmutable()->startOfSecond();
        $credit = 0;
        $subtotal = $price;
        $base = null;
        $scheduled = false;
        $monthlyUpgrade = false;
        $additionalResponses = 0;
        $limits = $this->catalog->values($target);
        if ($intent === 'renewal') {
            if (! $subscription || $subscription->access_kind !== 'paid' || $subscription->cancel_at_period_end || in_array($subscription->status, ['suspended', 'canceled', 'cancelled'], true)) {
                throw ValidationException::withMessages(['subscription' => 'This subscription cannot renew; use reactivation after coverage ends.']);
            }
            $base = $subscription->current_period_id;
            $last = $subscription->periods()->where('access_kind', 'paid')->whereNull('superseded_at')->max('ends_at');
            $start = $last && CarbonImmutable::parse($last)->isFuture() ? CarbonImmutable::parse($last) : $start;
        } elseif ($intent === 'change') {
            if (! $subscription || $subscription->status !== 'active' || $subscription->access_kind !== 'paid' || ! $subscription->period_end?->isFuture() || ! $subscription->plan_version_id) {
                throw ValidationException::withMessages(['subscription' => 'Plan changes require current paid coverage.']);
            }
            if ($subscription->periods()->where('starts_at', '>=', $subscription->period_end)->whereNull('superseded_at')->exists()) {
                throw ValidationException::withMessages(['subscription' => 'A future period is already prepaid; change it after it starts.']);
            }
            if ($subscription->currency !== $target->currency) {
                throw ValidationException::withMessages(['currency' => 'Plan changes must retain the contracted currency.']);
            }
            $base = $subscription->current_period_id;
            $oldPrice = $subscription->price_minor;
            $targetLimits = $this->catalog->values($target);
            $contractPlanLimits = $this->catalog->values(PlanVersion::findOrFail($subscription->plan_version_id));
            $reducesLimits = $targetLimits['monthly_responses'] < $contractPlanLimits['monthly_responses'] || $targetLimits['indexed_pages'] < $contractPlanLimits['indexed_pages'];
            $scheduled = $reducesLimits || ($subscription->billing_interval === 'yearly' && $interval === 'monthly')
                || ($subscription->billing_interval === $interval && $price < $oldPrice);
            if ($scheduled) {
                $start = $subscription->period_end;
            } else {
                if ($subscription->plan_version_id === $target->id && $subscription->billing_interval === $interval) {
                    throw ValidationException::withMessages(['plan' => 'This plan and interval are already effective.']);
                }
                $duration = $subscription->period_end->timestamp - $subscription->period_start->timestamp;
                $remaining = $subscription->period_end->timestamp - $start->timestamp;
                $oldLimits = $this->catalog->values($subscription->currentPeriod->planVersion);
                $monthlyUpgrade = $subscription->billing_interval === 'monthly' && $interval === 'monthly' && $price > $oldPrice && $target->plan_id !== $subscription->plan_id;
                if ($monthlyUpgrade) {
                    foreach ($oldLimits as $name => $value) {
                        if ($name === 'sync_interval_hours' ? (int) $limits[$name] > (int) $value : (int) $limits[$name] < (int) $value) {
                            throw ValidationException::withMessages(['plan' => 'An upgrade must preserve or improve every contracted feature.']);
                        }
                    }
                    $additionalResponses = intdiv(((int) $limits['monthly_responses'] - (int) $oldLimits['monthly_responses']) * $remaining, $duration);
                    $contract = $subscription->contractLimits();
                    $limits['monthly_responses'] = (int) $contract['monthly_responses'] + $additionalResponses;
                }

                $creditPrice = $subscription->currentPeriod->credit_price_minor;
                if ($creditPrice === null) {
                    $original = PurchaseRequest::where('organization_product_id', $ownership->id)->where('plan_version_id', $subscription->plan_version_id)
                        ->where('state', 'approved')->where('created_at', '<=', $subscription->currentPeriod->created_at)->latest('updated_at')->first();
                    if (! $original || $original->discount_minor > 0) {
                        throw ValidationException::withMessages(['billing' => 'This historical contract needs its prepaid credit basis reconciled before an immediate plan change. Scheduled renewal remains available.']);
                    }
                    $creditPrice = $oldPrice;
                }
                $credit = $this->money->portion($creditPrice, $remaining, $duration);
                $subtotal = $interval === $subscription->billing_interval ? $this->money->portion($price, $remaining, $duration) : $price;
            }
        } elseif (! in_array($intent, ['initial', 'reactivation'], true)) {
            throw ValidationException::withMessages(['intent' => 'Unsupported billing operation.']);
        } elseif ($subscription?->period_end?->isFuture() && $subscription->access_kind !== 'trial') {
            throw ValidationException::withMessages(['subscription' => 'Use renewal or a plan change to preserve prepaid coverage.']);
        }
        if ($intent === 'reactivation' && (! $subscription || $subscription->period_end?->isFuture())) {
            throw ValidationException::withMessages(['subscription' => 'Reactivation requires an ended subscription.']);
        }
        $end = $intent === 'change' && ! $scheduled && $subscription->billing_interval === $interval
            ? $subscription->period_end : $this->money->end($start, $interval);
        if ($credit > $subtotal) {
            throw ValidationException::withMessages(['billing' => 'This change needs an explicit account-credit policy. Schedule it at period end.']);
        }

        return ['intent' => $intent, 'billing_interval' => $interval, 'plan_version_id' => $target->id,
            'base_period_id' => $base, 'coverage_start' => $start->toDateTimeString(), 'coverage_end' => $end->toDateTimeString(),
            'subtotal_minor' => $subtotal, 'credit_minor' => $credit, 'discount_minor' => 0, 'tax_minor' => 0,
            'total_minor' => $subtotal - $credit, 'currency' => $target->currency, 'recurring_minor' => $price,
            'scheduled' => $scheduled, 'limits' => $limits, 'plan_name' => $target->plan->name,
            'monthly_upgrade' => $monthlyUpgrade, 'additional_responses' => $additionalResponses,
            'source_signature' => $monthlyUpgrade ? $this->signature($subscription) : null,
            'source_plan' => $subscription?->plan->name,
            'expires_at' => ($monthlyUpgrade ? now()->addDay()->min($subscription->period_end) : now()->addMinutes(15))->toIso8601String()];
    }

    /** @return array<string,mixed> */
    public function preview(OrganizationProduct $ownership, PlanVersion $target, string $interval, User $actor): array
    {
        $quote = $this->quote($ownership, $target, $interval, 'change');
        if ($quote['monthly_upgrade']) {
            $token = Str::random(64);
            Cache::put('billing-quote:'.hash('sha256', $token), ['actor_id' => $actor->id, 'ownership_id' => $ownership->id, 'quote' => $quote], CarbonImmutable::parse($quote['expires_at']));
            $quote['quote_token'] = $token;
        }

        return $quote;
    }

    /** @return array<string,mixed> */
    public function confirmedQuote(OrganizationProduct $ownership, PlanVersion $target, string $interval, User $actor, string $token): array
    {
        $stored = Cache::get('billing-quote:'.hash('sha256', $token));
        $quote = is_array($stored) ? ($stored['quote'] ?? null) : null;
        if (! is_array($quote) || $stored['actor_id'] !== $actor->id || $stored['ownership_id'] !== $ownership->id || $quote['billing_interval'] !== $interval || PlanVersion::findOrFail($quote['plan_version_id'])->plan_id !== $target->plan_id) {
            throw ValidationException::withMessages(['plan' => 'This quote is unavailable. Preview the change again.']);
        }
        $subscription = $ownership->subscriptions()->firstOrFail();
        $this->validateMonthlyUpgrade($subscription, $quote);

        return $quote;
    }

    /** @param array<string,mixed> $quote */
    public function validateMonthlyUpgrade(Subscription $subscription, array $quote): void
    {
        if (! CarbonImmutable::parse($quote['expires_at'])->isFuture() || $subscription->status !== 'active' || $subscription->access_kind !== 'paid' || ! $subscription->period_end?->isFuture() || $subscription->current_period_id !== $quote['base_period_id'] || $this->signature($subscription) !== $quote['source_signature']) {
            throw ValidationException::withMessages(['payment' => 'This upgrade quote expired or its subscription changed. Reconcile submitted payment with Cloud administration and request a new quote.']);
        }
    }

    private function signature(Subscription $subscription): string
    {
        return hash('sha256', json_encode([$subscription->id, $subscription->current_period_id, $subscription->plan_version_id, $subscription->price_minor, $subscription->currency, $subscription->billing_interval, $subscription->paid_through?->toIso8601String(), $subscription->period_start?->toIso8601String(), $subscription->period_end?->toIso8601String(), $subscription->limits], JSON_THROW_ON_ERROR));
    }

    public function invoice(PurchaseRequest $purchase): Invoice
    {
        $invoice = Invoice::firstOrCreate(['purchase_request_id' => $purchase->id], [
            'organization_id' => $purchase->organization_id, 'currency' => $purchase->currency,
            'subtotal_minor' => $purchase->subtotal_minor, 'credit_minor' => $purchase->credit_minor,
            'discount_minor' => $purchase->discount_minor, 'tax_minor' => 0, 'total_minor' => $purchase->total_minor,
            'snapshot' => $purchase->billing_snapshot ?? ['plan_version_id' => $purchase->plan_version_id],
        ]);
        if ($invoice->wasRecentlyCreated) {
            foreach (['Prepaid subscription' => $purchase->subtotal_minor, 'Unused prepaid credit' => -$purchase->credit_minor, 'Promotion discount' => -$purchase->discount_minor] as $label => $amount) {
                if ($amount !== 0 || $label === 'Prepaid subscription') {
                    InvoiceItem::create(['invoice_id' => $invoice->id, 'description' => $label, 'amount_minor' => $amount]);
                }
            }
        }

        return $invoice;
    }

    /** Called only in the trusted payment approval transaction after exact amount/currency validation. */
    public function settle(PurchaseRequest $purchase, ?User $reviewer = null): void
    {
        DB::transaction(function () use ($purchase, $reviewer): void {
            Organization::whereKey($purchase->organization_id)->lockForUpdate()->firstOrFail();
            $purchase = PurchaseRequest::whereKey($purchase->id)->lockForUpdate()->firstOrFail();
            $payment = PaymentTransaction::where('purchase_request_id', $purchase->id)->where('organization_id', $purchase->organization_id)->first();
            $zeroUpgrade = $purchase->total_minor === 0 && ($purchase->billing_snapshot['monthly_upgrade'] ?? false) && $reviewer;
            if ($zeroUpgrade) {
                Gate::forUser($reviewer)->authorize('platform.payments.verify');
                Gate::forUser($reviewer)->authorize('platform.subscriptions.manage');
                if (! in_array($purchase->state, ['pending_verification', 'under_review'], true)) {
                    throw ValidationException::withMessages(['payment' => 'A zero-total upgrade requires an authorized approval.']);
                }
            }
            if (! $zeroUpgrade && (! $payment || $payment->amount_minor !== $purchase->total_minor || $payment->currency !== $purchase->currency)) {
                throw ValidationException::withMessages(['payment' => 'Verified settlement matching the exact invoice amount and currency is required.']);
            }
            $this->settleLocked($purchase);
        }, 3);
    }

    private function settleLocked(PurchaseRequest $purchase): void
    {
        $invoice = $this->invoice($purchase);
        if ($invoice->status === 'paid') {
            return;
        }
        if ($invoice->status !== 'open' || $invoice->total_minor !== $purchase->total_minor || $invoice->currency !== $purchase->currency) {
            throw ValidationException::withMessages(['invoice' => 'Invoice is not available for this settlement.']);
        }
        $org = $purchase->organization;
        $ownership = $purchase->ownership;
        $version = $purchase->planVersion;
        $subscription = $ownership->subscriptions()->first();
        if ($purchase->intent === 'change' && (! $subscription || $subscription->current_period_id !== $purchase->base_period_id || $subscription->status !== 'active' || ! $subscription->period_end?->isFuture())) {
            throw ValidationException::withMessages(['payment' => 'Plan-change quote is stale; reconcile the received payment before creating a new quote.']);
        }
        if (! $org->is_active || $org->onboarding_status !== 'ready') {
            throw ValidationException::withMessages(['organization' => 'Organization must be active and ready.']);
        }
        if ($purchase->billing_snapshot['monthly_upgrade'] ?? false) {
            $this->validateMonthlyUpgrade($subscription, $purchase->billing_snapshot);
        }
        $start = $purchase->coverage_start ?? now()->toImmutable();
        $end = $purchase->coverage_end ?? $this->money->end($start, $purchase->billing_interval);
        if ($end->lessThanOrEqualTo(now())) {
            throw ValidationException::withMessages(['payment' => 'Adjustment coverage has ended; reconcile manually.']);
        }
        // Initial/reactivation starts at settlement, never in an already elapsed quote period.
        if (in_array($purchase->intent, ['initial', 'reactivation'], true)) {
            $start = now()->toImmutable()->startOfSecond();
            $end = $this->money->end($start, $purchase->billing_interval);
            if ($subscription?->period_end?->isFuture() && $subscription->access_kind !== 'trial') {
                throw ValidationException::withMessages(['subscription' => 'Another paid period is already effective.']);
            }
        }
        if (! $subscription) {
            $subscription = Subscription::create(['organization_id' => $org->id, 'organization_product_id' => $ownership->id, 'product_id' => $purchase->product_id, 'plan_id' => $version->plan_id, 'status' => 'pending']);
        }
        if ($purchase->intent === 'renewal' && $subscription->periods()->where('starts_at', '<', $end)->where('ends_at', '>', $start)->whereNull('superseded_at')->where('access_kind', 'paid')->exists()) {
            throw ValidationException::withMessages(['payment' => 'Coverage already exists for this renewal.']);
        }
        $period = $subscription->periods()->create(['organization_id' => $org->id, 'plan_version_id' => $version->id,
            'starts_at' => $purchase->intent === 'change' && $subscription->billing_interval === $purchase->billing_interval ? $subscription->period_start : $start,
            'ends_at' => $end, 'access_kind' => 'paid', 'billing_interval' => $purchase->billing_interval,
            'credit_price_minor' => $purchase->intent === 'change' ? $this->price($version, $purchase->billing_interval) : $purchase->total_minor,
            'price_minor' => $this->price($version, $purchase->billing_interval), 'currency' => $purchase->currency]);
        $features = $version->features->mapWithKeys(fn ($feature) => [$feature->id => ['organization_id' => $org->id, 'value' => $feature->getRelation('pivot')->getAttribute('value')]])->all();
        if ($purchase->billing_snapshot['monthly_upgrade'] ?? false) {
            foreach ($version->features as $feature) {
                $key = array_search($feature->code, ProductCatalog::MAP, true);
                if ($key !== false) {
                    $features[$feature->id]['value'] = (int) $purchase->billing_snapshot['limits'][$key];
                }
            }
        }
        $period->features()->sync($features);
        if ($purchase->intent === 'change') {
            if ($purchase->billing_snapshot['monthly_upgrade'] ?? false) {
                EntitlementOverride::where('organization_id', $org->id)->where('subscription_period_id', $subscription->current_period_id)->whereNull('revoked_at')->where('ends_at', '>', now())->update(['subscription_period_id' => $period->id]);
            }
            $subscription->currentPeriod()->update(['superseded_at' => now()]);
            // Preserve all quota usage and reservation identities on immediate upgrades.
            UsagePeriod::where('subscription_id', $subscription->id)->where('subscription_period_id', $subscription->current_period_id)
                ->update(['subscription_period_id' => $period->id]);
            SubscriptionPlanChange::create(['organization_id' => $org->id, 'subscription_id' => $subscription->id,
                'from_plan_version_id' => $subscription->plan_version_id, 'to_plan_version_id' => $version->id,
                'billing_interval' => $purchase->billing_interval, 'status' => 'applied', 'effective_at' => now(), 'applied_at' => now(), 'changed_by' => $purchase->requested_by]);
        }
        if ($subscription->access_kind === 'trial' && $subscription->current_period_id) {
            $subscription->currentPeriod()->update(['superseded_at' => now()]);
            UsagePeriod::where('subscription_period_id', $subscription->current_period_id)->update(['ends_at' => now()]);
            SubscriptionTrial::where('organization_product_id', $ownership->id)->where('state', 'active')->update(['state' => 'converted', 'converted_at' => now()]);
        }
        if ($purchase->intent === 'reactivation') {
            $subscription->update(['cancel_at_period_end' => false, 'canceled_at' => null]);
        }
        if (! $subscription->paid_through || $end->greaterThan($subscription->paid_through)) {
            $subscription->update(['paid_through' => $end]);
        }
        if ($start->lessThanOrEqualTo(now())) {
            $this->applyPeriod($subscription, $period);
        }
        app(Discounts::class)->attach($purchase, $subscription);
        $invoice->update(['status' => 'paid', 'paid_at' => now()]);
        Events::record('billing.paid', 'invoice:'.$invoice->id.':paid', $org->id, $invoice->id);
        Audit::record(null, $org, 'billing.settled', $invoice->id, ['purchase_id' => $purchase->id, 'period_id' => $period->id]);
    }

    public function applyPeriod(Subscription $subscription, SubscriptionPeriod $period): void
    {
        $subscription->update(['plan_id' => $period->planVersion->plan_id, 'plan_version_id' => $period->plan_version_id,
            'current_period_id' => $period->id, 'access_kind' => 'paid', 'status' => $subscription->administratively_suspended ? 'suspended' : 'active',
            'period_start' => $period->starts_at, 'period_end' => $period->ends_at, 'billing_interval' => $period->billing_interval,
            'price_minor' => $period->price_minor, 'currency' => $period->currency, 'grace_ends_at' => null, 'ended_at' => null]);
        $subscription->ownership->update(['state' => 'active']);
        SubscriptionPlanChange::where('subscription_id', $subscription->id)->where('status', 'scheduled')
            ->where('to_plan_version_id', $period->plan_version_id)->where('effective_at', '<=', now())
            ->update(['status' => 'applied', 'applied_at' => now()]);
        $this->usageWindow($subscription);
    }

    public function usageWindow(Subscription $subscription): UsagePeriod
    {
        $latest = UsagePeriod::where('subscription_id', $subscription->id)->where('subscription_period_id', $subscription->current_period_id)->orderByDesc('ends_at')->first();
        $start = $latest && $latest->ends_at->lessThanOrEqualTo(now()) ? $latest->ends_at : $subscription->period_start;
        $end = $start->addMonthNoOverflow()->min($subscription->period_end);
        while ($end->lessThanOrEqualTo(now()) && $end->lessThan($subscription->period_end)) {
            $start = $end;
            $end = $start->addMonthNoOverflow()->min($subscription->period_end);
        }
        // An interval switch preserves the in-progress quota window.
        $current = UsagePeriod::where('subscription_id', $subscription->id)->where('subscription_period_id', $subscription->current_period_id)->where('starts_at', '<=', now())->where('ends_at', '>', now())->first();
        if ($current) {
            $current->update(['subscription_period_id' => $subscription->current_period_id, 'response_limit' => $subscription->limits['monthly_responses']]);

            return $current;
        }

        return UsagePeriod::firstOrCreate(['subscription_id' => $subscription->id, 'subscription_period_id' => $subscription->current_period_id, 'starts_at' => $start], [
            'organization_id' => $subscription->organization_id, 'subscription_period_id' => $subscription->current_period_id,
            'ends_at' => $end, 'response_limit' => $subscription->limits['monthly_responses'],
        ]);
    }

    public function schedule(Organization $org, User $actor, Subscription $subscription, PlanVersion $target, string $interval): void
    {
        Gate::forUser($actor)->authorize('subscriptions', $org);
        DB::transaction(function () use ($org, $actor, $subscription, $target, $interval): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $subscription = $org->subscriptions()->whereKey($subscription->id)->firstOrFail();
            $quote = $this->quote($subscription->ownership, $target, $interval, 'change');
            if (! $quote['scheduled'] || $target->product_id !== $subscription->product_id || ! $target->plan->is_active || ! $target->plan->is_public || ! $target->plan->is_purchasable) {
                throw ValidationException::withMessages(['plan' => 'Only available lower plans or yearly-to-monthly changes can be scheduled.']);
            }
            $this->assertNoOpenPurchase($subscription);
            SubscriptionPlanChange::where('subscription_id', $subscription->id)->where('status', 'scheduled')->update(['status' => 'replaced']);
            SubscriptionPlanChange::create(['organization_id' => $org->id, 'subscription_id' => $subscription->id,
                'from_plan_version_id' => $subscription->plan_version_id, 'to_plan_version_id' => $target->id,
                'billing_interval' => $interval, 'status' => 'scheduled', 'effective_at' => $subscription->period_end, 'changed_by' => $actor->id]);
            Audit::record($actor, $org, 'subscription.change.scheduled', $subscription->id);
        }, 3);
    }

    public function settings(Organization $org, User $actor, string $id, string $action): void
    {
        Gate::forUser($actor)->authorize('subscriptions', $org);
        DB::transaction(function () use ($org, $actor, $id, $action): void {
            Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $subscription = $org->subscriptions()->whereKey($id)->firstOrFail();
            if ($action === 'cancel_change') {
                $this->assertNoOpenPurchase($subscription);
                SubscriptionPlanChange::where('subscription_id', $id)->where('status', 'scheduled')->update(['status' => 'canceled']);
            } elseif ($action === 'cancel') {
                $subscription->update(['cancel_at_period_end' => true, 'auto_renew' => false, 'canceled_at' => now()]);
                if (! $subscription->period_end || ! $subscription->period_end->isFuture()) {
                    $subscription->update(['status' => 'canceled', 'ended_at' => now()]);
                }
            } elseif ($action === 'resume' && $subscription->period_end?->isFuture() && in_array($subscription->status, ['active', 'trialing'], true)) {
                $subscription->update(['cancel_at_period_end' => false, 'canceled_at' => null]);
            } else {
                throw ValidationException::withMessages(['action' => 'This action is unavailable. Automatic charges require a configured gateway and payment mandate.']);
            }
            Audit::record($actor, $org, 'subscription.'.$action, $id);
        }, 3);
    }

    private function assertNoOpenPurchase(Subscription $subscription): void
    {
        if (PurchaseRequest::where('organization_product_id', $subscription->organization_product_id)->whereIn('state', ['pending_payment', 'pending_verification', 'under_review', 'information_required'])->exists()) {
            throw ValidationException::withMessages(['purchase' => 'Resolve the open invoice before changing the next renewal plan.']);
        }
    }
}
