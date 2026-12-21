<?php

namespace App\Domain\Organizations;

use App\Domain\Notifications\Events;
use App\Models\Organization;
use App\Models\OwnershipTransfer;
use App\Models\User;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class Ownership
{
    public function owner(Organization $org, User $user): bool
    {
        return $org->is_active && $user->is_active && $user->hasVerifiedEmail() && $org->memberships()->where('user_id', $user->id)->where('is_active', true)->whereHas('role', fn ($q) => $q->where('key', 'owner'))->exists();
    }

    public function initiate(Organization $org, User $actor, User $recipient): OwnershipTransfer
    {
        return DB::transaction(function () use ($org, $actor, $recipient): OwnershipTransfer {
            $org = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->owner($org, $actor), 403);
            $member = $org->memberships()->where('user_id', $recipient->id)->where('is_active', true)->with('role')->firstOrFail();
            if ($actor->id === $recipient->id || ! $recipient->is_active || ! $recipient->hasVerifiedEmail() || $member->role->key === 'owner') {
                throw ValidationException::withMessages(['recipient_id' => 'Choose another active verified member who is not already an owner.']);
            }
            if ($org->ownershipTransfers()->where('state', 'pending')->where('expires_at', '>', now())->exists()) {
                throw ValidationException::withMessages(['transfer' => 'Cancel the existing pending transfer first.']);
            }
            $transfer = $org->ownershipTransfers()->create(['initiated_by' => $actor->id, 'recipient_id' => $recipient->id, 'state' => 'pending', 'expires_at' => now()->addDay()]);
            Audit::record($actor, $org, 'ownership.requested', $transfer->id);
            Events::record('ownership.requested', 'ownership:'.$transfer->id.':requested', $org->id, $transfer->id, [$recipient->id]);

            return $transfer;
        }, 3);
    }

    public function decide(Organization $org, User $actor, string $id, bool $accept): void
    {
        DB::transaction(function () use ($org, $actor, $id, $accept): void {
            $org = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            $transfer = $org->ownershipTransfers()->whereKey($id)->lockForUpdate()->firstOrFail();
            if ($transfer->state === 'accepted' && $accept && $transfer->recipient_id === $actor->id) {
                return;
            }
            if ($transfer->state !== 'pending' || ! $transfer->expires_at->isFuture()) {
                throw ValidationException::withMessages(['transfer' => 'This transfer is no longer pending.']);
            }
            if (! $accept) {
                abort_unless($this->owner($org, $actor), 403);
                $transfer->update(['state' => 'cancelled', 'cancelled_at' => now()]);
            } else {
                abort_unless($actor->id === $transfer->recipient_id && $actor->is_active && $actor->hasVerifiedEmail() && $this->owner($org, $transfer->initiator), 403);
                app(OrganizationNames::class)->forOwner($actor, $org->name, $org->id, 'transfer');
                $member = $org->memberships()->where('user_id', $actor->id)->where('is_active', true)->lockForUpdate()->firstOrFail();
                $owner = $org->roles()->where('key', 'owner')->firstOrFail();
                $admin = $org->roles()->where('key', 'admin')->whereNull('archived_at')->firstOrFail();
                $org->users()->updateExistingPivot($member->user_id, ['role_id' => $owner->id]);
                $org->users()->updateExistingPivot($transfer->initiated_by, ['role_id' => $admin->id]);
                $org->apiKeys()->whereNull('revoked_at')->update(['revoked_at' => now()]);
                $transfer->update(['state' => 'accepted', 'accepted_at' => now()]);
            }
            Audit::record($actor, $org, 'ownership.'.$transfer->state, $id);
            Events::record('ownership.'.$transfer->state, 'ownership:'.$id.':'.$transfer->state, $org->id, $id, [$transfer->initiated_by, $transfer->recipient_id]);
        }, 3);
    }
}
