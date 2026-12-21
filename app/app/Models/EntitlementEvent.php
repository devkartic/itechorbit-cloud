<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntitlementEvent extends Model
{
    use HasUlids;

    protected $table = 'entitlement_events';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [];
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class, 'organization_id');
    }

    /** @return BelongsTo<EntitlementOverride,$this> */
    public function override(): BelongsTo
    {
        return $this->belongsTo(EntitlementOverride::class, 'organization_entitlement_override_id');
    }

    /** @return BelongsTo<User,$this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
