<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $last_failed_at
 * @property list<array{website_id:string,organization_id:string}>|null $legacy_websites
 */
class WebsiteClaim extends Model
{
    protected $primaryKey = 'hostname';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['expires_at' => 'immutable_datetime', 'verified_at' => 'immutable_datetime', 'last_failed_at' => 'immutable_datetime',
            'legacy_websites' => 'array', 'revision' => 'integer', 'failures' => 'integer'];
    }
}
