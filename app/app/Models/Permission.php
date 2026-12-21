<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Permission extends Model
{
    public $timestamps = false;

    protected $fillable = ['code', 'scope', 'label'];

    /** @return BelongsToMany<ProductFeature,$this> */
    public function features(): BelongsToMany
    {
        return $this->belongsToMany(ProductFeature::class, 'feature_permissions');
    }
}
