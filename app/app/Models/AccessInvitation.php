<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonImmutable $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property CarbonImmutable|null $revoked_at
 * @property Organization|null $organization
 * @property OrganizationRole|null $organizationRole
 * @property PlatformRole|null $platformRole
 */
class AccessInvitation extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'accepted_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<OrganizationRole,$this> */
    public function organizationRole(): BelongsTo
    {
        return $this->belongsTo(OrganizationRole::class);
    }

    /** @return BelongsTo<PlatformRole,$this> */
    public function platformRole(): BelongsTo
    {
        return $this->belongsTo(PlatformRole::class);
    }

    /** @return BelongsTo<User,$this> */
    public function inviter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by');
    }
}
