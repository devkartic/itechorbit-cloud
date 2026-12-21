<?php

namespace App\Domain\Billing;

use App\Models\PromotionRedemption;
use App\Models\PurchaseRequest;
use App\Models\Subscription;
use App\Models\SubscriptionDiscount;
use Carbon\CarbonImmutable;

/** One frozen commercial discount per subscription; renewals do not redeem the code again. */
final class Discounts
{
    public function renewal(PurchaseRequest $purchase, ?Subscription $subscription): void
    {
        if (! $subscription || ! in_array($purchase->intent, ['renewal', 'reactivation'], true)) {
            return;
        }
        $discount = SubscriptionDiscount::where('subscription_id', $subscription->id)->where('organization_id', $purchase->organization_id)->first();
        if (! $discount || ! $purchase->coverage_start->lessThan($discount->ends_at)) {
            return;
        }
        $terms = $discount->terms;
        if (! in_array($purchase->planVersion->plan_id, $terms['plan_ids'], true)) {
            return;
        }
        $subtotal = $purchase->subtotal_minor;
        $amount = $terms['type'] === 'percentage' ? intdiv($subtotal * $terms['value'], 100)
            : ($terms['currency'] === $purchase->currency ? min($subtotal, $terms['value']) : 0);
        $purchase->update(['discount_minor' => $amount, 'total_minor' => max(0, $subtotal - $purchase->credit_minor - $amount),
            'billing_snapshot' => [...$purchase->billing_snapshot, 'discount_terms' => $terms]]);
    }

    public function attach(PurchaseRequest $purchase, Subscription $subscription): void
    {
        $terms = $purchase->billing_snapshot['discount_terms'] ?? null;
        if (! $terms || $terms['duration'] !== 'recurring') {
            return;
        }
        $redemption = PromotionRedemption::where('purchase_request_id', $purchase->id)->whereNull('released_at')->first();
        if (! $redemption) {
            return;
        }
        $ends = CarbonImmutable::parse($terms['expires_at']);
        if ($terms['duration_months']) {
            $ends = now()->toImmutable()->addMonthsNoOverflow($terms['duration_months'])->min($ends);
        }
        SubscriptionDiscount::firstOrCreate(['subscription_id' => $subscription->id], ['organization_id' => $subscription->organization_id,
            'promotion_redemption_id' => $redemption->id, 'terms' => $terms, 'ends_at' => $ends]);
    }
}
