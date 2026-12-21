<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class SubscriptionPeriod extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'price_minor' => 'integer', 'credit_price_minor' => 'integer', 'superseded_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Subscription,$this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return BelongsTo<PlanVersion,$this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    /** @return BelongsToMany<ProductFeature,$this> */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(ProductFeature::class, 'period_entitlements', 'subscription_period_id', 'product_feature_id')->withPivot('value');
    }
}
