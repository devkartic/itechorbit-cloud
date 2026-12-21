<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property array{vectors:array<string,list<string>>,files:list<string>} $payload
 * @property CarbonImmutable $available_at
 */
class WebsiteCleanupTask extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'available_at' => 'immutable_datetime', 'attempts' => 'integer'];
    }
}
