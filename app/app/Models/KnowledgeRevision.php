<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/** @property CarbonImmutable|null $lease_expires_at */
class KnowledgeRevision extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_knowledge_revisions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['dimensions' => 'integer', 'lease_expires_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime'];
    }
}
