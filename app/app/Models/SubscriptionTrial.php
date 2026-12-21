<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $converted_at
 */
class SubscriptionTrial extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'expires_at' => 'immutable_datetime', 'converted_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<OrganizationProduct,$this> */
    public function ownership(): BelongsTo
    {
        return $this->belongsTo(OrganizationProduct::class, 'organization_product_id');
    }

    /** @return BelongsTo<SubscriptionPeriod,$this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class, 'subscription_period_id');
    }
}
