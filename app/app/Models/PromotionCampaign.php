<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
class PromotionCampaign extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'is_active' => 'boolean', 'value' => 'integer', 'duration_months' => 'integer'];
    }

    /** @return BelongsToMany<Plan,$this> */
    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'promotion_plans');
    }

    /** @return BelongsToMany<Organization,$this> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class, 'promotion_organizations');
    }

    /** @return HasMany<PromotionRedemption,$this> */
    public function redemptions(): HasMany
    {
        return $this->hasMany(PromotionRedemption::class);
    }
}
