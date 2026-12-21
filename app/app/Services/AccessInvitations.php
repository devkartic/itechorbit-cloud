<?php

namespace App\Services;

use App\Actions\Fortify\CreateNewUser;
use App\Domain\Organizations\OrganizationNames;
use App\Jobs\SendAccessInvitation;
use App\Models\AccessInvitation;
use App\Models\Organization;
use App\Models\OrganizationRegistrationRequest;
use App\Models\OrganizationRole;
use App\Models\PlatformRole;
use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AccessInvitations
{
    public function __construct(private AccessManagement $management) {}

    /** @return array{invitation:AccessInvitation,url:string} */
    public function create(User $actor, ?Organization $org, string $email, PlatformRole|OrganizationRole|null $role): array
    {
        $this->management->require($actor, $org, $org ? 'members.invite' : 'users.invite');
        if (! $actor->is_active || ! $actor->hasVerifiedEmail()) {
            abort(403);
        }
        if ($org && ! $role instanceof OrganizationRole) {
            abort(422);
        }
        if ($role && ! $this->management->eligible($actor, $org, $role)) {
            abort(403);
        }
        if (! $org && $role) {
            $this->management->require($actor, null, 'roles.assign');
        }
        $email = strtolower(trim($email));
        if ($email === $actor->email) {
            throw ValidationException::withMessages(['email' => 'You cannot invite yourself.']);
        }

        return DB::transaction(function () use ($actor, $org, $email, $role): array {
            // Lock the scope while revoking a previous invitation for the same email.
            if ($org) {
                Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            } else {
                PlatformRole::where('key', 'super_admin')->lockForUpdate()->firstOrFail();
            }
            AccessInvitation::where('email', $email)->where('organization_id', $org?->id)->whereNull('accepted_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $token = bin2hex(random_bytes(32));
            $invite = AccessInvitation::create(['email' => $email, 'organization_id' => $org?->id, 'organization_role_id' => $org ? $role->id : null, 'platform_role_id' => $org ? null : $role?->id, 'invited_by' => $actor->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHours(48)]);
            $url = url('/invitations/accept').'#token='.$token;
            SendAccessInvitation::dispatch($invite->id, $token)->afterCommit();
            Audit::record($actor, $org, 'access.invitation.created', $invite->id);

            return ['invitation' => $invite, 'url' => $url];
        });
    }

    public function usable(string $token): AccessInvitation
    {
        if (! preg_match('/^[a-f0-9]{64}$/D', $token)) {
            abort(404, 'Invitation unavailable.');
        }

        return AccessInvitation::where('token_hash', hash('sha256', $token))->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', now())->firstOrFail();
    }

    /** @param array<string,mixed> $input */
    public function accept(string $token, ?User $signedIn, array $input): User
    {
        return DB::transaction(function () use ($token, $signedIn, $input): User {
            $invite = $this->usable($token);
            $lockedOrganization = null;
            if ($invite->organization_id) {
                $lockedOrganization = Organization::whereKey($invite->organization_id)->lockForUpdate()->firstOrFail();
            } else {
                PlatformRole::where('key', 'super_admin')->lockForUpdate()->firstOrFail();
            }
            $invite = AccessInvitation::whereKey($invite->id)->lockForUpdate()->firstOrFail();
            if ($invite->accepted_at || $invite->revoked_at || $invite->expires_at->isPast()) {
                abort(404);
            }
            $actor = $invite->inviter;
            $org = $lockedOrganization;
            $role = $org ? $invite->organizationRole : $invite->platformRole;
            $registration = OrganizationRegistrationRequest::where('access_invitation_id', $invite->id)->where('state', 'owner_invited')->first();
            $initialOwner = $registration && $org && $role instanceof OrganizationRole && $role->organization_id === $org->id && $role->key === 'owner' && ! $org->memberships()->whereHas('role', fn ($q) => $q->where('key', 'owner'))->exists();
            if ($initialOwner) {
                abort_unless(app(Access::class)->platform($actor, 'platform.organizations.manage'), 403);
            } else {
                $this->management->require($actor, $org, $org ? 'members.invite' : 'users.invite');
            }
            if (! $actor->is_active || ! $actor->hasVerifiedEmail() || ($org && ! $org->is_active) || ($role && ! $initialOwner && ! $this->management->eligible($actor, $org, $role))) {
                abort(403, 'The invitation permissions are no longer available.');
            }
            if (! $org && $role) {
                $this->management->require($actor, null, 'roles.assign');
            }
            $existing = User::where('email', $invite->email)->lockForUpdate()->first();
            if ($signedIn) {
                abort_unless(hash_equals($invite->email, $signedIn->email), 403, 'Sign in using the invited email address.');
                $user = $existing ?? abort(403);
            } elseif ($existing) {
                throw ValidationException::withMessages(['email' => 'This account already exists. Sign in with the invited email, then return to this page.']);
            } else {
                $user = app(CreateNewUser::class)->create([...$input, 'email' => $invite->email]);
            }
            if (! $user->is_active) {
                abort(403);
            }
            if ($initialOwner) {
                app(OrganizationNames::class)->forOwner($user, $org->name, $org->id, 'invitation');
            }
            // Possession of the emailed invitation proves this email, never another address.
            if (! $user->hasVerifiedEmail()) {
                $user->markEmailAsVerified();
                event(new Verified($user));
            }
            if ($org) {
                if ($org->memberships()->where('user_id', $user->id)->exists()) {
                    throw ValidationException::withMessages(['email' => 'You already belong to this organization. Ask its manager to change your membership.']);
                }
                $org->users()->attach($user->id, ['role_id' => $role->id]);
            } elseif ($role) {
                abort_unless(app(Access::class)->lowerPlatform($actor, $role, $user), 403);
                $user->forceFill(['platform_role_id' => $role->id])->save();
            }
            $invite->update(['accepted_at' => now()]);
            if ($initialOwner) {
                $registration->update(['state' => 'owner_accepted']);
            }
            Audit::record($user, $org, 'access.invitation.accepted', $invite->id);

            return $user;
        }, 3);
    }

    public function revoke(User $actor, AccessInvitation $invite): void
    {
        $this->management->require($actor, $invite->organization, $invite->organization_id ? 'members.invite' : 'users.invite');
        $invite->update(['revoked_at' => now()]);
        Audit::record($actor, $invite->organization, 'access.invitation.revoked', $invite->id);
    }
}
