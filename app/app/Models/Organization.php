<?php

namespace App\Models;

use App\Services\OrganizationDefaults;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Organization extends Model
{
    protected $attributes = ['is_active' => true, 'onboarding_status' => 'ready'];

    use HasUlids;

    protected $fillable = ['name'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::created(fn (self $organization) => app(OrganizationDefaults::class)->create($organization));
    }

    /** @return HasMany<OwnershipTransfer,$this> */
    public function ownershipTransfers(): HasMany
    {
        return $this->hasMany(OwnershipTransfer::class);
    }

    /** @return HasMany<OrganizationProduct,$this> */
    public function productsOwned(): HasMany
    {
        return $this->hasMany(OrganizationProduct::class);
    }

    /** @return HasMany<OrganizationRole, $this> */
    public function roles(): HasMany
    {
        return $this->hasMany(OrganizationRole::class);
    }

    /** @return HasMany<OrganizationMembership, $this> */
    public function memberships(): HasMany
    {
        return $this->hasMany(OrganizationMembership::class);
    }

    /** @return HasMany<AccessInvitation, $this> */
    public function invitations(): HasMany
    {
        return $this->hasMany(AccessInvitation::class);
    }

    /** @return BelongsToMany<Permission, $this> */
    public function allowedPermissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'organization_allowed_permissions');
    }

    /** @return BelongsToMany<User, $this, OrganizationMembership, 'pivot'> */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->using(OrganizationMembership::class)->withPivot('role_id', 'is_active')->withTimestamps();
    }

    /** @return HasMany<Website, $this> */
    public function websites(): HasMany
    {
        return $this->hasMany(Website::class);
    }

    /** @return HasMany<Chatbot, $this> */
    public function chatbots(): HasMany
    {
        return $this->hasMany(Chatbot::class);
    }

    /** @return HasMany<Subscription, $this> */
    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** @return HasMany<ApiKey, $this> */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class);
    }

    /** @return HasMany<UsagePeriod, $this> */
    public function usagePeriods(): HasMany
    {
        return $this->hasMany(UsagePeriod::class);
    }
}
