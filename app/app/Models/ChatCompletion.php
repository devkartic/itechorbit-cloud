<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string $id
 * @property string $organization_id
 * @property string $chatbot_id
 * @property string $reservation_id
 * @property string $status
 * @property string $question
 * @property bool $history_enabled
 * @property array<string, mixed>|null $response
 * @property list<array{chunk_id: string, source_id: string, revision_id: string}>|null $evidence
 */
class ChatCompletion extends Model
{
    use HasUlids;

    protected $table = 'pro_ac_chat_completions';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['diagnostics' => 'array', 'question' => 'encrypted', 'response' => 'encrypted:array', 'evidence' => 'array', 'history_enabled' => 'boolean'];
    }
}
