<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationBranding extends Model
{
    protected $table = 'organization_branding';

    protected $primaryKey = 'organization_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [];
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
