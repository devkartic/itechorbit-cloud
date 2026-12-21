<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrganizationRegistrationRequest extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<AccessInvitation,$this> */
    public function invitation(): BelongsTo
    {
        return $this->belongsTo(AccessInvitation::class, 'access_invitation_id');
    }
}
