<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiInferenceRun extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_ai_inference_runs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['input_tokens' => 'integer', 'output_tokens' => 'integer', 'duration_ns' => 'integer', 'cost_minor' => 'integer'];
    }

    /** @return BelongsTo<ChatCompletion,$this> */
    public function completion(): BelongsTo
    {
        return $this->belongsTo(ChatCompletion::class, 'chat_completion_id');
    }

    /** @return BelongsTo<KnowledgeRevision,$this> */
    public function revision(): BelongsTo
    {
        return $this->belongsTo(KnowledgeRevision::class, 'knowledge_revision_id');
    }

    /** @return BelongsTo<Organization,$this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
