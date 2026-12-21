<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $expires_at
 */
class UsageReservation extends Model
{
    use HasUlids;

    protected $fillable = ['organization_id', 'usage_period_id', 'idempotency_hash', 'request_hash', 'status', 'expires_at', 'settled_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'settled_at' => 'immutable_datetime'];
    }
}
