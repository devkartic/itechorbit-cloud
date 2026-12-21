<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property array<string,mixed>|null $billing_snapshot
 * @property CarbonImmutable|null $coverage_start
 * @property CarbonImmutable|null $coverage_end
 * @property CarbonImmutable|null $expires_at
 */
class PurchaseRequest extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['coverage_start' => 'immutable_datetime', 'coverage_end' => 'immutable_datetime', 'billing_snapshot' => 'array', 'credit_minor' => 'integer', 'expires_at' => 'immutable_datetime', 'subtotal_minor' => 'integer', 'discount_minor' => 'integer', 'total_minor' => 'integer'];
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<OrganizationProduct,$this> */
    public function ownership(): BelongsTo
    {
        return $this->belongsTo(OrganizationProduct::class, 'organization_product_id');
    }

    /** @return BelongsTo<PlanVersion,$this> */
    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    /** @return HasMany<PaymentSubmission,$this> */
    public function submissions(): HasMany
    {
        return $this->hasMany(PaymentSubmission::class);
    }

    /** @return HasMany<PaymentVerification,$this> */
    public function verifications(): HasMany
    {
        return $this->hasMany(PaymentVerification::class);
    }
}
