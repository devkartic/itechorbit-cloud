<?php

namespace App\Models;

use App\Domain\Plans\ProductCatalog;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property array<string, int|bool> $limits
 */
class Plan extends Model
{
    use HasUlids;

    protected $fillable = ['product_id', 'code', 'name', 'billing_cycle', 'price_minor', 'currency', 'limits', 'is_active', 'is_public', 'is_purchasable'];

    /** @var array<string,int|bool>|null */
    private ?array $pendingLimits = null;

    protected static function booted(): void
    {
        static::saved(function (self $plan): void {
            if ($plan->pendingLimits !== null || $plan->wasChanged(['price_minor', 'currency'])) {
                $values = $plan->pendingLimits ?? $plan->limits;
                $plan->pendingLimits = null;
                app(ProductCatalog::class)->publish($plan, $values, $plan->price_minor, $plan->currency);
            }
        });
    }

    /** @param array<string,int|bool> $values */
    public function setLimitsAttribute(array $values): void
    {
        $this->pendingLimits = $values;
    }

    /** @return array<string,int|bool> */
    public function getLimitsAttribute(): array
    {
        if ($this->pendingLimits !== null) {
            return $this->pendingLimits;
        }
        $version = $this->versions()->latest('version')->first();
        $values = $version ? app(ProductCatalog::class)->values($version) : ProductCatalog::defaults();

        return array_diff_key($values, ['branding' => true, 'staff_roles' => true]);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['price_minor' => 'integer', 'is_active' => 'boolean', 'is_public' => 'boolean', 'is_purchasable' => 'boolean'];
    }

    /** @return HasOne<PlanVersion,$this> */
    public function latestVersion(): HasOne
    {
        return $this->hasOne(PlanVersion::class)->ofMany('version', 'max');
    }

    /** @return HasMany<PlanVersion,$this> */
    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
