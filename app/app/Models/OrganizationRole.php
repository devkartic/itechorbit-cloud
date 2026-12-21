<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string|null $description
 */
class OrganizationRole extends Model
{
    protected $fillable = ['key', 'name', 'rank', 'description'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'archived_at' => 'immutable_datetime', 'rank' => 'integer'];
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsToMany<Permission,$this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'organization_role_permissions', 'role_id', 'permission_id');
    }

    /** @return HasMany<OrganizationMembership,$this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class, 'role_id');
    }
}
