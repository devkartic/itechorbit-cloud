<?php

namespace App\Domain\Websites;

use App\Domain\Notifications\Events;
use App\Domain\Organizations\Ownership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteClaim;
use App\Models\WebsiteClaimTransfer;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class WebsiteClaimTransfers
{
    public function request(Organization $org, User $actor, Website $target): WebsiteClaimTransfer
    {
        abort_unless($target->organization_id === $org->id && app(Ownership::class)->owner($org, $actor), 403);

        return DB::transaction(function () use ($org, $actor, $target): WebsiteClaimTransfer {
            $org = Organization::whereKey($org->id)->lockForUpdate()->firstOrFail();
            abort_unless(app(Ownership::class)->owner($org, $actor->fresh()), 403);
            $host = WebsiteHost::hostname($target->origin);
            $claim = WebsiteClaim::whereKey($host)->lockForUpdate()->first();
            $target = $org->websites()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            if (! $claim || $claim->status === 'released' || $claim->organization_id === $org->id) {
                throw ValidationException::withMessages(['claim' => 'Verify an unclaimed website normally. An existing registration in this organization must be managed separately.']);
            }
            $this->freshProof($target);
            $existing = WebsiteClaimTransfer::where('hostname', $host)->where('to_organization_id', $org->id)->where('target_website_id', $target->id)
                ->whereIn('status', ['pending', 'disputed'])->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($existing) {
                return $existing;
            }
            $transfer = WebsiteClaimTransfer::create(['hostname' => $host, 'from_organization_id' => $claim->organization_id,
                'to_organization_id' => $org->id, 'target_website_id' => $target->id, 'requested_by' => $actor->id,
                'claim_revision' => $claim->revision, 'status' => 'pending', 'review_after' => now()->addDays(config('website-claims.dispute_days')),
                'expires_at' => now()->addDays(config('website-claims.transfer_days'))]);
            $this->notify($transfer, $claim, 'requested', $actor);

            return $transfer;
        }, 3);
    }

    public function decide(User $actor, string $id, string $decision, string $reason): void
    {
        if (! in_array($decision, ['approve', 'dispute', 'reject', 'resolve', 'cancel'], true) || strlen(trim($reason)) < 10 || strlen($reason) > 500) {
            throw ValidationException::withMessages(['reason' => 'Select a supported decision and provide a review reason of 10–500 characters.']);
        }
        DB::transaction(function () use ($actor, $id, $decision, $reason): void {
            $candidate = WebsiteClaimTransfer::findOrFail($id);
            $peek = WebsiteClaim::findOrFail($candidate->hostname);
            $orgIds = array_values(array_unique(array_filter([$candidate->from_organization_id, $candidate->to_organization_id, ...array_column($peek->legacy_websites ?? [], 'organization_id')])));
            $orgs = Organization::whereIn('id', $orgIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $claim = WebsiteClaim::whereKey($candidate->hostname)->lockForUpdate()->firstOrFail();
            $transfer = WebsiteClaimTransfer::whereKey($id)->lockForUpdate()->firstOrFail();
            $actor = $actor->fresh();
            $sourceOwner = $transfer->from_organization_id && app(Ownership::class)->owner($orgs[$transfer->from_organization_id], $actor);
            $targetOwner = app(Ownership::class)->owner($orgs[$transfer->to_organization_id], $actor);
            $conflictOwner = false;
            foreach ($claim->legacy_websites ?? [] as $legacy) {
                $conflictOwner = $conflictOwner || (isset($orgs[$legacy['organization_id']]) && app(Ownership::class)->owner($orgs[$legacy['organization_id']], $actor));
            }
            $admin = Gate::forUser($actor)->allows('platform.websites.claims.review');
            abort_unless($sourceOwner || $targetOwner || $conflictOwner || $admin, 403);
            if ($transfer->status === 'completed' && in_array($decision, ['approve', 'resolve'], true)) {
                abort_unless($sourceOwner || $admin, 403);

                return;
            }
            if (! in_array($transfer->status, ['pending', 'disputed'], true) || ! $transfer->expires_at->isFuture()
                || $transfer->claim_revision !== $claim->revision) {
                throw ValidationException::withMessages(['transfer' => 'This request expired or the claim changed. Start a new request after checking ownership.']);
            }
            if ($decision === 'cancel') {
                abort_unless($targetOwner, 403);
                $transfer->update(['status' => 'canceled', 'review_reason' => $reason]);
            } elseif ($decision === 'dispute') {
                abort_unless($sourceOwner || $conflictOwner, 403);
                $transfer->update(['status' => 'disputed', 'disputed_by' => $actor->id, 'review_reason' => $reason]);
            } elseif ($decision === 'reject') {
                abort_unless($sourceOwner || $admin, 403);
                $transfer->update(['status' => 'rejected', 'review_reason' => $reason]);
            } else {
                $ownerApproval = $decision === 'approve' && $sourceOwner && $transfer->status === 'pending';
                if (! $ownerApproval) {
                    abort_unless($admin, 403);
                    abort_if($targetOwner || $actor->id === $transfer->requested_by, 403, 'An independent authorized reviewer must decide this recovery request.');
                    if ($transfer->review_after->isFuture() || ($transfer->status === 'disputed' && $decision !== 'resolve')) {
                        throw ValidationException::withMessages(['transfer' => 'Administrative transfer requires the dispute window to finish; disputed requests need explicit resolution.']);
                    }
                }
                $targetOrg = $orgs[$transfer->to_organization_id];
                if (! $targetOrg->is_active || $targetOrg->onboarding_status !== 'ready' || ! $transfer->target_website_id) {
                    throw ValidationException::withMessages(['transfer' => 'The target organization and website must remain available.']);
                }
                $target = $targetOrg->websites()->whereKey($transfer->target_website_id)->lockForUpdate()->firstOrFail();
                if (WebsiteHost::hostname($target->origin) !== $claim->hostname) {
                    throw ValidationException::withMessages(['transfer' => 'The target website no longer matches this claim.']);
                }
                $this->freshProof($target);
                // End every old registration's authority, including all legacy conflict candidates.
                $oldIds = array_filter([$claim->website_id, ...array_column($claim->legacy_websites ?? [], 'website_id')]);
                Website::whereIn('id', $oldIds)->where('id', '!=', $target->id)->update(['verification_expires_at' => now(),
                    'verification_token' => null, 'verification_challenge_expires_at' => null, 'verification_consumed_at' => now(), 'claim_proven_at' => null, 'claim_proof_expires_at' => null]);
                $expiry = $target->claim_proven_at->addHours(config('website-claims.lease_hours'));
                $claim->update(['organization_id' => $targetOrg->id, 'website_id' => $target->id, 'status' => 'active',
                    'revision' => $claim->revision + 1, 'verified_at' => $target->claim_proven_at, 'expires_at' => $expiry, 'failures' => 0, 'last_failed_at' => null]);
                $target->forceFill(['verified_at' => $target->claim_proven_at, 'verification_expires_at' => $expiry, 'verification_next_check_at' => now()])->save();
                $transfer->update(['status' => 'completed', 'approved_by' => $actor->id, 'review_reason' => $reason, 'completed_at' => now()]);
                WebsiteClaimTransfer::where('hostname', $claim->hostname)->whereKeyNot($transfer->id)->whereIn('status', ['pending', 'disputed'])->update(['status' => 'superseded']);
            }
            $this->notify($transfer, $claim, $transfer->status, $actor);
        }, 3);
    }

    public function expireDue(): void
    {
        WebsiteClaimTransfer::whereIn('status', ['pending', 'disputed'])->where('expires_at', '<=', now())->select('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row): void {
                    $candidate = WebsiteClaimTransfer::findOrFail($row->id);
                    Organization::whereIn('id', array_filter([$candidate->from_organization_id, $candidate->to_organization_id]))->orderBy('id')->lockForUpdate()->get();
                    $claim = WebsiteClaim::whereKey($candidate->hostname)->lockForUpdate()->firstOrFail();
                    $transfer = WebsiteClaimTransfer::whereKey($row->id)->lockForUpdate()->firstOrFail();
                    if (in_array($transfer->status, ['pending', 'disputed'], true) && ! $transfer->expires_at->isFuture()) {
                        $transfer->update(['status' => 'expired']);
                        $this->notify($transfer, $claim, 'expired', null);
                    }
                }, 3);
            }
        });
    }

    private function freshProof(Website $site): void
    {
        if (! $site->verification_token || ! $site->verification_consumed_at || ! $site->claim_proven_at || ! $site->claim_proof_expires_at?->isFuture()
            || ! $site->claim_proven_at->addHours(config('website-claims.lease_hours'))->isFuture()) {
            throw ValidationException::withMessages(['proof' => 'Check fresh website proof before requesting or completing a transfer.']);
        }
    }

    private function notify(WebsiteClaimTransfer $transfer, WebsiteClaim $claim, string $action, ?User $actor): void
    {
        $ids = array_unique(array_filter([$transfer->from_organization_id, $transfer->to_organization_id, ...array_column($claim->legacy_websites ?? [], 'organization_id')]));
        foreach ($ids as $orgId) {
            $org = Organization::find($orgId);
            if (! $org) {
                continue;
            }
            Audit::record($actor, $org, 'website.claim.transfer.'.$action, $transfer->id, ['hostname' => $claim->hostname, 'reason' => $transfer->review_reason]);
            Events::record('website.claim.transfer.'.$action, 'website-transfer:'.$transfer->id.':'.$orgId.':'.$action, $orgId, $transfer->id);
        }
        $reviewers = User::where('is_active', true)->whereNotNull('email_verified_at')->whereHas('platformRole', fn ($q) => $q->whereNull('archived_at')->where(fn ($q) => $q->where('key', 'super_admin')->orWhereHas('permissions', fn ($q) => $q->where('code', 'platform.websites.claims.review'))))->pluck('id')->all();
        Events::record('website.claim.review', 'website-transfer:'.$transfer->id.':review:'.$action, null, $transfer->id, $reviewers);
    }
}
