<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrialCampaign extends Model
{
    use HasUlids;

    protected $guarded = ['id'];

    /** @return BelongsTo<Plan,$this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'duration_days' => 'integer', 'responses_total' => 'integer', 'indexed_pages' => 'integer'];
    }
}
