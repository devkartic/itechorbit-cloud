<?php

namespace App\Domain\Promotions;

use App\Models\Organization;
use App\Models\PlanVersion;
use App\Models\PromotionCampaign;
use App\Models\PromotionCode;
use App\Models\PromotionRedemption;
use App\Models\PurchaseRequest;
use Illuminate\Validation\ValidationException;

final class Promotions
{
    /** Caller holds tenant lock; campaign is locked until outer purchase transaction commits. */
    public function apply(PurchaseRequest $purchase, Organization $org, PlanVersion $version, string $code): void
    {
        $code = PromotionCode::where('code', strtoupper(trim($code)))->first();
        if (! $code) {
            throw ValidationException::withMessages(['promotion' => 'Promotion unavailable.']);
        }
        $campaign = PromotionCampaign::whereKey($code->promotion_campaign_id)->lockForUpdate()->firstOrFail();
        if (! $campaign->is_active || $campaign->starts_at->isFuture() || $campaign->ends_at->lessThanOrEqualTo(now()) || ! $campaign->plans()->whereKey($version->plan_id)->exists() || ($campaign->organizations()->exists() && ! $campaign->organizations()->whereKey($org->id)->exists()) || $campaign->redemptions()->whereNull('released_at')->lockForUpdate()->count() >= $campaign->max_redemptions || $campaign->redemptions()->where('organization_id', $org->id)->whereNull('released_at')->lockForUpdate()->count() >= $campaign->per_organization_limit) {
            throw ValidationException::withMessages(['promotion' => 'Promotion unavailable or redemption limit reached.']);
        }
        // Locking reads are required here: under MariaDB REPEATABLE READ, the
        // transaction may already have a snapshot from before another checkout
        // committed while this request was waiting for the campaign row lock.
        $subtotal = $purchase->subtotal_minor;
        if ($campaign->type === 'percentage') {
            if ($campaign->value < 1 || $campaign->value > 100) {
                throw ValidationException::withMessages(['promotion' => 'Invalid promotion configuration.']);
            }$discount = intdiv($subtotal * $campaign->value, 100);
        } elseif ($campaign->type === 'fixed' && $campaign->currency === $purchase->currency) {
            $discount = min($subtotal, $campaign->value);
        } else {
            throw ValidationException::withMessages(['promotion' => 'Promotion currency does not match this purchase.']);
        }
        $terms = ['type' => $campaign->type, 'value' => $campaign->value, 'currency' => $campaign->currency,
            'duration' => $campaign->duration, 'duration_months' => $campaign->duration_months,
            'expires_at' => $campaign->ends_at->toDateTimeString(), 'code' => $code->code,
            'plan_ids' => $campaign->plans()->pluck('plans.id')->all(), 'applies_to_changes' => false];
        $purchase->update(['discount_minor' => $discount, 'total_minor' => $subtotal - $discount,
            'billing_snapshot' => [...($purchase->billing_snapshot ?? []), 'discount_terms' => $terms]]);
        PromotionRedemption::create(['promotion_campaign_id' => $campaign->id, 'organization_id' => $org->id, 'purchase_request_id' => $purchase->id, 'discount_minor' => $discount]);
    }
}
