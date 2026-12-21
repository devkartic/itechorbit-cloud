<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Notifications\ResetAccountPassword;
use App\Notifications\VerifyAccount;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/** @property int $auth_version */
#[Fillable(['name', 'email', 'password'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements MustVerifyEmail
{
    protected $attributes = ['is_active' => true, 'auth_version' => 0];

    /** @use HasFactory<UserFactory> */
    use HasFactory, \Laravel\Fortify\TwoFactorAuthenticatable, Notifiable;

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new VerifyAccount);
    }

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new ResetAccountPassword($token));
    }

    /** @return BelongsTo<PlatformRole, $this> */
    public function platformRole(): BelongsTo
    {
        return $this->belongsTo(PlatformRole::class, 'platform_role_id');
    }

    /** @return BelongsToMany<Organization, $this, OrganizationMembership, 'pivot'> */
    public function organizations(): BelongsToMany
    {
        return $this->belongsToMany(Organization::class)->using(OrganizationMembership::class)->withPivot('role_id', 'is_active')->withTimestamps();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean', 'auth_version' => 'integer',
            'two_factor_confirmed_at' => 'immutable_datetime',
        ];
    }
}
