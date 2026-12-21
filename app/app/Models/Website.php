<?php

namespace App\Models;

use App\Domain\Websites\WebsiteHost;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

/** @property CarbonImmutable|null $verification_expires_at
 * @property list<string>|null $excluded_paths
 * @property CarbonImmutable|null $verification_challenge_expires_at
 * @property CarbonImmutable|null $verification_consumed_at
 * @property CarbonImmutable|null $claim_proven_at
 * @property CarbonImmutable|null $claim_proof_expires_at
 */
class Website extends Model
{
    use HasUlids;

    protected $fillable = ['organization_id', 'name', 'origin', 'excluded_paths'];

    protected static function booted(): void
    {
        static::saving(function (self $site): void {
            if ($site->isDirty('origin')) {
                try {
                    $site->canonical_host = WebsiteHost::hostname($site->origin);
                } catch (ValidationException) {
                    $site->canonical_host = null;
                }
            }
        });
        static::created(function (self $site): void {
            if (self::where('organization_id', $site->organization_id)->count() !== 1) {
                return;
            }
            OrganizationProduct::where('organization_id', $site->organization_id)->where('state', '!=', 'retired')->whereNull('website_id')->update(['website_id' => $site->id]);
            ApiKey::where('organization_id', $site->organization_id)->whereNull('website_id')->update(['website_id' => $site->id]);
        });
    }

    /** @return BelongsTo<WebsiteClaim,$this> */
    public function claim(): BelongsTo
    {
        return $this->belongsTo(WebsiteClaim::class, 'canonical_host', 'hostname');
    }

    /** @param Builder<Website> $query */
    public function scopeCurrentlyClaimed(Builder $query): void
    {
        $query->whereNotNull('verified_at')->where('verification_expires_at', '>', now())
            ->whereHas('claim', fn ($claim) => $claim->where('status', 'active')->where('expires_at', '>', now())
                ->whereColumn('website_claims.website_id', 'websites.id')->whereColumn('website_claims.organization_id', 'websites.organization_id'));
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['verification_attempt' => 'integer', 'verification_challenge_expires_at' => 'immutable_datetime', 'verification_consumed_at' => 'immutable_datetime', 'claim_proven_at' => 'immutable_datetime', 'claim_proof_expires_at' => 'immutable_datetime', 'verification_next_check_at' => 'immutable_datetime', 'excluded_paths' => 'array', 'verified_at' => 'immutable_datetime', 'verification_expires_at' => 'immutable_datetime'];
    }
}
