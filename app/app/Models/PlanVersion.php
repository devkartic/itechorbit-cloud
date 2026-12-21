<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** @property int|null $price_minor */
class PlanVersion extends Model
{
    use HasUlids;

    protected $fillable = ['plan_id', 'product_id', 'version', 'price_minor', 'yearly_price_minor', 'currency'];

    protected function casts(): array
    {
        return ['version' => 'integer', 'price_minor' => 'integer', 'yearly_price_minor' => 'integer'];
    }

    /** @return BelongsTo<Plan,$this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /** @return BelongsToMany<ProductFeature,$this> */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(ProductFeature::class, 'plan_entitlements', 'plan_version_id', 'product_feature_id')->withPivot('value');
    }
}
