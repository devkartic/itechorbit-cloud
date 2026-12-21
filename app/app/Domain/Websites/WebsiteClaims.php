<?php

namespace App\Domain\Websites;

use App\Domain\Notifications\Events;
use App\Models\Organization;
use App\Models\User;
use App\Models\Website;
use App\Models\WebsiteClaim;
use App\Models\WebsiteClaimTransfer;
use App\Services\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class WebsiteClaims
{
    public function current(Website $website): bool
    {
        try {
            $host = WebsiteHost::hostname($website->origin);
        } catch (ValidationException) {
            return false;
        }
        $claim = WebsiteClaim::whereKey($host)->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();
        $site = Website::whereKey($website->id)->where('organization_id', $website->organization_id)
            ->when(DB::transactionLevel() > 0, fn ($q) => $q->lockForUpdate())->first();

        return $site && $claim && $claim->status === 'active' && $claim->website_id === $site->id
            && $claim->organization_id === $site->organization_id && $claim->expires_at?->isFuture()
            && $site->verified_at !== null && $site->verification_expires_at?->isFuture();
    }

    public function issue(Website $website, User $actor): Website
    {
        Gate::forUser($actor)->authorize('websites.verify', Organization::findOrFail($website->organization_id));

        return DB::transaction(function () use ($website, $actor): Website {
            $org = Organization::whereKey($website->organization_id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor->fresh())->authorize('websites.verify', $org);
            $site = $org->websites()->whereKey($website->id)->lockForUpdate()->firstOrFail();
            $claim = WebsiteClaim::find(WebsiteHost::hostname($site->origin));
            $incumbent = $claim && $claim->organization_id === $org->id && $claim->website_id === $site->id;
            if (! $site->verification_token || (! $incumbent && ($site->verification_consumed_at || ! $site->verification_challenge_expires_at?->isFuture()))) {
                $site->forceFill(['verification_token' => bin2hex(random_bytes(32)), 'verification_challenge_expires_at' => now()->addHours(config('website-claims.challenge_hours')),
                    'verification_consumed_at' => null, 'claim_proven_at' => null, 'claim_proof_expires_at' => null])->save();
                Audit::record($actor, $org, 'website.claim.challenge_issued', $site->id);
            }

            return $site;
        }, 3);
    }

    public function mayCheck(Website $site): bool
    {
        if (! is_string($site->verification_token) || ! preg_match('/^[a-f0-9]{64}$/D', $site->verification_token)) {
            return false;
        }
        $claim = WebsiteClaim::find(WebsiteHost::hostname($site->origin));
        if ($claim && $claim->organization_id === $site->organization_id && $claim->website_id === $site->id) {
            return true; // Reverification of the incumbent's persistent proof is distinct from redeeming a challenge.
        }
        if (WebsiteClaimTransfer::where('target_website_id', $site->id)->where('to_organization_id', $site->organization_id)
            ->whereIn('status', ['pending', 'disputed'])->where('expires_at', '>', now())->exists()) {
            return true;
        }

        return ! $site->verification_consumed_at && $site->verification_challenge_expires_at?->isFuture();
    }

    /** Allocate an attempt before remote I/O, so older responses cannot overwrite a newer check. */
    public function begin(Website $snapshot): ?Website
    {
        return DB::transaction(function () use ($snapshot): ?Website {
            $org = Organization::whereKey($snapshot->organization_id)->lockForUpdate()->first();
            $site = $org?->websites()->whereKey($snapshot->id)->lockForUpdate()->first();
            if (! $site || $site->origin !== $snapshot->origin || $site->verification_token !== $snapshot->verification_token || ! $this->mayCheck($site)) {
                return null;
            }
            $site->forceFill(['verification_attempt' => $site->verification_attempt + 1])->save();

            return $site;
        }, 3);
    }

    /** The proof fetch must finish before entering this transaction. Recheck the exact snapshot afterwards. */
    public function record(Website $snapshot, bool $matches): bool
    {
        return DB::transaction(function () use ($snapshot, $matches): bool {
            $org = Organization::whereKey($snapshot->organization_id)->lockForUpdate()->first();
            if (! $org) {
                return false;
            }
            $site = $org->websites()->whereKey($snapshot->id)->lockForUpdate()->first();
            if (! $site || $site->verification_attempt !== $snapshot->verification_attempt || $site->origin !== $snapshot->origin || ! is_string($site->verification_token)
                || ! hash_equals($site->verification_token, (string) $snapshot->verification_token) || ! $this->mayCheck($site)) {
                return false;
            }
            $host = WebsiteHost::hostname($site->origin);
            if ($matches) {
                DB::table('website_claims')->insertOrIgnore(['hostname' => $host, 'status' => 'released', 'created_at' => now(), 'updated_at' => now()]);
            }
            $claim = WebsiteClaim::whereKey($host)->lockForUpdate()->first();
            $incumbent = $claim && $claim->organization_id === $org->id && $claim->website_id === $site->id;
            if (! $matches) {
                $site->forceFill(['claim_proof_expires_at' => null, 'verification_next_check_at' => now()->addHours(config('website-claims.retry_hours'))])->save();
                if ($incumbent && (! $claim->last_failed_at || $claim->last_failed_at->lte(now()->subHours(config('website-claims.retry_hours'))))) {
                    $failures = $claim->failures + 1;
                    $suspend = $failures >= config('website-claims.failure_threshold') || ! $claim->expires_at?->isFuture();
                    $wasSuspended = $claim->status === 'suspended';
                    $claim->update(['failures' => $failures, 'last_failed_at' => now(), 'status' => $suspend ? 'suspended' : $claim->status]);
                    if ($suspend && ! $wasSuspended) {
                        $this->event($claim, $org, 'suspended');
                    }
                }

                return false;
            }
            $site->forceFill(['verification_consumed_at' => now(), 'claim_proven_at' => now(), 'claim_proof_expires_at' => now()->addHours(config('website-claims.transfer_proof_hours'))])->save();
            $reattach = $claim->organization_id === $org->id && $claim->website_id === null && $claim->status === 'suspended';
            if (! $incumbent && ! $reattach && $claim->status !== 'released') {
                // Fresh proof supports a transfer request; it never overwrites a competing claim.
                return false;
            }
            $acquired = ! $incumbent;
            $restored = $incumbent && ($claim->status !== 'active' || ! $claim->expires_at?->isFuture());
            $expiry = now()->addHours(config('website-claims.lease_hours'));
            $claim->update(['organization_id' => $org->id, 'website_id' => $site->id, 'status' => 'active',
                'revision' => $claim->revision + ($acquired ? 1 : 0), 'verified_at' => now(), 'expires_at' => $expiry, 'failures' => 0, 'last_failed_at' => null]);
            $site->forceFill(['verified_at' => now(), 'verification_expires_at' => $expiry,
                'verification_next_check_at' => now()->addHours(max(1, (int) config('website-claims.lease_hours') - 12))])->save();
            if ($acquired) {
                $this->event($claim, $org, 'acquired');
            } elseif ($restored) {
                $this->event($claim, $org, 'restored');
            }

            return true;
        }, 3);
    }

    public function status(Website $website): string
    {
        $claim = WebsiteClaim::find(WebsiteHost::hostname($website->origin));
        if (! $claim || $claim->status === 'released') {
            return 'unclaimed';
        }
        if ($claim->status === 'conflict') {
            return 'conflict';
        }
        if ($claim->organization_id !== $website->organization_id || $claim->website_id !== $website->id) {
            return 'claimed_elsewhere';
        }

        return $this->current($website) ? 'active' : 'suspended';
    }

    public function tick(): void
    {
        WebsiteClaim::where('status', 'active')->where('expires_at', '<=', now())->select('hostname', 'organization_id')->chunkById(100, function ($claims): void {
            foreach ($claims as $candidate) {
                DB::transaction(function () use ($candidate): void {
                    $org = Organization::whereKey($candidate->organization_id)->lockForUpdate()->first();
                    $claim = WebsiteClaim::whereKey($candidate->hostname)->lockForUpdate()->first();
                    if ($org && $claim && $claim->status === 'active' && ! $claim->expires_at?->isFuture()) {
                        $claim->update(['status' => 'suspended']);
                        $this->event($claim, $org, 'expired');
                    }
                }, 3);
            }
        }, 'hostname');
        app(WebsiteClaimTransfers::class)->expireDue();
    }

    public function retire(Website $site): void
    {
        try {
            $host = WebsiteHost::hostname($site->origin);
        } catch (ValidationException) {
            return;
        }
        $claim = WebsiteClaim::whereKey($host)->lockForUpdate()->first();
        if ($claim && $claim->website_id === $site->id && $claim->organization_id === $site->organization_id) {
            $claim->update(['website_id' => null, 'status' => 'suspended', 'expires_at' => now(), 'revision' => $claim->revision + 1]);
            WebsiteClaimTransfer::where('hostname', $claim->hostname)->whereIn('status', ['pending', 'disputed'])->update(['status' => 'superseded']);
            $this->event($claim, Organization::findOrFail($site->organization_id), 'retired');
        }
        WebsiteClaimTransfer::where('target_website_id', $site->id)->whereIn('status', ['pending', 'disputed'])->update(['status' => 'canceled']);
    }

    private function event(WebsiteClaim $claim, Organization $org, string $action): void
    {
        $id = hash('sha256', $claim->hostname);
        Audit::record(null, $org, 'website.claim.'.$action, $id, ['hostname' => $claim->hostname, 'revision' => $claim->revision]);
        Events::record('website.claim.'.$action, 'website-claim:'.$id.':'.$claim->revision.':'.($claim->expires_at ? $claim->expires_at->timestamp : 0).':'.$action, $org->id, $id);
    }
}
