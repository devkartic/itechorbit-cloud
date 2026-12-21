<?php

namespace App\Models;

use App\Access\ApiScopes;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property list<string> $scopes
 * @property CarbonImmutable $expires_at
 */
class ApiKey extends Model
{
    use HasUlids;

    protected $fillable = ['organization_id', 'website_id', 'name', 'token_hash', 'scopes', 'expires_at', 'last_used_at', 'revoked_at'];

    protected $appends = ['scopes'];

    protected $hidden = ['token_hash'];

    /** @var list<string>|null */
    private ?array $pendingScopes = null;

    protected static function booted(): void
    {
        static::creating(function (self $key): void {
            if (! $key->website_id) {
                $sites = Website::where('organization_id', $key->organization_id)->limit(2)->get();
                if ($sites->count() === 1) {
                    $key->website_id = $sites->first()->id;
                }
            }
        });
        static::saved(function (self $key): void {
            if ($key->pendingScopes !== null) {
                $key->scopeRecords()->sync($key->pendingScopes);
                $key->pendingScopes = null;
            }
        });
    }

    /** @param list<string> $scopes */
    public function setScopesAttribute(array $scopes): void
    {
        if (array_diff($scopes, ApiScopes::ALL) !== []) {
            throw new \InvalidArgumentException('Unsupported API scope.');
        }$this->pendingScopes = array_values(array_unique($scopes));
    }

    /** @return list<string> */
    public function getScopesAttribute(): array
    {
        return $this->pendingScopes ?? $this->scopeRecords()->pluck('code')->all();
    }

    /** @return BelongsToMany<ApiScope,$this> */
    public function scopeRecords(): BelongsToMany
    {
        return $this->belongsToMany(ApiScope::class, 'api_key_scopes', 'api_key_id', 'scope_code', 'id', 'code');
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'last_used_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
    }
}
