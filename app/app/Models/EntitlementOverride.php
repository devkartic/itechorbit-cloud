<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $ends_at
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable|null $revoked_at
 */
class EntitlementOverride extends Model
{
    use HasUlids;

    protected $table = 'organization_entitlement_overrides';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['value' => 'integer', 'starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<SubscriptionPeriod,$this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class, 'subscription_period_id');
    }

    /** @return BelongsTo<ProductFeature,$this> */
    public function feature(): BelongsTo
    {
        return $this->belongsTo(ProductFeature::class, 'product_feature_id');
    }

    /** @return BelongsTo<User,$this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<EntitlementEvent,$this> */
    public function events(): HasMany
    {
        return $this->hasMany(EntitlementEvent::class, 'organization_entitlement_override_id');
    }
}
