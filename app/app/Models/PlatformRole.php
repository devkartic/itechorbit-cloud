<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string|null $description
 */
class PlatformRole extends Model
{
    protected $table = 'access_roles';

    protected $fillable = ['key', 'name', 'rank', 'description'];

    protected function casts(): array
    {
        return ['is_system' => 'boolean', 'archived_at' => 'immutable_datetime', 'rank' => 'integer'];
    }

    /** @return BelongsToMany<Permission,$this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_permissions', 'role_id', 'permission_id');
    }

    /** @return BelongsToMany<Permission,$this> */
    public function delegablePermissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'role_delegable_permissions', 'role_id', 'permission_id');
    }

    /** @return HasMany<User,$this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'platform_role_id');
    }
}
