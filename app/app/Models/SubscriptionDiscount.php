<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable $ends_at
 * @property array<string,mixed> $terms
 */
class SubscriptionDiscount extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['terms' => 'array', 'ends_at' => 'immutable_datetime'];
    }
}
