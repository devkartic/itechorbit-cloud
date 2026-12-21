<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $starts_at
 * @property CarbonImmutable $ends_at
 */
class UsagePeriod extends Model
{
    use HasUlids;

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    protected $fillable = ['organization_id', 'subscription_id', 'starts_at', 'ends_at', 'response_limit', 'reserved', 'used', 'subscription_period_id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['starts_at' => 'immutable_datetime', 'ends_at' => 'immutable_datetime', 'response_limit' => 'integer', 'reserved' => 'integer', 'used' => 'integer'];
    }
}
